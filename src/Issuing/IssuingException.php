<?php
/**
 * Issuing errors.
 *
 * @package Factova
 */

declare( strict_types=1 );

namespace Factova\Issuing;

defined( 'ABSPATH' ) || exit;

/**
 * Issuing stopped for a reason the merchant must see (ARCHITECTURE § 4.1 hold reasons). Nothing
 * was written: the transaction was rolled back.
 *
 * @since 0.2.0
 */
class IssuingException extends \RuntimeException {

	public const CLOCK_BEHIND      = 'clock_behind';
	public const CHAIN_INTEGRITY   = 'chain_integrity';
	public const RESTORED_BACKUP   = 'restored_backup';
	public const RETRY_LATER       = 'retry_later';
	public const ALREADY_ISSUED    = 'already_issued';
	public const NOT_FOUND         = 'not_found';
	public const NOT_CONFIGURED    = 'not_configured';
	public const NOT_ANSWERED      = 'not_answered_yet';
	public const ALREADY_CANCELLED = 'already_cancelled';
	public const TOO_OLD           = 'too_old';
	public const NOT_ALLOWED       = 'not_allowed';
	public const CLONE             = 'possible_clone';
	public const DUPLICATE_NUMBER  = 'duplicate_number';
	public const SERIES_INVALID    = 'series_invalid';
	public const EXCEEDS_BALANCE   = 'exceeds_balance';
	public const PRODUCTION_FINAL  = 'production_final';

	/**
	 * Constructor.
	 *
	 * @param string          $reason   One of the constants.
	 * @param string          $message  Technical message.
	 * @param int             $existing Existing invoice id (ALREADY_ISSUED).
	 * @param \Throwable|null $previous Previous.
	 */
	public function __construct( private string $reason, string $message, private int $existing = 0, ?\Throwable $previous = null ) {
		parent::__construct( $message, 0, $previous );
	}

	/**
	 * Reason.
	 */
	public function reason(): string {
		return $this->reason;
	}

	/**
	 * Existing invoice id for ALREADY_ISSUED.
	 */
	public function existing_invoice_id(): int {
		return $this->existing;
	}
}
