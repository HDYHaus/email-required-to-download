<?php
/**
 * Plugin Name: Email Required to Download
 * Plugin URI: https://hdyhaus.com/wp-plugins
 * Description: Require an email address before visitors can download a file.
 * Version: 1.3.0
 * Author: HDY Haus and Mary Mojisola Job
 * Author URI: https://hdyhaus.com/wp-plugins/email-required-to-download
 * License: GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: email-required-to-download
 * Requires at least: 6.3
 * Requires PHP: 7.4
 *
 * @package EmailRequiredDownload
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'ERDL_VERSION', '1.3.0' );
define( 'ERDL_DB_VERSION', '1.4.0' );
define( 'ERDL_PLUGIN_FILE', __FILE__ );
define( 'ERDL_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'ERDL_PLUGIN_URL', plugin_dir_url( __FILE__ ) );

require_once ERDL_PLUGIN_DIR . 'includes/class-erd-activator.php';
require_once ERDL_PLUGIN_DIR . 'includes/class-erd-repository.php';
require_once ERDL_PLUGIN_DIR . 'includes/class-erd-tokens.php';
require_once ERDL_PLUGIN_DIR . 'includes/class-erd-admin.php';
require_once ERDL_PLUGIN_DIR . 'includes/class-erd-frontend.php';
require_once ERDL_PLUGIN_DIR . 'includes/class-erd-block.php';
require_once ERDL_PLUGIN_DIR . 'includes/class-erd-plugin.php';

register_activation_hook( __FILE__, array( 'ERDL_Activator', 'activate' ) );

add_action(
	'plugins_loaded',
	static function () {
		ERDL_Plugin::instance()->init();
	}
);
