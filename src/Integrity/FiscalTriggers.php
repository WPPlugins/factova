<?php
/**
 * Optional database triggers that refuse UPDATE and DELETE on the fiscal tables.
 *
 * @package Factova
 */

declare( strict_types=1 );

namespace Factova\Integrity;

use Factova\Persistence\Connection;
use Factova\Persistence\DbException;
use Factova\Persistence\Schema;

defined( 'ABSPATH' ) || exit;

/**
 * Extra defence (ARCHITECTURE § 2.2.3): BEFORE UPDATE / BEFORE DELETE triggers that SIGNAL on the
 * six fiscal tables, when the MySQL user may create triggers. Shared hosting often cannot; then
 * protection relies on detection (ChainVerifier). Never presented as a guarantee.
 *
 * @since 0.2.0
 */
final class FiscalTriggers {

	/**
	 * Constructor.
	 *
	 * @param Connection $db Connection.
	 */
	public function __construct( private Connection $db ) {
	}

	/**
	 * Creates the missing triggers.
	 *
	 * @return array{installed: int, error: string} Triggers present after the call and the first error.
	 */
	public function install(): array {
		$p         = $this->db->prefix();
		$installed = 0;
		$error     = '';
		foreach ( Schema::FISCAL_TABLES as $suffix ) {
			foreach ( array(
				'UPDATE' => 'nu',
				'DELETE' => 'nd',
			) as $event => $short ) {
				$name = $p . $suffix . '_' . $short;
				if ( $this->exists( $name ) ) {
					++$installed;
					continue;
				}
				try {
					$this->db->execute(
						"CREATE TRIGGER `{$name}` BEFORE {$event} ON `{$p}{$suffix}` FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Factova: fiscal tables are insert-only'"
					);
					++$installed;
				} catch ( DbException $e ) {
					$error = '' === $error ? $e->getMessage() : $error;
				}
			}
		}
		return array(
			'installed' => $installed,
			'error'     => $error,
		);
	}

	/**
	 * Number of Factova triggers present.
	 */
	public function count(): int {
		return (int) $this->db->value(
			'SELECT COUNT(*) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = DATABASE() AND TRIGGER_NAME LIKE %s',
			array( str_replace( '_', '\\_', $this->db->prefix() . 'factova' ) . '%' )
		);
	}

	/**
	 * Whether a trigger exists.
	 *
	 * @param string $name Trigger.
	 */
	private function exists( string $name ): bool {
		return null !== $this->db->value( 'SELECT TRIGGER_NAME FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = DATABASE() AND TRIGGER_NAME = %s', array( $name ) );
	}
}
