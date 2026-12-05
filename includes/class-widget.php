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
		return '1' === (string) Virelo_Settings::get( 'show_floating', '1' ) && 'embedded' !== Virelo_Settings::get( 'placement_mode' );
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
		wp_enqueue_style( 'virelo-launcher', VIRELO_PLUGIN_URL . 'assets/css/launcher.css', array(), VIRELO_VERSION );
		wp_enqueue_script( 'virelo-widget', VIRELO_PLUGIN_URL . 'assets/js/widget.js', array(), VIRELO_VERSION, true );
		$title     = (string) Virelo_Settings::get( 'widget_title' );
		$questions = Virelo_Settings::get( 'starter_questions', array() );
		if ( ! $questions ) {
			$terms = get_terms(
				array(
					'taxonomy'   => 'product_cat',
					'hide_empty' => true,
					'number'     => 4,
					'orderby'    => 'count',
					'order'      => 'DESC',
				)
			);
			if ( ! is_wp_error( $terms ) ) {
				foreach ( $terms as $term ) {
					$questions[] = $term->name;
				}
			}
		}
		wp_localize_script(
			'virelo-widget',
			'vireloWidget',
			array(
				'url'          => rest_url( 'virelo/v1/' ),
				'bootstrapUrl' => admin_url( 'admin-ajax.php?action=virelo_bootstrap' ),
				'storeApi'     => rest_url( 'wc/store/v1/' ),
				'moduleUrl'    => VIRELO_PLUGIN_URL . 'assets/js/storefront/main.js?v=' . VIRELO_VERSION,
				'cssUrl'       => VIRELO_PLUGIN_URL . 'assets/css/widget.css?v=' . VIRELO_VERSION,
				'title'        => $title ?: get_bloginfo( 'name' ),
				'accent'       => Virelo_Settings::get( 'accent_color' ),
				'ai'           => Virelo_Http_Client::ai_ready(),
				'voice'        => '1' === Virelo_Settings::get( 'voice_enabled' ),
				'showBranding' => '1' === Virelo_Settings::get( 'show_branding' ),
				'suggestions'  => $questions,
				'privacyUrl'   => get_privacy_policy_url(),
				'contactUrl'   => Virelo_Settings::get( 'contact_url' ),
				'cartUrl'      => wc_get_cart_url(),
				'i18n'         => self::strings(),
			)
		);
	}

	/**
	 * Strings.
	 *
	 * @return array Service result.
	 */
	public static function strings(): array {
		return array(
			'open'             => __( 'Shopping assistant', 'virelo-shopping-assistant' ),
			'close'            => __( 'Close assistant', 'virelo-shopping-assistant' ),
			'hello'            => __( 'What are you looking for?', 'virelo-shopping-assistant' ),
			'intro'            => __( 'Tell me what matters: a budget, a size, or a good place to start.', 'virelo-shopping-assistant' ),
			'eyebrow'          => __( 'A LITTLE HELP FINDING IT', 'virelo-shopping-assistant' ),
			'placeholder'      => __( 'Describe what you need…', 'virelo-shopping-assistant' ),
			'send'             => __( 'Send message', 'virelo-shopping-assistant' ),
			'search'           => __( 'Search', 'virelo-shopping-assistant' ),
			'privacy'          => __( 'Privacy', 'virelo-shopping-assistant' ),
			'contact'          => __( 'Contact the store', 'virelo-shopping-assistant' ),
			'ai'               => __( 'AI assisted · Live store facts', 'virelo-shopping-assistant' ),
			'local'            => __( 'Local catalog search', 'virelo-shopping-assistant' ),
			'disclosure'       => __( 'AI can make mistakes. Product prices and availability are checked against this store.', 'virelo-shopping-assistant' ),
			'loading'          => __( 'Searching the store…', 'virelo-shopping-assistant' ),
			'error'            => __( 'The request failed. Please try again.', 'virelo-shopping-assistant' ),
			'retry'            => __( 'Try again', 'virelo-shopping-assistant' ),
			'cancel'           => __( 'Stop waiting', 'virelo-shopping-assistant' ),
			'cancelled'        => __( 'Stopped waiting for that answer.', 'virelo-shopping-assistant' ),
			'fallback'         => __( 'AI is unavailable right now. These are local catalog matches.', 'virelo-shopping-assistant' ),
			'preferences'      => __( 'Your preferences', 'virelo-shopping-assistant' ),
			'removePreference' => __( 'Remove preference', 'virelo-shopping-assistant' ),
			'reset'            => __( 'Delete conversation', 'virelo-shopping-assistant' ),
			'resetConfirm'     => __( 'Delete this conversation and its saved activity?', 'virelo-shopping-assistant' ),
			'deleted'          => __( 'Conversation deleted.', 'virelo-shopping-assistant' ),
			'compare'          => __( 'Compare', 'virelo-shopping-assistant' ),
			'compareLimit'     => __( 'Compare up to three products. Remove one to add another.', 'virelo-shopping-assistant' ),
			'comparison'       => __( 'Product comparison', 'virelo-shopping-assistant' ),
			'clear'            => __( 'Clear selection', 'virelo-shopping-assistant' ),
			'missing'          => __( 'Not provided', 'virelo-shopping-assistant' ),
			'price'            => __( 'Price', 'virelo-shopping-assistant' ),
			'stock'            => __( 'Availability', 'virelo-shopping-assistant' ),
			'instock'          => __( 'In stock', 'virelo-shopping-assistant' ),
			'onbackorder'      => __( 'Available on backorder', 'virelo-shopping-assistant' ),
			'viewProduct'      => __( 'View product', 'virelo-shopping-assistant' ),
			'add'              => __( 'Add to cart', 'virelo-shopping-assistant' ),
			'added'            => __( 'Added to cart', 'virelo-shopping-assistant' ),
			'adding'           => __( 'Adding…', 'virelo-shopping-assistant' ),
			'cartError'        => __( 'The cart could not be updated. Check the product page or try again.', 'virelo-shopping-assistant' ),
			'cart'             => __( 'Your cart', 'virelo-shopping-assistant' ),
			'viewCart'         => __( 'View cart', 'virelo-shopping-assistant' ),
			'emptyCart'        => __( 'Your cart is empty.', 'virelo-shopping-assistant' ),
			'quantity'         => __( 'Quantity', 'virelo-shopping-assistant' ),
			'update'           => __( 'Update quantity', 'virelo-shopping-assistant' ),
			'remove'           => __( 'Remove', 'virelo-shopping-assistant' ),
			'updated'          => __( 'Cart updated', 'virelo-shopping-assistant' ),
			'options'          => __( 'Choose a variation', 'virelo-shopping-assistant' ),
			'choose'           => __( 'Select an option', 'virelo-shopping-assistant' ),
			'variantsLimit'    => __( 'For all options, open the product page.', 'virelo-shopping-assistant' ),
			'source'           => __( 'Store source', 'virelo-shopping-assistant' ),
			'voice'            => __( 'Use voice input', 'virelo-shopping-assistant' ),
			'voiceDisclosure'  => __( 'Voice input may send audio to your browser vendor. Continue?', 'virelo-shopping-assistant' ),
			'listening'        => __( 'Listening…', 'virelo-shopping-assistant' ),
			'powered'          => __( 'Powered by Virelo', 'virelo-shopping-assistant' ),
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
