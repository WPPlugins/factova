/**
 * Canary Islands, Ceuta and Melilla (0.2.8, PRUEBAS-PREPORTAL C-1): goods shipped there are an
 * export (no VAT). How to set the tax rates of WooCommerce, and a warning when they charge VAT.
 */
import { Button, Notice } from '@wordpress/components';
import { __, _n, sprintf } from '@wordpress/i18n';
import { config } from '../api';

const names = () => ( {
	GC: __( 'Las Palmas', 'factova' ),
	TF: __( 'Santa Cruz de Tenerife', 'factova' ),
	CE: __( 'Ceuta', 'factova' ),
	ML: __( 'Melilla', 'factova' ),
} );

/**
 * Name of the «Calculate tax based on» option of WooCommerce, as WooCommerce shows it.
 *
 * @param {string} value shipping|billing|base.
 * @return {string} Label.
 */
export const taxBasedOnLabel = ( value ) =>
	( {
		shipping: __( 'Customer shipping address', 'factova' ),
		billing: __( 'Customer billing address', 'factova' ),
		base: __( 'Shop base address', 'factova' ),
	} )[ value ] || value;

/**
 * Why the tax should be calculated by the shipping address (0.2.8, petición de Alvaro), shared by
 * the setup, Settings and the Overview.
 *
 * @param {string} taxBasedOn Current value.
 * @return {string} Text.
 */
export const taxBasedOnText = ( taxBasedOn ) =>
	sprintf(
		/* translators: %s: current value of «Calculate tax based on», e.g. «Customer billing address». */
		__(
			'Recommended: in WooCommerce > Settings > Tax, set «Calculate tax based on» to «Customer shipping address» (now: «%s»). Goods are taxed where they are delivered: an order billed in the peninsula and delivered in the Canary Islands, Ceuta or Melilla carries no Spanish VAT, and a delivery to another EU country follows the rules of that country. With another address WooCommerce can charge the wrong VAT, and Factova holds the orders it cannot invoice correctly.',
			'factova'
		),
		taxBasedOnLabel( taxBasedOn )
	);

/**
 * The recommendation, with the link to the tax settings of WooCommerce. Nothing when WooCommerce
 * already calculates the tax by the shipping address.
 *
 * @param {Object} props            Props.
 * @param {string} props.taxBasedOn «Calculate tax based on» of WooCommerce: shipping|billing|base.
 */
export function TaxBasedOnNotice( { taxBasedOn = 'shipping' } ) {
	if ( 'shipping' === taxBasedOn ) {
		return null;
	}
	return (
		<Notice
			status="info"
			isDismissible={ false }
			className="factova-tax-based-on"
		>
			<p>{ taxBasedOnText( taxBasedOn ) }</p>
			{ config.taxSettingsUrl && (
				<p>
					<Button variant="secondary" href={ config.taxSettingsUrl }>
						{ __( 'Open WooCommerce > Settings > Tax', 'factova' ) }
					</Button>
				</p>
			) }
		</Notice>
	);
}

/**
 * Explanation, plus a warning when the rates charge VAT there.
 *
 * @param {Object}   props            Props.
 * @param {string[]} props.states     Provinces where WooCommerce charges VAT.
 * @param {string}   props.taxBasedOn «Calculate tax based on» of WooCommerce: shipping|billing|base.
 * @param {number}   props.held       Orders held because of it (only then it is a warning).
 */
export default function OutsideVatHelp( {
	states = [],
	taxBasedOn = 'shipping',
	held = 0,
} ) {
	const list = states.map( ( s ) => names()[ s ] || s ).join( ', ' );
	return (
		<>
			{ held > 0 && (
				<Notice status="warning" isDismissible={ false }>
					{ sprintf(
						/* translators: 1: number of orders, 2: list of provinces. */
						_n(
							'%1$d order is held because your tax rates of WooCommerce charge VAT in %2$s. Set those provinces at 0 %% (see below) and review it in Pending.',
							'%1$d orders are held because your tax rates of WooCommerce charge VAT in %2$s. Set those provinces at 0 %% (see below) and review them in Pending.',
							held,
							'factova'
						),
						held,
						list ||
							__(
								'the Canary Islands, Ceuta or Melilla',
								'factova'
							)
					) }
				</Notice>
			) }
			{ 0 === held && states.length > 0 && (
				<p className="description">
					{ sprintf(
						/* translators: %s: list of provinces. */
						__(
							'Your tax rates of WooCommerce charge VAT in %s (usually through the general rate of Spain). If you ship goods there, set those provinces at 0 %% (see below): otherwise those orders will be held.',
							'factova'
						),
						list
					) }
				</p>
			) }
			<TaxBasedOnNotice taxBasedOn={ taxBasedOn } />
			<details className="factova-help-toggle">
				<summary>
					{ __(
						'Do you ship to the Canary Islands, Ceuta or Melilla?',
						'factova'
					) }
				</summary>
				<p>
					{ __(
						'They are Spain, but outside the Spanish VAT. Goods shipped there from the peninsula or the Balearic Islands are an export: no VAT, and Factova declares them as such (regime key 02, exemption E2, art. 21 of the VAT law). The customer may have to pay the local tax (IGIC or IPSI) on arrival.',
						'factova'
					) }
				</p>
				<p>
					{ __(
						'Set it up in WooCommerce > Settings > Tax: 1) in «Calculate tax based on», choose «Customer shipping address» (the goods are taxed where they are delivered); 2) in every tax class (standard, reduced and super-reduced), add four rows with country ES and the provinces GC (Las Palmas), TF (Santa Cruz de Tenerife), CE (Ceuta) and ML (Melilla) at 0 %, and drag them above the general row of Spain. Services and digital products follow other rules: ask your adviser.',
						'factova'
					) }
				</p>
			</details>
		</>
	);
}
