/**
 * Pending: held orders («Issue» one by one), refunds whose split must be confirmed, and orders that
 * reached an issuing status while the plugin was deactivated. Orders held for another issuer can be
 * invoiced with the main NIF with an express confirmation (Lite 0.2.1).
 *
 * UX A11: each row offers the action that solves its reason (finish the setup, add the tax ID,
 * review the taxes…) instead of an «Issue» button that would fail.
 */
import {
	Button,
	CheckboxControl,
	Modal,
	Notice,
	Spinner,
	TextControl,
} from '@wordpress/components';
import { useEffect, useState } from '@wordpress/element';
import { __, _x, sprintf } from '@wordpress/i18n';
import {
	announce,
	api,
	config,
	errorDetail,
	errorText,
	formatDate,
	money,
	percent,
} from '../api';
import TechnicalDetails from '../components/details';

/**
 * Action that solves the reason of a held order, when «Issue» alone cannot (UX A11).
 *
 * @param {Object} order Held order.
 * @return {Object|null} { label, href, issueToo }.
 */
export const fixFor = ( order ) => {
	switch ( order.reason ) {
		case 'setup_incomplete':
		case 'consent_outdated':
			return config.caps?.settings
				? {
						label: __( 'Finish the setup', 'factova' ),
						href: config.setupUrl,
						issueToo: false,
				  }
				: null;
		case 'f2_over_limit':
		case 'tax_id_invalid':
		case 'full_invoice_required':
		case 'equivalence_surcharge_needs_full_invoice':
			return {
				label: __( 'Add the customer’s tax ID', 'factova' ),
				href: order.edit_url,
				issueToo: true,
			};
		case 'eu_consumer_no_vat':
		case 'eu_b2b_supply_unknown':
		case 'eu_b2b_goods_in_spain':
		case 'outside_vat_taxed':
			return {
				label: __( 'Correct the order', 'factova' ),
				href: order.edit_url,
				issueToo: true,
			};
		case 'tax_mapping_missing':
			return config.caps?.settings
				? {
						label: __( 'Review the taxes', 'factova' ),
						href: '#/settings',
						issueToo: true,
				  }
				: null;
		case 'possible_clone':
		case 'restored_backup':
		case 'chain_integrity':
		case 'key_changed':
		case 'secret_required':
			return config.caps?.settings
				? {
						label: __( 'See Tools', 'factova' ),
						href: '#/tools',
						issueToo: false,
				  }
				: null;
		case 'series_invalid':
		case 'duplicate_number':
			return config.caps?.settings
				? {
						label: __( 'Review the numbering', 'factova' ),
						href: '#/settings',
						issueToo: true,
				  }
				: null;
		default:
			return null;
	}
};

