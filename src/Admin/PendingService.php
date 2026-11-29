<?php
/**
 * Pending screen: held orders and refunds.
 *
 * @package Factova
 */

declare( strict_types=1 );

namespace Factova\Admin;

use Factova\Core\Settings;
use Factova\Integrity\EventLog;
use Factova\Orders\CancelledInvoices;
use Factova\Orders\DraftBuilder;
use Factova\Orders\HoldReason;
use Factova\Orders\RefundMapper;
use Factova\Orders\Triggers;
use Factova\Persistence\Connection;
use Factova\Persistence\InvoiceRepository;
use Factova\Persistence\IssuerRepository;
use Factova\Persistence\OptionLock;
use Factova\Persistence\RectificationQuery;

defined( 'ABSPATH' ) || exit;

/**
 * ARCHITECTURE § 7.1 «Pendientes» and § 4.4: orders held with their reason (issued one by one with
 * «Issue»), refunds held because an amount-only refund spans several tax rates (the merchant confirms
 * the split, proposed proportionally), and orders that reached an issuing status while the plugin
 * was deactivated (§ 2.9).
 *
 * The lists use `meta_key` + `meta_compare`, which both order storages honour in `wc_get_orders()`
 * (legacy storage ignores `meta_query` there).
 *
 * Since 0.2.1 (DECISIONES «P-1»), an order held because it belongs to another obligado that cannot
 * issue now (extension deactivated or uninstalled, issuer retired, extension not
 * active) can be invoiced with the main NIF, only with an express confirmation of the merchant
 * («this sale is invoiced by the main company»), never when it has an invoice with an amount left to
 * correct (since 0.2.2 an order whose invoice was fully corrected and is paid again can be released:
 * its new invoice is issued by the main NIF). The issuer metas are removed, the order is marked as
 * released, and a note and an event remain.
 *
 * @since 0.5.0
 */
final class PendingService {

	/**
	 * Nonce action of the release to the main NIF.
	 */
	public const RELEASE_NONCE = 'factova_release_issuer';

	/**
	 * Nonce action of «I checked the EU VAT number» (0.2.8, G-1).
	 */
	public const EU_VAT_NONCE = 'factova_confirm_eu_vat';

	/**
	 * Constructor.
	 *
	 * @param Connection             $db       Connection.
	 * @param Triggers               $triggers Order triggers.
	 * @param RefundMapper           $refunds  Refund mapper.
	 * @param EventLog               $log      Event log.
	 * @param CancelledInvoices|null $cancelled Cancelled with invoice.
	 */
	public function __construct( private Connection $db, private Triggers $triggers, private RefundMapper $refunds, private EventLog $log, private ?CancelledInvoices $cancelled = null ) {
	}

