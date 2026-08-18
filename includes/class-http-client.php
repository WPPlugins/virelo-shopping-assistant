<?php
/**
 * Multi-provider AI client (OpenAI, Claude, Gemini, LongCat, OpenRouter).
 *
 * @package Virelo
 */

defined( 'ABSPATH' ) || exit;

/**
 * HTTP wrapper for embeddings + chat completions across providers.
 */
class Virelo_Http_Client {

	/**
	 * Current provider ID.
	 *
	 * @return string
	 */
	public static function provider(): string {
		$p = (string) Virelo_Settings::get( 'provider', 'openai' );
		return in_array( $p, Virelo_Providers::ids(), true ) ? $p : 'openai';
	}

	/**
	 * Resolve chat/embeddings API base URL.
	 *
	 * @return string
	 */
	public static function api_base(): string {
		$provider = self::provider();
		$custom   = trim( (string) Virelo_Settings::get( 'api_base', '' ) );
		$preset   = Virelo_Providers::default_base( $provider );

		if ( 'custom' === $provider ) {
			$base = $custom ?: 'https://api.openai.com/v1';
		} elseif ( $custom ) {
			$base = $custom;
		} else {
			$base = $preset ?: 'https://api.openai.com/v1';
		}

		$base = untrailingslashit( $base );

		// Anthropic base already ends with /v1.
		if ( 'claude' === $provider ) {
			if ( ! preg_match( '#/v1$#', $base ) ) {
				$base .= '/v1';
			}
			return $base;
		}

		// Gemini OpenAI-compat base is .../v1beta/openai (no trailing /v1).
		if ( 'gemini' === $provider ) {
			return $base;
		}

		// LongCat (and similar): docs SDK base is .../openai; our client appends /chat/completions,
		// so normalize to .../openai/v1 → https://api.longcat.chat/openai/v1/chat/completions.
		if ( 'longcat' === $provider || false !== strpos( $base, '/openai' ) ) {
			if ( preg_match( '#/openai$#', $base ) ) {
				$base .= '/v1';
			} elseif ( ! preg_match( '#/v1$#', $base ) && false === strpos( $base, '/v1beta' ) ) {
				$base .= '/v1';
			}
			return $base;
		}

		if ( ! preg_match( '#/v1$#', $base ) ) {
			$base .= '/v1';
		}

		return $base;
	}

	/**
	 * Whether embeddings should use the local hasher.
	 *
	 * @return bool
	 */
	public static function use_local_embeddings(): bool {
		$mode = (string) Virelo_Settings::get( 'embedding_mode', 'auto' );
		if ( 'local' === $mode ) {
			return true;
		}
		if ( 'api' === $mode ) {
			return false;
		}
		return Virelo_Providers::prefers_local_embeddings( self::provider() );
	}

	/**
	 * Create an embedding vector for the given text.
	 *
	 * @param string $text Input text.
	 * @return array|WP_Error
	 */
	public static function embed( string $text ) {
		$text = wp_strip_all_tags( $text );
		$text = trim( preg_replace( '/\s+/', ' ', $text ) ?? '' );

		if ( '' === $text ) {
			return new WP_Error( 'virelo_empty_text', __( 'Cannot embed empty text.', 'virelo-shopping-assistant' ) );
		}

		if ( self::use_local_embeddings() ) {
			$vec = Virelo_Local_Embeddings::embed( $text );
			return $vec;
		}


		$api_key = Virelo_Settings::get( 'api_key' );
		if ( empty( $api_key ) ) {
			return new WP_Error( 'virelo_no_api_key', __( 'API key is not configured.', 'virelo-shopping-assistant' ) );
		}

		$model = Virelo_Settings::get( 'embedding_model', 'text-embedding-3-small' );

		$response = self::request_openai(
			'/embeddings',
			array(
				'model' => $model,
				'input' => $text,
			)
		);

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		if ( empty( $response['data'][0]['embedding'] ) || ! is_array( $response['data'][0]['embedding'] ) ) {
			return new WP_Error( 'virelo_bad_embedding', __( 'Unexpected embedding response from the API.', 'virelo-shopping-assistant' ) );
		}

		return array_map( 'floatval', $response['data'][0]['embedding'] );
	}

