<?php
/**
 * Uninstall cleanup.
 *
 * @package Virelo
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

global $wpdb;

$virelo_plugin_dir = plugin_dir_path( __FILE__ );
require_once $virelo_plugin_dir . 'includes/class-db.php';

$virelo_tables = array_merge(
	Virelo_DB::all_tables(),
	array(
		$wpdb->prefix . 'ai_product_index',
		$wpdb->prefix . 'ai_chat_sessions',
		$wpdb->prefix . 'ai_query_log',
		$wpdb->prefix . 'ai_click_log',
		$wpdb->prefix . 'ai_rate_limits',
		$wpdb->prefix . 'ai_usage_counters',
		$wpdb->prefix . 'virelo_usage_counters',
	)
);

foreach ( array_unique( $virelo_tables ) as $virelo_table ) {
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- uninstall DROP
	$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $virelo_table ) );
}

$virelo_options = array(
	'virelo_settings',
	'virelo_secrets',
	'virelo_usage',
	'virelo_reindex_state',
	'virelo_db_version',
	'virelo_rate_limit_keys',
	'wcai_settings',
	'wcai_secrets',
	'wcai_usage',
	'wcai_reindex_state',
	'wcai_db_version',
	'wcai_rate_limit_keys',
);

foreach ( $virelo_options as $virelo_option ) {
	delete_option( $virelo_option );
}

// Session tokens stored on users for privacy export/erase.
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- uninstall cleanup
$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE meta_key = %s', $wpdb->usermeta, 'virelo_session_token' ) );
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- uninstall cleanup
$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE meta_key = %s', $wpdb->usermeta, 'wcai_session_token' ) );

// Debounce transients.
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- uninstall cleanup
$wpdb->query(
	$wpdb->prepare(
		'DELETE FROM %i WHERE option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s',
		$wpdb->options,
		$wpdb->esc_like( '_transient_virelo_debounce_' ) . '%',
		$wpdb->esc_like( '_transient_timeout_virelo_debounce_' ) . '%',
		$wpdb->esc_like( '_transient_wcai_debounce_' ) . '%',
		$wpdb->esc_like( '_transient_timeout_wcai_debounce_' ) . '%'
	)
);

if ( function_exists( 'as_unschedule_all_actions' ) ) {
	foreach ( array( 'virelo_reindex_batch', 'virelo_reindex_product', 'virelo_remove_product', 'virelo_update_stock', 'wcai_reindex_batch', 'wcai_reindex_product', 'wcai_remove_product', 'wcai_update_stock' ) as $virelo_hook ) {
		as_unschedule_all_actions( $virelo_hook, array(), 'virelo' );
		as_unschedule_all_actions( $virelo_hook, array(), 'wcai' );
	}
}

wp_clear_scheduled_hook( 'virelo_cleanup_rate_limits' );
wp_clear_scheduled_hook( 'virelo_cleanup_sessions' );
wp_clear_scheduled_hook( 'virelo_cleanup_analytics' );
wp_clear_scheduled_hook( 'wcai_cleanup_rate_limits' );
wp_clear_scheduled_hook( 'wcai_cleanup_sessions' );
wp_clear_scheduled_hook( 'wcai_cleanup_analytics' );
