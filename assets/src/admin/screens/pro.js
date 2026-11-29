/**
 * «Pro» tab, inside the plugin's own page (ARCHITECTURE § 15.1.1, A10; guideline 11, 0.2.10): the
 * only place of Factova that talks about the Pro version. Two informative lists, what Factova includes
 * and what the Pro version adds, and one plain text link to the web. No buttons, no prices, no offer
 * call, no comparison table, no «No» column, no controls and no remote content: Factova never requests
 * this address.
 */
import {
	Card,
	CardBody,
	CardHeader,
	VisuallyHidden,
} from '@wordpress/components';
import { __ } from '@wordpress/i18n';
import { config } from '../api';

/**
 * What Factova does on its own, so nobody thinks something is missing.
 *
 * @return {string[]} Items.
 */
export const included = () => [
	__(
		'Invoices from orders, issued automatically when the order is paid.',
		'factova'
	),
	__(
		'Corrective invoices from refunds and cancellations, and manual invoices (F1, F2, F3, R1-R5).',
		'factova'
	),
	__(
		'Sending to the AEAT in the VERI*FACTU mode, with the chain of records and the QR code.',
		'factova'
	),
	__(
		'Corrections (subsanación) and cancellations, with the answers of the AEAT.',
		'factova'
	),
	__( 'Two PDF templates with your logo, and email alerts.', 'factova' ),
	__(
		'Exports of the invoices (CSV), the billing records (XML) and the PDF files.',
		'factova'
	),
];

/**
 * What the Pro version adds, grouped by who it is for.
 *
 * @return {{title: string, text: string}[]} Groups.
 */
export const added = () => [
	{
		title: __( 'Several companies and shops', 'factova' ),
		text: __(
			'several taxpayers (NIF) in the same shop, series by channel or by rules, and a network panel in multisite.',
			'factova'
		),
	},
	{
		title: __( 'Peace of mind', 'factova' ),
		text: __(
			'an "all-square" check with the AEAT (it asks the AEAT which invoices it has on record and confirms that they match the ones of your shop), alerts by Slack and webhook, and a copy of the alerts to your tax agency (gestoría).',
			'factova'
		),
	},
	{
		title: __( 'Tax agencies and accounting', 'factova' ),
		text: __(
			'register book (XLSX), exports to A3, Contasol and Holded, VAT and OSS reports, scheduled sending to your gestoría and read-only access for it.',
			'factova'
		),
	},
	{
		title: __( 'Volume', 'factova' ),
		text: __(
			'invoicing of earlier periods and corrective invoices in batches, correction by lines, F3 from My account, the tax ID of the customer kept on WooCommerce Subscriptions renewals and the invoice attached to Point of Sale receipts.',
			'factova'
		),
	},
	{
		title: __( 'Design', 'factova' ),
		text: __( 'editor of the PDF template, WPML and Polylang.', 'factova' ),
	},
];

export default function Pro() {
	const url = ( config.upgradeUrls || {} ).plans;
	return (
		<div className="factova-tab-pro">
			<p>
				{ __(
					'Factova is complete and free: nothing on this site depends on another version. Factova Pro is a separate extension for shops with more volume, several companies and tax agencies (gestorías).',
					'factova'
				) }
			</p>
			<Card className="factova-card">
				<CardHeader>
					<h3>{ __( 'Included in Factova', 'factova' ) }</h3>
				</CardHeader>
				<CardBody>
					<ul className="factova-list">
						{ included().map( ( label ) => (
							<li key={ label }>{ label }</li>
						) ) }
					</ul>
				</CardBody>
			</Card>
			<Card className="factova-card">
				<CardHeader>
					<h3>{ __( 'What Factova Pro adds', 'factova' ) }</h3>
				</CardHeader>
				<CardBody>
					<ul className="factova-list">
						{ added().map( ( group ) => (
							<li key={ group.title }>
								<strong>{ group.title }</strong>
								{ ': ' }
								{ group.text }
							</li>
						) ) }
					</ul>
					{ /* A plain text link (no button, no badge): empty URL = no link. */ }
					{ url && (
						<p>
							<a
								href={ url }
								target="_blank"
								rel="noopener noreferrer"
							>
								{ __(
									'More information about Factova Pro',
									'factova'
								) }
								<VisuallyHidden>
									{ ' ' }
									{ __( '(opens in a new tab)', 'factova' ) }
								</VisuallyHidden>
							</a>{ ' ' }
							{ __(
								'The link opens the website of Factova. Nothing is sent from your site.',
								'factova'
							) }
						</p>
					) }
				</CardBody>
			</Card>
		</div>
	);
}
