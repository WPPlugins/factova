/**
 * Admin app entry: WooCommerce > Facturas (`page=factova`) and the setup wizard (`page=factova-setup`).
 */
import { createRoot } from '@wordpress/element';
import App from './app';
import Setup from './setup';
import './style.scss';

const root = document.getElementById( 'factova-admin-root' );

if ( root ) {
	createRoot( root ).render(
		'setup' === root.dataset.view ? <Setup /> : <App />
	);
}
