<?php
/**
 * Reconciliation sweep: paid orders without invoice and without hold.
 *
 * @package Factova
 */

declare( strict_types=1 );

namespace Factova\Orders;

use Factova\Core\Settings;
use Factova\Persistence\Connection;
use Factova\Persistence\Installer;

defined( 'ABSPATH' ) || exit;

/**
 * AUDITORIA B3. Every hour (Action Scheduler) and in the daily check, it looks for orders in an
 * issuing status, created since Factova was first activated, last modified more than ten minutes ago
 * (so it never races with a checkout in progress), without invoice and without hold reason. Those
 * orders were missed: an unexpected error, a deactivation, or a period in which the plugin was active
 * but did not load because a requirement failed. They are held with `missed` and appear in Pending.
 *
 * @since 0.6.0
 */
final class Reconciler {

	public const HOOK   = 'factova_reconcile';
	public const BATCH  = 200;
	public const PAGES  = 50;
	public const CURSOR = 'factova_reconcile_cursor';

	/**
	 * Constructor.
	 *
	 * @param Connection             $db        Connection.
	 * @param CancelledInvoices|null $cancelled Cancelled with invoice (orders no longer paid).
	 */
	public function __construct( private Connection $db, private ?CancelledInvoices $cancelled = null ) {
	}

	/**
	 * Hooks.
	 */
	public function register(): void {
		add_action(
			self::HOOK,
			function (): void {
				$this->sweep();
			}
		);
		add_action(
			'action_scheduler_init',
			static function (): void {
				if ( function_exists( 'as_has_scheduled_action' ) && function_exists( 'as_schedule_recurring_action' ) && ! as_has_scheduled_action( self::HOOK, array(), 'factova' ) ) {
					as_schedule_recurring_action( time() + 600, HOUR_IN_SECONDS, self::HOOK, array(), 'factova', true );
				}
			}
		);
	}

	/**
	 * First activation of Factova on this site (the oldest installation identity).
	 */
	public static function since(): int {
		$identity = get_option( Installer::INSTALLATION_OPTION, array() );
		if ( ! is_array( $identity ) ) {
			return time();
		}
		$dates = array( (string) ( $identity['created_at_gmt'] ?? '' ) );
		foreach ( (array) ( $identity['previous'] ?? array() ) as $previous ) {
			$dates[] = (string) ( $previous['created_at_gmt'] ?? '' );
		}
		$times = array_filter( array_map( static fn( string $d ): int => '' === $d ? 0 : (int) strtotime( $d . ' UTC' ), $dates ) );
		return $times ? min( $times ) : time();
	}

