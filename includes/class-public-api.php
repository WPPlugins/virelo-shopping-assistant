<?php
/**
 * Explicitly enabled outbound integration. No session identifiers or messages.
 *
 * @package Virelo
 */

defined( 'ABSPATH' ) || exit;
/**
 * Provides the Virelo service interface.
 */
class Virelo_Public_API {

	/**
	 * Maybe send webhook.
	 *
	 * @param array $payload Payload.
	 */
	public static function maybe_send_webhook( array $payload ): void {
		$url = (string) Virelo_Settings::get( 'webhook_url', '' );
		if ( '1' !== Virelo_Settings::get( 'webhook_enabled' ) || ! $url || Virelo_Installer::is_blocked_url( $url ) ) {
			return;
		}
		wp_safe_remote_post(
			$url,
			array(
				'timeout'     => 5,
				'redirection' => 0,
				'blocking'    => false,
				'headers'     => array( 'Content-Type' => 'application/json' ),
				'body'        => wp_json_encode(
					array(
						'event'         => 'virelo.query_completed',
						'product_ids'   => array_column( $payload['products'] ?? array(), 'id' ),
						'product_count' => count( $payload['products'] ?? array() ),
						'timestamp'     => gmdate( 'c' ),
					)
				),
			)
		);
	}
}
