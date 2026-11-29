<?php
/**
 * Issues invoices when orders reach the configured statuses.
 *
 * @package Factova
 */

declare( strict_types=1 );

namespace Factova\Orders;

use Factova\Core\Settings;
use Factova\Fiscal\FiscalException;
use Factova\Fiscal\RecordRejectedException;
use Factova\Issuing\InvoiceDraft;
use Factova\Issuing\IssuingException;
use Factova\Issuing\IssuingService;
use Factova\Persistence\Connection;
use Factova\Persistence\InvoiceRepository;
use Factova\Queue\ConsentGate;

defined( 'ABSPATH' ) || exit;

/**
 * `woocommerce_order_status_changed` → issue in the same request (local, milliseconds); failures
 * become a visible hold reason, and transient ones a retry with Action Scheduler
 * (`factova_issue_order`). Admin, REST and POS orders use the same trigger (ARCHITECTURE § 4.1).
 * Idempotent: the unique original-invoice key makes a second status change a no-op.
 *
 * @since 0.3.0
 */
final class Triggers {

	public const RETRY_HOOK = 'factova_issue_order';

	/**
	 * Order meta: the order was left out by «Start invoicing from» (the day in force then).
	 */
	public const BEFORE_START_META = '_factova_before_start';

	/**
	 * Action Scheduler hook: after the setup ends, the orders held while it was not finished are
	 * issued (R9-M1: «the invoice will be issued when you finish it»).
	 */
	public const AFTER_SETUP_HOOK = 'factova_issue_after_setup';

	/**
	 * Action Scheduler hook: after a new key is accepted (migration to FACTOVA_SECRET or recovery in
	 * Tools), the orders held with `key_changed` are issued (0.2.10, DECISIONES 26-11-2026, point 4).
	 */
	public const AFTER_KEY_HOOK = 'factova_issue_after_key';

	/**
	 * Orders and refunds released per run of AFTER_KEY_HOOK; the next batch is queued (AUDITORIA-0.2.10 L-1).
	 */
	public const KEY_BATCH = 50;

	/**
	 * «Issue the invoice now» on an order before «Start invoicing from» (R9-B1).
	 *
	 * @var bool
	 */
	private bool $force_start = false;

	/**
	 * Orders already handled in this request by on_status() (order id => status), so the safety net
	 * of `status_changed` does not repeat the attempt (or the hold) for the same transition.
	 *
	 * @var array<int, string>
	 */
	private array $handled = array();

	/**
	 * Constructor.
	 *
	 * @param Connection   $db      Connection.
	 * @param DraftBuilder $drafts  Draft builder.
	 * @param callable     $service Lazy IssuingService factory (the issuer needs the producer identity).
	 * @param ConsentGate  $consent Consent (withdrawn consent also stops issuing, ARCHITECTURE § 7.2).
	 */
	public function __construct( private Connection $db, private DraftBuilder $drafts, private $service, private ConsentGate $consent ) {
	}

	/**
	 * Hooks.
	 */
	public function register(): void {
		// 0.2.8 (PRUEBAS-PREPORTAL G-2): `woocommerce_order_status_<to>` fires before the transition
		// hooks that send the customer emails («processing», «completed»), so the invoice exists and is
		// attached to the first email the customer receives. `status_changed` stays as the safety net.
		foreach ( (array) Settings::get( 'issue_statuses' ) as $status ) {
			if ( is_string( $status ) && '' !== $status ) {
				add_action( 'woocommerce_order_status_' . sanitize_key( $status ), array( $this, 'on_status' ), 5, 2 );
			}
		}
		add_action( 'woocommerce_order_status_changed', array( $this, 'on_status_changed' ), 20, 4 );
		add_action( self::RETRY_HOOK, array( $this, 'retry' ) );
		add_action( 'factova_setup_completed', array( $this, 'schedule_after_setup' ) );
		add_action(
			self::AFTER_SETUP_HOOK,
			function (): void {
				$this->issue_after_setup();
			}
		);
		add_action( 'factova_key_accepted', array( $this, 'schedule_after_key' ) );
		add_action(
			self::AFTER_KEY_HOOK,
			function ( $after = 0 ): void {
				$this->release_key_holds( (int) $after );
			}
		);
	}

