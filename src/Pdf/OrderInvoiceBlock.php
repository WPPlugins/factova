<?php
/**
 * Server side of the factova/order-invoice block.
 *
 * @package Factova
 */

declare( strict_types=1 );

namespace Factova\Pdf;

defined( 'ABSPATH' ) || exit;

/**
 * Dynamic block shown in the order confirmation (Block Hooks after
 * `woocommerce/order-confirmation-totals-wrapper`, which exists in WooCommerce 10.0 and 11.x):
 * the invoice link, or "You will receive the invoice by email". The order is resolved like
 * WooCommerce's own confirmation blocks: the order id of the endpoint plus its key, or the owner.
 *
 * @since 0.4.0
 */
final class OrderInvoiceBlock {

	/**
	 * Constructor.
	 *
	 * @param Download $download Download.
	 */
	public function __construct( private Download $download ) {
	}

	/**
	 * Registers the block from build/.
	 */
	public function register(): void {
		add_action(
			'init',
			static function (): void {
				$dir = FACTOVA_PATH . 'build/blocks/order-invoice';
				if ( is_readable( $dir . '/block.json' ) ) {
					register_block_type( $dir );
					// The translations ship in the plugin's languages/ folder.
					wp_set_script_translations( generate_block_asset_handle( 'factova/order-invoice', 'editorScript' ), 'factova' );
				}
			}
		);
	}

	/**
	 * Markup.
	 *
	 * @param \WC_Order|null $order Order (null: resolved from the request).
	 */
	public function render( ?\WC_Order $order = null ): string {
		$order = $order ?? $this->current_order();
		if ( null === $order ) {
			return '';
		}
		$links = array();
		foreach ( $this->download->customer_invoices( $order ) as $invoice ) {
			$links[] = '<a href="' . esc_url( Download::customer_url( $invoice, $order ) ) . '">' . esc_html( (string) $invoice['num_serie_factura'] ) . '</a>';
		}
		if ( ! $links && ! \Factova\Orders\IssueFrom::applies( $order ) ) {
			return ''; // R9-B1: an order before «Start invoicing from»: no invoice is promised.
		}
		$body = $links
			/* translators: %s: invoice links. */
			? sprintf( esc_html__( 'Download your invoice: %s', 'factova' ), implode( ', ', $links ) )
			: esc_html__( 'You will receive the invoice by email.', 'factova' );
		return '<div class="wp-block-factova-order-invoice"><p>' . $body . '</p></div>';
	}

	/**
	 * Order of the confirmation page, if the visitor may see it.
	 */
	private function current_order(): ?\WC_Order {
		$order_id = absint( get_query_var( 'order-received' ) );
		$order    = $order_id ? wc_get_order( $order_id ) : null;
		if ( ! $order instanceof \WC_Order ) {
			return null;
		}
		$key   = isset( $_GET['key'] ) ? sanitize_text_field( wp_unslash( (string) $_GET['key'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Same check as WooCommerce's order confirmation.
		$owner = get_current_user_id() > 0 && $order->get_customer_id() === get_current_user_id();
		return ( $owner || ( '' !== $key && hash_equals( $order->get_order_key(), $key ) ) ) ? $order : null;
	}
}
