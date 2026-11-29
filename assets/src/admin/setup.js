/**
 * Setup wizard (ARCHITECTURE § 7.2): requirements, scope, certificate, issuer, environment, tax
 * configuration, consent and connection test. Since 0.2.8 the certificate comes before the issuer:
 * it gives the NIF and the name (except for a certificate of a third party). Until it is complete Factova makes no external call
 * and issues no invoice.
 */
import {
	Button,
	Card,
	CardBody,
	CheckboxControl,
	Notice,
	RadioControl,
	Spinner,
} from '@wordpress/components';
import { useEffect, useRef, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import {
	announce,
	api,
	config,
	errorDetail,
	errorText,
	formatGmt,
} from './api';
import CertificateForm, {
	CertificateHelp,
} from './components/certificate-form';
import TechnicalDetails from './components/details';
import { IrreversibleNotice } from './components/go-live';
import IssueStatusesHelp, { statusOptions } from './components/statuses';
import InvoicePluginsNotice from './components/invoice-plugins';
import IssueFromField, { leftOut } from './components/issue-from';
import IssuerEditor from './components/issuer';
import RetailHelp, { TaxIdWhen } from './components/retail';
import OutsideVatHelp from './components/territories';
import SharedNifQuestion, {
	ownPrefixes,
	prefixList,
	TestModeNote,
} from './components/shared-nif';
import MappingEditor, {
	initialMapping,
	mappingPayload,
	scenariosComplete,
} from './components/mapping';

const steps = () => [
	{ id: 'requirements', title: __( 'Requirements', 'factova' ) },
	{ id: 'scope', title: __( 'Scope', 'factova' ) },
	{ id: 'certificate', title: __( 'Certificate', 'factova' ) },
	{ id: 'issuer', title: __( 'Issuer', 'factova' ) },
	{ id: 'numbering', title: __( 'Invoice numbering', 'factova' ) },
	{ id: 'environment', title: __( 'Environment', 'factova' ) },
	{ id: 'fiscal', title: __( 'Tax configuration', 'factova' ) },
	{ id: 'consent', title: __( 'Consent', 'factova' ) },
	{ id: 'connection', title: __( 'Connection test', 'factova' ) },
];

const isDone = ( id, s ) =>
	( {
		requirements: s.requirements_ok,
		scope: Object.keys( s.scope_blocks ).length === 0,
		certificate: !! s.certificate,
		// 0.2.8: done once its tax address is complete (street, postcode, city).
		issuer: !! s.issuer?.address_complete,
		// 0.2.8 (punto 17): done once the shared NIF question has an answer (yes or no).
		numbering: !! s.numbering_answered,
		// UX M5: done once the merchant went past it (the tax step comes after it), never by default.
		environment: !! (
			s.environment_saved ||
			s.fiscal_reviewed ||
			s.consent
		),
		fiscal: s.fiscal_reviewed,
		consent: s.consent,
		connection: !! s.connection?.ok,
	} )[ id ];

export default function Setup() {
	const [ status, setStatus ] = useState( null );
	const [ current, setCurrent ] = useState( 'requirements' );
	const [ error, setError ] = useState( '' );
	const [ detail, setDetail ] = useState( '' );
	const heading = useRef();

	useEffect( () => {
		api( '/setup' ).then(
			( s ) => {
				setStatus( s );
				const first = steps().find( ( st ) => ! isDone( st.id, s ) );
				setCurrent( first ? first.id : 'connection' );
			},
			( e ) => {
				setError( errorText( e ) );
				setDetail( errorDetail( e ) );
			}
		);
	}, [] );

	useEffect( () => {
		if ( heading.current ) {
			heading.current.focus();
		}
	}, [ current ] );

	if ( error && ! status ) {
		return (
			<Notice
				status="error"
				isDismissible={ false }
				spokenMessage={ error }
			>
				{ error }
				<TechnicalDetails text={ detail } />
			</Notice>
		);
	}
	if ( ! status ) {
		return <Spinner />;
	}

	const list = steps();
	const index = list.findIndex( ( s ) => s.id === current );
	// Steps can be revisited; the next ones open when the previous are done.
	const firstOpen = list.findIndex( ( s ) => ! isDone( s.id, status ) );
	const reachable = -1 === firstOpen ? list.length - 1 : firstOpen;
	const go = ( id ) => {
		setError( '' );
		setDetail( '' );
		setCurrent( id );
	};
	const next = () => index < list.length - 1 && go( list[ index + 1 ].id );
	const saved = ( s ) => {
		setStatus( s );
		setError( '' );
		setDetail( '' );
		announce( __( 'Saved.', 'factova' ) );
		next();
	};
	const fail = ( e ) => {
		setError( errorText( e ) );
		setDetail( errorDetail( e ) );
		announce( errorText( e ) );
	};
	const step = list[ index ];
	const props = { status, setStatus, saved, fail, next };

	// A consent for an older version of the texts sends the merchant back to the Consent step (R3).
	if ( status.completed && status.consent ) {
		return <AlreadySetUp status={ status } />;
	}

	return (
		<div className="factova-setup-wrap">
			<h2 className="factova-setup-title">
				{ __( 'Set up Factova', 'factova' ) }
			</h2>
			<InvoicePluginsNotice plugins={ status.invoice_plugins } />
			<nav aria-label={ __( 'Setup steps', 'factova' ) }>
				<ol className="factova-steps">
					{ list.map( ( s, i ) => (
						<li
							key={ s.id }
							className={
								( s.id === current ? 'is-current ' : '' ) +
								( isDone( s.id, status ) ? 'is-done' : '' )
							}
						>
							<Button
								variant="link"
								aria-current={
									s.id === current ? 'step' : undefined
								}
								disabled={ i > reachable }
								onClick={ () => go( s.id ) }
							>
								{ sprintf(
									/* translators: 1: step number, 2: step title. */ __(
										'%1$d. %2$s',
										'factova'
									),
									i + 1,
									s.title
								) }
								{ isDone( s.id, status ) && (
									<span className="screen-reader-text">
										{ __( '(done)', 'factova' ) }
									</span>
								) }
								{ i > reachable && (
									<span className="screen-reader-text">
										{ __(
											'(finish the previous step first)',
											'factova'
										) }
									</span>
								) }
							</Button>
						</li>
					) ) }
				</ol>
			</nav>
			<Card className="factova-setup-card">
				<CardBody>
					<h3 tabIndex="-1" ref={ heading }>
						{ step.title }
					</h3>
					<p className="factova-progress">
						{ sprintf(
							/* translators: 1: step number, 2: number of steps. */
							__( 'Step %1$d of %2$d', 'factova' ),
							index + 1,
							list.length
						) }
					</p>
					{ error && (
						<Notice
							status="error"
							isDismissible={ false }
							spokenMessage={ error }
						>
							{ error }
							<TechnicalDetails text={ detail } />
						</Notice>
					) }
					{ 'requirements' === current && (
						<Requirements { ...props } />
					) }
					{ 'scope' === current && <Scope { ...props } /> }
					{ 'issuer' === current && <Issuer { ...props } /> }
					{ 'numbering' === current && <Numbering { ...props } /> }
					{ 'certificate' === current && (
						<CertificateStep { ...props } />
					) }
					{ 'environment' === current && (
						<EnvironmentStep { ...props } />
					) }
					{ 'fiscal' === current && <Fiscal { ...props } /> }
					{ 'consent' === current && <ConsentStep { ...props } /> }
					{ 'connection' === current && <Connection { ...props } /> }
				</CardBody>
			</Card>
		</div>
	);
}

/**
 * Where the merchant lands when the setup ends (0.2.8, petición de Alvaro): the Overview of Factova,
 * which shows «Factova is ready…» once.
 *
 * @return {string} URL.
 */
export const readyUrl = () => config.appUrl + '#/overview?ready=1';

/**
 * The wizard opened again with everything done (0.2.8): nothing to activate, only where to go.
 *
 * @param {Object} props        Props.
 * @param {Object} props.status Wizard state.
 */
function AlreadySetUp( { status } ) {
	return (
		<div className="factova-setup-wrap">
			<InvoicePluginsNotice plugins={ status.invoice_plugins } />
			<Card>
				<CardBody>
					<h2>{ __( 'Factova is already set up', 'factova' ) }</h2>
					<p>
						{ sprintf(
							/* translators: %s: Test or Production. */
							__(
								'It makes and sends your invoices in the %s environment. There is nothing else to activate here: review the state in the Overview and change the data in Settings.',
								'factova'
							),
							'production' === status.environment
								? __( 'Production', 'factova' )
								: __( 'Test', 'factova' )
						) }
					</p>
					<div className="factova-buttons">
						<a
							className="button button-primary"
							href={ config.appUrl + '#/overview' }
						>
							{ __( 'Go to the Overview', 'factova' ) }
						</a>
						<a
							className="button"
							href={ config.appUrl + '#/settings' }
						>
							{ __( 'Go to Settings', 'factova' ) }
						</a>
					</div>
				</CardBody>
			</Card>
		</div>
	);
}

/**
 * What to do when a requirement fails (UX M1).
 *
 * @param {string} id Requirement.
 * @return {string} Text.
 */
const requirementHelp = ( id ) =>
	( {
		php: __(
			'Ask your hosting provider to update PHP to version 8.2 or later.',
			'factova'
		),
		woocommerce: __( 'Update WooCommerce from Plugins.', 'factova' ),
		innodb: __(
			'Ask your hosting provider to enable the InnoDB engine of MySQL, then deactivate and activate Factova again.',
			'factova'
		),
		extensions: __(
			'Ask your hosting provider to enable these PHP extensions: openssl, curl, dom and mbstring.',
			'factova'
		),
		curl_blobs: __(
			'You do not need to do anything: Factova will use a protected temporary file.',
			'factova'
		),
		timezone: __(
			'In Settings > General, choose a city in "Timezone" (for example, Madrid).',
			'factova'
		),
		action_scheduler: __(
			'Update WooCommerce: it includes the task scheduler that Factova needs.',
			'factova'
		),
		cron: __(
			'Scheduled tasks depend on visits, so submissions to the AEAT may be delayed if your site has few visits. Ask your hosting provider for a "real cron" that calls wp-cron.php every 5 minutes.',
			'factova'
		),
		secret: __(
			'Factova cannot protect your certificate with the security keys of this site. Ask whoever maintains your site to add this line to the wp-config.php file, above "That\'s all, stop editing!", and to keep a copy somewhere safe. If FACTOVA_SECRET is already there, it must be the line exactly as Factova gave it.',
			'factova'
		),
	} )[ id ] || '';

const requirementClass = ( r ) => {
	if ( r.ok ) {
		return 'is-ok';
	}
	return r.blocking ? 'is-error' : 'is-warning';
};

const requirementLabel = ( r ) => {
	if ( r.ok ) {
		return __( 'OK', 'factova' );
	}
	return r.blocking ? __( 'Missing', 'factova' ) : __( 'Warning', 'factova' );
};

const answerValue = ( answer ) => {
	if ( true === answer ) {
		return 'yes';
	}
	return false === answer ? 'no' : '';
};

function RequirementLine( { r, withHelp } ) {
	return (
		<li className={ requirementClass( r ) }>
			<strong>{ requirementLabel( r ) }</strong> { r.label }
			{ r.detail && 'secret' !== r.id ? ' (' + r.detail + ')' : '' }
			{ withHelp && ! r.ok && requirementHelp( r.id ) && (
				<span className="factova-requirement-help">
					{ requirementHelp( r.id ) }
				</span>
			) }
			{ withHelp && 'secret' === r.id && r.detail && (
				<TechnicalDetails
					text={ r.detail }
					title={ __( 'Line to add to wp-config.php', 'factova' ) }
				/>
			) }
		</li>
	);
}

function Requirements( { status, next } ) {
	// UX M1: a summary; only what fails is listed, with what to do. HPOS is information only.
	const shown = status.requirements.filter( ( r ) => 'hpos' !== r.id );
	const failing = shown.filter( ( r ) => ! r.ok );
	return (
		<>
			{ failing.length === 0 ? (
				<p className="factova-ok-summary">
					{ __(
						'Your server meets everything Factova needs.',
						'factova'
					) }
				</p>
			) : (
				<ul className="factova-checklist">
					{ failing.map( ( r ) => (
						<RequirementLine key={ r.id } r={ r } withHelp />
					) ) }
				</ul>
			) }
			<TechnicalDetails
				title={ __( 'See the technical details', 'factova' ) }
			>
				<ul className="factova-checklist">
					{ status.requirements.map( ( r ) => (
						<RequirementLine key={ r.id } r={ r } />
					) ) }
				</ul>
			</TechnicalDetails>
			<Button
				variant="primary"
				disabled={ ! status.requirements_ok }
				onClick={ next }
			>
				{ __( 'Continue', 'factova' ) }
			</Button>
		</>
	);
}

function Scope( { status, setStatus, next, fail } ) {
	const [ answers, setAnswers ] = useState( status.scope );
	const [ blocks, setBlocks ] = useState( {} );
	const save = () =>
		api( '/setup/scope', { answers } ).then( ( r ) => {
			setBlocks( r.blocks );
			if ( Object.keys( r.blocks ).length === 0 ) {
				setStatus( { ...status, scope: answers, scope_blocks: {} } );
				next();
			} else {
				announce(
					__(
						'Factova cannot be used with these answers.',
						'factova'
					)
				);
			}
		}, fail );
	return (
		<>
			<p>
				{ __(
					'Factova only covers part of the taxpayers. Answer honestly: any "yes" stops the setup.',
					'factova'
				) }
			</p>
			{ Object.entries( status.questions ).map( ( [ key, question ] ) => (
				<div key={ key } className="factova-question">
					<RadioControl
						label={ question }
						selected={ answerValue( answers[ key ] ) }
						options={ [
							{ value: 'no', label: __( 'No', 'factova' ) },
							{ value: 'yes', label: __( 'Yes', 'factova' ) },
						] }
						onChange={ ( v ) =>
							setAnswers( { ...answers, [ key ]: 'yes' === v } )
						}
					/>
					{ blocks[ key ] && (
						<Notice status="error" isDismissible={ false }>
							{ blocks[ key ] }
						</Notice>
					) }
				</div>
			) ) }
			<Button
				variant="primary"
				disabled={ Object.values( answers ).some(
					( v ) => null === v
				) }
				onClick={ save }
			>
				{ __( 'Continue', 'factova' ) }
			</Button>
		</>
	);
}

function Issuer( { status, saved, fail } ) {
	const [ busy, setBusy ] = useState( false );
	const issuer = status.issuer;
	return (
		<>
			<p>
				{ issuer && 'certificate' === issuer.source
					? __(
							'The company or self-employed person who issues the invoices. Its NIF and name come from the certificate you uploaded; here you only add the tax address.',
							'factova'
					  )
					: __(
							'The company or self-employed person who issues the invoices. The data must match the census of the AEAT.',
							'factova'
					  ) }
			</p>
			<IssuerEditor
				issuer={ issuer }
				storeAddress={ status.store_address }
				busy={ busy }
				saveLabel={ __( 'Save and continue', 'factova' ) }
				onSave={ ( value ) => {
					setBusy( true );
					api( '/setup/issuer', value ).then(
						( s ) => {
							setBusy( false );
							saved( s );
						},
						( e ) => {
							setBusy( false );
							fail( e );
						}
					);
				} }
			/>
		</>
	);
}
/**
 * «Invoice numbering» (0.2.8, punto 17): right after the issuer, because the question is about its
 * NIF, and before the environment, because numbers collide in the test environment too. It is a step
 * of its own so it cannot be overlooked, and it cannot be skipped: without an answer «Save and
 * continue» stays disabled and the server refuses the step (and the end of the setup).
 *
 * @param {Object}   props        Props.
 * @param {Object}   props.status Wizard state.
 * @param {Function} props.saved  After saving.
 * @param {Function} props.fail   On error.
 */
function Numbering( { status, saved, fail } ) {
	const [ other, setOther ] = useState(
		'boolean' === typeof status.settings?.other_systems
			? status.settings.other_systems
			: null
	);
	const [ series, setSeries ] = useState( status.settings?.series || {} );
	const [ busy, setBusy ] = useState( false );
	const unanswered = null === other;
	const collides = true === other && ! ownPrefixes( series );
	return (
		<>
			<p>
				{ __(
					'Every invoice gets a number with a prefix per type of invoice (series): A for complete invoices, S for simplified ones, R and RS for corrective ones and M for manual ones, for example S2026–000001.',
					'factova'
				) }
			</p>
			<p>
				{ __(
					'The AEAT identifies each invoice by the NIF of the issuer, its number and its date. If another shop or program also invoices with your NIF and uses the same series, both produce the same numbers and the AEAT rejects the second invoice as a duplicate. This also happens in the test environment, so answer before you start testing.',
					'factova'
				) }
			</p>
			<SharedNifQuestion
				value={ other }
				series={ series }
				saveLabel={ __( 'Save and continue', 'factova' ) }
				onChange={ ( answer, next ) => {
					setOther( answer );
					setSeries( next );
				} }
			/>
			{ ! unanswered && (
				<p className="description">
					{ sprintf(
						/* translators: %s: list of series prefixes. */
						__(
							'Series that Factova will use: %s. You can change them later in Settings > Advanced: invoice numbering.',
							'factova'
						),
						prefixList( series )
					) }
				</p>
			) }
			{ unanswered && (
				<p className="description">
					{ __(
						'Choose an answer to continue: Factova does not decide it for you.',
						'factova'
					) }
				</p>
			) }
			<Button
				variant="primary"
				isBusy={ busy }
				disabled={ busy || unanswered || collides }
				onClick={ () => {
					setBusy( true );
					api( '/setup/numbering', {
						other_systems: other,
						series,
					} ).then(
						( s ) => {
							setBusy( false );
							saved( s );
						},
						( e ) => {
							setBusy( false );
							fail( e );
						}
					);
				} }
			>
				{ __( 'Save and continue', 'factova' ) }
			</Button>
		</>
	);
}

function CertificateStep( { status, saved, next } ) {
	const [ replacing, setReplacing ] = useState( ! status.certificate );
	return (
		<>
			<p>
				{ __(
					'To send the invoices to the AEAT you need an electronic certificate: the same one you use to log in to the e-office of the AEAT. The usual one is the FNMT certificate of the person or of the company.',
					'factova'
				) }
			</p>
			<p>
				{ __(
					'If the certificate is yours or your company’s, Factova takes the NIF and the name of the issuer from it, so they always match the certificate. If it belongs to your tax agency or a representative, you type the data of your shop.',
					'factova'
				) }
			</p>
			<p>
				{ __(
					'Test invoices do not prevent changing the issuer: if you tested with one certificate and will sell with another, upload the new one before going to production. The test invoices of the previous issuer are kept as history.',
					'factova'
				) }
			</p>
			<CertificateHelp />
			{ status.certificate && (
				<Notice status="success" isDismissible={ false }>
					{ sprintf(
						/* translators: 1: holder, 2: date. */ __(
							'Certificate of %1$s, valid until %2$s.',
							'factova'
						),
						status.certificate.holder_name ||
							status.certificate.subject,
						status.certificate.not_after
					) }{ ' ' }
					{ status.issuer &&
						sprintf(
							/* translators: 1: name of the issuer, 2: NIF. */ __(
								'Issuer of the invoices: %1$s (%2$s).',
								'factova'
							),
							status.issuer.name,
							status.issuer.nif
						) }
				</Notice>
			) }
			{ status.certificate_error && (
				<Notice status="error" isDismissible={ false }>
					{ status.certificate_error }
				</Notice>
			) }
			{ status.certificate && ! replacing && (
				<div className="factova-buttons">
					<Button variant="primary" onClick={ next }>
						{ __( 'Continue with this certificate', 'factova' ) }
					</Button>
					{ config.caps?.certificate && (
						<Button
							variant="link"
							onClick={ () => setReplacing( true ) }
						>
							{ __( 'Change the certificate', 'factova' ) }
						</Button>
					) }
				</div>
			) }
			{ replacing &&
				( config.caps?.certificate ? (
					<CertificateForm
						onSaved={ saved }
						issuer={ status.issuer }
						certificate={ status.certificate }
					/>
				) : (
					<p>
						{ __(
							'Only an administrator can upload the certificate.',
							'factova'
						) }
					</p>
				) ) }
		</>
	);
}

function EnvironmentStep( { status, saved, fail } ) {
	const [ env, setEnv ] = useState( status.environment );
	const [ understood, setUnderstood ] = useState( false );
	// UX A3: production needs an explicit confirmation, also checked by the server.
	const toProduction =
		'production' === env && 'production' !== status.environment;
	return (
		<>
			<RadioControl
				label={ __( 'Where do you want to start?', 'factova' ) }
				selected={ env }
				options={ [
					{
						value: 'test',
						label: __(
							'Test (recommended to start): Factova connects to the test server of the AEAT. The invoices have no fiscal validity and are never sent to your customers.',
							'factova'
						),
					},
					...( status.production_disabled
						? []
						: [
								{
									value: 'production',
									label: __(
										'Production: real invoices with fiscal validity. You cannot go back to test.',
										'factova'
									),
								},
						  ] ),
				] }
				onChange={ setEnv }
			/>
			{ 'test' === env && <TestModeNote /> }
			{ status.production_disabled && (
				<Notice status="info" isDismissible={ false }>
					{ __(
						'This installation was marked as a copy of the shop: production is disabled.',
						'factova'
					) }
				</Notice>
			) }
			{ toProduction && (
				<>
					<IrreversibleNotice />
					<CheckboxControl
						__nextHasNoMarginBottom
						className="factova-important"
						label={ __(
							'I understand that I will not be able to go back to test.',
							'factova'
						) }
						checked={ understood }
						onChange={ setUnderstood }
					/>
				</>
			) }
			<Button
				variant="primary"
				disabled={ toProduction && ! understood }
				onClick={ () =>
					api( '/setup/environment', {
						environment: env,
						...( toProduction ? { confirm_production: true } : {} ),
					} ).then(
						( s ) => saved( { ...s, environment_saved: true } ),
						fail
					)
				}
			>
				{ __( 'Save and continue', 'factova' ) }
			</Button>
		</>
	);
}

function Fiscal( { status, saved, fail } ) {
	const [ mapping, setMapping ] = useState(
		initialMapping( status.mapping )
	);
	const [ settings, setSettings ] = useState( {
		issue_statuses: status.settings.issue_statuses,
		retail: status.settings.retail,
		// 0.2.8: «Start invoicing from»; by default the first activation of Factova (R9-M1).
		issue_from: status.settings.issue_from || status.issue_from,
		confirm_issue_from: false,
	} );
	// 0.2.8: coming back to a step already saved shows the box ticked; any change asks for it again.
	const [ reviewed, setReviewed ] = useState( !! status.fiscal_reviewed );
	return (
		<>
			<p>
				{ __(
					'Factova proposes a mapping for the usual Spanish VAT rates. Check every line with your adviser: the tax configuration is your responsibility.',
					'factova'
				) }
			</p>
			{ status.mapping.rates.length === 0 && (
				<Notice status="warning" isDismissible={ false }>
					{ __(
						'WooCommerce has no tax rates yet. Create them in WooCommerce > Settings > Tax before issuing invoices.',
						'factova'
					) }
				</Notice>
			) }
			<OutsideVatHelp
				states={ status.outside_vat_taxed || [] }
				taxBasedOn={ status.tax_based_on }
			/>
			<MappingEditor
				mapping={ status.mapping }
				codes={ status.codes }
				values={ mapping }
				onChange={ ( m ) => {
					setMapping( m );
					setReviewed( false );
				} }
			/>
			<fieldset className="factova-fieldset">
				<legend>{ __( 'When the invoice is made', 'factova' ) }</legend>
				{ statusOptions().map( ( s ) => (
					<CheckboxControl
						__nextHasNoMarginBottom
						key={ s.value }
						label={ s.label }
						checked={ settings.issue_statuses.includes( s.value ) }
						onChange={ ( on ) =>
							setSettings( {
								...settings,
								issue_statuses: on
									? [ ...settings.issue_statuses, s.value ]
									: settings.issue_statuses.filter(
											( x ) => x !== s.value
									  ),
							} )
						}
					/>
				) ) }
				<IssueStatusesHelp />
				<IssueFromField
					value={ settings.issue_from }
					max={ status.today }
					heldDays={ status.held_days }
					confirmed={ settings.confirm_issue_from }
					onChange={ ( v ) =>
						setSettings( {
							...settings,
							issue_from: v,
							confirm_issue_from: false,
						} )
					}
					onConfirm={ ( v ) =>
						setSettings( { ...settings, confirm_issue_from: v } )
					}
				/>
			</fieldset>
			<CheckboxControl
				__nextHasNoMarginBottom
				label={ __(
					'Retail sales (simplified invoices up to 3,000 €)',
					'factova'
				) }
				checked={ !! settings.retail }
				onChange={ ( v ) => setSettings( { ...settings, retail: v } ) }
			/>
			<RetailHelp retail={ !! settings.retail } />
			<TaxIdWhen retail={ !! settings.retail } />
			{ ! scenariosComplete( mapping ) && (
				<Notice status="warning" isDismissible={ false }>
					{ __(
						'Choose, for each case without tax, whether it is exempt or not subject. Factova does not choose it for you.',
						'factova'
					) }
				</Notice>
			) }
			<CheckboxControl
				__nextHasNoMarginBottom
				className="factova-important"
				label={ __(
					'I have reviewed my tax configuration with my adviser; the tax configuration is my responsibility.',
					'factova'
				) }
				checked={ reviewed }
				onChange={ setReviewed }
			/>
			<Button
				variant="primary"
				disabled={
					! reviewed ||
					settings.issue_statuses.length === 0 ||
					! scenariosComplete( mapping ) ||
					( leftOut( status.held_days, settings.issue_from ) > 0 &&
						! settings.confirm_issue_from )
				}
				onClick={ () =>
					api( '/setup/fiscal', {
						...mappingPayload( mapping ),
						settings,
						reviewed,
					} ).then( saved, fail )
				}
			>
				{ __( 'Save and continue', 'factova' ) }
			</Button>
		</>
	);
}

/**
 * Consent (0.2.8): a consent in force shows its boxes ticked and read only, with when and which
 * version of the texts was accepted, and the step only continues. Unticking never withdraws it: that
 * is the explicit «Withdraw the consent» of Settings. When the texts changed, empty boxes and a notice
 * to accept them again.
 *
 * @param {Object}   props        Props.
 * @param {Object}   props.status Wizard state.
 * @param {Function} props.saved  After saving.
 * @param {Function} props.fail   On error.
 * @param {Function} props.next   Next step.
 */
function ConsentStep( { status, saved, fail, next } ) {
	const given = status.consent ? status.consent_given : null;
	const [ boxes, setBoxes ] = useState( {
		sending: !! given,
		modality: !! given,
		adviser: !! given,
	} );
	return (
		<>
			<p>
				{ __(
					'Factova needs your explicit consent before it connects to the AEAT. Each box is separate and none is ticked for you.',
					'factova'
				) }
			</p>
			{ status.consent && (
				<Notice status="success" isDismissible={ false }>
					{ given?.given_at_gmt
						? sprintf(
								/* translators: 1: local date and time, 2: version of the consent texts. */
								__(
									'You accepted these texts on %1$s (version %2$d of the texts). To withdraw the consent, use Settings > Connection with the AEAT > Withdraw the consent.',
									'factova'
								),
								formatGmt( given.given_at_gmt ),
								given.text_version || 1
						  )
						: __(
								'Consent already given for these texts.',
								'factova'
						  ) }
				</Notice>
			) }
			{ ! status.consent && 'outdated' === status.consent_state && (
				<Notice status="warning" isDismissible={ false }>
					{ sprintf(
						/* translators: %s: local date and time. */
						__(
							'The texts changed since you accepted them on %s. Read them and accept them again: until then issuing and sending are paused.',
							'factova'
						),
						formatGmt( status.consent_given?.given_at_gmt || '' )
					) }
				</Notice>
			) }
			{ Object.entries( status.consent_texts ).map( ( [ key, text ] ) => (
				<CheckboxControl
					__nextHasNoMarginBottom
					key={ key }
					label={ text }
					checked={ !! boxes[ key ] }
					disabled={ !! status.consent }
					onChange={ ( v ) => setBoxes( { ...boxes, [ key ]: v } ) }
				/>
			) ) }
			{ status.consent ? (
				<Button variant="primary" onClick={ next }>
					{ __( 'Continue', 'factova' ) }
				</Button>
			) : (
				<Button
					variant="primary"
					disabled={ ! Object.values( boxes ).every( Boolean ) }
					onClick={ () =>
						api( '/setup/consent', {
							boxes,
							hash: status.consent_hash,
						} ).then( saved, fail )
					}
				>
					{ __( 'I agree, continue', 'factova' ) }
				</Button>
			) }
		</>
	);
}

/**
 * Plain message of a failed connection test (UX A2), by the kind of failure classified on the server
 * (`ConnectionTest::classify()`).
 *
 * @param {string} code Kind of failure.
 * @return {string} Message with what to do.
 */
export const connectionMessage = ( code ) =>
	( {
		blocked: __(
			'Your WordPress blocks connections to external sites, so Factova cannot reach the AEAT. Ask whoever maintains your site to allow connections to prewww1.aeat.es and www1.agenciatributaria.gob.es (the WP_HTTP_BLOCK_EXTERNAL constant or the WP_ACCESSIBLE_HOSTS list in wp-config.php).',
			'factova'
		),
		timeout: __(
			'The AEAT did not answer in time. It is usually temporary: try again in a few minutes. If it happens again, ask your hosting provider to check outgoing connections on port 443.',
			'factova'
		),
		dns: __(
			'Your server cannot find the address of the AEAT. Ask your hosting provider to check the DNS resolution of the server.',
			'factova'
		),
		connect: __(
			'Your server cannot open a connection to the AEAT (a firewall may block it). Ask your hosting provider to allow outgoing connections on port 443.',
			'factova'
		),
		certificate: __(
			'Factova could not use your certificate. Upload it again in the Certificate step and check its password.',
			'factova'
		),
		tls: __(
			'The AEAT did not accept your certificate. Check that it has not expired or been revoked, and that it belongs to the issuer or to an authorised representative. You can change it in the Certificate step.',
			'factova'
		),
	} )[ code ] ||
	__(
		'Factova could not connect to the AEAT. Try again in a few minutes; if it happens again, copy the technical details and send them to support.',
		'factova'
	);

function Connection( { status, setStatus, fail } ) {
	const [ busy, setBusy ] = useState( false );
	const [ missing, setMissing ] = useState( [] );
	const test = () => {
		setBusy( true );
		api( '/setup/connection', {} ).then(
			( r ) => {
				setBusy( false );
				setStatus( { ...status, connection: r } );
				announce(
					r.ok
						? __( 'Connection correct.', 'factova' )
						: connectionMessage( r.code )
				);
			},
			( e ) => {
				setBusy( false );
				fail( e );
			}
		);
	};
	const finish = () =>
		api( '/setup/complete', {} ).then(
			// 0.2.8: straight to the Overview, where «Factova is ready…» is shown.
			() => window.location.assign( readyUrl() ),
			( e ) => {
				setMissing( e?.data?.missing || [] );
				fail( e );
			}
		);
	const titles = Object.fromEntries(
		steps().map( ( s ) => [ s.id, s.title ] )
	);
	return (
		<>
			<p>
				{ __(
					'Factova checks that it can talk to the AEAT with your certificate. No invoice is sent and no record is created.',
					'factova'
				) }
			</p>
			{ status.connection &&
				( status.connection.ok ? (
					<Notice status="success" isDismissible={ false }>
						{ __(
							'The AEAT accepted the connection with your certificate.',
							'factova'
						) }
					</Notice>
				) : (
					<Notice
						status="error"
						isDismissible={ false }
						spokenMessage={
							__( 'The connection failed.', 'factova' ) +
							' ' +
							connectionMessage( status.connection.code )
						}
					>
						<strong>
							{ __( 'The connection failed.', 'factova' ) }
						</strong>{ ' ' }
						{ connectionMessage( status.connection.code ) }
						<TechnicalDetails
							text={ [
								status.connection.error,
								status.connection.url,
							]
								.filter( Boolean )
								.join( '\n' ) }
						/>
					</Notice>
				) ) }
			<Button
				variant="secondary"
				isBusy={ busy }
				disabled={ busy || ! status.consent }
				onClick={ test }
			>
				{ status.connection && ! status.connection.ok
					? __( 'Try again', 'factova' )
					: __( 'Test the connection', 'factova' ) }
			</Button>{ ' ' }
			<Button
				variant="primary"
				disabled={ ! status.connection?.ok }
				onClick={ finish }
			>
				{ __( 'Finish and start issuing', 'factova' ) }
			</Button>
			{ missing.length > 0 && (
				<p>
					{ __( 'Steps to finish:', 'factova' ) }{ ' ' }
					{ missing.map( ( m ) => titles[ m ] || m ).join( ', ' ) }
				</p>
			) }
		</>
	);
}
