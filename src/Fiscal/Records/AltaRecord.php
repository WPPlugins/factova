<?php
/**
 * Billing record of type alta (RegistroAlta).
 *
 * @package Factova
 */

declare( strict_types=1 );

namespace Factova\Fiscal\Records;

use Factova\Fiscal\Codes\InvoiceType;
use Factova\Fiscal\Codes\PreviousRejection;
use Factova\Fiscal\Codes\RectificationType;
use Factova\Fiscal\FiscalException;
use Factova\Fiscal\Format;
use Factova\Fiscal\Money;

defined( 'ABSPATH' ) || exit;

/**
 * Everything needed to generate one `RegistroAlta` (XSD `RegistroFacturacionAltaType`) [V]:
 * the hash calculator and the XML builder read the same object.
 *
 * Immutable. Field-level schema limits are enforced here; rules that relate several fields
 * (AEAT validations document) are in Rules\RecordRules.
 *
 * @since 0.1.0
 */
final class AltaRecord {

	/**
	 * DescripcionOperacion, sanitised (max. 500).
	 *
	 * @var string
	 */
	public readonly string $description;

	/**
	 * NombreRazonEmisor, sanitised (max. 120).
	 *
	 * @var string
	 */
	public readonly string $issuer_name;

	/**
	 * RefExterna, sanitised (max. 60) or null.
	 *
	 * @var string|null
	 */
	public readonly ?string $external_ref;

	/**
	 * Constructor.
	 *
	 * @param InvoiceId               $id                    IDFactura.
	 * @param string                  $issuer_name           NombreRazonEmisor.
	 * @param InvoiceType             $type                  TipoFactura.
	 * @param string                  $description           DescripcionOperacion (mandatory).
	 * @param BreakdownLine[]         $breakdown             Desglose (1-12 lines).
	 * @param Money                   $quota_total           CuotaTotal.
	 * @param Money                   $amount_total          ImporteTotal.
	 * @param ChainLink               $chain                 Encadenamiento.
	 * @param SoftwareIdentity        $software              SistemaInformatico.
	 * @param \DateTimeImmutable      $generated_at          FechaHoraHusoGenRegistro (issuer time zone).
	 * @param Party[]                 $recipients            Destinatarios (0-1000).
	 * @param string|null             $external_ref          RefExterna.
	 * @param bool                    $correction            Subsanacion = S.
	 * @param PreviousRejection|null  $previous_rejection    RechazoPrevio (null: not written).
	 * @param RectificationType|null  $rectification_type    TipoRectificativa.
	 * @param InvoiceId[]             $rectified             FacturasRectificadas.
	 * @param InvoiceId[]             $substituted           FacturasSustituidas.
	 * @param RectifiedAmounts|null   $rectified_amounts     ImporteRectificacion.
	 * @param \DateTimeImmutable|null $operation_date       FechaOperacion (only when it differs from the issue date).
	 * @param bool                    $simplified_art_7273   FacturaSimplificadaArt7273 = S.
	 * @param bool                    $no_recipient_art_61d  FacturaSinIdentifDestinatarioArt61d = S.
	 * @param bool                    $coupon                Cupon = S.
	 * @throws FiscalException When a list exceeds the schema cardinality or the description is empty.
	 */
	public function __construct(
		public readonly InvoiceId $id,
		string $issuer_name,
		public readonly InvoiceType $type,
		string $description,
		public readonly array $breakdown,
		public readonly Money $quota_total,
		public readonly Money $amount_total,
		public readonly ChainLink $chain,
		public readonly SoftwareIdentity $software,
		public readonly \DateTimeImmutable $generated_at,
		public readonly array $recipients = array(),
		?string $external_ref = null,
		public readonly bool $correction = false,
		public readonly ?PreviousRejection $previous_rejection = null,
		public readonly ?RectificationType $rectification_type = null,
		public readonly array $rectified = array(),
		public readonly array $substituted = array(),
		public readonly ?RectifiedAmounts $rectified_amounts = null,
		public readonly ?\DateTimeImmutable $operation_date = null,
		public readonly bool $simplified_art_7273 = false,
		public readonly bool $no_recipient_art_61d = false,
		public readonly bool $coupon = false
	) {
		$this->issuer_name  = Format::text( $issuer_name, 120 );
		$this->description  = Format::text( $description, 500 );
		$this->external_ref = null === $external_ref ? null : Format::text( $external_ref, 60 );

		if ( '' === $this->issuer_name ) {
			throw new FiscalException( 'issuer_name', 'NombreRazonEmisor cannot be empty.' );
		}
		if ( '' === $this->description ) {
			throw new FiscalException( 'description', 'DescripcionOperacion cannot be empty.' );
		}
		self::assert_list( $breakdown, BreakdownLine::class, 1, 12, 'breakdown' );
		self::assert_list( $recipients, Party::class, 0, 1000, 'recipients' );
		self::assert_list( $rectified, InvoiceId::class, 0, 1000, 'rectified' );
		self::assert_list( $substituted, InvoiceId::class, 0, 1000, 'substituted' );
	}

	/**
	 * Whether `Macrodato` must be S: |ImporteTotal| >= 100,000,000.00 (validations 3.1.3.10) [V].
	 */
	public function is_macrodato(): bool {
		return $this->amount_total->abs()->cents() >= 10000000000;
	}

	/**
	 * Checks a list: type of every item and cardinality.
	 *
	 * @param array<mixed> $items Items.
	 * @param string       $expected Expected class.
	 * @param int          $min   Minimum items.
	 * @param int          $max   Maximum items.
	 * @param string       $field Field name for the error.
	 * @throws FiscalException When the list is invalid.
	 */
	private static function assert_list( array $items, string $expected, int $min, int $max, string $field ): void {
		if ( ! array_is_list( $items ) || count( $items ) < $min || count( $items ) > $max ) {
			throw new FiscalException( $field . '_count', sprintf( 'The %s list must have between %d and %d items.', $field, $min, $max ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Technical message of the pure-PHP core (no WordPress there), escaped where it is shown.
		}
		foreach ( $items as $item ) {
			if ( ! $item instanceof $expected ) {
				throw new FiscalException( $field . '_type', sprintf( 'Every %s item must be a %s.', $field, $expected ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Technical message of the pure-PHP core (no WordPress there), escaped where it is shown.
			}
		}
	}
}
