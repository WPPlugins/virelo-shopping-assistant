<?php
/**
 * Plugin Name:       Virelo – Shopping Assistant for WooCommerce
 * Description:       Conversational, natural-language product finder for WooCommerce stores.
 * Version:           1.0.1
 * Requires at least: 6.7
 * Requires PHP:      8.1
 * WC requires at least: 8.0
 * WC tested up to:   9.9
 * Author:            Aamir Iqbal Khan
 * Author URI:        https://github.com/AmirIqbalKhan
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       virelo-shopping-assistant
 * Domain Path:       /languages
 * Requires Plugins:  woocommerce
 *
 * @package Virelo
 * @author  Aamir Iqbal Khan
 */

defined( 'ABSPATH' ) || exit;

define( 'VIRELO_VERSION', '1.0.1' );
define( 'VIRELO_PLUGIN_FILE', __FILE__ );
define( 'VIRELO_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'VIRELO_PLUGIN_URL', plugin_dir_url( __FILE__ ) );
define( 'VIRELO_PLUGIN_BASENAME', plugin_basename( __FILE__ ) );

/**
 * Autoload plugin classes from includes/.
 *
 * @param string $class Class name.
 */
function virelo_autoload( string $class ): void {
	if ( ! str_starts_with( $class, 'Virelo_' ) ) {
		return;
	}

	$relative = substr( $class, strlen( 'Virelo_' ) );
	$slug     = strtolower( str_replace( '_', '-', $relative ) );
	$file     = VIRELO_PLUGIN_DIR . 'includes/class-' . $slug . '.php';

	if ( file_exists( $file ) ) {
		require_once $file;
	}
}
spl_autoload_register( 'virelo_autoload' );

require_once VIRELO_PLUGIN_DIR . 'includes/class-db.php';
require_once VIRELO_PLUGIN_DIR . 'includes/class-providers.php';
require_once VIRELO_PLUGIN_DIR . 'includes/class-local-embeddings.php';
require_once VIRELO_PLUGIN_DIR . 'includes/class-http-client.php';
require_once VIRELO_PLUGIN_DIR . 'includes/class-installer.php';

/**
 * Declare WooCommerce HPOS compatibility before WC init.
 */
function virelo_declare_feature_compatibility(): void {
	if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
		\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', VIRELO_PLUGIN_FILE, true );
	}
}
add_action( 'before_woocommerce_init', 'virelo_declare_feature_compatibility' );

/**
 * Check environment requirements.
 *
 * @return bool
 */
function virelo_requirements_met(): bool {
	if ( version_compare( PHP_VERSION, '8.1', '<' ) ) {
		return false;
	}

	if ( ! class_exists( 'WooCommerce' ) ) {
		return false;
	}

	return true;
}

/**
 * Admin notice when requirements are not met.
 */
function virelo_requirements_notice(): void {
	echo '<div class="notice notice-error"><p>';
	echo esc_html__( 'Virelo – Shopping Assistant for WooCommerce requires PHP 8.1+ and WooCommerce 8.0+.', 'virelo-shopping-assistant' );
	echo '</p></div>';
}

register_activation_hook( __FILE__, array( 'Virelo_Installer', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'Virelo_Installer', 'deactivate' ) );

/**
 * Boot the plugin after plugins are loaded.
 */
function virelo_init(): void {
	if ( ! virelo_requirements_met() ) {
		add_action( 'admin_notices', 'virelo_requirements_notice' );
		return;
	}

	Virelo_Installer::maybe_upgrade();

	Virelo_Hooks::init();
	Virelo_Admin::init();
	Virelo_Settings::init();
	Virelo_REST::init();
	Virelo_Widget::init();
	Virelo_Analytics::init();
	Virelo_Insights::init();
	Virelo_Privacy::init();
}
add_action( 'plugins_loaded', 'virelo_init' );
