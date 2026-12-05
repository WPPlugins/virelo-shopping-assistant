<?php
/**
 * Local agency commands. Use --user with an administrator for configuration.
 *
 * @package Virelo
 */

defined( 'ABSPATH' ) || exit;
/**
 * Exposes local catalog, diagnostics and test commands to WP-CLI.
 */
class Virelo_CLI {

	/** Show redacted diagnostics. */
	public function status(): void {
		WP_CLI::line( wp_json_encode( Virelo_Agency::diagnostics(), JSON_PRETTY_PRINT ) );
	}
	/** Queue a resumable full catalog replacement. */
	public function reindex(): void {
		if ( Virelo_Indexer::queue_full_reindex() ) {
			WP_CLI::success( 'Catalog queued.' );
		} else {
			WP_CLI::error( 'Action Scheduler is unavailable.' );
		}
	}
	/** Export a portable configuration to stdout. */
	public function export(): void {
		WP_CLI::line( wp_json_encode( Virelo_Agency::export(), JSON_PRETTY_PRINT ) );
	}
	/** Run the saved acceptance questions. */
	public function test(): void {
		$failed  = 0;
		$results = array();
		$tests   = (array) get_option( 'virelo_test_cases', array() );
		if ( ! $tests ) {
			WP_CLI::error( 'Save test questions with expectations before running verification.' );
		}
		foreach ( $tests as $test ) {
			$r         = Virelo_Agency::test( $test );
			$results[] = $r;
			if ( ! $r['passed'] || $r['review_required'] ) {
				++$failed;
			} WP_CLI::line( wp_json_encode( $r ) );
		}
		update_option( 'virelo_test_results', $results, false );
		if ( $failed ) {
			WP_CLI::error( 'Some tests failed or need review.' );
		}
	}
}