	/**
	 * Order reached an issuing status (before the customer emails).
	 *
	 * @param int            $order_id Order id.
	 * @param \WC_Order|null $order    Order.
	 */
	public function on_status( $order_id, $order = null ): void {
		$order = $order instanceof \WC_Order ? $order : wc_get_order( (int) $order_id );
		if ( $order instanceof \WC_Order && in_array( $order->get_status(), (array) Settings::get( 'issue_statuses' ), true ) ) {
			$this->handled[ $order->get_id() ] = $order->get_status();
			$this->maybe_issue( $order );
		}
	}

	/**
	 * Status change.
	 *
	 * @param int       $order_id Order id.
	 * @param string    $from     Old status.
	 * @param string    $to       New status.
	 * @param \WC_Order $order    Order.
	 */
	public function on_status_changed( $order_id, $from, $to, $order = null ): void {
		if ( ! in_array( (string) $to, (array) Settings::get( 'issue_statuses' ), true ) ) {
			return;
		}
		if ( ( $this->handled[ (int) $order_id ] ?? '' ) === (string) $to ) {
			unset( $this->handled[ (int) $order_id ] );
			return;
		}
		$order = $order instanceof \WC_Order ? $order : wc_get_order( (int) $order_id );
		if ( $order instanceof \WC_Order ) { // Refunds are WC_Order_Refund, not WC_Order.
			$this->maybe_issue( $order );
		}
	}

	/**
	 * Scheduled retry.
	 *
	 * @param int $order_id Order id.
	 */
	public function retry( $order_id ): void {
		$order = wc_get_order( (int) $order_id );
		if ( $order instanceof \WC_Order ) { // Refunds are WC_Order_Refund, not WC_Order.
			$this->maybe_issue( $order );
		}
	}

	/**
	 * The setup ended: issue in the background the orders held while it was not finished.
	 */
	public function schedule_after_setup(): void {
		if ( function_exists( 'as_enqueue_async_action' ) ) {
			as_enqueue_async_action( self::AFTER_SETUP_HOOK, array(), 'factova', true );
			return;
		}
		$this->issue_after_setup();
	}

	/**
	 * A new key was accepted: issue in the background the orders held with `key_changed` (0.2.10).
	 */
	public function schedule_after_key(): void {
		if ( function_exists( 'as_enqueue_async_action' ) ) {
			as_enqueue_async_action( self::AFTER_KEY_HOOK, array( 0 ), 'factova', true );
			return;
		}
		$after = 0;
		do {
			$after = $this->release_key_holds( $after, false );
		} while ( $after > 0 );
	}

	/**
	 * Releases, in batches and in id order, **every** order and refund held with `key_changed`
	 * (AUDITORIA-0.2.10 L-1): the orders go through the same issuing as on their status change, and the
	 * refunds through the corrective invoice of a refund (`RefundMapper::RETRY_HOOK`), which issues
	 * nothing twice and holds again with its own reason whatever still needs the merchant. When a batch
	 * is full, the next one is queued after the last id, so an order that stays held never loops.
	 *
	 * @since 0.2.10
	 *
	 * @param int  $after Last id of the previous batch (0: from the start).
	 * @param bool $queue Queue the next batch (false: the caller loops).
	 * @param int  $size  Batch size.
	 * @return int Last id handled when there may be more, or 0 when finished.
	 */
	public function release_key_holds( int $after = 0, bool $queue = true, int $size = self::KEY_BATCH ): int {
		$items = array();
		foreach ( array( 'shop_order', 'shop_order_refund' ) as $type ) {
			foreach ( $this->held_ids( HoldReason::KEY_CHANGED, $type ) as $id ) {
				if ( $id > $after ) {
					$items[ $id ] = $type;
				}
			}
		}
		ksort( $items );
		$batch = array_slice( $items, 0, max( 1, $size ), true );
		$last  = 0;
		foreach ( $batch as $id => $type ) {
			$last = (int) $id;
			$item = wc_get_order( (int) $id );
			if ( ! $item instanceof \WC_Abstract_Order || HoldReason::KEY_CHANGED !== HoldReason::from_meta( $item->get_meta( HoldReason::META ) )?->code ) {
				continue;
			}
			if ( $item instanceof \WC_Order_Refund ) {
				do_action( 'factova_issue_refund', $item->get_parent_id(), $item->get_id() ); // RefundMapper::RETRY_HOOK.
			} elseif ( 'shop_order' === $type && $item instanceof \WC_Order ) {
				$this->maybe_issue( $item );
			}
		}
		if ( count( $items ) <= max( 1, $size ) ) {
			return 0;
		}
		if ( $queue && function_exists( 'as_enqueue_async_action' ) ) {
			as_enqueue_async_action( self::AFTER_KEY_HOOK, array( $last ), 'factova' );
		}
		return $last;
	}

