<?php
/**
 * Which certificate sends the records of an issuer.
 *
 * @package Factova
 */

declare( strict_types=1 );

namespace Factova\Credentials;

defined( 'ABSPATH' ) || exit;

/**
 * Open input service (ARCHITECTURE § 1.4): an extension can register one certificate per NIF or a
 * gestoría certificate.
 *
 * @since 0.2.0
 */
interface CredentialProviderInterface {

	/**
	 * Credential for an issuer, or null when there is none.
	 *
	 * @param int $issuer_id Issuer.
	 * @throws CredentialUnavailableException When one exists but cannot be used.
	 */
	public function for_issuer( int $issuer_id ): ?Credential;
}
