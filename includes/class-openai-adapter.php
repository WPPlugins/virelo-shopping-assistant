<?php
/**
 * OpenAI-compatible protocol adapter.
 *
 * @package Virelo
 */

defined( 'ABSPATH' ) || exit;
/**
 * Implements the OpenAI-compatible chat and embedding protocol.
 */
class Virelo_Openai_Adapter extends Virelo_Provider_Adapter {

	/**
	 * Chat.
	 *
	 * @param array $messages Messages.
	 *
	 * @return mixed Service result.
	 */
	public function chat( array $messages ) {
		$model = $this->connection['model'];
		$body  = array(
			'model'    => $model,
			'messages' => $messages,
		);
		$body[ 'openai' === $this->connection['provider'] ? 'max_completion_tokens' : 'max_tokens' ] = 1024;
		if ( '1' === Virelo_Settings::get( 'structured_output' ) ) {
			$body['response_format'] = array( 'type' => 'json_object' );
		}
		$data = $this->post( '/chat/completions', $body );
		return is_wp_error( $data ) ? $data : $this->decode( $data['choices'][0]['message']['content'] ?? null );
	}
	/**
	 * Embeddings.
	 *
	 * @param array $texts Texts.
	 *
	 * @return mixed Service result.
	 */
	public function embeddings( array $texts ) {
		$data = $this->post(
			'/embeddings',
			array(
				'model' => $this->connection['model'],
				'input' => $texts,
			)
		);
		if ( is_wp_error( $data ) ) {
			return $data;
		}
		$out = array();
		foreach ( $data['data'] ?? array() as $row ) {
			if ( ! isset( $row['index'], $row['embedding'] ) || ! is_int( $row['index'] ) || ! Virelo_Http_Client::valid_vector( $row['embedding'] ) || isset( $out[ $row['index'] ] ) ) {
				return new WP_Error( 'virelo_embedding', __( 'Invalid embedding response.', 'virelo-shopping-assistant' ) );
			}
			$out[ $row['index'] ] = $row['embedding'];
		}
		ksort( $out );
		if ( array_keys( $out ) !== range( 0, count( $texts ) - 1 ) ) {
			return new WP_Error( 'virelo_embedding', __( 'The embedding response was incomplete.', 'virelo-shopping-assistant' ) );
		}
		return array_values( $out );
	}
}
