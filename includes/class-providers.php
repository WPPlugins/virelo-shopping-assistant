<?php
/**
 * Provider capabilities. Model identifiers are selected by the merchant.
 *
 * @package Virelo
 */

defined( 'ABSPATH' ) || exit;
/**
 * Lists provider endpoints and protocol capabilities without choosing models.
 */
class Virelo_Providers {

	/**
	 * All.
	 *
	 * @return array Service result.
	 */
	public static function all(): array {
		return array(
			'openai'     => array(
				'label'      => 'OpenAI',
				'api_base'   => 'https://api.openai.com/v1',
				'api_style'  => 'openai',
				'embeddings' => true,
			),
			'claude'     => array(
				'label'      => 'Anthropic',
				'api_base'   => 'https://api.anthropic.com/v1',
				'api_style'  => 'anthropic',
				'embeddings' => false,
			),
			'gemini'     => array(
				'label'      => 'Google Gemini',
				'api_base'   => 'https://generativelanguage.googleapis.com/v1beta/openai',
				'api_style'  => 'openai',
				'embeddings' => true,
			),
			'longcat'    => array(
				'label'      => 'LongCat',
				'api_base'   => 'https://api.longcat.chat/openai/v1',
				'api_style'  => 'openai',
				'embeddings' => false,
			),
			'openrouter' => array(
				'label'      => 'OpenRouter',
				'api_base'   => 'https://openrouter.ai/api/v1',
				'api_style'  => 'openai',
				'embeddings' => true,
			),
			'custom'     => array(
				'label'      => __( 'Custom OpenAI-compatible service', 'virelo-shopping-assistant' ),
				'api_base'   => '',
				'api_style'  => 'openai',
				'embeddings' => true,
			),
		);
	}
	/**
	 * Ids.
	 *
	 * @return array Service result.
	 */
	public static function ids(): array {
		return array_keys( self::all() );
	}
	/**
	 * Get.
	 *
	 * @param string $id Id.
	 *
	 * @return array Service result.
	 */
	public static function get( string $id ): array {
		return self::all()[ $id ] ?? self::all()['openai'];
	}
	/**
	 * Default base.
	 *
	 * @param string $id Id.
	 *
	 * @return string Service result.
	 */
	public static function default_base( string $id ): string {
		return self::get( $id )['api_base'];
	}
	/**
	 * Prefers local embeddings.
	 *
	 * @param string $id Id.
	 *
	 * @return bool Service result.
	 */
	public static function prefers_local_embeddings( string $id ): bool {
		return ! self::get( $id )['embeddings'];
	}
}
