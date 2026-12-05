<?php
/**
 * Portable presets, repeatable tests and handover diagnostics.
 *
 * @package Virelo
 */

defined( 'ABSPATH' ) || exit;
/**
 * Exports safe presets and records repeatable acceptance-test evidence.
 */
class Virelo_Agency {

	const PRESET_KEYS = array( 'widget_title', 'accent_color', 'show_branding', 'show_floating', 'placement_mode', 'auto_search_location', 'starter_questions', 'top_n', 'similarity_threshold', 'index_mode', 'synonyms', 'rate_limit_anon', 'rate_limit_user', 'rate_limit_site', 'daily_requests', 'daily_tokens', 'concurrency' );
	/**
	 * Registers the service hooks.
	 */
	public static function init(): void {
		add_action(
			'rest_api_init',
			static function () {
				foreach (
					array(
						'/presets/export'  => array( 'GET', 'export_endpoint', 'admin_permission' ),
						'/presets/preview' => array( 'POST', 'preview_endpoint', 'admin_permission' ),
						'/presets/apply'   => array( 'POST', 'apply_endpoint', 'admin_permission' ),
						'/tests'           => array( 'POST', 'save_tests', 'operator_permission' ),
						'/tests/run'       => array( 'POST', 'run_endpoint', 'operator_permission' ),
						'/handover'        => array( 'GET', 'handover', 'operator_permission' ),
					) as $path => $r
				) {
					register_rest_route(
						'virelo/v1',
						$path,
						array(
							'methods'             => $r[0],
							'callback'            => array( __CLASS__, $r[1] ),
							'permission_callback' => array( 'Virelo_REST', $r[2] ),
						)
					);
				}
			}
		);
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			WP_CLI::add_command( 'virelo', 'Virelo_CLI' );
		}
	}
	/**
	 * Diagnostics.
	 *
	 * @return array Service result.
	 */
	public static function diagnostics(): array {
		global $wp_version;
		$state = (array) get_option( 'virelo_reindex_state', array( 'status' => 'idle' ) );
		return array(
			'version'       => VIRELO_VERSION,
			'sync_failures' => array_values( (array) get_option( 'virelo_sync_failures', array() ) ),
			'wordpress'     => $wp_version,
			'woocommerce'   => defined( 'WC_VERSION' ) ? WC_VERSION : '',
			'php'           => PHP_VERSION,
			'scheduler'     => function_exists( 'as_enqueue_async_action' ),
			'core_ai'       => function_exists( 'wp_ai_client_prompt' ),
			'fulltext'      => (bool) get_option( 'virelo_fulltext' ),
			'enabled'       => '1' === Virelo_Settings::get( 'widget_enabled' ),
			'mode'          => Virelo_Settings::get( 'connection_mode' ),
			'indexed'       => Virelo_Indexer::indexed_count(),
			'index'         => $state,
			'sources'       => count( Virelo_Knowledge::sources() ),
			'raw_analytics' => '1' === Virelo_Settings::get( 'conversation_analytics' ),
			'test_count'    => count( (array) get_option( 'virelo_test_cases', array() ) ),
			'tests'         => (array) get_option( 'virelo_test_results', array() ),
			'generated_at'  => gmdate( 'c' ),
		);
	}
	/**
	 * Exports a paginated set of owned personal records or portable configuration.
	 *
	 * @return array Service result.
	 */
	public static function export(): array {
		$refs = array();
		foreach ( Virelo_Knowledge::sources() as $source ) {
			if ( str_starts_with( $source['id'], 'page-' ) ) {
				$refs[] = $source['title'];
			}
		}
		return array(
			'format'         => 'virelo-preset',
			'schema'         => 2,
			'plugin_version' => VIRELO_VERSION,
			'settings'       => array_intersect_key( Virelo_Settings::get_all(), array_flip( self::PRESET_KEYS ) ),
			'source_labels'  => $refs,
		);
	}
	/**
	 * Validates portable fields and computes reviewable import differences.
	 *
	 * @param array $preset Preset.
	 * @param array $mapping Mapping.
	 *
	 * @return mixed Service result.
	 */
	public static function preview( array $preset, array $mapping = array() ) {
		if ( 'virelo-preset' !== ( $preset['format'] ?? '' ) || 2 !== ( $preset['schema'] ?? null ) || ! is_array( $preset['settings'] ?? null ) || strlen( wp_json_encode( $preset ) ) > 65536 ) {
			return Virelo_Guard::error( 'preset', __( 'Choose a valid Virelo version 2 preset.', 'virelo-shopping-assistant' ), 400 );
		}
		if ( array_diff( array_keys( $preset['settings'] ), self::PRESET_KEYS ) ) {
			return Virelo_Guard::error( 'preset_fields', __( 'This preset contains non-portable or unknown fields.', 'virelo-shopping-assistant' ), 400 );
		}
		$diff    = array();
		$current = Virelo_Settings::get_all();
		foreach ( $preset['settings'] as $key => $value ) {
			if ( gettype( $value ) !== gettype( Virelo_Installer::default_settings()[ $key ] ) && ! ( is_numeric( $value ) && is_numeric( Virelo_Installer::default_settings()[ $key ] ) ) ) {
				return Virelo_Guard::error( 'preset_type', __( 'A preset field has an invalid type.', 'virelo-shopping-assistant' ), 400 );
			}
			if ( is_array( $value ) && array_filter( $value, static fn( $item ) => ! is_scalar( $item ) ) ) {
				return Virelo_Guard::error( 'preset_type', __( 'A preset field has an invalid type.', 'virelo-shopping-assistant' ), 400 );
			}
		}
		$normalized = Virelo_Settings::sanitize( $preset['settings'], false );
		foreach ( $preset['settings'] as $key => $value ) {
			$value = $normalized[ $key ];
			if ( $current[ $key ] !== $value ) {
				$diff[] = array(
					'key'    => $key,
					'before' => $current[ $key ],
					'after'  => $value,
				);
			}
		}
		$unmapped = array();
		$pages    = array();
		foreach ( array_slice( (array) ( $preset['source_labels'] ?? array() ), 0, 200 ) as $label ) {
			if ( ! is_string( $label ) ) {
				return Virelo_Guard::error( 'preset_source', __( 'Invalid source mapping.', 'virelo-shopping-assistant' ), 400 );
			}
			$id = absint( $mapping[ $label ] ?? 0 );
			$p  = $id ? get_post( $id ) : null;
			if ( ! $p || 'page' !== $p->post_type || 'publish' !== $p->post_status || $p->post_password ) {
				$unmapped[] = $label;
			} else {
				$pages[] = $id;
			}
		}
		return array(
			'diff'        => $diff,
			'unmapped'    => $unmapped,
			'pages'       => array_unique( $pages ),
			'fingerprint' => hash( 'sha256', wp_json_encode( array( $preset, $mapping, array_intersect_key( $current, array_flip( self::PRESET_KEYS ) ) ) ) ),
		);
	}
	/**
	 * Export endpoint.
	 *
	 * @return mixed Service result.
	 */
	public static function export_endpoint() {
		return Virelo_REST::response( self::export() );
	}
	/**
	 * Preview endpoint.
	 *
	 * @param WP_REST_Request $r R.
	 *
	 * @return mixed Service result.
	 */
	public static function preview_endpoint( WP_REST_Request $r ) {
		$result = self::preview( (array) $r->get_param( 'preset' ), (array) $r->get_param( 'mapping' ) );
		return is_wp_error( $result ) ? $result : Virelo_REST::response( $result );
	}
	/**
	 * Apply endpoint.
	 *
	 * @param WP_REST_Request $r R.
	 *
	 * @return mixed Service result.
	 */
	public static function apply_endpoint( WP_REST_Request $r ) {
		$preset  = (array) $r->get_param( 'preset' );
		$preview = self::preview( $preset, (array) $r->get_param( 'mapping' ) );
		if ( is_wp_error( $preview ) ) {
			return $preview;
		}
		if ( $preview['unmapped'] || ! hash_equals( $preview['fingerprint'], (string) $r->get_param( 'fingerprint' ) ) ) {
			return Virelo_Guard::error( 'preset_review', __( 'Map the source pages and review the current differences before applying.', 'virelo-shopping-assistant' ), 409 );
		}
		$settings = $preset['settings'];
		if ( ! empty( $preset['source_labels'] ) ) {
			$settings['knowledge_pages'] = $preview['pages'];
		}
		update_option( 'virelo_settings', Virelo_Settings::sanitize( $settings ), false );
		return Virelo_REST::response(
			array(
				'ok'       => true,
				'settings' => Virelo_Settings::safe(),
			)
		);
	}
	/**
	 * Save tests.
	 *
	 * @param WP_REST_Request $r R.
	 *
	 * @return mixed Service result.
	 */
	public static function save_tests( WP_REST_Request $r ) {
		$tests = array();
		foreach ( array_slice( (array) $r->get_param( 'tests' ), 0, 100 ) as $test ) {
			if ( ! is_array( $test ) || empty( $test['query'] ) ) {
				continue;
			}
			$tests[] = array(
				'query'                => mb_substr( sanitize_text_field( $test['query'] ), 0, 500 ),
				'expected_ids'         => array_slice( array_map( 'absint', (array) ( $test['expected_ids'] ?? array() ) ), 0, 10 ),
				'expected_constraints' => Virelo_Intent::parse( sanitize_text_field( (string) ( $test['expectation'] ?? '' ) ) ),
				'expectation'          => mb_substr( sanitize_text_field( (string) ( $test['expectation'] ?? '' ) ), 0, 200 ),
				'expect_source'        => ! empty( $test['expect_source'] ),
			);
		}
		update_option( 'virelo_test_cases', $tests, false );
		return Virelo_REST::response( array( 'tests' => $tests ) );
	}
	/**
	 * Test.
	 *
	 * @param array $test Test.
	 *
	 * @return array Service result.
	 */
	public static function test( array $test ): array {
		$start           = microtime( true );
		$result          = Virelo_REST::run( $test['query'] );
		$passed          = ! is_wp_error( $result );
		$checks          = array();
		$has_expectation = ! empty( $test['expected_ids'] ) || ! empty( $test['expected_constraints'] ) || ! empty( $test['expect_source'] );
		if ( $passed ) {
			$ids = array_column( $result['products'], 'id' );
			if ( ! empty( $test['expected_ids'] ) ) {
				$checks['expected_top_three'] = (bool) array_intersect( array_slice( $ids, 0, 3 ), $test['expected_ids'] );
			}
			if ( ! empty( $test['expect_source'] ) ) {
				$checks['published_source'] = ! empty( $result['sources'] );
			}
			foreach ( $result['products'] as $p ) {
				$checks[ 'constraints_' . $p['id'] ] = Virelo_Intent::eligible( $p, $test['expected_constraints'] ?? array() );
			}
			if ( ! empty( $test['expected_constraints'] ) && empty( $test['expect_source'] ) ) {
				$checks['has_results'] = ! empty( $ids );
			}
			$passed = ! in_array( false, $checks, true );
		}
		return array(
			'query'           => $test['query'],
			'passed'          => $passed,
			'review_required' => ! $has_expectation,
			'checks'          => $checks,
			'latency_ms'      => (int) round( ( microtime( true ) - $start ) * 1000 ),
			'result'          => is_wp_error( $result ) ? array( 'error' => $result->get_error_code() ) : $result,
			'at'              => gmdate( 'c' ),
		);
	}
	/**
	 * Run endpoint.
	 *
	 * @param WP_REST_Request $r R.
	 *
	 * @return mixed Service result.
	 */
	public static function run_endpoint( WP_REST_Request $r ) {
		$tests = (array) get_option( 'virelo_test_cases', array() );
		$index = absint( $r->get_param( 'index' ) );
		if ( ! isset( $tests[ $index ] ) ) {
			return Virelo_Guard::error( 'test', __( 'Save a test question first.', 'virelo-shopping-assistant' ), 400 );
		}
		$result            = self::test( $tests[ $index ] );
		$results           = (array) get_option( 'virelo_test_results', array() );
		$results[ $index ] = $result;
		update_option( 'virelo_test_results', $results, false );
		return Virelo_REST::response( $result );
	}
	/**
	 * Handover.
	 *
	 * @return mixed Service result.
	 */
	public static function handover() {
		$usage = Virelo_Analytics::stats();
		unset( $usage['demand'] );
		return Virelo_REST::response(
			array(
				'site'        => get_bloginfo( 'name' ),
				'diagnostics' => self::diagnostics(),
				'usage'       => $usage,
				'guide'       => __( 'Verify the selected pages, product variants, consent text, budgets and a complete cart journey. Re-run the saved tests after catalog, provider or theme changes. Passing these tests does not guarantee WordPress.org approval.', 'virelo-shopping-assistant' ),
			)
		);
	}
}
