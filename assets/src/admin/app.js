/**
 * Tabs of WooCommerce > Facturas. The selected tab is kept in the URL hash (#/tools) so links from
 * notices and emails open the right screen.
 */
import { SlotFillProvider, TabPanel } from '@wordpress/components';
import { applyFilters } from '@wordpress/hooks';
import { useEffect, useState } from '@wordpress/element';
import { __, _x } from '@wordpress/i18n';
import { config } from './api';
import Overview from './screens/overview';
import Invoices from './screens/invoices';
import Pending from './screens/pending';
import SettingsScreen from './screens/settings';
import Certificate from './screens/certificate';
import Tools from './screens/tools';
import About from './screens/about';
import Pro from './screens/pro';

const tabs = () =>
	[
		{ name: 'overview', title: __( 'Overview', 'factova' ) },
		{ name: 'invoices', title: __( 'Invoices', 'factova' ) },
		{ name: 'pending', title: _x( 'Pending', 'admin tab', 'factova' ) },
		config.caps?.settings && {
			name: 'settings',
			title: __( 'Settings', 'factova' ),
		},
		config.caps?.certificate && {
			name: 'certificate',
			title: __( 'Certificate', 'factova' ),
		},
		config.caps?.settings && {
			name: 'tools',
			title: __( 'Tools', 'factova' ),
		},
		{ name: 'about', title: __( 'About', 'factova' ) },
		// ARCHITECTURE § 15.1 (A10): always present; Factova never checks for extensions.
		config.caps?.settings && { name: 'pro', title: 'Pro' },
	].filter( Boolean );

/**
 * Tabs after the `factova.admin.tabs` filter (extensions add their own: { name, title, render }).
 *
 * @return {Array} Tabs.
 */
const allTabs = () => {
	const list = applyFilters( 'factova.admin.tabs', tabs() );
	return Array.isArray( list )
		? list.filter( ( t ) => t && t.name && t.title )
		: tabs();
};

const screens = {
	overview: Overview,
	invoices: Invoices,
	pending: Pending,
	settings: SettingsScreen,
	certificate: Certificate,
	tools: Tools,
	about: About,
	pro: Pro,
};

// «#/settings/numbering» opens Settings at one of its sections (0.2.8, RC-B1) and
// «#/invoices?id=12» an invoice: the tab is the first part.
const fromHash = () =>
	window.location.hash.replace( /^#\/?/, '' ).split( /[/?]/ )[ 0 ];

export default function App() {
	const list = allTabs();
	const initial = list.some( ( t ) => t.name === fromHash() )
		? fromHash()
		: 'overview';
	const [ selected, setSelected ] = useState( initial );

	useEffect( () => {
		const onHash = () => {
			const name = fromHash();
			if ( list.some( ( t ) => t.name === name ) ) {
				setSelected( name );
			}
		};
		window.addEventListener( 'hashchange', onHash );
		return () => window.removeEventListener( 'hashchange', onHash );
	} );

	return (
		<SlotFillProvider>
			<div className="factova-app">
				<header className="factova-header">
					<h2 className="factova-title">
						{ __( 'Factova – VERI*FACTU invoices', 'factova' ) }
					</h2>
					<span className="factova-version">v{ config.version }</span>
				</header>
				<TabPanel
					key={ selected }
					className="factova-tabs"
					tabs={ list }
					initialTabName={ selected }
					onSelect={ ( name ) => {
						if ( name !== fromHash() ) {
							window.history.replaceState(
								null,
								'',
								'#/' + name
							);
						}
					} }
				>
					{ ( tab ) => {
						const Screen =
							screens[ tab.name ] || tab.render || ( () => null );
						return (
							<div
								className="factova-screen"
								role="region"
								aria-label={ tab.title }
							>
								<Screen />
							</div>
						);
					} }
				</TabPanel>
			</div>
		</SlotFillProvider>
	);
}
