<?php
/**
 * Other active plugins that issue invoices.
 *
 * @package Factova
 */

declare( strict_types=1 );

namespace Factova\Compat;

defined( 'ABSPATH' ) || exit;

/**
 * DECISIONES «Otros plugins de facturas»: two systems issuing invoices for the same orders produce
 * duplicate numbering and invoices outside VERI*FACTU. Factova detects the best-known ones (by
 * plugin folder, constant or class) and warns in the setup, the Overview and the orders screens.
 * It never blocks or deactivates anything: the merchant turns off the invoices of the other plugin
 * (its packing slips can stay). Read-only, no external calls.
 *
 * @since 0.2.0
 */
final class InvoicePlugins {

	/**
	 * Known plugins: id => name, folders, constants, classes.
	 *
	 * @return array<string, array{name: string, slugs?: list<string>, constants?: list<string>, classes?: list<string>}>
	 */
	public static function known(): array {
		$known = array(
			'wpo-wcpdf'   => array(
				'name'    => 'PDF Invoices & Packing Slips for WooCommerce (WP Overnight)',
				'slugs'   => array( 'woocommerce-pdf-invoices-packing-slips' ),
				'classes' => array( 'WPO_WCPDF' ),
			),
			'webtoffee'   => array(
				'name'    => 'WooCommerce PDF Invoices, Packing Slips and Credit Notes (WebToffee)',
				'slugs'   => array( 'print-invoices-packing-slip-labels-for-woocommerce', 'wt-woocommerce-invoice-addon' ),
				'classes' => array( 'Wf_Woocommerce_Packing_List' ),
			),
			'germanized'  => array(
				'name'    => 'Germanized for WooCommerce',
				'slugs'   => array( 'woocommerce-germanized', 'woocommerce-germanized-pro' ),
				'classes' => array( 'WooCommerce_Germanized' ),
			),
			'yith-pdf'    => array(
				'name'      => 'YITH WooCommerce PDF Invoices & Packing Slips',
				'slugs'     => array( 'yith-woocommerce-pdf-invoice', 'yith-woocommerce-pdf-invoice-premium' ),
				'constants' => array( 'YITH_YWPI_VERSION' ),
			),
			'encadena'    => array(
				'name'  => 'encadena-sif',
				'slugs' => array( 'encadena-sif' ),
			),
			'ddverifactu' => array(
				'name'  => 'ddverifactu',
				'slugs' => array( 'ddverifactu' ),
			),
			'freefactu'   => array(
				'name'  => 'freefactu',
				'slugs' => array( 'freefactu' ),
			),
			'vfwoo'       => array(
				'name'  => 'vfwoo-invoices',
				'slugs' => array( 'vfwoo-invoices' ),
			),
		);
		/**
		 * Filters the invoice plugins Factova warns about. Add an entry with a name and any of
		 * `slugs` (plugin folders), `constants` or `classes`.
		 *
		 * @since 0.2.0
		 *
		 * @param array<string, array<string, mixed>> $known Known plugins.
		 */
		$filtered = apply_filters( 'factova_invoice_plugins', $known );
		return is_array( $filtered ) ? $filtered : $known;
	}

	/**
	 * The active ones.
	 *
	 * @return list<array{id: string, name: string}>
	 */
	public static function active(): array {
		$folders = self::active_folders();
		$out     = array();
		foreach ( self::known() as $id => $plugin ) {
			if ( ! is_array( $plugin ) ) {
				continue;
			}
			if ( self::matches( $plugin, $folders ) ) {
				$out[] = array(
					'id'   => (string) $id,
					'name' => (string) ( $plugin['name'] ?? $id ),
				);
			}
		}
		// Other VERI*FACTU connectors: any active plugin whose folder says so.
		foreach ( $folders as $folder ) {
			if ( preg_match( '/veri-?factu/i', $folder ) && ! self::listed( $folder ) ) {
				$out[] = array(
					'id'   => $folder,
					'name' => $folder,
				);
			}
		}
		return $out;
	}

	/**
	 * Warning text (setup, Overview, notices).
	 */
	public static function message(): string {
		return __( 'Another invoicing system is active on this site. Two systems invoicing the same orders produce duplicate numbering and invoices outside VERI*FACTU. If it issues invoices for your orders, turn its invoices off (its packing slips can stay) and let Factova issue them. Factova does not block or deactivate anything.', 'factova' );
	}

	/**
	 * Whether a definition matches.
	 *
	 * @param array<string, mixed> $plugin  Definition.
	 * @param string[]             $folders Active plugin folders.
	 */
	private static function matches( array $plugin, array $folders ): bool {
		foreach ( (array) ( $plugin['slugs'] ?? array() ) as $slug ) {
			if ( in_array( (string) $slug, $folders, true ) ) {
				return true;
			}
		}
		foreach ( (array) ( $plugin['constants'] ?? array() ) as $constant ) {
			if ( defined( (string) $constant ) ) {
				return true;
			}
		}
		foreach ( (array) ( $plugin['classes'] ?? array() ) as $class ) {
			if ( class_exists( (string) $class, false ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether a folder is already in a definition.
	 *
	 * @param string $folder Folder.
	 */
	private static function listed( string $folder ): bool {
		foreach ( self::known() as $plugin ) {
			if ( is_array( $plugin ) && in_array( $folder, (array) ( $plugin['slugs'] ?? array() ), true ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Folders of the active plugins (site and network), without Factova itself.
	 *
	 * @return list<string>
	 */
	private static function active_folders(): array {
		$files = (array) get_option( 'active_plugins', array() );
		if ( is_multisite() ) {
			$files = array_merge( $files, array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) ) );
		}
		$out = array();
		foreach ( $files as $file ) {
			$folder = dirname( (string) $file );
			$folder = '.' === $folder ? basename( (string) $file, '.php' ) : $folder;
			if ( ! str_starts_with( $folder, 'factova' ) ) {
				$out[] = $folder;
			}
		}
		return array_values( array_unique( $out ) );
	}
}
