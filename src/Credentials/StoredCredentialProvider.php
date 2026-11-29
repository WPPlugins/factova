<?php
/**
 * Lite credential provider.
 *
 * @package Factova
 */

declare( strict_types=1 );

namespace Factova\Credentials;

use Factova\Persistence\Connection;
use Factova\Persistence\CredentialRepository;

defined( 'ABSPATH' ) || exit;

/**
 * One certificate (own or of a representative), from the vault.
 *
 * @since 0.2.0
 */
final class StoredCredentialProvider implements CredentialProviderInterface {

	/**
	 * Constructor.
	 *
	 * @param Connection      $db    Connection.
	 * @param CredentialVault $vault Vault.
	 */
	public function __construct( private Connection $db, private CredentialVault $vault ) {
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param int $issuer_id Issuer.
	 */
	public function for_issuer( int $issuer_id ): ?Credential {
		$row = ( new CredentialRepository( $this->db ) )->latest_for( $issuer_id );
		return null === $row ? null : $this->vault->decrypt_row( $row );
	}
}
