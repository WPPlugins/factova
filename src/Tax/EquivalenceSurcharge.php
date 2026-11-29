<?php
/**
 * Recargo de equivalencia.
 *
 * @package Factova
 */

declare( strict_types=1 );

namespace Factova\Tax;

use Factova\Core\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * WooCommerce has no recargo de equivalencia (ARCHITECTURE § 4.5). Factova creates, on demand, one
 * real WooCommerce tax rate per Spanish IVA rate (same class, country and priority + 1, so it stacks
 * like a second tax) with the paired surcharge from the settings (21 → 5.2, 10 → 1.4, 4 → 0.5), and
 * removes those rates from `woocommerce_find_rates` unless the customer is flagged (user meta
 * `factova_re`) or the order being recalculated carries `_factova_re`.
 *
 * Using real rate ids keeps the cart, the order tax items and the WooCommerce reports consistent.
 *
 * @since 0.3.0
 */
final class EquivalenceSurcharge {

	public const USER_META    = 'factova_re';
	public const ORDER_META   = '_factova_re';
	public const RATES_OPTION = 'factova_re_rates';

	/**
	 * Order being recalculated in the admin (its flag wins over the current user).
	 *
	 * @var bool|null
	 */
	private static ?bool $order_context = null;

	/**
	 * Hooks.
	 */
	public function register(): void {
		add_filter( 'woocommerce_find_rates', array( $this, 'filter_rates' ), 20 );
		add_action( 'woocommerce_order_before_calculate_taxes', array( $this, 'enter_order' ), 10, 2 );
		add_action( 'woocommerce_order_after_calculate_totals', array( $this, 'leave_order' ) );
	}

	/**
	 * Surcharge rate ids => paired IVA rate id.
	 *
	 * @return array<int, int>
	 */
	public static function rate_pairs(): array {
		$pairs = get_option( self::RATES_OPTION, array() );
		$out   = array();
		foreach ( is_array( $pairs ) ? $pairs : array() as $re => $iva ) {
			$out[ (int) $re ] = (int) $iva;
		}
		return $out;
	}

	/**
	 * Creates the missing surcharge rates for the Spanish IVA rates that have a pair. Called from
	 * the settings screen when the merchant enables the surcharge (never on activation).
	 *
	 * @return array<int, int> Surcharge rate id => IVA rate id.
	 */
	public static function ensure_rates(): array {
		global $wpdb;
		$pairs    = (array) Settings::get( 're_pairs' );
		$existing = self::rate_pairs();
		$paired   = array_flip( $existing );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- WooCommerce has no API to list every rate of every class.
		$rates = (array) $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}woocommerce_tax_rates WHERE tax_rate_country = %s", 'ES' ), ARRAY_A );
		foreach ( $rates as $rate ) {
			$id         = (int) $rate['tax_rate_id'];
			$hundredths = (int) round( (float) $rate['tax_rate'] * 100 );
			if ( isset( $existing[ $id ] ) || isset( $paired[ $id ] ) || ! isset( $pairs[ $hundredths ] ) ) {
				continue;
			}
			$re_id              = (int) \WC_Tax::_insert_tax_rate(
				array(
					'tax_rate_country'  => 'ES',
					'tax_rate_state'    => (string) $rate['tax_rate_state'],
					'tax_rate'          => number_format( (int) $pairs[ $hundredths ] / 100, 4, '.', '' ),
					/* translators: %s: surcharge rate, e.g. 5,2. */
					'tax_rate_name'     => sprintf( __( 'Equivalence surcharge %s%%', 'factova' ), number_format_i18n( (int) $pairs[ $hundredths ] / 100, 2 ) ),
					'tax_rate_priority' => (int) $rate['tax_rate_priority'] + 1,
					'tax_rate_compound' => 0,
					'tax_rate_shipping' => (int) $rate['tax_rate_shipping'],
					'tax_rate_order'    => (int) $rate['tax_rate_order'] + 1,
					'tax_rate_class'    => (string) $rate['tax_rate_class'],
				)
			);
			$existing[ $re_id ] = $id;
		}
		update_option( self::RATES_OPTION, $existing, false );
		return $existing;
	}

	/**
	 * Removes the surcharge rates when the customer is not under the surcharge.
	 *
	 * @param array<int, array<string, mixed>> $rates Matched rates.
	 * @return array<int, array<string, mixed>>
	 */
	public function filter_rates( $rates ): array {
		$rates = (array) $rates;
		$pairs = self::rate_pairs();
		if ( ! $pairs || $this->applies() ) {
			return $rates;
		}
		return array_diff_key( $rates, $pairs );
	}

	/**
	 * Whether the surcharge applies in the current context.
	 */
	public function applies(): bool {
		if ( null !== self::$order_context ) {
			return self::$order_context;
		}
		$user_id = ( function_exists( 'WC' ) && WC()->customer ) ? (int) WC()->customer->get_id() : 0;
		if ( 0 === $user_id ) {
			$user_id = get_current_user_id();
		}
		return self::resolver()->applies_to( $user_id );
	}

	/**
	 * The equivalence surcharge resolver (open service, an extension may replace it).
	 */
	public static function resolver(): ReCustomerResolverInterface {
		if ( function_exists( 'factova' ) && factova()->container()->has( ReCustomerResolverInterface::class ) ) {
			$resolver = factova()->container()->get( ReCustomerResolverInterface::class );
			if ( $resolver instanceof ReCustomerResolverInterface ) {
				return $resolver;
			}
		}
		return new UserMetaReCustomerResolver();
	}

	/**
	 * Whether a customer is flagged.
	 *
	 * @param int $user_id User.
	 */
	public static function is_customer_flagged( int $user_id ): bool {
		return '1' === (string) get_user_meta( $user_id, self::USER_META, true );
	}

	/**
	 * Recalculating an order in the admin: use the order's flag.
	 *
	 * @param mixed     $args  Arguments.
	 * @param \WC_Order $order Order.
	 */
	public function enter_order( $args, $order ): void {
		if ( $order instanceof \WC_Order ) {
			self::$order_context = 'yes' === $order->get_meta( self::ORDER_META );
		}
	}

	/**
	 * End of the order recalculation.
	 */
	public function leave_order(): void {
		self::$order_context = null;
	}
}