	/**
	 * Ids of the orders or refunds whose hold reason is one code, filtered in the query.
	 *
	 * @param string $code Hold reason.
	 * @param string $type `shop_order` or `shop_order_refund`.
	 * @return list<int>
	 */
	private function held_ids( string $code, string $type ): array {
		$args = array(
			'type'         => $type,
			'limit'        => -1,
			'return'       => 'ids',
			'orderby'      => 'ID',
			'order'        => 'ASC',
			// The hold reason lives in the order meta; ids only, after a key change. meta_key/meta_value work
			// with HPOS and with the posts storage (which has no meta_query in wc_get_orders()).
			'meta_key'     => HoldReason::META, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- See above.
			'meta_value'   => '"' . $code . '"', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- See above.
			'meta_compare' => 'LIKE',
		);
		if ( 'shop_order' === $type ) {
			$args['status'] = (array) Settings::get( 'issue_statuses' );
		}
		return array_map( 'intval', (array) wc_get_orders( $args ) );
	}

	/**
	 * Issues the orders held with `setup_incomplete` (up to 200; any other stays in Pending with its
	 * reason and its «Issue» button).
	 *
	 * @return list<int> Orders attempted.
	 */
	public function issue_after_setup(): array {
		return $this->issue_held( HoldReason::SETUP_INCOMPLETE );
	}

	/**
	 * Issues the orders held with one reason (up to 200; any other stays in Pending with its reason and
	 * its «Issue» button).
	 *
	 * @since 0.2.10
	 *
	 * @param string $code Hold reason.
	 * @return list<int> Orders attempted.
	 */
	public function issue_held( string $code ): array {
		$done = array();
		$ids  = wc_get_orders(
			array(
				'type'         => 'shop_order',
				'limit'        => 200,
				'return'       => 'ids',
				'meta_key'     => HoldReason::META, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- The hold reason lives in the order meta.
				'meta_compare' => 'EXISTS',
				'status'       => (array) Settings::get( 'issue_statuses' ),
			)
		);
		foreach ( (array) $ids as $id ) {
			$order  = wc_get_order( (int) $id );
			$reason = $order instanceof \WC_Order ? HoldReason::from_meta( $order->get_meta( HoldReason::META ) ) : null;
			if ( null === $reason || $code !== $reason->code ) {
				continue;
			}
			$this->maybe_issue( $order );
			$done[] = (int) $id;
		}
		return $done;
	}

	/**
	 * Issues the original invoice of an order if it has none.
	 *
	 * @param \WC_Order $order Order.
	 * @return int|HoldReason|null Invoice id, hold reason, or null when it already had one.
	 */
	public function maybe_issue( \WC_Order $order ): int|HoldReason|null {
		return $this->guarded( $order, 0 );
	}

	/**
	 * «Issue the invoice now» for an order before «Start invoicing from» (R9-B1): the express decision
	 * of the merchant, from the order box. Every other rule still applies.
	 *
	 * @param \WC_Order $order Order.
	 * @return int|HoldReason|null Invoice id, hold reason, or null when it already had one.
	 */
	public function issue_now( \WC_Order $order ): int|HoldReason|null {
		$this->force_start = true;
		try {
			return $this->guarded( $order, 0 );
		} finally {
			$this->force_start = false;
		}
	}

	/**
	 * AUDITORIA-FINAL F-2: issues a new invoice for an order that is paid again after its invoice was
	 * fully corrected (held with `reinvoice_needed`; «Issue» in Pending). The new invoice has its own
	 * key (round 2, 3…) [ASESOR].
	 *
	 * @param \WC_Order $order Order.
	 * @return int|HoldReason|null Invoice id, hold reason, or null when there is nothing to issue.
	 */
	public function reinvoice( \WC_Order $order ): int|HoldReason|null {
		$state = ( new \Factova\Persistence\RectificationQuery( $this->db ) )->order_state( $order->get_id(), (string) Settings::get( 'environment' ) );
		if ( null === $state || \Factova\Persistence\RectificationQuery::TOTAL !== $state['state'] || ! in_array( $order->get_status(), (array) Settings::get( 'issue_statuses' ), true ) ) {
			return null;
		}
		return $this->guarded( $order, ( new \Factova\Persistence\RectificationQuery( $this->db ) )->next_round( $order->get_id(), (string) Settings::get( 'environment' ) ) );
	}

