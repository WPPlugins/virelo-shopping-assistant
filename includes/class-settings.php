<?php
/**
 * Validated configuration and connection-bound credentials.
 *
 * @package Virelo
 */

defined( 'ABSPATH' ) || exit;

/**
 * Validates settings and stores credentials against an explicit connection identity.
 */
class Virelo_Settings {

	const OPERATIONAL = array( 'widget_enabled', 'show_floating', 'widget_title', 'accent_color', 'starter_questions', 'placement_mode', 'auto_search_location' );

	/**
	 * Registers the service hooks.
	 */
	public static function init(): void {
		add_action( 'admin_menu', array( __CLASS__, 'register_menu' ) );
		add_action( 'admin_init', array( __CLASS__, 'register_settings' ) );
		add_filter(
			'option_page_capability_virelo_settings_group',
			static function () {
				return 'manage_options';
			}
		);
	}

	/**
	 * Register menu.
	 */
	public static function register_menu(): void {
		add_submenu_page( 'woocommerce', __( 'Virelo', 'virelo-shopping-assistant' ), __( 'Virelo', 'virelo-shopping-assistant' ), 'manage_woocommerce', 'virelo-settings', array( 'Virelo_Admin', 'render_page' ) );
	}

	/**
	 * Register settings.
	 */
	public static function register_settings(): void {
		register_setting(
			'virelo_settings_group',
			'virelo_settings',
			array(
				'type'              => 'array',
				'sanitize_callback' => array( __CLASS__, 'sanitize' ),
				'default'           => Virelo_Installer::default_settings(),
			)
		);
	}

	/**
	 * Get all.
	 *
	 * @return array Service result.
	 */
	public static function get_all(): array {
		return array_merge( Virelo_Installer::default_settings(), (array) get_option( 'virelo_settings', array() ) );
	}

	/**
	 * Get.
	 *
	 * @param string $key Key.
	 * @param mixed  $default Default.
	 *
	 * @return mixed Service result.
	 */
	public static function get( string $key, $default = null ) { // phpcs:ignore Universal.NamingConventions.NoReservedKeywordParameterNames.defaultFound -- Preserve the public named-argument interface.
		if ( 'api_key' === $key ) {
			return self::credential( 'chat' );
		}
		if ( 'public_api_key' === $key ) {
			return ( (array) get_option( 'virelo_secrets', array() ) )['public_api_key'] ?? '';
		}
		return self::get_all()[ $key ] ?? $default;
	}

	/**
	 * Connection.
	 *
	 * @param string $purpose Purpose.
	 * @param ?array $settings Settings.
	 *
	 * @return array Service result.
	 */
	public static function connection( string $purpose = 'chat', ?array $settings = null ): array {
		$s         = $settings ?? self::get_all();
		$embedding = 'embedding' === $purpose;
		$provider  = $s[ $embedding ? 'embedding_provider' : 'provider' ];
		$base      = $s[ $embedding ? 'embedding_api_base' : 'api_base' ];
		return array(
			'provider' => $provider,
			'base'     => untrailingslashit( $base ),
			'model'    => $s[ $embedding ? 'embedding_model' : 'chat_model' ],
		);
	}

	/**
	 * Identity.
	 *
	 * @param array $connection Connection.
	 *
	 * @return string Service result.
	 */
	public static function identity( array $connection ): string {
		return $connection['provider'] . ':' . hash( 'sha256', $connection['base'] );
	}

	/**
	 * Credential.
	 *
	 * @param string $purpose Purpose.
	 *
	 * @return string Service result.
	 */
	public static function credential( string $purpose ): string {
		$secrets = (array) get_option( 'virelo_secrets', array() );
		$id      = self::identity( self::connection( $purpose ) );
		return (string) ( $secrets['connections'][ $purpose . ':' . $id ] ?? $secrets['connections'][ $id ] ?? '' );
	}

	/**
	 * Safe.
	 *
	 * @return array Service result.
	 */
	public static function safe(): array {
		$s                      = self::get_all();
		$s['has_chat_key']      = '' !== self::credential( 'chat' );
		$s['has_embedding_key'] = '' !== self::credential( 'embedding' );
		$s['has_public_key']    = '' !== self::get( 'public_api_key' );
		if ( ! current_user_can( 'manage_options' ) ) {
			$s = array_intersect_key( $s, array_flip( self::OPERATIONAL ) );
		}
		return $s;
	}

