/**
 * Overview: one «Needs your attention» list (UX A5), the environment with «Go to production»
 * (UX A3), pending work, certificate, integrity and, folded, the state of the submission queue.
 */
import {
	Button,
	Card,
	CardBody,
	CardHeader,
	Notice,
	Spinner,
} from '@wordpress/components';
import { useEffect, useState } from '@wordpress/element';
import { __, sprintf, _n, _x } from '@wordpress/i18n';
import {
	api,
	config,
	environmentLabel,
	errorDetail,
	errorText,
	formatDate,
	formatGmt,
	warningTitle,
} from '../api';
import TechnicalDetails from '../components/details';
import GoLiveButton from '../components/go-live';
import { taxBasedOnText } from '../components/territories';

const SEVERITY = { block: 0, action: 1, info: 2 };

export { warningTitle };

/**
 * Items of «Needs your attention», without duplicates and ordered by severity: blocks first, then
 * invoicing work, then information. Each one says what happens and, when the merchant can do
 * something, carries one button.
 *
 * @param {Object} data Overview data.
 * @return {Array<Object>} Items { id, level, text, action?: { label, href }, tip?: true }. A `tip` is
 *                         a low-priority recommendation the merchant can hide for good.
 */
export const attentionItems = ( data ) => {
	const alerts = Object.fromEntries(
		( data.alerts || [] ).map( ( a ) => [ a.type, a ] )
	);
	const items = [];
	const add = ( id, level, text, action, tip = false, extra = {} ) =>
		items.push( { id, level, text, action, tip, ...extra } );
	const settings = !! config.caps?.settings;

	// 1. Blocks.
	if ( data.copy_pending ) {
		add(
			'copy_pending',
			'block',
			__(
				'Confirm in Tools that this site is a copy. Until then nothing is issued, neither in production nor in test.',
				'factova'
			),
			settings && {
				label: __( 'Confirm', 'factova' ),
				href: '#/tools',
			}
		);
	}
	if ( data.clone ) {
		add(
			'clone',
			'block',
			__(
				'This site looks like a copy of the shop: issuing and sending are paused so no invoice number is duplicated.',
				'factova'
			),
			settings && {
				label: __( 'Resolve it', 'factova' ),
				href: '#/tools',
			}
		);
	}
	if ( data.restore?.length > 0 ) {
		add(
			'restore',
			'block',
			__(
				'The database looks restored from an older backup: issuing is blocked until you recover it.',
				'factova'
			),
			settings && { label: __( 'Recover', 'factova' ), href: '#/tools' }
		);
	}
	if ( data.verification?.failed?.length > 0 || alerts.chain_integrity ) {
		add(
			'integrity',
			'block',
			__(
				'The check that your invoices have not been altered failed: issuing is blocked. Do not edit the database.',
				'factova'
			),
			settings && { label: __( 'See Tools', 'factova' ), href: '#/tools' }
		);
	}
	if ( alerts.key_changed || 'key_changed' === data.block_reason ) {
		add(
			'key',
			'block',
			'migration' === data.key_mode
				? __(
						'Your site now has its own encryption key (FACTOVA_SECRET). Confirm it in Tools to resume issuing. Your invoices are kept, and normally your certificate too.',
						'factova'
				  )
				: __(
						'The security keys of your site changed: issuing is paused until you confirm it in Tools. Your invoices are safe; you will have to upload your certificate again.',
						'factova'
				  ),
			settings && { label: __( 'Confirm', 'factova' ), href: '#/tools' }
		);
	}
	if ( alerts.consent_outdated ) {
		add(
			'consent_outdated',
			'block',
			__(
				'The consent texts changed: issuing and sending are paused until you accept them again.',
				'factova'
			),
			settings && {
				label: __( 'Accept the new texts', 'factova' ),
				href: config.setupUrl,
			}
		);
	}
	if ( ! data.producer_ready ) {
		add(
			'producer',
			'block',
			__(
				'This copy of Factova is incomplete and cannot issue invoices. Install Factova from WordPress.org or contact support.',
				'factova'
			)
		);
	}
	if ( ! data.setup_completed && ! alerts.consent_outdated ) {
		add(
			'setup',
			'block',
			__(
				'Factova is not set up yet: orders wait and no invoice is issued or sent until you finish the setup.',
				'factova'
			),
			settings && {
				label: __( 'Finish the setup', 'factova' ),
				href: config.setupUrl,
			}
		);
	}
	if (
		alerts.certificate &&
		( data.certificate || ! data.setup_completed )
	) {
		add(
			'certificate',
			'block',
			__(
				'The certificate could not be used to send to the AEAT: sending is paused.',
				'factova'
			),
			config.caps?.certificate && {
				label: __( 'Upload the certificate', 'factova' ),
				href: '#/certificate',
			}
		);
	}
	// 0.2.8 (punto 18): what the test environment is.
	if ( 'test' === data.environment && data.setup_completed ) {
		add(
			'test_environment',
			'info',
			__(
				'Invoices are sent to the test environment of the AEAT: they have no fiscal validity, but the AEAT records and checks them like real ones (repeated numbers too). Do not repeat numbers with another shop that uses your NIF.',
				'factova'
			)
		);
	}
	// 0.2.8 (C-1): WooCommerce charges VAT in the Canary Islands, Ceuta or Melilla. The general rate
	// of Spain («*») usually covers them, so in most shops it is only information the merchant can
	// hide; it becomes a task (not hideable) when orders are really held by it.
	const dismissed = data.dismissed_tips || [];
	const basedOnShipping = 'shipping' === ( data.tax_based_on || 'shipping' );
	let outsideVatShown = false;
	if ( data.outside_vat_held > 0 ) {
		outsideVatShown = true;
		add(
			'outside_vat_held',
			'action',
			sprintf(
				/* translators: %d: number of orders. */
				_n(
					'%d order ships goods to the Canary Islands, Ceuta or Melilla and WooCommerce charged it VAT: it is held. Those territories are outside the Spanish VAT. Set them at 0 %% in your tax rates of WooCommerce and review the order in Pending.',
					'%d orders ship goods to the Canary Islands, Ceuta or Melilla and WooCommerce charged them VAT: they are held. Those territories are outside the Spanish VAT. Set them at 0 %% in your tax rates of WooCommerce and review the orders in Pending.',
					data.outside_vat_held,
					'factova'
				),
				data.outside_vat_held
			),
			{ label: __( 'See the orders', 'factova' ), href: '#/pending' }
		);
	} else if (
		data.outside_vat_taxed?.length &&
		! dismissed.includes( 'outside_vat' )
	) {
		outsideVatShown = true;
		add(
			'outside_vat',
			'info',
			basedOnShipping
				? __(
						'Your tax rates of WooCommerce charge VAT to the Canary Islands, Ceuta or Melilla, which are outside the Spanish VAT. If you ship goods there, set those provinces at 0 % in WooCommerce: otherwise those orders will be held.',
						'factova'
				  )
				: __(
						'Your tax rates of WooCommerce charge VAT to the Canary Islands, Ceuta or Melilla, which are outside the Spanish VAT. If you ship goods there, set those provinces at 0 % in WooCommerce and, in WooCommerce > Settings > Tax, «Calculate tax based on» = «Customer shipping address»: otherwise those orders will be held.',
						'factova'
				  ),
			settings && {
				label: __( 'See how', 'factova' ),
				href: '#/settings',
			},
			true
		);
	}
	// 0.2.8 (RC-B1): shops set up before the question existed never answered it. A warning only:
	// invoices are still issued; it goes away once answered in Settings.
	if ( data.setup_completed && false === data.numbering_answered ) {
		add(
			'numbering',
			'action',
			__(
				'Answer whether your NIF also issues invoices from another shop or program. If it does and both use the same series, the AEAT rejects the repeated numbers (also in the test environment). Invoices are still issued meanwhile.',
				'factova'
			),
			settings && {
				label: __( 'Answer in Settings', 'factova' ),
				href: '#/settings/numbering',
			}
		);
	}
	// 0.2.8: issuing is on but some rows of the tax mapping are not reviewed (their orders wait).
	if ( data.setup_completed && data.mapping_unreviewed > 0 ) {
		add(
			'mapping',
			'action',
			sprintf(
				/* translators: %d: number of rows of the tax mapping. */
				_n(
					'%d row of the tax mapping is not reviewed: the orders of that case wait in Pending. Review it in Settings > Taxes and press «Save the tax mapping».',
					'%d rows of the tax mapping are not reviewed: the orders of those cases wait in Pending. Review them in Settings > Taxes and press «Save the tax mapping».',
					data.mapping_unreviewed,
					'factova'
				),
				data.mapping_unreviewed
			),
			settings && {
				label: __( 'Review the taxes', 'factova' ),
				href: '#/settings',
			}
		);
	}
	// 0.2.8: the tax address of the issuer is missing (a warning: invoices are still issued).
	if ( data.issuer_address_missing ) {
		add(
			'issuer_address',
			'action',
			__(
				'The tax address of the issuer is missing or incomplete: complete invoices must show it. Invoices are still issued.',
				'factova'
			),
			settings && {
				label: __( 'Complete the address', 'factova' ),
				href: '#/settings',
			}
		);
	}
	// 0.2.8: no certificate (deleted, or never uploaded after a change of issuer).
	if ( data.setup_completed && ! data.certificate ) {
		add(
			'certificate_missing',
			'block',
			__(
				'There is no certificate: invoices are still issued, but nothing is sent to the AEAT. The records wait in the queue until you upload a certificate.',
				'factova'
			),
			config.caps?.certificate && {
				label: __( 'Upload the certificate', 'factova' ),
				href: '#/certificate',
			}
		);
	}
	if ( alerts.consent && data.setup_completed ) {
		add(
			'consent',
			'block',
			__(
				'You withdrew your consent: issuing and sending to the AEAT are paused.',
				'factova'
			),
			settings && {
				label: __( 'Give it again', 'factova' ),
				href: config.setupUrl,
			}
		);
	}
	if ( alerts.rejected || alerts.rectification_rejected ) {
		add(
			'rejected',
			'block',
			__(
				'The AEAT rejected an invoice. Open it in Invoices, read what the AEAT says and correct it.',
				'factova'
			),
			{ label: __( 'See the invoices', 'factova' ), href: '#/invoices' }
		);
	}

	// 2. Invoicing work.
	if ( data.cancelled_holds > 0 ) {
		add(
			'cancelled',
			'action',
			sprintf(
				/* translators: %d: number of orders. */
				_n(
					'%d cancelled order needs its corrective invoice. Until you issue it, the AEAT has the sale as charged.',
					'%d cancelled orders need their corrective invoices. Until you issue them, the AEAT has the sales as charged.',
					data.cancelled_holds,
					'factova'
				),
				data.cancelled_holds
			),
			{ label: __( 'Review', 'factova' ), href: '#/pending' }
		);
	}
	const waiting = ( data.held_orders || 0 ) - ( data.cancelled_holds || 0 );
	if ( waiting > 0 ) {
		add(
			'held',
			'action',
			sprintf(
				/* translators: %d: number of orders. */
				_n(
					'%d order is waiting for its invoice. See the reason of each one.',
					'%d orders are waiting for their invoice. See the reason of each one.',
					waiting,
					'factova'
				),
				waiting
			),
			{ label: __( 'See the orders', 'factova' ), href: '#/pending' }
		);
	}
	if ( data.held_refunds > 0 ) {
		add(
			'refunds',
			'action',
			sprintf(
				/* translators: %d: number of refunds. */
				_n(
					'%d refund is waiting for you to confirm how the VAT is split.',
					'%d refunds are waiting for you to confirm how the VAT is split.',
					data.held_refunds,
					'factova'
				),
				data.held_refunds
			),
			{ label: __( 'Confirm', 'factova' ), href: '#/pending' }
		);
	}
	// 0.2.8 (petición de Alvaro): which warning and which invoices, from the server (invoices whose
	// latest record is still «accepted with errors» and not reviewed). One item per message.
	( data.aeat_warnings || [] ).forEach( ( group, i ) => {
		const more = group.count - group.invoices.length;
		const code = null === group.code ? '' : '&aeat_code=' + group.code;
		add(
			'with_errors-' + i,
			'action',
			warningTitle( group.code, group.text ) +
				' ' +
				sprintf(
					/* translators: %d: number of invoices. */
					_n(
						'%d invoice accepted with this warning. Open it: correct it (subsanación) if needed, or mark it «Reviewed, no changes needed».',
						'%d invoices accepted with this warning. Open each one: correct it (subsanación) if needed, or mark it «Reviewed, no changes needed».',
						group.count,
						'factova'
					),
					group.count
				),
			null,
			false,
			{
				links: group.invoices.map( ( inv ) => ( {
					label: inv.number,
					href: '#/invoices?id=' + inv.id,
				} ) ),
				more:
					more > 0
						? {
								label: sprintf(
									/* translators: %d: number of invoices not listed. */
									_n(
										'and %d more',
										'and %d more',
										more,
										'factova'
									),
									more
								),
								href:
									'#/invoices?status=accepted_with_errors&open=1' +
									code,
						  }
						: null,
			}
		);
	} );
	const days = data.certificate?.days_left;
	if ( alerts.certificate_expiry || ( undefined !== days && days <= 30 ) ) {
		add(
			'expiry',
			'action',
			sprintf(
				/* translators: 1: date, 2: days left. */
				__(
					'Your certificate expires on %1$s (in %2$d days). Renew it and upload the new one.',
					'factova'
				),
				formatDate( data.certificate?.not_after || '' ),
				days || 0
			),
			config.caps?.certificate && {
				label: __( 'Change the certificate', 'factova' ),
				href: '#/certificate',
			}
		);
	}
	if ( alerts.queue_stuck ) {
		add(
			'stuck',
			'action',
			__(
				'Some invoices have been waiting to be sent for more than 24 hours. Check the connection with the AEAT and the certificate.',
				'factova'
			)
		);
	}

	// 3. Information.
	if (
		alerts.incident ||
		alerts.envelope_error ||
		alerts.missing_in_response
	) {
		add(
			'incident',
			'info',
			__(
				'Factova could not connect to the AEAT. It tries again on its own: you do not need to do anything.',
				'factova'
			)
		);
	}
	if ( data.invoice_plugins?.length > 0 ) {
		add(
			'plugins',
			'info',
			sprintf(
				/* translators: %s: names of the plugins. */
				__(
					'There is another plugin that makes invoices (%s). Turn its invoices off so you do not have two numberings; its packing slips can stay.',
					'factova'
				),
				data.invoice_plugins.map( ( p ) => p.name ).join( ', ' )
			),
			{ label: __( 'See plugins', 'factova' ), href: 'plugins.php' }
		);
	}

	// 0.2.8 (petición de Alvaro): calculate the tax by the shipping address. A recommendation that
	// can be hidden, only inside Factova; the «outside_vat» item already says it when it applies.
	// Hidden only while the Canary Islands item (which already says it) is on screen, never because
	// that item was hidden: each recommendation is hidden by its own click.
	const basedOn = data.tax_based_on || 'shipping';
	if (
		'shipping' !== basedOn &&
		! outsideVatShown &&
		! dismissed.includes( 'tax_based_on' )
	) {
		add(
			'tax_based_on',
			'info',
			taxBasedOnText( basedOn ),
			config.taxSettingsUrl && {
				label: __( 'Open the tax settings', 'factova' ),
				href: config.taxSettingsUrl,
			},
			true
		);
	}

	if ( data.producer_ready && false === data.declaration_signed ) {
		// AUDITORIA AA-1: information only, issuing does not depend on the signature.
		add(
			'declaration_draft',
			'info',
			__(
				'The responsible declaration of this version of Factova is still a draft (not signed yet), so this copy is not a published version. Invoices are issued and sent to the AEAT as usual.',
				'factova'
			),
			{ label: __( 'See the declaration', 'factova' ), href: '#/about' }
		);
	}

	// Alerts of extensions that Factova does not know: shown as they come.
	const known = [
		'chain_integrity',
		'key_changed',
		'consent_outdated',
		'certificate',
		'consent',
		'rejected',
		'rectification_rejected',
		'rectification_pending',
		'held_orders',
		'accepted_with_errors',
		'certificate_expiry',
		'queue_stuck',
		'incident',
		'envelope_error',
		'missing_in_response',
		'possible_clone',
		'possible_restore',
	];
	( data.alerts || [] )
		.filter( ( a ) => ! known.includes( a.type ) )
		.forEach( ( a ) => add( 'alert-' + a.type, 'action', a.message ) );

	return items.sort( ( a, b ) => SEVERITY[ a.level ] - SEVERITY[ b.level ] );
};