	/**
	 * The attempt with the B3 safety net.
	 *
	 * @param \WC_Order $order Order.
	 * @param int       $round 0 for the normal path; 2, 3… for a new invoice after a full correction.
	 */
	private function guarded( \WC_Order $order, int $round ): int|HoldReason|null {
		try {
			return $this->attempt( $order, $round );
		} catch ( \Throwable $e ) {
			// AUDITORIA B3: nothing may leave a paid order without invoice and without reason, nor break
			// the payment webhook or the checkout with an error 500.
			if ( function_exists( 'as_schedule_single_action' ) ) {
				as_schedule_single_action( time() + 300, self::RETRY_HOOK, array( $order->get_id() ), 'factova', true );
			}
			return $this->safe_hold( $order, new HoldReason( HoldReason::ISSUING, get_class( $e ) . ': ' . mb_substr( $e->getMessage(), 0, 300 ) ) );
		}
	}

	/**
	 * Holds without ever throwing (the database itself may be the problem).
	 *
	 * @param \WC_Order  $order  Order.
	 * @param HoldReason $reason Reason.
	 */
	private function safe_hold( \WC_Order $order, HoldReason $reason ): HoldReason {
		try {
			return $this->hold( $order, $reason );
		} catch ( \Throwable $e ) {
			unset( $e ); // The reconciliation sweep will find the order (Orders\Reconciler).
			return $reason;
		}
	}

	/**
	 * The issuing attempt.
	 *
	 * @param \WC_Order $order Order.
	 * @param int       $round 0 for the normal path; 2, 3… for a new invoice after a full correction.
	 * @return int|HoldReason|null
	 */
	private function attempt( \WC_Order $order, int $round = 0 ): int|HoldReason|null {
		$environment = (string) Settings::get( 'environment' );
		if ( 0 === $round && null !== ( new InvoiceRepository( $this->db ) )->find_original_for_order( $order->get_id(), $environment ) ) {
			// AUDITORIA-FINAL F-2: paid again after its invoice was fully corrected (cancellation,
			// full refund): never a sale without invoice, never silently. It waits in Pending.
			$state = in_array( $order->get_status(), CancelledInvoices::STATUSES, true ) ? null : ( new \Factova\Persistence\RectificationQuery( $this->db ) )->order_state( $order->get_id(), $environment );
			if ( null !== $state && \Factova\Persistence\RectificationQuery::TOTAL === $state['state'] && in_array( $order->get_status(), (array) Settings::get( 'issue_statuses' ), true ) ) {
				return $this->hold( $order, new HoldReason( HoldReason::REINVOICE, (string) $state['invoice']['num_serie_factura'] ) );
			}
			return null;
		}
		// Cancelled, failed or unpaid before it was invoiced: nothing is issued (DECISIONES
		// «Cancelaciones»), not even from Pending or a scheduled retry; it leaves Pending.
		if ( in_array( $order->get_status(), CancelledInvoices::STATUSES, true ) ) {
			if ( null !== HoldReason::from_meta( $order->get_meta( HoldReason::META ) ) ) {
				$order->delete_meta_data( HoldReason::META );
				$order->save();
			}
			return null;
		}
		// AUDITORIA R3: consent given for an older version of the texts has its own reason and alert.
		$environment = \Factova\Fiscal\Environment::tryFrom( (string) Settings::get( 'environment' ) );
		if ( true === Settings::get( 'issuing_enabled' ) && null !== $environment && 'outdated' === \Factova\Setup\Consent::state( $environment ) ) {
			do_action( 'factova_alert', 'consent_outdated', array( 'order' => $order->get_id() ) );
			return $this->hold( $order, new HoldReason( HoldReason::CONSENT_OUTDATED ) );
		}
		if ( true !== Settings::get( 'issuing_enabled' ) || ! $this->consent->allows_sending() ) {
			return $this->hold( $order, new HoldReason( HoldReason::SETUP_INCOMPLETE ) );
		}
		// 0.2.8 (pedidos antiguos): an order created and paid before «Start invoicing from» is not
		// invoiced by Factova. Reauditoría 9: a hold is never removed in silence (it stays on the order)
		// and the order says why, once, in a note.
		if ( 0 === $round && ! $this->force_start && ! IssueFrom::applies( $order ) ) {
			if ( '' === (string) $order->get_meta( self::BEFORE_START_META ) ) {
				$order->update_meta_data( self::BEFORE_START_META, IssueFrom::effective_date() );
				$order->add_order_note(
					sprintf(
						/* translators: %s: day of «Start invoicing from». */
						__( 'Factova does not invoice this order: it is before «Start invoicing from» (%s). If it needs an invoice, issue it from this box or move the day back in Settings.', 'factova' ),
						IssueFrom::effective_date()
					)
				);
				$order->save();
			}
			return null;
		}
		// AUDITORIA M6: without a safe key there is no issuing at all.
		if ( null !== \Factova\Credentials\KeyProvider::problem() ) {
			return $this->hold( $order, new HoldReason( HoldReason::SECRET_REQUIRED ) );
		}

		/**
		 * Lets an extension delay the invoice of an order. It can return `true` or a HoldReason; it
		 * can never skip the invoice: the order stays listed as pending with the reason.
		 *
		 * @since 0.3.0
		 *
		 * @param true|HoldReason $gate  Gate.
		 * @param \WC_Order       $order Order.
		 */
		$gate = apply_filters( 'factova_order_issue_gate', true, $order );
		if ( $gate instanceof HoldReason ) {
			return $this->hold( $order, $gate );
		}
		if ( true !== $gate ) {
			return $this->hold( $order, new HoldReason( HoldReason::GATE, 'invalid gate value' ) );
		}

		$draft = $this->drafts->build( $order );
		if ( $draft instanceof HoldReason ) {
			return $this->hold( $order, $draft );
		}
		// H-1 (Lite 0.2.2): a new invoice only with an issuer allowed to issue new invoices now.
		if ( ! \Factova\Issuing\NewInvoicePolicy::allows( $this->db, $draft->issuer->id ) ) {
			return $this->hold( $order, new HoldReason( HoldReason::ISSUER_UNAVAILABLE, 'issuer ' . $draft->issuer->id . ' cannot issue new invoices' ) );
		}
		if ( $round > 1 ) {
			$draft = $draft->as_round( $round );
		}
		return $this->issue( $order, $draft );
	}

