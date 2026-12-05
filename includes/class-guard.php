<?php
/**
 * Atomic quotas, expiring leases and same-origin request protection.
 *
 * @package Virelo
 */

defined( 'ABSPATH' ) || exit;

/**
 * Enforces request quotas and owner-checked database leases.
 */
class Virelo_Guard {

	/**
	 * Error.
	 *
	 * @param string $code Code.
	 * @param string $message Message.
	 * @param int    $status Status.
	 *
	 * @return WP_Error Service result.
	 */
	public static function error( string $code, string $message, int $status = 429 ): WP_Error {
		return new WP_Error( 'virelo_' . $code, $message, array( 'status' => $status ) );
	}

	/**
	 * Same origin.
	 *
	 * @return bool Service result.
	 */
	public static function same_origin(): bool {
		$origin = isset( $_SERVER['HTTP_ORIGIN'] ) ? esc_url_raw( wp_unslash( $_SERVER['HTTP_ORIGIN'] ) ) : '';
		$fetch  = isset( $_SERVER['HTTP_SEC_FETCH_SITE'] ) ? sanitize_key( wp_unslash( $_SERVER['HTTP_SEC_FETCH_SITE'] ) ) : '';
		$client = isset( $_SERVER['HTTP_X_VIRELO_CLIENT'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_X_VIRELO_CLIENT'] ) ) : '';
		if ( 'storefront' !== $client || in_array( $fetch, array( 'cross-site', 'same-site' ), true ) ) {
			return false;
		}
		if ( '' === $origin ) {
			return 'same-origin' === $fetch;
		}
		$allowed = wp_parse_url( home_url() );
		$actual  = wp_parse_url( $origin );
		return is_array( $actual ) && ( $actual['scheme'] ?? '' ) === ( $allowed['scheme'] ?? '' ) && ( $actual['host'] ?? '' ) === ( $allowed['host'] ?? '' ) && ( $actual['port'] ?? null ) === ( $allowed['port'] ?? null );
	}

	/**
	 * Rate.
	 *
	 * @param string $key Key.
	 * @param int    $limit Limit.
	 * @param int    $seconds Seconds.
	 * @param int    $cost Cost.
	 *
	 * @return bool Service result.
	 */
	public static function rate( string $key, int $limit, int $seconds = 60, int $cost = 1 ): bool {
		global $wpdb;
		$table  = Virelo_Installer::rate_limits_table();
		$window = (int) floor( time() / $seconds ) * $seconds;
		$key    = 'rate:' . hash( 'sha256', $key ) . ':' . $window;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Atomic quotas and owner-checked leases must use current database state.
		$ok = $wpdb->query( $wpdb->prepare( 'INSERT INTO %i (rate_key,window_start,hit_count) VALUES (%s,%d,%d) ON DUPLICATE KEY UPDATE hit_count = hit_count + %d', $table, $key, $window, $cost, $cost ) );
		if ( false === $ok ) {
			return false;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Atomic quotas and owner-checked leases must use current database state.
		$count = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT hit_count FROM %i WHERE rate_key = %s', $table, $key ) );
		return $count <= $limit;
	}

	/**
	 * Visitor limit.
	 *
	 * @param string $bucket Bucket.
	 * @param string $session Session.
	 *
	 * @return mixed Service result.
	 */
	public static function visitor_limit( string $bucket, string $session = '' ) {
		$ip       = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : 'unknown';
		$identity = hash_hmac( 'sha256', $ip, wp_salt( 'nonce' ) );
		$limit    = (int) Virelo_Settings::get( is_user_logged_in() ? 'rate_limit_user' : 'rate_limit_anon', 12 );
		if ( ! self::rate( $bucket . ':ip:' . $identity, $limit ) || ( $session && ! self::rate( $bucket . ':session:' . $session, $limit ) ) || ! self::rate( $bucket . ':site', (int) Virelo_Settings::get( 'rate_limit_site', 120 ) ) ) {
			return self::error( 'rate_limited', __( 'Please wait a minute before trying again.', 'virelo-shopping-assistant' ) );
		}
		return true;
	}

	/**
	 * Claims a unique row as a lock; release compares the random owner.
	 *
	 * @param string $name Lock identity.
	 * @param int    $ttl Lease duration in seconds.
	 * @return array|null Owned lease or null when occupied.
	 */
	public static function acquire( string $name, int $ttl = 180 ): ?array {
		global $wpdb;
		$key   = 'lock:' . hash( 'sha256', $name );
		$table = Virelo_Installer::rate_limits_table();
		$owner = random_int( 1, PHP_INT_MAX );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Atomic quotas and owner-checked leases must use current database state.
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE rate_key = %s AND window_start < %d', $table, $key, time() ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Atomic quotas and owner-checked leases must use current database state.
		$ok = $wpdb->query( $wpdb->prepare( 'INSERT IGNORE INTO %i (rate_key,window_start,hit_count) VALUES (%s,%d,%d)', $table, $key, time() + $ttl, $owner ) );
		return 1 === $ok ? array( $key, $owner ) : null;
	}

	/**
	 * Release.
	 *
	 * @param ?array $lease Lease.
	 */
	public static function release( ?array $lease ): void {
		if ( ! $lease ) {
			return;
		}
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Atomic quotas and owner-checked leases must use current database state.
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE rate_key = %s AND hit_count = %d', Virelo_Installer::rate_limits_table(), $lease[0], $lease[1] ) );
	}

	/**
	 * Reserve ai.
	 *
	 * @param int $tokens Tokens.
	 *
	 * @return mixed Service result.
	 */
	public static function reserve_ai( int $tokens ) {
		global $wpdb;
		$lease       = null;
		$concurrency = (int) Virelo_Settings::get( 'concurrency', 3 );
		for ( $i = 0; $i < $concurrency; ++$i ) {
			$lease = self::acquire( 'ai:' . $i );
			if ( $lease ) {
				break;
			}
		}
		if ( ! $lease ) {
			return self::error( 'busy', __( 'AI is busy. Local search is still available.', 'virelo-shopping-assistant' ) );
		}
		$table = Virelo_DB::table( 'daily' );
		$day   = gmdate( 'Y-m-d' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Atomic quotas and owner-checked leases must use current database state.
		$wpdb->query( $wpdb->prepare( 'INSERT IGNORE INTO %i (day) VALUES (%s)', $table, $day ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Atomic quotas and owner-checked leases must use current database state.
		$ok = $wpdb->query( $wpdb->prepare( 'UPDATE %i SET requests = requests + 1, tokens = tokens + %d WHERE day = %s AND requests < %d AND tokens + %d <= %d', $table, $tokens, $day, Virelo_Settings::get( 'daily_requests', 500 ), $tokens, Virelo_Settings::get( 'daily_tokens', 500000 ) ) );
		if ( 1 !== $ok ) {
			self::release( $lease );
			return self::error( 'budget', __( 'The daily AI budget is reached. Local search is still available.', 'virelo-shopping-assistant' ) );
		}
		return array(
			'lease'    => $lease,
			'reserved' => $tokens,
			'day'      => $day,
		);
	}

	/**
	 * Settle ai.
	 *
	 * @param array $reservation Reservation.
	 * @param ?int  $actual Actual.
	 */
	public static function settle_ai( array $reservation, ?int $actual ): void {
		global $wpdb;
		if ( null !== $actual ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Atomic quotas and owner-checked leases must use current database state.
			$wpdb->query( $wpdb->prepare( 'UPDATE %i SET tokens = GREATEST(0, CAST(tokens AS SIGNED) + %d) WHERE day = %s', Virelo_DB::table( 'daily' ), $actual - $reservation['reserved'], $reservation['day'] ) );
		}
		self::release( $reservation['lease'] );
	}

	/**
	 * Cleanup.
	 */
	public static function cleanup(): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Atomic quotas and owner-checked leases must use current database state.
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE window_start < %d', Virelo_Installer::rate_limits_table(), time() - 2 * DAY_IN_SECONDS ) );
	}
}
