<?php
/**
 * Skeleton tests.
 *
 * @package WPSiteDoctor\Connector
 */

namespace WPSiteDoctor\Connector\Tests;

use Brain\Monkey;
use Brain\Monkey\Actions;
use Brain\Monkey\Functions;
use PHPUnit\Framework\TestCase;
use WPSiteDoctor\Connector\Plugin;

class PluginTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	private function plugin_file() {
		return dirname( __DIR__ ) . '/diagnora-site-check.php';
	}

	private function load_classes_directly() {
		$inc = dirname( __DIR__ ) . '/includes/';
		require_once $inc . 'RestRoute.php';
		require_once $inc . 'Admin/Page.php';
		require_once $inc . 'Plugin.php';
	}

	public function test_boot_registers_hooks() {
		$this->load_classes_directly();
		Actions\expectAdded( 'rest_api_init' )->once()->with( \Mockery::type( 'Closure' ) );
		Actions\expectAdded( 'admin_menu' )->once()->with( array( 'WPSiteDoctor\\Connector\\Admin\\Page', 'menu' ) );
		Actions\expectAdded( 'admin_enqueue_scripts' )->once()->with( array( 'WPSiteDoctor\\Connector\\Admin\\Page', 'assets' ) );
		Actions\expectAdded( 'wp_ajax_wpsdc_run' )->once()->with( array( 'WPSiteDoctor\\Connector\\Admin\\Page', 'ajax_run' ) );
		Actions\expectAdded( 'wp_ajax_wpsdc_create_code' )->once()->with( array( 'WPSiteDoctor\\Connector\\Admin\\Page', 'ajax_create_code' ) );
		Actions\expectAdded( 'admin_post_wpsdc_cancel_codes' )->once()->with( array( 'WPSiteDoctor\\Connector\\Admin\\Page', 'handle_cancel_codes' ) );

		Plugin::boot();
		$this->addToAssertionCount( 1 );
	}

	/**
	 * Loads the real main file so the plugin's own autoloader is used.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_main_file_loads_through_plugin_autoloader() {
		Actions\expectAdded( 'rest_api_init' )->once();
		Actions\expectAdded( 'admin_menu' )->once();
		Actions\expectAdded( 'admin_enqueue_scripts' )->once();
		Actions\expectAdded( 'wp_ajax_wpsdc_run' )->once();
		Actions\expectAdded( 'wp_ajax_wpsdc_create_code' )->once();
		Actions\expectAdded( 'admin_post_wpsdc_cancel_codes' )->once();

		require $this->plugin_file();

		$this->assertSame( '0.1.5', WPSDC_VERSION );
		$this->assertSame( $this->plugin_file(), WPSDC_FILE );
		$this->assertTrue( class_exists( 'WPSiteDoctor\\Connector\\Admin\\Page' ) );
		$this->assertTrue( class_exists( 'WPSiteDoctor\\Connector\\RestRoute' ) );
	}

	public function test_hook_callbacks_exist() {
		$this->load_classes_directly();
		$this->assertTrue( method_exists( 'WPSiteDoctor\\Connector\\RestRoute', 'register' ) );
		$this->assertTrue( is_callable( array( 'WPSiteDoctor\\Connector\\Admin\\Page', 'menu' ) ) );
		$this->assertTrue( is_callable( array( 'WPSiteDoctor\\Connector\\Admin\\Page', 'assets' ) ) );
	}

	public function test_uninstall_deletes_options() {
		if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
			define( 'WP_UNINSTALL_PLUGIN', 'diagnora-site-check/diagnora-site-check.php' );
		}
		Functions\expect( 'delete_option' )->once()->with( 'wpsdc_codes' );
		Functions\expect( 'delete_option' )->once()->with( 'wpsdc_last_report' );
		Functions\expect( 'delete_option' )->once()->with( 'wpsdc_failed_tries' );

		Functions\expect( 'is_multisite' )->once()->andReturn( false );

		require dirname( __DIR__ ) . '/uninstall.php';
		$this->addToAssertionCount( 1 );
	}

	public function test_uninstall_deletes_options_on_every_site_in_multisite() {
		if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
			define( 'WP_UNINSTALL_PLUGIN', 'diagnora-site-check/diagnora-site-check.php' );
		}
		Functions\expect( 'is_multisite' )->once()->andReturn( true );
		Functions\expect( 'get_sites' )->once()->with( array( 'fields' => 'ids', 'number' => 0 ) )->andReturn( array( 1, 2 ) );
		Functions\expect( 'switch_to_blog' )->twice();
		Functions\expect( 'restore_current_blog' )->twice();
		Functions\expect( 'delete_option' )->times( 6 );

		require dirname( __DIR__ ) . '/uninstall.php';
		$this->addToAssertionCount( 1 );
	}

	public function test_every_php_file_has_a_guard() {
		$root  = dirname( __DIR__ );
		$files = array( $root . '/diagnora-site-check.php', $root . '/uninstall.php' );
		$it    = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $root . '/includes', \FilesystemIterator::SKIP_DOTS ) );
		foreach ( $it as $file ) {
			if ( 'php' === $file->getExtension() ) {
				$files[] = $file->getPathname();
			}
		}
		foreach ( $files as $path ) {
			$src = file_get_contents( $path );
			$this->assertTrue(
				false !== strpos( $src, "defined( 'ABSPATH' ) || exit;" ) || false !== strpos( $src, "defined( 'WP_UNINSTALL_PLUGIN' ) || exit;" ),
				'Missing guard: ' . $path
			);
		}
	}

	public function test_main_file_header() {
		$src = file_get_contents( $this->plugin_file() );
		$this->assertMatchesRegularExpression( '/^ \* Plugin Name:\s+Diagnora\\ Site\\ Check$/m', $src );
		$this->assertMatchesRegularExpression( '/^ \* Version:\s+0\\.1\\.5$/m', $src );
		$this->assertMatchesRegularExpression( '/^ \* Requires at least:\s+6\\.0$/m', $src );
		$this->assertMatchesRegularExpression( '/^ \* Requires PHP:\s+7\\.4$/m', $src );
		$this->assertMatchesRegularExpression( '/^ \* Text Domain:\s+diagnora\\-site\\-check$/m', $src );
		$this->assertStringContainsString( "defined( 'ABSPATH' ) || exit;", $src );
	}

	public function test_readme_has_no_em_dash_and_required_parts() {
		$readme = file_get_contents( dirname( __DIR__ ) . '/readme.txt' );
		$this->assertStringNotContainsString( "\xE2\x80\x94", $readme );
		$this->assertStringContainsString( 'Contributors: Ashot2oo1', $readme );
		$this->assertStringContainsString( 'Stable tag: 0.1.5', $readme );
		$this->assertStringContainsString( '== External services ==', $readme );
		$this->assertStringContainsString( 'Wordfence Intelligence', $readme );
	}
}
