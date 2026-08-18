<?php
/**
 * Shared admin hub chrome (tabs, assets).
 *
 * @package Virelo
 */

defined( 'ABSPATH' ) || exit;

/**
 * WooCommerce → Virelo admin shell.
 */
class Virelo_Admin {

	/**
	 * Hook assets.
	 */
	public static function init(): void {
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue' ) );
	}

	/**
	 * Whether current screen is the Virelo hub.
	 *
	 * @param string $hook Hook suffix.
	 * @return bool
	 */
	public static function is_hub_screen( string $hook ): bool {
		return false !== strpos( $hook, 'virelo-settings' );
	}

	/**
	 * Current hub tab.
	 *
	 * @return string settings|analytics|insights
	 */
	public static function current_tab(): string {
		$tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'settings'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( ! in_array( $tab, array( 'settings', 'analytics', 'insights' ), true ) ) {
			return 'settings';
		}
		return $tab;
	}

	/**
	 * Hub URL for a tab.
	 *
	 * @param string $tab Tab.
	 * @param array  $extra Extra query args.
	 * @return string
	 */
	public static function url( string $tab = 'settings', array $extra = array() ): string {
		$args = array_merge(
			array(
				'page' => 'virelo-settings',
				'tab'  => $tab,
			),
			$extra
		);
		return add_query_arg( $args, admin_url( 'admin.php' ) );
	}

	/**
	 * Enqueue admin CSS/JS on hub.
	 *
	 * @param string $hook Hook.
	 */
	public static function enqueue( $hook ): void {
		$hook = is_string( $hook ) ? $hook : '';
		if ( ! self::is_hub_screen( $hook ) ) {
			return;
		}

		wp_enqueue_style(
			'virelo-admin',
			VIRELO_PLUGIN_URL . 'assets/css/admin.css',
			array(),
			VIRELO_VERSION
		);

		wp_enqueue_script(
			'virelo-admin',
			VIRELO_PLUGIN_URL . 'assets/js/admin.js',
			array(),
			VIRELO_VERSION,
			true
		);

		$providers = class_exists( 'Virelo_Providers' ) ? Virelo_Providers::all() : array();
		$state     = get_option( 'virelo_reindex_state', array() );
		if ( ! is_array( $state ) ) {
			$state = array();
		}

		wp_localize_script(
			'virelo-admin',
			'vireloAdmin',
			array(
				'statusUrl'      => esc_url_raw( rest_url( 'virelo/v1/reindex-status' ) ),
				'testUrl'        => esc_url_raw( rest_url( 'virelo/v1/test-connection' ) ),
				'nonce'          => wp_create_nonce( 'wp_rest' ),
				'providers'      => $providers,
				'tab'            => self::current_tab(),
				'indexed'        => Virelo_Indexer::indexed_count(),
				'reindexState'   => $state,
				'hasKey'         => (bool) Virelo_Settings::get( 'api_key' ),
				'embeddingMode'  => (string) Virelo_Settings::get( 'embedding_mode', 'auto' ),
				'provider'       => (string) Virelo_Settings::get( 'provider', 'openai' ),
				'i18n'           => array(
					'testing'  => __( 'Testing…', 'virelo-shopping-assistant' ),
					'testOk'   => __( 'Connection OK', 'virelo-shopping-assistant' ),
					'testFail' => __( 'Connection failed', 'virelo-shopping-assistant' ),
					/* translators: 1: done count, 2: total count, 3: status */
					'progress' => __( 'Progress: %1$d / %2$d (%3$s)', 'virelo-shopping-assistant' ),
					'custom'   => __( '- Custom / other -', 'virelo-shopping-assistant' ),
				),
			)
		);
	}

	/**
	 * Render tab navigation.
	 *
	 * @param string $active Active tab.
	 */
	public static function render_tabs( string $active ): void {
		$tabs = array(
			'settings'  => __( 'Settings', 'virelo-shopping-assistant' ),
			'analytics' => __( 'Analytics', 'virelo-shopping-assistant' ),
			'insights'  => __( 'Insights', 'virelo-shopping-assistant' ),
		);
		echo '<nav class="virelo-admin-tabs" aria-label="' . esc_attr__( 'Virelo sections', 'virelo-shopping-assistant' ) . '">';
		foreach ( $tabs as $id => $label ) {
			printf(
				'<a class="virelo-admin-tabs__item%s" href="%s">%s</a>',
				$id === $active ? ' is-active' : '',
				esc_url( self::url( $id ) ),
				esc_html( $label )
			);
		}
		echo '</nav>';
	}

	/**
	 * Status strip for settings.
	 */
	public static function render_status_strip(): void {
		$indexed = Virelo_Indexer::indexed_count();
		$state   = get_option( 'virelo_reindex_state', array() );
		if ( ! is_array( $state ) ) {
			$state = array();
		}
		$status = (string) ( $state['status'] ?? 'idle' );
		$done   = (int) ( $state['done'] ?? 0 );
		$total  = (int) ( $state['total'] ?? 0 );
		$mode   = (string) Virelo_Settings::get( 'embedding_mode', 'auto' );
		$prov   = (string) Virelo_Settings::get( 'provider', 'openai' );
		$has    = (bool) Virelo_Settings::get( 'api_key' );
		$label  = class_exists( 'Virelo_Providers' ) ? ( Virelo_Providers::get( $prov )['label'] ?? $prov ) : $prov;

		$reindex_label = 'idle' === $status
			? __( 'Idle', 'virelo-shopping-assistant' )
			: sprintf(
				/* translators: 1: done 2: total */
				__( '%1$d / %2$d', 'virelo-shopping-assistant' ),
				$done,
				$total
			);
		?>
		<div class="virelo-status" role="region" aria-label="<?php esc_attr_e( 'Assistant status', 'virelo-shopping-assistant' ); ?>">
			<div class="virelo-status__card">
				<span class="virelo-status__label"><?php esc_html_e( 'Provider', 'virelo-shopping-assistant' ); ?></span>
				<strong class="virelo-status__value"><?php echo esc_html( $label ); ?></strong>
				<span class="virelo-status__meta"><?php echo $has ? esc_html__( 'API key saved', 'virelo-shopping-assistant' ) : esc_html__( 'No API key', 'virelo-shopping-assistant' ); ?></span>
			</div>
			<div class="virelo-status__card">
				<span class="virelo-status__label"><?php esc_html_e( 'Indexed', 'virelo-shopping-assistant' ); ?></span>
				<strong class="virelo-status__value"><?php echo esc_html( (string) $indexed ); ?></strong>
				<span class="virelo-status__meta"><?php esc_html_e( 'Catalog rows', 'virelo-shopping-assistant' ); ?></span>
			</div>
			<div class="virelo-status__card">
				<span class="virelo-status__label"><?php esc_html_e( 'Reindex', 'virelo-shopping-assistant' ); ?></span>
				<strong class="virelo-status__value" id="virelo-status-reindex"><?php echo esc_html( ucfirst( $status ) ); ?></strong>
				<span class="virelo-status__meta" id="virelo-status-reindex-meta"><?php echo esc_html( $reindex_label ); ?></span>
			</div>
			<div class="virelo-status__card">
				<span class="virelo-status__label"><?php esc_html_e( 'Embeddings', 'virelo-shopping-assistant' ); ?></span>
				<strong class="virelo-status__value"><?php echo esc_html( ucfirst( $mode ) ); ?></strong>
				<span class="virelo-status__meta"><?php esc_html_e( 'Mode', 'virelo-shopping-assistant' ); ?></span>
			</div>
		</div>
		<?php
	}
}
