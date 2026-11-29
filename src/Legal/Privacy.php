<?php
/**
 * Privacy: suggested policy text, personal data exporter and eraser.
 *
 * @package Factova
 */

declare( strict_types=1 );

namespace Factova\Legal;

use Factova\Persistence\Connection;

defined( 'ABSPATH' ) || exit;

/**
 * ARCHITECTURE § 8 and MARCO-LEGAL § 4. The exporter lists the invoices of the orders of the email
 * address. The eraser **never** deletes fiscal data: it answers that they are kept by legal
 * obligation (art. 17.3.b GDPR; invoices and billing records must be kept for the limitation period
 * of the General Tax Law) [ABOGADO: review of the texts].
 *
 * @since 0.5.0
 */
final class Privacy {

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
		add_action( 'admin_init', array( $this, 'policy' ) );
		add_filter( 'wp_privacy_personal_data_exporters', array( $this, 'exporters' ) );
		add_filter( 'wp_privacy_personal_data_erasers', array( $this, 'erasers' ) );
	}

	/**
	 * Suggested text for the privacy policy.
	 */
	public function policy(): void {
		if ( function_exists( 'wp_add_privacy_policy_content' ) ) {
			wp_add_privacy_policy_content( 'Factova', wp_kses_post( wpautop( self::policy_text(), false ) ) );
		}
	}

	/**
	 * The suggested text.
	 */
	public static function policy_text(): string {
		return implode(
			"\n\n",
			array(
				'<strong>' . __( 'Invoices and the Spanish Tax Agency (AEAT)', 'factova' ) . '</strong>',
				__( 'When we issue an invoice for your order, our invoicing system generates a billing record and sends it to the Spanish Tax Agency (Agencia Estatal de Administración Tributaria, AEAT) through its VERI*FACTU service, as required by Royal Decree 1007/2023 and Order HAC/1177/2024. The record contains our tax data, the invoice number and date, the amounts and taxes and, on complete invoices, your name or company name and your tax identification number. The legal basis is the fulfilment of a legal obligation (art. 6.1.c GDPR).', 'factova' ),
				__( 'Complete invoices also show your billing address, as the invoicing rules require (art. 6 of Royal Decree 1619/2012). It is kept with the invoice and is not sent to the AEAT.', 'factova' ),
				__( 'The invoice includes a QR code. Scanning it opens a page of the AEAT where you can check that the invoice was reported; our shop does not receive any data when you do it.', 'factova' ),
				__( 'If you ask for a complete invoice with a VAT number of another EU country and we have enabled the check, we send that number to the VIES service of the European Commission to confirm it is valid.', 'factova' ),
				__( 'We keep invoices and billing records for the period required by tax law, even if you ask us to delete your account. You can request a copy of your invoices at any time.', 'factova' ),
			)
		);
	}

	/**
	 * Registers the exporter.
	 *
	 * @param array<string, mixed> $exporters Exporters.
	 * @return array<string, mixed>
	 */
	public function exporters( $exporters ): array {
		$exporters                     = (array) $exporters;
		$exporters['factova-invoices'] = array(
			'exporter_friendly_name' => __( 'Invoices (Factova)', 'factova' ),
			'callback'               => array( $this, 'export' ),
		);
		return $exporters;
	}

	/**
	 * Registers the eraser.
	 *
	 * @param array<string, mixed> $erasers Erasers.
	 * @return array<string, mixed>
	 */
	public function erasers( $erasers ): array {
		$erasers                     = (array) $erasers;
		$erasers['factova-invoices'] = array(
			'eraser_friendly_name' => __( 'Invoices (Factova)', 'factova' ),
			'callback'             => array( $this, 'erase' ),
		);
		return $erasers;
	}

	/**
	 * Exports the invoices of the orders of an email address.
	 *
	 * @param string $email Email.
	 * @param int    $page  Page.
	 * @return array{data: list<array<string, mixed>>, done: bool}
	 */
	public function export( $email, $page = 1 ): array {
		$orders = $this->orders( (string) $email, (int) $page );
		$data   = array();
		$p      = $this->db->prefix();
		foreach ( $orders as $order_id ) {
			$rows    = $this->db->rows( "SELECT id, num_serie_factura, issue_date, invoice_type, importe_total, recipient, recipient_address FROM {$p}factova_invoices WHERE order_id = %d ORDER BY id", array( $order_id ) );
			$current = \Factova\Persistence\CurrentRecipient::apply( $this->db, $rows );
			foreach ( $current as $i => $row ) {
				$data[] = array(
					'group_id'    => 'factova-invoices',
					'group_label' => __( 'Invoices', 'factova' ),
					'item_id'     => 'factova-invoice-' . $row['id'],
					'data'        => array(
						array(
							'name'  => __( 'Invoice number', 'factova' ),
							'value' => (string) $row['num_serie_factura'],
						),
						array(
							'name'  => __( 'Issue date', 'factova' ),
							'value' => (string) $row['issue_date'],
						),
						array(
							'name'  => __( 'Type', 'factova' ),
							'value' => (string) $row['invoice_type'],
						),
						array(
							'name'  => __( 'Total', 'factova' ),
							'value' => number_format_i18n( (int) $row['importe_total'] / 100, 2 ) . ' €',
						),
						array(
							'name'  => __( 'Customer data on the invoice', 'factova' ),
							'value' => (string) $row['recipient'],
						),
						// AUDITORIA-0.2.8 B-4: the address of the customer kept with a complete invoice.
						array(
							'name'  => __( 'Customer address on the invoice', 'factova' ),
							// AUDITORIA-0.2.8 R-1: the address of the recipient in force (never the previous customer's).
							'value' => implode( ', ', \Factova\Setup\IssuerAddress::lines( \Factova\Persistence\CurrentRecipient::address( $this->db, $rows[ $i ] ) ) ),
						),
						array(
							'name'  => __( 'Order', 'factova' ),
							'value' => (string) $order_id,
						),
					),
				);
			}
		}
		return array(
			'data' => $data,
			'done' => count( $orders ) < 50,
		);
	}

	/**
	 * Never erases fiscal data; explains why.
	 *
	 * @param string $email Email.
	 * @param int    $page  Page.
	 * @return array{items_removed: bool, items_retained: bool, messages: list<string>, done: bool}
	 */
	public function erase( $email, $page = 1 ): array {
		$orders   = $this->orders( (string) $email, (int) $page );
		$p        = $this->db->prefix();
		$retained = false;
		foreach ( $orders as $order_id ) {
			if ( null !== $this->db->value( "SELECT id FROM {$p}factova_invoices WHERE order_id = %d LIMIT 1", array( $order_id ) ) ) {
				$retained = true;
				break;
			}
		}
		return array(
			'items_removed'  => false,
			'items_retained' => $retained,
			'messages'       => $retained ? array( __( 'Invoices and billing records are kept by legal obligation (tax law; art. 17.3.b GDPR) and were not erased.', 'factova' ) ) : array(),
			'done'           => count( $orders ) < 50,
		);
	}

	/**
	 * Order ids of an email address, 50 per page.
	 *
	 * @param string $email Email.
	 * @param int    $page  Page.
	 * @return list<int>
	 */
	private function orders( string $email, int $page ): array {
		if ( ! function_exists( 'wc_get_orders' ) || ! is_email( $email ) ) {
			return array();
		}
		return array_map(
			'intval',
			(array) wc_get_orders(
				array(
					'billing_email' => $email,
					'limit'         => 50,
					'page'          => max( 1, $page ),
					'return'        => 'ids',
					'type'          => 'shop_order',
				)
			)
		);
	}
}
