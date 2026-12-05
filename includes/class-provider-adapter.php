<?php
/**
 * HTTP adapter transport with bounded usage and redacted errors.
 *
 * @package Virelo
 */

defined( 'ABSPATH' ) || exit;
/**
 * Provides bounded HTTP transport and strictly parsed provider responses.
 */
abstract class Virelo_Provider_Adapter {

	/**
	 * Selected provider, endpoint and model.
	 *
	 * @var array
	 */
	protected array $connection;
	/**
	 * Credential purpose: chat or embedding.
	 *
	 * @var string
	 */
	protected string $purpose;
	/**
	 * Initializes the service dependencies.
	 *
	 * @param array  $connection Connection.
	 * @param string $purpose Purpose.
	 */
	public function __construct( array $connection, string $purpose ) {
		$this->connection = $connection;
		$this->purpose    = $purpose;
	}
	/**
	 * Generates a validated structured answer.
	 *
	 * @param array $messages Conversation messages.
	 * @return array|WP_Error Parsed answer or a categorized failure.
	 */
	abstract public function chat( array $messages );
	/**
	 * Embeddings.
	 *
	 * @param array $texts Texts.
	 *
	 * @return mixed Service result.
	 */
	public function embeddings( array $texts ) {
		unset( $texts );
		return new WP_Error( 'virelo_capability', __( 'This connection does not support embeddings.', 'virelo-shopping-assistant' ) );
	}
	/**
	 * Dispatches one guarded HTTPS request without authenticated redirects.
	 *
	 * @param string $path Path.
	 * @param array  $body Body.
	 * @param array  $headers Headers.
	 *
	 * @return mixed Service result.
	 */
	protected function post( string $path, array $body, array $headers = array() ) {
		$url = $this->connection['base'] . $path;
		$key = Virelo_Settings::credential( $this->purpose );
		if ( '' === $key || '' === $this->connection['model'] ) {
			return new WP_Error( 'virelo_configuration', __( 'Select a model and save credentials for this connection.', 'virelo-shopping-assistant' ) );
		}
		if ( Virelo_Installer::is_blocked_url( $url ) ) {
			return new WP_Error( 'virelo_blocked_url', __( 'An HTTPS public API endpoint is required.', 'virelo-shopping-assistant' ) );
		}
		$json = wp_json_encode( $body );
		// UTF-8 byte length is a conservative input-token reservation, not a bill estimate.
		$reservation = Virelo_Guard::reserve_ai( strlen( $json ) + (int) ( $body['max_tokens'] ?? $body['max_completion_tokens'] ?? 0 ) );
		if ( is_wp_error( $reservation ) ) {
			return $reservation;
		}
		$actual = null;
		try {
			$response = wp_safe_remote_post(
				$url,
				array(
					'timeout'             => max( 5, min( 120, (int) apply_filters( 'virelo_http_timeout', 30 ) ) ),
					'redirection'         => 0,
					'limit_response_size' => 4 * MB_IN_BYTES,
					'headers'             => array_merge(
						array(
							'Content-Type'  => 'application/json',
							'Authorization' => 'Bearer ' . $key,
						),
						$headers
					),
					'body'                => $json,
				)
			);
			if ( is_wp_error( $response ) ) {
				return new WP_Error( 'virelo_transport', __( 'The AI connection is temporarily unavailable.', 'virelo-shopping-assistant' ) );
			}
			$code = wp_remote_retrieve_response_code( $response );
			if ( $code < 200 || $code >= 300 ) {
				Virelo_Analytics::increment( 'errors' );
				return new WP_Error( 401 === $code || 403 === $code ? 'virelo_credentials' : ( 429 === $code ? 'virelo_provider_limit' : 'virelo_provider_response' ), sprintf( /* translators: %d: HTTP response code. */ __( 'The provider returned HTTP %d. Check the connection and model in Settings.', 'virelo-shopping-assistant' ), $code ) );
			}
			$data = json_decode( wp_remote_retrieve_body( $response ), true );
			if ( ! is_array( $data ) ) {
				return new WP_Error( 'virelo_invalid_json', __( 'The provider returned an invalid response.', 'virelo-shopping-assistant' ) );
			}
			if ( isset( $data['usage']['total_tokens'] ) ) {
				$actual = absint( $data['usage']['total_tokens'] );
			} elseif ( isset( $data['usage']['input_tokens'], $data['usage']['output_tokens'] ) ) {
				$actual = absint( $data['usage']['input_tokens'] ) + absint( $data['usage']['output_tokens'] );
			}
				return $data;
		} finally {
			Virelo_Guard::settle_ai( $reservation, $actual );
		}
	}
	/**
	 * Decode.
	 *
	 * @param mixed $content Content.
	 *
	 * @return mixed Service result.
	 */
	protected function decode( $content ) {
		if ( ! is_string( $content ) || strlen( $content ) > 32768 ) {
			return new WP_Error( 'virelo_invalid_json', __( 'The AI answer could not be validated.', 'virelo-shopping-assistant' ) );
		}
		$content = preg_replace( '/^```(?:json)?\s*|\s*```$/i', '', trim( $content ) );
		$data    = json_decode( $content, true, 16 );
		return is_array( $data ) && ! array_is_list( $data ) ? $data : new WP_Error( 'virelo_invalid_json', __( 'The AI answer could not be validated.', 'virelo-shopping-assistant' ) );
	}
}