	/**
	 * Held orders and refunds.
	 *
	 * @return array{orders: list<array<string, mixed>>, refunds: list<array<string, mixed>>, deactivation: list<array<string, mixed>>}
	 */
	public function lists(): array {
		$orders = array();
		foreach ( wc_get_orders( $this->held_args( 'shop_order' ) ) as $order ) {
			if ( ! $order instanceof \WC_Order ) {
				continue;
			}
			$reason = HoldReason::from_meta( $order->get_meta( HoldReason::META ) );
			// 0.2.8 (pedidos antiguos): an order created and paid before «Start invoicing from» is not
			// pending (the previous system invoiced it), unless Factova already invoiced it.
			if ( ! \Factova\Orders\IssueFrom::applies( $order ) && ! in_array( $reason?->code, array( HoldReason::CANCELLED_INVOICED, HoldReason::REINVOICE ), true ) ) {
				continue;
			}
			$orders[] = array(
				'order_id' => $order->get_id(),
				'number'   => $order->get_order_number(),
				'date'     => $order->get_date_created() ? $order->get_date_created()->date( 'Y-m-d H:i' ) : '',
				'total'    => (int) round( (float) $order->get_total() * 100 ),
				'status'   => $order->get_status(),
				'customer' => trim( $order->get_formatted_billing_full_name() ),
				'reason'   => null === $reason ? '' : $reason->code,
				'message'  => null === $reason ? '' : $reason->message(),
				'detail'   => null === $reason ? '' : $reason->detail,
				'tax_id'   => HoldReason::EU_B2B_UNVERIFIED === ( $reason?->code ) ? (string) ( new \Factova\Checkout\TaxIdReader() )->read( $order )['tax_id'] : '',
				'edit_url' => $order->get_edit_order_url(),
				// Lite 0.2.1: «Invoice with the main NIF» (express confirmation) is offered.
				'release'  => null !== $reason && in_array( $reason->code, self::releasable_codes(), true ) && null === $this->release_blocker( $order ),
			);
			if ( null !== $reason && HoldReason::CANCELLED_INVOICED === $reason->code && null !== $this->cancelled ) {
				$state                            = $this->cancelled->outstanding( $order->get_id() );
				$last                             = count( $orders ) - 1;
				$orders[ $last ]['rectification'] = null === $state ? null : array(
					'invoice'     => (string) $state['invoice']['num_serie_factura'],
					'type'        => \Factova\Fiscal\Codes\InvoiceType::F2->value === $state['invoice']['invoice_type'] ? 'R5' : 'R1',
					'outstanding' => (int) $state['total'],
					'corrected'   => count( $state['rectifications'] ),
				);
			}
		}
		$refunds = array();
		foreach ( wc_get_orders( $this->held_args( 'shop_order_refund' ) ) as $refund ) {
			if ( ! $refund instanceof \WC_Order_Refund ) {
				continue;
			}
			$reason = HoldReason::from_meta( $refund->get_meta( HoldReason::META ) );
			$parent = wc_get_order( $refund->get_parent_id() );
			$item   = array(
				'refund_id' => $refund->get_id(),
				'order_id'  => $refund->get_parent_id(),
				// UX A11: the merchant knows the order number and the date, not the refund id.
				'number'    => $parent instanceof \WC_Order ? (string) $parent->get_order_number() : (string) $refund->get_parent_id(),
				'date'      => $refund->get_date_created() ? $refund->get_date_created()->date( 'Y-m-d H:i' ) : '',
				'edit_url'  => $parent instanceof \WC_Order ? $parent->get_edit_order_url() : '',
				'amount'    => -abs( (int) round( (float) $refund->get_amount() * 100 ) ),
				'reason'    => null === $reason ? '' : $reason->code,
				'message'   => null === $reason ? '' : $reason->message(),
				'lines'     => array(),
			);
			if ( null !== $reason && HoldReason::REFUND_ALLOCATION === $reason->code ) {
				$taxes     = $this->original_taxes( $refund->get_parent_id() );
				$remaining = RefundMapper::remaining_by_line( $this->db, $refund->get_parent_id() );
				$proposal  = RefundMapper::propose( $refund, $taxes, $remaining );
				foreach ( $taxes as $row ) {
					$item['lines'][] = array(
						'tax_line_id' => (int) $row['id'],
						'rate'        => null === $row['tipo'] ? null : (string) $row['tipo'],
						're_rate'     => null === $row['tipo_re'] ? null : (string) $row['tipo_re'],
						// 0.2.8 (G-3): what is left to correct of the line, not its original amount.
						'gross'       => (int) ( $remaining[ (int) $row['id'] ] ?? 0 ),
						'proposed'    => (int) ( $proposal[ (int) $row['id'] ] ?? 0 ),
					);
				}
			}
			$refunds[] = $item;
		}
		if ( ! $refunds && ! array_filter( $orders, static fn( array $o ): bool => HoldReason::CANCELLED_INVOICED === $o['reason'] ) ) {
			\Factova\Alerts\AlertService::resolve( 'rectification_pending' );
		}
		$primary = ( new IssuerRepository( $this->db ) )->first_active();
		return array(
			'orders'        => $orders,
			'refunds'       => $refunds,
			'deactivation'  => $this->deactivation_orders(),
			'primary'       => null === $primary ? null : array(
				'nif'  => (string) $primary['nif'],
				'name' => (string) $primary['name'],
			),
			'release_nonce' => array_filter( $orders, static fn( array $o ): bool => $o['release'] ) ? wp_create_nonce( self::RELEASE_NONCE ) : '',
			'eu_vat_nonce'  => array_filter( $orders, static fn( array $o ): bool => HoldReason::EU_B2B_UNVERIFIED === $o['reason'] ) ? wp_create_nonce( self::EU_VAT_NONCE ) : '',
		);
	}

