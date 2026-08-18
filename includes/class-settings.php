<?php
/**
 * Admin settings page.
 *
 * @package Virelo
 */

defined( 'ABSPATH' ) || exit;

/**
 * WooCommerce → Virelo settings.
 */
class Virelo_Settings {

	/**
	 * Hook admin UI.
	 */
	public static function init(): void {
		add_action( 'admin_menu', array( __CLASS__, 'register_menu' ) );
		add_action( 'admin_init', array( __CLASS__, 'register_settings' ) );
		add_action( 'admin_post_virelo_reindex', array( __CLASS__, 'handle_reindex' ) );
		add_action( 'admin_notices', array( __CLASS__, 'maybe_reindex_notice' ) );
	}

	/**
	 * Add submenu under WooCommerce (single hub for Settings / Analytics / Insights).
	 */
	public static function register_menu(): void {
		add_submenu_page(
			'woocommerce',
			__( 'Virelo', 'virelo-shopping-assistant' ),
			__( 'Virelo', 'virelo-shopping-assistant' ),
			'manage_woocommerce',
			'virelo-settings',
			array( __CLASS__, 'render_page' )
		);
	}

	/**
	 * Redirect after reindex action.
	 *
	 * @param string $status Status slug.
	 */
	private static function redirect_reindex( string $status ): void {
		wp_safe_redirect(
			Virelo_Admin::url(
				'settings',
				array(
					'virelo_reindex' => $status,
				)
			)
		);
		exit;
	}

	/**
	 * Register settings fields.
	 */
	public static function register_settings(): void {
		register_setting(
			'virelo_settings_group',
			'virelo_settings',
			array(
				'type'              => 'array',
				'sanitize_callback' => array( __CLASS__, 'sanitize' ),
				'default'           => array(),
				'capability'        => 'manage_woocommerce',
			)
		);
	}