	/**
	 * Batch-embed multiple texts.
	 *
	 * @param string[] $texts Texts.
	 * @return array|WP_Error
	 */
	public static function embed_batch( array $texts ) {
		$clean = array();
		foreach ( $texts as $text ) {
			$t = wp_strip_all_tags( (string) $text );
			$t = trim( preg_replace( '/\s+/', ' ', $t ) ?? '' );
			$clean[] = '' === $t ? ' ' : $t;
		}

		$n       = max( 1, count( $clean ) );

		if ( self::use_local_embeddings() ) {
			$out = Virelo_Local_Embeddings::embed_batch( $clean );
			return $out;
		}

		$api_key = Virelo_Settings::get( 'api_key' );
		if ( empty( $api_key ) ) {
			return new WP_Error( 'virelo_no_api_key', __( 'API key is not configured.', 'virelo-shopping-assistant' ) );
		}

		$model = Virelo_Settings::get( 'embedding_model', 'text-embedding-3-small' );

		$response = self::request_openai(
			'/embeddings',
			array(
				'model' => $model,
				'input' => $clean,
			)
		);

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		if ( empty( $response['data'] ) || ! is_array( $response['data'] ) ) {
			return new WP_Error( 'virelo_bad_embedding', __( 'Unexpected embedding response from the API.', 'virelo-shopping-assistant' ) );
		}

		usort(
			$response['data'],
			static function ( $a, $b ) {
				return ( $a['index'] ?? 0 ) <=> ( $b['index'] ?? 0 );
			}
		);

		$out = array();
		foreach ( $response['data'] as $row ) {
			$out[] = array_map( 'floatval', $row['embedding'] ?? array() );
		}

		return $out;
	}

	/**
	 * Chat completion that expects JSON object output.
	 *
	 * Prefers the WordPress AI Client (WP 7.0+) when available; otherwise uses
	 * the merchant-configured HTTP provider from Virelo_Providers.
	 *
	 * @param array $messages OpenAI-style messages.
	 * @return array|WP_Error
	 */
	public static function chat_json( array $messages ) {
		if ( function_exists( 'wp_ai_client_prompt' ) ) {
			$via_core = self::chat_json_wp_ai_client( $messages );
			if ( ! is_wp_error( $via_core ) ) {
				return $via_core;
			}
			// Fall through to HTTP provider if connectors are unavailable.
			if ( 'virelo_ai_client_unavailable' !== $via_core->get_error_code() ) {
				return $via_core;
			}
		}

		$api_key = Virelo_Settings::get( 'api_key' );
		if ( empty( $api_key ) ) {
			return new WP_Error( 'virelo_no_api_key', __( 'API key is not configured.', 'virelo-shopping-assistant' ) );
		}

		$provider = self::provider();
		$meta     = Virelo_Providers::get( $provider );

		if ( 'anthropic' === ( $meta['api_style'] ?? '' ) ) {
			return self::chat_json_anthropic( $messages );
		}

		return self::chat_json_openai( $messages, $provider );
	}

	/**
	 * Generate JSON chat via WordPress AI Client connectors.
	 *
	 * @param array $messages OpenAI-style messages.
	 * @return array|WP_Error
	 */
	private static function chat_json_wp_ai_client( array $messages ) {
		$system_parts = array();
		$user_parts   = array();

		foreach ( $messages as $msg ) {
			$role = (string) ( $msg['role'] ?? 'user' );
			$text = (string) ( $msg['content'] ?? '' );
			if ( '' === $text ) {
				continue;
			}
			if ( 'system' === $role ) {
				$system_parts[] = $text;
				continue;
			}
			$prefix       = ( 'assistant' === $role ) ? 'Assistant: ' : 'User: ';
			$user_parts[] = $prefix . $text;
		}

		if ( empty( $user_parts ) ) {
			return new WP_Error( 'virelo_empty_chat', __( 'No messages to send.', 'virelo-shopping-assistant' ) );
		}

		$system_parts[] = 'Respond with a single valid JSON object only. No markdown fences, no extra text.';

		try {
			$builder = wp_ai_client_prompt( implode( "\n\n", $user_parts ) );
			if ( is_object( $builder ) && method_exists( $builder, 'using_system_instruction' ) ) {
				$builder = $builder->using_system_instruction( implode( "\n\n", $system_parts ) );
			}
			if ( is_object( $builder ) && method_exists( $builder, 'using_temperature' ) ) {
				$builder = $builder->using_temperature( 0.2 );
			}
			if ( ! is_object( $builder ) || ! method_exists( $builder, 'generate_text' ) ) {
				return new WP_Error( 'virelo_ai_client_unavailable', __( 'WordPress AI Client is not ready.', 'virelo-shopping-assistant' ) );
			}
			$content = $builder->generate_text();
		} catch ( \Exception $e ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found
			return new WP_Error( 'virelo_ai_client_unavailable', __( 'WordPress AI Client is not ready.', 'virelo-shopping-assistant' ) );
		}

		if ( is_wp_error( $content ) ) {
			return new WP_Error( 'virelo_ai_client_unavailable', $content->get_error_message() );
		}
		if ( ! is_string( $content ) || '' === $content ) {
			return new WP_Error( 'virelo_empty_chat', __( 'Empty chat response from the API.', 'virelo-shopping-assistant' ) );
		}

		$decoded = self::parse_json_content( $content );
		if ( null === $decoded ) {
			return new WP_Error( 'virelo_invalid_json', __( 'Chat response was not valid JSON.', 'virelo-shopping-assistant' ) );
		}

		return $decoded;
	}

