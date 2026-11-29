<?php
/**
 * «Start invoicing from»: orders before it are not invoiced by Factova.
 *
 * @package Factova
 */

declare( strict_types=1 );

namespace Factova\Orders;

use Factova\Core\Settings;
use Factova\Setup\SetupService;

defined( 'ABSPATH' ) || exit;

/**
 * 0.2.8 (pedidos antiguos): only orders created or paid from this moment are invoiced and count as
 * pending (Triggers, Pending, the Overview, the alert of orders waiting and the reconciliation).
 *
 * Reauditoría 9:
 * - R9-M1: by default it is the **first activation** of Factova on this site, so the orders paid
 *   while the setup was being finished (held `setup_incomplete`) are invoiced when it ends. A later
 *   day that leaves held orders out needs an express confirmation (`confirm_issue_from`).
 * - R9-M2: once the shop is set up (issuing on), the day can only move back, never forward.
 *
 * @since 0.2.8
 */
final class IssueFrom {

	/**
	 * The chosen day (Y-m-d, site time zone), or '' for the default.
	 */
	public static function date(): string {
		$date = (string) ( Settings::get( 'issue_from' ) ?? '' );
		return 1 === preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) ? $date : '';
	}

	/**
	 * Start of a day of the site (Y-m-d), as a Unix time (0 when not valid).
	 *
	 * @param string $date Day.
	 */
	public static function day_start( string $date ): int {
		$start = 1 === preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) ? date_create_immutable( $date . ' 00:00:00', wp_timezone() ) : false;
		return false === $start ? 0 : $start->getTimestamp();
	}

	/**
	 * Default start: the first activation of Factova on this site (R9-M1), never the end of the setup.
	 */
	public static function default_timestamp(): int {
		return Reconciler::since();
	}

	/**
	 * Start in force, as a Unix time.
	 */
	public static function timestamp(): int {
		$date = self::date();
		return '' !== $date ? self::day_start( $date ) : self::default_timestamp();
	}

	/**
	 * The day in force (Y-m-d, site time zone).
	 */
	public static function effective_date(): string {
		return wp_date( 'Y-m-d', self::timestamp() );
	}

	/**
	 * Whether an order counts for a start: created or paid from it.
	 *
	 * @param \WC_Order $order Order.
	 * @param int|null  $start Start (null: the one in force).
	 */
	public static function applies( \WC_Order $order, ?int $start = null ): bool {
		$start = $start ?? self::timestamp();
		if ( $start <= 0 ) {
			return true;
		}
		$created = $order->get_date_created();
		$paid    = $order->get_date_paid();
		return ( null !== $created && $created->getTimestamp() >= $start ) || ( null !== $paid && $paid->getTimestamp() >= $start );
	}

	/**
	 * Held orders without invoice that count now and would be left out with another start (R9-M1:
	 * the merchant confirms it with the number in front of them).
	 *
	 * @param int $start New start.
	 */
	public static function excluded( int $start ): int {
		if ( ! function_exists( 'wc_get_orders' ) ) {
			return 0;
		}
		$count = 0;
		foreach ( self::held_orders() as $order ) {
			if ( self::applies( $order ) && ! self::applies( $order, $start ) ) {
				++$count;
			}
		}
		return $count;
	}

	/**
	 * Days (Y-m-d) from which each held order without invoice counts (the later of its creation and
	 * payment), for the screens to count what a day would leave out. Up to 500.
	 *
	 * @return list<string>
	 */
	public static function held_days(): array {
		$days = array();
		foreach ( self::held_orders() as $order ) {
			if ( ! self::applies( $order ) ) {
				continue;
			}
			$times  = array_filter( array( $order->get_date_created()?->getTimestamp(), $order->get_date_paid()?->getTimestamp() ) );
			$days[] = $times ? wp_date( 'Y-m-d', (int) max( $times ) ) : wp_date( 'Y-m-d' );
		}
		return $days;
	}

	/**
	 * Held orders waiting for their first invoice (not the ones with an invoice to correct).
	 *
	 * @return list<\WC_Order>
	 */
	private static function held_orders(): array {
		$orders = wc_get_orders(
			array(
				'type'         => 'shop_order',
				'limit'        => 500,
				'meta_key'     => HoldReason::META, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- The hold reason lives in the order meta.
				'meta_compare' => 'EXISTS',
				'status'       => array_keys( wc_get_order_statuses() ),
			)
		);
		return array_values(
			array_filter(
				(array) $orders,
				static function ( $order ): bool {
					if ( ! $order instanceof \WC_Order ) {
						return false;
					}
					$reason = HoldReason::from_meta( $order->get_meta( HoldReason::META ) );
					return null !== $reason && ! in_array( $reason->code, array( HoldReason::CANCELLED_INVOICED, HoldReason::REINVOICE ), true );
				}
			)
		);
	}

	/**
	 * After saving settings: the change is recorded (event `issue_from_changed`) and the alert of
	 * orders waiting follows what is pending now (R9-M2).
	 *
	 * @param int $before_start Start before saving.
	 * @param int $user_id      User.
	 */
	public static function after_save( int $before_start, int $user_id ): void {
		if ( ! function_exists( 'factova' ) ) {
			return;
		}
		$c = factova()->container();
		if ( self::timestamp() !== $before_start ) {
			$c->get( \Factova\Integrity\EventLog::class )->append(
				'issue_from_changed',
				array(
					'from' => wp_date( 'Y-m-d', $before_start ),
					'to'   => self::effective_date(),
				),
				$user_id
			);
		}
		\Factova\Alerts\AlertService::sync_count( 'held_orders', count( $c->get( \Factova\Admin\PendingService::class )->lists()['orders'] ) );
	}

	/**
	 * Validates a new day against the one in force (R9-M1, R9-M2).
	 *
	 * @param string|null $date      New day (null: the default).
	 * @param bool        $confirmed The merchant confirmed leaving held orders out.
	 * @throws \InvalidArgumentException `issue_from_later` (issuing on, a later day) or
	 *                                   `issue_from_excludes` (held orders left out, not confirmed).
	 */
	public static function check_change( ?string $date, bool $confirmed ): void {
		$new     = null === $date ? self::default_timestamp() : self::day_start( $date );
		$current = self::timestamp();
		if ( $new <= $current ) {
			return;
		}
		if ( SetupService::completed() ) {
			throw new \InvalidArgumentException( 'issue_from_later' );
		}
		if ( ! $confirmed && self::excluded( $new ) > 0 ) {
			throw new \InvalidArgumentException( 'issue_from_excludes' );
		}
	}
}