	/**
	 * Sanitize settings array.
	 *
	 * @param array $input Raw input.
	 * @return array
	 */
	public static function sanitize( $input ): array {
		$current = self::get_all();
		$input   = is_array( $input ) ? $input : array();
		$defaults = Virelo_Installer::default_settings();

		$placement = isset( $input['placement_mode'] ) ? sanitize_key( $input['placement_mode'] ) : ( $current['placement_mode'] ?? 'both' );
		if ( ! in_array( $placement, array( 'floating', 'embedded', 'both' ), true ) ) {
			$placement = 'both';
		}

		$auto_search = isset( $input['auto_search_location'] ) ? sanitize_key( $input['auto_search_location'] ) : ( $current['auto_search_location'] ?? 'none' );
		if ( ! in_array( $auto_search, array( 'none', 'body_open' ), true ) ) {
			$auto_search = 'none';
		}

		$index_mode = isset( $input['index_mode'] ) ? sanitize_key( $input['index_mode'] ) : ( $current['index_mode'] ?? 'parent' );
		if ( ! in_array( $index_mode, array( 'parent', 'variation' ), true ) ) {
			$index_mode = 'parent';
		}

		$provider = isset( $input['provider'] ) ? sanitize_key( $input['provider'] ) : ( $current['provider'] ?? 'openai' );
		if ( ! in_array( $provider, Virelo_Providers::ids(), true ) ) {
			$provider = 'openai';
		}

		$embedding_mode = isset( $input['embedding_mode'] ) ? sanitize_key( $input['embedding_mode'] ) : ( $current['embedding_mode'] ?? 'auto' );
		if ( ! in_array( $embedding_mode, array( 'auto', 'local', 'api' ), true ) ) {
			$embedding_mode = 'auto';
		}

		$meta     = Virelo_Providers::get( $provider );
		$api_base = isset( $input['api_base'] ) ? esc_url_raw( trim( (string) $input['api_base'] ) ) : ( $current['api_base'] ?? '' );

		// When provider changes / base empty, apply preset base (except custom).
		$prev_provider = (string) ( $current['provider'] ?? '' );
		if ( 'custom' !== $provider ) {
			$preset = Virelo_Providers::default_base( $provider );
			if ( '' === $api_base || $provider !== $prev_provider ) {
				$api_base = $preset;
			}
		}

		$chat_model = isset( $input['chat_model'] ) ? sanitize_text_field( $input['chat_model'] ) : ( $current['chat_model'] ?? '' );
		if ( '' === $chat_model && ! empty( $meta['default_chat'] ) ) {
			$chat_model = $meta['default_chat'];
		}

		$embedding_model = isset( $input['embedding_model'] ) ? sanitize_text_field( $input['embedding_model'] ) : ( $current['embedding_model'] ?? '' );
		if ( '' === $embedding_model && ! empty( $meta['default_embedding'] ) ) {
			$embedding_model = $meta['default_embedding'];
		}

		$submitted_key = isset( $input['api_key'] ) ? sanitize_text_field( (string) $input['api_key'] ) : '';
		$api_key       = '' !== $submitted_key ? $submitted_key : (string) ( $current['api_key'] ?? '' );

		$webhook = (string) ( $current['webhook_url'] ?? '' );
		if ( $webhook && Virelo_Installer::is_blocked_url( $webhook ) ) {
			$webhook = '';
		}
		if ( $api_base && Virelo_Installer::is_blocked_url( $api_base ) ) {
			$api_base = '';
		}

		$rate_limit_anon = isset( $input['rate_limit_anon'] )
			? max( 1, min( 300, absint( $input['rate_limit_anon'] ) ) )
			: max( 1, min( 300, (int) ( $current['rate_limit_anon'] ?? 20 ) ) );

		$rate_limit_user = isset( $input['rate_limit_user'] )
			? max( 1, min( 600, absint( $input['rate_limit_user'] ) ) )
			: max( 1, min( 600, (int) ( $current['rate_limit_user'] ?? 60 ) ) );

		if ( isset( $input['rate_limit_per_min'] ) ) {
			$rate_limit_per_min = max( 1, min( 300, absint( $input['rate_limit_per_min'] ) ) );
		} else {
			$rate_limit_per_min = $rate_limit_anon;
		}

		$out = array(
			'provider'             => $provider,
			'api_base'             => $api_base,
			'embedding_mode'       => $embedding_mode,
			'embedding_model'      => $embedding_model,
			'chat_model'           => $chat_model,
			'widget_enabled'       => ! empty( $input['widget_enabled'] ) ? '1' : '0',
			'show_floating'        => ! empty( $input['show_floating'] ) ? '1' : '0',
			'auto_search_location' => $auto_search,
			'placement_mode'       => $placement,
			'top_n'                => isset( $input['top_n'] ) ? max( 5, min( 50, absint( $input['top_n'] ) ) ) : (int) ( $current['top_n'] ?? 20 ),
			'similarity_threshold' => isset( $input['similarity_threshold'] ) ? max( 0, min( 1, (float) $input['similarity_threshold'] ) ) : (float) ( $current['similarity_threshold'] ?? 0.25 ),
			'prefilter_limit'      => isset( $input['prefilter_limit'] ) ? max( 50, min( 1000, absint( $input['prefilter_limit'] ) ) ) : (int) ( $current['prefilter_limit'] ?? 300 ),
			'index_mode'           => $index_mode,
			'rate_limit_anon'      => $rate_limit_anon,
			'rate_limit_user'      => $rate_limit_user,
			'rate_limit_per_min'   => $rate_limit_per_min,
			'show_branding'        => ! empty( $input['show_branding'] ) ? '1' : '0',
			'widget_title'         => isset( $input['widget_title'] ) ? sanitize_text_field( $input['widget_title'] ) : ( $current['widget_title'] ?? '' ),
			'accent_color'         => isset( $input['accent_color'] ) ? sanitize_hex_color( $input['accent_color'] ) ?: '#0d9488' : ( $current['accent_color'] ?? '#0d9488' ),
			'webhook_url'          => $webhook,
		);

		$merged = array_merge( $defaults, $out );
		foreach ( Virelo_Installer::SECRET_KEYS as $sk ) {
			unset( $merged[ $sk ] );
		}

		$secrets = array(
			'api_key'        => $api_key,
			'public_api_key' => (string) ( $current['public_api_key'] ?? '' ),
		);
		update_option( 'virelo_secrets', $secrets, false );
		Virelo_Installer::force_options_autoload_no();

		return $merged;
	}

	/**
	 * Get all settings with defaults (secrets merged for reads).
	 *
	 * @return array
	 */
	public static function get_all(): array {
		$defaults = Virelo_Installer::default_settings();
		$saved    = get_option( 'virelo_settings', array() );
		if ( ! is_array( $saved ) ) {
			$saved = array();
		}

		// Migrate opt-out hide_branding → opt-in show_branding (default off).
		if ( array_key_exists( 'hide_branding', $saved ) ) {
			unset( $saved['hide_branding'] );
			$saved['show_branding'] = '0';
			update_option( 'virelo_settings', $saved, false );
			Virelo_Installer::force_options_autoload_no();
		}

		$secrets = get_option( 'virelo_secrets', array() );
		if ( ! is_array( $secrets ) ) {
			$secrets = array();
		}
		return array_merge( $defaults, $saved, $secrets );
	}