	/**
	 * Hold codes that may be released to the main NIF: the order belongs to another obligado that
	 * cannot issue now. Extensions add their own codes.
	 *
	 * @return list<string>
	 */
	public static function releasable_codes(): array {
		/**
		 * Filters the hold codes whose orders the merchant may invoice with the main NIF from Pending,
		 * with an express confirmation. Add only codes that mean «the order belongs to another
		 * obligado that cannot issue now».
		 *
		 * @since 0.2.1
		 *
		 * @param string[] $codes Hold codes.
		 */
		$codes = (array) apply_filters( 'factova_releasable_hold_codes', array( HoldReason::ISSUER_UNAVAILABLE ) );
		return array_values( array_unique( array_map( 'strval', $codes ) ) );
	}

	/**
	 * «Invoice with the main NIF» on an order held for another obligado (DECISIONES «P-1»): with the
	 * express confirmation of the merchant, removes the issuer bound to the order, marks it as
	 * released and issues it with the main NIF; the order note and the event are written after
	 * issuing, with the issuer of the invoice really issued. Never on an order that has an invoice
	 * with an amount left to correct, nor on an order held for another reason. An order whose
	 * invoice was fully corrected (paid again) gets its new invoice through `reinvoice()`
	 * (AUDITORIA-FINAL H-2). One release at a time per order (lock, B-1).
	 *
	 * @param int  $order_id  Order.
	 * @param int  $user_id   User.
	 * @param bool $confirmed Express confirmation («this sale is invoiced by the main company»).
	 * @return array{ok: bool, invoice_id: int, reason: string, message: string}
	 */
	public function release_to_primary( int $order_id, int $user_id, bool $confirmed ): array {
		$order = wc_get_order( $order_id );
		if ( ! $order instanceof \WC_Order ) {
			return self::answer( null, 'not_found', __( 'Order not found.', 'factova' ) );
		}
		if ( ! $confirmed ) {
			return self::answer( null, 'release_confirmation', __( 'Confirm that this sale is invoiced by the main company.', 'factova' ) );
		}
		$lock = 'factova_release_lock_' . $order_id;
		if ( ! ( new OptionLock( $this->db ) )->acquire( $lock ) ) {
			return self::answer( null, 'release_busy', __( 'This order is being released right now. Reload Pending in a moment.', 'factova' ) );
		}
		try {
			return $this->release_locked( $order_id, $user_id );
		} finally {
			( new OptionLock( $this->db ) )->release( $lock );
		}
	}

