<?php
/**
 * Explicit connection routing; no cross-provider fallback.
 *
 * @package Virelo
 */

defined( 'ABSPATH' ) || exit;
/**
 * Routes only to the explicitly configured provider and embedding space.
 */
class Virelo_Http_Client {

	/**
	 * Provider.
	 *
	 * @return string Service result.
	 */
	public static function provider(): string {
		return Virelo_Settings::connection()['provider'];
	}
	/**
	 * Api base.
	 *
	 * @return string Service result.
	 */
	public static function api_base(): string {
		return Virelo_Settings::connection()['base'];
	}
	/**
	 * Use local embeddings.
	 *
	 * @return bool Service result.
	 */
	public static function use_local_embeddings(): bool {
		$mode = Virelo_Settings::get( 'embedding_mode' );
		return '1' !== Virelo_Settings::get( 'ai_enabled' ) || 'local' === $mode || ( 'auto' === $mode && Virelo_Providers::prefers_local_embeddings( Virelo_Settings::get( 'embedding_provider' ) ) );
	}
	/**
	 * Ai ready.
	 *
	 * @return bool Service result.
	 */
	public static function ai_ready(): bool {
		return '1' === Virelo_Settings::get( 'ai_enabled' ) && 'local' !== Virelo_Settings::get( 'connection_mode' );
	}
	/**
	 * Adapter.
	 *
	 * @param string $purpose Purpose.
	 *
	 * @return Virelo_Provider_Adapter Service result.
	 */
	public static function adapter( string $purpose ): Virelo_Provider_Adapter {
		$c = Virelo_Settings::connection( $purpose );
		return 'anthropic' === Virelo_Providers::get( $c['provider'] )['api_style'] ? new Virelo_Anthropic_Adapter( $c, $purpose ) : new Virelo_Openai_Adapter( $c, $purpose );
	}
	/**
	 * Valid vector.
	 *
	 * @param mixed $vector Vector.
	 *
	 * @return bool Service result.
	 */
	public static function valid_vector( $vector ): bool {
		if ( ! is_array( $vector ) || ! array_is_list( $vector ) || count( $vector ) < 2 || count( $vector ) > 4096 ) {
			return false;
		}
		$norm = 0;
		foreach ( $vector as $v ) {
			if ( ! is_numeric( $v ) || ! is_finite( (float) $v ) ) {
				return false;
			} $norm += (float) $v * (float) $v;
		}
		return $norm > 0 && is_finite( $norm );
	}
	/**
	 * Space.
	 *
	 * @param int $dimensions Dimensions.
	 *
	 * @return string Service result.
	 */
	public static function space( int $dimensions = 0 ): string {
		$c = self::use_local_embeddings() ? array(
			'provider' => 'local',
			'model'    => 'lexical-v2',
			'base'     => '',
		) : Virelo_Settings::connection( 'embedding' );
		return hash( 'sha256', wp_json_encode( array( $c, $dimensions, 'catalog-text-v2' ) ) );
	}
	/**
	 * Embed.
	 *
	 * @param string $text Text.
	 *
	 * @return mixed Service result.
	 */
	public static function embed( string $text ) {
		if ( self::use_local_embeddings() ) {
			return array();
		}
		$out = self::embed_batch( array( $text ) );
		return is_wp_error( $out ) ? $out : $out[0];
	}
	/**
	 * Embed batch.
	 *
	 * @param array $texts Texts.
	 *
	 * @return mixed Service result.
	 */
	public static function embed_batch( array $texts ) {
		if ( self::use_local_embeddings() ) {
			return array_fill( 0, count( $texts ), array() );
		}
		if ( ! Virelo_Providers::get( Virelo_Settings::get( 'embedding_provider' ) )['embeddings'] ) {
			return new WP_Error( 'virelo_capability', __( 'Choose an embedding-capable provider or local search.', 'virelo-shopping-assistant' ) );
		}
		if ( 'text-embedding-004' === Virelo_Settings::get( 'embedding_model' ) ) {
			return new WP_Error( 'virelo_retired_model', __( 'This embedding model has retired. Select a replacement and rebuild the catalog.', 'virelo-shopping-assistant' ) );
		}
		$clean = array_map(
			static function ( $text ) {
				return mb_substr( trim( preg_replace( '/\s+/u', ' ', wp_strip_all_tags( $text ) ) ), 0, 8000 );
			},
			$texts
		);
		return self::adapter( 'embedding' )->embeddings( $clean );
	}
	/**
	 * Chat json.
	 *
	 * @param array $messages Messages.
	 *
	 * @return mixed Service result.
	 */
	public static function chat_json( array $messages ) {
		if ( ! self::ai_ready() ) {
			return new WP_Error( 'virelo_local_mode', __( 'Local search is active.', 'virelo-shopping-assistant' ) );
		}
		if ( 'core' === Virelo_Settings::get( 'connection_mode' ) ) {
			return self::core( $messages );
		}
		return self::adapter( 'chat' )->chat( $messages );
	}
	/**
	 * Uses an explicit WordPress connector model without provider fallback.
	 *
	 * @param array $messages Messages.
	 *
	 * @return mixed Service result.
	 */
	private static function core( array $messages ) {
		if ( ! function_exists( 'wp_ai_client_prompt' ) || ! Virelo_Settings::get( 'chat_model' ) || ! Virelo_Settings::get( 'core_provider' ) ) {
			return new WP_Error( 'virelo_ai_client_unavailable', __( 'Select a WordPress connector and a model first.', 'virelo-shopping-assistant' ) );
		}
		$reservation = Virelo_Guard::reserve_ai( strlen( wp_json_encode( $messages ) ) + 1024 );
		if ( is_wp_error( $reservation ) ) {
			return $reservation;
		}
		try {
			$system = '';
			$input  = array();
			foreach ( $messages as $m ) {
				if ( 'system' === $m['role'] ) {
					$system .= $m['content'] . "\n";
				} else {
					$input[] = $m;
				}
			}
			$builder = wp_ai_client_prompt( wp_json_encode( $input ) );
			$model   = \WordPress\AiClient\AiClient::defaultRegistry()->getProviderModel( Virelo_Settings::get( 'core_provider' ), Virelo_Settings::get( 'chat_model' ) );
			$builder = $builder->using_system_instruction( $system )->using_model( $model )->using_max_tokens( 1024 );
			if ( ! $builder->is_supported_for_text_generation() ) {
				return new WP_Error( 'virelo_ai_client_unavailable', __( 'This WordPress connector cannot generate text.', 'virelo-shopping-assistant' ) );
			}
			$result = $builder->generate_text();
			if ( is_wp_error( $result ) ) {
				return new WP_Error( 'virelo_ai_client_unavailable', __( 'The selected WordPress connector is unavailable.', 'virelo-shopping-assistant' ) );
			}
			$decoded = is_string( $result ) && strlen( $result ) <= 32768 ? json_decode( $result, true, 16 ) : null;
			return is_array( $decoded ) && ! array_is_list( $decoded ) ? $decoded : new WP_Error( 'virelo_invalid_json', __( 'The AI answer could not be validated.', 'virelo-shopping-assistant' ) );
		} catch ( Throwable $e ) {
			return new WP_Error( 'virelo_ai_client_unavailable', __( 'The selected WordPress connector is unavailable.', 'virelo-shopping-assistant' ) );
		} finally {
			Virelo_Guard::settle_ai( $reservation, null );
		}
	}
}
