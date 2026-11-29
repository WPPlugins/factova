/**
 * Invoices: paged list with filters, read-only detail (frozen data, tax lines, records with their
 * fingerprint, AEAT answers) and the cancellation, which creates a new record. Nothing here edits an
 * invoice or a record.
 */
import {
	Button,
	Modal,
	Notice,
	SelectControl,
	Slot,
	Spinner,
	TextControl,
	TextareaControl,
} from '@wordpress/components';
import { useEffect, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import { applyFilters } from '@wordpress/hooks';
import {
	ManualForm,
	SubstituteForm,
	RectifyForm,
	CorrectForm,
} from '../components/forms';
import TechnicalDetails from '../components/details';
import {
	config,
	announce,
	api,
	errorDetail,
	errorText,
	formatDate,
	formatGmt,
	money,
	percent,
	statusLabel,
	statusTone,
	warningTitle,
} from '../api';

const types = [ '', 'F1', 'F2', 'F3', 'R1', 'R2', 'R3', 'R4', 'R5' ];

/**
 * Link between a corrective invoice and the invoice it corrects, and the «Fully / Partly corrected»
 * mark of an original (DECISIONES «Las rectificativas tienen que verse en el plugin»).
 *
 * @param {Object}   props      Props.
 * @param {Object}   props.item Invoice summary.
 * @param {Function} props.open Opens an invoice.
 */
export function Rectified( { item, open } ) {
	if ( item.rectifies ) {
		return (
			<div className="factova-rectifies">
				{ __( 'Corrects', 'factova' ) }{ ' ' }
				<Button
					variant="link"
					onClick={ () => open( item.rectifies.id ) }
				>
					{ item.rectifies.number }
				</Button>
			</div>
		);
	}
	const state = item.rectified?.state;
	if ( 'total' !== state && 'partial' !== state ) {
		return null;
	}
	return (
		<div>
			<span
				className={
					'factova-badge is-' +
					( 'total' === state ? 'error' : 'warning' )
				}
			>
				{ 'total' === state
					? __( 'Fully corrected', 'factova' )
					: __( 'Partly corrected', 'factova' ) }
			</span>{ ' ' }
			{ item.rectified.rectifications.map( ( r ) => (
				<Button
					key={ r.id }
					variant="link"
					onClick={ () => open( r.id ) }
					className="factova-rectification-link"
				>
					{ r.number }
				</Button>
			) ) }
		</div>
	);
}

/**
 * Customer column: simplified invoices carry no customer data (UX M12).
 *
 * @param {Object} item Invoice summary.
 * @return {string} Text.
 */
const customerText = ( item ) => {
	if ( item.recipient ) {
		return item.recipient;
	}
	return 'F2' === item.type || 'R5' === item.type
		? __( 'No data (ticket)', 'factova' )
		: '—';
};

/**
 * Empty list (UX M12): explains how the first invoice is made.
 *
 * @param {Object}   props          Props.
 * @param {boolean}  props.filtered A filter is applied.
 * @param {Function} props.onManual Opens the manual form.
 */
function Empty( { filtered, onManual } ) {
	if ( filtered ) {
		return <p>{ __( 'No invoice matches these filters.', 'factova' ) }</p>;
	}
	return (
		<div className="factova-empty">
			<p>
				{ __(
					'There are no invoices yet. They are made on their own when an order is paid (or completed, depending on your settings). Do you want to see it? Make a test order.',
					'factova'
				) }
			</p>
			{ config.caps?.issue && (
				<Button variant="secondary" onClick={ onManual }>
					{ __( 'Create a manual invoice', 'factova' ) }
				</Button>
			) }
		</div>
	);
}

/**
 * Filters and invoice asked by the URL (0.2.8): «#/invoices?id=12» opens an invoice and
 * «#/invoices?status=accepted_with_errors&open=1&aeat_code=2004» filters the list (Overview links).
 *
 * @param {string} hash location.hash.
 * @return {Object} { id, status, open, aeat_code }.
 */
export const fromInvoicesHash = ( hash ) => {
	const params = new URLSearchParams(
		String( hash || '' ).split( '?' )[ 1 ] || ''
	);
	const code = params.get( 'aeat_code' ) || '';
	return {
		id: Math.max( 0, parseInt( params.get( 'id' ) || '0', 10 ) || 0 ),
		status: params.get( 'status' ) || '',
		open: '1' === params.get( 'open' ) ? '1' : '',
		aeat_code: /^\d+$/.test( code ) ? code : '',
	};
};

export default function Invoices() {
	const asked = fromInvoicesHash( window.location.hash );
	const [ filters, setFilters ] = useState( {
		type: '',
		kind: '',
		status: asked.status,
		open: asked.open,
		aeat_code: asked.aeat_code,
		search: '',
		page: 1,
	} );
	const [ list, setList ] = useState( null );
	const [ error, setError ] = useState( null );
	const [ openId, setOpenId ] = useState( asked.id );
	const [ form, setForm ] = useState( '' );
	const closeForm = () => {
		setForm( '' );
		setFilters( { ...filters } );
	};

	useEffect( () => {
		const query = new URLSearchParams(
			Object.entries( filters ).filter( ( [ , v ] ) => '' !== v )
		).toString();
		setList( null );
		api( '/invoices?' + query ).then( setList, ( e ) =>
			setError( { text: errorText( e ), detail: errorDetail( e ) } )
		);
	}, [ filters ] );

	const set = ( key ) => ( value ) =>
		setFilters( {
			...filters,
			[ key ]: value,
			// The status chosen by hand replaces the filter of the Overview link.
			...( 'status' === key ? { open: '', aeat_code: '' } : {} ),
			page: 1,
		} );
	const clearHash = () => {
		if ( window.location.hash.includes( '?' ) ) {
			window.history.replaceState( null, '', '#/invoices' );
		}
	};
	const filtered =
		'' !== filters.type ||
		'' !== filters.kind ||
		'' !== filters.status ||
		'' !== filters.aeat_code ||
		'' !== filters.search;

	return (
		<div className="factova-invoices">
			{ list?.issuer_address_missing && (
				<Notice status="warning" isDismissible={ false }>
					{ __(
						'The tax address of the issuer is missing or incomplete: complete invoices must show it. Complete it in Settings > Issuer. Invoices are still issued.',
						'factova'
					) }{ ' ' }
					{ config.caps?.settings && (
						<a href="#/settings">
							{ __( 'Complete the address', 'factova' ) }
						</a>
					) }
				</Notice>
			) }
			{ config.caps?.issue && (
				<div className="factova-buttons factova-actions">
					<Button
						variant="primary"
						onClick={ () => setForm( 'manual' ) }
					>
						{ __( 'New manual invoice', 'factova' ) }
					</Button>
					<Button
						variant="secondary"
						onClick={ () => setForm( 'f3' ) }
						aria-describedby="factova-f3-help"
					>
						{ __(
							'Turn tickets into a complete invoice (F3)',
							'factova'
						) }
					</Button>
					<span id="factova-f3-help" className="description">
						{ __(
							'When a customer asks for an invoice with their data for purchases that already had a ticket.',
							'factova'
						) }
					</span>
				</div>
			) }
			{ 'manual' === form && <ManualForm onClose={ closeForm } /> }
			{ 'f3' === form && <SubstituteForm onClose={ closeForm } /> }
			<div className="factova-filters">
				<SelectControl
					__nextHasNoMarginBottom
					label={ __( 'Type', 'factova' ) }
					value={ filters.type }
					options={ types.map( ( t ) => ( {
						value: t,
						label: t || __( 'All', 'factova' ),
					} ) ) }
					onChange={ set( 'type' ) }
				/>
				<SelectControl
					__nextHasNoMarginBottom
					label={ __( 'Show', 'factova' ) }
					value={ filters.kind }
					options={ [
						{ value: '', label: __( 'All invoices', 'factova' ) },
						{
							value: 'rectifications',
							label: __( 'Corrective invoices only', 'factova' ),
						},
						{
							value: 'originals',
							label: __(
								'Invoices only (F1, F2, F3)',
								'factova'
							),
						},
					] }
					onChange={ set( 'kind' ) }
				/>
				<SelectControl
					__nextHasNoMarginBottom
					label={ __( 'AEAT status', 'factova' ) }
					value={ filters.status }
					options={ [
						{ value: '', label: __( 'All', 'factova' ) },
						{ value: 'pending', label: statusLabel( 'pending' ) },
						{ value: 'accepted', label: statusLabel( 'accepted' ) },
						{
							value: 'accepted_with_errors',
							label: statusLabel( 'accepted_with_errors' ),
						},
						{ value: 'rejected', label: statusLabel( 'rejected' ) },
					] }
					onChange={ set( 'status' ) }
				/>
				<TextControl
					__nextHasNoMarginBottom
					label={ __( 'Number or order', 'factova' ) }
					value={ filters.search }
					onChange={ set( 'search' ) }
				/>
			</div>
			{ ( '' !== filters.open || '' !== filters.aeat_code ) && (
				<Notice status="info" isDismissible={ false }>
					{ '' !== filters.aeat_code
						? sprintf(
								/* translators: %s: error code of the AEAT. */
								__(
									'Showing the invoices accepted with the warning %s of the AEAT that are still to review.',
									'factova'
								),
								filters.aeat_code
						  )
						: __(
								'Showing the invoices accepted with errors that are still to review.',
								'factova'
						  ) }{ ' ' }
					<Button
						variant="link"
						onClick={ () => {
							clearHash();
							setFilters( {
								...filters,
								open: '',
								aeat_code: '',
								page: 1,
							} );
						} }
					>
						{ __( 'Show all the invoices', 'factova' ) }
					</Button>
				</Notice>
			) }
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
			{ ! list && ! error && <Spinner /> }
			{ list && list.items.length === 0 && (
				<Empty
					filtered={ filtered }
					onManual={ () => setForm( 'manual' ) }
				/>
			) }
			{ list && list.items.length > 0 && (
				<>
					<p className="factova-count" aria-live="polite">
						{ sprintf(
							/* translators: %d: number of invoices. */
							_n(
								'%d invoice',
								'%d invoices',
								list.total,
								'factova'
							),
							list.total
						) }
					</p>
					<table className="widefat striped factova-table">
						<caption className="screen-reader-text">
							{ __( 'Invoices', 'factova' ) }
						</caption>
						<thead>
							<tr>
								<th scope="col">
									{ __( 'Number', 'factova' ) }
								</th>
								<th scope="col">{ __( 'Date', 'factova' ) }</th>
								<th scope="col">{ __( 'Type', 'factova' ) }</th>
								<th scope="col">
									{ __( 'Customer', 'factova' ) }
								</th>
								<th scope="col">
									{ __( 'Order', 'factova' ) }
								</th>
								<th scope="col" className="num">
									{ __( 'Total', 'factova' ) }
								</th>
								<th scope="col">{ __( 'AEAT', 'factova' ) }</th>
							</tr>
						</thead>
						<tbody>
							{ list.items.map( ( item ) => (
								<tr key={ item.id }>
									<td>
										<Button
											variant="link"
											onClick={ () =>
												setOpenId( item.id )
											}
										>
											{ item.number }
										</Button>
									</td>
									<td>{ formatDate( item.issue_date ) }</td>
									<td>
										{ item.type }
										{ item.last_kind === 'anulacion'
											? ' · ' +
											  __( 'cancelled', 'factova' )
											: '' }
										<Rectified
											item={ item }
											open={ setOpenId }
										/>
									</td>
									<td>{ customerText( item ) }</td>
									<td>{ item.order_id || '—' }</td>
									<td className="num">
										{ money( item.total ) }
									</td>
									<td>
										<span
											className={
												'factova-badge is-' +
												( item.cancelled
													? 'info'
													: statusTone(
															item.aeat_status
													  ) )
											}
										>
											{ item.cancelled
												? __(
														'Cancelled (anulada)',
														'factova'
												  )
												: statusLabel(
														item.aeat_status
												  ) }
										</span>
									</td>
								</tr>
							) ) }
						</tbody>
					</table>
					{ list.pages > 1 && (
						<div className="factova-pager">
							<Button
								variant="secondary"
								disabled={ filters.page <= 1 }
								onClick={ () =>
									setFilters( {
										...filters,
										page: filters.page - 1,
									} )
								}
							>
								{ __( 'Previous', 'factova' ) }
							</Button>
							<span>
								{ sprintf(
									/* translators: 1: page, 2: pages. */
									__( 'Page %1$d of %2$d', 'factova' ),
									filters.page,
									list.pages
								) }
							</span>
							<Button
								variant="secondary"
								disabled={ filters.page >= list.pages }
								onClick={ () =>
									setFilters( {
										...filters,
										page: filters.page + 1,
									} )
								}
							>
								{ __( 'Next', 'factova' ) }
							</Button>
						</div>
					) }
				</>
			) }
			{ openId > 0 && (
				<Detail
					id={ openId }
					onClose={ () => {
						clearHash();
						setOpenId( 0 );
					} }
					onOpen={ setOpenId }
					onChanged={ () => setFilters( { ...filters } ) }
				/>
			) }
		</div>
	);
}

const recordKind = ( record ) => {
	if ( record.kind === 'anulacion' ) {
		return __( 'Cancellation', 'factova' );
	}
	return record.subsanacion === 'S'
		? __( 'Correction', 'factova' )
		: __( 'Invoice record', 'factova' );
};

/**
 * State at the AEAT in one sentence (UX M10), from the last record of the invoice.
 *
 * @param {Object} invoice Detail.
 * @return {Object|null} { tone, text }.
 */
const aeatState = ( invoice ) => {
	const last = invoice.records?.[ invoice.records.length - 1 ];
	if ( ! last ) {
		return null;
	}
	const answered = invoice.responses?.[ invoice.responses.length - 1 ];
	switch ( last.status ) {
		case 'accepted':
			return {
				tone: 'success',
				text: answered
					? sprintf(
							/* translators: %s: local date and time. */
							__( 'Accepted by the AEAT on %s.', 'factova' ),
							formatGmt( answered.received_at_gmt )
					  )
					: __( 'Accepted by the AEAT.', 'factova' ),
			};
		case 'accepted_with_errors':
			return {
				tone: 'warning',
				text: __(
					'Accepted with errors: the AEAT admitted it but warns about a problem. Read its message below.',
					'factova'
				),
			};
		case 'rejected':
			return {
				tone: 'error',
				text: __(
					'Rejected: the AEAT did not admit it. Read its message below and correct it.',
					'factova'
				),
			};
		case 'superseded':
			return {
				tone: 'info',
				text: __( 'Replaced by a later record.', 'factova' ),
			};
		default:
			return {
				tone: 'info',
				text: __(
					'Pending sending: Factova will send it in the next few minutes.',
					'factova'
				),
			};
	}
};

/**
 * Status of a record in the answer of the AEAT, in words.
 *
 * @param {string} state EstadoRegistro.
 * @return {string} Text.
 */
const answerState = ( state ) =>
	( {
		Correcto: __( 'Accepted', 'factova' ),
		AceptadoConErrores: __( 'Accepted with errors', 'factova' ),
		Incorrecto: __( 'Rejected', 'factova' ),
	} )[ state ] ||
	state ||
	'';

function Detail( { id, onClose, onChanged, onOpen } ) {
	const [ invoice, setInvoice ] = useState( null );
	const [ error, setError ] = useState( null );
	const [ cancelling, setCancelling ] = useState( false );
	const [ reason, setReason ] = useState( '' );
	const [ confirm, setConfirm ] = useState( '' );
	const [ busy, setBusy ] = useState( false );
	const [ done, setDone ] = useState( '' );

	const load = () =>
		api( '/invoices/' + id ).then( setInvoice, ( e ) =>
			setError( { text: errorText( e ), detail: errorDetail( e ) } )
		);
	useEffect( () => {
		load();
	}, [ id ] ); // eslint-disable-line react-hooks/exhaustive-deps

	const [ action, setAction ] = useState( '' );
	const closeAction = () => {
		setAction( '' );
		load();
		onChanged();
	};
	const cancel = () => {
		setBusy( true );
		setError( null );
		api( '/invoices/' + id + '/cancel', {
			reason,
			confirm_number: confirm,
		} ).then(
			() => {
				const text = __(
					'The cancellation record was created and will be sent to the AEAT.',
					'factova'
				);
				setDone( text );
				announce( text );
				setCancelling( false );
				setBusy( false );
				load();
				onChanged();
			},
			( e ) => {
				setError( { text: errorText( e ), detail: errorDetail( e ) } );
				setBusy( false );
			}
		);
	};

	// 0.2.8: «Reviewed, no changes needed» on an invoice accepted with errors.
	const review = () => {
		setBusy( true );
		setError( null );
		api( '/invoices/' + id + '/reviewed', {
			confirm: true,
			nonce: invoice.review_nonce,
		} ).then(
			( r ) => {
				const text = __(
					'Marked as reviewed: the warning leaves the Overview.',
					'factova'
				);
				setInvoice( r );
				setDone( text );
				announce( text );
				setBusy( false );
				onChanged();
			},
			( e ) => {
				setError( { text: errorText( e ), detail: errorDetail( e ) } );
				setBusy( false );
			}
		);
	};

	const cancelled = invoice?.records?.some(
		( r ) => r.kind === 'anulacion' && r.status !== 'rejected'
	);
	const state = invoice ? aeatState( invoice ) : null;

	return (
		<Modal
			title={
				invoice
					? sprintf(
							/* translators: %s: invoice number. */ __(
								'Invoice %s',
								'factova'
							),
							invoice.number
					  )
					: __( 'Invoice', 'factova' )
			}
			onRequestClose={ onClose }
			size="large"
		>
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
			{ done && (
				<Notice status="success" isDismissible={ false }>
					{ done }
				</Notice>
			) }
			{ ! invoice && ! error && <Spinner /> }
			{ invoice && 'rectify' === action && (
				<RectifyForm
					inline
					invoice={ invoice }
					onClose={ closeAction }
				/>
			) }
			{ invoice && 'correct' === action && (
				<CorrectForm
					inline
					invoice={ invoice }
					codes={ invoice.codes }
					onClose={ closeAction }
				/>
			) }
			{ invoice && '' === action && (
				<div className="factova-detail">
					{ state && (
						<section className="factova-aeat-state">
							<h3>{ __( 'State at the AEAT', 'factova' ) }</h3>
							<Notice
								status={ state.tone }
								isDismissible={ false }
							>
								{ state.text }
							</Notice>
							{ invoice.warning_open && (
								<div className="factova-review">
									{ invoice.last_error && (
										<p>
											<strong>
												{ warningTitle(
													invoice.last_error.code,
													invoice.last_error.text
												) }
											</strong>
										</p>
									) }
									<p>
										{ __(
											'If the warning needs a change, correct the record (subsanación). If you checked it and nothing has to change, mark it as reviewed: the warning leaves the Overview. It is recorded in the event log; the invoice and its record at the AEAT do not change.',
											'factova'
										) }
									</p>
									{ invoice.review_nonce && (
										<Button
											variant="secondary"
											isBusy={ busy }
											disabled={ busy }
											onClick={ review }
										>
											{ __(
												'Reviewed, no changes needed',
												'factova'
											) }
										</Button>
									) }
								</div>
							) }
							{ ! invoice.warning_open &&
								'accepted_with_errors' ===
									invoice.aeat_status && (
									<p className="description">
										{ __(
											'You marked the warning of the AEAT as reviewed.',
											'factova'
										) }
									</p>
								) }
						</section>
					) }
					<dl className="factova-dl">
						<dt>{ __( 'Type', 'factova' ) }</dt>
						<dd>
							{ invoice.type }
							{ invoice.rectification_type
								? ' (' + invoice.rectification_type + ')'
								: '' }
						</dd>
						<dt>{ __( 'Issue date', 'factova' ) }</dt>
						<dd>{ formatDate( invoice.issue_date ) }</dd>
						<dt>{ __( 'Customer', 'factova' ) }</dt>
						<dd>
							{ customerText( invoice ) } { invoice.recipient_id }
						</dd>
						<dt>{ __( 'Order', 'factova' ) }</dt>
						<dd>{ invoice.order_id || '—' }</dd>
						<dt>{ __( 'Total', 'factova' ) }</dt>
						<dd>{ money( invoice.total ) }</dd>
						{ ( invoice.rectifies ||
							invoice.rectified?.rectifications?.length > 0 ) && (
							<>
								<dt>
									{ __( 'Corrective invoices', 'factova' ) }
								</dt>
								<dd>
									<Rectified
										item={ invoice }
										open={ onOpen }
									/>
									{ invoice.rectified?.rectifications
										?.length > 0 &&
										sprintf(
											/* translators: %s: amount. */
											__(
												'Balance after the corrective invoices: %s',
												'factova'
											),
											money( invoice.rectified.balance )
										) }
								</dd>
							</>
						) }
					</dl>
					<p>
						<a className="button" href={ invoice.pdf_url }>
							{ __( 'Download PDF', 'factova' ) }
						</a>
					</p>
					<h3>{ __( 'Tax breakdown', 'factova' ) }</h3>
					<table className="widefat striped factova-table">
						<thead>
							<tr>
								<th scope="col">
									{ __( 'Tax type', 'factova' ) }
								</th>
								<th scope="col">
									{ __( 'Regime', 'factova' ) }
								</th>
								<th scope="col">
									{ __(
										'Qualification or exemption',
										'factova'
									) }
								</th>
								<th scope="col" className="num">
									{ __( 'Rate', 'factova' ) }
								</th>
								<th scope="col" className="num">
									{ __( 'Base', 'factova' ) }
								</th>
								<th scope="col" className="num">
									{ __( 'Tax amount', 'factova' ) }
								</th>
							</tr>
						</thead>
						<tbody>
							{ invoice.taxes.map( ( tax, i ) => (
								<tr key={ i }>
									<td>{ tax.impuesto }</td>
									<td>{ tax.clave_regimen }</td>
									<td>
										{ tax.calificacion || tax.exencion }
									</td>
									<td className="num">
										{ null === tax.tipo ||
										undefined === tax.tipo
											? '—'
											: percent( tax.tipo ) }
									</td>
									<td className="num">
										{ money( tax.base ) }
									</td>
									<td className="num">
										{ null === tax.cuota
											? '—'
											: money( tax.cuota ) }
									</td>
								</tr>
							) ) }
						</tbody>
					</table>
					{ invoice.responses.length > 0 && (
						<section className="factova-aeat-answers">
							<h3>{ __( 'What the AEAT says', 'factova' ) }</h3>
							<ul>
								{ invoice.responses.map( ( r, i ) => (
									<li key={ i }>
										{ formatGmt( r.received_at_gmt ) } ·{ ' ' }
										{ answerState( r.estado_registro ) }
										{ r.error_text
											? ' · ' + r.error_text
											: '' }
										{ r.error_code && (
											<span className="description">
												{ ' ' }
												{ sprintf(
													/* translators: %s: error code of the AEAT. */
													__(
														'(code %s)',
														'factova'
													),
													r.error_code
												) }
											</span>
										) }
										{ r.csv && (
											<span className="description">
												{ ' · ' }
												{ sprintf(
													/* translators: %s: secure verification code. */
													__(
														'Secure verification code: %s',
														'factova'
													),
													r.csv
												) }
											</span>
										) }
									</li>
								) ) }
							</ul>
						</section>
					) }
					<TechnicalDetails
						title={ __(
							'Technical details (fingerprint and XML)',
							'factova'
						) }
					>
						<h3>{ __( 'Billing records', 'factova' ) }</h3>
						{ invoice.records.map( ( record ) => (
							<details
								key={ record.id }
								className="factova-record"
							>
								<summary>
									{ sprintf(
										/* translators: 1: record kind, 2: sequence, 3: AEAT status. */
										__( '%1$s · #%2$d · %3$s', 'factova' ),
										recordKind( record ),
										Number( record.seq ),
										statusLabel( record.status )
									) }
								</summary>
								<p className="factova-mono">
									{ __( 'Fingerprint:', 'factova' ) }{ ' ' }
									{ record.hash }
								</p>
								<pre className="factova-xml" tabIndex="0">
									{ record.record_xml }
								</pre>
							</details>
						) ) }
					</TechnicalDetails>
					{ invoice.can_issue &&
						applyFilters(
							'factova.admin.invoiceActions',
							[],
							invoice
						).map( ( extra ) => (
							<Button
								key={ extra.id }
								variant="secondary"
								onClick={ () => extra.onClick( invoice, load ) }
							>
								{ extra.label }
							</Button>
						) ) }
					<Slot
						name="FactovaInvoiceDetailAfter"
						fillProps={ { invoice, reload: load } }
					/>
					{ invoice.can_issue && ! cancelled && ! cancelling && (
						<div className="factova-buttons">
							{ ! invoice.type.startsWith( 'R' ) && (
								<Button
									variant="secondary"
									onClick={ () => setAction( 'rectify' ) }
								>
									{ __( 'Corrective invoice', 'factova' ) }
								</Button>
							) }
							<Button
								variant="secondary"
								onClick={ () => setAction( 'correct' ) }
							>
								{ __(
									'Correct the record (subsanación)',
									'factova'
								) }
							</Button>
						</div>
					) }
					{ invoice.can_issue && ! cancelled && ! cancelling && (
						<Button
							variant="secondary"
							isDestructive
							onClick={ () => setCancelling( true ) }
						>
							{ __( 'Cancel this invoice', 'factova' ) }
						</Button>
					) }
					{ cancelling && (
						<div className="factova-danger">
							<p>
								{ __(
									'Cancel only an invoice issued by mistake (the operation never happened). A refund or a discount is corrected with a corrective invoice, not with a cancellation. The number is never reused.',
									'factova'
								) }
							</p>
							<TextareaControl
								__nextHasNoMarginBottom
								label={ __(
									'Reason (kept in the event log)',
									'factova'
								) }
								value={ reason }
								onChange={ setReason }
							/>
							<TextControl
								__nextHasNoMarginBottom
								label={ sprintf(
									/* translators: %s: invoice number. */
									__(
										'Type the invoice number (%s) to confirm',
										'factova'
									),
									invoice.number
								) }
								value={ confirm }
								onChange={ setConfirm }
							/>
							<Button
								variant="primary"
								isDestructive
								isBusy={ busy }
								disabled={
									busy ||
									'' === reason.trim() ||
									confirm !== invoice.number
								}
								onClick={ cancel }
							>
								{ __(
									'Create the cancellation record',
									'factova'
								) }
							</Button>{ ' ' }
							<Button
								variant="tertiary"
								onClick={ () => setCancelling( false ) }
							>
								{ __( 'Back', 'factova' ) }
							</Button>
						</div>
					) }
				</div>
			) }
		</Modal>
	);
}
