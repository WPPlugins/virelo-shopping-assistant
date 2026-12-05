<?php
/**
 * Short-lived owned sessions. Browser secrets are never stored in plaintext.
 *
 * @package Virelo
 */

defined( 'ABSPATH' ) || exit;
/**
 * Owns expiring browser sessions and validates session-bound CSRF credentials.
 */
class Virelo_Session {

	const TTL_HOURS = 24;
	const COOKIE    = 'virelo_session';
	/**
	 * Secret.
	 *
	 * @return string Service result.
	 */
	private static function secret(): string {
		$raw = isset( $_COOKIE[ self::COOKIE ] ) ? sanitize_text_field( wp_unslash( $_COOKIE[ self::COOKIE ] ) ) : '';
		return preg_match( '/^[a-f0-9]{64}$/', $raw ) ? $raw : '';
	}
	/**
	 * Cookie.
	 *
	 * @param string $secret Secret.
	 */
	private static function cookie( string $secret ): void {
		setcookie(
			self::COOKIE,
			$secret,
			array(
				'expires'  => time() + DAY_IN_SECONDS,
				'path'     => '/',
				'secure'   => is_ssl(),
				'httponly' => true,
				'samesite' => 'Lax',
			)
		);
		$_COOKIE[ self::COOKIE ] = $secret;
	}
	/**
	 * Bootstrap.
	 *
	 * @return mixed Service result.
	 */
	public static function bootstrap() {
		$existing = self::current();
		if ( $existing && get_current_user_id() !== (int) $existing['user_id'] ) {
			$existing = null;
		}
		if ( ! $existing ) {
			$secret = bin2hex( random_bytes( 32 ) );
			self::cookie( $secret );
			$existing = self::create( hash( 'sha256', $secret ) );
		}
		if ( is_wp_error( $existing ) ) {
			return $existing;
		}
		return array(
			'session_token' => $existing['session_token'],
			'csrf'          => hash_hmac( 'sha256', self::secret(), wp_salt( 'nonce' ) ),
			'rest_nonce'    => wp_create_nonce( 'wp_rest' ),
			'expires_in'    => max( 0, strtotime( $existing['created_at'] . ' UTC' ) + DAY_IN_SECONDS - time() ),
			'constraints'   => $existing['constraints'],
		);
	}
	/**
	 * Current.
	 *
	 * @return ?array Service result.
	 */
	public static function current(): ?array {
		$secret = self::secret();
		return $secret ? self::load( hash( 'sha256', $secret ) ) : null;
	}
	/**
	 * Validates the browser session and its CSRF proof.
	 *
	 * @param WP_REST_Request $request Request.
	 *
	 * @return mixed Service result.
	 */
	public static function permission( WP_REST_Request $request ) {
		if ( ! Virelo_Guard::same_origin() ) {
			return Virelo_Guard::error( 'origin', __( 'Reload the assistant on this store to continue.', 'virelo-shopping-assistant' ), 403 );
		}
		$secret  = self::secret();
		$session = self::current();
		$csrf    = (string) $request->get_header( 'X-Virelo-CSRF' );
		if ( ! $secret || ! $session || ! hash_equals( hash_hmac( 'sha256', $secret, wp_salt( 'nonce' ) ), $csrf ) || get_current_user_id() !== (int) $session['user_id'] ) {
			return Virelo_Guard::error( 'session', __( 'Your session expired. Reopen the assistant to continue.', 'virelo-shopping-assistant' ), 401 );
		}
		return true;
	}
	/**
	 * Create.
	 *
	 * @param ?string $token Token.
	 *
	 * @return mixed Service result.
	 */
	public static function create( ?string $token = null ) {
		global $wpdb;
		$session = array(
			'session_token'     => $token ?? hash( 'sha256', random_bytes( 32 ) ),
			'user_id'           => get_current_user_id(),
			'constraints_json'  => '{}',
			'shown_product_ids' => '[]',
			'history_json'      => '[]',
			'turn_count'        => 0,
			'created_at'        => gmdate( 'Y-m-d H:i:s' ),
			'updated_at'        => gmdate( 'Y-m-d H:i:s' ),
		);
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Session ownership, expiry and writes must bypass caches.
		if ( false === $wpdb->insert( Virelo_Installer::sessions_table(), $session ) ) {
			return Virelo_Guard::error( 'session_write', __( 'Could not start a session. Please try again.', 'virelo-shopping-assistant' ), 503 );
		}
		return self::load( $session['session_token'] );
	}
	/**
	 * Get or create.
	 *
	 * @param ?string $token Token.
	 *
	 * @return array Service result.
	 */
	public static function get_or_create( ?string $token ): array {
		unset( $token ); // Legacy public tokens never establish ownership.
		return self::current() ?? array();
	}
	/**
	 * Load.
	 *
	 * @param string $token Token.
	 *
	 * @return ?array Service result.
	 */
	public static function load( string $token ): ?array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Session ownership, expiry and writes must bypass caches.
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE session_token = %s', Virelo_Installer::sessions_table(), $token ), ARRAY_A );
		if ( ! $row ) {
			return null;
		}
		$created = strtotime( ( $row['created_at'] ?: $row['updated_at'] ) . ' UTC' );
		if ( $created < time() - DAY_IN_SECONDS ) {
			self::delete( $token, false );
			return null;
		}
		$row['constraints']       = json_decode( (string) $row['constraints_json'], true ) ?: array();
		$row['shown_product_ids'] = json_decode( (string) $row['shown_product_ids'], true ) ?: array();
		$row['history']           = json_decode( (string) $row['history_json'], true ) ?: array();
		unset( $row['constraints_json'], $row['history_json'] );
		return $row;
	}
	/**
	 * Save.
	 *
	 * @param array $session Session.
	 */
	public static function save( array $session ): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Session ownership, expiry and writes must bypass caches.
		$wpdb->update(
			Virelo_Installer::sessions_table(),
			array(
				'constraints_json'  => wp_json_encode( $session['constraints'] ),
				'shown_product_ids' => wp_json_encode( array_slice( array_values( array_unique( $session['shown_product_ids'] ) ), -100 ) ),
				'history_json'      => wp_json_encode( '1' === Virelo_Settings::get( 'history_enabled' ) ? array_slice( $session['history'], -8 ) : array() ),
				'turn_count'        => $session['turn_count'],
				'updated_at'        => gmdate( 'Y-m-d H:i:s' ),
			),
			array( 'session_token' => $session['session_token'] )
		);
	}
	/**
	 * After turn.
	 *
	 * @param array  $session Session.
	 * @param string $query Query.
	 * @param array  $response Response.
	 * @param array  $constraints Constraints.
	 *
	 * @return mixed Service result.
	 */
	public static function after_turn( array $session, string $query, array $response, array $constraints = array() ): array {
		$session['constraints'] = $constraints;
		++$session['turn_count'];
		$session['history'][]         = array(
			'role'    => 'user',
			'content' => mb_substr( $query, 0, 500 ),
		);
		$session['history'][]         = array(
			'role'    => 'assistant',
			'content' => mb_substr( $response['reply_text'], 0, 1000 ),
		);
		$session['shown_product_ids'] = array_merge( $session['shown_product_ids'], array_column( $response['products'], 'id' ) );
		self::save( $session );
		return $session;
	}
	/**
	 * Delete.
	 *
	 * @param string $token Token.
	 * @param bool   $all All.
	 */
	public static function delete( string $token, bool $all = true ): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Session ownership, expiry and writes must bypass caches.
		$wpdb->delete( Virelo_Installer::sessions_table(), array( 'session_token' => $token ) );
		if ( $all ) {
			foreach ( array( 'query_log', 'click_log' ) as $table ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Session ownership, expiry and writes must bypass caches.
				$wpdb->delete( Virelo_DB::table( $table ), array( 'session_token' => $token ) );
			}
		}
	}
	/**
	 * Reset.
	 *
	 * @return mixed Service result.
	 */
	public static function reset() {
		$s = self::current();
		if ( $s ) {
			self::delete( $s['session_token'] );
		}
		self::cookie( '' );
		return self::bootstrap();
	}
	/**
	 * Cleanup.
	 */
	public static function cleanup(): void {
		global $wpdb;
		$cut = gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Session ownership, expiry and writes must bypass caches.
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE created_at < %s OR (created_at IS NULL AND updated_at < %s)', Virelo_Installer::sessions_table(), $cut, $cut ) );
	}
}
