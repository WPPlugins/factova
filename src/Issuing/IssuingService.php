<?php
/**
 * Public issuing API of the Lite.
 *
 * @package Factova
 */

declare( strict_types=1 );

namespace Factova\Issuing;

use Factova\Fiscal\Codes\InvoiceType;
use Factova\Fiscal\Codes\RectificationType;
use Factova\Fiscal\Records\BreakdownLine;
use Factova\Fiscal\Records\Party;

defined( 'ABSPATH' ) || exit;

/**
 * Calls the sealed Issuer and, only after the COMMIT, fires the read-only actions and enqueues the
 * sending (ARCHITECTURE § 2.5 step 11). The admin (L8) and extensions call this same API: one
 * call, one record, one transaction.
 *
 * @since 0.2.0
 */
final class IssuingService {

	/**
	 * Constructor.
	 *
	 * @param Issuer            $issuer            Issuer.
	 * @param CorrectionService $corrections       Subsanación and anulación.
	 * @param DraftFactory      $drafts            Corrective and F3 drafts.
	 * @param \Closure|null     $guard             Returns a block reason (string) or null.
	 * @param \Closure|null     $environment_guard Whether a new invoice may be issued in an environment.
	 */
	public function __construct( private Issuer $issuer, private CorrectionService $corrections, private DraftFactory $drafts, private ?\Closure $guard = null, private ?\Closure $environment_guard = null ) {
	}

	/**
	 * Refuses every new record while the guard reports a block (possible clone, ARCHITECTURE § 2.8).
	 *
	 * @throws IssuingException When blocked.
	 */
	private function check(): void {
		$reason = null === $this->guard ? null : ( $this->guard )();
		if ( is_string( $reason ) && '' !== $reason ) {
			throw new IssuingException( $reason, 'Issuing is blocked: ' . $reason ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Technical message; REST returns only the reason code, and the message is escaped where it is shown (esc_html in OrderScreens, text node in React).
		}
	}

	/**
	 * Issues an invoice (order, refund or manual draft).
	 *
	 * @param InvoiceDraft $draft Draft (already through the input filters and the validator).
	 * @throws IssuingException When issuing is blocked, or in test once the installation went to production.
	 */
	public function issue( InvoiceDraft $draft ): IssueResult {
		$this->check();
		// V-2: second net. Once the installation went to production, no new invoice in test.
		if ( null !== $this->environment_guard && true !== ( $this->environment_guard )( $draft->environment ) ) {
			throw new IssuingException( IssuingException::PRODUCTION_FINAL, 'This installation is already in production: no invoice is issued in the test environment.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Technical message; REST returns only the reason code, and the message is escaped where it is shown (esc_html in OrderScreens, text node in React).
		}
		return $this->done( $this->issuer->issue( $draft ) );
	}

	/**
	 * Corrective invoice R1-R5, by differences or by substitution, one at a time.
	 *
	 * @param IssuerProfile     $issuer      Obligado.
	 * @param int               $original_id Invoice being corrected.
	 * @param InvoiceType       $type        R1-R5.
	 * @param RectificationType $mode        I or S.
	 * @param BreakdownLine[]   $breakdown   Lines.
	 * @param string            $reason      Reason (DescripcionOperacion).
	 * @param SeriesRef         $series      Series.
	 * @param Party|null        $recipient   Recipient when the original has none.
	 */
	public function rectify( IssuerProfile $issuer, int $original_id, InvoiceType $type, RectificationType $mode, array $breakdown, string $reason, SeriesRef $series, ?Party $recipient = null ): IssueResult {
		$draft = $this->drafts->rectification( $issuer, $original_id, $type, $mode, $breakdown, $reason, $series, ( new \DateTimeImmutable( 'now' ) )->setTimezone( $issuer->tz() ), $recipient );
		return $this->issue( $draft );
	}

	/**
	 * F3 replacing simplified invoices.
	 *
	 * @param IssuerProfile         $issuer      Obligado.
	 * @param int[]                 $f2_ids      F2 invoices.
	 * @param Party                 $recipient   Recipient.
	 * @param SeriesRef             $series      Ordinary series.
	 * @param string                $description Description.
	 * @param array<string, string> $recipient_address Address of the customer (0.2.8), or none.
	 */
	public function substitute_simplified( IssuerProfile $issuer, array $f2_ids, Party $recipient, SeriesRef $series, string $description, array $recipient_address = array() ): IssueResult {
		$draft = $this->drafts->substitution( $issuer, $f2_ids, $recipient, $series, $description );
		return $this->issue( $recipient_address ? $draft->with_recipient_address( $recipient_address ) : $draft );
	}

	/**
	 * Manual invoice (draft from Orders\ManualInvoiceBuilder).
	 *
	 * @param InvoiceDraft $draft Draft.
	 */
	public function issue_manual( InvoiceDraft $draft ): IssueResult {
		return $this->issue( $draft );
	}

	/**
	 * Subsanación.
	 *
	 * @param IssuerProfile $issuer     Obligado.
	 * @param int           $invoice_id Invoice.
	 * @param callable|null $change     Allowed change (see Issuer::correct()).
	 */
	public function correct( IssuerProfile $issuer, int $invoice_id, ?callable $change = null ): IssueResult {
		$this->check();
		return $this->done( $this->corrections->correct( $issuer, $invoice_id, $change ) );
	}

	/**
	 * Anulación of an invoice issued by mistake.
	 *
	 * @param IssuerProfile $issuer     Obligado.
	 * @param int           $invoice_id Invoice.
	 */
	public function cancel( IssuerProfile $issuer, int $invoice_id ): IssueResult {
		$this->check();
		return $this->done( $this->corrections->cancel( $issuer, $invoice_id ) );
	}

	/**
	 * Read-only notifications and sending, after the COMMIT.
	 *
	 * @param IssueResult $result Result.
	 */
	private function done( IssueResult $result ): IssueResult {
		/**
		 * Fires after a billing record was committed. Read-only.
		 *
		 * @since 0.2.0
		 *
		 * @param RecordView $record Record.
		 */
		do_action( 'factova_record_created', RecordView::from_result( $result ) );

		if ( function_exists( 'as_enqueue_async_action' ) ) {
			as_enqueue_async_action( 'factova_dispatch', array( $result->chain_id ), 'factova', true );
		}
		return $result;
	}
}
