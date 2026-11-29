/**
 * Warning about other active plugins that issue invoices (DECISIONES «Otros plugins de facturas»).
 * Factova never blocks or deactivates them.
 */
import { Notice } from '@wordpress/components';
import { __ } from '@wordpress/i18n';

/**
 * @param {Object}        props         Props.
 * @param {Array<Object>} props.plugins Active plugins ({ id, name }); only their presence is shown.
 */
export default function InvoicePluginsNotice( { plugins } ) {
	if ( ! plugins || plugins.length === 0 ) {
		return null;
	}
	return (
		<Notice
			status="warning"
			isDismissible={ false }
			className="factova-invoice-plugins"
		>
			<p>
				<strong>
					{ __(
						'Another invoicing system is active on this site.',
						'factova'
					) }
				</strong>
			</p>
			<p>
				{ __(
					'Two systems invoicing the same orders produce duplicate numbering and invoices outside VERI*FACTU. If it issues invoices for your orders, turn its invoices off and let Factova issue them; its packing slips can stay. Factova does not block or deactivate anything.',
					'factova'
				) }
			</p>
		</Notice>
	);
}
