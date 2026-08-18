<?php
/**
 * REST API for chat queries, clicks, and public search.
 *
 * @package Virelo
 */

defined( 'ABSPATH' ) || exit;

/**
 * Registers /virelo/v1 routes (and legacy /virelo/v1) plus durable rate limiting.
 */
class Virelo_REST {

	/**
	 * Hook REST routes.
	 */
	public static function init(): void {
		add_action( 'rest_api_init', array( __CLASS__, 'register_routes' ) );
	}

	/**
	 * Register endpoints under Virelo and legacy Virelo namespaces.
	 */
	public static function register_routes(): void {
		$routes = array(
			'/query'            => array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'handle_query' ),
				'permission_callback' => array( __CLASS__, 'query_permission' ),
				'args'                => array(
					'query'         => array(
						'required'          => true,
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
					),
					'session_token' => array(
						'required'          => false,
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
					),
				),
			),
			'/click'            => array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'handle_click' ),
				'permission_callback' => array( __CLASS__, 'query_permission' ),
				'args'                => array(
					'product_id'    => array(
						'required' => true,
						'type'     => 'integer',
					),
					'query_id'      => array(
						'required' => true,
						'type'     => 'integer',
					),
					'session_token' => array(
						'required'          => true,
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
					),
				),
			),
			'/search'           => array(
				'methods'             => array( 'GET', 'POST' ),
				'callback'            => array( __CLASS__, 'handle_public_search' ),
				'permission_callback' => array( __CLASS__, 'public_search_permission' ),
				'args'                => array(
					'query' => array(
						'required'          => false,
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
					),
					'q'     => array(
						'required'          => false,
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
					),
				),
			),
			'/reindex-status'   => array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'handle_reindex_status' ),
				'permission_callback' => static function () {
					return current_user_can( 'manage_woocommerce' );
				},
			),
			'/test-connection'  => array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'handle_test_connection' ),
				'permission_callback' => static function () {
					return current_user_can( 'manage_woocommerce' );
				},
			),
		);

		foreach ( array( 'virelo/v1' ) as $namespace ) {
			foreach ( $routes as $route => $args ) {
				register_rest_route( $namespace, $route, $args );
			}
		}
	}

	/**
	 * Browser chat requires a valid wp_rest nonce (localized on the storefront).
	 *
	 * @param WP_REST_Request $request Request.
	 * @return true|WP_Error
	 */
	public static function query_permission( WP_REST_Request $request ) {
		$nonce = $request->get_header( 'X-WP-Nonce' );
		if ( is_string( $nonce ) && '' !== $nonce && wp_verify_nonce( $nonce, 'wp_rest' ) ) {
			return true;
		}
		return new WP_Error(
			'virelo_rest_forbidden',
			__( 'Missing or invalid REST nonce.', 'virelo-shopping-assistant' ),
			array( 'status' => 401 )
		);
	}

	/**
	 * Permission for public search: manage_woocommerce or Virelo / legacy API key header.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return bool
	 */
	public static function public_search_permission( WP_REST_Request $request ): bool {
		if ( current_user_can( 'manage_woocommerce' ) ) {
			return true;
		}
		$key = (string) Virelo_Settings::get( 'public_api_key', '' );
		if ( '' === $key ) {
			return false;
		}
		foreach ( array( 'X-Virelo-API-Key' ) as $header ) {
			$provided = $request->get_header( $header );
			if ( is_string( $provided ) && '' !== $provided && hash_equals( $key, $provided ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Handle a shopper query (multi-turn).
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function handle_query( WP_REST_Request $request ) {
		$limit_check = self::check_rate_limit();
		if ( is_wp_error( $limit_check ) ) {
			return $limit_check;
		}


		if ( ! Virelo_Settings::get( 'api_key' ) && ! function_exists( 'wp_ai_client_prompt' ) ) {
			return new WP_Error(
				'virelo_not_configured',
				__( 'Virelo is not configured yet. Add an API key under WooCommerce → Virelo, or configure a WordPress AI connector.', 'virelo-shopping-assistant' ),
				array( 'status' => 503 )
			);
		}

		$query = trim( (string) $request->get_param( 'query' ) );
		$len   = function_exists( 'mb_strlen' ) ? mb_strlen( $query ) : strlen( $query );
		if ( '' === $query || $len > 500 ) {
			return new WP_Error(
				'virelo_bad_query',
				__( 'Please enter a query between 1 and 500 characters.', 'virelo-shopping-assistant' ),
				array( 'status' => 400 )
			);
		}

		$session = Virelo_Session::get_or_create( (string) $request->get_param( 'session_token' ) );

		$candidates = Virelo_Retrieval::search( $query, $session );
		if ( is_wp_error( $candidates ) ) {
			$status = $candidates->get_error_data()['status'] ?? 500;
			$candidates->add_data( array( 'status' => (int) $status ) );
			return $candidates;
		}

		$result = Virelo_Agent::respond( $query, $candidates, $session );
		if ( is_wp_error( $result ) ) {
			return new WP_Error(
				$result->get_error_code(),
				$result->get_error_message(),
				array( 'status' => 502 )
			);
		}

		$best = 0.0;
		foreach ( $candidates as $c ) {
			$best = max( $best, (float) ( $c['score'] ?? 0 ) );
		}
		$matched     = ! empty( $result['products'] );
		$product_ids = array_map(
			static function ( $p ) {
				return (int) ( $p['id'] ?? 0 );
			},
			$result['products'] ?? array()
		);
		$query_id    = Virelo_Analytics::log_query(
			$query,
			$session['session_token'],
			count( $result['products'] ?? array() ),
			$matched,
			$candidates ? $best : null,
			$product_ids
		);

		$constraints = is_array( $result['constraints'] ?? null ) ? $result['constraints'] : array();
		$session     = Virelo_Session::after_turn( $session, $query, $result, $constraints );


		$payload = array(
			'session_token'       => $session['session_token'],
			'query_id'            => $query_id,
			'reply_text'          => $result['reply_text'] ?? '',
			'products'            => $result['products'] ?? array(),
			'clarifying_question' => $result['clarifying_question'] ?? null,
			'ab_variant'          => $result['ab_variant'] ?? 'control',
		);

		do_action( 'virelo_query_completed', $payload );
		Virelo_Public_API::maybe_send_webhook( $payload );

		return rest_ensure_response( $payload );
	}

	/**
	 * Log product card click.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function handle_click( WP_REST_Request $request ) {
		$limit_check = self::check_rate_limit( 'click' );
		if ( is_wp_error( $limit_check ) ) {
			return $limit_check;
		}

		$product_id = absint( $request->get_param( 'product_id' ) );
		$query_id   = absint( $request->get_param( 'query_id' ) );
		$session    = (string) $request->get_param( 'session_token' );

		$result = Virelo_Analytics::log_click( $product_id, $query_id, $session );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		if ( 'duplicate' === $result ) {
			return rest_ensure_response(
				array(
					'ok'        => true,
					'duplicate' => true,
				)
			);
		}
		return rest_ensure_response( array( 'ok' => true ) );
	}

	/**
	 * Public search for themes/apps.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function handle_public_search( WP_REST_Request $request ) {
		$limit_check = self::check_rate_limit( 'search' );
		if ( is_wp_error( $limit_check ) ) {
			return $limit_check;
		}


		$query = trim( (string) ( $request->get_param( 'query' ) ?: $request->get_param( 'q' ) ) );
		$len   = function_exists( 'mb_strlen' ) ? mb_strlen( $query ) : strlen( $query );
		if ( '' === $query || $len > 500 ) {
			return new WP_Error(
				'virelo_bad_query',
				__( 'Please enter a query between 1 and 500 characters.', 'virelo-shopping-assistant' ),
				array( 'status' => 400 )
			);
		}

		$session = array(
			'session_token'     => 'api',
			'constraints'       => array(),
			'shown_product_ids' => array(),
			'history'           => array(),
			'turn_count'        => 0,
		);

		$candidates = Virelo_Retrieval::search( $query, $session );
		if ( is_wp_error( $candidates ) ) {
			return $candidates;
		}

		$result = Virelo_Agent::respond( $query, $candidates, $session );
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		$product_ids = array_map(
			static function ( $p ) {
				return (int) ( $p['id'] ?? 0 );
			},
			$result['products'] ?? array()
		);

		Virelo_Analytics::log_query( $query, 'api', count( $result['products'] ?? array() ), ! empty( $result['products'] ), null, $product_ids );

		return rest_ensure_response(
			array(
				'reply_text' => $result['reply_text'] ?? '',
				'products'   => $result['products'] ?? array(),
			)
		);
	}

	/**
	 * Admin connection test.
	 *
	 * @return WP_REST_Response|WP_Error
	 */
	public static function handle_test_connection() {
		if ( ! Virelo_Settings::get( 'api_key' ) ) {
			return new WP_Error( 'virelo_no_api_key', __( 'API key is not configured.', 'virelo-shopping-assistant' ), array( 'status' => 400 ) );
		}
		$result = Virelo_Http_Client::chat_json(
			array(
				array(
					'role'    => 'user',
					'content' => 'Reply with JSON only: {"ok":true}',
				),
			)
		);
		if ( is_wp_error( $result ) ) {
			return new WP_Error(
				$result->get_error_code(),
				$result->get_error_message(),
				array( 'status' => 502 )
			);
		}
		return rest_ensure_response(
			array(
				'ok'       => true,
				'provider' => Virelo_Http_Client::provider(),
				'api_base' => Virelo_Http_Client::api_base(),
			)
		);
	}

	/**
	 * Reindex progress for admin UI.
	 *
	 * @return WP_REST_Response
	 */
	public static function handle_reindex_status() {
		$state = get_option( 'virelo_reindex_state', array() );
		if ( ! is_array( $state ) ) {
			$state = array();
		}
		return rest_ensure_response(
			array_merge(
				array(
					'status' => 'idle',
					'total'  => 0,
					'done'   => 0,
				),
				$state
			)
		);
	}

	/**
	 * Durable per-IP (anon) or per-user rate limit via custom table.
	 *
	 * @param string $bucket Optional bucket suffix.
	 * @return true|WP_Error
	 */
	private static function check_rate_limit( string $bucket = 'query' ) {
		global $wpdb;

		if ( is_user_logged_in() ) {
			$limit = (int) Virelo_Settings::get( 'rate_limit_user', 60 );
			$key   = 'u_' . get_current_user_id() . '_' . $bucket;
		} else {
			$limit = (int) Virelo_Settings::get( 'rate_limit_anon', Virelo_Settings::get( 'rate_limit_per_min', 20 ) );
			$key   = 'a_' . md5( self::client_ip() ) . '_' . $bucket;
		}

		$table     = Virelo_Installer::rate_limits_table();
		$now       = time();
		$start     = $now;
		$cache_key = 'rate_' . $key;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- write path
		$wpdb->query(
			$wpdb->prepare(
				'INSERT INTO %i (rate_key, window_start, hit_count) VALUES (%s, %d, 1)
				ON DUPLICATE KEY UPDATE
					hit_count = IF( ( %d - window_start ) >= %d, 1, hit_count + 1 ),
					window_start = IF( ( %d - window_start ) >= %d, %d, window_start )',
				$table,
				$key,
				$start,
				$now,
				MINUTE_IN_SECONDS,
				$now,
				MINUTE_IN_SECONDS,
				$now
			)
		);

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- immediately after write
		$count = (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT hit_count FROM %i WHERE rate_key = %s',
				$table,
				$key
			)
		);
		Virelo_DB::cache_set( $cache_key, $count, 60 );

		if ( $count > $limit ) {
			return new WP_Error(
				'virelo_rate_limited',
				__( 'Too many requests. Please wait a moment and try again.', 'virelo-shopping-assistant' ),
				array( 'status' => 429 )
			);
		}

		return true;
	}

	/**
	 * Best-effort client IP (REMOTE_ADDR only).
	 *
	 * @return string
	 */
	private static function client_ip(): string {
		$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '0.0.0.0';
		return $ip ? $ip : '0.0.0.0';
	}

	/**
	 * Prune stale rate-limit rows.
	 */
	public static function cleanup_rate_limits(): void {
		global $wpdb;
		$table = Virelo_Installer::rate_limits_table();
		$cut   = time() - ( 2 * HOUR_IN_SECONDS );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- scheduled prune
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE window_start < %d', $table, $cut ) );
		delete_option( 'virelo_rate_limit_keys' );
	}
}
