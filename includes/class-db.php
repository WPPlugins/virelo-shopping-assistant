<?php
/**
 * Whitelisted table names and object-cache helpers.
 *
 * @package Virelo
 */

defined( 'ABSPATH' ) || exit;

/**
 * Resolves plugin table names from a fixed suffix map (never from user input).
 */
class Virelo_DB {

	const CACHE_GROUP = 'virelo';

	/**
	 * Suffix keys → unprefixed table names.
	 *
	 * @var array<string, string>
	 */
	const TABLES = array(
		'product_index' => 'virelo_product_index',
		'sessions'      => 'virelo_chat_sessions',
		'query_log'     => 'virelo_query_log',
		'click_log'     => 'virelo_click_log',
		'rate_limits'   => 'virelo_rate_limits',
		'daily'         => 'virelo_daily',
	);

	/**
	 * Full table name for a whitelisted key.
	 *
	 * @param string $key Suffix key from TABLES.
	 * @return string Empty string if unknown.
	 */
	public static function table( string $key ): string {
		if ( ! isset( self::TABLES[ $key ] ) ) {
			return '';
		}
		global $wpdb;
		return $wpdb->prefix . self::TABLES[ $key ];
	}

	/**
	 * All plugin table names (for uninstall / DROP).
	 *
	 * @return string[]
	 */
	public static function all_tables(): array {
		$out = array();
		foreach ( array_keys( self::TABLES ) as $key ) {
			$name = self::table( $key );
			if ( $name ) {
				$out[] = $name;
			}
		}
		return $out;
	}

	/**
	 * Object-cache get.
	 *
	 * @param string $key Cache key.
	 * @return mixed|false
	 */
	public static function cache_get( string $key ) {
		return wp_cache_get( $key, self::CACHE_GROUP );
	}

	/**
	 * Object-cache set.
	 *
	 * @param string $key   Cache key.
	 * @param mixed  $value Value.
	 * @param int    $ttl   Seconds.
	 * @return bool
	 */
	public static function cache_set( string $key, $value, int $ttl = 60 ): bool {
		return wp_cache_set( $key, $value, self::CACHE_GROUP, $ttl );
	}

	/**
	 * Object-cache delete.
	 *
	 * @param string $key Cache key.
	 * @return bool
	 */
	public static function cache_delete( string $key ): bool {
		return wp_cache_delete( $key, self::CACHE_GROUP );
	}
}