const pauseLabel = ( reason ) =>
	( {
		clone: __( 'Possible copy of the shop', 'factova' ),
		cert: __( 'Certificate', 'factova' ),
		envelope_error: __( 'Submission refused by the AEAT', 'factova' ),
		consent: __( 'Consent withdrawn', 'factova' ),
	} )[ reason ] ||
	reason ||
	__( 'No', 'factova' );

function Attention( { items, onHide } ) {
	return (
		<Card className="factova-card factova-attention">
			<CardHeader>
				<h3>{ __( 'Needs your attention', 'factova' ) }</h3>
			</CardHeader>
			<CardBody>
				{ items.length === 0 ? (
					<p className="factova-all-good">
						{ __(
							'Everything is in order. You have nothing pending.',
							'factova'
						) }
					</p>
				) : (
					<ul className="factova-attention-list">
						{ items.map( ( item ) => (
							<li
								key={ item.id }
								className={ 'is-' + item.level }
							>
								<span className="factova-attention-level">
									{
										{
											block: __( 'Blocked', 'factova' ),
											action: __( 'To do', 'factova' ),
											info: __(
												'Information',
												'factova'
											),
										}[ item.level ]
									}
								</span>
								<span className="factova-attention-text">
									{ item.text }
									{ item.links?.length > 0 && (
										<span className="factova-attention-links">
											{ item.links.map( ( link ) => (
												<a
													key={ link.href }
													href={ link.href }
												>
													{ link.label }
												</a>
											) ) }
											{ item.more && (
												<a href={ item.more.href }>
													{ item.more.label }
												</a>
											) }
										</span>
									) }
								</span>
								{ item.action && (
									<Button
										variant="secondary"
										href={ item.action.href }
									>
										{ item.action.label }
									</Button>
								) }
								{ item.tip && onHide && (
									<Button
										variant="tertiary"
										onClick={ () => onHide( item.id ) }
									>
										{ __( 'Do not show again', 'factova' ) }
									</Button>
								) }
							</li>
						) ) }
					</ul>
				) }
			</CardBody>
		</Card>
	);
}

