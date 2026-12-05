<?php
/**
 * Anthropic Messages protocol adapter.
 *
 * @package Virelo
 */

defined( 'ABSPATH' ) || exit;
/**
 * Implements the Anthropic Messages protocol.
 */
class Virelo_Anthropic_Adapter extends Virelo_Provider_Adapter {

	/**
	 * Chat.
	 *
	 * @param array $messages Messages.
	 *
	 * @return mixed Service result.
	 */
	public function chat( array $messages ) {
		$system = array();
		$turns  = array();
		foreach ( $messages as $message ) {
			if ( 'system' === $message['role'] ) {
				$system[] = $message['content'];
			} else {
				$turns[] = $message;
			}
		}
		$data = $this->post(
			'/messages',
			array(
				'model'      => $this->connection['model'],
				'max_tokens' => 1024,
				'system'     => implode( "\n", $system ),
				'messages'   => $turns,
			),
			array(
				'Authorization'     => '',
				'x-api-key'         => Virelo_Settings::credential( 'chat' ),
				'anthropic-version' => '2023-06-01',
			)
		);
		if ( is_wp_error( $data ) ) {
			return $data;
		}
		$content = '';
		foreach ( $data['content'] ?? array() as $block ) {
			if ( 'text' === ( $block['type'] ?? '' ) ) {
				$content .= $block['text'];
			}
		}
		return $this->decode( $content );
	}
}