export default function Pending() {
	const [ data, setData ] = useState( null );
	const [ error, setError ] = useState( null );
	const [ result, setResult ] = useState( null );
	const [ busy, setBusy ] = useState( 0 );
	const [ releasing, setReleasing ] = useState( null );
	const [ vatOrder, setVatOrder ] = useState( null );

	const load = () =>
		api( '/pending' ).then( setData, ( e ) =>
			setError( { text: errorText( e ), detail: errorDetail( e ) } )
		);
	useEffect( () => {
		load();
	}, [] );

	const show = ( answer ) => {
		const text = answer.ok
			? __(
					'Invoice issued. It will be sent to the AEAT automatically.',
					'factova'
			  )
			: answer.message;
		setResult( { ok: answer.ok, text } );
		announce( text );
		setBusy( 0 );
		load();
	};
	const failed = ( e ) => {
		setResult( {
			ok: false,
			text: errorText( e ),
			detail: errorDetail( e ),
		} );
		setBusy( 0 );
	};

	const issue = ( orderId, action = 'issue' ) => {
		setBusy( orderId );
		api( '/pending/orders/' + orderId + '/' + action, {} ).then(
			show,
			failed
		);
	};

	const release = ( orderId ) => {
		setBusy( orderId );
		setReleasing( null );
		api( '/pending/orders/' + orderId + '/release', {
			confirm: true,
			nonce: data.release_nonce,
		} ).then( show, failed );
	};

	// 0.2.8 (G-1): the merchant confirms the EU VAT number checked in VIES.
	const confirmVat = ( orderId ) => {
		setBusy( orderId );
		setVatOrder( null );
		api( '/pending/orders/' + orderId + '/eu-vat', {
			confirm: true,
			nonce: data.eu_vat_nonce,
		} ).then( show, failed );
	};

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

	return (
		<div className="factova-pending">
			{ result && (
				<Notice
					status={ result.ok ? 'success' : 'warning' }
					onRemove={ () => setResult( null ) }
					spokenMessage={ result.text }
				>
					{ result.text }
					<TechnicalDetails text={ result.detail } />
				</Notice>
			) }
			<h3>{ __( 'Orders waiting for their invoice', 'factova' ) }</h3>
			{ data.orders.length === 0 ? (
				<p className="factova-all-good">
					{ __(
						'All up to date: no order is waiting for its invoice.',
						'factova'
					) }
				</p>
			) : (
				<table className="widefat striped factova-table">
					<caption className="screen-reader-text">
						{ __( 'Orders on hold', 'factova' ) }
					</caption>
					<thead>
						<tr>
							<th scope="col">{ __( 'Order', 'factova' ) }</th>
							<th scope="col">{ __( 'Date', 'factova' ) }</th>
							<th scope="col" className="num">
								{ __( 'Total', 'factova' ) }
							</th>
							<th scope="col">{ __( 'Reason', 'factova' ) }</th>
							<th scope="col">
								<span className="screen-reader-text">
									{ __( 'Actions', 'factova' ) }
								</span>
							</th>
						</tr>
					</thead>
					<tbody>
						{ data.orders.map( ( order ) => {
							const fix = fixFor( order );
							return (
								<tr key={ order.order_id }>
									<td>
										<a href={ order.edit_url }>
											#{ order.number }
										</a>{ ' ' }
										{ order.customer }
									</td>
									<td>{ formatDate( order.date ) }</td>
									<td className="num">
										{ money( order.total ) }
									</td>
									<td>
										{ order.message }
										{ order.rectification && (
											<p className="factova-proposal">
												<strong>
													{ sprintf(
														/* translators: 1: corrective invoice type (R1 or R5), 2: amount, 3: invoice number. */
														__(
															'Proposed: corrective invoice %1$s for %2$s on invoice %3$s.',
															'factova'
														),
														order.rectification
															.type,
														money(
															-order.rectification
																.outstanding
														),
														order.rectification
															.invoice
													) }
												</strong>{ ' ' }
												{ order.rectification
													.corrected > 0 &&
													__(
														'Refunds and corrective invoices already issued are deducted.',
														'factova'
													) }
											</p>
										) }
									</td>
									<td className="factova-row-actions">
										{ fix && (
											<Button
												variant={
													fix.issueToo
														? 'secondary'
														: 'primary'
												}
												href={ fix.href }
											>
												{ fix.label }
											</Button>
										) }
										{ config.caps?.issue &&
											( ! fix || fix.issueToo ) &&
											( order.rectification ? (
												<Button
													variant="primary"
													isBusy={
														busy === order.order_id
													}
													disabled={ busy > 0 }
													onClick={ () =>
														issue(
															order.order_id,
															'rectify'
														)
													}
												>
													{ __(
														'Issue corrective invoice',
														'factova'
													) }
												</Button>
											) : (
												<Button
													variant={
														fix
															? 'tertiary'
															: 'secondary'
													}
													isBusy={
														busy === order.order_id
													}
													disabled={ busy > 0 }
													onClick={ () =>
														issue( order.order_id )
													}
												>
													{ 'reinvoice_needed' ===
													order.reason
														? __(
																'Issue new invoice',
																'factova'
														  )
														: _x(
																'Issue',
																'button: issue the invoice now',
																'factova'
														  ) }
												</Button>
											) ) }
										{ config.caps?.issue &&
											'eu_b2b_unverified' ===
												order.reason && (
												<Button
													variant="secondary"
													disabled={ busy > 0 }
													onClick={ () =>
														setVatOrder( order )
													}
												>
													{ __(
														'I checked the VAT number…',
														'factova'
													) }
												</Button>
											) }
										{ config.caps?.issue &&
											order.release && (
												<Button
													variant="link"
													disabled={ busy > 0 }
													onClick={ () =>
														setReleasing( order )
													}
												>
													{ __(
														'Invoice with the main NIF…',
														'factova'
													) }
												</Button>
											) }
									</td>
								</tr>
							);
						} ) }
					</tbody>
				</table>
			) }

			{ vatOrder && (
				<EuVatModal
					order={ vatOrder }
					onConfirm={ () => confirmVat( vatOrder.order_id ) }
					onClose={ () => setVatOrder( null ) }
				/>
			) }

			{ releasing && (
				<ReleaseModal
					order={ releasing }
					primary={ data.primary }
					onConfirm={ () => release( releasing.order_id ) }
					onClose={ () => setReleasing( null ) }
				/>
			) }

			<h3>{ __( 'Refunds to confirm', 'factova' ) }</h3>
			{ data.refunds.length === 0 ? (
				<p className="factova-all-good">
					{ __( 'No refund to confirm.', 'factova' ) }
				</p>
			) : (
				data.refunds.map( ( refund ) => (
					<Refund
						key={ refund.refund_id }
						refund={ refund }
						onDone={ show }
						onIssue={ () =>
							api(
								'/pending/refunds/' +
									refund.refund_id +
									'/issue',
								{}
							).then( show, failed )
						}
					/>
				) )
			) }

			{ data.deactivation.length > 0 && (
				<>
					<h3>
						{ __(
							'Orders completed while Factova was deactivated',
							'factova'
						) }
					</h3>
					<ul>
						{ data.deactivation.map( ( order ) => (
							<li key={ order.order_id }>
								<a href={ order.edit_url }>#{ order.number }</a>{ ' ' }
								{ config.caps?.issue && (
									<Button
										variant="link"
										onClick={ () =>
											issue( order.order_id )
										}
									>
										{ _x(
											'Issue',
											'button: issue the invoice now',
											'factova'
										) }
									</Button>
								) }
							</li>
						) ) }
					</ul>
				</>
			) }
		</div>
	);
}