	/**
	 * OpenAI-compatible chat JSON.
	 *
	 * @param array  $messages Messages.
	 * @param string $provider Provider ID.
	 * @return array|WP_Error
	 */
	private static function chat_json_openai( array $messages, string $provider ) {
		$model = Virelo_Settings::get( 'chat_model', 'gpt-4o-mini' );

		$body = array(
			'model'       => $model,
			'messages'    => $messages,
			'temperature' => 0.2,
			'max_tokens'  => 2048,
		);

		if ( in_array( $provider, array( 'openai', 'openrouter', 'custom' ), true ) ) {
			$body['response_format'] = array( 'type' => 'json_object' );
		} else {
			array_unshift(
				$messages,
				array(
					'role'    => 'system',
					'content' => 'Respond with a single valid JSON object only. No markdown fences, no extra text.',
				)
			);
			$body['messages'] = $messages;
		}

		$response = self::request_openai( '/chat/completions', $body );
		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$content = $response['choices'][0]['message']['content'] ?? '';
		if ( ! is_string( $content ) || '' === $content ) {
			return new WP_Error( 'virelo_empty_chat', __( 'Empty chat response from the API.', 'virelo-shopping-assistant' ) );
		}

		$decoded = self::parse_json_content( $content );
		if ( null === $decoded ) {
			return new WP_Error( 'virelo_invalid_json', __( 'Chat response was not valid JSON.', 'virelo-shopping-assistant' ) );
		}

		return $decoded;
	}

	/**
	 * Anthropic Messages API chat JSON.
	 *
	 * @param array $messages OpenAI-style messages.
	 * @return array|WP_Error
	 */
	private static function chat_json_anthropic( array $messages ) {
		$model  = Virelo_Settings::get( 'chat_model', 'claude-sonnet-4-5' );
		$system = 'Respond with a single valid JSON object only. No markdown fences, no extra text.';
		$anth   = array();

		foreach ( $messages as $msg ) {
			$role = $msg['role'] ?? 'user';
			$text = (string) ( $msg['content'] ?? '' );
			if ( 'system' === $role ) {
				$system .= "\n\n" . $text;
				continue;
			}
			if ( 'assistant' !== $role ) {
				$role = 'user';
			}
			$anth[] = array(
				'role'    => $role,
				'content' => $text,
			);
		}

		if ( empty( $anth ) ) {
			return new WP_Error( 'virelo_empty_chat', __( 'No messages to send.', 'virelo-shopping-assistant' ) );
		}

		$body = array(
			'model'      => $model,
			'max_tokens' => 2048,
			'system'     => $system,
			'messages'   => $anth,
		);

		$response = self::request_anthropic( '/messages', $body );
		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$content = '';
		if ( ! empty( $response['content'] ) && is_array( $response['content'] ) ) {
			foreach ( $response['content'] as $block ) {
				if ( ( $block['type'] ?? '' ) === 'text' ) {
					$content .= (string) ( $block['text'] ?? '' );
				}
			}
		}

		if ( '' === $content ) {
			return new WP_Error( 'virelo_empty_chat', __( 'Empty chat response from the API.', 'virelo-shopping-assistant' ) );
		}

		$decoded = self::parse_json_content( $content );
		if ( null === $decoded ) {
			return new WP_Error( 'virelo_invalid_json', __( 'Chat response was not valid JSON.', 'virelo-shopping-assistant' ) );
		}

		return $decoded;
	}