	/**
	 * The release, with the lock of the order taken.
	 *
	 * @param int $order_id Order.
	 * @param int $user_id  User.
	 * @return array{ok: bool, invoice_id: int, reason: string, message: string}
	 */
	private function release_locked( int $order_id, int $user_id ): array {
		$order = wc_get_order( $order_id ); // Read again inside the lock.
		if ( ! $order instanceof \WC_Order ) {
			return self::answer( null, 'not_found', __( 'Order not found.', 'factova' ) );
		}
		$blocker = $this->release_blocker( $order );
		if ( 'invoiced' === $blocker ) {
			return self::answer( null, 'already_invoiced', __( 'This order already has an invoice: it cannot be moved to another NIF. Corrective invoices are always issued by the issuer of the invoice.', 'factova' ) );
		}
		$hold = HoldReason::from_meta( $order->get_meta( HoldReason::META ) );
		if ( null !== $blocker || null === $hold || ! in_array( $hold->code, self::releasable_codes(), true ) ) {
			return self::answer( null, 'not_releasable', __( 'This order is not held for another issuer: it cannot be released to the main NIF.', 'factova' ) );
		}
		$primary = ( new IssuerRepository( $this->db ) )->first_active();
		if ( null === $primary ) {
			return self::answer( null, HoldReason::NO_ISSUER, ( new HoldReason( HoldReason::NO_ISSUER ) )->message() );
		}

		$from      = (int) DraftBuilder::frozen_issuer( $order );
		$reinvoice = $this->fully_corrected( $order_id );
		$order->delete_meta_data( DraftBuilder::ISSUER_META );
		$order->delete_meta_data( DraftBuilder::HELD_ISSUER_META );
		$order->update_meta_data(
			DraftBuilder::RELEASED_META,
			array(
				'from'   => $from,
				'reason' => $hold->code,
				'user'   => $user_id,
				'at'     => gmdate( 'Y-m-d H:i:s' ),
			)
		);
		$order->save();
		/**
		 * Fires when the merchant released an order to the main NIF, before its invoice is issued.
		 *
		 * @since 0.2.1
		 *
		 * @param int    $order_id    Order id.
		 * @param int    $from_issuer Issuer the order was held for (0 when unknown).
		 * @param string $reason      Hold code that was released.
		 */
		do_action( 'factova_order_released_to_primary', $order_id, $from, $hold->code );

		$order  = wc_get_order( $order_id );
		$result = null;
		if ( $order instanceof \WC_Order ) {
			$result = $reinvoice ? $this->triggers->reinvoice( $order ) : $this->triggers->maybe_issue( $order );
		}

		// Note and event after issuing, with the issuer of the invoice really issued (B-1).
		$invoice = is_int( $result ) ? ( new InvoiceRepository( $this->db ) )->find( $result ) : null;
		$issuer  = null === $invoice ? null : ( new IssuerRepository( $this->db ) )->find( (int) $invoice['issuer_id'] );
		$user    = get_userdata( $user_id );
		$name    = $user instanceof \WP_User ? $user->display_name : '#' . $user_id;
		$this->log->append(
			'issuer_released_to_primary',
			array(
				'order_id'    => $order_id,
				'from_issuer' => $from,
				'to_issuer'   => null === $issuer ? 0 : (int) $issuer['id'],
				'invoice_id'  => is_int( $result ) ? $result : 0,
				'reinvoice'   => $reinvoice,
				'reason'      => $hold->code,
				'result'      => $result instanceof HoldReason ? $result->code : $result,
			),
			$user_id
		);
		$fresh = wc_get_order( $order_id );
		if ( $fresh instanceof \WC_Order ) {
			$fresh->add_order_note(
				null === $issuer || null === $invoice
					? sprintf(
						/* translators: 1: user name, 2: hold reason code. */
						__( 'Factova: %1$s confirmed that this sale is invoiced by the main company. It was held for another issuer (%2$s); it will never be invoiced with that NIF. The invoice is not issued yet: see Pending.', 'factova' ),
						$name,
						$hold->code
					)
					: sprintf(
						/* translators: 1: user name, 2: invoice number, 3: company name, 4: its NIF, 5: hold reason code. */
						__( 'Factova: %1$s confirmed that this sale is invoiced by the main company. Invoice %2$s issued by %3$s (NIF %4$s). It was held for another issuer (%5$s).', 'factova' ),
						$name,
						(string) $invoice['num_serie_factura'],
						(string) $issuer['name'],
						(string) $issuer['nif'],
						$hold->code
					),
				0,
				false
			);
		}
		if ( is_int( $result ) ) {
			return self::answer( $result, '', '' );
		}
		return $result instanceof HoldReason ? self::answer( null, $result->code, $result->message() ) : self::answer( null, 'nothing', __( 'The order was released to the main NIF; it has nothing to invoice now.', 'factova' ) );
	}

	/**
	 * Why an order cannot be released to the main NIF (null when it can, as far as its invoices
	 * go): `invoiced` when its current invoice still has an amount left to correct; `status` when
	 * its invoice is fully corrected but the order is not in a status that issues the invoice.
	 *
	 * @param \WC_Order $order Order.
	 */
	private function release_blocker( \WC_Order $order ): ?string {
		$state = ( new RectificationQuery( $this->db ) )->order_state( $order->get_id(), (string) Settings::get( 'environment' ) );
		if ( null === $state ) {
			return null;
		}
		if ( RectificationQuery::TOTAL !== $state['state'] ) {
			return 'invoiced';
		}
		return in_array( $order->get_status(), (array) Settings::get( 'issue_statuses' ), true ) ? null : 'status';
	}