	/**
	 * Get a single setting.
	 *
	 * @param string $key     Setting key.
	 * @param mixed  $default Fallback.
	 * @return mixed
	 */
	public static function get( string $key, $default = null ) {
		$all = self::get_all();
		return array_key_exists( $key, $all ) ? $all[ $key ] : $default;
	}

	/**
	 * Queue a full catalog reindex.
	 */
	public static function handle_reindex(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'Unauthorized', 'virelo-shopping-assistant' ) );
		}

		check_admin_referer( 'virelo_reindex' );

		if ( ! self::get( 'api_key' ) && ! Virelo_Http_Client::use_local_embeddings() ) {
			self::redirect_reindex( 'no_key' );
		}

		if ( ! function_exists( 'as_enqueue_async_action' ) ) {
			self::redirect_reindex( 'as_missing' );
		}

		$queued = Virelo_Indexer::queue_full_reindex();
		if ( ! $queued ) {
			self::redirect_reindex( 'as_missing' );
		}

		self::redirect_reindex( 'queued' );
	}

	/**
	 * Flash notice after reindex action.
	 */
	public static function maybe_reindex_notice(): void {
		if ( ! isset( $_GET['page'], $_GET['virelo_reindex'] ) || 'virelo-settings' !== $_GET['page'] ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			return;
		}

		$status = sanitize_text_field( wp_unslash( $_GET['virelo_reindex'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended

		if ( 'queued' === $status ) {
			echo '<div class="notice notice-success is-dismissible"><p>';
			echo esc_html__( 'Catalog reindex has been queued. Progress runs in the background via Action Scheduler.', 'virelo-shopping-assistant' );
			echo '</p></div>';
		} elseif ( 'no_key' === $status ) {
			echo '<div class="notice notice-error is-dismissible"><p>';
			echo esc_html__( 'Add an API key before reindexing (or use LongCat/Claude with local embeddings).', 'virelo-shopping-assistant' );
			echo '</p></div>';
		} elseif ( 'as_missing' === $status ) {
			echo '<div class="notice notice-error is-dismissible"><p>';
			echo esc_html__( 'Action Scheduler is not available. Ensure WooCommerce is active and up to date, then try again.', 'virelo-shopping-assistant' );
			echo '</p></div>';
		}
	}

	/**
	 * Render Virelo hub (settings / analytics / insights tabs).
	 */
	public static function render_page(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}

		$tab = Virelo_Admin::current_tab();

		echo '<div class="wrap virelo-admin">';
		echo '<h1>' . esc_html__( 'Virelo – Shopping Assistant for WooCommerce', 'virelo-shopping-assistant' ) . '</h1>';
		Virelo_Admin::render_tabs( $tab );

		if ( 'analytics' === $tab ) {
			Virelo_Analytics::render_page();
			echo '</div>';
			return;
		}
		if ( 'insights' === $tab ) {
			Virelo_Insights::render_page();
			echo '</div>';
			return;
		}

		self::render_settings_tab();
		echo '</div>';
	}

	/**
	 * Settings tab content.
	 */
	private static function render_settings_tab(): void {
		if ( ! class_exists( 'Virelo_Providers' ) ) {
			echo '<div class="notice notice-error"><p>';
			echo esc_html__( 'Plugin files are incomplete (providers missing). Reinstall the plugin.', 'virelo-shopping-assistant' );
			echo '</p></div>';
			return;
		}

		$settings = self::get_all();
		$count    = Virelo_Indexer::indexed_count();
		$state    = get_option( 'virelo_reindex_state', array() );
		if ( ! is_array( $state ) ) {
			$state = array();
		}
		$total = (int) ( $state['total'] ?? 0 );
		$done  = (int) ( $state['done'] ?? 0 );
		$pct   = $total > 0 ? min( 100, (int) round( ( $done / $total ) * 100 ) ) : 0;

		Virelo_Admin::render_status_strip();
		?>
		<form method="post" action="options.php">
			<?php settings_fields( 'virelo_settings_group' ); ?>

			<section class="virelo-card">
				<h2><?php esc_html_e( 'API & models', 'virelo-shopping-assistant' ); ?></h2>
				<p class="description"><?php esc_html_e( 'Connect a provider, then test before indexing.', 'virelo-shopping-assistant' ); ?></p>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="virelo_provider"><?php esc_html_e( 'AI provider', 'virelo-shopping-assistant' ); ?></label></th>
						<td>
							<select id="virelo_provider" name="virelo_settings[provider]">
								<?php foreach ( Virelo_Providers::all() as $pid => $pinfo ) : ?>
									<option value="<?php echo esc_attr( $pid ); ?>" <?php selected( $settings['provider'] ?? 'openai', $pid ); ?>><?php echo esc_html( $pinfo['label'] ); ?></option>
								<?php endforeach; ?>
							</select>
							<p class="description" id="virelo_provider_hint"><?php esc_html_e( 'Claude and LongCat use local embeddings (no embedding API). OpenAI, Gemini, and OpenRouter can use API embeddings.', 'virelo-shopping-assistant' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="virelo_api_key"><?php esc_html_e( 'API Key', 'virelo-shopping-assistant' ); ?></label></th>
						<td>
							<input type="password" class="regular-text" id="virelo_api_key" name="virelo_settings[api_key]" value="" placeholder="<?php echo $settings['api_key'] ? esc_attr__( '•••••••• (saved — leave blank to keep)', 'virelo-shopping-assistant' ) : ''; ?>" autocomplete="off" />
							<p class="description" id="virelo_key_hint"></p>
							<p>
								<button type="button" class="button button-secondary" id="virelo-test-connection"><?php esc_html_e( 'Test connection', 'virelo-shopping-assistant' ); ?></button>
								<span id="virelo-test-result" class="virelo-callout" aria-live="polite"></span>
							</p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="virelo_api_base"><?php esc_html_e( 'API base URL', 'virelo-shopping-assistant' ); ?></label></th>
						<td>
							<input type="url" class="regular-text" id="virelo_api_base" name="virelo_settings[api_base]" value="<?php echo esc_attr( $settings['api_base'] ?? '' ); ?>" />
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="virelo_chat_model"><?php esc_html_e( 'Chat model', 'virelo-shopping-assistant' ); ?></label></th>
						<td>
							<select id="virelo_chat_model_select"></select>
							<input type="text" class="regular-text" id="virelo_chat_model" name="virelo_settings[chat_model]" value="<?php echo esc_attr( $settings['chat_model'] ); ?>" style="margin-top:6px;display:block" />
							<p class="description"><?php esc_html_e( 'Pick from the list or type a custom model ID in the text field.', 'virelo-shopping-assistant' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="virelo_embedding_mode"><?php esc_html_e( 'Embeddings', 'virelo-shopping-assistant' ); ?></label></th>
						<td>
							<select id="virelo_embedding_mode" name="virelo_settings[embedding_mode]">
								<option value="auto" <?php selected( $settings['embedding_mode'] ?? 'auto', 'auto' ); ?>><?php esc_html_e( 'Auto (recommended)', 'virelo-shopping-assistant' ); ?></option>
								<option value="local" <?php selected( $settings['embedding_mode'] ?? '', 'local' ); ?>><?php esc_html_e( 'Local only', 'virelo-shopping-assistant' ); ?></option>
								<option value="api" <?php selected( $settings['embedding_mode'] ?? '', 'api' ); ?>><?php esc_html_e( 'API embeddings', 'virelo-shopping-assistant' ); ?></option>
							</select>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="virelo_embedding_model"><?php esc_html_e( 'Embedding model', 'virelo-shopping-assistant' ); ?></label></th>
						<td>
							<select id="virelo_embedding_model_select"></select>
							<input type="text" class="regular-text" id="virelo_embedding_model" name="virelo_settings[embedding_model]" value="<?php echo esc_attr( $settings['embedding_model'] ); ?>" style="margin-top:6px;display:block" />
						</td>
					</tr>
				</table>
			</section>

			<section class="virelo-card">
				<h2><?php esc_html_e( 'Widget & placement', 'virelo-shopping-assistant' ); ?></h2>
				<p class="description"><?php esc_html_e( 'Floating bubble, search bar, shortcodes, and accent.', 'virelo-shopping-assistant' ); ?></p>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><?php esc_html_e( 'Enable assets', 'virelo-shopping-assistant' ); ?></th>
						<td>
							<label>
								<input type="checkbox" name="virelo_settings[widget_enabled]" value="1" <?php checked( $settings['widget_enabled'], '1' ); ?> />
								<?php esc_html_e( 'Load assistant scripts on the storefront', 'virelo-shopping-assistant' ); ?>
							</label>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Floating button', 'virelo-shopping-assistant' ); ?></th>
						<td>
							<label>
								<input type="checkbox" name="virelo_settings[show_floating]" value="1" <?php checked( $settings['show_floating'] ?? '1', '1' ); ?> />
								<?php esc_html_e( 'Show site-wide floating Virelo bubble', 'virelo-shopping-assistant' ); ?>
							</label>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="virelo_auto_search"><?php esc_html_e( 'Auto-insert search bar', 'virelo-shopping-assistant' ); ?></label></th>
						<td>
							<select id="virelo_auto_search" name="virelo_settings[auto_search_location]">
								<option value="none" <?php selected( $settings['auto_search_location'] ?? 'none', 'none' ); ?>><?php esc_html_e( 'Off — place manually', 'virelo-shopping-assistant' ); ?></option>
								<option value="body_open" <?php selected( $settings['auto_search_location'] ?? '', 'body_open' ); ?>><?php esc_html_e( 'Top of page (after body opens / near header)', 'virelo-shopping-assistant' ); ?></option>
							</select>
							<p class="description"><?php esc_html_e( 'Or place widgets yourself with shortcodes / the Gutenberg block (hero, nav area, product pages, etc.).', 'virelo-shopping-assistant' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Shortcodes', 'virelo-shopping-assistant' ); ?></th>
						<td>
							<p><code>[virelo type="search"]</code> — <?php esc_html_e( 'Virelo search bar (hero / header / any section)', 'virelo-shopping-assistant' ); ?></p>
							<p><code>[virelo type="button" label="Ask Virelo"]</code> — <?php esc_html_e( 'Button that opens the assistant', 'virelo-shopping-assistant' ); ?></p>
							<p><code>[virelo type="panel"]</code> — <?php esc_html_e( 'Full embedded chat panel', 'virelo-shopping-assistant' ); ?></p>
							<p><code>[virelo type="floating"]</code> — <?php esc_html_e( 'Local floating bubble on that page', 'virelo-shopping-assistant' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="virelo_widget_title"><?php esc_html_e( 'Widget title', 'virelo-shopping-assistant' ); ?></label></th>
						<td><input type="text" class="regular-text" id="virelo_widget_title" name="virelo_settings[widget_title]" value="<?php echo esc_attr( $settings['widget_title'] ); ?>" placeholder="<?php esc_attr_e( 'Virelo', 'virelo-shopping-assistant' ); ?>" /></td>
					</tr>
					<tr>
						<th scope="row"><label for="virelo_accent"><?php esc_html_e( 'Accent color', 'virelo-shopping-assistant' ); ?></label></th>
						<td><input type="color" id="virelo_accent" name="virelo_settings[accent_color]" value="<?php echo esc_attr( $settings['accent_color'] ?: '#0d9488' ); ?>" /></td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Attribution', 'virelo-shopping-assistant' ); ?></th>
						<td>
							<label>
								<input type="checkbox" name="virelo_settings[show_branding]" value="1" <?php checked( $settings['show_branding'] ?? '0', '1' ); ?> />
								<?php esc_html_e( 'Show “Powered by Virelo” attribution', 'virelo-shopping-assistant' ); ?>
							</label>
							<p class="description"><?php esc_html_e( 'Optional. Off by default — attribution appears only when you enable this.', 'virelo-shopping-assistant' ); ?></p>
						</td>
					</tr>
				</table>
			</section>

			<section class="virelo-card">
				<h2><?php esc_html_e( 'Retrieval & indexing', 'virelo-shopping-assistant' ); ?></h2>
				<p class="description"><?php esc_html_e( 'Tune how products are ranked and how many candidates the assistant considers.', 'virelo-shopping-assistant' ); ?></p>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="virelo_index_mode"><?php esc_html_e( 'Index mode', 'virelo-shopping-assistant' ); ?></label></th>
						<td>
							<select id="virelo_index_mode" name="virelo_settings[index_mode]">
								<option value="parent" <?php selected( $settings['index_mode'], 'parent' ); ?>><?php esc_html_e( 'Parent products', 'virelo-shopping-assistant' ); ?></option>
								<option value="variation" <?php selected( $settings['index_mode'], 'variation' ); ?>><?php esc_html_e( 'Variations (size/color rows)', 'virelo-shopping-assistant' ); ?></option>
							</select>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="virelo_top_n"><?php esc_html_e( 'Candidates (top N)', 'virelo-shopping-assistant' ); ?></label></th>
						<td><input type="number" min="5" max="50" id="virelo_top_n" name="virelo_settings[top_n]" value="<?php echo esc_attr( (string) $settings['top_n'] ); ?>" /></td>
					</tr>
					<tr>
						<th scope="row"><label for="virelo_threshold"><?php esc_html_e( 'Similarity threshold', 'virelo-shopping-assistant' ); ?></label></th>
						<td><input type="number" step="0.01" min="0" max="1" id="virelo_threshold" name="virelo_settings[similarity_threshold]" value="<?php echo esc_attr( (string) $settings['similarity_threshold'] ); ?>" /></td>
					</tr>
					<tr>
						<th scope="row"><label for="virelo_prefilter"><?php esc_html_e( 'Prefilter limit', 'virelo-shopping-assistant' ); ?></label></th>
						<td><input type="number" min="50" max="1000" id="virelo_prefilter" name="virelo_settings[prefilter_limit]" value="<?php echo esc_attr( (string) $settings['prefilter_limit'] ); ?>" />
						<p class="description"><?php esc_html_e( 'Max rows to cosine-rank after SQL/FULLTEXT narrowing (in-DB scale).', 'virelo-shopping-assistant' ); ?></p></td>
					</tr>
				</table>
			</section>

			<section class="virelo-card">
				<h2><?php esc_html_e( 'Abuse protection', 'virelo-shopping-assistant' ); ?></h2>
				<p class="description"><?php esc_html_e( 'Per-minute rate limits for storefront AI requests.', 'virelo-shopping-assistant' ); ?></p>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="virelo_rate_limit_anon"><?php esc_html_e( 'Anonymous visitors', 'virelo-shopping-assistant' ); ?></label></th>
						<td>
							<input type="number" min="1" max="300" id="virelo_rate_limit_anon" name="virelo_settings[rate_limit_anon]" value="<?php echo esc_attr( (string) ( $settings['rate_limit_anon'] ?? 20 ) ); ?>" />
							<p class="description"><?php esc_html_e( 'Max requests per minute for guests (1–300, default 20).', 'virelo-shopping-assistant' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="virelo_rate_limit_user"><?php esc_html_e( 'Logged-in users', 'virelo-shopping-assistant' ); ?></label></th>
						<td>
							<input type="number" min="1" max="600" id="virelo_rate_limit_user" name="virelo_settings[rate_limit_user]" value="<?php echo esc_attr( (string) ( $settings['rate_limit_user'] ?? 60 ) ); ?>" />
							<p class="description"><?php esc_html_e( 'Max requests per minute for logged-in customers (1–600, default 60).', 'virelo-shopping-assistant' ); ?></p>
						</td>
					</tr>
				</table>
				<?php submit_button( __( 'Save settings', 'virelo-shopping-assistant' ) ); ?>
			</section>
		</form>

		<section class="virelo-card">
			<h2><?php esc_html_e( 'Catalog index', 'virelo-shopping-assistant' ); ?></h2>
			<p class="description">
				<?php
				printf(
					/* translators: %d: number of indexed products */
					esc_html__( 'Currently indexed rows: %d', 'virelo-shopping-assistant' ),
					(int) $count
				);
				?>
			</p>
			<div id="virelo-reindex-progress" class="virelo-progress">
				<div class="virelo-progress__track">
					<div id="virelo-reindex-bar" class="virelo-progress__bar" style="width:<?php echo (int) $pct; ?>%"></div>
				</div>
				<p id="virelo-reindex-label" class="description">
					<?php
					echo esc_html(
						sprintf(
							/* translators: 1: done 2: total 3: status */
							__( 'Progress: %1$d / %2$d (%3$s)', 'virelo-shopping-assistant' ),
							$done,
							$total,
							(string) ( $state['status'] ?? 'idle' )
						)
					);
					?>
				</p>
			</div>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="virelo_reindex" />
				<?php wp_nonce_field( 'virelo_reindex' ); ?>
				<?php submit_button( __( 'Reindex Catalog', 'virelo-shopping-assistant' ), 'secondary', 'submit', false ); ?>
			</form>
		</section>
		<?php
	}
}