/**
 * «I checked the VAT number» (0.2.8, G-1): a sale without Spanish VAT to a business of another EU
 * country (goods: intra-Community supply E5; services: not subject, AUDITORIA-0.2.8-B B-A1) needs
 * the EU VAT number of the customer valid in VIES.
 *
 * @param {Object}   props           Props.
 * @param {Object}   props.order     Held order.
 * @param {Function} props.onConfirm Confirmation.
 * @param {Function} props.onClose   Close.
 */
function EuVatModal( { order, onConfirm, onClose } ) {
	const [ checked, setChecked ] = useState( false );
	return (
		<Modal
			title={ sprintf(
				/* translators: %s: order number. */
				__( 'EU VAT number of order #%s', 'factova' ),
				order.number
			) }
			onRequestClose={ onClose }
		>
			<p>
				{ __(
					'A sale without VAT to a business of another EU country goes without Spanish VAT only if the VAT number of the customer is valid in VIES, the system of the European Commission. Goods shipped to it are an intra-Community supply (exempt, art. 25 of the VAT law, E5); services and products without shipping are not subject in Spain (the customer pays the VAT in its country) and use their own row of the tax mapping.',
					'factova'
				) }
			</p>
			<ol>
				<li>
					<a
						href="https://ec.europa.eu/taxation_customs/vies/"
						target="_blank"
						rel="noopener noreferrer"
					>
						{ __( 'Open VIES (European Commission)', 'factova' ) }
					</a>{ ' ' }
					{ sprintf(
						/* translators: %s: EU VAT number. */
						__( 'and check the number %s.', 'factova' ),
						order.tax_id
					) }
				</li>
				<li>
					{ __(
						'Keep the proof (a screenshot or the consultation number) with the order.',
						'factova'
					) }
				</li>
			</ol>
			<p>
				{ __(
					'If the number is not valid, do not confirm: the sale carries Spanish VAT. Correct the order in WooCommerce and press Issue.',
					'factova'
				) }
			</p>
			<CheckboxControl
				__nextHasNoMarginBottom
				label={ __(
					'I checked this VAT number in VIES and it is valid. The invoice will be issued without Spanish VAT: goods as an intra-Community supply (E5), services as set in the tax mapping.',
					'factova'
				) }
				checked={ checked }
				onChange={ setChecked }
			/>
			<div className="factova-modal-actions">
				<Button variant="tertiary" onClick={ onClose }>
					{ __( 'Cancel', 'factova' ) }
				</Button>
				<Button
					variant="primary"
					disabled={ ! checked }
					onClick={ onConfirm }
				>
					{ __( 'Confirm and issue', 'factova' ) }
				</Button>
			</div>
		</Modal>
	);
}

/**
 * Express confirmation before an order held for another issuer is invoiced with the main NIF.
 *
 * @param {Object}   props           Props.
 * @param {Object}   props.order     Held order.
 * @param {Object}   props.primary   Main issuer { nif, name }.
 * @param {Function} props.onConfirm Confirmed.
 * @param {Function} props.onClose   Cancelled.
 */