	/**
	 * Whether the current invoice of an order is fully corrected (a new invoice would be round 2, 3…).
	 *
	 * @param int $order_id Order.
	 */
	private function fully_corrected( int $order_id ): bool {
		$state = ( new RectificationQuery( $this->db ) )->order_state( $order_id, (string) Settings::get( 'environment' ) );
		return null !== $state && RectificationQuery::TOTAL === $state['state'];
	}

	/**
	 * Issues the invoice of a held order now («Issue»).
	 *
	 * @param int $order_id Order.
	 * @param int $user_id  User.
	 * @return array{ok: bool, invoice_id: int, reason: string, message: string}
	 */
	public function issue_order( int $order_id, int $user_id ): array {
		$order = wc_get_order( $order_id );
		if ( ! $order instanceof \WC_Order ) {
			return self::answer( null, 'not_found', __( 'Order not found.', 'factova' ) );
		}
		$hold = HoldReason::from_meta( $order->get_meta( HoldReason::META ) );
		if ( null !== $hold && HoldReason::CANCELLED_INVOICED === $hold->code ) {
			return $this->rectify_cancelled( $order_id, $user_id );
		}
		// H-2 (Lite 0.2.2): an order whose invoice is fully corrected always gets its new invoice through
		// reinvoice(), whatever the stored reason is (no back and forth with the reason of a gate).
		$result = ( null !== $hold && HoldReason::REINVOICE === $hold->code ) || $this->fully_corrected( $order_id ) ? $this->triggers->reinvoice( $order ) : $this->triggers->maybe_issue( $order );
		$this->log->append(
			'manual_issue_order',
			array(
				'order_id' => $order_id,
				'result'   => $result instanceof HoldReason ? $result->code : $result,
			),
			$user_id
		);
		return $result instanceof HoldReason ? self::answer( null, $result->code, $result->message() ) : self::answer( $result, '', '' );
	}

	/**
	 * «I checked the EU VAT number» (0.2.8, PRUEBAS-PREPORTAL G-1): the merchant confirms that the
	 * EU VAT number of a business customer is valid in VIES. It is stored on the order as a VIES result
	 * with source `manual`, the normalised number checked, user and date (AUDITORIA-0.2.8-B B-M2), logged
	 * in `factova_events` and in an order note. The invoice is issued without Spanish VAT: goods shipped
	 * as an intra-Community supply (E5) and services with their own row of the mapping (B-A1). Only for
	 * orders held with `eu_b2b_unverified`.
	 *
	 * @param int  $order_id  Order.
	 * @param int  $user_id   User.
	 * @param bool $confirmed Express confirmation.
	 * @return array{ok: bool, invoice_id: int, reason: string, message: string}
	 */
	public function confirm_eu_vat( int $order_id, int $user_id, bool $confirmed ): array {
		$order = wc_get_order( $order_id );
		if ( ! $order instanceof \WC_Order ) {
			return self::answer( null, 'not_found', __( 'Order not found.', 'factova' ) );
		}
		$hold = HoldReason::from_meta( $order->get_meta( HoldReason::META ) );
		if ( ! $confirmed || null === $hold || HoldReason::EU_B2B_UNVERIFIED !== $hold->code ) {
			return self::answer( null, 'eu_vat_not_applicable', __( 'This order is not waiting for the check of an EU VAT number.', 'factova' ) );
		}
		$data = ( new \Factova\Checkout\TaxIdReader() )->read( $order );
		// AUDITORIA-0.2.8-B B-M2: the number checked, normalised as the invoice will carry it; the
		// confirmation stops counting if the number of the order changes afterwards.
		$tax_id = ( new \Factova\Fiscal\TaxId\Validator() )->validate( (string) $data['tax_id'], (string) $data['country'] )->normalized;
		$order->update_meta_data(
			\Factova\Checkout\Vies::META,
			array(
				'status'     => \Factova\Checkout\Vies::VALID,
				'source'     => 'manual',
				'number'     => $tax_id,
				'checked_at' => gmdate( 'Y-m-d H:i:s' ),
				'user'       => $user_id,
			)
		);
		/* translators: %s: EU VAT number. */
		$order->add_order_note( sprintf( __( 'Factova: the EU VAT number %s was confirmed as valid in VIES by the shop (sale without Spanish VAT to a business of another EU country).', 'factova' ), $tax_id ) );
		$order->save();
		$this->log->append(
			'eu_vat_confirmed',
			array(
				'order_id' => $order_id,
				'tax_id'   => $tax_id,
			),
			$user_id
		);
		return $this->issue_order( $order_id, $user_id );
	}

