/**
 * Settings (UX A9): sections in the order a merchant thinks about them, basic ones open and advanced
 * ones folded, and one «Save the changes» button for the settings. The tax mapping has its own
 * button and the «reviewed with my adviser» box (0.2.8, R8-B1). The environment and the consent
 * are managed by the wizard; the consent can be withdrawn here. The issuer (0.2.8) has its own
 * button: NIF and name come from the certificate (or are typed for a third party while there are no
 * invoices) and the tax address can always change.
 */
import {
	BaseControl,
	Button,
	CheckboxControl,
	ColorPalette,
	Modal,
	Notice,
	Panel,
	PanelBody,
	RadioControl,
	Slot,
	Spinner,
	TextControl,
	ToggleControl,
} from '@wordpress/components';
import { useEffect, useRef, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { applyFilters } from '@wordpress/hooks';
import { MediaUpload } from '@wordpress/media-utils';
import {
	announce,
	api,
	config,
	environmentLabel,
	errorDetail,
	errorText,
	formatGmt,
} from '../api';
import MappingEditor, {
	initialMapping,
	mappingPayload,
} from '../components/mapping';
import IssueStatusesHelp, { statusOptions } from '../components/statuses';
import IssueFromField, { leftOut } from '../components/issue-from';
import TechnicalDetails from '../components/details';
import GoLiveButton from '../components/go-live';
import IssuerEditor from '../components/issuer';
import RetailHelp, { TaxIdWhen } from '../components/retail';
import OutsideVatHelp from '../components/territories';
import SharedNifQuestion from '../components/shared-nif';

const seriesLabels = () => ( {
	ordinary: __( 'Complete invoices (F1)', 'factova' ),
	simplified: __( 'Simplified invoices (F2)', 'factova' ),
	rectificative: __( 'Corrective invoices (R1-R4)', 'factova' ),
	rectificative_simplified: __(
		'Corrective simplified invoices (R5)',
		'factova'
	),
	manual: __( 'Manual invoices', 'factova' ),
} );

const ACCENTS = () => [
	{ name: __( 'Black', 'factova' ), color: '#1d2327' },
	{ name: __( 'Blue', 'factova' ), color: '#2271b1' },
	{ name: __( 'Green', 'factova' ), color: '#00704a' },
	{ name: __( 'Red', 'factova' ), color: '#b32d2e' },
	{ name: __( 'Purple', 'factova' ), color: '#5b3e96' },
	{ name: __( 'Orange', 'factova' ), color: '#b26200' },
];

/**
 * Example of a number of a series (UX M20): «A2026-000001» from «A{YYYY}-{NUM:6}».
 *
 * @param {string} format Format.
 * @return {string} Example.
 */
export const seriesExample = ( format ) => {
	const year = String( new Date().getFullYear() );
	return String( format || '' )
		.replace( /\{YYYY\}/g, year )
		.replace( /\{YY\}/g, year.slice( 2 ) )
		.replace( /\{NUM:(\d+)\}/g, ( m, n ) =>
			'1'.padStart( Math.min( 12, Number( n ) ), '0' )
		)
		.replace( /\{NUM\}/g, '1' );
};

/**
 * Why a logo will not be drawn in the PDF, in plain words (AUDITORIA AA-6). Same codes as
 * AbstractTemplate::logo_problem() on the server.
 *
 * @param {string} problem Code ('' when the logo is fine).
 * @return {string} Message, or '' when the logo is fine.
 */
export const logoProblemText = ( problem ) =>
	( {
		format: __(
			'This image is not a PNG or JPG file (for example, WebP or GIF), so it will not appear on the invoice PDF. Save it as PNG or JPG and choose it again.',
			'factova'
		),
		png_16bit: __(
			'This PNG uses 16 bits per colour, which the PDF does not support, so it will not appear on the invoice. Export it as a normal 8-bit PNG, or as JPG, and choose it again.',
			'factova'
		),
		png_interlaced: __(
			'This PNG is interlaced, which the PDF does not support, so it will not appear on the invoice. Save it as a PNG without interlacing, or as JPG, and choose it again.',
			'factova'
		),
		extension: __(
			'The file name does not match the type of image (for example, a JPG named .png), so it will not appear on the invoice. Save it again as PNG or JPG with its right extension.',
			'factova'
		),
		damaged: __(
			'This image is damaged or cannot be read, so it will not appear on the invoice. Save it again as PNG or JPG and choose it again.',
			'factova'
		),
		missing: __(
			'The image file of this logo cannot be found, so it will not appear on the invoice. Choose the logo again.',
			'factova'
		),
		too_large: __(
			'This logo is too large for the PDF, so it will not appear on the invoice. Save it at a smaller size, for example 1000 px wide, and choose it again.',
			'factova'
		),
	} )[ problem ] || '';

function LogoPicker( { id, url, problem, onChange } ) {
	const warning = id > 0 ? logoProblemText( problem ) : '';
	return (
		<BaseControl
			__nextHasNoMarginBottom
			id="factova-logo"
			label={ __( 'Logo', 'factova' ) }
			help={ __(
				'PNG or JPG (a normal 8-bit PNG, not interlaced), better with a white or transparent background. Other formats, such as WebP or GIF, do not appear on the PDF.',
				'factova'
			) }
		>
			<div className="factova-logo">
				{ id > 0 && url && (
					<img src={ url } alt={ __( 'Current logo', 'factova' ) } />
				) }
				<MediaUpload
					allowedTypes={ [ 'image/png', 'image/jpeg' ] }
					value={ id }
					onSelect={ ( media ) =>
						onChange(
							Number( media.id ),
							media.sizes?.medium?.url || media.url
						)
					}
					render={ ( { open } ) => (
						<Button
							id="factova-logo"
							variant="secondary"
							onClick={ open }
						>
							{ id > 0
								? __( 'Change the logo', 'factova' )
								: __( 'Choose a logo', 'factova' ) }
						</Button>
					) }
				/>
				{ id > 0 && (
					<Button
						variant="link"
						isDestructive
						onClick={ () => onChange( 0, '' ) }
					>
						{ __( 'Remove', 'factova' ) }
					</Button>
				) }
			</div>
			{ warning && (
				<Notice status="warning" isDismissible={ false }>
					{ warning }
				</Notice>
			) }
		</BaseControl>
	);
}

/**
 * Whether the URL asks for the numbering section (#/settings/numbering).
 *
 * @return {boolean} Asked.
 */
const linkedToNumbering = () =>
	/^#\/?settings\/numbering\b/.test( window.location.hash );

export default function SettingsScreen() {
	const [ data, setData ] = useState( null );
	const [ values, setValues ] = useState( null );
	const [ mapping, setMapping ] = useState( null );
	const [ initial, setInitial ] = useState( '' );
	const [ savedValues, setSavedValues ] = useState( '' );
	const [ logoUrl, setLogoUrl ] = useState( '' );
	const [ logoProblem, setLogoProblem ] = useState( '' );
	// AUDITORIA BB-2: the logo whose check is awaited; answers about an earlier one are ignored.
	const logoAsked = useRef( 0 );
	const [ reviewed, setReviewed ] = useState( false );
	const [ mappingBusy, setMappingBusy ] = useState( false );
	const [ notice, setNotice ] = useState( null );
	const [ busy, setBusy ] = useState( false );
	const [ withdrawing, setWithdrawing ] = useState( false );
	const [ issuerBusy, setIssuerBusy ] = useState( false );
	const [ surchargeBusy, setSurchargeBusy ] = useState( false );
	// 0.2.8: «Advanced: invoice numbering» is opened or closed only by the merchant. Its first state
	// (open while the shared NIF question has no answer) is decided once, when the settings load:
	// deriving it from the answer closed the panel as soon as the merchant answered.
	const [ numberingOpen, setNumberingOpen ] = useState( null );

	const apply = ( response ) => {
		const map = initialMapping( response.mapping );
		setData( response );
		setValues( response.settings );
		setNumberingOpen( ( open ) =>
			null === open
				? 'boolean' !== typeof response.settings.other_systems ||
				  linkedToNumbering()
				: open
		);
		setSavedValues( JSON.stringify( response.settings ) );
		setMapping( map );
		// 0.2.8: rows preselected with their recommendation are something to save (saving = review).
		setInitial(
			JSON.stringify(
				mappingPayload( initialMapping( response.mapping, false ) )
			)
		);
		setLogoUrl( response.logo_url || '' );
		setLogoProblem( response.logo_problem || '' );
		setReviewed( false );
	};
	// RC-B1: arriving from «#/settings/numbering» (the Overview) scrolls to the open numbering panel.
	const loaded = !! data;
	useEffect( () => {
		if ( ! loaded || ! linkedToNumbering() ) {
			return;
		}
		const panel = document.querySelector( '.factova-numbering-panel' );
		if ( panel ) {
			panel.scrollIntoView( { block: 'start' } );
			panel.querySelector( 'button' )?.focus( { preventScroll: true } );
		}
	}, [ loaded ] );
	useEffect( () => {
		api( '/settings' ).then( apply, ( e ) =>
			setNotice( {
				status: 'error',
				text: errorText( e ),
				detail: errorDetail( e ),
			} )
		);
	}, [] );

	const mappingChanged =
		!! mapping && JSON.stringify( mappingPayload( mapping ) ) !== initial;
	const settingsChanged =
		!! values && JSON.stringify( values ) !== savedValues;
	const dirty = mappingChanged || settingsChanged;

	// Warn before leaving with unsaved changes.
	useEffect( () => {
		if ( ! dirty ) {
			return undefined;
		}
		const warn = ( event ) => {
			event.preventDefault();
			event.returnValue = '';
		};
		window.addEventListener( 'beforeunload', warn );
		return () => window.removeEventListener( 'beforeunload', warn );
	}, [ dirty ] );

	if ( ! data || ! values ) {
		return notice ? (
			<Notice
				status="error"
				isDismissible={ false }
				spokenMessage={ notice.text }
			>
				{ notice.text }
				<TechnicalDetails text={ notice.detail } />
			</Notice>
		) : (
			<Spinner />
		);
	}

	const set = ( key, value ) => setValues( { ...values, [ key ]: value } );
	const setIn = ( group, key, value ) =>
		setValues( {
			...values,
			[ group ]: { ...values[ group ], [ key ]: value },
		} );
	const done = ( text ) => {
		setNotice( { status: 'success', text } );
		announce( text );
		setBusy( false );
	};
	const failed = ( e ) => {
		setNotice( {
			status: 'error',
			text: errorText( e ),
			detail: errorDetail( e ),
		} );
		announce( errorText( e ) );
		setBusy( false );
	};

	// 0.2.8 (R8-B1): the other settings never send the tax mapping nor need the adviser box.
	const save = () => {
		setBusy( true );
		api( '/settings', { settings: values } ).then( ( r ) => {
			// Only the settings: an unsaved tax mapping stays on screen.
			setData( { ...data, ...r, mapping: data.mapping } );
			setValues( r.settings );
			setSavedValues( JSON.stringify( r.settings ) );
			done( __( 'Changes saved.', 'factova' ) );
		}, failed );
	};
	// The tax mapping is confirmed only with its own button (saving = reviewing: who and when).
	const saveMapping = () => {
		setMappingBusy( true );
		api( '/setup/fiscal', {
			...mappingPayload( mapping ),
			settings: {},
			reviewed,
		} )
			.then( () => api( '/settings' ) )
			.then(
				( r ) => {
					const map = initialMapping( r.mapping );
					setData( { ...data, mapping: r.mapping } );
					setMapping( map );
					setInitial(
						JSON.stringify(
							mappingPayload( initialMapping( r.mapping, false ) )
						)
					);
					setReviewed( false );
					setMappingBusy( false );
					done( __( 'Tax mapping saved and reviewed.', 'factova' ) );
				},
				( e ) => {
					setMappingBusy( false );
					failed( e );
				}
			);
	};
	const saveIssuer = ( value ) => {
		setIssuerBusy( true );
		api( '/settings/issuer', value ).then(
			( r ) => {
				// Only the issuer: other unsaved changes of the screen are kept.
				setData( { ...data, issuer: r.issuer } );
				setIssuerBusy( false );
				done( __( 'Issuer saved.', 'factova' ) );
			},
			( e ) => {
				setIssuerBusy( false );
				failed( e );
			}
		);
	};
	const saveSurcharge = ( enabled ) => {
		setSurchargeBusy( true );
		api( '/settings/surcharge', { enabled } ).then(
			( r ) => {
				// Only the surcharge and the rates: other unsaved changes are kept.
				setData( {
					...data,
					surcharge: r.surcharge,
					mapping: r.mapping,
				} );
				setSurchargeBusy( false );
				done(
					enabled
						? __( 'Equivalence surcharge on.', 'factova' )
						: __( 'Equivalence surcharge off.', 'factova' )
				);
			},
			( e ) => {
				setSurchargeBusy( false );
				failed( e );
			}
		);
	};
	const withdraw = () => {
		api( '/consent/withdraw', {} ).then( () => {
			setWithdrawing( false );
			done(
				__(
					'Consent withdrawn: issuing and sending are paused.',
					'factova'
				)
			);
			api( '/settings' ).then( apply );
		}, failed );
	};

	return (
		<div className="factova-settings">
			{ notice && (
				<Notice
					status={ notice.status }
					onRemove={ () => setNotice( null ) }
					spokenMessage={ notice.text }
				>
					{ notice.text }
					<TechnicalDetails text={ notice.detail } />
				</Notice>
			) }
			<Panel>
				<PanelBody title={ __( 'Issuer', 'factova' ) } initialOpen>
					<p>
						{ __(
							'Who issues the invoices: NIF, name and tax address, printed on every invoice and sent to the AEAT.',
							'factova'
						) }
					</p>
					{ data.issuer ? (
						<IssuerEditor
							key={ JSON.stringify( data.issuer ) }
							issuer={ data.issuer }
							storeAddress={ data.issuer.store_address }
							busy={ issuerBusy }
							saveLabel={ __( 'Save the issuer', 'factova' ) }
							onSave={ saveIssuer }
						/>
					) : (
						<p>
							{ __(
								'There is no issuer yet: finish the setup, which takes it from the certificate.',
								'factova'
							) }{ ' ' }
							<a href={ config.setupUrl }>
								{ __( 'Finish the setup', 'factova' ) }
							</a>
						</p>
					) }
					{ config.caps?.certificate && (
						<p>
							<a href="#/certificate">
								{ __(
									'See or change the certificate',
									'factova'
								) }
							</a>
						</p>
					) }
				</PanelBody>
				<PanelBody
					title={ __( 'When the invoice is made', 'factova' ) }
					initialOpen
				>
					<fieldset>
						<legend className="screen-reader-text">
							{ __(
								'Order statuses that issue the invoice',
								'factova'
							) }
						</legend>
						{ statusOptions().map( ( option ) => (
							<CheckboxControl
								__nextHasNoMarginBottom
								key={ option.value }
								label={ option.label }
								checked={ values.issue_statuses.includes(
									option.value
								) }
								onChange={ ( on ) =>
									set(
										'issue_statuses',
										on
											? [
													...values.issue_statuses,
													option.value,
											  ]
											: values.issue_statuses.filter(
													( s ) => s !== option.value
											  )
									)
								}
							/>
						) ) }
						<IssueStatusesHelp />
						<IssueFromField
							value={ values.issue_from || data.issue_from }
							max={
								data.issue_from_locked
									? data.issue_from
									: data.today
							}
							locked={ !! data.issue_from_locked }
							heldDays={ data.held_days }
							confirmed={ !! values.confirm_issue_from }
							onChange={ ( v ) =>
								setValues( {
									...values,
									issue_from: v,
									confirm_issue_from: false,
								} )
							}
							onConfirm={ ( v ) =>
								set( 'confirm_issue_from', v )
							}
						/>
					</fieldset>
					<ToggleControl
						__nextHasNoMarginBottom
						label={ __(
							'Retail sales (simplified invoices up to 3,000 € instead of 400 €)',
							'factova'
						) }
						checked={ !! values.retail }
						onChange={ ( v ) => set( 'retail', v ) }
					/>
					<RetailHelp retail={ !! values.retail } />
					<TaxIdWhen retail={ !! values.retail } />
				</PanelBody>

				<PanelBody title={ __( 'Taxes', 'factova' ) } initialOpen>
					<OutsideVatHelp
						states={ data.outside_vat_taxed || [] }
						taxBasedOn={ data.tax_based_on }
						held={ data.outside_vat_held || 0 }
					/>
					<MappingEditor
						mapping={ data.mapping }
						codes={ data.codes }
						values={ mapping }
						onChange={ setMapping }
					/>
					{ mappingChanged && (
						<CheckboxControl
							__nextHasNoMarginBottom
							className="factova-important"
							label={ __(
								'I have reviewed this tax configuration with my adviser; it is my responsibility.',
								'factova'
							) }
							checked={ reviewed }
							onChange={ setReviewed }
						/>
					) }
					<div className="factova-buttons">
						<Button
							variant="secondary"
							isBusy={ mappingBusy }
							disabled={
								mappingBusy || ! mappingChanged || ! reviewed
							}
							onClick={ saveMapping }
						>
							{ __( 'Save the tax mapping', 'factova' ) }
						</Button>
						{ mappingChanged && ! reviewed && (
							<span className="description">
								{ __(
									'Tick the box that you reviewed it with your adviser to save it.',
									'factova'
								) }
							</span>
						) }
					</div>
				</PanelBody>

				<PanelBody
					title={ __( 'Equivalence surcharge', 'factova' ) }
					initialOpen={ false }
				>
					<p className="description">
						{ __(
							'For shops that sell to retailers under the equivalence surcharge (recargo de equivalencia). When it is on, Factova adds to WooCommerce the surcharge rates paired with your VAT rates (5.2 % with 21 %, 1.4 % with 10 % and 0.5 % with 4 %). Then tick «under the equivalence surcharge» in the profile of each of those customers (Users > the customer): only their orders carry the surcharge, always with a complete invoice. If you do not sell to such retailers, leave it off.',
							'factova'
						) }
					</p>
					<p>
						{ data.surcharge?.enabled
							? sprintf(
									/* translators: %d: number of customers. */
									__(
										'On. Customers under the surcharge: %d.',
										'factova'
									),
									data.surcharge.customers
							  )
							: __( 'Off.', 'factova' ) }
					</p>
					<Button
						variant="secondary"
						isBusy={ surchargeBusy }
						disabled={ surchargeBusy }
						onClick={ () =>
							saveSurcharge( ! data.surcharge?.enabled )
						}
					>
						{ data.surcharge?.enabled
							? __( 'Turn the surcharge off', 'factova' )
							: __( 'Turn the surcharge on', 'factova' ) }
					</Button>
					{ data.surcharge?.enabled && (
						<p className="description">
							{ __(
								'Turning it off removes the surcharge rates from WooCommerce. Invoices already issued do not change.',
								'factova'
							) }
						</p>
					) }
				</PanelBody>

				<PanelBody
					title={ __( 'EU VAT numbers (VIES)', 'factova' ) }
					initialOpen={ false }
				>
					<p className="description">
						{ __(
							'Optional. When enabled, the EU VAT numbers typed in the checkout are sent to the VIES service of the European Commission to check them (external service).',
							'factova'
						) }
					</p>
					<ToggleControl
						__nextHasNoMarginBottom
						label={ __(
							'Check EU VAT numbers with VIES',
							'factova'
						) }
						checked={ !! values.vies_enabled }
						onChange={ ( v ) => set( 'vies_enabled', v ) }
					/>
					<ToggleControl
						__nextHasNoMarginBottom
						label={ __(
							'Remove Spanish VAT in the cart when VIES validates the number (intra-Community supply)',
							'factova'
						) }
						checked={ !! values.vies_exemption }
						disabled={ ! values.vies_enabled }
						onChange={ ( v ) => set( 'vies_exemption', v ) }
					/>
					<ToggleControl
						__nextHasNoMarginBottom
						label={ __(
							'Send my own VAT number to VIES to get a consultation number for each check',
							'factova'
						) }
						checked={ !! values.vies_requester }
						disabled={ ! values.vies_enabled }
						onChange={ ( v ) => set( 'vies_requester', v ) }
					/>
				</PanelBody>

				<PanelBody
					title={ __( 'Look of the PDF', 'factova' ) }
					initialOpen
				>
					<RadioControl
						label={ __( 'Template', 'factova' ) }
						selected={ values.pdf.template }
						options={ [
							{
								value: 'classic',
								label: __( 'Classic', 'factova' ),
							},
							{
								value: 'modern',
								label: __( 'Modern', 'factova' ),
							},
						] }
						onChange={ ( v ) => setIn( 'pdf', 'template', v ) }
					/>
					<LogoPicker
						id={ Number( values.pdf.logo_id ) || 0 }
						url={ logoUrl }
						problem={ logoProblem }
						onChange={ ( id, url ) => {
							setLogoUrl( url );
							setLogoProblem( '' );
							// AUDITORIA AA-6: say at once whether the PDF can use it.
							logoAsked.current = id;
							if ( id > 0 ) {
								api( '/settings/logo/' + id ).then(
									( r ) => {
										if ( logoAsked.current === id ) {
											setLogoProblem( r.problem || '' );
										}
									},
									() => {}
								);
							}
							setIn( 'pdf', 'logo_id', id );
						} }
					/>
					<BaseControl
						__nextHasNoMarginBottom
						id="factova-accent"
						label={ __( 'Colour of the PDF headers', 'factova' ) }
					>
						<ColorPalette
							colors={ ACCENTS() }
							value={ values.pdf.accent }
							clearable={ false }
							onChange={ ( v ) =>
								setIn( 'pdf', 'accent', v || '#1d2327' )
							}
						/>
					</BaseControl>
					<TextControl
						__nextHasNoMarginBottom
						label={ __(
							'Text at the foot of the invoice (optional)',
							'factova'
						) }
						help={ __(
							'For example: the registration data of your company in the Commercial Register, or your customer service hours.',
							'factova'
						) }
						value={ values.pdf.footer }
						onChange={ ( v ) => setIn( 'pdf', 'footer', v ) }
					/>
					<TextControl
						__nextHasNoMarginBottom
						label={ __(
							'Description of the operation on the invoices',
							'factova'
						) }
						value={ values.description }
						onChange={ ( v ) => set( 'description', v ) }
					/>
				</PanelBody>

				<PanelBody
					title={ __( 'Email alerts', 'factova' ) }
					initialOpen={ false }
				>
					<ToggleControl
						__nextHasNoMarginBottom
						label={ __(
							'Send alerts by email (at most one per type and hour)',
							'factova'
						) }
						checked={ false !== values.alerts?.enabled }
						onChange={ ( v ) => setIn( 'alerts', 'enabled', v ) }
					/>
					<TextControl
						__nextHasNoMarginBottom
						type="text"
						label={ __( 'Recipients', 'factova' ) }
						help={ __(
							'Emails separated by commas. Empty: the site administrator.',
							'factova'
						) }
						value={ values.alerts?.emails || '' }
						onChange={ ( v ) => setIn( 'alerts', 'emails', v ) }
					/>
				</PanelBody>

				<PanelBody
					title={ __( 'Advanced: invoice numbering', 'factova' ) }
					className="factova-numbering-panel"
					opened={ !! numberingOpen }
					onToggle={ () => setNumberingOpen( ! numberingOpen ) }
				>
					<SharedNifQuestion
						value={ values.other_systems ?? null }
						series={ values.series }
						saveLabel={ __( 'Save the changes', 'factova' ) }
						pending={ settingsChanged }
						onChange={ ( other, series ) =>
							setValues( {
								...values,
								other_systems: other,
								series,
							} )
						}
					/>
					<Notice status="info" isDismissible={ false }>
						{ __(
							'Changing it is optional. Numbers already issued never change; the change applies from the next invoice.',
							'factova'
						) }
					</Notice>
					<details className="factova-help-toggle">
						<summary>
							{ __( 'How do I write the format?', 'factova' ) }
						</summary>
						<p>
							{ __(
								'{YYYY} = year with 4 digits · {YY} = year with 2 digits · {NUM:6} = number with 6 digits (000001). The format must start with the prefix.',
								'factova'
							) }
						</p>
					</details>
					{ Object.entries( values.series ).map(
						( [ kind, pair ] ) => (
							<div className="factova-series" key={ kind }>
								<h4>{ seriesLabels()[ kind ] }</h4>
								<div className="factova-row">
									<TextControl
										__nextHasNoMarginBottom
										label={ __( 'Prefix', 'factova' ) }
										value={ pair[ 0 ] }
										onChange={ ( v ) =>
											setIn( 'series', kind, [
												v.toUpperCase(),
												pair[ 1 ],
											] )
										}
									/>
									<TextControl
										__nextHasNoMarginBottom
										label={ __( 'Format', 'factova' ) }
										value={ pair[ 1 ] }
										onChange={ ( v ) =>
											setIn( 'series', kind, [
												pair[ 0 ],
												v,
											] )
										}
									/>
								</div>
								<p className="description">
									{ sprintf(
										/* translators: %s: example number. */
										__( 'Example: %s', 'factova' ),
										seriesExample( pair[ 1 ] )
									) }
								</p>
							</div>
						)
					) }
				</PanelBody>

				<PanelBody
					title={ __( 'Connection with the AEAT', 'factova' ) }
					initialOpen={ false }
				>
					<p>
						{ sprintf(
							/* translators: %s: Test or Production. */
							__( 'Environment: %s.', 'factova' ),
							environmentLabel( values.environment )
						) }
					</p>
					{ 'production' !== values.environment &&
						true === values.issuing_enabled &&
						data.consent && (
							<p>
								<GoLiveButton variant="secondary" />
							</p>
						) }
					{ config.caps?.certificate && (
						<p>
							<a href="#/certificate">
								{ __(
									'See or change the certificate',
									'factova'
								) }
							</a>
						</p>
					) }
					<h4>{ __( 'Consent to send to the AEAT', 'factova' ) }</h4>
					{ data.consent ? (
						<>
							<p>
								{ sprintf(
									/* translators: 1: local date and time, 2: Test or Production. */
									__(
										'You gave your consent on %1$s (%2$s environment).',
										'factova'
									),
									formatGmt( data.consent.given_at_gmt ),
									environmentLabel( data.consent.environment )
								) }
							</p>
							<Button
								variant="secondary"
								isDestructive
								onClick={ () => setWithdrawing( true ) }
							>
								{ __( 'Withdraw the consent', 'factova' ) }
							</Button>
						</>
					) : (
						<p>
							{ __(
								'Not given. Complete the setup to give it.',
								'factova'
							) }
						</p>
					) }
				</PanelBody>
			</Panel>

			{ applyFilters( 'factova.admin.settingsSections', [] ).map(
				( section ) => (
					<section className="factova-section" key={ section.id }>
						<h3>{ section.title }</h3>
						{ section.render ? (
							<section.render settings={ values } />
						) : null }
					</section>
				)
			) }
			<Slot
				name="FactovaSettingsAfter"
				fillProps={ { settings: values } }
			/>

			<div className="factova-savebar">
				{ mappingChanged && (
					<span className="description">
						{ __(
							'The tax mapping has changes: it is saved with its own button in Taxes.',
							'factova'
						) }
					</span>
				) }
				{ ! settingsChanged && (
					<span className="description">
						{ __( 'No unsaved changes.', 'factova' ) }
					</span>
				) }
				<Button
					variant="primary"
					isBusy={ busy }
					disabled={
						busy ||
						! settingsChanged ||
						( leftOut(
							data.held_days,
							values.issue_from || data.issue_from
						) > 0 &&
							! values.confirm_issue_from )
					}
					onClick={ save }
				>
					{ __( 'Save the changes', 'factova' ) }
				</Button>
			</div>

			{ withdrawing && (
				<Modal
					title={ __( 'Withdraw the consent?', 'factova' ) }
					onRequestClose={ () => setWithdrawing( false ) }
				>
					<p>
						{ __(
							'In the VERI*FACTU mode a system that issues invoices without sending them is not compliant, so withdrawing the consent pauses both sending and issuing. Orders will stay pending until you give it again in the setup.',
							'factova'
						) }
					</p>
					<Button
						variant="primary"
						isDestructive
						onClick={ withdraw }
					>
						{ __( 'Withdraw and pause', 'factova' ) }
					</Button>{ ' ' }
					<Button
						variant="tertiary"
						onClick={ () => setWithdrawing( false ) }
					>
						{ __( 'Cancel', 'factova' ) }
					</Button>
				</Modal>
			) }
		</div>
	);
}
