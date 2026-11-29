<?php
/**
 * Invoice column and box in the orders screens (HPOS and posts).
 *
 * @package Factova
 */

declare( strict_types=1 );

namespace Factova\Orders;

use Factova\Admin\Capabilities;
use Factova\Checkout\TaxIdReader;
use Factova\Checkout\Vies;
use Factova\Persistence\Connection;
use Factova\Persistence\InvoiceStatusQuery;
use Factova\Persistence\QueueRepository;

defined( 'ABSPATH' ) || exit;

/**
 * ARCHITECTURE § 2.4: column "Invoice" in the orders list with HPOS (`woocommerce_page_wc-orders`)
 * and with posts (`edit-shop_order`), loaded for the whole page in one query; and a box in the order
 * screen (`wc_get_page_screen_id( 'shop-order' )`) with the invoices, their AEAT state, the hold
 * reason and the captured tax data (read-only once there is an invoice).
 *
 * @since 0.3.0
 */
final class OrderScreens {

	/**
	 * Action of admin-post for «Issue the invoice now» (R9-B1).
	 */
	public const ISSUE_NOW = 'factova_issue_now';

	/**
	 * Preloaded statuses.
	 *
	 * @var array<int, list<array<string, mixed>>>|null
	 */
	private ?array $statuses = null;

