<?php
/**
 * Uninstall.
 *
 * Fiscal data is NEVER deleted (ARCHITECTURE § 2.9; art. 201 bis.1.d LGT and art. 19 RD 1619/2012):
 * invoices, breakdowns, records, submissions, responses, events, chains, series, issuers, queue,
 * dispatch state, PDFs, the tax mapping and the settings stay. The installation identity is marked
 * as uninstalled: a reinstall is a new billing system with a new NumeroInstalacion and a new chain
 * (AEAT FAQ § 4), while the old records keep theirs. The encrypted certificate is deleted.
 *
 * @package Factova
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

/**
 * Removes non-fiscal leftovers of the current site.
 */
function factova_uninstall_site(): void {
	global $wpdb;

	if ( function_exists( 'as_unschedule_all_actions' ) ) {
		as_unschedule_all_actions( '', array(), 'factova' );
	}

	// Transients of the plugin and release locks left by a request that died (AUDITORIA-FINAL Q-1).
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One-off cleanup on uninstall.
	$wpdb->query(
		$wpdb->prepare(
			"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s",
			$wpdb->esc_like( '_transient_factova_' ) . '%',
			$wpdb->esc_like( '_transient_timeout_factova_' ) . '%',
			$wpdb->esc_like( 'factova_release_lock_' ) . '%'
		)
	);

	// A reinstall is a new billing system with a new NumeroInstalacion (AEAT FAQ § 4). The fiscal
	// records keep the number they were generated with.
	$factova_installation = get_option( 'factova_installation', false );
	if ( is_array( $factova_installation ) ) {
		$factova_installation['status']             = 'uninstalled';
		$factova_installation['uninstalled_at_gmt'] = gmdate( 'Y-m-d H:i:s' );
		update_option( 'factova_installation', $factova_installation, false );
	}

	// Stored certificates: a credential, not fiscal data (ARCHITECTURE § 2.9).
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- One-off cleanup of our own table on uninstall.
	$wpdb->query( "DELETE FROM {$wpdb->prefix}factova_credentials" );

	// Operational state that is not fiscal data: pending alert emails and temporary export files
	// (they contain customer data and are deleted after one hour anyway).
	delete_option( 'factova_alerts' );
	// Mark of the switch to production (AUDITORIA-FINAL U-1): only the full uninstall removes it. The
	// production chains and invoices stay, so a reinstall still cannot go back to test.
	delete_option( 'factova_production_since' );
	$factova_suffix  = get_option( 'factova_private_dir', '' );
	$factova_uploads = wp_upload_dir( null, false );
	$factova_exports = trailingslashit( (string) $factova_uploads['basedir'] ) . 'factova-private/' . ( is_string( $factova_suffix ) ? $factova_suffix : '' ) . '/exports';
	if ( is_string( $factova_suffix ) && '' !== $factova_suffix && is_dir( $factova_exports ) ) {
		foreach ( (array) glob( $factova_exports . '/*.zip' ) as $factova_zip ) {
			wp_delete_file( (string) $factova_zip );
		}
	}

	// Capabilities added on activation.
	$factova_caps = array( 'factova_view_invoices', 'factova_issue_invoices', 'factova_manage_settings', 'factova_manage_certificate' );
	foreach ( wp_roles()->role_objects as $factova_role ) {
		foreach ( $factova_caps as $factova_cap ) {
			$factova_role->remove_cap( $factova_cap );
		}
	}
}

if ( is_multisite() ) {
	foreach ( get_sites(
		array(
			'fields' => 'ids',
			'number' => 0,
		)
	) as $factova_site_id ) {
		switch_to_blog( (int) $factova_site_id );
		factova_uninstall_site();
		restore_current_blog();
	}
} else {
	factova_uninstall_site();
}

// Dismissed notices (user meta), network-wide table.
delete_metadata( 'user', 0, 'factova_dismissed_notices', '', true );
delete_metadata( 'user', 0, 'factova_welcome_dismissed', '', true );
delete_metadata( 'user', 0, 'factova_dismissed_tips', '', true );
