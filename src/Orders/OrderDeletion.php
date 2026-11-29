<?php
/**
 * Deleting an order never deletes its invoice.
 *
 * @package Factova
 */

declare( strict_types=1 );

namespace Factova\Orders;

use Factova\Integrity\EventLog;
use Factova\Persistence\Connection;
use Factova\Persistence\InvoiceStatusQuery;

defined( 'ABSPATH' ) || exit;

/**
 * ARCHITECTURE § 2.4: when an order with invoices is deleted (HPOS `woocommerce_before_delete_order`
 * or posts `before_delete_post`), the fact is written to `factova_events`. The invoices live in
 * Factova's own tables and stay untouched (art. 19 RD 1619/2012).
 *
 * @since 0.3.0
 */
final class OrderDeletion {

	/**
	 * Constructor.
	 *
	 * @param Connection $db     Connection.
	 * @param EventLog   $events Event log.
	 */
	public function __construct( private Connection $db, private EventLog $events ) {
	}

	/**
	 * Hooks.
	 */
	public function register(): void {
		add_action( 'woocommerce_before_delete_order', array( $this, 'on_delete' ) );
		add_action(
			'before_delete_post',
			function ( $post_id, $post = null ): void {
				if ( $post instanceof \WP_Post && 'shop_order' === $post->post_type ) {
					$this->on_delete( (int) $post_id );
				}
			},
			10,
			2
		);
	}

	/**
	 * Logs the deletion of an order that has invoices.
	 *
	 * @param int $order_id Order id.
	 */
	public function on_delete( $order_id ): void {
		$invoices = ( new InvoiceStatusQuery( $this->db ) )->for_orders( array( (int) $order_id ) )[ (int) $order_id ] ?? array();
		if ( ! $invoices ) {
			return;
		}
		$this->events->append(
			'order_deleted_with_invoice',
			array(
				'order_id' => (int) $order_id,
				'invoices' => array_column( $invoices, 'number' ),
			),
			get_current_user_id() > 0 ? get_current_user_id() : null
		);
	}
}
