<?php
/**
 * WooCommerce feature compatibility declarations.
 *
 * @package Factova
 */

declare( strict_types=1 );

namespace Factova\Compat;

defined( 'ABSPATH' ) || exit;

/**
 * Declares HPOS (custom order tables) and Cart/Checkout blocks compatibility.
 *
 * @since 0.1.0
 */
final class Features {

	/**
	 * Runs on `before_woocommerce_init`.
	 */
	public static function declare_compatibility(): void {
		if ( ! class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
			return;
		}
		\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', FACTOVA_FILE, true );
		\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', FACTOVA_FILE, true );
	}
}
