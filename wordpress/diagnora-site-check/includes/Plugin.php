<?php
/**
 * Plugin bootstrap and hooks.
 *
 * @package WPSiteDoctor\Connector
 */

namespace WPSiteDoctor\Connector;

defined( 'ABSPATH' ) || exit;

class Plugin {

	/**
	 * Register all hooks. No activation redirect, no notices outside our screen.
	 */
	public static function boot(): void {
		add_action(
			'rest_api_init',
			function () {
				$route = new RestRoute( new Codes(), new DataCollector() );
				$route->register();
			}
		);
		add_action( 'admin_menu', array( Admin\Page::class, 'menu' ) );
		add_action( 'admin_enqueue_scripts', array( Admin\Page::class, 'assets' ) );
		add_action( 'wp_ajax_wpsdc_run', array( Admin\Page::class, 'ajax_run' ) );
		add_action( 'wp_ajax_wpsdc_create_code', array( Admin\Page::class, 'ajax_create_code' ) );
		add_action( 'admin_post_wpsdc_cancel_codes', array( Admin\Page::class, 'handle_cancel_codes' ) );
	}
}
