<?php
/**
 * Frontend widgets: floating, panel, search bar, button + shortcode/block.
 *
 * @package Virelo
 */

defined( 'ABSPATH' ) || exit;

/**
 * Enqueues and mounts storefront assistant UI variants.
 */
class Virelo_Widget {

	/**
	 * Whether assets were enqueued this request.
	 *
	 * @var bool
	 */
	private static $enqueued = false;

	/**
	 * Allowed widget layout types.
	 *
	 * @return string[]
	 */
	public static function types(): array {
		return array( 'floating', 'panel', 'search', 'button' );
	}

	/**
	 * Hook frontend assets.
	 */
	public static function init(): void {
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'maybe_enqueue' ) );
		add_action( 'wp_footer', array( __CLASS__, 'render_floating_root' ) );
		add_action( 'wp_body_open', array( __CLASS__, 'maybe_auto_insert_search' ), 20 );
		add_shortcode( 'virelo', array( __CLASS__, 'shortcode' ) );
		add_action( 'init', array( __CLASS__, 'register_block' ) );
	}

	/**
	 * Register Gutenberg block with layout attribute.
	 */
	public static function register_block(): void {
		if ( ! function_exists( 'register_block_type' ) ) {
			return;
		}

		$block_dir = VIRELO_PLUGIN_DIR . 'blocks/virelo-assistant';
		if ( ! file_exists( $block_dir . '/block.json' ) ) {
			return;
		}

		wp_register_script(
			'virelo-assistant-editor',
			VIRELO_PLUGIN_URL . 'blocks/virelo-assistant/editor.js',
			array( 'wp-blocks', 'wp-element', 'wp-block-editor', 'wp-components', 'wp-i18n' ),
			VIRELO_VERSION,
			true
		);

		register_block_type(
			$block_dir,
			array(
				'editor_script'   => 'virelo-assistant-editor',
				'render_callback' => array( __CLASS__, 'render_block' ),
				'attributes'      => array(
					'type'  => array(
						'type'    => 'string',
						'default' => 'panel',
					),
					'label' => array(
						'type'    => 'string',
						'default' => '',
					),
					'align' => array(
						'type' => 'string',
					),
				),
			)
		);
	}

	/**
	 * Whether floating launcher should show (site-wide).
	 *
	 * @return bool
	 */
	private static function show_floating(): bool {
		if ( is_admin() || ! self::widgets_enabled() ) {
			return false;
		}
		return '1' === (string) Virelo_Settings::get( 'show_floating', '1' );
	}

	/**
	 * Master enable switch.
	 *
	 * @return bool
	 */
	private static function widgets_enabled(): bool {
		return '1' === (string) Virelo_Settings::get( 'widget_enabled', '1' );
	}

	/**
	 * Enqueue when floating or auto-insert is on.
	 */
	public static function maybe_enqueue(): void {
		if ( is_admin() || ! self::widgets_enabled() ) {
			return;
		}
		$auto = (string) Virelo_Settings::get( 'auto_search_location', 'none' );
		if ( self::show_floating() || ( 'none' !== $auto && '' !== $auto ) ) {
			self::ensure_assets();
			return;
		}

		global $post;
		if ( $post instanceof WP_Post ) {
			$content = (string) $post->post_content;
			if ( has_shortcode( $content, 'virelo' ) ) {
				self::ensure_assets();
				return;
			}
			if ( function_exists( 'has_block' ) && has_block( 'virelo/assistant', $post ) ) {
				self::ensure_assets();
			}
		}
	}

	/**
	 * Ensure CSS/JS are loaded once.
	 */
	public static function ensure_assets(): void {
		if ( self::$enqueued ) {
			return;
		}
		self::$enqueued = true;

		$title = (string) Virelo_Settings::get( 'widget_title', '' );
		if ( '' === $title ) {
			$title = __( 'Virelo', 'virelo-shopping-assistant' );
		}

		wp_enqueue_style(
			'virelo-widget',
			VIRELO_PLUGIN_URL . 'assets/css/widget.css',
			array(),
			VIRELO_VERSION
		);

		$accent = (string) Virelo_Settings::get( 'accent_color', '#0d9488' );
		wp_add_inline_style( 'virelo-widget', ':root{--virelo-accent:' . esc_attr( $accent ) . ';}' );

		wp_enqueue_script(
			'virelo-widget',
			VIRELO_PLUGIN_URL . 'assets/js/widget.js',
			array(),
			VIRELO_VERSION,
			true
		);

		$symbol = function_exists( 'get_woocommerce_currency_symbol' ) ? get_woocommerce_currency_symbol() : '$';

		wp_localize_script(
			'virelo-widget',
			'vireloWidget',
			array(
				'restUrl'      => esc_url_raw( rest_url( 'virelo/v1/query' ) ),
				'clickUrl'     => esc_url_raw( rest_url( 'virelo/v1/click' ) ),
				'ajaxUrl'      => esc_url_raw( home_url( '/' ) ),
				'cartNonce'    => wp_create_nonce( 'wc_store_api' ),
				'nonce'        => wp_create_nonce( 'wp_rest' ),
				'currency'     => $symbol,
				'showBranding' => '1' === (string) Virelo_Settings::get( 'show_branding', '0' ),
				'accent'       => $accent,
				'suggestions'  => array(
					/* translators: %s: currency symbol */
					sprintf( __( 'Under %s50', 'virelo-shopping-assistant' ), $symbol ),
					__( 'Gift ideas', 'virelo-shopping-assistant' ),
					__( 'Bestsellers', 'virelo-shopping-assistant' ),
					__( 'Something new', 'virelo-shopping-assistant' ),
				),
				'i18n'         => array(
					'title'             => $title,
					'placeholder'       => __( 'Describe what you are looking for…', 'virelo-shopping-assistant' ),
					'searchPlaceholder' => __( 'Ask Virelo — e.g. rain jacket under $80', 'virelo-shopping-assistant' ),
					'send'              => __( 'Send', 'virelo-shopping-assistant' ),
					'search'            => __( 'Search', 'virelo-shopping-assistant' ),
					'askAi'             => __( 'Ask Virelo', 'virelo-shopping-assistant' ),
					'empty'             => __( 'Tell me what you need — budget, occasion, or style. Tap a suggestion or type your own.', 'virelo-shopping-assistant' ),
					'error'             => __( 'Something went wrong. Please try again.', 'virelo-shopping-assistant' ),
					'thinking'          => __( 'Searching the catalog…', 'virelo-shopping-assistant' ),
					'openLabel'         => __( 'Open Virelo', 'virelo-shopping-assistant' ),
					'closeLabel'        => __( 'Close Virelo', 'virelo-shopping-assistant' ),
					'poweredBy'         => __( 'Powered by Virelo', 'virelo-shopping-assistant' ),
					'voice'             => __( 'Voice input', 'virelo-shopping-assistant' ),
					'listening'         => __( 'Listening…', 'virelo-shopping-assistant' ),
					'addToCart'         => __( 'Add to cart', 'virelo-shopping-assistant' ),
					'adding'            => __( 'Adding…', 'virelo-shopping-assistant' ),
					'added'             => __( 'Added to cart', 'virelo-shopping-assistant' ),
					'viewProduct'       => __( 'View product', 'virelo-shopping-assistant' ),
					'cartError'         => __( 'Could not add to cart. Open the product page instead.', 'virelo-shopping-assistant' ),
					/* translators: %s: currency symbol */
					'chipUnder'         => sprintf( __( 'Under %s50', 'virelo-shopping-assistant' ), $symbol ),
					'chipGift'          => __( 'Gift ideas', 'virelo-shopping-assistant' ),
					'chipPopular'       => __( 'Bestsellers', 'virelo-shopping-assistant' ),
					'chipNew'           => __( 'Something new', 'virelo-shopping-assistant' ),
				),
			)
		);
	}

	/**
	 * Site-wide floating launcher.
	 */
	public static function render_floating_root(): void {
		if ( ! self::show_floating() ) {
			return;
		}
		self::ensure_assets();
		echo '<div id="virelo-assistant-root" class="virelo-root" data-virelo-mode="floating"></div>';
	}

	/**
	 * Optional auto-insert of search bar (hero / top of page).
	 */
	public static function maybe_auto_insert_search(): void {
		if ( is_admin() || ! self::widgets_enabled() ) {
			return;
		}
		$loc = (string) Virelo_Settings::get( 'auto_search_location', 'none' );
		if ( 'body_open' !== $loc ) {
			return;
		}
		echo self::render_mount( 'search', array( 'class' => 'virelo-auto-search' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
	}

	/**
	 * Shortcode: [virelo type="search|button|panel|floating" label="..." class="..."]
	 *
	 * @param array|string $atts Attributes.
	 * @return string
	 */
	public static function shortcode( $atts = array() ): string {
		if ( ! self::widgets_enabled() ) {
			return '';
		}

		$atts = shortcode_atts(
			array(
				'type'  => 'panel',
				'label' => '',
				'class' => '',
			),
			is_array( $atts ) ? $atts : array(),
			'virelo'
		);

		$type = sanitize_key( $atts['type'] );
		if ( ! in_array( $type, self::types(), true ) ) {
			$type = 'panel';
		}

		return self::render_mount(
			$type,
			array(
				'label' => sanitize_text_field( $atts['label'] ),
				'class' => sanitize_html_class( $atts['class'] ),
			)
		);
	}

	/**
	 * Dynamic block render.
	 *
	 * @param array $attributes Block attrs.
	 * @return string
	 */
	public static function render_block( $attributes = array() ): string {
		$type  = isset( $attributes['type'] ) ? sanitize_key( $attributes['type'] ) : 'panel';
		$label = isset( $attributes['label'] ) ? sanitize_text_field( $attributes['label'] ) : '';
		return self::shortcode(
			array(
				'type'  => $type,
				'label' => $label,
			)
		);
	}

	/**
	 * Markup for a widget mount point.
	 *
	 * @param string $type Mode.
	 * @param array  $args Extra: label, class.
	 * @return string
	 */
	public static function render_mount( string $type, array $args = array() ): string {
		if ( ! self::widgets_enabled() ) {
			return '';
		}
		if ( ! in_array( $type, self::types(), true ) ) {
			$type = 'panel';
		}

		self::ensure_assets();

		$id    = 'virelo-' . $type . '-' . wp_unique_id();
		$class = 'virelo-root virelo-' . $type . '-root';
		if ( ! empty( $args['class'] ) ) {
			$class .= ' ' . $args['class'];
		}

		$label = isset( $args['label'] ) ? (string) $args['label'] : '';

		return sprintf(
			'<div id="%1$s" class="%2$s" data-virelo-mode="%3$s" data-virelo-label="%4$s"></div>',
			esc_attr( $id ),
			esc_attr( $class ),
			esc_attr( $type ),
			esc_attr( $label )
		);
	}
}
