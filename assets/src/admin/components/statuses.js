/**
 * Order statuses that issue the invoice (DECISIONES «Cancelaciones»), with Factova's own labels: the
 * WooCommerce ones follow the language of the user, while Factova is always shown in Spanish (UX M8).
 */
import { __ } from '@wordpress/i18n';

/**
 * Options of the checkboxes.
 *
 * @return {Array<{value: string, label: string}>} Options.
 */
export const statusOptions = () => [
	{
		value: 'processing',
		label: __( 'When the order is paid (Processing status)', 'factova' ),
	},
	{
		value: 'completed',
		label: __(
			'When you mark the order as completed (Completed status)',
			'factova'
		),
	},
];

export default function IssueStatusesHelp() {
	return (
		<div className="factova-help">
			<p>
				{ __(
					'Recommended: both. The invoice is made as soon as the order is paid.',
					'factova'
				) }
			</p>
			<details className="factova-help-toggle">
				<summary>{ __( 'More information', 'factova' ) }</summary>
				<p>
					{ __(
						'Only completed: choose it if you have many cancellations or take cash on delivery. The invoice is issued when you complete the order, so an order cancelled before that needs no invoice. An invoiced order that is cancelled is never deleted: it needs a corrective invoice, which Factova proposes in Pending.',
						'factova'
					) }
				</p>
				<p>
					{ __(
						'Changing this only affects the next orders: orders already invoiced are not touched.',
						'factova'
					) }
				</p>
			</details>
		</div>
	);
}