	/**
	 * Issues the proposed corrective invoice of an order cancelled with invoice (one click). Never an
	 * anulación: a corrective invoice by differences for what is still outstanding.
	 *
	 * @param int $order_id Order.
	 * @param int $user_id  User.
	 * @return array{ok: bool, invoice_id: int, reason: string, message: string}
	 */
	public function rectify_cancelled( int $order_id, int $user_id ): array {
		if ( null === $this->cancelled || ! wc_get_order( $order_id ) instanceof \WC_Order ) {
			return self::answer( null, 'not_found', __( 'Order not found.', 'factova' ) );
		}
		$result = $this->cancelled->rectify( $order_id );
		$this->log->append(
			'cancelled_order_rectified',
			array(
				'order_id' => $order_id,
				'result'   => $result instanceof HoldReason ? $result->code : $result,
			),
			$user_id
		);
		if ( is_int( $result ) ) {
			return self::answer( $result, '', '' );
		}
		return $result instanceof HoldReason ? self::answer( null, $result->code, $result->message() ) : self::answer( null, 'nothing', __( 'Nothing is left to correct: the invoice is already fully corrected.', 'factova' ) );
	}

	/**
	 * Confirms the split of an amount-only refund and issues its corrective invoice.
	 *
	 * @param int             $refund_id  Refund.
	 * @param array<int, int> $allocation Tax line id => gross cents (negative).
	 * @param int             $user_id    User.
	 * @return array{ok: bool, invoice_id: int, reason: string, message: string}
	 */
	public function confirm_allocation( int $refund_id, array $allocation, int $user_id ): array {
		$refund = wc_get_order( $refund_id );
		if ( ! $refund instanceof \WC_Order_Refund ) {
			return self::answer( null, 'not_found', __( 'Refund not found.', 'factova' ) );
		}
		$order = wc_get_order( $refund->get_parent_id() );
		if ( ! $order instanceof \WC_Order ) {
			return self::answer( null, 'not_found', __( 'Order not found.', 'factova' ) );
		}
		$valid = array_map( static fn( array $r ): int => (int) $r['id'], $this->original_taxes( $order->get_id() ) );
		$clean = array();
		foreach ( $allocation as $tax_line_id => $cents ) {
			if ( in_array( (int) $tax_line_id, $valid, true ) ) {
				$clean[ (int) $tax_line_id ] = -abs( (int) $cents );
			}
		}
		if ( array_sum( $clean ) !== -abs( (int) round( (float) $refund->get_amount() * 100 ) ) ) {
			return self::answer( null, HoldReason::REFUND_ALLOCATION, __( 'The parts must add up exactly to the refunded amount.', 'factova' ) );
		}
		$refund->update_meta_data( RefundMapper::ALLOCATION_META, $clean );
		$refund->save();
		$this->log->append(
			'refund_allocation_confirmed',
			array(
				'refund_id'  => $refund_id,
				'allocation' => $clean,
			),
			$user_id
		);
		$result = $this->refunds->handle( $order, $refund );
		if ( is_int( $result ) ) {
			$refund->delete_meta_data( HoldReason::META );
			$refund->save();
			return self::answer( $result, '', '' );
		}
		return $result instanceof HoldReason ? self::answer( null, $result->code, $result->message() ) : self::answer( null, 'nothing', __( 'Nothing to issue for this refund.', 'factova' ) );
	}