function ReleaseModal( { order, primary, onConfirm, onClose } ) {
	const [ checked, setChecked ] = useState( false );
	const company = primary
		? sprintf(
				/* translators: 1: company name, 2: NIF. */
				__( '%1$s (NIF %2$s)', 'factova' ),
				primary.name,
				primary.nif
		  )
		: '';
	return (
		<Modal
			title={ sprintf(
				/* translators: %s: order number. */
				__( 'Invoice order #%s with the main NIF', 'factova' ),
				order.number
			) }
			onRequestClose={ onClose }
		>
			<p>{ order.message }</p>
			<p>
				{ __(
					'The invoice of this sale will be issued by the main company and sent to the AEAT with its NIF. It can never be moved to another NIF afterwards, and a note and an event remain.',
					'factova'
				) }
			</p>
			<CheckboxControl
				__nextHasNoMarginBottom
				label={ sprintf(
					/* translators: %s: main company with its NIF. */
					__(
						'I confirm that this sale is invoiced by the main company: %s.',
						'factova'
					),
					company
				) }
				checked={ checked }
				onChange={ setChecked }
			/>
			<div className="factova-modal-actions">
				<Button variant="tertiary" onClick={ onClose }>
					{ __( 'Cancel', 'factova' ) }
				</Button>
				<Button
					variant="primary"
					disabled={ ! checked || ! primary }
					onClick={ onConfirm }
				>
					{ __( 'Invoice with the main NIF', 'factova' ) }
				</Button>
			</div>
		</Modal>
	);
}

/**
 * Title of a refund (UX A11): the order number and the date, never the internal refund id.
 *
 * @param {Object} refund Held refund.
 * @return {string} Title.
 */
const refundTitle = ( refund ) =>
	sprintf(
		/* translators: 1: amount, 2: order number, 3: date. */
		__( 'Refund of %1$s on order #%2$s (%3$s)', 'factova' ),
		money( Math.abs( refund.amount ) ),
		refund.number || refund.order_id,
		formatDate( refund.date )
	);

function Refund( { refund, onDone, onIssue } ) {
	const [ parts, setParts ] = useState(
		Object.fromEntries(
			refund.lines.map( ( l ) => [
				l.tax_line_id,
				( Math.abs( l.proposed ) / 100 ).toFixed( 2 ),
			] )
		)
	);
	const [ busy, setBusy ] = useState( false );
	const [ error, setError ] = useState( null );
	const cents = ( value ) =>
		Math.round(
			parseFloat( String( value ).replace( ',', '.' ) || '0' ) * 100
		);
	const sum = Object.values( parts ).reduce( ( s, v ) => s + cents( v ), 0 );
	const target = Math.abs( refund.amount );

	if ( refund.lines.length === 0 ) {
		return (
			<div className="factova-refund">
				<p>
					<strong>{ refundTitle( refund ) }</strong>
				</p>
				<p>{ refund.message }</p>
				{ config.caps?.issue && (
					<Button variant="secondary" onClick={ onIssue }>
						{ _x(
							'Issue',
							'button: issue the invoice now',
							'factova'
						) }
					</Button>
				) }
			</div>
		);
	}

	const confirm = () => {
		setBusy( true );
		const allocation = Object.fromEntries(
			Object.entries( parts ).map( ( [ k, v ] ) => [ k, -cents( v ) ] )
		);
		api( '/pending/refunds/' + refund.refund_id + '/allocation', {
			allocation,
		} ).then(
			( answer ) => {
				setBusy( false );
				onDone( answer );
			},
			( e ) => {
				setBusy( false );
				setError( { text: errorText( e ), detail: errorDetail( e ) } );
			}
		);
	};

	return (
		<fieldset className="factova-refund">
			<legend>{ refundTitle( refund ) }</legend>
			<p>{ refund.message }</p>
			<p>
				{ __(
					'Proposed split, proportional to each tax rate of the invoice. Adjust it if the refund was for specific items.',
					'factova'
				) }
			</p>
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
			{ refund.lines.map( ( line ) => (
				<TextControl
					__nextHasNoMarginBottom
					key={ line.tax_line_id }
					type="number"
					step="0.01"
					min="0"
					label={ sprintf(
						/* translators: 1: VAT rate with its % sign, 2: gross amount of the invoice at that rate. */
						__(
							'Refunded with %1$s VAT (on the invoice: %2$s)',
							'factova'
						),
						percent( line.rate ?? '0' ),
						money( line.gross )
					) }
					value={ parts[ line.tax_line_id ] }
					onChange={ ( v ) =>
						setParts( { ...parts, [ line.tax_line_id ]: v } )
					}
				/>
			) ) }
			<p aria-live="polite">
				{ sprintf(
					/* translators: 1: sum, 2: refund amount. */
					__( 'Sum: %1$s of %2$s', 'factova' ),
					money( sum ),
					money( target )
				) }
			</p>
			<Button
				variant="primary"
				isBusy={ busy }
				disabled={ busy || sum !== target || ! config.caps?.issue }
				onClick={ confirm }
			>
				{ __( 'Confirm and issue the corrective invoice', 'factova' ) }
			</Button>
		</fieldset>
	);
}
