/**
 * Forms that create records: manual invoice, F3, corrective invoice and correction (subsanación).
 * Every one ends with an explicit confirmation, because a record can never be undone.
 */
import {
	Button,
	CheckboxControl,
	Modal,
	Notice,
	RadioControl,
	SelectControl,
	Spinner,
	TextControl,
	TextareaControl,
} from '@wordpress/components';
import { useEffect, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import {
	announce,
	api,
	config,
	errorDetail,
	errorText,
	formatDate,
	money,
} from '../api';
import TechnicalDetails from './details';
import { AddressFields } from './issuer';
import { codeLabel } from './mapping';

/**
 * Cents from a typed amount (accepts comma or dot).
 *
 * @param {string} value Amount.
 * @return {number} Cents.
 */
export const toCents = ( value ) => {
	const text = String( value ).trim();
	const normal = text.includes( ',' )
		? text.replace( /\./g, '' ).replace( ',', '.' )
		: text;
	return Math.round( parseFloat( normal ) * 100 ) || 0;
};

/**
 * «21» or «5,2» from «21.00» (for labels that already carry the % sign).
 *
 * @param {string|number|null} rate Rate.
 * @return {string} Number.
 */
export const rateNumber = ( rate ) =>
	new Intl.NumberFormat( config.locale || 'es-ES', {
		maximumFractionDigits: 2,
	} ).format( Number( rate ) || 0 );

/**
 * Country select (UX M13): names from WooCommerce instead of an ISO code typed by hand.
 *
 * @param {Object}   props          Props.
 * @param {string}   props.value    ISO code.
 * @param {Function} props.onChange Change.
 */
function CountrySelect( { value, onChange } ) {
	const countries = config.countries || {};
	const options = Object.entries( countries ).map( ( [ code, name ] ) => ( {
		value: code,
		label: name,
	} ) );
	if ( options.length === 0 ) {
		return (
			<TextControl
				__nextHasNoMarginBottom
				label={ __( 'Country (ISO code)', 'factova' ) }
				value={ value }
				maxLength={ 2 }
				onChange={ ( v ) => onChange( v.toUpperCase() ) }
			/>
		);
	}
	return (
		<SelectControl
			__nextHasNoMarginBottom
			label={ __( 'Country', 'factova' ) }
			value={ value }
			options={ options }
			onChange={ onChange }
		/>
	);
}

const Recipient = ( { value, onChange, required } ) => (
	<fieldset className="factova-fieldset">
		<legend>
			{ required
				? __( 'Customer', 'factova' )
				: __( 'Customer (optional)', 'factova' ) }
		</legend>
		{ ! required && (
			<p className="description">
				{ sprintf(
					/* translators: %s: limit of the simplified invoice, e.g. 400,00 €. */
					__(
						'If you leave it empty, it will be a simplified invoice (ticket), only possible up to %s. If the customer is a company or self-employed and needs to deduct the VAT, fill it in.',
						'factova'
					),
					money( config.f2Limit || 40000 )
				) }
			</p>
		) }
		<TextControl
			__nextHasNoMarginBottom
			label={ __( 'Name or company name', 'factova' ) }
			value={ value.name }
			onChange={ ( v ) => onChange( { ...value, name: v } ) }
		/>
		<TextControl
			__nextHasNoMarginBottom
			label={ __( 'Tax ID (NIF, NIE, CIF or EU VAT number)', 'factova' ) }
			value={ value.tax_id }
			onChange={ ( v ) =>
				onChange( { ...value, tax_id: v.toUpperCase() } )
			}
		/>
		<CountrySelect
			value={ value.country }
			onChange={ ( v ) => onChange( { ...value, country: v } ) }
		/>
		{ /* 0.2.8 (B-2): the address of the customer, printed on the complete invoice (art. 6.1.e). */ }
		{ ( '' !== value.name || '' !== value.tax_id ) && (
			<>
				<p className="description">
					{ __(
						'Address of the customer: a complete invoice to a business or professional must show it.',
						'factova'
					) }
				</p>
				<AddressFields
					value={ {
						line1: '',
						line2: '',
						postcode: '',
						city: '',
						province: '',
						...( value.address || {} ),
					} }
					onChange={ ( address ) =>
						onChange( { ...value, address } )
					}
				/>
			</>
		) }
	</fieldset>
);

const Confirm = ( { label, value, onChange, disabled, help } ) => (
	<TextControl
		__nextHasNoMarginBottom
		className="factova-confirm"
		label={ label }
		help={ help }
		value={ value }
		disabled={ disabled }
		autoComplete="off"
		onChange={ onChange }
	/>
);

/**
 * Shared shell: error, busy button and the success message. In a modal (forms opened from the list)
 * or inline (forms opened from the detail of an invoice, so there is never a modal over a modal,
 * UX M10).
 *
 * @param {Object}   props          Props.
 * @param {string}   props.title    Title.
 * @param {Function} props.onClose  Close.
 * @param {Function} props.onSubmit Returns the promise of the request.
 * @param {boolean}  props.ready    Whether the button is enabled.
 * @param {string}   props.button   Button label.
 * @param {boolean}  [props.inline] Render inside the current modal.
 * @param {Object}   props.children Fields.
 */
function FormModal( {
	title,
	onClose,
	onSubmit,
	ready,
	button,
	inline = false,
	children,
} ) {
	const [ busy, setBusy ] = useState( false );
	const [ error, setError ] = useState( null );
	const [ done, setDone ] = useState( null );
	const submit = () => {
		setBusy( true );
		setError( null );
		onSubmit().then(
			( r ) => {
				const text = sprintf(
					/* translators: %s: invoice number. */
					__(
						'Record created for invoice %s. It will be sent to the AEAT automatically.',
						'factova'
					),
					r.number
				);
				setDone( text );
				announce( text );
				setBusy( false );
			},
			( e ) => {
				setError( { text: errorText( e ), detail: errorDetail( e ) } );
				announce( errorText( e ) );
				setBusy( false );
			}
		);
	};
	const body = (
		<>
			{ error && (
				<Notice
					status="error"
					isDismissible={ false }
					spokenMessage={ error.text }
				>
					{ error.text }
					<TechnicalDetails text={ error.detail } />
				</Notice>
			) }
			{ done ? (
				<>
					<Notice status="success" isDismissible={ false }>
						{ done }
					</Notice>
					<Button variant="primary" onClick={ onClose }>
						{ inline
							? __( 'Back to the invoice', 'factova' )
							: __( 'Close', 'factova' ) }
					</Button>
				</>
			) : (
				<div className="factova-form">
					{ children }
					<p className="description">
						{ __(
							'This creates a billing record that will be sent to the AEAT and can never be changed or deleted.',
							'factova'
						) }
					</p>
					<Button
						variant="primary"
						isBusy={ busy }
						disabled={ busy || ! ready }
						onClick={ submit }
					>
						{ button }
					</Button>{ ' ' }
					<Button variant="tertiary" onClick={ onClose }>
						{ inline
							? __( 'Back to the invoice', 'factova' )
							: __( 'Cancel', 'factova' ) }
					</Button>
				</div>
			) }
		</>
	);
	if ( inline ) {
		return (
			<section className="factova-inline-form" aria-label={ title }>
				<Button
					variant="link"
					className="factova-back"
					onClick={ onClose }
				>
					{ __( '← Back to the invoice', 'factova' ) }
				</Button>
				<h3>{ title }</h3>
				{ body }
			</section>
		);
	}
	return (
		<Modal title={ title } onRequestClose={ onClose } size="large">
			{ body }
		</Modal>
	);
}

export function ManualForm( { onClose } ) {
	const [ rates, setRates ] = useState( null );
	const [ lines, setLines ] = useState( [
		{ description: '', quantity: '1', unit: '', rate_id: '' },
	] );
	const [ recipient, setRecipient ] = useState( {
		name: '',
		tax_id: '',
		country: 'ES',
	} );
	// UX M13: the description of the Settings, ready to edit.
	const [ description, setDescription ] = useState(
		config.description || ''
	);
	const [ checked, setChecked ] = useState( false );

	const [ issuers, setIssuers ] = useState( [] );
	const [ issuerId, setIssuerId ] = useState( '' );

	useEffect( () => {
		api( '/rates' ).then( setRates, () => setRates( [] ) );
		api( '/issuers' ).then( setIssuers, () => setIssuers( [] ) );
	}, [] );

	if ( ! rates ) {
		return (
			<Modal
				title={ __( 'New manual invoice', 'factova' ) }
				onRequestClose={ onClose }
			>
				<Spinner />
			</Modal>
		);
	}
	const rateOf = ( id ) =>
		rates.find( ( r ) => String( r.id ) === String( id ) );
	let base = 0;
	let tax = 0;
	lines.forEach( ( l ) => {
		const rate = rateOf( l.rate_id );
		const lineBase = Math.round(
			toCents( l.unit ) * ( parseFloat( l.quantity ) || 0 )
		);
		base += lineBase;
		tax += Math.round(
			( lineBase * ( rate ? parseFloat( rate.rate ) : 0 ) ) / 100
		);
	} );
	const total = base + tax;
	const setLine = ( i, key, value ) => {
		setChecked( false ); // Any change asks for the total to be checked again.
		setLines(
			lines.map( ( l, j ) => ( i === j ? { ...l, [ key ]: value } : l ) )
		);
	};
	const hasRecipient = '' !== recipient.name || '' !== recipient.tax_id;

	return (
		<FormModal
			title={ __( 'New manual invoice', 'factova' ) }
			onClose={ onClose }
			button={ __( 'Issue the invoice', 'factova' ) }
			ready={ checked && total > 0 && '' !== description.trim() }
			onSubmit={ () =>
				api( '/invoices/manual', {
					lines: lines.map( ( l ) => ( {
						description: l.description,
						quantity: parseFloat( l.quantity ) || 0,
						unit_cents: toCents( l.unit ),
						rate_id: Number( l.rate_id ),
					} ) ),
					recipient: hasRecipient ? recipient : null,
					...( issuerId ? { issuer_id: Number( issuerId ) } : {} ),
					description,
					// UX A7: the total the merchant saw and confirmed; the server checks it matches.
					confirm_total: total,
				} )
			}
		>
			{ rates.length === 0 && (
				<Notice status="warning" isDismissible={ false }>
					{ __(
						'There is no reviewed tax rate: review the tax mapping in Settings first.',
						'factova'
					) }
				</Notice>
			) }
			{ lines.map( ( line, i ) => (
				<fieldset className="factova-fieldset factova-row" key={ i }>
					<legend>
						{ sprintf(
							/* translators: %d: line number. */ __(
								'Line %d',
								'factova'
							),
							i + 1
						) }
					</legend>
					<TextControl
						__nextHasNoMarginBottom
						label={ __( 'Concept', 'factova' ) }
						value={ line.description }
						onChange={ ( v ) => setLine( i, 'description', v ) }
					/>
					<TextControl
						__nextHasNoMarginBottom
						type="number"
						min="0"
						step="any"
						label={ __( 'Quantity', 'factova' ) }
						value={ line.quantity }
						onChange={ ( v ) => setLine( i, 'quantity', v ) }
					/>
					<TextControl
						__nextHasNoMarginBottom
						label={ __( 'Unit price without tax (€)', 'factova' ) }
						placeholder="0,00"
						value={ line.unit }
						onChange={ ( v ) => setLine( i, 'unit', v ) }
					/>
					<SelectControl
						__nextHasNoMarginBottom
						label={ __( 'Tax rate', 'factova' ) }
						value={ line.rate_id }
						options={ [
							{ value: '', label: __( 'Choose…', 'factova' ) },
							...rates.map( ( r ) => ( {
								value: String( r.id ),
								label:
									r.name +
									' (' +
									rateNumber( r.rate ) +
									' %)',
							} ) ),
						] }
						onChange={ ( v ) => setLine( i, 'rate_id', v ) }
					/>
				</fieldset>
			) ) }
			<Button
				variant="secondary"
				onClick={ () => {
					setChecked( false );
					setLines( [
						...lines,
						{
							description: '',
							quantity: '1',
							unit: '',
							rate_id: '',
						},
					] );
				} }
			>
				{ __( 'Add a line', 'factova' ) }
			</Button>
			{ issuers.length > 1 && (
				<SelectControl
					__nextHasNoMarginBottom
					label={ __(
						'Issuer (company or self-employed)',
						'factova'
					) }
					value={ issuerId }
					options={ [
						{ value: '', label: __( 'Main issuer', 'factova' ) },
						...issuers.map( ( i ) => ( {
							value: String( i.id ),
							label: i.name + ' (' + i.nif + ')',
						} ) ),
					] }
					onChange={ setIssuerId }
				/>
			) }
			<Recipient
				value={ recipient }
				onChange={ setRecipient }
				required={ false }
			/>
			<TextControl
				__nextHasNoMarginBottom
				label={ __( 'Description of the operation', 'factova' ) }
				help={ __(
					'It is printed on the invoice and sent to the AEAT. It comes from Settings; change it here if this sale is different.',
					'factova'
				) }
				value={ description }
				onChange={ setDescription }
			/>
			<div className="factova-summary" aria-live="polite">
				<strong>{ __( 'You are going to issue:', 'factova' ) }</strong>{ ' ' }
				{ sprintf(
					/* translators: 1: number of lines, 2: base, 3: tax, 4: total. */
					__(
						'%1$d line(s) · Base %2$s · Tax %3$s · Total %4$s',
						'factova'
					),
					lines.length,
					money( base ),
					money( tax ),
					money( total )
				) }
			</div>
			<CheckboxControl
				__nextHasNoMarginBottom
				className="factova-important"
				label={ sprintf(
					/* translators: %s: total of the invoice. */
					__(
						'I have checked the amounts: the total is %s. This invoice will be sent to the AEAT and cannot be deleted.',
						'factova'
					),
					money( total )
				) }
				checked={ checked }
				onChange={ setChecked }
			/>
		</FormModal>
	);
}

export function SubstituteForm( { onClose } ) {
	const [ list, setList ] = useState( null );
	const [ chosen, setChosen ] = useState( [] );
	const [ search, setSearch ] = useState( '' );
	const [ recipient, setRecipient ] = useState( {
		name: '',
		tax_id: '',
		country: 'ES',
	} );
	const [ description, setDescription ] = useState(
		config.description || ''
	);
	const [ confirm, setConfirm ] = useState( '' );
	useEffect( () => {
		api( '/invoices?type=F2&per_page=100' ).then(
			( r ) =>
				setList(
					r.items.filter( ( i ) => i.last_kind !== 'anulacion' )
				),
			() => setList( [] )
		);
	}, [] );
	if ( ! list ) {
		return (
			<Modal
				title={ __(
					'Turn tickets into a complete invoice (F3)',
					'factova'
				) }
				onRequestClose={ onClose }
			>
				<Spinner />
			</Modal>
		);
	}
	const first = list.find( ( i ) => i.id === chosen[ 0 ] );
	const needle = search.trim().toLowerCase();
	const shown = needle
		? list.filter(
				( i ) =>
					chosen.includes( i.id ) ||
					String( i.number ).toLowerCase().includes( needle ) ||
					String( i.order_id || '' ).includes( needle )
		  )
		: list;
	const selectedTotal = list
		.filter( ( i ) => chosen.includes( i.id ) )
		.reduce( ( s, i ) => s + Number( i.total ), 0 );
	return (
		<FormModal
			title={ __(
				'Turn tickets into a complete invoice (F3)',
				'factova'
			) }
			onClose={ onClose }
			button={ __( 'Issue the replacing invoice', 'factova' ) }
			ready={
				!! first &&
				confirm.trim() === first.number &&
				'' !== description.trim()
			}
			onSubmit={ () =>
				api( '/invoices/substitute', {
					invoice_ids: chosen,
					recipient,
					description,
					confirm_number: confirm,
				} )
			}
		>
			<p>
				{ __(
					'A complete invoice (F3) replaces one or more simplified invoices when the customer asks for their tax data afterwards. Corrective R5 invoices of those tickets are deducted.',
					'factova'
				) }
			</p>
			<fieldset className="factova-fieldset">
				<legend>
					{ __( 'Simplified invoices to replace', 'factova' ) }
				</legend>
				{ list.length === 0 ? (
					<p>{ __( 'No simplified invoices.', 'factova' ) }</p>
				) : (
					<TextControl
						__nextHasNoMarginBottom
						type="search"
						label={ __( 'Search by number or order', 'factova' ) }
						value={ search }
						onChange={ setSearch }
					/>
				) }
				{ shown.map( ( item ) => (
					<CheckboxControl
						__nextHasNoMarginBottom
						key={ item.id }
						label={
							item.number +
							' · ' +
							formatDate( item.issue_date ) +
							' · ' +
							money( item.total )
						}
						checked={ chosen.includes( item.id ) }
						onChange={ ( on ) =>
							setChosen(
								on
									? [ ...chosen, item.id ]
									: chosen.filter( ( id ) => id !== item.id )
							)
						}
					/>
				) ) }
				{ chosen.length > 0 && (
					<p aria-live="polite">
						{ sprintf(
							/* translators: 1: number of tickets, 2: total. */
							__( 'Chosen: %1$d · Total %2$s', 'factova' ),
							chosen.length,
							money( selectedTotal )
						) }
					</p>
				) }
			</fieldset>
			<Recipient value={ recipient } onChange={ setRecipient } required />
			<TextControl
				__nextHasNoMarginBottom
				label={ __( 'Description of the operation', 'factova' ) }
				value={ description }
				onChange={ setDescription }
			/>
			<Confirm
				label={ __(
					'Type the number of the first ticket chosen to confirm',
					'factova'
				) }
				help={
					first
						? sprintf(
								/* translators: %s: invoice number. */
								__( 'Type %s', 'factova' ),
								first.number
						  )
						: __( 'Choose at least one ticket above.', 'factova' )
				}
				disabled={ ! first }
				value={ confirm }
				onChange={ setConfirm }
			/>
		</FormModal>
	);
}

export function RectifyForm( { invoice, onClose, inline = false } ) {
	const simplified = 'F2' === invoice.type;
	const [ type, setType ] = useState( simplified ? 'R5' : 'R1' );
	const [ mode, setMode ] = useState( 'I' );
	const [ reason, setReason ] = useState( '' );
	const [ amounts, setAmounts ] = useState( {} );
	const [ confirm, setConfirm ] = useState( '' );
	const typeOptions = simplified
		? [
				{
					value: 'R5',
					label: __(
						'R5 – correction of a simplified invoice',
						'factova'
					),
				},
		  ]
		: [
				{
					value: 'R1',
					label: __(
						'R1 – error in law or art. 80.One, Two and Six of the VAT Law (returns, discounts)',
						'factova'
					),
				},
				{
					value: 'R2',
					label: __(
						'R2 – art. 80.Three (insolvency proceedings of the customer)',
						'factova'
					),
				},
				{
					value: 'R3',
					label: __( 'R3 – art. 80.Four (bad debts)', 'factova' ),
				},
				{ value: 'R4', label: __( 'R4 – other causes', 'factova' ) },
		  ];
	const baseLabel =
		'I' === mode
			? /* translators: 1: rate, 2: original base. */ __(
					'Change of the base at %1$s %% (original base %2$s), €',
					'factova'
			  )
			: /* translators: 1: rate, 2: original base. */ __(
					'Corrected base at %1$s %% (original base %2$s), €',
					'factova'
			  );
	const lines = {};
	invoice.taxes.forEach( ( t ) => {
		const typed = amounts[ t.id ];
		if ( undefined !== typed && '' !== typed ) {
			lines[ t.id ] = toCents( typed );
		}
	} );
	return (
		<FormModal
			inline={ inline }
			title={ sprintf(
				/* translators: %s: invoice number. */ __(
					'Corrective invoice of %s',
					'factova'
				),
				invoice.number
			) }
			onClose={ onClose }
			button={ __( 'Issue the corrective invoice', 'factova' ) }
			ready={
				confirm.trim() === invoice.number &&
				'' !== reason.trim() &&
				Object.keys( lines ).length > 0
			}
			onSubmit={ () =>
				api( '/invoices/' + invoice.id + '/rectify', {
					type,
					mode,
					reason,
					lines,
					confirm_number: confirm,
				} )
			}
		>
			<SelectControl
				__nextHasNoMarginBottom
				label={ __( 'Type', 'factova' ) }
				value={ type }
				options={ typeOptions }
				onChange={ setType }
			/>
			<RadioControl
				label={ __( 'Method', 'factova' ) }
				selected={ mode }
				options={ [
					{
						value: 'I',
						label: __(
							'By differences: enter only what changes (negative to reduce)',
							'factova'
						),
					},
					{
						value: 'S',
						label: __(
							'By substitution: enter the whole corrected base of each line',
							'factova'
						),
					},
				] }
				onChange={ setMode }
			/>
			<TextareaControl
				__nextHasNoMarginBottom
				label={ __( 'Reason (printed on the invoice)', 'factova' ) }
				value={ reason }
				onChange={ setReason }
			/>
			{ invoice.taxes.map( ( t ) => (
				<TextControl
					__nextHasNoMarginBottom
					key={ t.id }
					label={ sprintf(
						baseLabel,
						rateNumber( t.tipo ?? '0' ),
						money( t.base )
					) }
					value={ amounts[ t.id ] ?? '' }
					onChange={ ( v ) =>
						setAmounts( { ...amounts, [ t.id ]: v } )
					}
				/>
			) ) }
			<p className="description">
				{ __(
					'The tax amount of each line is calculated with its rate.',
					'factova'
				) }
			</p>
			<Confirm
				label={ sprintf(
					/* translators: %s: invoice number. */ __(
						'Type the invoice number (%s) to confirm',
						'factova'
					),
					invoice.number
				) }
				value={ confirm }
				onChange={ setConfirm }
			/>
		</FormModal>
	);
}

export function CorrectForm( { invoice, codes, onClose, inline = false } ) {
	const [ description, setDescription ] = useState( '' );
	const [ lines, setLines ] = useState( {} );
	const [ confirm, setConfirm ] = useState( '' );
	// 0.2.8 (PRUEBAS-PREPORTAL F-2): the customer, when the invoice has one.
	const party = invoice.recipient_party;
	const [ recipient, setRecipient ] = useState( {
		name: party?.name || '',
		tax_id: party?.tax_id || '',
		country: party?.country || 'ES',
	} );
	const recipientChanged =
		!! party &&
		!! invoice.recipient_correctable &&
		( recipient.name.trim() !== party.name ||
			recipient.tax_id.trim().toUpperCase() !== party.tax_id );
	const census = 1239 === invoice.last_error?.code;
	// AUDITORIA-0.2.8 M-2: another customer comes with its own address, never the previous one.
	const nifChanged =
		recipientChanged &&
		recipient.tax_id.trim().toUpperCase() !== party.tax_id;
	const [ address, setAddress ] = useState( {
		line1: '',
		line2: '',
		postcode: '',
		city: '',
		province: '',
	} );
	return (
		<FormModal
			inline={ inline }
			title={ sprintf(
				/* translators: %s: invoice number. */ __(
					'Correct the record of %s (subsanación)',
					'factova'
				),
				invoice.number
			) }
			onClose={ onClose }
			button={ __( 'Create the correction record', 'factova' ) }
			ready={
				confirm.trim() === invoice.number &&
				( '' !== description.trim() ||
					Object.keys( lines ).length > 0 ||
					recipientChanged )
			}
			onSubmit={ () =>
				api( '/invoices/' + invoice.id + '/correct', {
					description,
					lines,
					...( recipientChanged
						? {
								recipient: {
									...recipient,
									...( nifChanged ? { address } : {} ),
								},
						  }
						: {} ),
					confirm_number: confirm,
				} )
			}
		>
			<p>
				{ __(
					'A correction fixes data of the record that do not change the invoice: the description and the regime key, qualification or exemption of each line (and the customer, only while the AEAT has the invoice rejected). Amounts and number are corrected with a corrective invoice.',
					'factova'
				) }
			</p>
			{ invoice.last_error && (
				<Notice status="warning" isDismissible={ false }>
					{ sprintf(
						/* translators: 1: error code of the AEAT, 2: its text. */ __(
							'The AEAT answered: %1$d · %2$s',
							'factova'
						),
						invoice.last_error.code,
						invoice.last_error.text
					) }
				</Notice>
			) }
			{ party && invoice.recipient_correctable && (
				<fieldset className="factova-fieldset">
					<legend>{ __( 'Customer', 'factova' ) }</legend>
					<p className="description">
						{ census
							? __(
									'The AEAT does not find this NIF with this name in its census (error 1239). Ask your customer for the NIF and the name exactly as Hacienda has them (for companies, the company name; for self-employed people, surnames and name) and correct them here.',
									'factova'
							  )
							: __(
									'The AEAT has rejected this invoice, so its customer can still be corrected. Once the AEAT accepts it, a different customer or name needs a corrective invoice.',
									'factova'
							  ) }
					</p>
					<TextControl
						__nextHasNoMarginBottom
						label={ __(
							'Name or company name of the customer',
							'factova'
						) }
						value={ recipient.name }
						onChange={ ( v ) =>
							setRecipient( { ...recipient, name: v } )
						}
					/>
					<TextControl
						__nextHasNoMarginBottom
						label={ __( 'NIF of the customer', 'factova' ) }
						value={ recipient.tax_id }
						onChange={ ( v ) =>
							setRecipient( {
								...recipient,
								tax_id: v.toUpperCase(),
							} )
						}
					/>
					{ nifChanged && (
						<>
							<p className="description">
								{ __(
									'With another NIF the invoice no longer shows the address of the previous customer. Type the address of this customer (it is printed on the invoice; leave it empty if you do not have it).',
									'factova'
								) }
							</p>
							<AddressFields
								value={ address }
								onChange={ setAddress }
							/>
						</>
					) }
				</fieldset>
			) }
			<TextControl
				__nextHasNoMarginBottom
				label={ __(
					'New description of the operation (empty: unchanged)',
					'factova'
				) }
				value={ description }
				onChange={ setDescription }
			/>
			{ invoice.taxes.map( ( t, i ) => (
				<div className="factova-row" key={ t.id }>
					<SelectControl
						__nextHasNoMarginBottom
						label={ sprintf(
							/* translators: %s: rate. */ __(
								'Regime key of the line at %s %%',
								'factova'
							),
							rateNumber( t.tipo ?? '0' )
						) }
						value={
							lines[ i ]?.clave_regimen ?? t.clave_regimen ?? ''
						}
						options={ codes.regimes.map( ( c ) => ( {
							value: c,
							label: codeLabel( codes, 'regimes', c ),
						} ) ) }
						onChange={ ( v ) =>
							setLines( {
								...lines,
								[ i ]: {
									...( lines[ i ] || {} ),
									clave_regimen: v,
								},
							} )
						}
					/>
					<SelectControl
						__nextHasNoMarginBottom
						label={ sprintf(
							/* translators: %s: rate. */ __(
								'Qualification or exemption of the line at %s %%',
								'factova'
							),
							rateNumber( t.tipo ?? '0' )
						) }
						value={
							lines[ i ]?.choice ??
							( t.exencion
								? 'E:' + t.exencion
								: 'Q:' + t.calificacion )
						}
						options={ [
							...codes.qualifications.map( ( c ) => ( {
								value: 'Q:' + c,
								label: codeLabel( codes, 'qualifications', c ),
							} ) ),
							...codes.exemptions.map( ( c ) => ( {
								value: 'E:' + c,
								label: codeLabel( codes, 'exemptions', c ),
							} ) ),
						] }
						onChange={ ( v ) =>
							setLines( {
								...lines,
								[ i ]: {
									...( lines[ i ] || {} ),
									choice: v,
									calificacion: v.startsWith( 'Q:' )
										? v.slice( 2 )
										: '',
									exencion: v.startsWith( 'E:' )
										? v.slice( 2 )
										: '',
								},
							} )
						}
					/>
				</div>
			) ) }
			<Confirm
				label={ sprintf(
					/* translators: %s: invoice number. */ __(
						'Type the invoice number (%s) to confirm',
						'factova'
					),
					invoice.number
				) }
				value={ confirm }
				onChange={ setConfirm }
			/>
		</FormModal>
	);
}
