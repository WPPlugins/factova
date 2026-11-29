/**
 * Certificate: the current one, the form to replace it and «Delete the certificate» (0.2.8, with a
 * confirmation dialog). Without a certificate invoices are still issued, but the records wait in the
 * queue until another one is uploaded.
 */
import { Button, Modal, Notice, Spinner } from '@wordpress/components';
import { useEffect, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { announce, api, errorDetail, errorText, formatDate } from '../api';
import CertificateForm, {
	CertificateHelp,
} from '../components/certificate-form';
import TechnicalDetails from '../components/details';

/**
 * Readable issuer of the certificate (UX M17): the organisation (O) or, failing that, the common
 * name (CN) of the distinguished name, instead of «C=ES, O=…, CN=…».
 *
 * @param {string} dn Distinguished name.
 * @return {string} Name.
 */
export const issuerName = ( dn ) => {
	const parts = Object.fromEntries(
		String( dn || '' )
			.split( /,\s*(?=[A-Za-z]+=)/ )
			.map( ( p ) => {
				const at = p.indexOf( '=' );
				return [
					p.slice( 0, at ).trim().toUpperCase(),
					p.slice( at + 1 ).trim(),
				];
			} )
	);
	return parts.O || parts.CN || dn || '';
};

/**
 * Type of certificate in plain words.
 *
 * @param {string} mode own|entity|seal|third_party.
 * @return {string} Text.
 */
const modeLabel = ( mode ) =>
	( {
		own: __( 'Natural person (self-employed)', 'factova' ),
		entity: __( 'Representative of the company', 'factova' ),
		seal: __( 'Electronic seal of the company', 'factova' ),
		third_party: __( 'Tax agency or authorised representative', 'factova' ),
	} )[ mode ] || '';

function DeleteCertificate( { status, onDeleted } ) {
	const [ open, setOpen ] = useState( false );
	const [ busy, setBusy ] = useState( false );
	const [ error, setError ] = useState( null );
	const remove = () => {
		setBusy( true );
		setError( null );
		api( '/certificate/delete', {
			confirm: true,
			nonce: status.delete_nonce,
		} ).then(
			( response ) => {
				setBusy( false );
				setOpen( false );
				announce( __( 'Certificate deleted.', 'factova' ) );
				onDeleted( response );
			},
			( e ) => {
				setBusy( false );
				setError( { text: errorText( e ), detail: errorDetail( e ) } );
			}
		);
	};
	return (
		<>
			<Button
				variant="secondary"
				isDestructive
				onClick={ () => setOpen( true ) }
			>
				{ __( 'Delete the certificate', 'factova' ) }
			</Button>
			{ open && (
				<Modal
					title={ __( 'Delete the certificate?', 'factova' ) }
					onRequestClose={ () => ! busy && setOpen( false ) }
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
					<p>
						{ __(
							'Factova deletes its encrypted copy of the certificate from this site. Your certificate file and the one installed in your browser are not affected.',
							'factova'
						) }
					</p>
					<p>
						<strong>
							{ __(
								'Invoices will still be issued, but nothing will be sent to the AEAT: the records wait in the queue until you upload a certificate again. The VERI*FACTU records must reach the AEAT, so upload the new one as soon as possible.',
								'factova'
							) }
						</strong>
					</p>
					<p>
						{ __(
							'The deletion is recorded in the event log.',
							'factova'
						) }
					</p>
					<div className="factova-buttons">
						<Button
							variant="primary"
							isDestructive
							isBusy={ busy }
							disabled={ busy }
							onClick={ remove }
						>
							{ __( 'Delete the certificate', 'factova' ) }
						</Button>
						<Button
							variant="tertiary"
							disabled={ busy }
							onClick={ () => setOpen( false ) }
						>
							{ __( 'Cancel', 'factova' ) }
						</Button>
					</div>
				</Modal>
			) }
		</>
	);
}

export default function Certificate() {
	const [ status, setStatus ] = useState( null );
	const [ error, setError ] = useState( null );
	const [ deleted, setDeleted ] = useState( false );
	// Remounts the form after a change, so it takes the new type and issuer.
	const [ version, setVersion ] = useState( 0 );

	useEffect( () => {
		api( '/setup' ).then( setStatus, ( e ) =>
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
	if ( ! status ) {
		return <Spinner />;
	}

	const cert = status.certificate;
	const update = ( s, wasDeleted = false ) => {
		setStatus( s );
		setDeleted( wasDeleted );
		setVersion( version + 1 );
	};
	return (
		<div className="factova-certificate">
			{ status.certificate_error && (
				<Notice status="error" isDismissible={ false }>
					{ status.certificate_error }
				</Notice>
			) }
			{ deleted && ! cert && (
				<Notice status="warning" isDismissible={ false }>
					{ __(
						'Certificate deleted. Invoices are still issued, but sending to the AEAT is waiting until you upload a certificate below.',
						'factova'
					) }
				</Notice>
			) }
			{ cert ? (
				<>
					<dl className="factova-dl">
						<dt>{ __( 'Holder', 'factova' ) }</dt>
						<dd>
							{ cert.holder_name || cert.subject }
							{ cert.nif ? ' (' + cert.nif + ')' : '' }
						</dd>
						{ cert.entity_nif && (
							<>
								<dt>{ __( 'Company', 'factova' ) }</dt>
								<dd>
									{ cert.entity_name } ({ cert.entity_nif })
								</dd>
							</>
						) }
						{ modeLabel( cert.mode ) && (
							<>
								<dt>{ __( 'Type', 'factova' ) }</dt>
								<dd>{ modeLabel( cert.mode ) }</dd>
							</>
						) }
						{ status.issuer && (
							<>
								<dt>{ __( 'Sends for', 'factova' ) }</dt>
								<dd>
									{ status.issuer.name } (
									{ status.issuer.nif })
								</dd>
							</>
						) }
						<dt>{ __( 'Issued by', 'factova' ) }</dt>
						<dd>{ issuerName( cert.issuer ) }</dd>
						<dt>{ __( 'Valid until', 'factova' ) }</dt>
						<dd>
							{ sprintf(
								/* translators: 1: date, 2: days left. */
								__( '%1$s (%2$d days)', 'factova' ),
								formatDate( cert.not_after ),
								cert.days_left
							) }
						</dd>
					</dl>
					{ 'third_party' === cert.mode && (
						<p className="description">
							{ __(
								'This certificate belongs to a third party: its holder must have a power of attorney or a social collaboration agreement with the AEAT to submit the VERI*FACTU records of your shop.',
								'factova'
							) }
						</p>
					) }
					<TechnicalDetails
						text={ cert.subject + '\n' + cert.issuer }
					/>
					{ status.certificate_owned ? (
						<p>
							<DeleteCertificate
								status={ status }
								onDeleted={ ( s ) => update( s, true ) }
							/>
						</p>
					) : (
						<p className="description">
							{ __(
								'This certificate is shared by several issuers and is managed by the extension that adds them.',
								'factova'
							) }
						</p>
					) }
				</>
			) : (
				! deleted && (
					<p>{ __( 'No certificate uploaded yet.', 'factova' ) }</p>
				)
			) }
			<h3>
				{ cert
					? __( 'Replace the certificate', 'factova' )
					: __( 'Upload the certificate', 'factova' ) }
			</h3>
			<CertificateHelp />
			<CertificateForm
				key={ version }
				onSaved={ ( s ) => update( s ) }
				issuer={ status.issuer }
				certificate={ cert }
			/>
		</div>
	);
}