	/**
	 * Validates an authorized partial settings update.
	 *
	 * @param mixed $input Input.
	 * @param bool  $persist_secrets Whether this is a committed update.
	 *
	 * @return array Service result.
	 */
	public static function sanitize( $input, bool $persist_secrets = true ): array {
		$s = self::get_all();
		if ( ! is_array( $input ) || ! current_user_can( 'manage_woocommerce' ) ) {
			return $s;
		}
		$admin   = current_user_can( 'manage_options' );
		$allowed = $admin ? array_keys( Virelo_Installer::default_settings() ) : self::OPERATIONAL;
		$enums   = array(
			'provider'             => Virelo_Providers::ids(),
			'embedding_provider'   => Virelo_Providers::ids(),
			'connection_mode'      => array( 'local', 'provider', 'core' ),
			'embedding_mode'       => array( 'local', 'api', 'auto' ),
			'index_mode'           => array( 'parent', 'variation' ),
			'placement_mode'       => array( 'floating', 'embedded', 'both' ),
			'auto_search_location' => array( 'none', 'body_open' ),
		);
		$limits  = array(
			'top_n'               => array( 5, 30 ),
			'prefilter_limit'     => array( 50, 1000 ),
			'rate_limit_anon'     => array( 1, 300 ),
			'rate_limit_user'     => array( 1, 600 ),
			'rate_limit_site'     => array( 1, 3000 ),
			'daily_requests'      => array( 1, 1000000 ),
			'daily_tokens'        => array( 1000, 1000000000 ),
			'concurrency'         => array( 1, 20 ),
			'analytics_retention' => array( 1, 90 ),
		);
		$flags   = array( 'widget_enabled', 'show_floating', 'show_branding', 'ai_enabled', 'voice_enabled', 'conversation_analytics', 'history_enabled', 'retain_on_uninstall', 'webhook_enabled', 'public_api_enabled', 'structured_output' );
		foreach ( $allowed as $key ) {
			if ( ! array_key_exists( $key, $input ) ) {
				continue;
			}
			$value = $input[ $key ];
			if ( in_array( $key, $flags, true ) ) {
				$s[ $key ] = in_array( $value, array( '1', 1, true ), true ) ? '1' : '0';
			} elseif ( isset( $enums[ $key ] ) ) {
				if ( in_array( $value, $enums[ $key ], true ) ) {
					$s[ $key ] = $value;
				}
			} elseif ( isset( $limits[ $key ] ) ) {
				$s[ $key ] = max( $limits[ $key ][0], min( $limits[ $key ][1], absint( $value ) ) );
			} elseif ( 'accent_color' === $key ) {
				$s[ $key ] = sanitize_hex_color( $value ) ?: '#086b60';
			} elseif ( in_array( $key, array( 'contact_url', 'api_base', 'embedding_api_base', 'webhook_url' ), true ) ) {
				$url       = esc_url_raw( (string) $value, array( 'https' ) );
				$s[ $key ] = 'contact_url' === $key || '' === $url || ! Virelo_Installer::is_blocked_url( $url ) ? $url : '';
			} elseif ( in_array( $key, array( 'knowledge_pages', 'excluded_products' ), true ) ) {
				$s[ $key ] = array_slice( array_values( array_unique( array_filter( array_map( 'absint', (array) $value ) ) ) ), 0, 200 );
			} elseif ( 'starter_questions' === $key ) {
				$s[ $key ] = array_slice(
					array_filter(
						array_map(
							static function ( $v ) {
								return mb_substr( sanitize_text_field( (string) $v ), 0, 160 );
							},
							(array) $value
						)
					),
					0,
					6
				);
			} elseif ( 'faqs' === $key ) {
				$s[ $key ] = array();
				foreach ( array_slice( (array) $value, 0, 50 ) as $faq ) {
					if ( is_array( $faq ) && ! empty( $faq['question'] ) && ! empty( $faq['answer'] ) ) {
						$s[ $key ][] = array(
							'question' => mb_substr( sanitize_text_field( $faq['question'] ), 0, 200 ),
							'answer'   => mb_substr( sanitize_textarea_field( $faq['answer'] ), 0, 3000 ),
						);
					}
				}
			} elseif ( 'similarity_threshold' === $key ) {
				$s[ $key ] = max( 0, min( 1, (float) $value ) );
			} else {
				$s[ $key ] = mb_substr( sanitize_textarea_field( (string) $value ), 0, 'synonyms' === $key ? 3000 : 200 );
			}
		}
		if ( $admin && $persist_secrets ) {
			$secrets = (array) get_option( 'virelo_secrets', array() );
			foreach ( array( 'chat', 'embedding' ) as $purpose ) {
				$c = self::connection( $purpose, $s );
				if ( 'custom' !== $c['provider'] ) {
					$c['base'] = Virelo_Providers::default_base( $c['provider'] );
					$s[ 'chat' === $purpose ? 'api_base' : 'embedding_api_base' ] = $c['base'];
				}
				$id = self::identity( $c );
				if ( ! empty( $input[ 'delete_' . $purpose . '_key' ] ) ) {
					unset( $secrets['connections'][ $purpose . ':' . $id ], $secrets['connections'][ $id ] );
				} elseif ( ! empty( $input[ $purpose . '_key' ] ) ) {
					$secrets['connections'][ $purpose . ':' . $id ] = sanitize_text_field( $input[ $purpose . '_key' ] );
				}
			}
			if ( ! empty( $input['rotate_public_key'] ) ) {
				$secrets['public_api_key'] = bin2hex( random_bytes( 32 ) );
			}
			if ( ! empty( $input['delete_public_key'] ) ) {
				unset( $secrets['public_api_key'] );
			}
			update_option( 'virelo_secrets', $secrets, false );
		}
		return $s;
	}
}
