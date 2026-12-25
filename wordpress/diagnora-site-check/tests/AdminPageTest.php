<?php
/**
 * Admin screen tests.
 *
 * @package WPSiteDoctor\Connector
 */

namespace WPSiteDoctor\Connector\Tests;

use Brain\Monkey;
use Brain\Monkey\Functions;
use PHPUnit\Framework\TestCase;
use WPSiteDoctor\Connector\Admin\Icons;
use WPSiteDoctor\Connector\Admin\Page;
use WPSiteDoctor\Connector\Codes;
use WPSiteDoctor\Connector\ScannerClient;

require_once dirname( __DIR__ ) . '/includes/Codes.php';
require_once dirname( __DIR__ ) . '/includes/ScannerClient.php';
require_once dirname( __DIR__ ) . '/includes/DataCollector.php';
require_once dirname( __DIR__ ) . '/includes/RestRoute.php';
require_once dirname( __DIR__ ) . '/includes/Admin/Icons.php';
require_once dirname( __DIR__ ) . '/includes/Admin/Page.php';

class AdminPageTest extends TestCase {

	const FOOTER = "Need help fixing this?\nAshot S. - WP Development Team Lead, VECTO Digital\nLinkedIn: https://www.linkedin.com/in/ashot-sanamyan\nEmail: ashot@vecto.digital";

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		Functions\stubEscapeFunctions();
		Functions\stubTranslationFunctions();
		if ( ! defined( 'WPSDC_VERSION' ) ) {
			define( 'WPSDC_VERSION', '0.1.5' );
		}
		Functions\when( 'wp_kses' )->returnArg( 1 );
		Functions\when( 'wp_json_encode' )->alias( 'json_encode' );
		Functions\when( 'admin_url' )->alias(
			function ( $p = '' ) {
				return 'https://example.com/wp-admin/' . $p;
			}
		);
		Functions\when( 'home_url' )->justReturn( 'https://example.com/' );
		Functions\when( 'rest_url' )->alias(
			function ( $p = '' ) {
				return 'https://example.com/wp-json/' . $p;
			}
		);
		Functions\when( 'wp_parse_url' )->alias( 'parse_url' );
		Functions\when( 'plugins_url' )->alias(
			function ( $p = '' ) {
				return 'https://example.com/wp-content/plugins/diagnora-site-check/' . $p;
			}
		);
		Functions\when( 'wp_date' )->alias(
			function ( $f, $t ) {
				return gmdate( $f, $t );
			}
		);
		Functions\when( 'wp_nonce_field' )->alias(
			function ( $action, $name = '_wpnonce', $ref = true, $echo = true ) {
				$html = '<input type="hidden" name="' . $name . '" value="nonce-' . $action . '">';
				if ( $echo ) {
					echo $html;
				}
				return $html;
			}
		);
		Functions\when( 'wp_create_nonce' )->alias(
			function ( $a ) {
				return 'nonce-' . $a;
			}
		);
		Functions\when( 'get_current_user_id' )->justReturn( 7 );
		Functions\when( 'add_query_arg' )->alias(
			function ( $args, $url ) {
				return $url . '?' . http_build_query( $args );
			}
		);
		$_GET = array();
	}

	protected function tearDown(): void {
		$_GET = array();
		Monkey\tearDown();
		parent::tearDown();
	}

	private function report() {
		return array(
			'url'          => 'https://example.com/',
			'deep'         => true,
			'vulns'        => 'checked',
			'checked_at'   => '2023-11-14T22:13:20Z',
			'is_wordpress' => true,
			'score'        => 72,
			'verdict'      => 'Needs attention',
			'public_error' => null,
			'areas'        => array(
				'security'  => array( 'score' => 60, 'status' => 'partial' ),
				'updates'   => array( 'score' => 75, 'status' => 'checked' ),
				'speed'     => array( 'score' => null, 'status' => 'not_checked' ),
				'stability' => array( 'score' => 100, 'status' => 'checked' ),
				'seo'       => array( 'score' => 90, 'status' => 'checked' ),
			),
			'findings'     => array(
				array( 'id' => 'a', 'area' => 'updates', 'severity' => 'yellow', 'title' => 'Yellow one', 'meaning' => 'M1', 'fix' => 'F1', 'evidence' => 'E1' ),
				array( 'id' => 'b', 'area' => 'security', 'severity' => 'red', 'title' => 'Red <script>alert(1)</script> one', 'meaning' => 'M2', 'fix' => 'F2', 'evidence' => 'v1.0', 'source' => array( 'name' => 'Wordfence Intelligence', 'link' => 'https://www.wordfence.com/threat-intel/vulnerabilities/id/abc', 'notice' => 'Copyright Wordfence' ) ),
			),
		);
	}

	private function text( string $html ): string {
		return trim( preg_replace( '/\n+/', "\n", preg_replace( '/[ \t]+/', ' ', html_entity_decode( strip_tags( $html ) ) ) ) );
	}

	public function test_page_registers_menu_manage_options() {
		$captured = array();
		Functions\expect( 'add_menu_page' )->once()->andReturnUsing(
			function () use ( &$captured ) {
				$captured = func_get_args();
				return 'toplevel_page_wp-site-doctor';
			}
		);
		Page::menu();
		$this->assertSame( 'Diagnora Site Check', $captured[0] );
		$this->assertSame( 'Diagnora', $captured[1] );
		$this->assertSame( 'manage_options', $captured[2] );
		$this->assertSame( 'wp-site-doctor', $captured[3] );
		$this->assertSame( array( Page::class, 'render' ), $captured[4] );
		$this->assertStringStartsWith( 'data:image/svg+xml;base64,', $captured[5] );
		$svg = base64_decode( substr( $captured[5], strlen( 'data:image/svg+xml;base64,' ) ) );
		$this->assertStringContainsString( '<svg', $svg );
		$this->assertStringContainsString( 'M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10Z', $svg );
	}

	public function test_assets_only_on_own_page() {
		Functions\expect( 'wp_enqueue_style' )->never();
		Functions\expect( 'wp_enqueue_script' )->never();
		Page::assets( 'plugins.php' );
		Page::assets( 'toplevel_page_other' );

		Monkey\tearDown();
		Monkey\setUp();
		Functions\stubEscapeFunctions();
		Functions\when( 'plugins_url' )->justReturn( 'https://example.com/a' );
		Functions\expect( 'wp_enqueue_style' )->once()->with( 'wpsdc-admin', \Mockery::type( 'string' ), array(), \Mockery::type( 'string' ) );
		Functions\expect( 'wp_enqueue_script' )->once()->with( 'wpsdc-admin', \Mockery::type( 'string' ), array(), \Mockery::type( 'string' ), true );
		Page::assets( 'toplevel_page_wp-site-doctor' );
		$this->addToAssertionCount( 1 );
	}

	public function test_safety_note_text_exact() {
		Functions\when( 'get_option' )->justReturn( false );
		$html = Page::page_html( 'report' );
		$this->assertStringContainsString( 'Run check sends your site address and a one-time code to the WP Site Doctor scanner at plugins.vecto.digital. The scanner reads your public pages and the inside summary from this plugin. Nothing else is sent.', $this->text( $html ) );
		$this->assertStringContainsString( 'vecto-safety-note', $html );
		$this->assertStringContainsString( 'id="wpsdc-run"', $html );
		$this->assertStringContainsString( 'nonce-wpsdc_run', $html );
	}

	public function test_report_renders_footer_and_wrapper_class() {
		Functions\when( 'get_option' )->justReturn( $this->report() );
		foreach ( array( 'report', 'help' ) as $tab ) {
			$html = Page::page_html( $tab );
			$this->assertStringContainsString( 'wrap vecto-sd-admin', $html, $tab );
			$this->assertStringContainsString( 'vecto-app', $html, $tab );
			$this->assertStringContainsString( self::FOOTER, $this->text( $html ), $tab );
		}
		$html = Page::page_html( 'report' );
		$this->assertStringContainsString( '72', $html );
		$this->assertStringContainsString( 'Needs attention', $html );
		$this->assertStringContainsString( 'Fix soon', $html );
		$this->assertStringContainsString( 'Worth fixing', $html );
		$this->assertStringContainsString( 'is-warn', $html );
		$this->assertStringContainsString( 'Fix these first', $html );
		$this->assertStringContainsString( 'Source: Wordfence Intelligence', $html );
		$this->assertStringContainsString( 'Copyright Wordfence', $html );
		$this->assertStringContainsString( 'Not checked', $html );
		$this->assertStringContainsString( 'Partly checked', $html );
		$this->assertStringContainsString( 'Last checked', $html );
		$this->assertStringNotContainsString( "\xE2\x80\x94", $html );
	}

	public function test_report_escapes_remote_text() {
		$html = Page::report_html( $this->report() );
		$this->assertStringNotContainsString( '<script>alert(1)</script>', $html );
		$this->assertStringContainsString( '&lt;script&gt;', $html );
		$r                                  = $this->report();
		$r['findings'][1]['source']['link'] = 'javascript:alert(1)';
		Functions\when( 'esc_url' )->alias(
			function ( $u ) {
				return 0 === strpos( $u, 'https://' ) ? $u : '';
			}
		);
		$html = Page::report_html( $r );
		$this->assertStringNotContainsString( 'javascript:', $html );
	}

	public function test_report_not_scored_shows_reason_and_findings() {
		$r                 = $this->report();
		$r['score']        = null;
		$r['verdict']      = null;
		$r['public_error'] = 'blocked';
		$html              = Page::report_html( $r );
		$this->assertStringContainsString( 'Not scored this time', $html );
		$this->assertStringContainsString( 'firewall', $html );
		$this->assertStringContainsString( 'Yellow one', $html );
	}

	public function test_empty_state_without_report() {
		Functions\when( 'get_option' )->justReturn( false );
		$html = Page::page_html( 'report' );
		$this->assertStringContainsString( 'No report yet', $html );
	}

	public function test_clean_report_validates_shape_and_size() {
		$this->assertNull( Page::clean_report( 'x' ) );
		$this->assertNull( Page::clean_report( array( 'foo' => 1 ) ) );
		$ok = Page::clean_report( $this->report() );
		$this->assertIsArray( $ok );
		$this->assertSame( 72, $ok['score'] );
		$this->assertCount( 2, $ok['findings'] );
		$this->assertArrayNotHasKey( 'code', $ok );

		$r         = $this->report();
		$r['code'] = 'SECRETCODE';
		$r['x']    = 'extra';
		$ok        = Page::clean_report( $r );
		$this->assertStringNotContainsString( 'SECRETCODE', json_encode( $ok ) );
		$this->assertArrayNotHasKey( 'x', $ok );

		$big = $this->report();
		for ( $i = 0; $i < 400; $i++ ) {
			$big['findings'][] = array( 'id' => 'i' . $i, 'area' => 'seo', 'severity' => 'yellow', 'title' => str_repeat( 'T', 300 ), 'meaning' => str_repeat( 'M', 1500 ), 'fix' => str_repeat( 'F', 1500 ), 'evidence' => str_repeat( 'E', 500 ) );
		}
		$out = Page::clean_report( $big );
		$this->assertTrue( null === $out || strlen( json_encode( $out ) ) <= 200 * 1024 );
	}

	public function test_run_handler_checks_nonce_and_capability() {
		$client = $this->createMock( ScannerClient::class );
		$client->expects( $this->never() )->method( 'run' );
		$codes = $this->createMock( Codes::class );
		$codes->expects( $this->never() )->method( 'create' );

		// No capability.
		Functions\when( 'current_user_can' )->justReturn( false );
		Functions\when( 'check_ajax_referer' )->justReturn( 1 );
		Functions\expect( 'wp_send_json_error' )->once()->andReturnUsing(
			function () {
				throw new \RuntimeException( 'stop' );
			}
		);
		try {
			Page::run_handler( $client, $codes );
			$this->fail( 'should stop' );
		} catch ( \RuntimeException $e ) {
			$this->assertSame( 'stop', $e->getMessage() );
		}

		// Bad nonce.
		Monkey\tearDown();
		Monkey\setUp();
		Functions\stubTranslationFunctions();
		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\expect( 'check_ajax_referer' )->once()->with( 'wpsdc_run', 'nonce', false )->andReturn( false );
		Functions\expect( 'wp_send_json_error' )->once()->andReturnUsing(
			function () {
				throw new \RuntimeException( 'stop' );
			}
		);
		try {
			Page::run_handler( $client, $codes );
			$this->fail( 'should stop' );
		} catch ( \RuntimeException $e ) {
			$this->assertSame( 'stop', $e->getMessage() );
		}
	}

	public function test_run_handler_saves_report_and_returns_html() {
		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\when( 'check_ajax_referer' )->justReturn( 1 );
		$codes = $this->createMock( Codes::class );
		$codes->expects( $this->once() )->method( 'create' )->with( 'run' )->willReturn( 'RUNCODE' );
		$codes->expects( $this->never() )->method( 'cancelAll' );
		$client = $this->createMock( ScannerClient::class );
		$client->expects( $this->once() )->method( 'run' )->with( 'https://example.com/', 'RUNCODE' )->willReturn( array( 'ok' => true, 'report' => $this->report(), 'message' => '' ) );

		$saved = null;
		Functions\expect( 'update_option' )->once()->andReturnUsing(
			function ( $name, $value, $autoload ) use ( &$saved ) {
				$saved = array( $name, $value, $autoload );
				return true;
			}
		);
		$sent = null;
		Functions\expect( 'wp_send_json_success' )->once()->andReturnUsing(
			function ( $data ) use ( &$sent ) {
				$sent = $data;
			}
		);
		Page::run_handler( $client, $codes );
		$this->assertSame( 'wpsdc_last_report', $saved[0] );
		$this->assertFalse( $saved[2] );
		$this->assertStringNotContainsString( 'RUNCODE', json_encode( $saved[1] ) );
		$this->assertStringContainsString( 'Needs attention', $sent['html'] );
	}

	public function test_run_handler_returns_message_on_failure_and_stores_nothing() {
		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\when( 'check_ajax_referer' )->justReturn( 1 );
		$codes = $this->createMock( Codes::class );
		$codes->method( 'create' )->willReturn( 'RUNCODE' );
		$client = $this->createMock( ScannerClient::class );
		$client->method( 'run' )->willReturn( array( 'ok' => false, 'report' => null, 'message' => 'Busy right now.' ) );
		Functions\expect( 'update_option' )->never();
		$sent = null;
		Functions\expect( 'wp_send_json_error' )->once()->andReturnUsing(
			function ( $data ) use ( &$sent ) {
				$sent = $data;
			}
		);
		Page::run_handler( $client, $codes );
		$this->assertSame( 'Busy right now.', $sent['message'] );
	}

	public function test_cancel_handler_cancels_all() {
		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\expect( 'check_admin_referer' )->once()->with( 'wpsdc_cancel' )->andReturn( 1 );
		$codes = $this->createMock( Codes::class );
		$codes->expects( $this->once() )->method( 'cancelAll' );
		Functions\expect( 'wp_safe_redirect' )->once()->andReturnUsing(
			function () {
				throw new \RuntimeException( 'redirected' );
			}
		);
		$this->expectException( \RuntimeException::class );
		Page::cancel_codes_handler( $codes );
	}

	public function test_create_code_ajax_checks_capability_and_nonce() {
		$codes = $this->createMock( Codes::class );
		$codes->expects( $this->never() )->method( 'create' );
		Functions\expect( 'set_transient' )->never();

		Functions\when( 'current_user_can' )->justReturn( false );
		Functions\when( 'check_ajax_referer' )->justReturn( 1 );
		Functions\expect( 'wp_send_json_error' )->once()->andReturnUsing(
			function () {
				throw new \RuntimeException( 'stop' );
			}
		);
		try {
			Page::create_code_handler( $codes );
			$this->fail( 'should stop' );
		} catch ( \RuntimeException $e ) {
			$this->assertSame( 'stop', $e->getMessage() );
		}

		Monkey\tearDown();
		Monkey\setUp();
		Functions\stubTranslationFunctions();
		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\expect( 'check_ajax_referer' )->once()->with( 'wpsdc_code', 'nonce', false )->andReturn( false );
		Functions\expect( 'wp_send_json_error' )->once()->andReturnUsing(
			function () {
				throw new \RuntimeException( 'stop' );
			}
		);
		$this->expectException( \RuntimeException::class );
		Page::create_code_handler( $codes );
	}

	public function test_create_code_ajax_returns_code_and_stores_nothing() {
		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\when( 'check_ajax_referer' )->justReturn( 1 );
		$codes = $this->createMock( Codes::class );
		$codes->expects( $this->once() )->method( 'create' )->with( 'claude' )->willReturn( 'THECODE' );
		Functions\expect( 'set_transient' )->never();
		Functions\expect( 'update_option' )->never();
		Functions\expect( 'wp_safe_redirect' )->never();
		$sent = null;
		Functions\expect( 'wp_send_json_success' )->once()->andReturnUsing(
			function ( $data ) use ( &$sent ) {
				$sent = $data;
			}
		);
		Page::create_code_handler( $codes );
		$this->assertSame( 'THECODE', $sent['code'] );
	}

	public function test_no_transient_functions_in_plugin_code() {
		$root = dirname( __DIR__ ) . '/includes';
		$it   = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $root, \FilesystemIterator::SKIP_DOTS ) );
		foreach ( $it as $file ) {
			if ( 'php' === $file->getExtension() ) {
				$this->assertDoesNotMatchRegularExpression( '/\bset_(site_)?transient\s*\(/', file_get_contents( $file->getPathname() ), $file->getFilename() );
			}
		}
	}

	public function test_access_tab_has_code_box_hidden_button_steps_and_footer() {
		Functions\expect( 'get_transient' )->never();
		$codes = $this->createMock( Codes::class );
		$codes->method( 'active' )->willReturn( array() );
		$html = Page::page_html( 'access', $codes );
		$this->assertStringContainsString( 'id="wpsdc-code-box"', $html );
		$this->assertStringContainsString( 'hidden', $html );
		$this->assertStringContainsString( 'id="wpsdc-create"', $html );
		$this->assertStringContainsString( 'nonce-wpsdc_code', $html );
		$this->assertStringContainsString( 'valid for 1 hour', $this->text( $html ) );
		$this->assertStringContainsString( 'No active codes', $html );
		foreach ( array( 'Open Claude', 'Ask: Run a deep check of example.com', 'Paste this code when asked', 'Read your report' ) as $step ) {
			$this->assertStringContainsString( $step, $this->text( $html ) );
		}
		$this->assertStringContainsString( 'Copy', $html );
		$this->assertStringContainsString( self::FOOTER, $this->text( $html ) );
		$this->assertStringContainsString( 'aria-current="page"', $html );
	}

	public function test_access_tab_lists_active_and_failures() {
		$now   = time();
		$codes = $this->createMock( Codes::class );
		$codes->method( 'active' )->willReturn( array( array( 'kind' => 'claude', 'expires' => $now + 600 ), array( 'kind' => 'run', 'expires' => $now + 60 ) ) );
		$codes->method( 'failuresLastHour' )->willReturn( 4 );
		$html = Page::page_html( 'access', $codes );
		$this->assertStringContainsString( 'Cancel all codes', $html );
		$this->assertStringContainsString( 'nonce-wpsdc_cancel', $html );
		$this->assertStringContainsString( 'Failed tries in the last hour: 4', $html );
		$this->assertStringContainsString( 'Code that runs out at', $html );
		$this->assertSame( 1, substr_count( $html, 'wpsdc-active-code' ) );
	}

	public function test_report_says_vulns_not_checked_for_wordpress_sites() {
		$r          = $this->report();
		$r['vulns'] = 'not_checked';
		$this->assertStringContainsString( 'Known security problems could not be checked this time.', Page::report_html( $r ) );

		$r['is_wordpress'] = false;
		$this->assertStringNotContainsString( 'could not be checked this time', Page::report_html( $r ) );

		$r          = $this->report();
		$r['vulns'] = 'checked';
		$this->assertStringNotContainsString( 'could not be checked this time', Page::report_html( $r ) );

		$r          = Page::clean_report( $this->report() );
		$r['vulns'] = 'not_checked';
		$this->assertStringContainsString( 'Known security problems could not be checked', Page::report_html( $r ) );
	}

	public function test_unscored_without_public_error_uses_neutral_reason() {
		$r            = $this->report();
		$r['score']   = null;
		$r['verdict'] = null;
		$html         = Page::report_html( $r );
		$this->assertStringContainsString( 'not enough to score', $html );
		$this->assertStringNotContainsString( 'could not be done', $html );
	}

	public function test_render_prints_through_wp_kses_with_allow_list() {
		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\when( 'sanitize_key' )->returnArg( 1 );
		Functions\when( 'wp_unslash' )->returnArg( 1 );
		Functions\when( 'get_option' )->justReturn( false );
		$seen = null;
		Functions\when( 'wp_kses' )->alias(
			function ( $html, $allowed ) use ( &$seen ) {
				$seen = $allowed;
				return $html;
			}
		);
		ob_start();
		Page::render();
		$out = ob_get_clean();
		$this->assertStringContainsString( 'vecto-sd-admin', $out );
		$this->assertArrayHasKey( 'button', $seen );
		$this->assertArrayHasKey( 'data-*', $seen['button'] );
		$this->assertArrayHasKey( 'svg', $seen );
		$this->assertArrayNotHasKey( 'script', $seen );
	}

	public function test_help_tab_content() {
		$html = Page::page_html( 'help' );
		$this->assertStringContainsString( 'https://github.com/CrzGazan/wp-claude-plugins/blob/main/PRIVACY.md', $html );
		$this->assertStringContainsString( 'https://github.com/CrzGazan/wp-claude-plugins/blob/main/TERMS.md', $html );
		$this->assertStringContainsString( 'Wordfence Intelligence', $html );
		$this->assertStringContainsString( 'It never shares user names or emails, passwords, salts, keys, file contents, database content or plugin settings.', $this->text( $html ) );
		$this->assertStringContainsString( 'WordPress version', $html );
		$this->assertStringContainsString( 'its parent theme is listed the same way as the active one', $html );
	}

	public function test_unknown_tab_falls_back_to_report() {
		Functions\when( 'get_option' )->justReturn( false );
		$html = Page::page_html( 'nope' );
		$this->assertStringContainsString( 'id="wpsdc-run"', $html );
	}

	public function test_icons_only_known_and_safe() {
		foreach ( array( 'gauge', 'shield', 'bolt', 'checklist', 'clock', 'lock', 'scan', 'user', 'server', 'file', 'tools' ) as $name ) {
			$svg = Icons::svg( $name );
			$this->assertStringContainsString( 'class="vecto-icon"', $svg, $name );
			$this->assertStringContainsString( '<path', $svg . '<path' );
		}
		$this->assertSame( Icons::svg( 'tools' ), Icons::svg( 'does-not-exist' ) );
		$this->assertArrayHasKey( 'svg', Icons::allowed_html() );
		$this->assertArrayHasKey( 'path', Icons::allowed_html() );
	}

	public function test_clean_report_reads_iso_checked_at_and_rejects_garbage() {
		$r               = $this->report();
		$r['checked_at'] = '2026-12-16T10:00:00Z';
		$ok              = Page::clean_report( $r );
		$this->assertIsArray( $ok );
		$this->assertSame( gmmktime( 10, 0, 0, 12, 16, 2026 ), $ok['checked_at'] );
		$this->assertStringContainsString( 'Last checked: December 16, 2026, 10:00 am', $this->text( Page::report_html( $ok ) ) );

		// A report saved before keeps its number.
		$r               = $this->report();
		$r['checked_at'] = 1700000000;
		$this->assertSame( 1700000000, Page::clean_report( $r )['checked_at'] );

		foreach ( array( 'not a date', '', true, array( 1 ), null, 0, -5 ) as $bad ) {
			$r               = $this->report();
			$r['checked_at'] = $bad;
			$this->assertNull( Page::clean_report( $r ), 'checked_at ' . var_export( $bad, true ) );
		}
	}

	/**
	 * The real scanner answer (shared/fixtures/deep-scan-response.json, written by the scanner's
	 * tests) goes through ScannerClient, clean_report() and the report HTML, like Run check.
	 */
	public function test_run_check_with_the_shared_scanner_answer() {
		$body = file_get_contents( fixture_path( 'deep-scan-response.json' ) );
		$this->assertIsString( $body, 'shared/fixtures/deep-scan-response.json is missing' );
		Functions\when( 'is_wp_error' )->justReturn( false );
		Functions\when( 'wp_remote_retrieve_response_code' )->justReturn( 200 );
		Functions\when( 'wp_remote_retrieve_body' )->alias(
			function ( $r ) {
				return $r['body'];
			}
		);
		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\when( 'check_ajax_referer' )->justReturn( 1 );
		$codes = $this->createMock( Codes::class );
		$codes->method( 'create' )->willReturn( 'RUNCODE' );
		$client = new ScannerClient(
			function () use ( $body ) {
				return array(
					'response' => array( 'code' => 200 ),
					'body'     => $body,
				);
			}
		);

		$saved = null;
		Functions\expect( 'update_option' )->once()->andReturnUsing(
			function ( $name, $value ) use ( &$saved ) {
				$saved = $value;
				return true;
			}
		);
		$sent = null;
		Functions\expect( 'wp_send_json_error' )->never();
		Functions\expect( 'wp_send_json_success' )->once()->andReturnUsing(
			function ( $data ) use ( &$sent ) {
				$sent = $data;
			}
		);
		Page::run_handler( $client, $codes );

		$want = json_decode( $body, true )['result']['structuredContent'];
		$this->assertSame( strtotime( $want['checked_at'] ), $saved['checked_at'] );
		$this->assertSame( $want['score'], $saved['score'] );
		$this->assertCount( count( $want['findings'] ), $saved['findings'] );
		$this->assertTrue( $saved['deep'] );
		$this->assertSame( 'checked', $saved['vulns'] );
		$text = $this->text( $sent['html'] );
		$this->assertStringContainsString( (string) $want['verdict'], $text );
		$this->assertStringContainsString( 'Last checked: December 16, 2026', $text );
		$this->assertStringContainsString( 'Source: Wordfence Intelligence', $text );
		foreach ( $want['findings'] as $f ) {
			$this->assertStringContainsString( $f['title'], $text );
		}
	}

	public function test_subfolder_site_sends_and_shows_the_folder() {
		Functions\when( 'home_url' )->justReturn( 'https://example.com/blog/' );
		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\when( 'check_ajax_referer' )->justReturn( 1 );
		$codes = $this->createMock( Codes::class );
		$codes->method( 'create' )->willReturn( 'RUNCODE' );
		$codes->method( 'active' )->willReturn( array() );
		$client = $this->createMock( ScannerClient::class );
		$client->expects( $this->once() )->method( 'run' )->with( 'https://example.com/blog/', 'RUNCODE' )->willReturn( array( 'ok' => false, 'report' => null, 'message' => 'x' ) );
		Functions\when( 'wp_send_json_error' )->justReturn( null );
		Page::run_handler( $client, $codes );

		$this->assertStringContainsString( 'Ask: Run a deep check of example.com/blog', $this->text( Page::page_html( 'access', $codes ) ) );
	}

	public function test_access_tab_shows_100_or_more_failed_tries() {
		$codes = $this->createMock( Codes::class );
		$codes->method( 'active' )->willReturn( array() );
		$codes->method( 'failuresLastHour' )->willReturn( Codes::MAX_FAILURES );
		$this->assertStringContainsString( 'Failed tries in the last hour: 100 or more', $this->text( Page::page_html( 'access', $codes ) ) );
	}

	public function test_allow_list_keeps_aria_hidden_on_the_spinner() {
		$allowed = Page::allowed_html();
		$this->assertTrue( $allowed['span']['aria-hidden'] );
	}

	/**
	 * Hooked callbacks as boot() registers them. WordPress calls them with do_action(),
	 * which passes no argument or one empty string. A typed parameter would throw a TypeError.
	 *
	 * @return array<string, array{0: string}>
	 */
	public function hooked_handlers(): array {
		return array(
			'ajax run'          => array( 'wp_ajax_wpsdc_run' ),
			'ajax create code'  => array( 'wp_ajax_wpsdc_create_code' ),
			'admin post cancel' => array( 'admin_post_wpsdc_cancel_codes' ),
		);
	}

	/**
	 * @dataProvider hooked_handlers
	 */
	public function test_hooked_handler_accepts_wordpress_arguments( string $hook ) {
		require_once dirname( __DIR__ ) . "/includes/Plugin.php";
		\WPSiteDoctor\Connector\Plugin::boot();
		$callbacks = array(
			'wp_ajax_wpsdc_run'            => array( Page::class, 'ajax_run' ),
			'wp_ajax_wpsdc_create_code'    => array( Page::class, 'ajax_create_code' ),
			'admin_post_wpsdc_cancel_codes' => array( Page::class, 'handle_cancel_codes' ),
		);
		$callback  = $callbacks[ $hook ];
		$this->assertNotFalse( has_action( $hook, $callback ) );

		Functions\when( 'current_user_can' )->justReturn( false );
		Functions\when( 'wp_send_json_error' )->alias(
			function () {
				throw new \RuntimeException( 'stop' );
			}
		);
		Functions\when( 'wp_die' )->alias(
			function () {
				throw new \RuntimeException( 'stop' );
			}
		);

		// Exactly how WP_Hook calls it: no arguments, then one empty string.
		foreach ( array( array(), array( '' ) ) as $args ) {
			try {
				call_user_func_array( $callback, $args );
				$this->fail( 'handler should stop at the capability check' );
			} catch ( \RuntimeException $e ) {
				$this->assertSame( 'stop', $e->getMessage() );
			}
		}
	}
}
