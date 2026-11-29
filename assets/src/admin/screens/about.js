/**
 * About: the responsible declaration of the installed version (art. 15.3 Orden HAC/1177/2024), the
 * suggested privacy text and the scope of this version.
 */
import { Notice, Spinner } from '@wordpress/components';
import { useEffect, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { api, config, errorText } from '../api';

export default function About() {
	const [ data, setData ] = useState( null );
	const [ error, setError ] = useState( '' );

	useEffect( () => {
		api( '/about' ).then( setData, ( e ) => setError( errorText( e ) ) );
	}, [] );

	if ( error ) {
		return (
			<Notice status="error" isDismissible={ false }>
				{ error }
			</Notice>
		);
	}
	if ( ! data ) {
		return <Spinner />;
	}
	return (
		<div className="factova-about">
			{ data.draft && (
				<Notice status="warning" isDismissible={ false }>
					{ __(
						'Draft: the producer has not filled in and signed the declaration of this version yet.',
						'factova'
					) }
				</Notice>
			) }
			<article className="factova-declaration" lang="es">
				<h3>{ data.title }</h3>
				<dl>
					{ data.fields.map( ( field ) => (
						<div key={ field.key }>
							<dt>{ field.label }</dt>
							<dd>{ field.value }</dd>
						</div>
					) ) }
				</dl>
				<h4>
					Contenido adicional (art. 15.2 de la Orden HAC/1177/2024)
				</h4>
				<dl>
					{ data.recommended.map( ( field ) => (
						<div key={ field.label }>
							<dt>{ field.label }</dt>
							<dd>{ field.value }</dd>
						</div>
					) ) }
				</dl>
			</article>
			{ data.pdf_url ? (
				<p>
					<a className="button" href={ data.pdf_url }>
						{ __( 'Download the declaration (PDF)', 'factova' ) }
					</a>
				</p>
			) : (
				<p>
					{ __(
						'The PDF of this declaration is not included in this build.',
						'factova'
					) }
				</p>
			) }
			<h3>{ __( 'Scope of this version', 'factova' ) }</h3>
			<p>
				{ __(
					'Factova works only in the VERI*FACTU mode, for one taxpayer with its tax domicile in the common territory, with VAT. It cannot be used by taxpayers of the SII or of the Basque Country and Navarre. IGIC and IPSI (Canary Islands, Ceuta and Melilla) will be included in version 1.1.',
					'factova'
				) }
			</p>
			<h3>{ __( 'Responsibility', 'factova' ) }</h3>
			<p>
				{ __(
					'Factova is distributed without warranty (GPL). The correct issuing of your invoices and your tax configuration (rates, exemptions, regimes) are your responsibility: review them with your adviser.',
					'factova'
				) }
			</p>
			<h3>
				{ __( 'Suggested text for your privacy policy', 'factova' ) }
			</h3>
			<div
				className="factova-privacy"
				dangerouslySetInnerHTML={ {
					__html: config.privacyText.replace(
						/\n\n/g,
						'<br /><br />'
					),
				} }
			/>
		</div>
	);
}
