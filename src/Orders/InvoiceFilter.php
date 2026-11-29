<?php
/**
 * Filter of the orders list by invoice status.
 *
 * @package Factova
 */

declare( strict_types=1 );

namespace Factova\Orders;

use Factova\Core\Settings;
use Factova\Persistence\Connection;
use Factova\Persistence\QueueRepository;

defined( 'ABSPATH' ) || exit;

/**
 * ARCHITECTURE § 2.4: dropdown in the orders list (HPOS: `woocommerce_order_list_table_restrict_manage_orders`
 * and `woocommerce_order_list_table_prepare_items_query_args`; posts: `restrict_manage_posts` and
 * `request`). The order ids come from a subquery on Factova's tables (`post__in` / `exclude`, which
 * both storages accept). Only "held" uses the order meta, because the hold reason lives there.
 *
 * @since 0.4.0
 */
final class InvoiceFilter {

	public const PARAM = 'factova_invoice_status';

	/**
	 * Constructor.
	 *
	 * @param Connection $db Connection.
	 */
	public function __construct( private Connection $db ) {
	}

	/**
	 * Hooks.
	 */
	public function register(): void {
		add_action( 'woocommerce_order_list_table_restrict_manage_orders', array( $this, 'dropdown' ) );
		add_filter( 'woocommerce_order_list_table_prepare_items_query_args', array( $this, 'query_args' ) );
		add_action(
			'restrict_manage_posts',
			function ( $post_type ): void {
				if ( 'shop_order' === $post_type ) {
					$this->dropdown();
				}
			}
		);
		add_filter(
			'request',
			function ( $vars ) {
				return is_array( $vars ) && 'shop_order' === ( $vars['post_type'] ?? '' ) ? $this->query_args( $vars ) : $vars;
			}
		);
	}

	/**
	 * Options.
	 *
	 * @return array<string, string>
	 */
	public static function options(): array {
		return array(
			''                     => __( 'All invoice statuses', 'factova' ),
			'invoiced'             => __( 'With invoice', 'factova' ),
			'none'                 => __( 'Without invoice', 'factova' ),
			'held'                 => __( 'Pending invoice (held)', 'factova' ),
			'pending_sending'      => __( 'Pending sending to the AEAT', 'factova' ),
			'accepted'             => __( 'Accepted by the AEAT', 'factova' ),
			'accepted_with_errors' => __( 'Accepted with errors', 'factova' ),
			'rejected'             => __( 'Rejected by the AEAT', 'factova' ),
		);
	}

	/**
	 * Dropdown.
	 */
	public function dropdown(): void {
		$current = self::current();
		echo '<label class="screen-reader-text" for="factova-invoice-status">' . esc_html__( 'Filter by invoice status', 'factova' ) . '</label>';
		echo '<select name="' . esc_attr( self::PARAM ) . '" id="factova-invoice-status">';
		foreach ( self::options() as $value => $label ) {
			echo '<option value="' . esc_attr( $value ) . '"' . selected( $current, $value, false ) . '>' . esc_html( $label ) . '</option>';
		}
		echo '</select>';
	}

	/**
	 * Adds the restriction to the query arguments (HPOS args or posts request vars).
	 *
	 * @param array<string, mixed> $args Arguments.
	 * @param string|null          $status Status (null: from the request).
	 * @return array<string, mixed>
	 */
	public function query_args( $args, ?string $status = null ): array {
		$args   = (array) $args;
		$status = $status ?? self::current();
		if ( '' === $status || ! isset( self::options()[ $status ] ) ) {
			return $args;
		}
		if ( 'held' === $status ) {
			$args['meta_query']   = (array) ( $args['meta_query'] ?? array() ); // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Hold reasons live in the order meta.
			$args['meta_query'][] = array(
				'key'     => HoldReason::META,
				'compare' => 'EXISTS',
			);
			return $args;
		}
		$ids = $this->order_ids( 'none' === $status ? 'invoiced' : $status );
		if ( 'none' === $status ) {
			if ( $ids ) {
				// Admin list filter "without invoice", paged by WooCommerce; the ids come from our own table.
				$args['post__not_in'] = array_merge( (array) ( $args['post__not_in'] ?? array() ), $ids ); // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_post__not_in -- Admin-only filter.
				$args['exclude']      = $args['post__not_in']; // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_exclude -- Admin-only filter (HPOS argument).
			}
			return $args;
		}
		$args['post__in'] = $ids ? $ids : array( 0 );
		return $args;
	}

	/**
	 * Order ids with invoices in a status (latest record of each invoice).
	 *
	 * @param string $status Status.
	 * @return int[]
	 */
	public function order_ids( string $status ): array {
		$p           = $this->db->prefix();
		$environment = (string) Settings::get( 'environment' );
		if ( 'invoiced' === $status ) {
			$rows = $this->db->rows( "SELECT DISTINCT order_id FROM {$p}factova_invoices WHERE order_id IS NOT NULL AND environment = %s", array( $environment ) );
		} else {
			$queue = match ( $status ) {
				'pending_sending'      => array( QueueRepository::PENDING, QueueRepository::IN_FLIGHT ),
				'accepted'             => array( QueueRepository::ACCEPTED ),
				'accepted_with_errors' => array( QueueRepository::ACCEPTED_WITH_ERRORS ),
				default                => array( QueueRepository::REJECTED ),
			};
			$in   = "'" . implode( "','", $queue ) . "'";
			$rows = $this->db->rows(
				"SELECT DISTINCT i.order_id FROM {$p}factova_invoices i
				INNER JOIN {$p}factova_records r ON r.id = (SELECT MAX(r2.id) FROM {$p}factova_records r2 WHERE r2.invoice_id = i.id)
				INNER JOIN {$p}factova_queue q ON q.record_id = r.id
				WHERE i.order_id IS NOT NULL AND i.environment = %s AND q.status IN ({$in})",
				array( $environment )
			);
		}
		return array_map( static fn( array $r ): int => (int) $r['order_id'], $rows );
	}

	/**
	 * Status selected in the request.
	 */
	private static function current(): string {
		return isset( $_GET[ self::PARAM ] ) ? sanitize_key( wp_unslash( (string) $_GET[ self::PARAM ] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only list filter.
	}
}
