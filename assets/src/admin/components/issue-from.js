/**
 * «Start invoicing from» (0.2.8, pedidos antiguos): orders created and paid before this day are not
 * invoiced by Factova. Reauditoría 9: by default the first activation of Factova (R9-M1); a day
 * that leaves orders waiting for their invoice out says how many and needs a confirmation; once
 * Factova is invoicing, the day can only move back (R9-M2).
 */
import { CheckboxControl, Notice, TextControl } from '@wordpress/components';
import { __, _n, sprintf } from '@wordpress/i18n';

/**
 * Held orders that a day would leave out: the ones whose day (the later of creation and payment) is
 * before it.
 *
 * @param {string[]} heldDays Days (Y-m-d) of the held orders that count now.
 * @param {string}   day      Chosen day (Y-m-d).
 * @return {number} Orders left out.
 */
export const leftOut = ( heldDays, day ) =>
	( heldDays || [] ).filter( ( d ) => !! day && d < day ).length;

/**
 * The field.
 *
 * @param {Object}   props           Props.
 * @param {string}   props.value     Y-m-d.
 * @param {string}   props.max       Latest day allowed (today, or the day in force when locked).
 * @param {boolean}  props.locked    Factova is already invoicing: only earlier days.
 * @param {string[]} props.heldDays  Days of the held orders that count now.
 * @param {boolean}  props.confirmed Confirmation of leaving held orders out.
 * @param {Function} props.onChange  Receives the day.
 * @param {Function} props.onConfirm Receives the confirmation.
 */
export default function IssueFromField( {
	value,
	max,
	locked = false,
	heldDays = [],
	confirmed = false,
	onChange,
	onConfirm,
} ) {
	const count = leftOut( heldDays, value );
	return (
		<>
			<TextControl
				__nextHasNoMarginBottom
				type="date"
				max={ max }
				label={ __( 'Start invoicing from', 'factova' ) }
				help={
					locked
						? __(
								'Factova is already invoicing: this day can only move earlier, so no paid order is left without its invoice. Orders created and paid before it are not invoiced by Factova.',
								'factova'
						  )
						: __(
								'Orders created and paid before this day are not invoiced by Factova (for example, because another system invoiced them). By default, the day you installed Factova: the orders paid while you finish the setup are invoiced when you finish it.',
								'factova'
						  )
				}
				value={ value }
				onChange={ onChange }
			/>
			{ count > 0 && (
				<Notice status="warning" isDismissible={ false }>
					<p>
						{ sprintf(
							/* translators: %d: number of orders. */
							_n(
								'With this day, %d paid order that is waiting for its invoice would stay without it.',
								'With this day, %d paid orders that are waiting for their invoice would stay without it.',
								count,
								'factova'
							),
							count
						) }
					</p>
					<CheckboxControl
						__nextHasNoMarginBottom
						className="factova-important"
						label={ __(
							'I confirm it: those orders were invoiced by another system.',
							'factova'
						) }
						checked={ !! confirmed }
						onChange={ onConfirm }
					/>
				</Notice>
			) }
		</>
	);
}
