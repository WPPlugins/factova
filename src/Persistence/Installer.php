<?php
/**
 * Activation, deactivation and new-site installation.
 *
 * @package Factova
 */

declare( strict_types=1 );

namespace Factova\Persistence;

use Factova\Admin\Capabilities;
use Factova\Credentials\KeyProvider;
use Factova\Integrity\EventLog;
use Factova\Integrity\FiscalTriggers;
use Factova\Integrity\IntegrityMac;

defined( 'ABSPATH' ) || exit;

/**
 * Installs one site: tables (InnoDB), installation identity and capabilities.
 *
 * No remote calls, no fiscal data and no issuing: issuing only starts after the setup wizard and the
 * explicit consent (criterion 8.1.1).
 *
 * @since 0.1.0
 */
final class Installer {

	/**
	 * Installation identity option (not autoloaded). See ARCHITECTURE § 2.8.
	 */
	public const INSTALLATION_OPTION = 'factova_installation';

	/**
	 * Action Scheduler group of the plugin.
	 */
	public const AS_GROUP = 'factova';

	/**
	 * Activation entry point.
	 *
	 * @param bool $network_wide Whether the plugin is being network-activated.
	 */
	public static function activate( bool $network_wide = false ): void {
		if ( is_multisite() && $network_wide ) {
			$site_ids = get_sites(
				array(
					'fields' => 'ids',
					'number' => 0,
				)
			);
			foreach ( $site_ids as $site_id ) {
				switch_to_blog( (int) $site_id );
				self::install_site();
				restore_current_blog();
			}
			return;
		}
		self::install_site();
	}