	/**
	 * Order ids of the current list page.
	 *
	 * @var int[]
	 */
	private array $page_ids = array();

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
		add_filter( 'manage_woocommerce_page_wc-orders_columns', array( $this, 'columns' ) );
		add_action( 'manage_woocommerce_page_wc-orders_custom_column', array( $this, 'render_hpos' ), 10, 2 );
		add_filter( 'manage_edit-shop_order_columns', array( $this, 'columns' ) );
		add_action( 'manage_shop_order_posts_custom_column', array( $this, 'render_posts' ), 10, 2 );
		add_filter( 'woocommerce_order_query', array( $this, 'capture_hpos_page' ), 10, 2 );
		add_filter( 'the_posts', array( $this, 'capture_posts_page' ), 10, 2 );
		add_action( 'add_meta_boxes', array( $this, 'add_box' ) );
		add_action( 'admin_post_' . self::ISSUE_NOW, array( $this, 'issue_now' ) );
	}

	/**
	 * «Issue the invoice now» on an order before «Start invoicing from» (R9-B1): capability
	 * `factova_issue_invoices` and a nonce for that order. Recorded in the event log.
	 */
	public function issue_now(): void {
		// The nonce is bound to the order, so it is checked first, with the id it was made for.
		check_admin_referer( self::ISSUE_NOW . '_' . absint( wp_unslash( $_GET['order'] ?? 0 ) ) );
		$order_id = isset( $_GET['order'] ) ? absint( wp_unslash( $_GET['order'] ) ) : 0;
		if ( ! current_user_can( Capabilities::ISSUE_INVOICES ) ) {
			wp_die( esc_html__( 'You do not have permission to do this. Ask an administrator of the shop.', 'factova' ), 403 );
		}
		$order = wc_get_order( $order_id );
		if ( ! $order instanceof \WC_Order ) {
			wp_die( esc_html__( 'Order not found.', 'factova' ), 404 );
		}
		$result = factova()->container()->get( Triggers::class )->issue_now( $order );
		factova()->container()->get( \Factova\Integrity\EventLog::class )->append(
			'manual_issue_order',
			array(
				'order_id'     => $order_id,
				'before_start' => true,
				'result'       => $result instanceof HoldReason ? $result->code : $result,
			),
			get_current_user_id()
		);
		wp_safe_redirect( $order->get_edit_order_url() );
		exit;
	}

	/**
	 * Adds the column after the status.
	 *
	 * @param array<string, string> $columns Columns.
	 * @return array<string, string>
	 */
	public function columns( $columns ): array {
		$out = array();
		foreach ( (array) $columns as $key => $label ) {
			$out[ $key ] = $label;
			if ( 'order_status' === $key ) {
				$out['factova_invoice'] = __( 'Invoice', 'factova' );
			}
		}
		if ( ! isset( $out['factova_invoice'] ) ) {
			$out['factova_invoice'] = __( 'Invoice', 'factova' );
		}
		return $out;
	}

	/**
	 * Remembers the order ids of the HPOS list page.
	 *
	 * @param mixed $results Results.
	 * @param mixed $args    Query arguments (unused).
	 * @return mixed
	 */
	public function capture_hpos_page( $results, $args = null ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- Filter signature.
		if ( is_admin() && is_array( $results ) && isset( $results['orders'] ) ) {
			foreach ( (array) $results['orders'] as $order ) {
				$this->page_ids[] = $order instanceof \WC_Order ? $order->get_id() : (int) $order;
			}
			$this->statuses = null;
		} elseif ( is_admin() && is_array( $results ) ) {
			foreach ( $results as $order ) {
				if ( $order instanceof \WC_Order ) {
					$this->page_ids[] = $order->get_id();
				}
			}
			$this->statuses = null;
		}
		return $results;
	}

	/**
	 * Remembers the order ids of the posts list page.
	 *
	 * @param mixed     $posts Posts.
	 * @param \WP_Query $query Query.
	 * @return mixed
	 */
	public function capture_posts_page( $posts, $query = null ) {
		if ( is_admin() && $query instanceof \WP_Query && 'shop_order' === $query->get( 'post_type' ) && is_array( $posts ) ) {
			foreach ( $posts as $post ) {
				$this->page_ids[] = (int) ( $post->ID ?? $post );
			}
			$this->statuses = null;
		}
		return $posts;
	}

	/**
	 * Cell (HPOS).
	 *
	 * @param string    $column Column.
	 * @param \WC_Order $order  Order.
	 */
	public function render_hpos( $column, $order ): void {
		if ( 'factova_invoice' === $column && $order instanceof \WC_Order ) {
			echo wp_kses_post( $this->cell( $order ) );
		}
	}

	/**
	 * Cell (posts).
	 *
	 * @param string $column  Column.
	 * @param int    $post_id Order id.
	 */
	public function render_posts( $column, $post_id ): void {
		if ( 'factova_invoice' !== $column ) {
			return;
		}
		$order = wc_get_order( (int) $post_id );
		if ( $order instanceof \WC_Order ) {
			echo wp_kses_post( $this->cell( $order ) );
		}
	}

	/**
	 * HTML of the cell.
	 *
	 * @param \WC_Order $order Order.
	 */
	public function cell( \WC_Order $order ): string {
		$invoices = $this->statuses_for( $order->get_id() );
		if ( $invoices ) {
			$parts = array();
			foreach ( $invoices as $invoice ) {
				$parts[] = '<span class="factova-invoice factova-' . esc_attr( (string) ( $invoice['status'] ?? 'none' ) ) . '">' . esc_html( (string) $invoice['number'] ) . ' · ' . esc_html( self::status_label( $invoice['status'] ?? null ) ) . '</span>';
			}
			return implode( '<br>', $parts );
		}
		$hold = HoldReason::from_meta( $order->get_meta( HoldReason::META ) );
		if ( null !== $hold ) {
			// UX M14: the reason is also readable without a mouse (screen readers and keyboard).
			return '<span class="factova-held" title="' . esc_attr( $hold->message() ) . '">' . esc_html__( 'On hold', 'factova' ) . '<span class="screen-reader-text">: ' . esc_html( $hold->message() ) . '</span></span>';
		}
		return '<span aria-hidden="true">–</span><span class="screen-reader-text">' . esc_html__( 'No invoice', 'factova' ) . '</span>';
	}

	/**
	 * Adds the box to the order screen.
	 */
	public function add_box(): void {
		if ( ! function_exists( 'wc_get_page_screen_id' ) || ! current_user_can( Capabilities::VIEW_INVOICES ) ) {
			return;
		}
		add_meta_box( 'factova-invoice', __( 'VERI*FACTU invoice', 'factova' ), array( $this, 'render_box' ), wc_get_page_screen_id( 'shop-order' ), 'side', 'high' );
	}

	/**
	 * Box content.
	 *
	 * @param \WC_Order|\WP_Post $order_or_post Order (HPOS) or post (posts storage).
	 */
	public function render_box( $order_or_post ): void {
		$order = $order_or_post instanceof \WC_Order ? $order_or_post : wc_get_order( $order_or_post instanceof \WP_Post ? $order_or_post->ID : 0 );
		if ( ! $order instanceof \WC_Order ) {
			return;
		}
		echo wp_kses_post( $this->box( $order ) );
	}

	/**
	 * HTML of the box.
	 *
	 * @param \WC_Order $order Order.
	 */
	public function box( \WC_Order $order ): string {
		$invoices = ( new InvoiceStatusQuery( $this->db ) )->for_orders( array( $order->get_id() ) )[ $order->get_id() ] ?? array();
		$data     = ( new TaxIdReader() )->read( $order );
		$html     = '';

		if ( $invoices ) {
			$html .= $this->invoices_html( $order );
		}
		$hold = HoldReason::from_meta( $order->get_meta( HoldReason::META ) );
		if ( null !== $hold && ( ! $invoices || HoldReason::CANCELLED_INVOICED === $hold->code ) ) {
			$html .= '<p class="factova-held">' . esc_html( $hold->message() ) . '</p>';
			if ( '' !== $hold->detail && HoldReason::CANCELLED_INVOICED !== $hold->code ) {
				$html .= '<p class="description">' . esc_html( $hold->detail ) . '</p>';
			}
		} elseif ( ! $invoices ) {
			$html .= '<p>' . esc_html__( 'No invoice yet.', 'factova' ) . '</p>';
		}
		// R9-B1: an order before «Start invoicing from» is not invoiced by Factova; it says so and, with
		// the right capability, offers to issue it now.
		if ( ! $invoices && ! IssueFrom::applies( $order ) ) {
			$html .= '<p class="factova-held">' . esc_html(
				sprintf(
					/* translators: %s: day of «Start invoicing from». */
					__( 'Order before «Start invoicing from» (%s): Factova does not invoice it. If it needs an invoice, issue it now or move the day back in Settings.', 'factova' ),
					IssueFrom::effective_date()
				)
			) . '</p>';
			if ( current_user_can( Capabilities::ISSUE_INVOICES ) ) {
				$url   = wp_nonce_url( admin_url( 'admin-post.php?action=' . self::ISSUE_NOW . '&order=' . $order->get_id() ), self::ISSUE_NOW . '_' . $order->get_id() );
				$html .= '<p><a class="button" href="' . esc_url( $url ) . '">' . esc_html__( 'Issue the invoice now', 'factova' ) . '</a></p>';
			}
		}

		$html .= '<p>' . esc_html__( 'Complete invoice requested:', 'factova' ) . ' ' . esc_html( $data['wants_invoice'] ? __( 'Yes', 'factova' ) : __( 'No', 'factova' ) ) . '<br>';
		$html .= esc_html__( 'Tax ID:', 'factova' ) . ' ' . esc_html( '' === $data['tax_id'] ? '–' : $data['tax_id'] ) . '</p>';
		$vies  = $order->get_meta( Vies::META );
		if ( is_array( $vies ) ) {
			$html .= '<p>' . esc_html( self::vies_label( (string) ( $vies['status'] ?? '' ) ) ) . ' (' . esc_html( \Factova\Admin\Display::local_datetime( (string) ( $vies['checked_at'] ?? '' ) ) ) . ')</p>';
		}
		if ( $invoices ) {
			$diff  = ( new InvoiceDifferences( $this->db ) )->for_order( $order );
			$html .= null === $diff
				? '<p class="description">' . esc_html__( 'The invoice is already issued. If you edit the order, the invoice does not change; to correct it, issue a corrective invoice.', 'factova' ) . '</p>'
				: '<p class="factova-differs"><strong>' . esc_html( InvoiceDifferences::message( $diff ) ) . '</strong></p>';
		}
		return $html;
	}

	/**
	 * Invoices of the order with their corrective invoices and what is left to correct
	 * (DECISIONES «Las rectificativas tienen que verse en el plugin»).
	 *
	 * @param \WC_Order $order Order.
	 */
	public function invoices_html( \WC_Order $order ): string {
		$p         = $this->db->prefix();
		$rows      = $this->db->rows(
			"SELECT i.*, q.status AS aeat_status FROM {$p}factova_invoices i
			LEFT JOIN {$p}factova_records r ON r.id = (SELECT MAX(r2.id) FROM {$p}factova_records r2 WHERE r2.invoice_id = i.id)
			LEFT JOIN {$p}factova_queue q ON q.record_id = r.id
			WHERE i.order_id = %d ORDER BY i.id ASC",
			array( $order->get_id() )
		);
		$originals = array_values( array_filter( $rows, static fn( array $r ): bool => ! str_starts_with( (string) $r['invoice_type'], 'R' ) ) );
		$query     = new \Factova\Persistence\RectificationQuery( $this->db );
		$of        = $query->of( $originals );
		$listed    = array();
		$html      = '<ul class="factova-invoices">';
		foreach ( $originals as $row ) {
			$id      = (int) $row['id'];
			$balance = \Factova\Persistence\RectificationQuery::balance( (int) $row['importe_total'], $of[ $id ] ?? array() );
			$html   .= '<li>' . $this->invoice_line( $row, (string) $row['aeat_status'], $balance['state'] );
			if ( ! empty( $of[ $id ] ) ) {
				$html .= '<ul class="factova-rectifications">';
				foreach ( $of[ $id ] as $r ) {
					$listed[ (int) $r['id'] ] = true;
					$html                    .= '<li>' . $this->invoice_line(
						array(
							'id'                => $r['id'],
							'num_serie_factura' => $r['number'],
							'invoice_type'      => $r['type'],
							'importe_total'     => $r['total'],
							'issue_date'        => $r['issue_date'],
						),
						(string) $r['aeat_status'],
						''
					) . '</li>';
				}
				$html .= '</ul>';
			}
			$pending = $this->left_to_correct( $order, $row, $balance['balance'] );
			if ( $pending > 0 ) {
				/* translators: %s: amount. */
				$html .= '<p class="factova-left"><strong>' . esc_html( sprintf( __( 'Left to correct: %s', 'factova' ), self::money( $pending ) ) ) . '</strong>';
				if ( current_user_can( Capabilities::ISSUE_INVOICES ) ) {
					// UX M14: one click to the proposed corrective invoice.
					$html .= '<br><a href="' . esc_url( admin_url( 'admin.php?page=factova#/pending' ) ) . '">' . esc_html__( 'Review in Pending', 'factova' ) . '</a>';
				}
				$html .= '</p>';
			} elseif ( ! empty( $of[ $id ] ) ) {
				$html .= '<p class="description">' . esc_html__( 'Nothing left to correct.', 'factova' ) . '</p>';
			}
			$html .= '</li>';
		}
		foreach ( $rows as $row ) {
			if ( str_starts_with( (string) $row['invoice_type'], 'R' ) && ! isset( $listed[ (int) $row['id'] ] ) ) {
				$html .= '<li>' . $this->invoice_line( $row, (string) $row['aeat_status'], '' ) . '</li>';
			}
		}
		return $html . '</ul>';
	}

	/**
	 * One invoice: number, type, amount, date, AEAT status and PDF.
	 *
	 * @param array<string, mixed> $row    Invoice.
	 * @param string               $status Queue status.
	 * @param string               $state  Rectified state of an original ('' for corrective invoices).
	 */
	private function invoice_line( array $row, string $status, string $state ): string {
		$type  = (string) $row['invoice_type'];
		$html  = str_starts_with( $type, 'R' ) ? esc_html__( 'Corrective invoice', 'factova' ) . ' ' : '';
		$html .= '<strong>' . esc_html( (string) $row['num_serie_factura'] ) . '</strong> (' . esc_html( $type ) . ') · ' . esc_html( self::money( (int) $row['importe_total'] ) ) . ' · ' . esc_html( \Factova\Admin\Display::date( (string) $row['issue_date'] ) ) . '<br>';
		$html .= '<span class="factova-' . esc_attr( '' === $status ? 'none' : $status ) . '">' . esc_html( self::status_label( '' === $status ? null : $status ) ) . '</span>';
		if ( \Factova\Persistence\RectificationQuery::TOTAL === $state ) {
			$html .= ' · <span class="factova-rectified-total">' . esc_html__( 'Fully corrected', 'factova' ) . '</span>';
		} elseif ( \Factova\Persistence\RectificationQuery::PARTIAL === $state ) {
			$html .= ' · <span class="factova-rectified-partial">' . esc_html__( 'Partly corrected', 'factova' ) . '</span>';
		}
		$html .= ' · <a href="' . esc_url( \Factova\Pdf\Download::admin_url( (int) $row['id'] ) ) . '">' . esc_html__( 'PDF', 'factova' ) . '<span class="screen-reader-text"> ' . esc_html( (string) $row['num_serie_factura'] ) . '</span></a>';
		return $html;
	}

	/**
	 * Amount of an invoice still to be corrected: everything when the order is no longer paid
	 * (cancelled, failed, pending payment or refunded), otherwise the WooCommerce refunds not yet
	 * corrected.
	 *
	 * @param \WC_Order                  $order   Order.
	 * @param array<string, string|null> $row     Original invoice.
	 * @param int                        $balance Balance after its corrective invoices (cents).
	 */
	private function left_to_correct( \WC_Order $order, array $row, int $balance ): int {
		if ( 'F2' === $row['invoice_type'] && $this->substituted( (int) $row['id'] ) ) {
			return 0; // Replaced by an F3: the F3 carries the balance.
		}
		$expected = in_array( $order->get_status(), array_merge( CancelledInvoices::STATUSES, array( 'refunded' ) ), true )
			? 0
			: (int) $row['importe_total'] - DraftBuilder::cents( $order->get_total_refunded() );
		return max( 0, $balance - $expected );
	}

	/**
	 * Whether an F2 was replaced by an F3.
	 *
	 * @param int $invoice_id F2.
	 */
	private function substituted( int $invoice_id ): bool {
		$p   = $this->db->prefix();
		$num = $this->db->value( "SELECT num_serie_factura FROM {$p}factova_invoices WHERE id = %d", array( $invoice_id ) );
		return null !== $num && null !== $this->db->value(
			"SELECT id FROM {$p}factova_invoices WHERE invoice_type = 'F3' AND refs LIKE %s LIMIT 1",
			array( '%' . addcslashes( '"num":' . (string) json_encode( $num, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ), '_%\\' ) . '%' ) // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Same encoding as the stored refs.
		);
	}

	/**
	 * Amount for the screens.
	 *
	 * @param int $cents Cents.
	 */
	private static function money( int $cents ): string {
		return \Factova\Admin\Display::money( $cents );
	}

	/**
	 * Result of the VIES check in words (UX M14).
	 *
	 * @param string $status Vies::VALID|INVALID|UNAVAILABLE.
	 */
	private static function vies_label( string $status ): string {
		return match ( $status ) {
			Vies::VALID   => __( 'EU VAT number valid according to VIES', 'factova' ),
			Vies::INVALID => __( 'EU VAT number not valid according to VIES', 'factova' ),
			default       => __( 'VIES could not be checked', 'factova' ),
		};
	}

	/**
	 * Statuses of an order, loading the whole page in one query.
	 *
	 * @param int $order_id Order.
	 * @return list<array<string, mixed>>
	 */
	private function statuses_for( int $order_id ): array {
		if ( null === $this->statuses || ! in_array( $order_id, $this->page_ids, true ) ) {
			$this->page_ids[] = $order_id;
			$this->statuses   = ( new InvoiceStatusQuery( $this->db ) )->for_orders( $this->page_ids );
		}
		return $this->statuses[ $order_id ] ?? array();
	}

	/**
	 * Label of a queue status.
	 *
	 * @param string|null $status Status.
	 */
	public static function status_label( ?string $status ): string {
		return match ( $status ) {
			QueueRepository::ACCEPTED             => __( 'Accepted by the AEAT', 'factova' ),
			QueueRepository::ACCEPTED_WITH_ERRORS => __( 'Accepted with errors', 'factova' ),
			QueueRepository::REJECTED             => __( 'Rejected by the AEAT', 'factova' ),
			QueueRepository::SUPERSEDED           => __( 'Corrected', 'factova' ),
			QueueRepository::PENDING, QueueRepository::IN_FLIGHT => __( 'Pending sending', 'factova' ),
			default                               => __( 'Issued', 'factova' ),
		};
	}
}
