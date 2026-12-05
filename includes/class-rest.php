<?php
/**
 * Version-one compatibility routes with server-enforced state and ownership.
 *
 * @package Virelo
 */

defined( 'ABSPATH' ) || exit;
/**
 * Registers public and capability-protected request interfaces.
 */
class Virelo_REST {

	/**
	 * Registers the service hooks.
	 */
	public static function init(): void {
		add_action( 'rest_api_init', array( __CLASS__, 'register_routes' ) );
		add_action( 'wp_ajax_virelo_bootstrap', array( __CLASS__, 'ajax_bootstrap' ) );
		add_action( 'wp_ajax_nopriv_virelo_bootstrap', array( __CLASS__, 'ajax_bootstrap' ) );
	}
	/**
	 * Register routes.
	 */
	public static function register_routes(): void {
		$routes = array(
			'/query'           => array( 'POST', 'handle_query', 'query_permission' ),
			'/click'           => array( 'POST', 'handle_click', 'query_permission' ),
			'/search'          => array( array( 'GET', 'POST' ), 'handle_public_search', 'public_search_permission' ),
			'/session'         => array( 'POST', 'bootstrap', 'bootstrap_permission' ),
			'/session/reset'   => array( 'POST', 'reset', 'session_permission' ),
			'/compare'         => array( 'POST', 'compare', 'query_permission' ),
			'/variants'        => array( 'POST', 'variants', 'query_permission' ),
			'/reindex-status'  => array( 'GET', 'handle_reindex_status', 'operator_permission' ),
			'/reindex'         => array( 'POST', 'reindex', 'operator_permission' ),
			'/test-connection' => array( 'POST', 'handle_test_connection', 'admin_permission' ),
			'/settings'        => array( 'POST', 'settings', 'operator_permission' ),
			'/diagnostics'     => array( 'GET', 'diagnostics', 'operator_permission' ),
			'/catalog'         => array( 'GET', 'catalog', 'operator_permission' ),
			'/reports'         => array( 'GET', 'reports', 'operator_permission' ),
		);
		foreach ( $routes as $path => $route ) {
			register_rest_route(
				'virelo/v1',
				$path,
				array(
					'methods'             => $route[0],
					'callback'            => array( __CLASS__, $route[1] ),
					'permission_callback' => array( __CLASS__, $route[2] ),
				)
			);
		}
	}
	/**
	 * Operator permission.
	 *
	 * @return bool Service result.
	 */
	public static function operator_permission(): bool {
		return current_user_can( 'manage_woocommerce' );
	}
	/**
	 * Admin permission.
	 *
	 * @return bool Service result.
	 */
	public static function admin_permission(): bool {
		return current_user_can( 'manage_options' );
	}
	/**
	 * Session permission.
	 *
	 * @param WP_REST_Request $r R.
	 *
	 * @return mixed Service result.
	 */
	public static function session_permission( WP_REST_Request $r ) {
		return Virelo_Session::permission( $r );
	}
	/**
	 * Query permission.
	 *
	 * @param WP_REST_Request $r R.
	 *
	 * @return mixed Service result.
	 */
	public static function query_permission( WP_REST_Request $r ) {
		if ( '1' !== Virelo_Settings::get( 'widget_enabled' ) ) {
			return Virelo_Guard::error( 'disabled', __( 'The shopping assistant is currently paused.', 'virelo-shopping-assistant' ), 503 );
		}
		return self::session_permission( $r );
	}
	/**
	 * Bootstrap permission.
	 *
	 * @return mixed Service result.
	 */
	public static function bootstrap_permission() {
		if ( '1' !== Virelo_Settings::get( 'widget_enabled' ) || ! Virelo_Guard::same_origin() ) {
			return Virelo_Guard::error( 'bootstrap', __( 'Open the assistant on this store to continue.', 'virelo-shopping-assistant' ), 403 );
		}
		return Virelo_Guard::visitor_limit( 'bootstrap' );
	}
	/**
	 * Ajax bootstrap.
	 */
	public static function ajax_bootstrap(): void {
		nocache_headers();
		if ( 'post' !== ( isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_key( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) : '' ) ) {
			wp_send_json( array( 'message' => __( 'POST is required.', 'virelo-shopping-assistant' ) ), 405 );
		}
		$allowed = self::bootstrap_permission();
		if ( is_wp_error( $allowed ) ) {
			wp_send_json( array( 'message' => $allowed->get_error_message() ), 403 );
		}
		$data = Virelo_Session::bootstrap();
		if ( is_wp_error( $data ) ) {
			wp_send_json( array( 'message' => $data->get_error_message() ), 503 );
		}
		wp_send_json( $data );
	}
	/**
	 * Response.
	 *
	 * @param mixed $data Data.
	 *
	 * @return WP_REST_Response|WP_Error Service result.
	 */
	public static function response( $data ) {
		if ( is_wp_error( $data ) ) {
			return $data;
		}
		$r = rest_ensure_response( $data );
		$r->header( 'Cache-Control', 'no-store, private, max-age=0' );
		return $r;
	}
	/**
	 * Bootstrap.
	 *
	 * @return mixed Service result.
	 */
	public static function bootstrap() {
		return self::response( Virelo_Session::bootstrap() );
	}
	/**
	 * Reset.
	 *
	 * @return mixed Service result.
	 */
	public static function reset() {
		return self::response( Virelo_Session::reset() );
	}
	/**
	 * Clean query.
	 *
	 * @param WP_REST_Request $r R.
	 *
	 * @return mixed Service result.
	 */
	public static function clean_query( WP_REST_Request $r ) {
		$q = trim( sanitize_text_field( (string) ( $r->get_param( 'query' ) ?: $r->get_param( 'q' ) ) ) );
		return '' !== $q && mb_strlen( $q ) <= 500 ? $q : Virelo_Guard::error( 'query', __( 'Enter between 1 and 500 characters.', 'virelo-shopping-assistant' ), 400 );
	}
	/**
	 * Run.
	 *
	 * @param string $query Query.
	 * @param array  $session Session.
	 *
	 * @return mixed Service result.
	 */
	public static function run( string $query, array $session = array() ) {
		$knowledge = Virelo_Knowledge::answer( $query );
		if ( $knowledge ) {
			$knowledge['constraints'] = $session['constraints'] ?? array();
			return $knowledge;
		}
		$candidates = Virelo_Retrieval::search( $query, $session );
		return is_wp_error( $candidates ) ? $candidates : Virelo_Agent::respond( $query, $candidates, $session );
	}
	/**
	 * Handle query.
	 *
	 * @param WP_REST_Request $r R.
	 *
	 * @return mixed Service result.
	 */
	public static function handle_query( WP_REST_Request $r ) {
		$query = self::clean_query( $r );
		if ( is_wp_error( $query ) ) {
			return $query;
		}
		$s     = Virelo_Session::current();
		$limit = Virelo_Guard::visitor_limit( 'query', $s['session_token'] );
		if ( is_wp_error( $limit ) ) {
			return $limit;
		}
		$id = (string) $r->get_param( 'request_id' );
		if ( ! preg_match( '/^[a-zA-Z0-9-]{16,64}$/', $id ) ) {
			return Virelo_Guard::error( 'request_id', __( 'A unique request identifier is required.', 'virelo-shopping-assistant' ), 400 );
		}
		$lock = Virelo_Guard::acquire( 'session:' . $s['session_token'], 300 );
		if ( ! $lock ) {
			return Virelo_Guard::error( 'busy', __( 'Your previous search is still running. Please wait.', 'virelo-shopping-assistant' ), 409 );
		}
		try {
			if ( ! Virelo_Guard::rate( 'request:' . $s['session_token'] . ':' . $id, 1, DAY_IN_SECONDS ) ) {
				return Virelo_Guard::error( 'duplicate', __( 'This request has already been submitted.', 'virelo-shopping-assistant' ), 409 );
			}
			$s['remove_constraints'] = array_slice( array_map( 'sanitize_key', (array) $r->get_param( 'remove_constraints' ) ), 0, 12 );
			$result                  = self::run( $query, $s );
			if ( is_wp_error( $result ) ) {
				return $result;
			}
			$result['query_id'] = Virelo_Analytics::log_query( $query, $s['session_token'], count( $result['products'] ), ! empty( $result['products'] ), null, array_column( $result['products'], 'id' ) );
			Virelo_Session::after_turn( $s, $query, $result, $result['constraints'] ?? array() );
			unset( $result['diagnostic_code'] );
			$result['session_token'] = $s['session_token'];
			do_action( 'virelo_query_completed', $result );
			Virelo_Public_API::maybe_send_webhook( $result );
			return self::response( $result );
		} finally {
			Virelo_Guard::release( $lock );
		}
	}
	/**
	 * Handle click.
	 *
	 * @param WP_REST_Request $r R.
	 *
	 * @return mixed Service result.
	 */
	public static function handle_click( WP_REST_Request $r ) {
		$s     = Virelo_Session::current();
		$limit = Virelo_Guard::visitor_limit( 'click', $s['session_token'] );
		if ( is_wp_error( $limit ) ) {
			return $limit;
		}
		$result = Virelo_Analytics::log_click( absint( $r->get_param( 'product_id' ) ), absint( $r->get_param( 'query_id' ) ), $s['session_token'] );
		return is_wp_error( $result ) ? $result : self::response( array( 'ok' => (bool) $result ) );
	}
	/**
	 * Public search permission.
	 *
	 * @param WP_REST_Request $r R.
	 *
	 * @return mixed Service result.
	 */
	public static function public_search_permission( WP_REST_Request $r ) {
		if ( '1' !== Virelo_Settings::get( 'widget_enabled' ) || '1' !== Virelo_Settings::get( 'public_api_enabled' ) ) {
			return false;
		}
		$key   = (string) ( $r->get_header( 'X-Virelo-Key' ) ?: $r->get_header( 'X-API-Key' ) );
		$saved = Virelo_Settings::get( 'public_api_key' );
		return $saved && $key && hash_equals( $saved, $key );
	}
	/**
	 * Handle public search.
	 *
	 * @param WP_REST_Request $r R.
	 *
	 * @return mixed Service result.
	 */
	public static function handle_public_search( WP_REST_Request $r ) {
		$limit = Virelo_Guard::visitor_limit( 'api' );
		if ( is_wp_error( $limit ) ) {
			return $limit;
		}
		$q = self::clean_query( $r );
		if ( is_wp_error( $q ) ) {
			return $q;
		}
		$result = self::run( $q );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		unset( $result['diagnostic_code'] );
		return self::response( $result );
	}
	/**
	 * Compare.
	 *
	 * @param WP_REST_Request $r R.
	 *
	 * @return mixed Service result.
	 */
	public static function compare( WP_REST_Request $r ) {
		return self::response( Virelo_Commerce::compare( (array) $r->get_param( 'ids' ) ) );
	}
	/**
	 * Variants.
	 *
	 * @param WP_REST_Request $r R.
	 *
	 * @return mixed Service result.
	 */
	public static function variants( WP_REST_Request $r ) {
		return self::response( array( 'products' => Virelo_Commerce::variants( absint( $r->get_param( 'id' ) ) ) ) );
	}
	/**
	 * Handle reindex status.
	 *
	 * @return mixed Service result.
	 */
	public static function handle_reindex_status() {
		return self::response( (array) get_option( 'virelo_reindex_state', array( 'status' => 'idle' ) ) );
	}
	/**
	 * Reindex.
	 *
	 * @param WP_REST_Request $r R.
	 *
	 * @return mixed Service result.
	 */
	public static function reindex( WP_REST_Request $r ) {
		$action = $r->get_param( 'action' );
		if ( 'cancel' === $action ) {
			Virelo_Indexer::cancel();
		} elseif ( 'resume' === $action ) {
			Virelo_Indexer::resume();
		} elseif ( ! Virelo_Indexer::queue_full_reindex() ) {
				return Virelo_Guard::error( 'scheduler', __( 'Action Scheduler could not queue the catalog. Check WooCommerce.', 'virelo-shopping-assistant' ), 503 );
		}
			return self::handle_reindex_status();
	}
	/**
	 * Handle test connection.
	 *
	 * @param WP_REST_Request $r R.
	 *
	 * @return mixed Service result.
	 */
	public static function handle_test_connection( WP_REST_Request $r ) {
		$result = 'embedding' === $r->get_param( 'purpose' ) ? Virelo_Http_Client::embed( 'Connection test' ) : Virelo_Http_Client::chat_json(
			array(
				array(
					'role'    => 'user',
					'content' => 'Return only JSON: {"ok":true}',
				),
			)
		);
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		if ( 'embedding' !== $r->get_param( 'purpose' ) && true !== ( $result['ok'] ?? false ) ) {
			return Virelo_Guard::error( 'test_schema', __( 'The connection responded but failed the JSON format test.', 'virelo-shopping-assistant' ), 502 );
		}
		return self::response(
			array(
				'ok'         => true,
				'dimensions' => 'embedding' === $r->get_param( 'purpose' ) ? count( $result ) : null,
			)
		);
	}
	/**
	 * Settings.
	 *
	 * @param WP_REST_Request $r R.
	 *
	 * @return mixed Service result.
	 */
	public static function settings( WP_REST_Request $r ) {
		$input = $r->get_json_params();
		if ( ! is_array( $input ) ) {
			return Virelo_Guard::error( 'settings', __( 'Invalid settings.', 'virelo-shopping-assistant' ), 400 );
		}
		if ( ! current_user_can( 'manage_options' ) && array_diff( array_keys( $input ), Virelo_Settings::OPERATIONAL ) ) {
			return Virelo_Guard::error( 'capability', __( 'Only administrators can change these settings.', 'virelo-shopping-assistant' ), 403 );
		}
		$before = Virelo_Indexer::signature();
		update_option( 'virelo_settings', Virelo_Settings::sanitize( $input ), false );
		if ( '0' === Virelo_Settings::get( 'conversation_analytics' ) ) {
			Virelo_Analytics::cleanup_retention();
		}
		return self::response(
			array(
				'settings'             => Virelo_Settings::safe(),
				'reindex_required'     => Virelo_Indexer::signature() !== $before,
				'generated_public_key' => current_user_can( 'manage_options' ) && ! empty( $input['rotate_public_key'] ) ? Virelo_Settings::get( 'public_api_key' ) : null,
			)
		);
	}
	/**
	 * Diagnostics.
	 *
	 * @return mixed Service result.
	 */
	public static function diagnostics() {
		return self::response( Virelo_Agency::diagnostics() );
	}
	/**
	 * Reports.
	 *
	 * @return mixed Service result.
	 */
	public static function reports() {
		return self::response( Virelo_Analytics::stats() );
	}
	/**
	 * Catalog.
	 *
	 * @param WP_REST_Request $r R.
	 *
	 * @return mixed Service result.
	 */
	public static function catalog( WP_REST_Request $r ) {
		global $wpdb;
		$page   = max( 1, min( 10000, absint( $r->get_param( 'page' ) ) ) );
		$search = '%' . $wpdb->esc_like( mb_substr( sanitize_text_field( (string) $r->get_param( 'search' ) ), 0, 100 ) ) . '%';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Bounded administrative catalog reads use the current index generation.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT product_id,variation_id,title,sku,price,stock_status,attributes_json,dimensions,last_indexed_at FROM %i WHERE generation = %s AND (title LIKE %s OR sku LIKE %s) ORDER BY id LIMIT 50 OFFSET %d', Virelo_Installer::table_name(), get_option( 'virelo_active_generation', 'legacy' ), $search, $search, ( $page - 1 ) * 50 ), ARRAY_A ) ?: array();
		return self::response(
			array(
				'rows'     => $rows,
				'page'     => $page,
				'has_more' => count( $rows ) === 50,
				'indexed'  => Virelo_Indexer::indexed_count(),
			)
		);
	}
	/**
	 * Cleanup rate limits.
	 */
	public static function cleanup_rate_limits(): void {
		Virelo_Guard::cleanup();
	}
}
