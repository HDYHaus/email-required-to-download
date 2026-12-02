<?php
/**
 * Plugin coordinator.
 *
 * @package EmailRequiredDownload
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ERDL_Plugin {
	private static $instance;
	private $repository;

	public static function instance() {
		if ( ! self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	public function init() {
		$this->repository = new ERDL_Repository();

		if ( get_option( 'erdl_db_version' ) !== ERDL_DB_VERSION || ! ERDL_Activator::is_schema_current() ) {
			ERDL_Activator::activate();
		}

		add_filter( 'plugin_action_links_' . plugin_basename( ERDL_PLUGIN_FILE ), array( $this, 'plugin_action_links' ) );

		$frontend = new ERDL_Frontend( $this->repository );

		if ( is_admin() ) {
			( new ERDL_Admin( $this->repository ) )->init();
		}

		$frontend->init();
		( new ERDL_Block( $this->repository, $frontend ) )->init();
	}

	public function plugin_action_links( $links ) {
		$settings_link = sprintf(
			'<a href="%s">%s</a>',
			esc_url( admin_url( 'admin.php?page=erdl-settings' ) ),
			esc_html__( 'Settings', 'email-required-to-download' )
		);

		array_unshift( $links, $settings_link );
		return $links;
	}
}
