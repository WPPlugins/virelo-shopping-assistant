<?php
/**
 * Paginated WordPress privacy integration for known account ownership.
 *
 * @package Virelo
 */

defined( 'ABSPATH' ) || exit;
/**
 * Exports and erases all records associated with an authenticated account.
 */
class Virelo_Privacy {

	/**
	 * Registers the service hooks.
	 */
	public static function init(): void {
		add_filter(
			'wp_privacy_personal_data_exporters',
			static function ( $exporters ) {
				$exporters['virelo'] = array(
					'exporter_friendly_name' => __( 'Virelo shopping assistant', 'virelo-shopping-assistant' ),
					'callback'               => array( __CLASS__, 'export' ),
				);
				return $exporters;
			}
		);
		add_filter(
			'wp_privacy_personal_data_erasers',
			static function ( $erasers ) {
				$erasers['virelo'] = array(
					'eraser_friendly_name' => __( 'Virelo shopping assistant', 'virelo-shopping-assistant' ),
					'callback'             => array( __CLASS__, 'erase' ),
				);
				return $erasers;
			}
		);
		add_action(
			'admin_init',
			static function () {
				if ( function_exists( 'wp_add_privacy_policy_content' ) ) {
					wp_add_privacy_policy_content( 'Virelo', wpautop( __( 'Our shopping assistant uses a session cookie and retains bounded conversation context for up to 24 hours. You can delete the current session in the assistant. If enabled by this store, AI providers receive your message, recent conversation context, and selected catalog or policy content. Optional conversation analytics retain messages for the period selected by the store (30 days by default). Aggregate counts contain no conversation text. Browser voice input, when enabled and used, may send audio to the browser vendor. Contact the store for its configured providers and retention period.', 'virelo-shopping-assistant' ) ) );
				}
			}
		);
	}
	/**
	 * Exports a paginated set of owned personal records or portable configuration.
	 *
	 * @param string $email Email.
	 * @param int    $page Page.
	 *
	 * @return array Service result.
	 */
	public static function export( string $email, int $page = 1 ): array {
		$user = get_user_by( 'email', $email );
		if ( ! $user ) {
			return array(
				'data' => array(),
				'done' => true,
			);
		}
		global $wpdb;
		$data   = array();
		$done   = true;
		$offset = ( max( 1, $page ) - 1 ) * 100;
		foreach ( array( 'sessions', 'query_log' ) as $kind ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Paginated privacy export and erasure require current owned records.
			$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE user_id = %d ORDER BY id LIMIT 100 OFFSET %d', Virelo_DB::table( $kind ), $user->ID, $offset ), ARRAY_A ) ?: array();
			$done = $done && count( $rows ) < 100;
			foreach ( $rows as $row ) {
				$fields = array();
				foreach ( $row as $key => $value ) {
					if ( ! in_array( $key, array( 'id', 'session_token', 'query_hash', 'user_id' ), true ) ) {
						$fields[] = array(
							'name'  => $key,
							'value' => (string) $value,
						);
					}
				}
				if ( 'query_log' === $kind ) {
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Paginated privacy export and erasure require current owned records.
					$clicks   = $wpdb->get_col( $wpdb->prepare( 'SELECT product_id FROM %i WHERE query_id = %d', Virelo_Installer::click_log_table(), $row['id'] ) );
					$fields[] = array(
						'name'  => __( 'Clicked products', 'virelo-shopping-assistant' ),
						'value' => implode( ', ', $clicks ),
					);
				}
				$data[] = array(
					'group_id'    => 'virelo',
					'group_label' => __( 'Shopping assistant', 'virelo-shopping-assistant' ),
					'item_id'     => 'virelo-' . $kind . '-' . $row['id'],
					'data'        => $fields,
				);
			}
		}
		return array(
			'data' => $data,
			'done' => $done,
		);
	}
	/**
	 * Removes the first remaining page of owned personal records.
	 *
	 * @param string $email Email.
	 * @param int    $page Page.
	 *
	 * @return array Service result.
	 */
	public static function erase( string $email, int $page = 1 ): array {
		unset( $page ); // Always remove the first remaining batch: offsets would skip deleted records.
		$user    = get_user_by( 'email', $email );
		$removed = false;
		$done    = true;
		if ( $user ) {
			global $wpdb;
			foreach ( array( 'sessions', 'query_log' ) as $kind ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Paginated privacy export and erasure require current owned records.
				$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT id,session_token FROM %i WHERE user_id = %d ORDER BY id LIMIT 100', Virelo_DB::table( $kind ), $user->ID ), ARRAY_A ) ?: array();
				foreach ( $rows as $row ) {
					if ( 'query_log' === $kind ) {
						// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Paginated privacy export and erasure require current owned records.
						$wpdb->delete( Virelo_Installer::click_log_table(), array( 'query_id' => $row['id'] ) );
					}
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Paginated privacy export and erasure require current owned records.
					$wpdb->delete( Virelo_DB::table( $kind ), array( 'id' => $row['id'] ) );
					$removed = true;
				}
				$done = $done && count( $rows ) < 100;
			}
		}
		return array(
			'items_removed'  => $removed,
			'items_retained' => false,
			'messages'       => array(),
			'done'           => $done,
		);
	}
}
