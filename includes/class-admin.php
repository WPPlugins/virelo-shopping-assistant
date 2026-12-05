<?php
/**
 * Merchant workspace using WordPress-provided UI dependencies.
 *
 * @package Virelo
 */

defined( 'ABSPATH' ) || exit;
/**
 * Bootstraps the merchant workspace with redacted server data.
 */
class Virelo_Admin {

	/**
	 * Registers the service hooks.
	 */
	public static function init(): void {
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue' ) );
	}
	/**
	 * Url.
	 *
	 * @param string $tab Tab.
	 * @param array  $extra Extra.
	 *
	 * @return mixed Service result.
	 */
	public static function url( string $tab = 'overview', array $extra = array() ): string {
		return add_query_arg(
			array_merge(
				array(
					'page' => 'virelo-settings',
					'tab'  => $tab,
				),
				$extra
			),
			admin_url( 'admin.php' )
		);
	}
	/**
	 * Current tab.
	 *
	 * @return string Service result.
	 */
	public static function current_tab(): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only section navigation; no state or authorization depends on this value.
		$tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'overview'; // Read-only navigation.
		return array(
			'analytics' => 'reports',
			'insights'  => 'reports',
		)[ $tab ] ?? $tab;
	}
	/**
	 * Enqueue.
	 *
	 * @param string $hook Hook.
	 */
	public static function enqueue( string $hook ): void {
		if ( ! str_contains( $hook, 'virelo-settings' ) ) {
			return;
		}
		wp_enqueue_style( 'virelo-admin', VIRELO_PLUGIN_URL . 'assets/css/admin.css', array( 'wp-components' ), VIRELO_VERSION );
		wp_enqueue_script( 'virelo-admin', VIRELO_PLUGIN_URL . 'assets/js/admin.js', array( 'wp-element', 'wp-components', 'wp-i18n' ), VIRELO_VERSION, true );
		wp_set_script_translations( 'virelo-admin', 'virelo-shopping-assistant', VIRELO_PLUGIN_DIR . 'languages' );
		$pages = array();
		if ( current_user_can( 'manage_options' ) ) {
			foreach (
				get_posts(
					array(
						'post_type'      => 'page',
						'post_status'    => 'publish',
						// phpcs:ignore WordPress.WP.PostsPerPage.posts_per_page_posts_per_page -- Bounded administrator-only list of at most 200 published source pages.
						'posts_per_page' => 200,
						'orderby'        => 'title',
						'order'          => 'ASC',
						'has_password'   => false,
					)
				) as $p
			) {
				$pages[] = array(
					'id'       => $p->ID,
					'title'    => get_the_title( $p ),
					'modified' => $p->post_modified_gmt,
				);
			}
		}
		$preview = array();
		foreach (
			wc_get_products(
				array(
					'limit'  => 6,
					'status' => 'publish',
					'return' => 'ids',
				)
			) as $id
		) {
			$card = Virelo_Commerce::card( (int) $id );
			if ( $card ) {
				$preview[] = $card;
			} if ( count( $preview ) >= 2 ) {
				break;
			}
		}
		wp_localize_script(
			'virelo-admin',
			'vireloAdmin',
			array(
				'url'         => rest_url( 'virelo/v1/' ),
				'nonce'       => wp_create_nonce( 'wp_rest' ),
				'admin'       => current_user_can( 'manage_options' ),
				'tab'         => self::current_tab(),
				'settings'    => Virelo_Settings::safe(),
				'providers'   => Virelo_Providers::all(),
				'diagnostics' => Virelo_Agency::diagnostics(),
				'pages'       => $pages,
				'tests'       => get_option( 'virelo_test_cases', array() ),
				'preview'     => $preview,
				'site'        => get_bloginfo( 'name' ),
				'storeUrl'    => home_url( '/' ),
				'servicesUrl' => 'https://wordpress.org/plugins/virelo-shopping-assistant/#description',
			)
		);
	}
	/**
	 * Render page.
	 */
	public static function render_page(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		echo '<div class="wrap virelo-admin-wrap"><div id="virelo-admin-app"><p>' . esc_html__( 'Loading Virelo…', 'virelo-shopping-assistant' ) . '</p></div></div>';
	}
}
