<?php
/**
 * SistemaInformatico of the Lite.
 *
 * @package Factova
 */

declare( strict_types=1 );

namespace Factova\Legal;

use Factova\Fiscal\FiscalException;
use Factova\Fiscal\Records\SoftwareIdentity;
use Factova\Issuing\IssuingException;
use Factova\Issuing\SoftwareIdentityFactory;

defined( 'ABSPATH' ) || exit;

/**
 * Builds the `SistemaInformatico` block from resources/producer.php: "solo VERI*FACTU" = S,
 * "varios obligados" = N (Lite). An extension replaces it through `factova_software_identity` once
 * its declaration exists (L9/P0).
 *
 * @since 0.2.0
 */
final class ProducerSoftwareIdentity implements SoftwareIdentityFactory {

	/**
	 * Constructor.
	 *
	 * @param array<string, string> $producer Contents of resources/producer.php.
	 * @param string                $version  Plugin version.
	 */
	public function __construct( private array $producer, private string $version ) {
	}

	/**
	 * From the bundled file.
	 */
	public static function from_resources(): self {
		$producer = include FACTOVA_PATH . 'resources/producer.php';
		return new self( is_array( $producer ) ? $producer : array(), FACTOVA_VERSION );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param string                         $installation_number Installation.
	 * @param \Factova\Issuing\IssuerProfile $issuer              Obligado (not used: one producer identity).
	 * @throws IssuingException When the producer is not configured.
	 */
	public function for_installation( string $installation_number, \Factova\Issuing\IssuerProfile $issuer ): SoftwareIdentity {
		try {
			return new SoftwareIdentity(
				(string) ( $this->producer['name'] ?? '' ),
				(string) ( $this->producer['nif'] ?? '' ),
				(string) ( $this->producer['system_name'] ?? 'Factova' ),
				(string) ( $this->producer['system_id'] ?? '' ),
				$this->version,
				$installation_number,
				true,
				false,
				false
			);
		} catch ( FiscalException $e ) {
			throw new IssuingException( IssuingException::NOT_CONFIGURED, 'The producer identity (resources/producer.php) is not configured: ' . $e->getMessage(), 0, $e ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Technical message; REST returns only the reason code, and the message is escaped where it is shown (esc_html in OrderScreens, text node in React).
		}
	}
}
