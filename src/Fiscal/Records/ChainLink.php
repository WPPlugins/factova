<?php
/**
 * Chain link (Encadenamiento).
 *
 * @package Factova
 */

declare( strict_types=1 );

namespace Factova\Fiscal\Records;

use Factova\Fiscal\FiscalException;

defined( 'ABSPATH' ) || exit;

/**
 * Either `PrimerRegistro = S` or `RegistroAnterior` with the previous record's IDFactura and its
 * 64-character uppercase hexadecimal hash [V].
 *
 * For a previous anulación, IDFactura is the one of the cancelled invoice (the AEAT examples chain
 * by the invoice key of the previous record, whatever its kind).
 *
 * @since 0.1.0
 */
final class ChainLink {

	/**
	 * Constructor.
	 *
	 * @param InvoiceId|null $previous_id   IDFactura of the previous record (null for the first record).
	 * @param string         $previous_hash Hash of the previous record ('' for the first record).
	 * @throws FiscalException When the hash is not 64 uppercase hexadecimal characters.
	 */
	private function __construct(
		public readonly ?InvoiceId $previous_id,
		public readonly string $previous_hash
	) {
		if ( null !== $previous_id && ! preg_match( '/^[0-9A-F]{64}$/', $previous_hash ) ) {
			throw new FiscalException( 'chain_hash', 'The previous hash must be 64 uppercase hexadecimal characters.' );
		}
	}

	/**
	 * First record of the chain.
	 */
	public static function first(): self {
		return new self( null, '' );
	}

	/**
	 * Link to the previous record.
	 *
	 * @param InvoiceId $previous_id   IDFactura of the previous record.
	 * @param string    $previous_hash Its hash.
	 */
	public static function after( InvoiceId $previous_id, string $previous_hash ): self {
		return new self( $previous_id, $previous_hash );
	}

	/**
	 * Whether this is the first record.
	 */
	public function is_first(): bool {
		return null === $this->previous_id;
	}
}
