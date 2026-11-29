/**
 * Upload of the .p12/.pfx certificate. The file is read in the browser and sent once over the REST
 * API; the password is never stored. Since 0.2.8 the type of certificate says who the issuer is: its
 * own certificate (natural person, representative of the company, seal) gives the NIF and the name of
 * the issuer; the certificate of a third party (tax agency, authorised person) needs them typed.
 */
import {
	BaseControl,
	Button,
	FormFileUpload,
	Notice,
	RadioControl,
	TextControl,
} from '@wordpress/components';
import { useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { announce, api, errorDetail, errorText } from '../api';
import TechnicalDetails from './details';
import { IssuerIdentityFields, ThirdPartyHelp } from './issuer';

const readBase64 = ( file ) =>
	new Promise( ( resolve, reject ) => {
		const reader = new window.FileReader();
		reader.onload = () =>
			resolve( String( reader.result ).split( ',' )[ 1 ] || '' );
		reader.onerror = reject;
		reader.readAsDataURL( file );
	} );

/**
 * Help under the type of certificate (UX M4, 0.2.8).
 *
 * @param {string} kind own|entity|seal|third_party.
 * @return {string} Text.
 */
const kindHelp = ( kind ) =>
	( {
		own: __(
			'Your personal certificate if you are self-employed (FNMT «persona física» or DNIe). Factova takes your NIF and your name from it as the issuer of the invoices.',
			'factova'
		),
		entity: __(
			'The certificate of the administrator or representative of your company (FNMT «representante de persona jurídica»). Factova takes the NIF and the company name from it as the issuer of the invoices.',
			'factova'
		),
		seal: __(
			'A certificate of your company for systems, not for people. Factova takes the NIF and the company name from it. If you do not know what it is, it is not your case.',
			'factova'
		),
		third_party: __(
			'Your tax agency or an authorised person submits on your behalf with their certificate. You will type the NIF and the name of your shop below.',
			'factova'
		),
	} )[ kind ] || '';

/**
 * Types of certificate.
 *
 * @return {Array} Options.
 */
export const kindOptions = () => [
	{
		value: 'own',
		label: __( 'Mine, as a natural person (self-employed)', 'factova' ),
	},
	{
		value: 'entity',
		label: __(
			'Representative of my company (S.L., S.A., association…)',
			'factova'
		),
	},
	{
		value: 'seal',
		label: __( 'Electronic seal of my company', 'factova' ),
	},
	{
		value: 'third_party',
		label: __(
			'Tax agency or authorised representative (the certificate is someone else’s)',
			'factova'
		),
	},
];
/**
 * «How do I get the file?» (UX M4).
 */
export function CertificateHelp() {
	return (
		<details className="factova-help-toggle">
			<summary>{ __( 'How do I get the file?', 'factova' ) }</summary>
			<p>
				{ __(
					'If the certificate is installed in your browser, export it with its private key as a .p12 or .pfx file: on Windows, from Internet Options > Content > Certificates > Export; on a Mac, from Keychain Access. You choose a password when you export it. If your tax agency submits your taxes, ask them for the file.',
					'factova'
				) }
			</p>
		</details>
	);
}

/**
 * Fields shared by the certificate step and the clone resolution.
 *
 * @param {Object}   props           Props.
 * @param {Function} props.onChange  Receives { file_base64, password, kind, issuer_nif, issuer_name }.
 * @param {Object}   props.value     Current value.
 * @param {boolean}  props.askIssuer Ask the NIF and the name of the shop for a third party.
 */
export function CertificateFields( { value, onChange, askIssuer = false } ) {
	const [ fileName, setFileName ] = useState( '' );
	return (
		<>
			<BaseControl
				__nextHasNoMarginBottom
				id="factova-p12"
				label={ __( 'Certificate file', 'factova' ) }
				help={ __( '.p12 or .pfx file, up to 50 KB.', 'factova' ) }
			>
				<div className="factova-file">
					<FormFileUpload
						id="factova-p12"
						variant="secondary"
						accept=".p12,.pfx,application/x-pkcs12"
						onChange={ async ( e ) => {
							const file = e.target.files[ 0 ];
							setFileName( file ? file.name : '' );
							onChange( {
								...value,
								file_base64: file
									? await readBase64( file )
									: '',
							} );
						} }
					>
						{ __( 'Choose the .p12 or .pfx file', 'factova' ) }
					</FormFileUpload>
					<span className="factova-file-name" aria-live="polite">
						{ fileName || __( 'No file chosen', 'factova' ) }
					</span>
				</div>
			</BaseControl>
			<TextControl
				__nextHasNoMarginBottom
				type="password"
				autoComplete="off"
				label={ __( 'Certificate password', 'factova' ) }
				help={ __(
					'The one you chose when you exported it. It is used once and never stored.',
					'factova'
				) }
				value={ value.password }
				onChange={ ( v ) => onChange( { ...value, password: v } ) }
			/>
			<RadioControl
				label={ __( 'Whose is the certificate?', 'factova' ) }
				selected={ value.kind }
				help={ kindHelp( value.kind ) }
				options={ kindOptions() }
				onChange={ ( v ) => onChange( { ...value, kind: v } ) }
			/>
			{ askIssuer && 'third_party' === value.kind && (
				<>
					<ThirdPartyHelp />
					<IssuerIdentityFields
						value={ {
							nif: value.issuer_nif || '',
							name: value.issuer_name || '',
						} }
						onChange={ ( v ) =>
							onChange( {
								...value,
								issuer_nif: v.nif,
								issuer_name: v.name,
							} )
						}
					/>
				</>
			) }
		</>
	);
}

/**
 * Initial value of the form: the type of the current certificate, and the data of the shop when it
 * was typed by hand (third party).
 *
 * @param {Object|null} issuer      Current issuer.
 * @param {Object|null} certificate Current certificate.
 * @return {Object} Value.
 */
const initialValue = ( issuer, certificate ) => {
	const manual = issuer && 'manual' === issuer.source;
	return {
		file_base64: '',
		password: '',
		kind: certificate?.mode || ( manual ? 'third_party' : 'own' ),
		issuer_nif: manual ? issuer.nif : '',
		issuer_name: manual ? issuer.name : '',
	};
};

export default function CertificateForm( {
	onSaved,
	issuer = null,
	certificate = null,
} ) {
	const [ value, setValue ] = useState( () =>
		initialValue( issuer, certificate )
	);
	const thirdParty = 'third_party' === value.kind;
	const [ busy, setBusy ] = useState( false );
	const [ error, setError ] = useState( null );

	const save = () => {
		setBusy( true );
		setError( null );
		api( '/setup/certificate', {
			file_base64: value.file_base64,
			password: value.password,
			kind: value.kind,
			...( thirdParty
				? {
						issuer_nif: value.issuer_nif,
						issuer_name: value.issuer_name,
				  }
				: {} ),
		} ).then(
			( response ) => {
				setBusy( false );
				setValue( { ...value, file_base64: '', password: '' } );
				announce( __( 'Certificate saved.', 'factova' ) );
				onSaved( response );
			},
			( e ) => {
				setBusy( false );
				setError( { text: errorText( e ), detail: errorDetail( e ) } );
			}
		);
	};

	return (
		<div className="factova-certificate-form">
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
			<CertificateFields
				value={ value }
				onChange={ setValue }
				askIssuer
			/>
			<p className="description">
				{ __(
					'The certificate and its key are stored encrypted. They are never shown or exported. Uploading a new one deletes the previous copy.',
					'factova'
				) }
			</p>
			{ issuer?.has_invoices && (
				<p className="description">
					{ __(
						'Your issuer already has invoices in production: the new certificate must belong to the same NIF (when it renews, for example) or be one of a third party authorised by it.',
						'factova'
					) }
				</p>
			) }
			<Button
				variant="primary"
				isBusy={ busy }
				disabled={
					busy ||
					! value.file_base64 ||
					( thirdParty &&
						( ! value.issuer_nif || ! value.issuer_name ) )
				}
				onClick={ save }
			>
				{ __( 'Save the certificate', 'factova' ) }
			</Button>
		</div>
	);
}
