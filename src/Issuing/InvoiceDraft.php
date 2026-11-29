<?php
/**
 * Draft of an invoice to issue.
 *
 * @package Factova
 */

declare( strict_types=1 );

namespace Factova\Issuing;

use Factova\Fiscal\Codes\InvoiceType;
use Factova\Fiscal\Codes\RectificationType;
use Factova\Fiscal\Environment;
use Factova\Fiscal\Records\BreakdownLine;
use Factova\Fiscal\Records\InvoiceId;
use Factova\Fiscal\Records\Party;
use Factova\Fiscal\Records\RectifiedAmounts;

defined( 'ABSPATH' ) || exit;

/**
 * Everything the issuer needs except what is fixed inside the transaction: number, issue date,
 * FechaHoraHusoGenRegistro, chain link and totals (computed from the breakdown). Input filters act
 * on drafts before this point; once here, nothing else can change it (ARCHITECTURE D6).
 *
 * @since 0.2.0
 */
final class InvoiceDraft {

	/**
	 * Constructor.
	 *
	 * @param IssuerProfile           $issuer             Obligado.
	 * @param Environment             $environment        Environment.
	 * @param SeriesRef               $series             Series.
	 * @param InvoiceType             $type               TipoFactura.
	 * @param string                  $description        DescripcionOperacion.
	 * @param BreakdownLine[]         $breakdown          Desglose.
	 * @param Party[]                 $recipients         Destinatarios.
	 * @param string                  $source             `order`, `refund`, `manual`, `f3` or `rectification`.
	 * @param array<int, mixed>       $line_items         Lines for the PDF (description, quantity, price, rate).
	 * @param int|null                $order_id           Order id.
	 * @param int|null                $refund_id          Refund id.
	 * @param bool                    $is_order_original  Whether this is the original invoice of the order (idempotency key).
	 * @param \DateTimeImmutable|null $operation_date     FechaOperacion when it differs from the issue date.
	 * @param RectificationType|null  $rectification_type TipoRectificativa.
	 * @param InvoiceId[]             $rectified          FacturasRectificadas.
	 * @param InvoiceId[]             $substituted        FacturasSustituidas.
	 * @param RectifiedAmounts|null   $rectified_amounts  ImporteRectificacion.
	 * @param string|null             $external_ref       RefExterna.
	 * @param int[]                   $wc_rate_ids        WooCommerce tax rate id per breakdown line.
	 * @param int                     $created_by         User id.
	 * @param string                  $currency           Currency (v1 only EUR).
	 * @param int                     $original_round     1 for the first invoice of the order; 2, 3… for a new invoice
	 *                                                    after the previous one was fully corrected (AUDITORIA-FINAL F-2).
	 * @param array<string, string>   $recipient_address Postal address of the recipient for the PDF (0.2.8, RD 1619/2012 art. 6.1.e):
	 *                                                    IssuerAddress fields plus `country`; empty when unknown.
	 */
	public function __construct(
		public readonly IssuerProfile $issuer,
		public readonly Environment $environment,
		public readonly SeriesRef $series,
		public readonly InvoiceType $type,
		public readonly string $description,
		public readonly array $breakdown,
		public readonly array $recipients = array(),
		public readonly string $source = 'order',
		public readonly array $line_items = array(),
		public readonly ?int $order_id = null,
		public readonly ?int $refund_id = null,
		public readonly bool $is_order_original = false,
		public readonly ?\DateTimeImmutable $operation_date = null,
		public readonly ?RectificationType $rectification_type = null,
		public readonly array $rectified = array(),
		public readonly array $substituted = array(),
		public readonly ?RectifiedAmounts $rectified_amounts = null,
		public readonly ?string $external_ref = null,
		public readonly array $wc_rate_ids = array(),
		public readonly int $created_by = 0,
		public readonly string $currency = 'EUR',
		public readonly int $original_round = 1,
		public readonly array $recipient_address = array()
	) {
	}

	/**
	 * Same draft with the postal address of the recipient (0.2.8: manual invoices and F3).
	 *
	 * @since 0.2.8
	 *
	 * @param array<string, string> $address IssuerAddress fields plus `country`.
	 */
	public function with_recipient_address( array $address ): self {
		return new self( $this->issuer, $this->environment, $this->series, $this->type, $this->description, $this->breakdown, $this->recipients, $this->source, $this->line_items, $this->order_id, $this->refund_id, $this->is_order_original, $this->operation_date, $this->rectification_type, $this->rectified, $this->substituted, $this->rectified_amounts, $this->external_ref, $this->wc_rate_ids, $this->created_by, $this->currency, $this->original_round, $address );
	}

	/**
	 * Unique key of the invoice of the order (`order_original_key`): the order id for the first one,
	 * and round × 10^15 + order id for the next ones (the numeric form of «order:<id>:<round>»; the
	 * column stays a BIGINT, nothing in the fiscal tables changes). Null when not an order original.
	 */
	public function original_key(): ?int {
		if ( ! $this->is_order_original || null === $this->order_id ) {
			return null;
		}
		return $this->original_round <= 1 ? $this->order_id : $this->original_round * 1000000000000000 + $this->order_id;
	}

	/**
	 * The same draft as the n-th invoice of its order.
	 *
	 * @param int $round Round (2 or more).
	 */
	public function as_round( int $round ): self {
		return new self( $this->issuer, $this->environment, $this->series, $this->type, $this->description, $this->breakdown, $this->recipients, $this->source, $this->line_items, $this->order_id, $this->refund_id, $this->is_order_original, $this->operation_date, $this->rectification_type, $this->rectified, $this->substituted, $this->rectified_amounts, $this->external_ref, $this->wc_rate_ids, $this->created_by, $this->currency, max( 1, $round ) );
	}
}
