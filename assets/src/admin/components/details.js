/**
 * «Technical details» disclosure (UX principle 6): the raw text of an error or a technical datum,
 * folded and with a Copy button, so the merchant can pass it on to whoever maintains the site.
 *
 * Without hooks on purpose: it is often rendered inside a `Notice`, which passes its children through
 * `renderToString()` to announce them, outside React (a hook there throws React error 311).
 */
import { Button } from '@wordpress/components';
import { __ } from '@wordpress/i18n';
import { announce } from '../api';

/**
 * @param {Object} props            Props.
 * @param {string} props.text       Raw text (nothing is rendered when empty).
 * @param {string} [props.title]    Summary.
 * @param {Object} [props.children] Extra content instead of the text.
 */
export default function TechnicalDetails( { text, title, children } ) {
	if ( ! text && ! children ) {
		return null;
	}
	const copy = ( event ) => {
		const button = event.currentTarget;
		if ( window.navigator?.clipboard?.writeText ) {
			window.navigator.clipboard.writeText( text ).then(
				() => {
					button.textContent = __( 'Copied', 'factova' );
					announce( __( 'Copied.', 'factova' ) );
				},
				() => {}
			);
		}
	};
	return (
		<details className="factova-technical">
			<summary>
				{ title ||
					__(
						'Technical details (for whoever maintains your site)',
						'factova'
					) }
			</summary>
			{ children }
			{ text && (
				<>
					<pre className="factova-mono" tabIndex="0">
						{ text }
					</pre>
					<Button variant="secondary" size="small" onClick={ copy }>
						{ __( 'Copy', 'factova' ) }
					</Button>
				</>
			) }
		</details>
	);
}