	/**
	 * Issues the corrective invoice of a held refund (missed, secret required, retries).
	 *
	 * @param int $refund_id Refund.
	 * @param int $user_id   User.
	 * @return array{ok: bool, invoice_id: int, reason: string, message: string}
	 */
	public function issue_refund( int $refund_id, int $user_id ): array {
		$refund = wc_get_order( $refund_id );
		$order  = $refund instanceof \WC_Order_Refund ? wc_get_order( $refund->get_parent_id() ) : null;
		if ( ! $refund instanceof \WC_Order_Refund || ! $order instanceof \WC_Order ) {
			return self::answer( null, 'not_found', __( 'Refund not found.', 'factova' ) );
		}
		$result = $this->refunds->handle( $order, $refund );
		$this->log->append(
			'manual_issue_refund',
			array(
				'refund_id' => $refund_id,
				'result'    => $result instanceof HoldReason ? $result->code : $result,
			),
			$user_id
		);
		if ( is_int( $result ) ) {
			$refund = wc_get_order( $refund_id );
			$refund->delete_meta_data( HoldReason::META );
			$refund->save();
			return self::answer( $result, '', '' );
		}
		return $result instanceof HoldReason ? self::answer( null, $result->code, $result->message() ) : self::answer( null, 'nothing', __( 'Nothing to issue for this refund.', 'factova' ) );
	}

	/**
	 * Orders that reached an issuing status between the last deactivation and the reactivation
	 * (§ 2.9), still without invoice.
	 *
	 * @return list<array<string, mixed>>
	 */
	public function deactivation_orders(): array {
		$window = get_option( DeactivationWindow::OPTION, array() );
		if ( ! is_array( $window ) || empty( $window['from'] ) || empty( $window['to'] ) ) {
			return array();
		}
		$ids         = wc_get_orders(
			array(
				'status'        => (array) Settings::get( 'issue_statuses' ),
				'date_modified' => (int) $window['from'] . '...' . (int) $window['to'],
				'limit'         => 200,
				'return'        => 'ids',
				'type'          => 'shop_order',
			)
		);
		$repo        = new InvoiceRepository( $this->db );
		$environment = (string) Settings::get( 'environment' );
		$out         = array();
		foreach ( (array) $ids as $id ) {
			if ( null === $repo->find_original_for_order( (int) $id, $environment ) ) {
				$order = wc_get_order( (int) $id );
				if ( $order instanceof \WC_Order ) {
					$out[] = array(
						'order_id' => $order->get_id(),
						'number'   => $order->get_order_number(),
						'status'   => $order->get_status(),
						'edit_url' => $order->get_edit_order_url(),
					);
				}
			}
		}
		return $out;
	}

	/**
	 * Query of held objects.
	 *
	 * @param string $type Order type.
	 * @return array<string, mixed>
	 */
	private function held_args( string $type ): array {
		return array(
			'type'         => $type,
			'limit'        => 200,
			'orderby'      => 'date',
			'order'        => 'DESC',
			'meta_key'     => HoldReason::META, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- The hold reason lives in the order meta.
			'meta_compare' => 'EXISTS',
			'status'       => array_keys( wc_get_order_statuses() ),
		);
	}

	/**
	 * Tax lines of the current original invoice of an order.
	 *
	 * @param int $order_id Order.
	 * @return list<array<string, string|null>>
	 */
	private function original_taxes( int $order_id ): array {
		$p  = $this->db->prefix();
		$id = $this->db->value(
			"SELECT id FROM {$p}factova_invoices WHERE order_id = %d AND environment = %s AND invoice_type IN ('F1','F2','F3') ORDER BY id DESC LIMIT 1",
			array( $order_id, (string) Settings::get( 'environment' ) )
		);
		return null === $id ? array() : ( new InvoiceRepository( $this->db ) )->taxes( (int) $id );
	}

	/**
	 * Uniform answer.
	 *
	 * @param int|null $invoice_id Invoice.
	 * @param string   $reason     Reason code.
	 * @param string   $message    Message.
	 * @return array{ok: bool, invoice_id: int, reason: string, message: string}
	 */
	private static function answer( ?int $invoice_id, string $reason, string $message ): array {
		return array(
			'ok'         => null !== $invoice_id,
			'invoice_id' => (int) $invoice_id,
			'reason'     => $reason,
			'message'    => $message,
		);
	}
}