	/**
	 * Holds the missed orders.
	 *
	 * AUDITORIA R2: the window goes from a persistent cursor (`factova_reconcile_cursor`, a
	 * date_modified) to ten minutes ago, ordered by modification date, and every page of ids is
	 * collected before anything is held (holding changes the result set). A paid order is always
	 * modified when it is paid, so a late payment of an old order is seen too. Invoiced orders in the
	 * window cost one SQL query per page and are never a reason to stop.
	 *
	 * @param int|null $now Now (tests).
	 * @return list<int> Orders held.
	 */
	public function sweep( ?int $now = null ): array {
		$now    = $now ?? time();
		$until  = $now - 600;
		$from   = max( self::since(), (int) get_option( self::CURSOR, 0 ) );
		$ids    = array();
		$cursor = $until;
		if ( $from > $until ) {
			return array();
		}
		for ( $page = 1; $page <= self::PAGES; $page++ ) {
			$batch = array_map(
				'intval',
				(array) wc_get_orders(
					array(
						'type'          => 'shop_order',
						'status'        => (array) Settings::get( 'issue_statuses' ),
						'date_created'  => '>=' . self::since(),
						'date_modified' => $from . '...' . $until,
						'meta_key'      => HoldReason::META, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- The hold reason lives in the order meta.
						'meta_compare'  => 'NOT EXISTS',
						'limit'         => self::BATCH,
						'paged'         => $page,
						'return'        => 'ids',
						'orderby'       => 'modified',
						'order'         => 'ASC',
					)
				)
			);
			$ids   = array_merge( $ids, $batch );
			if ( count( $batch ) < self::BATCH ) {
				break;
			}
			if ( self::PAGES === $page ) {
				// Too many for one run: continue next time from the last order seen.
				$last   = wc_get_order( (int) end( $batch ) );
				$cursor = $last instanceof \WC_Order && $last->get_date_modified() ? $last->get_date_modified()->getTimestamp() : $until;
			}
		}
		$held = array();
		$p    = $this->db->prefix();
		foreach ( array_chunk( array_values( array_unique( $ids ) ), self::BATCH ) as $chunk ) {
			$in       = implode( ',', array_map( 'intval', $chunk ) );
			$invoiced = array_map(
				static fn( array $r ): int => (int) $r['order_id'],
				$this->db->rows( "SELECT DISTINCT order_id FROM {$p}factova_invoices WHERE environment = %s AND order_id IN ({$in})", array( (string) Settings::get( 'environment' ) ) )
			);
			// AUDITORIA-FINAL F-2: invoiced, paid again and fully corrected, without hold.
			$query = new \Factova\Persistence\RectificationQuery( $this->db );
			foreach ( array_intersect( $chunk, $invoiced ) as $id ) {
				$state = $query->order_state( (int) $id, (string) Settings::get( 'environment' ) );
				$order = null !== $state && \Factova\Persistence\RectificationQuery::TOTAL === $state['state'] ? wc_get_order( (int) $id ) : null;
				if ( $order instanceof \WC_Order ) {
					$reason = new HoldReason( HoldReason::REINVOICE, (string) $state['invoice']['num_serie_factura'] );
					$order->update_meta_data( HoldReason::META, $reason->to_array() );
					$order->save();
					/** This action is documented in src/Orders/Triggers.php */
					do_action( 'factova_order_held', $order->get_id(), $reason );
					$held[] = $order->get_id();
				}
			}
			foreach ( array_diff( $chunk, $invoiced ) as $id ) {
				$order = wc_get_order( $id );
				// 0.2.8: orders created and paid before «Start invoicing from» belong to the previous system.
				if ( ! $order instanceof \WC_Order || ! IssueFrom::applies( $order ) ) {
					continue;
				}
				$reason = new HoldReason( HoldReason::MISSED, 'found by the reconciliation sweep' );
				$order->update_meta_data( HoldReason::META, $reason->to_array() );
				$order->save();
				/** This action is documented in src/Orders/Triggers.php */
				do_action( 'factova_order_held', $order->get_id(), $reason );
				$held[] = $order->get_id();
			}
		}
		$held = array_merge( $held, $this->refunds( $from, $until ), $this->cancelled( $from, $until ) );
		update_option( self::CURSOR, $cursor, false );
		return $held;
	}

	/**
	 * DECISIONES «Cancelaciones»: invoiced orders that became cancelled, failed or pending payment
	 * while the status hook did not run (deactivated, safe mode, an error) and still have something
	 * to correct, without hold, are held as `cancelled_invoiced`.
	 *
	 * @param int $from  Window start (date_modified).
	 * @param int $until Window end.
	 * @return list<int> Orders held.
	 */
	private function cancelled( int $from, int $until ): array {
		if ( null === $this->cancelled ) {
			return array();
		}
		$ids = array();
		for ( $page = 1; $page <= self::PAGES; $page++ ) {
			$batch = array_map(
				'intval',
				(array) wc_get_orders(
					array(
						'type'          => 'shop_order',
						'status'        => CancelledInvoices::STATUSES,
						'date_modified' => $from . '...' . $until,
						'meta_key'      => HoldReason::META, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- The hold reason lives in the order meta.
						'meta_compare'  => 'NOT EXISTS',
						'limit'         => self::BATCH,
						'paged'         => $page,
						'return'        => 'ids',
					)
				)
			);
			$ids   = array_merge( $ids, $batch );
			if ( count( $batch ) < self::BATCH ) {
				break;
			}
		}
		$p    = $this->db->prefix();
		$held = array();
		foreach ( array_chunk( array_values( array_unique( $ids ) ), self::BATCH ) as $chunk ) {
			$in       = implode( ',', array_map( 'intval', $chunk ) );
			$invoiced = $this->db->rows( "SELECT DISTINCT order_id FROM {$p}factova_invoices WHERE environment = %s AND order_id IN ({$in})", array( (string) Settings::get( 'environment' ) ) );
			foreach ( $invoiced as $row ) {
				$order = wc_get_order( (int) $row['order_id'] );
				if ( $order instanceof \WC_Order && $this->cancelled->sync( $order ) ) {
					$held[] = $order->get_id();
				}
			}
		}
		return $held;
	}

