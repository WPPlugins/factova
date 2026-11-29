<?php
/**
 * Schema migrations and storage-engine verification.
 *
 * @package Factova
 */

declare( strict_types=1 );

namespace Factova\Persistence;

defined( 'ABSPATH' ) || exit;

/**
 * Creates or upgrades the tables with dbDelta() and verifies in information_schema that all twelve
 * exist and use InnoDB. If they do not, the schema error is stored and Requirements blocks the
 * issuing engine (ARCHITECTURE § 2.1).
 *
 * The dbDelta() function runs the CREATE TABLE statement verbatim for tables that do not exist, so the explicit
 * ENGINE=InnoDB is honoured. For existing tables it only adds or changes columns and indexes and
 * never changes the engine; that is why the engine is verified after every migration instead of
 * being assumed.
 *
 * @since 0.1.0
 */
final class Migrations {

	/**
	 * Option with the schema version (autoloaded: read on every request).
	 */
	public const VERSION_OPTION = 'factova_db_version';

	/**
	 * Option that exists only while the schema is unusable (autoloaded so its absence costs nothing).
	 */
	public const ERROR_OPTION = 'factova_schema_error';

	/**
	 * Whether the stored schema version differs from the code.
	 */
	public static function needs_migration(): bool {
		return (string) get_option( self::VERSION_OPTION, '' ) !== FACTOVA_DB_VERSION;
	}

	/**
	 * Current schema error ('' when the schema is fine).
	 */
	public static function schema_error(): string {
		return (string) get_option( self::ERROR_OPTION, '' );
	}

	/**
	 * Creates or upgrades the tables and verifies them.
	 *
	 * @return bool Whether the twelve tables exist and are InnoDB.
	 */
	public static function migrate(): bool {
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		dbDelta( array_values( Schema::create_statements() ) );
		self::drop_obsolete_indexes();
		self::migrate_issuer_addresses();
		self::drop_credentials_of_retired_issuers();
		self::drop_obsolete_settings();

		$problems = self::engine_problems();
		if ( $problems ) {
			update_option( self::ERROR_OPTION, implode( '; ', $problems ), true );
			return false;
		}

		delete_option( self::ERROR_OPTION );
		update_option( self::VERSION_OPTION, FACTOVA_DB_VERSION, true );
		return true;
	}

	/**
	 * Schema 2: the chain head is unique per issuer, environment and installation number. dbDelta()
	 * adds indexes but never drops them, so the old (issuer_id, environment) one is removed here.
	 */
	private static function drop_obsolete_indexes(): void {
		global $wpdb;
		$table  = Schema::table( 'factova_chains' );
		$exists = $wpdb->get_var( $wpdb->prepare( "SHOW INDEX FROM {$table} WHERE Key_name = %s", 'issuer_env' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Schema metadata of our own table.
		if ( null !== $exists ) {
			$wpdb->query( "ALTER TABLE {$table} DROP INDEX issuer_env" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- One-off schema migration of a mutable table.
		}
	}

	/**
	 * Schema 3 (0.2.8): the postal address of the issuers is the JSON by fields that the PDF prints.
	 * Free text saved by the wizard of 0.2.7 or earlier (it never reached the PDF) goes to `line1`, for
	 * the merchant to complete in Settings > Issuer. Idempotent; `factova_issuers` is configuration.
	 */
	private static function migrate_issuer_addresses(): void {
		global $wpdb;
		$table   = Schema::table( 'factova_issuers' );
		$rows    = $wpdb->get_results( "SELECT id, address FROM {$table} WHERE address IS NOT NULL AND address <> ''", ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- One-off migration of our own configuration table.
		$issuers = new IssuerRepository( new WpdbConnection( $wpdb ) );
		foreach ( (array) $rows as $row ) {
			if ( \Factova\Setup\IssuerAddress::is_legacy( (string) $row['address'] ) ) {
				$issuers->set_address( (int) $row['id'], \Factova\Setup\IssuerAddress::encode( \Factova\Setup\IssuerAddress::decode( (string) $row['address'] ) ) );
			}
		}
	}

	/**
	 * Schema 4 (0.2.8, PRUEBAS-PREPORTAL «copias heredadas»): encrypted certificates of issuers
	 * retired before 0.2.8 (which did not delete them) are deleted, unless the chains of that issuer
	 * still have records waiting to be sent. Shared certificates (issuer_id NULL) are not touched.
	 * Idempotent; `factova_credentials` is not fiscal data.
	 */
	private static function drop_credentials_of_retired_issuers(): void {
		global $wpdb;
		$db   = new WpdbConnection( $wpdb );
		$p    = $db->prefix();
		$ids  = $db->rows(
			"SELECT i.id FROM {$p}factova_issuers i WHERE i.status = %s AND NOT EXISTS (
				SELECT 1 FROM {$p}factova_queue q INNER JOIN {$p}factova_chains c ON c.id = q.chain_id
				WHERE c.issuer_id = i.id AND q.status IN (%s, %s)
			)",
			array( 'retired', QueueRepository::PENDING, QueueRepository::IN_FLIGHT )
		);
		$repo = new CredentialRepository( $db );
		foreach ( $ids as $row ) {
			$repo->delete_for_issuer( (int) $row['id'] );
		}
	}

	/**
	 * Schema 4 (0.2.8, decision of Alvaro): the tax ID is always required above the limit of the
	 * simplified invoice, so the setting `require_tax_id_over_limit` is removed (a stored `false`
	 * becomes the rule, without asking). Idempotent.
	 */
	private static function drop_obsolete_settings(): void {
		$settings = get_option( \Factova\Core\Settings::OPTION, false );
		if ( is_array( $settings ) && array_key_exists( 'require_tax_id_over_limit', $settings ) ) {
			unset( $settings['require_tax_id_over_limit'] );
			update_option( \Factova\Core\Settings::OPTION, $settings, false );
		}
	}

	/**
	 * Tables that are missing or not InnoDB.
	 *
	 * @return string[] One "table: problem" entry per table.
	 */
	public static function engine_problems(): array {
		$engines  = self::table_engines();
		$problems = array();
		foreach ( Schema::table_suffixes() as $suffix ) {
			$table = Schema::table( $suffix );
			if ( ! isset( $engines[ $table ] ) ) {
				$problems[] = $table . ': missing';
			} elseif ( 'innodb' !== strtolower( $engines[ $table ] ) ) {
				$problems[] = $table . ': ' . $engines[ $table ];
			}
		}
		return $problems;
	}

	/**
	 * Storage engine of each Factova table, from information_schema.
	 *
	 * @return array<string, string> Table name => engine.
	 */
	public static function table_engines(): array {
		global $wpdb;

		$like = $wpdb->esc_like( $wpdb->prefix . 'factova_' ) . '%';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Schema metadata, read once per migration.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT TABLE_NAME AS table_name, ENGINE AS engine FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME LIKE %s',
				$like
			),
			ARRAY_A
		);

		$engines = array();
		foreach ( (array) $rows as $row ) {
			$engines[ (string) $row['table_name'] ] = (string) ( $row['engine'] ?? '' );
		}
		return $engines;
	}
}
