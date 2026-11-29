<?php
/**
 * Plugin capabilities.
 *
 * @package Factova
 */

declare( strict_types=1 );

namespace Factova\Admin;

defined( 'ABSPATH' ) || exit;

/**
 * Capability map (ARCHITECTURE § 7.1). The certificate capability is only for administrators
 * (separation of duties, art. 8.4 RRSIF as a principle).
 *
 * @since 0.1.0
 */
final class Capabilities {

	public const VIEW_INVOICES      = 'factova_view_invoices';
	public const ISSUE_INVOICES     = 'factova_issue_invoices';
	public const MANAGE_SETTINGS    = 'factova_manage_settings';
	public const MANAGE_CERTIFICATE = 'factova_manage_certificate';

	/**
	 * Capability => roles that receive it on activation.
	 *
	 * @return array<string, string[]>
	 */
	public static function map(): array {
		$map = array(
			self::VIEW_INVOICES      => array( 'administrator', 'shop_manager' ),
			self::ISSUE_INVOICES     => array( 'administrator', 'shop_manager' ),
			self::MANAGE_SETTINGS    => array( 'administrator' ),
			self::MANAGE_CERTIFICATE => array( 'administrator' ),
		);

		/**
		 * Filters which roles receive each Factova capability on activation.
		 *
		 * @since 0.1.0
		 *
		 * @param array<string, string[]> $map Capability => role slugs.
		 */
		$filtered = apply_filters( 'factova_capabilities', $map );

		return is_array( $filtered ) ? $filtered : $map;
	}

	/**
	 * Adds the capabilities to their roles.
	 */
	public static function add(): void {
		foreach ( self::map() as $capability => $roles ) {
			foreach ( (array) $roles as $role_name ) {
				$role = get_role( (string) $role_name );
				if ( $role ) {
					$role->add_cap( (string) $capability );
				}
			}
		}
	}

	/**
	 * Removes the capabilities from every role (uninstall).
	 */
	public static function remove(): void {
		$capabilities = array( self::VIEW_INVOICES, self::ISSUE_INVOICES, self::MANAGE_SETTINGS, self::MANAGE_CERTIFICATE );
		foreach ( wp_roles()->role_objects as $role ) {
			foreach ( $capabilities as $capability ) {
				$role->remove_cap( $capability );
			}
		}
	}
}
