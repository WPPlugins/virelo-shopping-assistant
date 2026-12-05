<?php
/**
 * Additive schema and owned-data lifecycle.
 *
 * @package Virelo
 */

defined( 'ABSPATH' ) || exit;

/**
 * Applies additive migrations and manages only Virelo-owned data.
 */
class Virelo_Installer {

	const DB_VERSION  = '201';
	const SECRET_KEYS = array( 'api_key', 'public_api_key', 'connections' );

	/**
	 * Activate.
	 */
	public static function activate(): void {
		self::maybe_upgrade();
		foreach ( array( 'rate_limits', 'sessions', 'analytics' ) as $job ) {
			if ( ! wp_next_scheduled( 'virelo_cleanup_' . $job ) ) {
				wp_schedule_event( time(), 'hourly', 'virelo_cleanup_' . $job );
			}
		}
	}

	/**
	 * Deactivate.
	 */
	public static function deactivate(): void {
		foreach ( array( 'rate_limits', 'sessions', 'analytics' ) as $job ) {
			wp_clear_scheduled_hook( 'virelo_cleanup_' . $job );
		}
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( '', null, 'virelo' );
		}
		$state = get_option( 'virelo_reindex_state', array() );
		if ( 'running' === ( $state['status'] ?? '' ) ) {
			$state['status'] = 'paused';
			update_option( 'virelo_reindex_state', $state, false );
		}
	}

	/**
	 * Applies each schema upgrade idempotently.
	 */
	public static function maybe_upgrade(): void {
		if ( self::DB_VERSION === (string) get_option( 'virelo_db_version', '' ) ) {
			return;
		}
		self::migrate_secrets(); // Must precede seeding, including interrupted upgrades.
		self::create_tables();
		self::seed_options();
		self::force_options_autoload_no();
		update_option( 'virelo_upgrade_notice', 1, false );
		update_option( 'virelo_db_version', self::DB_VERSION, false );
	}

	/**
	 * Create tables.
	 */
	public static function create_tables(): void {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$collate = $wpdb->get_charset_collate();
		$index   = self::table_name();
		dbDelta(
			"CREATE TABLE {$index} (
			id bigint unsigned NOT NULL AUTO_INCREMENT,
			product_id bigint unsigned NOT NULL,
			variation_id bigint unsigned NOT NULL DEFAULT 0,
			generation varchar(40) NOT NULL DEFAULT 'legacy',
			sku varchar(191) NOT NULL DEFAULT '',
			title text NOT NULL,
			summary_text text NOT NULL,
			price decimal(18,6) NOT NULL DEFAULT 0,
			stock_status varchar(20) NOT NULL DEFAULT 'instock',
			category_names text NULL,
			attributes_json longtext NULL,
			taxonomy_terms_json longtext NULL,
			embedding longblob NULL,
			embedding_space varchar(64) NOT NULL DEFAULT '',
			dimensions int unsigned NOT NULL DEFAULT 0,
			content_hash varchar(64) NOT NULL DEFAULT '',
			last_indexed_at datetime NULL,
			product_url text NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY product_generation (product_id,variation_id,generation),
			KEY generation_cursor (generation,id),
			KEY sku (sku),
			KEY stock_price (stock_status,price)
		) {$collate};"
		);
		// Remove only our old unique index; replacement generations need their own rows.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Idempotent schema migration touches only the fixed Virelo table allowlist.
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW INDEX FROM %i WHERE Key_name = %s', $index, 'product_variation' ) ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.SchemaChange -- Idempotent schema migration touches only the fixed Virelo table allowlist.
			$wpdb->query( $wpdb->prepare( 'ALTER TABLE %i DROP INDEX product_variation', $index ) );
		}
		self::maybe_add_fulltext();
		$sessions = self::sessions_table();
		dbDelta(
			"CREATE TABLE {$sessions} (
			id bigint unsigned NOT NULL AUTO_INCREMENT,
			session_token varchar(64) NOT NULL,
			user_id bigint unsigned NOT NULL DEFAULT 0,
			constraints_json longtext NULL,
			shown_product_ids longtext NULL,
			history_json longtext NULL,
			turn_count int unsigned NOT NULL DEFAULT 0,
			created_at datetime NULL,
			updated_at datetime NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY session_token (session_token),
			KEY user_id (user_id),
			KEY updated_at (updated_at)
		) {$collate};"
		);
		$queries = self::query_log_table();
		dbDelta(
			"CREATE TABLE {$queries} (
			id bigint unsigned NOT NULL AUTO_INCREMENT,
			session_token varchar(64) NULL,
			user_id bigint unsigned NOT NULL DEFAULT 0,
			query_text text NOT NULL,
			query_hash varchar(32) NOT NULL DEFAULT '',
			result_count int unsigned NOT NULL DEFAULT 0,
			result_product_ids longtext NULL,
			matched tinyint(1) NOT NULL DEFAULT 0,
			confidence decimal(6,4) NULL,
			created_at datetime NOT NULL,
			PRIMARY KEY  (id),
			KEY session_token (session_token),
			KEY user_id (user_id),
			KEY created_at (created_at)
		) {$collate};"
		);
		$clicks = self::click_log_table();
		dbDelta(
			"CREATE TABLE {$clicks} (
			id bigint unsigned NOT NULL AUTO_INCREMENT,
			query_id bigint unsigned NULL,
			product_id bigint unsigned NOT NULL,
			session_token varchar(64) NULL,
			created_at datetime NOT NULL,
			PRIMARY KEY  (id),
			KEY session_token (session_token),
			KEY created_at (created_at),
			UNIQUE KEY query_product (query_id,product_id)
		) {$collate};"
		);
		$rates = self::rate_limits_table();
		dbDelta(
			"CREATE TABLE {$rates} (
			rate_key varchar(191) NOT NULL,
			window_start bigint unsigned NOT NULL DEFAULT 0,
			hit_count bigint unsigned NOT NULL DEFAULT 0,
			PRIMARY KEY  (rate_key),
			KEY window_start (window_start)
		) {$collate};"
		);
		$usage = Virelo_DB::table( 'daily' );
		dbDelta(
			"CREATE TABLE {$usage} (
			day date NOT NULL,
			queries bigint unsigned NOT NULL DEFAULT 0,
			matched bigint unsigned NOT NULL DEFAULT 0,
			clicks bigint unsigned NOT NULL DEFAULT 0,
			cart_actions bigint unsigned NOT NULL DEFAULT 0,
			requests bigint unsigned NOT NULL DEFAULT 0,
			tokens bigint unsigned NOT NULL DEFAULT 0,
			errors bigint unsigned NOT NULL DEFAULT 0,
			PRIMARY KEY  (day)
		) {$collate};"
		);
	}

	/**
	 * Maybe add fulltext.
	 */
	public static function maybe_add_fulltext(): void {
		global $wpdb;
		$table = self::table_name();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Idempotent schema migration touches only the fixed Virelo table allowlist.
		if ( ! $wpdb->get_var( $wpdb->prepare( 'SHOW INDEX FROM %i WHERE Key_name = %s', $table, 'summary_ft' ) ) ) {
			$old = $wpdb->suppress_errors();
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Idempotent schema migration touches only the fixed Virelo table allowlist.
			$ok = $wpdb->query( $wpdb->prepare( 'ALTER TABLE %i ADD FULLTEXT summary_ft (summary_text)', $table ) );
			$wpdb->suppress_errors( $old );
			update_option( 'virelo_fulltext', false !== $ok, false );
		} else {
			update_option( 'virelo_fulltext', true, false );
		}
	}

	/**
	 * Persists legacy credentials before removing their old copy.
	 */
	public static function migrate_secrets(): void {
		$saved   = (array) get_option( 'virelo_settings', array() );
		$secrets = (array) get_option( 'virelo_secrets', array() );
		foreach ( array( 'api_key', 'public_api_key' ) as $key ) {
			if ( ! empty( $saved[ $key ] ) && empty( $secrets[ $key ] ) ) {
				$secrets[ $key ] = $saved[ $key ];
			}
		}
		$provider = $saved['provider'] ?? 'openai';
		$base     = $saved['api_base'] ?? Virelo_Providers::default_base( $provider );
		$identity = $provider . ':' . hash( 'sha256', untrailingslashit( $base ) );
		if ( ! empty( $secrets['api_key'] ) && empty( $secrets['connections'][ $identity ] ) ) {
			$secrets['connections'][ $identity ] = $secrets['api_key'];
		}
		if ( ! array_key_exists( 'ai_enabled', $saved ) && ! empty( $secrets['api_key'] ) ) {
			$saved['ai_enabled']         = '1';
			$saved['connection_mode']    = 'provider';
			$saved['embedding_provider'] = $provider;
			$saved['embedding_api_base'] = $base;
		}
		unset( $secrets['api_key'] );
		// Persist credentials before removing their legacy copy.
		update_option( 'virelo_secrets', $secrets, false );
		foreach ( self::SECRET_KEYS as $key ) {
			unset( $saved[ $key ] );
		}
		if ( ! isset( $saved['show_branding'] ) ) {
			$saved['show_branding'] = '0';
		}
		unset( $saved['hide_branding'] );
		update_option( 'virelo_settings', $saved, false );
	}

	/**
	 * Seed options.
	 */
	public static function seed_options(): void {
		update_option( 'virelo_settings', array_merge( self::default_settings(), (array) get_option( 'virelo_settings', array() ) ), false );
		add_option( 'virelo_active_generation', 'legacy', '', false );
	}

	/**
	 * Force options autoload no.
	 */
	public static function force_options_autoload_no(): void {
		global $wpdb;
		foreach ( array( 'virelo_settings', 'virelo_secrets', 'virelo_reindex_state', 'virelo_test_cases', 'virelo_test_results' ) as $name ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Idempotent schema migration touches only the fixed Virelo table allowlist.
			$wpdb->update( $wpdb->options, array( 'autoload' => 'no' ), array( 'option_name' => $name ) );
			wp_cache_delete( $name, 'options' );
		}
		wp_cache_delete( 'alloptions', 'options' );
	}

	/**
	 * Default settings.
	 *
	 * @return array Service result.
	 */
	public static function default_settings(): array {
		return array(
			'widget_enabled'         => '0',
			'show_floating'          => '1',
			'show_branding'          => '0',
			'connection_mode'        => 'local',
			'ai_enabled'             => '0',
			'provider'               => 'openai',
			'api_base'               => 'https://api.openai.com/v1',
			'chat_model'             => '',
			'core_provider'          => '',
			'embedding_mode'         => 'local',
			'embedding_provider'     => 'openai',
			'embedding_api_base'     => 'https://api.openai.com/v1',
			'embedding_model'        => '',
			'widget_title'           => '',
			'accent_color'           => '#086b60',
			'contact_url'            => '',
			'placement_mode'         => 'both',
			'auto_search_location'   => 'none',
			'voice_enabled'          => '0',
			'starter_questions'      => array(),
			'knowledge_pages'        => array(),
			'faqs'                   => array(),
			'index_mode'             => 'variation',
			'excluded_products'      => array(),
			'top_n'                  => 12,
			'similarity_threshold'   => 0.3,
			'prefilter_limit'        => 300,
			'synonyms'               => '',
			'rate_limit_anon'        => 12,
			'rate_limit_user'        => 30,
			'rate_limit_site'        => 120,
			'daily_requests'         => 500,
			'daily_tokens'           => 500000,
			'concurrency'            => 3,
			'conversation_analytics' => '0',
			'analytics_retention'    => 30,
			'history_enabled'        => '1',
			'retain_on_uninstall'    => '0',
			'webhook_enabled'        => '0',
			'webhook_url'            => '',
			'public_api_enabled'     => '0',
			'structured_output'      => '1',
		);
	}

	/**
	 * Is blocked url.
	 *
	 * @param string $url Url.
	 *
	 * @return bool Service result.
	 */
	public static function is_blocked_url( string $url ): bool {
		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) || 'https' !== ( $parts['scheme'] ?? '' ) || empty( $parts['host'] ) || isset( $parts['user'] ) || isset( $parts['pass'] ) || isset( $parts['query'] ) || isset( $parts['fragment'] ) ) {
			return true;
		}
		$host = strtolower( trim( $parts['host'], '[]' ) );
		if ( 'localhost' === $host || str_ends_with( $host, '.local' ) || str_ends_with( $host, '.internal' ) || ( isset( $parts['port'] ) && 443 !== $parts['port'] ) ) {
			return true;
		}
		$addresses = filter_var( $host, FILTER_VALIDATE_IP ) ? array( $host ) : ( gethostbynamel( $host ) ?: array() );
		foreach ( $addresses as $ip ) {
			if ( ! filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE ) ) {
				return true;
			}
		}
		return false; // wp_safe_remote_post also validates resolution at dispatch.
	}

	/**
	 * Table name.
	 *
	 * @return string Service result.
	 */
	public static function table_name(): string {
		return Virelo_DB::table( 'product_index' );
	}
	/**
	 * Sessions table.
	 *
	 * @return string Service result.
	 */
	public static function sessions_table(): string {
		return Virelo_DB::table( 'sessions' );
	}
	/**
	 * Query log table.
	 *
	 * @return string Service result.
	 */
	public static function query_log_table(): string {
		return Virelo_DB::table( 'query_log' );
	}
	/**
	 * Click log table.
	 *
	 * @return string Service result.
	 */
	public static function click_log_table(): string {
		return Virelo_DB::table( 'click_log' );
	}
	/**
	 * Rate limits table.
	 *
	 * @return string Service result.
	 */
	public static function rate_limits_table(): string {
		return Virelo_DB::table( 'rate_limits' );
	}
}