/**
 * Whether the URL says the setup has just ended (#/overview?ready=1, from the wizard).
 *
 * @param {string} hash location.hash.
 * @return {boolean} Just ended.
 */
export const justReady = ( hash ) =>
	/^#\/?overview\?(.*&)?ready=1(&|$)/.test( String( hash || '' ) );

/**
 * «Factova is ready…» (0.2.8): the end of the setup, shown once in the Overview.
 *
 * @param {Object}   props         Props.
 * @param {Object}   props.data    Overview data.
 * @param {Function} props.onClose Hides it.
 */
function ReadyCard( { data, onClose } ) {
	const production = 'production' === data.environment;
	return (
		<Card className="factova-card factova-ready">
			<CardHeader>
				<h3>
					{ __(
						'Factova is ready: it now makes your invoices',
						'factova'
					) }
				</h3>
			</CardHeader>
			<CardBody>
				{ production ? (
					<p>
						{ __(
							'From now on, every paid order gets its invoice and it is sent to the AEAT automatically.',
							'factova'
						) }
					</p>
				) : (
					<>
						<p>
							{ __(
								'You are in the test environment: the invoices have no fiscal validity. Next steps:',
								'factova'
							) }
						</p>
						<ol>
							<li>
								{ __(
									'Make a test order and look at its invoice in Invoices.',
									'factova'
								) }
							</li>
							<li>
								{ __(
									'Check the taxes with your adviser.',
									'factova'
								) }
							</li>
							<li>
								{ __(
									'When everything is right, go to production.',
									'factova'
								) }
							</li>
						</ol>
					</>
				) }
				<p>
					{ __(
						'You can review the issuer and its tax address in Invoices > Settings > Issuer, and the certificate in Invoices > Certificate, at any time.',
						'factova'
					) }
				</p>
				<Button variant="secondary" onClick={ onClose }>
					{ __( 'Got it', 'factova' ) }
				</Button>
			</CardBody>
		</Card>
	);
}