	/**
	 * Extract JSON object from model content.
	 *
	 * @param string $content Raw content.
	 * @return array|null
	 */
	private static function parse_json_content( string $content ): ?array {
		$decoded = json_decode( $content, true );
		if ( is_array( $decoded ) ) {
			return $decoded;
		}

		if ( preg_match( '/\{[\s\S]*\}/', $content, $m ) ) {
			$decoded = json_decode( $m[0], true );
			if ( is_array( $decoded ) ) {
				return $decoded;
			}
		}

		return null;
	}

	/**
	 * OpenAI-compatible POST.
	 *
	 * @param string $path Path.
	 * @param array  $body Body.
	 * @return array|WP_Error
	 */
	private static function request_openai( string $path, array $body ) {
		$api_key = Virelo_Settings::get( 'api_key' );
		$url     = self::api_base() . $path;
		$headers = array(
			'Authorization' => 'Bearer ' . $api_key,
			'Content-Type'  => 'application/json',
		);

		// OpenRouter recommends these optional headers.
		if ( 'openrouter' === self::provider() ) {
			$headers['HTTP-Referer'] = home_url( '/' );
			$headers['X-Title']      = 'Virelo – Shopping Assistant for WooCommerce';
		}

		return self::http_post( $url, $headers, $body );
	}

	/**
	 * Anthropic Messages POST.
	 *
	 * @param string $path Path.
	 * @param array  $body Body.
	 * @return array|WP_Error
	 */
	private static function request_anthropic( string $path, array $body ) {
		$api_key = Virelo_Settings::get( 'api_key' );
		$url     = self::api_base() . $path;
		$headers = array(
			'x-api-key'         => $api_key,
			'anthropic-version' => '2023-06-01',
			'Content-Type'      => 'application/json',
		);

		return self::http_post( $url, $headers, $body );
	}

	/**
	 * Shared HTTP POST JSON helper.
	 *
	 * @param string $url     URL.
	 * @param array  $headers Headers.
	 * @param array  $body    Body.
	 * @return array|WP_Error
	 */
	private static function http_post( string $url, array $headers, array $body ) {
		if ( Virelo_Installer::is_blocked_url( $url ) ) {
			return new WP_Error( 'virelo_blocked_url', __( 'API base URL points to a blocked or private host.', 'virelo-shopping-assistant' ) );
		}

		/**
		 * Filter the HTTP timeout (seconds) for AI provider requests.
		 *
		 * @param int $timeout Timeout in seconds. Default 30.
		 */
		$timeout = (int) apply_filters( 'virelo_http_timeout', 30 );
		if ( $timeout < 5 ) {
			$timeout = 5;
		}
		if ( $timeout > 120 ) {
			$timeout = 120;
		}

		$http = wp_safe_remote_post(
			$url,
			array(
				'timeout' => $timeout,
				'headers' => $headers,
				'body'    => wp_json_encode( $body ),
			)
		);

		if ( is_wp_error( $http ) ) {
			return $http;
		}

		$code = (int) wp_remote_retrieve_response_code( $http );
		$raw  = wp_remote_retrieve_body( $http );
		$data = json_decode( $raw, true );

		if ( $code < 200 || $code >= 300 ) {
			$message = '';
			if ( is_array( $data ) ) {
				if ( isset( $data['error']['message'] ) ) {
					$message = (string) $data['error']['message'];
				} elseif ( isset( $data['error']['type'] ) ) {
					$message = (string) $data['error']['type'];
				} elseif ( isset( $data['message'] ) ) {
					$message = (string) $data['message'];
				}
			}
			if ( '' === $message ) {
				$message = sprintf( /* translators: %d: HTTP status */ __( 'API error (HTTP %d).', 'virelo-shopping-assistant' ), $code );
			}

			return new WP_Error( 'virelo_openai_http', $message, array( 'status' => $code ) );
		}

		if ( ! is_array( $data ) ) {
			return new WP_Error( 'virelo_openai_parse', __( 'Could not parse API response.', 'virelo-shopping-assistant' ) );
		}

		return $data;
	}
}
