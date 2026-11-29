/**
 * Accessible dialog before deactivating Factova (ARCHITECTURE § 2.9). Native <dialog>: focus is
 * trapped by the browser and Escape closes it. No advertising.
 */
import { __ } from '@wordpress/i18n';

const settings = window.factovaDeactivation || {};
const link = document.querySelector(
	'tr[data-plugin="' + settings.basename + '"] .deactivate a'
);

if ( link && 'function' === typeof window.HTMLDialogElement ) {
	const dialog = document.createElement( 'dialog' );
	dialog.className = 'factova-deactivation';
	dialog.setAttribute( 'aria-labelledby', 'factova-deactivation-title' );

	const title = document.createElement( 'h2' );
	title.id = 'factova-deactivation-title';
	title.textContent = __( 'Deactivate Factova?', 'factova' );

	const text = document.createElement( 'p' );
	text.textContent = __(
		'While Factova is deactivated, orders that are paid or completed get no invoice and the pending records are not sent to the AEAT. Nothing is deleted: when you activate it again, the orders of this period are listed to issue them. Your invoices and records are kept even if you uninstall the plugin; export them from Invoices > Tools.',
		'factova'
	);

	const actions = document.createElement( 'p' );
	const go = document.createElement( 'a' );
	go.href = link.href;
	go.className = 'button button-primary';
	go.textContent = __( 'Deactivate', 'factova' );
	const exportLink = document.createElement( 'a' );
	exportLink.href = settings.exportUrl;
	exportLink.className = 'button';
	exportLink.textContent = __( 'Export first', 'factova' );
	const cancel = document.createElement( 'button' );
	cancel.type = 'button';
	cancel.className = 'button button-link';
	cancel.textContent = __( 'Cancel', 'factova' );
	cancel.addEventListener( 'click', () => dialog.close() );
	actions.append( go, ' ', exportLink, ' ', cancel );

	dialog.append( title, text, actions );
	document.body.append( dialog );

	link.addEventListener( 'click', ( event ) => {
		event.preventDefault();
		dialog.showModal();
		cancel.focus();
	} );
}