	/**
	 * AUDITORIA M-9: refunds of invoiced orders without corrective invoice and without hold (made while
	 * Factova was deactivated, in safe mode or failing) are held as `missed`.
	 *
	 * @param int $from  Window start (date_modified).
	 * @param int $until Window end.
	 * @return list<int> Refunds held.
	 */
	private function refunds( int $from, int $until ): array {
		$ids = array();
		for ( $page = 1; $page <= self::PAGES; $page++ ) {
			$batch = array_map(
				'intval',
				(array) wc_get_orders(
					array(
						'type'          => 'shop_order_refund',
						'status'        => array_keys( wc_get_order_statuses() ),
						'date_modified' => $from . '...' . $until,
						'meta_key'      => HoldReason::META, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- The hold reason lives in the refund meta.
						'meta_compare'  => 'NOT EXISTS',
						'limit'         => self::BATCH,
						'paged'         => $page,
						'return'        => 'ids',
					)
				)
			);
			$ids   = array_merge( $ids, $batch );
			if ( count( $batch ) < self::BATCH ) {
				break;
			}
		}
		$p           = $this->db->prefix();
		$environment = (string) Settings::get( 'environment' );
		$held        = array();
		foreach ( array_chunk( array_values( array_unique( $ids ) ), self::BATCH ) as $chunk ) {
			$in        = implode( ',', array_map( 'intval', $chunk ) );
			$corrected = array_map(
				static fn( array $r ): int => (int) $r['refund_id'],
				$this->db->rows( "SELECT DISTINCT refund_id FROM {$p}factova_invoices WHERE environment = %s AND refund_id IN ({$in})", array( $environment ) )
			);
			foreach ( array_diff( $chunk, $corrected ) as $id ) {
				$refund = wc_get_order( $id );
				if ( ! $refund instanceof \WC_Order_Refund || '' !== (string) $refund->get_meta( RefundMapper::COVERED_META ) ) {
					continue; // Covered: the invoice was already fully corrected (AUDITORIA-FINAL F-1).
				}
				$original = $this->db->value(
					"SELECT id FROM {$p}factova_invoices WHERE order_id = %d AND environment = %s AND invoice_type IN ('F1','F2','F3') LIMIT 1",
					array( $refund->get_parent_id(), $environment )
				);
				if ( null === $original ) {
					continue; // Refunded before invoicing: nothing to correct (ARCHITECTURE § 4.4).
				}
				$reason = new HoldReason( HoldReason::MISSED, 'refund found by the reconciliation sweep' );
				$refund->update_meta_data( HoldReason::META, $reason->to_array() );
				$refund->save();
				/** This action is documented in src/Orders/CancelledInvoices.php */
				do_action( 'factova_rectification_pending', $refund->get_parent_id(), $refund->get_id(), $reason, abs( DraftBuilder::cents( $refund->get_amount() ) ) );
				/** This action is documented in src/Orders/Triggers.php */
				do_action( 'factova_order_held', $refund->get_parent_id(), $reason );
				$held[] = $refund->get_id();
			}
		}
		return $held;
	}
}
