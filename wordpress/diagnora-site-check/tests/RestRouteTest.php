<?php
/**
 * REST route tests.
 *
 * @package WPSiteDoctor\Connector
 */

namespace WPSiteDoctor\Connector\Tests;

use Brain\Monkey;
use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use PHPUnit\Framework\TestCase;
use WPSiteDoctor\Connector\Codes;
use WPSiteDoctor\Connector\DataCollector;
use WPSiteDoctor\Connector\RestRoute;

require_once dirname( __DIR__ ) . '/includes/Codes.php';
require_once dirname( __DIR__ ) . '/includes/DataCollector.php';
require_once dirname( __DIR__ ) . '/includes/RestRoute.php';

class RestRouteTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	private function request( $code = null, $route = '/site-doctor/v1/report' ) {
		$req = new \WP_REST_Request( 'GET', $route );
		if ( null !== $code ) {
			$req->set_header( 'X-Site-Doctor-Code', $code );
		}
		return $req;
	}

	private function route( $codes, $collector = null ) {
		$collector = $collector ? $collector : $this->createMock( DataCollector::class );
		return new RestRoute( $codes, $collector );
	}

	public function test_route_registered_get_only() {
		$captured = array();
		Functions\expect( 'register_rest_route' )->once()->andReturnUsing(
			function ( $ns, $path, $args ) use ( &$captured ) {
				$captured = array( $ns, $path, $args );
			}
		);
		Filters\expectAdded( 'rest_post_dispatch' )->once();
		$route = $this->route( $this->createMock( Codes::class ) );
		$route->register();

		$this->assertSame( 'site-doctor/v1', $captured[0] );
		$this->assertSame( '/report', $captured[1] );
		$this->assertSame( 'GET', $captured[2]['methods'] );
		$this->assertSame( array( $route, 'handle' ), $captured[2]['callback'] );
		$this->assertSame( '__return_true', $captured[2]['permission_callback'] );
	}

	/** Every answer, good or bad, must tell cache plugins not to store it. */
	public function test_answers_are_never_cached() {
		\Brain\Monkey\Actions\expectDone( 'litespeed_control_set_nocache' )->times( 3 );
		foreach ( array( 'ok', 'invalid', 'expired' ) as $state ) {
			$codes = $this->createMock( Codes::class );
			$codes->method( 'verify' )->willReturn( $state );
			$collector = $this->createMock( DataCollector::class );
			$collector->method( 'collect' )->willReturn( array() );
			$route = $this->route( $codes, $collector );
			$res = $route->handle( $this->request( 'x' ) );
			$this->assertTrue( DONOTCACHEPAGE );
			if ( 'ok' === $state ) {
				$this->assertSame( 'no-cache', $res->get_headers()['X-LiteSpeed-Cache-Control'] );
			}
		}
	}

	public function test_clear_cached_copy_purges_the_report_address() {
		Functions\when( 'rest_url' )->alias(
			function ( $p ) {
				return 'https://x.com/wp-json/' . $p;
			}
		);
		\Brain\Monkey\Actions\expectDone( 'litespeed_purge_url' )->once()->with( 'https://x.com/wp-json/site-doctor/v1/report' );
		RestRoute::clear_cached_copy();
		$this->addToAssertionCount( 1 );
	}

	public function test_missing_header_invalid_and_counted() {
		$codes = $this->createMock( Codes::class );
		$codes->expects( $this->once() )->method( 'verify' )->with( '' )->willReturn( 'invalid' );
		$codes->expects( $this->once() )->method( 'recordFailure' );
		$collector = $this->createMock( DataCollector::class );
		$collector->expects( $this->never() )->method( 'collect' );

		$res = $this->route( $codes, $collector )->handle( $this->request() );

		$this->assertInstanceOf( \WP_Error::class, $res );
		$this->assertSame( 'wpsdc_code_invalid', $res->get_error_code() );
		$this->assertSame( 'Code not valid.', $res->get_error_message() );
		$this->assertSame( array( 'status' => 401 ), $res->get_error_data() );
	}

	public function test_expired_code() {
		$codes = $this->createMock( Codes::class );
		$codes->method( 'verify' )->with( 'abc' )->willReturn( 'expired' );
		$codes->expects( $this->once() )->method( 'recordFailure' );

		$res = $this->route( $codes )->handle( $this->request( 'abc' ) );

		$this->assertSame( 'wpsdc_code_expired', $res->get_error_code() );
		$this->assertSame( 'Code expired.', $res->get_error_message() );
		$this->assertSame( array( 'status' => 401 ), $res->get_error_data() );
		$this->assertStringNotContainsString( 'abc', serialize( $res ) );
	}

	public function test_ok_returns_collect_no_store() {
		$codes = $this->createMock( Codes::class );
		$codes->method( 'verify' )->with( 'good' )->willReturn( 'ok' );
		$codes->expects( $this->never() )->method( 'recordFailure' );
		$collector = $this->createMock( DataCollector::class );
		$collector->expects( $this->once() )->method( 'collect' )->willReturn( array( 'wp' => '6.5' ) );

		$res = $this->route( $codes, $collector )->handle( $this->request( 'good' ) );

		$this->assertInstanceOf( \WP_REST_Response::class, $res );
		$this->assertSame( 200, $res->get_status() );
		$this->assertSame( array( 'wp' => '6.5' ), $res->get_data() );
		$this->assertSame( 'no-store, private', $res->get_headers()['Cache-Control'] );
		$this->assertSame( 'noindex', $res->get_headers()['X-Robots-Tag'] );
	}

	public function test_query_param_code_ignored() {
		$codes = $this->createMock( Codes::class );
		$codes->expects( $this->once() )->method( 'verify' )->with( '' )->willReturn( 'invalid' );
		$codes->expects( $this->once() )->method( 'recordFailure' );
		$req = $this->request();
		$req->set_param( 'code', 'good' );
		$req->set_param( 'X-Site-Doctor-Code', 'good' );

		$res = $this->route( $codes )->handle( $req );

		$this->assertSame( 'wpsdc_code_invalid', $res->get_error_code() );
	}

	public function test_headers_added_to_error_responses_on_this_route_only() {
		$route = $this->route( $this->createMock( Codes::class ) );

		$err = new \WP_REST_Response( array( 'code' => 'wpsdc_code_invalid' ), 401 );
		$out = $route->addHeaders( $err, null, $this->request( null ) );
		$this->assertSame( 'no-store, private', $out->get_headers()['Cache-Control'] );
		$this->assertSame( 'noindex', $out->get_headers()['X-Robots-Tag'] );

		$other = new \WP_REST_Response( array(), 200 );
		$out   = $route->addHeaders( $other, null, $this->request( null, '/wp/v2/posts' ) );
		$this->assertArrayNotHasKey( 'Cache-Control', $out->get_headers() );
	}
}
