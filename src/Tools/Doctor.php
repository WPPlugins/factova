<?php
/**
 * Read-only diagnosis (Tools and `wp factova doctor`).
 *
 * @package Factova
 */

declare( strict_types=1 );

namespace Factova\Tools;

use Factova\Core\Settings;
use Factova\Integrity\CloneGuard;
use Factova\Legal\Declaration;
use Factova\Persistence\Connection;
use Factova\Persistence\Installer;
use Factova\Persistence\Schema;
use Factova\Setup\SetupService;
use Factova\Transport\CurlCertInjector;

defined( 'ABSPATH' ) || exit;

/**
 * Lists what support would ask first. Never shows keys, certificates or customer data.
 *
 * @since 0.5.0
 */
final class Doctor {

	/**
	 * Constructor.
	 *
	 * @param Connection $db Connection.
	 */
	public function __construct( private Connection $db ) {
	}

	/**
	 * Report.
	 *
	 * @return list<array{label: string, value: string, ok: bool}>
	 */
	public function report(): array {
		$p       = $this->db->prefix();
		$tables  = 0;
		$engines = array();
		foreach ( Schema::table_suffixes() as $suffix ) {
			$engine = $this->db->value( 'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s', array( $p . $suffix ) );
			if ( null !== $engine ) {
				++$tables;
				$engines[ strtolower( $engine ) ] = true;
			}
		}
		$triggers = (int) $this->db->value( 'SELECT COUNT(*) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = DATABASE() AND EVENT_OBJECT_TABLE LIKE %s', array( $p . 'factova_%' ) );
		$items    = array(
			array( __( 'Plugin version', 'factova' ), FACTOVA_VERSION, true ),
			array( __( 'Database version', 'factova' ), (string) get_option( 'factova_db_version', '' ), FACTOVA_DB_VERSION === (string) get_option( 'factova_db_version', '' ) ),
			array( __( 'Tables (InnoDB)', 'factova' ), sprintf( '%d / %d', $tables, count( Schema::table_suffixes() ) ), count( Schema::table_suffixes() ) === $tables && array( 'innodb' => true ) === $engines ),
			array( __( 'Protection triggers', 'factova' ), (string) $triggers, true ),
			array( __( 'Installation number', 'factova' ), Installer::installation_number(), '' !== Installer::installation_number() ),
			array( __( 'Environment', 'factova' ), \Factova\Admin\Display::environment( (string) Settings::get( 'environment' ) ), true ),
			array( __( 'Setup completed', 'factova' ), SetupService::completed() ? __( 'Yes', 'factova' ) : __( 'No', 'factova' ), SetupService::completed() ),
			array( __( 'Producer data of this version', 'factova' ), Declaration::producer_ready() ? __( 'Yes', 'factova' ) : __( 'Pending', 'factova' ), Declaration::producer_ready() ),
			// AUDITORIA AA-1: a draft declaration does not stop issuing; shown apart and as information.
			array( __( 'Responsible declaration of this version', 'factova' ), Declaration::from_resources()->signed() ? __( 'Signed', 'factova' ) : __( 'Draft (not signed yet; invoices are issued and sent as usual)', 'factova' ), true ),
			array( __( 'Possible copy of the shop', 'factova' ), null === CloneGuard::flag() ? __( 'No', 'factova' ) : __( 'Yes', 'factova' ), null === CloneGuard::flag() ),
			array( __( 'Certificate in memory (cURL blobs)', 'factova' ), CurlCertInjector::blobs_supported() ? __( 'Yes', 'factova' ) : __( 'No (temporary file)', 'factova' ), true ),
			array( 'PHP', PHP_VERSION, version_compare( PHP_VERSION, '8.2', '>=' ) ),
			array( 'WooCommerce', defined( 'WC_VERSION' ) ? (string) WC_VERSION : '', defined( 'WC_VERSION' ) ),
			array( __( 'Time zone', 'factova' ), wp_timezone_string(), str_contains( wp_timezone_string(), '/' ) ),
			array( __( 'Encryption key source', 'factova' ), \Factova\Credentials\KeyProvider::has_secret() ? 'FACTOVA_SECRET' : 'AUTH_KEY + SECURE_AUTH_SALT', true ),
		);
		return array_map(
			static fn( array $i ): array => array(
				'label' => (string) $i[0],
				'value' => (string) $i[1],
				'ok'    => (bool) $i[2],
			),
			$items
		);
	}
}