	/**
	 * Calls the issuing service.
	 *
	 * @param \WC_Order    $order Order.
	 * @param InvoiceDraft $draft Draft.
	 */
	private function issue( \WC_Order $order, InvoiceDraft $draft ): int|HoldReason|null {
		try {
			$service = ( $this->service )();
			if ( ! $service instanceof IssuingService ) {
				return $this->hold( $order, new HoldReason( HoldReason::ISSUING, 'issuing service unavailable' ) );
			}
			$result = $service->issue( $draft );
		} catch ( IssuingException $e ) {
			if ( IssuingException::ALREADY_ISSUED === $e->reason() ) {
				return null;
			}
			if ( in_array( $e->reason(), array( IssuingException::RETRY_LATER, IssuingException::CLOCK_BEHIND ), true ) && function_exists( 'as_schedule_single_action' ) ) {
				as_schedule_single_action( time() + 60, self::RETRY_HOOK, array( $order->get_id() ), 'factova', true );
			}
			return $this->hold( $order, new HoldReason( $e->reason(), $e->getMessage() ) );
		} catch ( RecordRejectedException $e ) {
			$codes = array_map( static fn( $v ): string => $v->code, $e->violations() );
			return $this->hold( $order, new HoldReason( HoldReason::RECORD_RULES, implode( ', ', $codes ) ) );
		} catch ( FiscalException $e ) {
			return $this->hold( $order, new HoldReason( HoldReason::RECORD_RULES, $e->reason() ) );
		}

		if ( null !== HoldReason::from_meta( $order->get_meta( HoldReason::META ) ) ) {
			$order->delete_meta_data( HoldReason::META );
			$order->save();
		}
		return $result->invoice_id;
	}

	/**
	 * Records a hold reason on the order and notifies.
	 *
	 * @param \WC_Order  $order  Order.
	 * @param HoldReason $reason Reason.
	 */
	private function hold( \WC_Order $order, HoldReason $reason ): HoldReason {
		$current = HoldReason::from_meta( $order->get_meta( HoldReason::META ) );
		if ( null === $current || $current->code !== $reason->code || $current->detail !== $reason->detail ) {
			$order->update_meta_data( HoldReason::META, $reason->to_array() );
			$order->save();
		}

		/**
		 * Fires when an order is held without invoice. Read-only.
		 *
		 * @since 0.3.0
		 *
		 * @param int        $order_id Order id.
		 * @param HoldReason $reason   Reason.
		 */
		do_action( 'factova_order_held', $order->get_id(), $reason );
		return $reason;
	}
}
