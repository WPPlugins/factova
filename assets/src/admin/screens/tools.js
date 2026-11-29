/**
 * Tools: chain verification, exports, clone resolution, recovery after a restored backup, diagnosis.
 */
import {
	Button,
	CheckboxControl,
	Notice,
	RadioControl,
	Spinner,
	TextControl,
} from '@wordpress/components';
import { useEffect, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import { applyFilters } from '@wordpress/hooks';
import {
	announce,
	api,
	config,
	environmentLabel,
	errorText,
	formatGmt,
} from '../api';
import { CertificateFields } from '../components/certificate-form';
import TechnicalDetails from '../components/details';

const today = () => new Date().toISOString().slice( 0, 10 );
const yearStart = () => new Date().getFullYear() + '-01-01';

export default function Tools() {
	const [ data, setData ] = useState( null );
	const [ notice, setNotice ] = useState( null );
	const [ busy, setBusy ] = useState( '' );
	const [ range, setRange ] = useState( { from: yearStart(), to: today() } );

	const load = () =>
		api( '/tools' ).then( setData, ( e ) =>
			setNotice( { status: 'error', text: errorText( e ) } )
		);
	useEffect( () => {
		load();
	}, [] );

	if ( ! data ) {
		return notice ? (
			<Notice status="error" isDismissible={ false }>
				{ notice.text }
			</Notice>
		) : (
			<Spinner />
		);
	}

	const toCheck = data.doctor.filter( ( row ) => ! row.ok );

	const say = ( status, text ) => {
		setNotice( { status, text } );
		announce( text );
		setBusy( '' );
	};

	const verify = () => {
		setBusy( 'verify' );
		api( '/tools/verify', {} ).then(
			( r ) => {
				const failed = r.chains.filter( ( c ) => ! c.ok );
				say(
					failed.length ? 'error' : 'success',
					failed.length
						? __(
								'The verification found problems. Do not edit the database; export the data and contact support.',
								'factova'
						  )
						: __(
								'Everything is correct: no invoice has been altered.',
								'factova'
						  )
				);
				load();
			},
			( e ) => say( 'error', errorText( e ) )
		);
	};

	return (
		<div className="factova-tools">
			{ notice && (
				<Notice
					status={ notice.status }
					onRemove={ () => setNotice( null ) }
				>
					{ notice.text }
				</Notice>
			) }

			{ data.key?.changed && (
				<KeyChange
					mode={ data.key.mode }
					onDone={ ( r ) => {
						setData( r );
						say(
							'success',
							r.key_result?.certificate_lost
								? __(
										'Key confirmed. Your invoices are safe. Upload your certificate again (Certificate tab) so that Factova can send to the AEAT.',
										'factova'
								  )
								: __(
										'Key confirmed. Your certificate is kept and issuing resumes; the orders that were waiting are issued now.',
										'factova'
								  )
						);
					} }
				/>
			) }
			<OwnKey
				hasSecret={ !! data.key?.has_secret }
				line={ data.key?.line }
			/>
			{ data.copy_pending && (
				<CopyConfirmation
					keyChanged={ !! data.copy_key }
					onDone={ ( r ) => {
						setData( r );
						say( 'success', __( 'Confirmed.', 'factova' ) );
					} }
				/>
			) }
			{ data.clone && (
				<CloneResolution
					reason={ data.clone.reason }
					copyAllowed={ false !== data.clone.copy_allowed }
					pending={ Number( data.clone.production_pending || 0 ) }
					onDone={ ( r ) => {
						setData( r );
						say( 'success', __( 'Resolved.', 'factova' ) );
					} }
				/>
			) }
			{ data.restore.length > 0 && (
				<RestoreRecovery
					data={ data }
					onDone={ ( r ) => {
						setData( r );
						say(
							'success',
							__(
								'Recovery done: a new chain starts with the next invoice.',
								'factova'
							)
						);
					} }
				/>
			) }

			<section className="factova-section">
				<h3>
					{ __(
						'Check that your invoices have not been altered',
						'factova'
					) }
				</h3>
				<p>
					{ __(
						'Factova checks that no invoice or record has been changed since it was created. It does it on its own every day; here you can run it now. It never changes anything.',
						'factova'
					) }
				</p>
				{ data.verification?.checked_at_gmt && (
					<p>
						{ sprintf(
							/* translators: %s: local date and time. */
							__( 'Last check: %s.', 'factova' ),
							formatGmt( data.verification.checked_at_gmt )
						) }
					</p>
				) }
				<Button
					variant="secondary"
					isBusy={ 'verify' === busy }
					disabled={ '' !== busy }
					onClick={ verify }
				>
					{ __( 'Verify now', 'factova' ) }
				</Button>
			</section>

			<section className="factova-section">
				<h3>{ __( 'Export', 'factova' ) }</h3>
				<p>
					{ __(
						'Factova never deletes your invoices or records, not even when it is uninstalled. Keep these exports with your accounting documents.',
						'factova'
					) }
				</p>
				<form
					method="post"
					action={ config.exportAction }
					className="factova-export"
				>
					<input type="hidden" name="action" value="factova_export" />
					<input
						type="hidden"
						name="_wpnonce"
						value={ config.exportNonce }
					/>
					<TextControl
						__nextHasNoMarginBottom
						type="date"
						name="from"
						label={ __( 'From', 'factova' ) }
						value={ range.from }
						onChange={ ( v ) => setRange( { ...range, from: v } ) }
					/>
					<TextControl
						__nextHasNoMarginBottom
						type="date"
						name="to"
						label={ __( 'To', 'factova' ) }
						value={ range.to }
						onChange={ ( v ) => setRange( { ...range, to: v } ) }
					/>
					<div className="factova-buttons">
						<Button
							variant="secondary"
							type="submit"
							name="kind"
							value="csv"
						>
							{ __( 'Invoices and tax lines (CSV)', 'factova' ) }
						</Button>
						<Button
							variant="secondary"
							type="submit"
							name="kind"
							value="xml"
						>
							{ __( 'Billing records (XML)', 'factova' ) }
						</Button>
						<Button
							variant="secondary"
							type="submit"
							name="kind"
							value="pdf"
						>
							{ __( 'PDF invoices (ZIP)', 'factova' ) }
						</Button>
						{ applyFilters( 'factova.admin.exporters', [] ).map(
							( exporter ) => (
								<Button
									key={ exporter.kind }
									variant="secondary"
									type="submit"
									name="kind"
									value={ exporter.kind }
								>
									{ exporter.label }
								</Button>
							)
						) }
					</div>
				</form>
			</section>

			<section className="factova-section">
				<h3>{ __( 'Information for support', 'factova' ) }</h3>
				<p>
					{ toCheck.length === 0
						? __( 'Everything is correct.', 'factova' )
						: sprintf(
								/* translators: 1: number of points, 2: their names. */
								_n(
									'There is %1$d point to check: %2$s.',
									'There are %1$d points to check: %2$s.',
									toCheck.length,
									'factova'
								),
								toCheck.length,
								toCheck.map( ( r ) => r.label ).join( ', ' )
						  ) }
				</p>
				<TechnicalDetails
					title={ __( 'See the report', 'factova' ) }
					text={ data.doctor
						.map(
							( row ) =>
								`${ row.label }: ${ row.value } (${
									row.ok
										? __( 'OK', 'factova' )
										: __( 'Check', 'factova' )
								})`
						)
						.join( '\n' ) }
				>
					<table className="widefat striped factova-table">
						<caption className="screen-reader-text">
							{ __( 'Information for support', 'factova' ) }
						</caption>
						<tbody>
							{ data.doctor.map( ( row ) => (
								<tr key={ row.label }>
									<th scope="row">{ row.label }</th>
									<td>{ row.value }</td>
									<td>
										<span
											className={
												'factova-badge is-' +
												( row.ok
													? 'success'
													: 'warning' )
											}
										>
											{ row.ok
												? __( 'OK', 'factova' )
												: __( 'Check', 'factova' ) }
										</span>
									</td>
								</tr>
							) ) }
						</tbody>
					</table>
				</TechnicalDetails>
			</section>
		</div>
	);
}

/**
 * A pending change of the encryption key (AUDITORIA B1; 0.2.10).
 *
 * @param {Object}   props        Props.
 * @param {string}   props.mode   `migration` (FACTOVA_SECRET added; the certificate is kept) or `rekey`
 *                                (the security keys changed; the certificate is uploaded again).
 * @param {Function} props.onDone Confirmed.
 */
function KeyChange( { mode, onDone } ) {
	const [ password, setPassword ] = useState( '' );
	const [ error, setError ] = useState( '' );
	const [ busy, setBusy ] = useState( false );
	const migration = 'migration' === mode;
	const submit = () => {
		setBusy( true );
		setError( '' );
		api( '/tools/rekey', { wp_password: password } ).then(
			onDone,
			( e ) => {
				setBusy( false );
				setError( errorText( e ) );
			}
		);
	};
	return (
		<section className="factova-section factova-danger">
			<h3>
				{ migration
					? __( 'Confirm the new encryption key', 'factova' )
					: __( 'The encryption key changed', 'factova' ) }
			</h3>
			<p>
				{ migration
					? __(
							'Someone added FACTOVA_SECRET, the own encryption key of Factova, to wp-config.php. Your shop already has invoices, so Factova paused issuing until an administrator confirms it. Your invoices are kept, and normally your certificate too.',
							'factova'
					  )
					: __(
							'The security keys of your site changed, so Factova paused issuing for safety. Your invoices are safe. Confirm it with your WordPress password and then upload your certificate again.',
							'factova'
					  ) }
			</p>
			<details className="factova-help-toggle">
				<summary>{ __( 'More information', 'factova' ) }</summary>
				<p>
					{ migration
						? __(
								'Factova checks that nothing was altered with the previous key, protects the internal signatures and your certificate with the new key and opens a new signature period. Nothing is deleted and nothing is sent to the AEAT. Keep a copy of the FACTOVA_SECRET line somewhere safe.',
								'factova'
						  )
						: __(
								'The WordPress security keys or FACTOVA_SECRET changed, so the internal signatures no longer verify. That is not tampering: Factova verifies the AEAT chain of fingerprints, which does not depend on any key, and if it is intact it seals the marks again and opens a new signature period. The certificate was protected with the previous keys and can no longer be read, so you upload it again; a certificate uploaded after the change is kept.',
								'factova'
						  ) }
				</p>
			</details>
			{ error && (
				<Notice status="error" isDismissible={ false }>
					{ error }
				</Notice>
			) }
			<TextControl
				__nextHasNoMarginBottom
				type="password"
				autoComplete="current-password"
				label={ __( 'Your WordPress password', 'factova' ) }
				help={ __(
					'Only to confirm that you are an administrator. It is not stored.',
					'factova'
				) }
				value={ password }
				onChange={ setPassword }
			/>
			<Button
				variant="primary"
				isBusy={ busy }
				disabled={ busy || ! password }
				onClick={ submit }
			>
				{ migration
					? __( 'Confirm the new key', 'factova' )
					: __( 'Verify and confirm the key change', 'factova' ) }
			</Button>
		</section>
	);
}

/**
 * Advanced and optional (DECISIONES 26-11-2026, point 3): an own encryption key in wp-config.php, for
 * developers, agencies and shops that move to another server. Folded; Factova never asks for it.
 *
 * @param {Object}  props           Props.
 * @param {boolean} props.hasSecret FACTOVA_SECRET is defined.
 * @param {string}  props.line      Line to add (empty when it is defined).
 */
function OwnKey( { hasSecret, line } ) {
	return (
		<section className="factova-section">
			<details className="factova-help-toggle">
				<summary>
					{ __(
						'Advanced: own encryption key (optional)',
						'factova'
					) }
				</summary>
				{ hasSecret ? (
					<p>
						{ __(
							'Your site uses its own encryption key (FACTOVA_SECRET in wp-config.php). Keep a copy of that line somewhere safe: if it is lost, you will have to upload your certificate again. Your invoices are never lost.',
							'factova'
						) }
					</p>
				) : (
					<>
						<p>
							{ __(
								'You do not need to do anything here. Factova protects your certificate with the security keys of WordPress. If someone changes those keys, you only have to upload your certificate again: no invoice is lost.',
								'factova'
							) }
						</p>
						<p>
							{ __(
								'For developers, agencies and shops that move to another server: if you prefer a key of its own, which does not change with the security keys of WordPress, add this line to wp-config.php, above "That\'s all, stop editing!", and keep a copy somewhere safe. If the shop already has invoices, Factova will ask you to confirm the new key on this screen; normally your certificate is kept.',
								'factova'
							) }
						</p>
						<TechnicalDetails
							text={ line || '' }
							title={ __(
								'Line to add to wp-config.php',
								'factova'
							) }
						/>
					</>
				) }
			</details>
		</section>
	);
}

/**
 * Y-1: a copy flag without a valid signature. Nothing is issued until an administrator confirms,
 * with the WordPress password, that this site is a copy.
 *
 * @param {Object}   props            Props.
 * @param {boolean}  props.keyChanged The key of the plugin changed since the copy was resolved.
 * @param {Function} props.onDone     Confirmed.
 */
function CopyConfirmation( { keyChanged, onDone } ) {
	const [ password, setPassword ] = useState( '' );
	const [ error, setError ] = useState( '' );
	const [ busy, setBusy ] = useState( false );
	const submit = () => {
		setBusy( true );
		setError( '' );
		api( '/tools/clone', {
			resolution: 'copy',
			wp_password: password,
		} ).then( onDone, ( e ) => {
			setBusy( false );
			setError( errorText( e ) );
		} );
	};
	return (
		<section className="factova-section factova-danger">
			<h3>{ __( 'Confirm that this site is a copy', 'factova' ) }</h3>
			<p>
				{ keyChanged
					? __(
							'The key of the plugin has changed; this installation is still marked as a copy, so it never sends to the production AEAT.',
							'factova'
					  )
					: __(
							'This installation is marked as a copy, but the mark could not be verified.',
							'factova'
					  ) }{ ' ' }
				{ __(
					'Until you confirm it, nothing is issued, neither in production nor in test. If this is the real shop, do not confirm: contact support.',
					'factova'
				) }
			</p>
			{ error && (
				<Notice status="error" isDismissible={ false }>
					{ error }
				</Notice>
			) }
			<TextControl
				__nextHasNoMarginBottom
				type="password"
				autoComplete="current-password"
				label={ __( 'Your WordPress password', 'factova' ) }
				value={ password }
				onChange={ setPassword }
			/>
			<Button
				variant="primary"
				isBusy={ busy }
				disabled={ busy || ! password }
				onClick={ submit }
			>
				{ __( 'It is a copy: confirm', 'factova' ) }
			</Button>
		</section>
	);
}

function CloneResolution( { reason, copyAllowed, pending, onDone } ) {
	const [ resolution, setResolution ] = useState( '' );
	const [ offline, setOffline ] = useState( false );
	const [ unsent, setUnsent ] = useState( false );
	const [ cert, setCert ] = useState( {
		file_base64: '',
		password: '',
		kind: 'own',
	} );
	const [ password, setPassword ] = useState( '' );
	const [ error, setError ] = useState( '' );
	const [ busy, setBusy ] = useState( false );

	const submit = () => {
		setBusy( true );
		setError( '' );
		api( '/tools/clone', {
			resolution,
			old_site_offline: offline,
			confirm_unsent: unsent,
			wp_password: password,
			...cert,
		} ).then( onDone, ( e ) => {
			setBusy( false );
			setError( errorText( e ) );
		} );
	};

	return (
		<section className="factova-section factova-danger">
			<h3>{ __( 'Possible copy of the shop', 'factova' ) }</h3>
			<p>
				{ 'environment_type' === reason
					? __(
							'This site is set to send to the production AEAT but WordPress reports it is not a production site.',
							'factova'
					  )
					: __(
							'The address, database or folder of this site changed since Factova was set up.',
							'factova'
					  ) }{ ' ' }
				{ __(
					'Issuing and sending are paused so a copy never duplicates invoice numbers or forks the chain.',
					'factova'
				) }
			</p>
			{ error && (
				<Notice status="error" isDismissible={ false }>
					{ error }
				</Notice>
			) }
			<RadioControl
				label={ __( 'What is this site?', 'factova' ) }
				selected={ resolution }
				options={ [
					{
						value: 'shop',
						label: __(
							'The real shop (it was moved). The previous site is no longer in service.',
							'factova'
						),
					},
					...( copyAllowed
						? [
								{
									value: 'copy',
									label: __(
										'A copy (staging or development). It must never send to the production AEAT.',
										'factova'
									),
								},
						  ]
						: [] ),
				] }
				onChange={ setResolution }
			/>
			{ ! copyAllowed && (
				<p>
					{ __(
						'The address, database and prefix of this site are the ones of the shop: it is the shop itself, not a copy. Choose «The real shop», and if WP_ENVIRONMENT_TYPE was changed in wp-config.php, set it back to production.',
						'factova'
					) }
				</p>
			) }
			{ 'shop' === resolution && (
				<>
					<CheckboxControl
						__nextHasNoMarginBottom
						label={ __(
							'I confirm the previous site no longer issues invoices.',
							'factova'
						) }
						checked={ offline }
						onChange={ setOffline }
					/>
					<p>
						{ __(
							'Upload the certificate again to prove you control it.',
							'factova'
						) }
					</p>
					<CertificateFields value={ cert } onChange={ setCert } />
				</>
			) }
			{ 'copy' === resolution && (
				<>
					<p>
						{ __(
							'This installation gets a new installation number and a test chain, its production certificate is deleted, and sending to the production AEAT is disabled for good. This cannot be undone from the interface.',
							'factova'
						) }
					</p>
					{ pending > 0 && (
						<>
							<Notice status="warning" isDismissible={ false }>
								{ sprintf(
									/* translators: %d: number of billing records. */
									_n(
										'%d production record of this installation is still waiting to be sent to the AEAT. It will never be sent from here.',
										'%d production records of this installation are still waiting to be sent to the AEAT. They will never be sent from here.',
										pending,
										'factova'
									),
									pending
								) }
							</Notice>
							<CheckboxControl
								__nextHasNoMarginBottom
								label={ __(
									'I understand that those records must be sent from the real shop, not from this copy.',
									'factova'
								) }
								checked={ unsent }
								onChange={ setUnsent }
							/>
						</>
					) }
				</>
			) }
			{ '' !== resolution && (
				<>
					<TextControl
						__nextHasNoMarginBottom
						type="password"
						autoComplete="current-password"
						label={ __( 'Your WordPress password', 'factova' ) }
						value={ password }
						onChange={ setPassword }
					/>
					<Button
						variant="primary"
						isBusy={ busy }
						disabled={
							busy ||
							! password ||
							( 'shop' === resolution &&
								( ! offline || ! cert.file_base64 ) ) ||
							( 'copy' === resolution && pending > 0 && ! unsent )
						}
						onClick={ submit }
					>
						{ __( 'Confirm', 'factova' ) }
					</Button>
				</>
			) }
		</section>
	);
}

function RestoreRecovery( { data, onDone } ) {
	// 0.2.8 (punto 16): proposed from the duplicates the AEAT answered (and an extension's reconciliation).
	const [ last, setLast ] = useState( () => ( {
		...( data.proposal || {} ),
	} ) );
	const proposed = Object.keys( data.proposal || {} ).length > 0;
	const [ confirm, setConfirm ] = useState( false );
	const [ password, setPassword ] = useState( '' );
	const [ error, setError ] = useState( '' );
	const [ busy, setBusy ] = useState( false );

	const submit = () => {
		setBusy( true );
		api( '/tools/restore', {
			wp_password: password,
			confirm,
			last_issued: last,
		} ).then( onDone, ( e ) => {
			setBusy( false );
			setError( errorText( e ) );
		} );
	};

	return (
		<section className="factova-section factova-danger">
			<h3>
				{ __(
					'The database looks restored from an older backup',
					'factova'
				) }
			</h3>
			<p>
				{ __(
					'The AEAT may already have records this database lost, so issuing is blocked. Export what you have, check the invoices sent in the AEAT e-office and, for each series, write the last number already issued. Factova will then start a new chain (new installation number) and continue each series after that number, so no number is reused.',
					'factova'
				) }
			</p>
			{ data.production_chain &&
				data.restore.every(
					( c ) => 'production' !== c.environment
				) && (
					<Notice status="warning" isDismissible={ false }>
						{ __(
							'Only test chains are affected, but the recovery gives a new installation number to the whole shop: your production invoices will also continue in a new chain (its first record starts a new chain at the AEAT). Numbers and series of production do not change. If in doubt, ask your adviser before confirming.',
							'factova'
						) }
					</Notice>
				) }
			{ proposed && (
				<Notice status="info" isDismissible={ false }>
					{ __(
						'Some numbers are already filled in from what the AEAT answered (invoices it already had). Check them against the AEAT e-office before confirming: the AEAT may have later numbers too.',
						'factova'
					) }
				</Notice>
			) }
			{ error && (
				<Notice status="error" isDismissible={ false }>
					{ error }
				</Notice>
			) }
			{ data.series.map( ( s ) => (
				<TextControl
					__nextHasNoMarginBottom
					key={ s.id }
					type="number"
					min="0"
					label={ sprintf(
						/* translators: 1: series code, 2: year, 3: environment, 4: next number in the database. */
						__(
							'Series %1$s %2$s (%3$s): last number issued (database says next is %4$s)',
							'factova'
						),
						s.code,
						s.year,
						environmentLabel( s.environment ),
						s.next_number
					) }
					value={ last[ s.id ] || '' }
					onChange={ ( v ) =>
						setLast( { ...last, [ s.id ]: Number( v ) } )
					}
				/>
			) ) }
			<CheckboxControl
				__nextHasNoMarginBottom
				label={ __(
					'I understand that the records lost by the restore are not rebuilt and that a new chain starts.',
					'factova'
				) }
				checked={ confirm }
				onChange={ setConfirm }
			/>
			<TextControl
				__nextHasNoMarginBottom
				type="password"
				autoComplete="current-password"
				label={ __( 'Your WordPress password', 'factova' ) }
				value={ password }
				onChange={ setPassword }
			/>
			<Button
				variant="primary"
				isDestructive
				isBusy={ busy }
				disabled={ busy || ! confirm || ! password }
				onClick={ submit }
			>
				{ __( 'Start the recovery', 'factova' ) }
			</Button>
		</section>
	);
}
