<?php
/**
 * Scanner client tests.
 *
 * @package WPSiteDoctor\Connector
 */

namespace WPSiteDoctor\Connector\Tests;

use Brain\Monkey;
use Brain\Monkey\Functions;
use PHPUnit\Framework\TestCase;
use WPSiteDoctor\Connector\ScannerClient;

require_once dirname( __DIR__ ) . '/includes/ScannerClient.php';

class ScannerClientTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		Functions\stubTranslationFunctions();
		Functions\when( 'wp_json_encode' )->alias( 'json_encode' );
		Functions\when( 'wp_strip_all_tags' )->alias( 'strip_tags' );
		Functions\when( 'is_wp_error' )->alias(
			function ( $thing ) {
				return $thing instanceof \WP_Error;
			}
		);
		Functions\when( 'wp_remote_retrieve_response_code' )->alias(
			function ( $r ) {
				return $r['response']['code'];
			}
		);
		Functions\when( 'wp_remote_retrieve_body' )->alias(
			function ( $r ) {
				return $r['body'];
			}
		);
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	private function reply( array $payload, int $status = 200 ) {
		return array(
			'response' => array( 'code' => $status ),
			'body'     => json_encode( $payload ),
		);
	}

	private function structured( array $result ) {
		return $this->reply( array( 'jsonrpc' => '2.0', 'id' => 1, 'result' => array( 'structuredContent' => $result, 'isError' => false ) ) );
	}

	private function good_report() {
		return array(
			'url'         => 'https://example.com/',
			'deep'        => true,
			'score'       => 80,
			'verdict'     => 'Healthy',
			'areas'       => array(),
			'findings'    => array(),
			'error'       => null,
			'checked_at'  => '2023-11-14T22:13:20Z',
			'is_wordpress' => true,
			'vulns'       => 'checked',
		);
	}

	public function test_scanner_client_posts_deep_scan_json_rpc() {
		$seen   = array();
		$client = new ScannerClient(
			function ( $url, $args ) use ( &$seen ) {
				$seen = array( $url, $args );
				return $this->structured( $this->good_report() );
			}
		);
		$out = $client->run( 'https://example.com/', 'CODE123' );

		$this->assertSame( 'https://plugins.vecto.digital/site-doctor/mcp', $seen[0] );
		$this->assertSame( 60, $seen[1]['timeout'] );
		$this->assertSame( 1048576, $seen[1]['limit_response_size'] );
		$this->assertSame( 'application/json', $seen[1]['headers']['Content-Type'] );
		$this->assertStringContainsString( 'application/json', $seen[1]['headers']['Accept'] );
		$body = json_decode( $seen[1]['body'], true );
		$this->assertSame( '2.0', $body['jsonrpc'] );
		$this->assertSame( 'tools/call', $body['method'] );
		$this->assertSame( 'deep_scan', $body['params']['name'] );
		$this->assertSame( 'https://example.com/', $body['params']['arguments']['url'] );
		$this->assertSame( 'CODE123', $body['params']['arguments']['code'] );
		$this->assertTrue( $out['ok'] );
		$this->assertSame( 80, $out['report']['score'] );
	}

	public function test_scanner_client_keeps_unscored_report() {
		$r                 = $this->good_report();
		$r['score']        = null;
		$r['verdict']      = null;
		$r['public_error'] = 'blocked';
		$client            = new ScannerClient( function () use ( $r ) {
			return $this->structured( $r );
		} );
		$out = $client->run( 'https://example.com/', 'C' );
		$this->assertTrue( $out['ok'] );
		$this->assertNull( $out['report']['score'] );
	}

	public function test_scanner_client_maps_busy_and_errors() {
		$busy   = $this->reply( array( 'jsonrpc' => '2.0', 'id' => 1, 'result' => array( 'isError' => true, 'content' => array( array( 'type' => 'text', 'text' => 'Busy right now. Please try again in a minute.' ) ) ) ) );
		$client = new ScannerClient( function () use ( $busy ) {
			return $busy;
		} );
		$out = $client->run( 'https://example.com/', 'C' );
		$this->assertFalse( $out['ok'] );
		$this->assertNull( $out['report'] );
		$this->assertSame( 'Busy right now. Please try again in a minute.', $out['message'] );

		$expected = array(
			'connector_missing'    => 'We could not find the Diagnora Site Check plugin on your site.',
			'rest_blocked'         => 'Something on your site, like a security plugin, blocked the plugin from answering.',
			'site_password'        => 'asks for a password',
			'connector_redirected' => 'Your site moved to another address',
			'connector_error'      => 'The plugin on your site did not answer in the right way.',
			'unreachable'          => 'open to the public internet',
			'blocked'              => 'stopped our check',
			'redirect_loop'        => 'in a loop',
			'dns_failed'           => 'could not find that address',
			'private_address'      => 'not a public website',
			'invalid_url'          => 'does not look like a website address',
			'internal_error'       => 'Something went wrong on our side.',
			'code_invalid'         => 'one-time code',
			'code_expired'         => 'one-time code',
			'something_new'        => 'Please try again',
		);
		foreach ( $expected as $code => $fragment ) {
			$r          = $this->good_report();
			$r['error'] = $code;
			$r['score'] = null;
			$c          = new ScannerClient( function () use ( $r ) {
				return $this->structured( $r );
			} );
			$out = $c->run( 'https://example.com/', 'C' );
			$this->assertFalse( $out['ok'], $code );
			$this->assertNull( $out['report'], $code );
			$this->assertStringContainsString( $fragment, $out['message'], $code );
			$this->assertStringNotContainsString( "\xE2\x80\x94", $out['message'] );
		}

		// A JSON-RPC protocol error.
		$c   = new ScannerClient( function () {
			return $this->reply( array( 'jsonrpc' => '2.0', 'id' => null, 'error' => array( 'code' => -32602, 'message' => 'Invalid params' ) ) );
		} );
		$out = $c->run( 'https://example.com/', 'C' );
		$this->assertFalse( $out['ok'] );
		$this->assertStringNotContainsString( 'Invalid params', $out['message'] );

		// Non-JSON body and non-200 status.
		$c   = new ScannerClient( function () {
			return array( 'response' => array( 'code' => 502 ), 'body' => '<html>bad gateway</html>' );
		} );
		$out = $c->run( 'https://example.com/', 'C' );
		$this->assertFalse( $out['ok'] );
		$this->assertStringContainsString( 'try again', $out['message'] );
	}

	public function test_scanner_client_network_failure_message() {
		$client = new ScannerClient( function () {
			return new \WP_Error( 'http_request_failed', 'cURL error 28' );
		} );
		$out = $client->run( 'https://example.com/', 'C' );
		$this->assertFalse( $out['ok'] );
		$this->assertNull( $out['report'] );
		$this->assertSame( 'Could not reach the WP Site Doctor scanner. Please try again in a few minutes.', $out['message'] );
		$this->assertStringNotContainsString( 'cURL', $out['message'] );
	}

	public function test_tool_error_text_is_trimmed_and_plain() {
		$long   = str_repeat( 'x', 1000 );
		$client = new ScannerClient( function () use ( $long ) {
			return $this->reply( array( 'result' => array( 'isError' => true, 'content' => array( array( 'text' => "<b>$long</b>" ) ) ) ) );
		} );
		$out = $client->run( 'https://example.com/', 'C' );
		$this->assertLessThanOrEqual( 300, strlen( $out['message'] ) );
		$this->assertStringNotContainsString( '<b>', $out['message'] );
	}
}
