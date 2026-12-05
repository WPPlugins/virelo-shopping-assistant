<?php
/**
 * Aggregate metrics and short-lived attribution, with optional query text.
 *
 * @package Virelo
 */

defined( 'ABSPATH' ) || exit;
/**
 * Records aggregate usage and bounded attribution with optional raw text.
 */
class Virelo_Analytics {

	/**
	 * Registers the service hooks.
	 */
	public static function init(): void {
		add_filter( 'rest_request_after_callbacks', array( __CLASS__, 'cart_event' ), 10, 3 );
	}
	/**
	 * Count only completed, explicit Store API cart mutations.
	 *
	 * @param mixed           $response REST result.
	 * @param array           $handler Route handler.
	 * @param WP_REST_Request $request Request.
	 * @return mixed Original REST result.
	 */
	public static function cart_event( $response, array $handler, WP_REST_Request $request ) {
		unset( $handler );
		if ( is_wp_error( $response ) || ! in_array( $request->get_route(), array( '/wc/store/v1/cart/add-item', '/wc/store/v1/cart/update-item', '/wc/store/v1/cart/remove-item' ), true ) || 'POST' !== $request->get_method() || 'explicit' !== $request->get_header( 'X-Virelo-Action' ) || ! Virelo_Session::current() ) {
			return $response;
		}
		$result = rest_ensure_response( $response );
		$data   = $result->get_data();
		if ( $result->get_status() >= 200 && $result->get_status() < 300 && is_array( $data ) && isset( $data['items'] ) && is_array( $data['items'] ) ) {
			self::increment( 'cart_actions' );
		}
		return $response;
	}
	/**
	 * Increment.
	 *
	 * @param string $metric Metric.
	 * @param int    $n N.
	 */
	public static function increment( string $metric, int $n = 1 ): void {
		if ( ! in_array( $metric, array( 'queries', 'matched', 'clicks', 'cart_actions', 'errors' ), true ) ) {
			return;
		}
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom event counters and retention reads require current state.
		$wpdb->query( $wpdb->prepare( 'INSERT INTO %i (day,%i) VALUES (%s,%d) ON DUPLICATE KEY UPDATE %i = %i + %d', Virelo_DB::table( 'daily' ), $metric, gmdate( 'Y-m-d' ), $n, $metric, $metric, $n ) );
	}
	/**
	 * Log query.
	 *
	 * @param string $query Query.
	 * @param string $session_token Session token.
	 * @param int    $result_count Result count.
	 * @param bool   $matched Matched.
	 * @param ?float $confidence Confidence.
	 * @param array  $product_ids Product ids.
	 *
	 * @return mixed Service result.
	 */
	public static function log_query( string $query, string $session_token, int $result_count, bool $matched, ?float $confidence = null, array $product_ids = array() ): int {
		global $wpdb;
		$session = Virelo_Session::load( $session_token );
		$raw     = '1' === Virelo_Settings::get( 'conversation_analytics' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Custom event counters and retention reads require current state.
		$wpdb->insert(
			Virelo_Installer::query_log_table(),
			array(
				'session_token'      => $session_token,
				'user_id'            => (int) ( $session['user_id'] ?? 0 ),
				'query_text'         => $raw ? mb_substr( $query, 0, 500 ) : '',
				'query_hash'         => '',
				'result_count'       => $result_count,
				'result_product_ids' => wp_json_encode( $product_ids ),
				'matched'            => $matched ? 1 : 0,
				'confidence'         => $confidence,
				'created_at'         => gmdate( 'Y-m-d H:i:s' ),
			)
		);
		$id = (int) $wpdb->insert_id;
		self::increment( 'queries' );
		if ( $matched ) {
			self::increment( 'matched' );
		}
		return $id;
	}
	/**
	 * Log click.
	 *
	 * @param int    $product_id Product id.
	 * @param int    $query_id Query id.
	 * @param string $session Session.
	 *
	 * @return mixed Service result.
	 */
	public static function log_click( int $product_id, int $query_id = 0, string $session = '' ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom event counters and retention reads require current state.
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT result_product_ids FROM %i WHERE id = %d AND session_token = %s', Virelo_Installer::query_log_table(), $query_id, $session ), ARRAY_A );
		if ( ! $row || ! in_array( $product_id, json_decode( $row['result_product_ids'], true ) ?: array(), true ) ) {
			return Virelo_Guard::error( 'click', __( 'This result does not belong to the current session.', 'virelo-shopping-assistant' ), 403 );
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom event counters and retention reads require current state.
		$ok = $wpdb->query( $wpdb->prepare( 'INSERT IGNORE INTO %i (query_id,product_id,session_token,created_at) VALUES (%d,%d,%s,%s)', Virelo_Installer::click_log_table(), $query_id, $product_id, $session, gmdate( 'Y-m-d H:i:s' ) ) );
		if ( 1 === $ok ) {
			self::increment( 'clicks' );
		}
		return false !== $ok;
	}
	/**
	 * Stats.
	 *
	 * @param int $days Days.
	 *
	 * @return array Service result.
	 */
	public static function stats( int $days = 30 ): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom event counters and retention reads require current state.
		$rows   = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE day >= %s ORDER BY day DESC', Virelo_DB::table( 'daily' ), gmdate( 'Y-m-d', time() - max( 1, min( 90, $days ) ) * DAY_IN_SECONDS ) ), ARRAY_A ) ?: array();
		$totals = array_fill_keys( array( 'queries', 'matched', 'clicks', 'cart_actions', 'requests', 'tokens', 'errors' ), 0 );
		foreach ( $rows as $row ) {
			foreach ( $totals as $key => $value ) {
				$totals[ $key ] += (int) $row[ $key ];
			}
		}
		$demand = array();
		if ( '1' === Virelo_Settings::get( 'conversation_analytics' ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Opt-in demand report is bounded to retained unmatched queries.
			$demand = $wpdb->get_results( $wpdb->prepare( "SELECT query_text,COUNT(*) AS count FROM %i WHERE matched = 0 AND query_text <> '' AND created_at >= %s GROUP BY query_text ORDER BY count DESC LIMIT 50", Virelo_Installer::query_log_table(), gmdate( 'Y-m-d H:i:s', time() - min( 90, max( 1, $days ) ) * DAY_IN_SECONDS ) ), ARRAY_A ) ?: array();
		}
		return array(
			'demand'         => $demand,
			'demand_enabled' => '1' === Virelo_Settings::get( 'conversation_analytics' ),
			'totals'         => $totals,
			'days'           => $rows,
			'tokens_note'    => __( 'Reported tokens when available; conservative reservations otherwise. This is not a billing total.', 'virelo-shopping-assistant' ),
		);
	}
	/**
	 * Cleanup retention.
	 */
	public static function cleanup_retention(): void {
		global $wpdb;
		$days = '1' === Virelo_Settings::get( 'conversation_analytics' ) ? (int) Virelo_Settings::get( 'analytics_retention', 30 ) : 1;
		$cut  = gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS );
		foreach ( array( 'query_log', 'click_log' ) as $table ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom event counters and retention reads require current state.
			$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE created_at < %s', Virelo_DB::table( $table ), $cut ) );
		}
		if ( 1 === $days ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom event counters and retention reads require current state.
			$wpdb->query( $wpdb->prepare( "UPDATE %i SET query_text = '', query_hash = '' WHERE query_text <> '' OR query_hash <> ''", Virelo_Installer::query_log_table() ) );
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom event counters and retention reads require current state.
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE day < %s', Virelo_DB::table( 'daily' ), gmdate( 'Y-m-d', time() - 90 * DAY_IN_SECONDS ) ) );
	}
}
