<?php
/**
 * Remove only Virelo-owned data on the current site.
 *
 * @package Virelo
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;
require_once __DIR__ . '/includes/class-db.php';
require_once __DIR__ . '/includes/class-installer.php';
Virelo_Installer::deactivate();
$virelo_settings = (array) get_option( 'virelo_settings', array() );
if ( '1' === ( $virelo_settings['retain_on_uninstall'] ?? '0' ) ) {
	return;
}
global $wpdb;
foreach ( Virelo_DB::all_tables() as $virelo_table ) {
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Explicit uninstall removes only allowlisted Virelo-owned data.
	$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $virelo_table ) );
}
foreach ( array( 'settings', 'secrets', 'usage', 'reindex_state', 'db_version', 'rate_limit_keys', 'active_generation', 'fulltext', 'upgrade_notice', 'test_cases', 'test_results', 'sync_failures' ) as $virelo_option ) {
	delete_option( 'virelo_' . $virelo_option );
}
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Explicit uninstall removes only allowlisted Virelo-owned data.
$wpdb->delete( $wpdb->usermeta, array( 'meta_key' => 'virelo_session_token' ) );