	/**
	 * Installs Factova on a site created after a network activation (`wp_initialize_site`).
	 *
	 * @param \WP_Site $site New site.
	 */
	public static function on_initialize_site( \WP_Site $site ): void {
		if ( ! function_exists( 'is_plugin_active_for_network' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		if ( ! is_plugin_active_for_network( FACTOVA_BASENAME ) ) {
			return;
		}
		switch_to_blog( (int) $site->blog_id );
		self::install_site();
		restore_current_blog();
	}

	/**
	 * Installs the current site. Idempotent.
	 */
	public static function install_site(): void {
		Migrations::migrate();
		$renewed = self::ensure_installation_identity();
		Capabilities::add();

		// Events and optional triggers need the integrity key; never block the activation.
		try {
			global $wpdb;
			$db       = new WpdbConnection( $wpdb );
			$log      = new EventLog( $db, new IntegrityMac( KeyProvider::from_wordpress() ) );
			$triggers = ( new FiscalTriggers( $db ) )->install();
			$log->append(
				'activated',
				array(
					'version'             => FACTOVA_VERSION,
					'installation_number' => self::installation_number(),
					'triggers'            => $triggers['installed'],
					'triggers_error'      => $triggers['error'],
				),
				0 === get_current_user_id() ? null : get_current_user_id()
			);
			if ( $renewed ) {
				$identity = get_option( self::INSTALLATION_OPTION, array() );
				$previous = is_array( $identity ) ? (array) ( $identity['previous'] ?? array() ) : array();
				$log->append(
					'installation_renewed',
					array(
						'installation_number' => self::installation_number(),
						'previous'            => array_column( $previous, 'installation_number' ),
					)
				);
			}
		} catch ( \Throwable $e ) {
			unset( $e ); // Logged on the next verification; activation must not fail here.
		}
	}

	/**
	 * Creates the installation identity, or a new one after an uninstall.
	 *
	 * A reinstall is a new billing system and gets a new `NumeroInstalacion` that never repeats
	 * (AEAT developer FAQ § 4; DECISIONES 14-11-2026, discrepancy 7). Deactivating and activating
	 * again is not a reinstall and keeps the number. The previous numbers are kept in `previous`,
	 * and every fiscal record keeps the number it was generated with: nothing fiscal is touched.
	 *
	 * @return bool Whether a new installation number was generated.
	 */
	public static function ensure_installation_identity(): bool {
		$current = get_option( self::INSTALLATION_OPTION, false );
		$now     = gmdate( 'Y-m-d H:i:s' );

		if ( is_array( $current ) && 'uninstalled' !== ( $current['status'] ?? 'active' ) && '' !== (string) ( $current['installation_number'] ?? '' ) ) {
			return false;
		}

		$previous = is_array( $current ) ? (array) ( $current['previous'] ?? array() ) : array();
		if ( is_array( $current ) && '' !== (string) ( $current['installation_number'] ?? '' ) ) {
			$previous[] = array(
				'installation_number' => (string) $current['installation_number'],
				'created_at_gmt'      => (string) ( $current['created_at_gmt'] ?? '' ),
				'uninstalled_at_gmt'  => (string) ( $current['uninstalled_at_gmt'] ?? '' ),
			);
		}

		$identity = array(
			'installation_number' => wp_generate_uuid4(),
			'created_at_gmt'      => $now,
			'status'              => 'active',
			'previous'            => $previous,
		);
		// Same site: the fingerprint and a "production disabled" decision survive a renewal.
		foreach ( array( 'fingerprint', 'production_disabled', 'primary_issuer' ) as $kept ) {
			if ( is_array( $current ) && isset( $current[ $kept ] ) ) {
				$identity[ $kept ] = $current[ $kept ];
			}
		}
		if ( false === $current ) {
			add_option( self::INSTALLATION_OPTION, $identity, '', false );
		} else {
			update_option( self::INSTALLATION_OPTION, $identity, false );
		}
		return true;
	}

	/**
	 * Marks the identity as uninstalled (called from uninstall.php). The next activation is a new
	 * billing system with a new installation number.
	 */
	public static function mark_uninstalled(): void {
		$current = get_option( self::INSTALLATION_OPTION, false );
		if ( ! is_array( $current ) ) {
			return;
		}
		$current['status']             = 'uninstalled';
		$current['uninstalled_at_gmt'] = gmdate( 'Y-m-d H:i:s' );
		update_option( self::INSTALLATION_OPTION, $current, false );
	}

	/**
	 * Installation number of the current site ('' before activation).
	 */
	public static function installation_number(): string {
		$installation = get_option( self::INSTALLATION_OPTION, array() );
		return is_array( $installation ) ? (string) ( $installation['installation_number'] ?? '' ) : '';
	}

	/**
	 * NumeroInstalacion of an obligado (AEAT FAQ § 4, DECISIONES «P0-P2»): every NIF that
	 * invoices on this site has its own installation number and its own chain. The primary obligado
	 * (the first active issuer, remembered the first time) keeps the number the installation already
	 * had; the others get a new UUID.
	 *
	 * AUDITORIA-FINAL F-3: each choice lives in its own option row, created with an atomic
	 * `INSERT IGNORE` and read back from the database, so two workers issuing the first invoice of a
	 * NIF at the same time always get the same number, and the identity option (with the clone mark)
	 * is never rewritten here. The rows are named after the current installation number, so a
	 * renewal (reinstall, copy, restore recovery) renews all of them. Values written by earlier
	 * development builds in `factova_installation` (`primary_issuer`, `by_issuer`) are honoured.
	 *
	 * @param int $issuer_id Issuer id.
	 */
	public static function installation_number_for( int $issuer_id ): string {
		$identity = get_option( self::INSTALLATION_OPTION, array() );
		if ( ! is_array( $identity ) || '' === (string) ( $identity['installation_number'] ?? '' ) ) {
			return '';
		}
		$base   = (string) $identity['installation_number'];
		$suffix = substr( md5( $base ), 0, 12 );

		$primary = (int) ( $identity['primary_issuer'] ?? 0 );
		if ( $primary <= 0 ) {
			global $wpdb;
			$first   = (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$wpdb->prefix}factova_issuers WHERE status = %s ORDER BY id LIMIT 1", 'active' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Once per installation.
			$primary = (int) self::claim( 'factova_installation_primary_' . $suffix, (string) ( $first > 0 ? $first : $issuer_id ) );
		}
		if ( $primary === $issuer_id ) {
			return $base;
		}
		$legacy = (string) ( ( (array) ( $identity['by_issuer'] ?? array() ) )[ $issuer_id ] ?? '' );
		return self::claim( 'factova_installation_issuer_' . $issuer_id . '_' . $suffix, '' !== $legacy ? $legacy : wp_generate_uuid4() );
	}

	/**
	 * Creates an option row only if it does not exist (atomic) and returns the stored value.
	 *
	 * @param string $name  Option name.
	 * @param string $value Value to store if the row is new.
	 */
	private static function claim( string $name, string $value ): string {
		global $wpdb;
		$stored = self::claim_row( new WpdbConnection( $wpdb ), $wpdb->options, $name, $value );
		wp_cache_delete( $name, 'options' );
		wp_cache_delete( 'notoptions', 'options' );
		return $stored;
	}

	/**
	 * `INSERT IGNORE` of a row of an options-like table, then the value that won. add_option() is
	 * not atomic (it checks first and then upserts), so it cannot be used for values that must be
	 * written exactly once.
	 *
	 * @param Connection $db    Connection.
	 * @param string     $table Table with option_name (unique), option_value and autoload.
	 * @param string     $name  Option name.
	 * @param string     $value Value to store if the row is new.
	 */
	public static function claim_row( Connection $db, string $table, string $name, string $value ): string {
		$db->execute( "INSERT IGNORE INTO {$table} (option_name, option_value, autoload) VALUES (%s, %s, 'off')", array( $name, $value ) );
		return (string) $db->value( "SELECT option_value FROM {$table} WHERE option_name = %s", array( $name ) );
	}

	/**
	 * Deactivation: deletes nothing. Only cancels the plugin's scheduled actions; pending sending
	 * actions are created again on reactivation (ARCHITECTURE § 2.9).
	 */
	public static function deactivate(): void {
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( '', array(), self::AS_GROUP );
		}
	}
}