export default function Overview() {
	const [ data, setData ] = useState( null );
	const [ error, setError ] = useState( null );
	// 0.2.8: arriving from the end of the setup. The URL is cleaned so a reload does not repeat it.
	const [ ready, setReady ] = useState( () =>
		justReady( window.location.hash )
	);
	useEffect( () => {
		if ( ready ) {
			window.history.replaceState( null, '', '#/overview' );
		}
	}, [] ); // eslint-disable-line react-hooks/exhaustive-deps

	useEffect( () => {
		api( '/overview' ).then( setData, ( e ) =>
			setError( { text: errorText( e ), detail: errorDetail( e ) } )
		);
	}, [] );

	if ( error ) {
		return (
			<Notice
				status="error"
				isDismissible={ false }
				spokenMessage={ error.text }
			>
				{ error.text }
				<TechnicalDetails text={ error.detail } />
			</Notice>
		);
	}
	if ( ! data ) {
		return <Spinner />;
	}

	const dismiss = () =>
		api( '/welcome/dismiss', {} ).then( () =>
			setData( { ...data, welcome_dismissed: true } )
		);
	const hideTip = ( id ) =>
		api( '/tips/dismiss', { id } ).then( ( r ) =>
			setData( { ...data, dismissed_tips: r.dismissed_tips } )
		);
	const production = 'production' === data.environment;

	return (
		<div className="factova-overview">
			{ ready && (
				<ReadyCard data={ data } onClose={ () => setReady( false ) } />
			) }
			<Attention items={ attentionItems( data ) } onHide={ hideTip } />

			{ ! data.welcome_dismissed && (
				<Card className="factova-card">
					<CardHeader>
						<h3>{ __( 'Welcome to Factova', 'factova' ) }</h3>
					</CardHeader>
					<CardBody>
						<p>
							{ __(
								'Every invoice gets its billing record, chained with the previous one and sent to the AEAT. Records can never be edited or deleted: mistakes are fixed with a correction (subsanación), a corrective invoice or a cancellation.',
								'factova'
							) }
						</p>
						<Button variant="secondary" onClick={ dismiss }>
							{ __( 'Got it', 'factova' ) }
						</Button>
					</CardBody>
				</Card>
			) }

			<div className="factova-grid">
				<Card className="factova-card">
					<CardHeader>
						<h3>{ __( 'Environment', 'factova' ) }</h3>
					</CardHeader>
					<CardBody>
						<p className="factova-big">
							{ production
								? __( 'Production', 'factova' )
								: __( 'Test (no fiscal validity)', 'factova' ) }
						</p>
						<p>
							{ data.consent
								? __(
										'Sending to the AEAT: authorised.',
										'factova'
								  )
								: __(
										'Sending to the AEAT: not authorised.',
										'factova'
								  ) }
						</p>
						{ ! production &&
							data.setup_completed &&
							config.caps?.settings &&
							! data.production_disabled && (
								<>
									<p>
										{ __(
											'When you have checked everything with your adviser, go to production.',
											'factova'
										) }
									</p>
									<GoLiveButton
										otherPlugins={
											data.invoice_plugins?.length > 0
										}
									/>
								</>
							) }
					</CardBody>
				</Card>
				<Card className="factova-card">
					<CardHeader>
						<h3>{ _x( 'Pending', 'admin tab', 'factova' ) }</h3>
					</CardHeader>
					<CardBody>
						<p className="factova-big">
							{ sprintf(
								/* translators: %d: number of orders. */
								_n(
									'%d order on hold',
									'%d orders on hold',
									data.held_orders,
									'factova'
								),
								data.held_orders
							) }
						</p>
						<p>
							{ sprintf(
								/* translators: %d: number of refunds. */
								_n(
									'%d refund to confirm',
									'%d refunds to confirm',
									data.held_refunds,
									'factova'
								),
								data.held_refunds
							) }
						</p>
						<a href="#/pending">{ __( 'Review', 'factova' ) }</a>
					</CardBody>
				</Card>
				<Card className="factova-card">
					<CardHeader>
						<h3>{ __( 'Certificate', 'factova' ) }</h3>
					</CardHeader>
					<CardBody>
						{ ! data.certificate && (
							<p className="factova-important">
								{ __(
									'No certificate: sending to the AEAT is waiting.',
									'factova'
								) }
							</p>
						) }
						{ data.certificate?.error && (
							<p>
								{ __(
									'The stored certificate cannot be read. Upload it again.',
									'factova'
								) }
							</p>
						) }
						{ data.certificate?.subject && (
							<>
								<p className="factova-big">
									{ data.certificate.holder_name ||
										data.certificate.subject }
								</p>
								<p>
									{ sprintf(
										/* translators: 1: expiry date, 2: days left. */
										__(
											'Expires on %1$s (%2$d days).',
											'factova'
										),
										formatDate(
											data.certificate.not_after
										),
										data.certificate.days_left
									) }
								</p>
							</>
						) }
					</CardBody>
				</Card>
				<Card className="factova-card">
					<CardHeader>
						<h3>{ __( 'Unaltered invoices', 'factova' ) }</h3>
					</CardHeader>
					<CardBody>
						{ data.verification?.checked_at_gmt ? (
							<p>
								{ data.verification.failed?.length
									? __(
											'Last check: FAILED. Issuing is blocked.',
											'factova'
									  )
									: sprintf(
											/* translators: %s: local date and time. */
											__(
												'Last check: everything is correct (%s).',
												'factova'
											),
											formatGmt(
												data.verification.checked_at_gmt
											)
									  ) }
							</p>
						) : (
							<p>
								{ __(
									'Not checked yet: Factova checks every day on its own that no invoice has been altered.',
									'factova'
								) }
							</p>
						) }
					</CardBody>
				</Card>
			</div>

			<details className="factova-technical factova-chains">
				<summary>
					{ __( 'Details of the sending to the AEAT', 'factova' ) }
				</summary>
				{ data.chains.length === 0 ? (
					<p>{ __( 'No invoice has been sent yet.', 'factova' ) }</p>
				) : (
					<table className="widefat striped factova-table">
						<caption className="screen-reader-text">
							{ __(
								'Details of the sending to the AEAT',
								'factova'
							) }
						</caption>
						<thead>
							<tr>
								<th scope="col">
									{ __( 'Record series', 'factova' ) }
								</th>
								<th scope="col">
									{ __( 'Environment', 'factova' ) }
								</th>
								<th scope="col">
									{ __( 'Records', 'factova' ) }
								</th>
								<th scope="col">
									{ __( 'Waiting to be sent', 'factova' ) }
								</th>
								<th scope="col">
									{ __( 'With problems', 'factova' ) }
								</th>
								<th scope="col">
									{ __(
										'Last accepted submission',
										'factova'
									) }
								</th>
								<th scope="col">
									{ __( 'Paused', 'factova' ) }
								</th>
							</tr>
						</thead>
						<tbody>
							{ data.chains.map( ( chain ) => (
								<tr key={ chain.id }>
									<td>{ chain.id }</td>
									<td>
										{ environmentLabel(
											chain.environment
										) }
									</td>
									<td>{ chain.last_seq }</td>
									<td>
										{ Number( chain.not_sent ) > 0
											? sprintf(
													/* translators: %d: number of test records. */
													__(
														'%d of tests (not sent)',
														'factova'
													),
													Number( chain.not_sent )
											  )
											: chain.pending }
									</td>
									<td>{ chain.needs_action }</td>
									<td>
										{ formatGmt(
											chain.last_success_at_gmt
										) || '—' }
									</td>
									<td>
										{ pauseLabel( chain.paused_reason ) }
									</td>
								</tr>
							) ) }
						</tbody>
					</table>
				) }
			</details>
		</div>
	);
}
