/**
 * «Retail sales» explained (0.2.8, decision of Alvaro): what it is, examples, what it changes and
 * when Factova asks for the tax ID. The legal basis is art. 4 of RD 1619/2012 (simplified invoices:
 * 400 €, or 3,000 € in retail sales and the other cases of that article), as cited in
 * docs/p03/MARCO-LEGAL.md; the list of cases is not repeated here.
 */
import { __, sprintf } from '@wordpress/i18n';
import { money } from '../api';

/**
 * Help under the «Retail sales» box.
 *
 * @param {Object}  props        Props.
 * @param {boolean} props.retail Current value.
 */
export default function RetailHelp( { retail } ) {
	return (
		<div className="factova-help">
			<p>
				{ __(
					'Art. 4 of the invoicing regulation (RD 1619/2012) allows simplified invoices (tickets, without the customer’s data) up to 400 €, or up to 3,000 € in retail sales and the other cases listed in that article.',
					'factova'
				) }
			</p>
			<ul>
				<li>
					{ __(
						'Yes: an online shop that sells to final consumers (individuals), for example clothes, food or gifts.',
						'factova'
					) }
				</li>
				<li>
					{ __(
						'No: sales to companies or professionals, or wholesale.',
						'factova'
					) }
				</li>
			</ul>
			<p>
				{ sprintf(
					/* translators: %s: limit of the simplified invoice, e.g. 400,00 €. */
					__(
						'What it changes: your limit is now %s. Above it, the customer must give their tax ID to pay, and the invoice is a complete one.',
						'factova'
					),
					money( retail ? 300000 : 40000 )
				) }
			</p>
			<p>
				<strong>
					{ __(
						'If in doubt, leave it off (400 €) or ask your adviser.',
						'factova'
					) }
				</strong>
			</p>
		</div>
	);
}

/**
 * When Factova asks for the tax ID, in one sentence.
 *
 * @param {Object}  props        Props.
 * @param {boolean} props.retail Retail sales.
 */
export function TaxIdWhen( { retail } ) {
	return (
		<p>
			{ sprintf(
				/* translators: %s: limit of the simplified invoice, e.g. 400,00 €. */
				__(
					'Factova asks for the tax ID only when the law requires it: purchases of more than %s, customers who ask for an invoice and businesses of the EU.',
					'factova'
				),
				money( retail ? 300000 : 40000 )
			) }
		</p>
	);
}
