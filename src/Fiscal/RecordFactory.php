<?php
/**
 * Generates validated, hashed and serialised records.
 *
 * @package Factova
 */

declare( strict_types=1 );

namespace Factova\Fiscal;

use Factova\Fiscal\Hash\HashCalculator;
use Factova\Fiscal\Records\AltaRecord;
use Factova\Fiscal\Records\AnulacionRecord;
use Factova\Fiscal\Rules\RecordRules;
use Factova\Fiscal\Rules\RuleViolation;
use Factova\Fiscal\Xml\RecordXmlBuilder;

defined( 'ABSPATH' ) || exit;

/**
 * Rules → hash → XML, always on the same immutable object. This is what the transactional issuer
 * (L2) will call inside the transaction. Sealed in the container.
 *
 * @since 0.1.0
 */
final class RecordFactory {

	/**
	 * Constructor.
	 *
	 * @param RecordRules      $rules Rules.
	 * @param HashCalculator   $hash  Hash calculator.
	 * @param RecordXmlBuilder $xml   XML builder.
	 */
	public function __construct(
		private readonly RecordRules $rules,
		private readonly HashCalculator $hash,
		private readonly RecordXmlBuilder $xml
	) {
	}

	/**
	 * Generates an alta.
	 *
	 * @param AltaRecord         $record Record.
	 * @param \DateTimeImmutable $now    Current moment.
	 * @throws RecordRejectedException When a rule is broken.
	 */
	public function alta( AltaRecord $record, \DateTimeImmutable $now ): GeneratedRecord {
		$this->assert_valid( $this->rules->validate_alta( $record, $now ) );
		$hash = $this->hash->alta( $record );
		return new GeneratedRecord( 'alta', $hash->input, $hash->hash, $this->xml->alta( $record, $hash ), $this->xml->xsd_version() );
	}

	/**
	 * Generates an anulación.
	 *
	 * @param AnulacionRecord    $record Record.
	 * @param \DateTimeImmutable $now    Current moment.
	 * @throws RecordRejectedException When a rule is broken.
	 */
	public function anulacion( AnulacionRecord $record, \DateTimeImmutable $now ): GeneratedRecord {
		$this->assert_valid( $this->rules->validate_anulacion( $record, $now ) );
		$hash = $this->hash->anulacion( $record );
		return new GeneratedRecord( 'anulacion', $hash->input, $hash->hash, $this->xml->anulacion( $record, $hash ), $this->xml->xsd_version() );
	}

	/**
	 * Throws when there are violations.
	 *
	 * @param RuleViolation[] $violations Violations.
	 * @throws RecordRejectedException When not empty.
	 */
	private function assert_valid( array $violations ): void {
		if ( $violations ) {
			throw new RecordRejectedException( $violations ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Technical message of the pure-PHP core (no WordPress there), escaped where it is shown.
		}
	}
}
