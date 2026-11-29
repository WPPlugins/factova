<?php
/**
 * Short atomic locks in wp_options.
 *
 * @package Factova
 */

declare( strict_types=1 );

namespace Factova\Persistence;

defined( 'ABSPATH' ) || exit;

/**
 * One row in wp_options inserted with INSERT IGNORE on its unique key, so only one of two
 * simultaneous requests gets it (`add_option()` writes with ON DUPLICATE KEY UPDATE and is not
 * enough). A lock older than two minutes (a request that died) is taken over. Never touches a fiscal
 * table. Used by the release of an order to the main NIF (AUDITORIA-FINAL B-1).
 *
 * @since 0.2.2
 */
final class OptionLock {

	/**
	 * Constructor.
	 *
	 * @param Connection $db Connection.
	 */
	public function __construct( private Connection $db ) {
	}

	/**
	 * Takes a lock.
	 *
	 * @param string $name Lock name (option name).
	 */
	public function acquire( string $name ): bool {
		$table = $this->db->prefix() . 'options';
		for ( $attempt = 0; $attempt < 2; $attempt++ ) {
			if ( 1 === $this->db->execute( "INSERT IGNORE INTO {$table} (option_name, option_value, autoload) VALUES (%s, %s, 'off')", array( $name, (string) time() ) ) ) {
				wp_cache_delete( $name, 'options' );
				wp_cache_delete( 'notoptions', 'options' );
				return true;
			}
			$this->db->execute( "DELETE FROM {$table} WHERE option_name = %s AND CAST(option_value AS UNSIGNED) < %d", array( $name, time() - 120 ) );
		}
		return false;
	}

	/**
	 * Releases a lock.
	 *
	 * @param string $name Lock name.
	 */
	public function release( string $name ): void {
		$this->db->execute( "DELETE FROM {$this->db->prefix()}options WHERE option_name = %s", array( $name ) );
		wp_cache_delete( $name, 'options' );
	}
}
