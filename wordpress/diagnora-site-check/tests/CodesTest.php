<?php
/**
 * Access code tests.
 *
 * @package WPSiteDoctor\Connector
 */

namespace WPSiteDoctor\Connector\Tests;

use Brain\Monkey;
use Brain\Monkey\Functions;
use PHPUnit\Framework\TestCase;
use WPSiteDoctor\Connector\Codes;

class CodesTest extends TestCase {

	/** @var array */
	private $options = array();

	/** @var array */
	private $autoload = array();

	/** @var int */
	private $time = 1000000;

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		require_once dirname( __DIR__ ) . '/includes/Codes.php';
		$this->options  = array();
		$this->autoload = array();
		$this->time     = 1000000;

		Functions\when( 'get_option' )->alias(
			function ( $name, $default = false ) {
				return array_key_exists( $name, $this->options ) ? $this->options[ $name ] : $default;
			}
		);
		Functions\when( 'update_option' )->alias(
			function ( $name, $value, $autoload = null ) {
				$this->options[ $name ]  = $value;
				$this->autoload[ $name ] = $autoload;
				return true;
			}
		);
		Functions\when( 'delete_option' )->alias(
			function ( $name ) {
				unset( $this->options[ $name ] );
				return true;
			}
		);
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	private function codes(): Codes {
		return new Codes(
			function () {
				return $this->time;
			}
		);
	}

	public function test_create_returns_43_char_base64url() {
		$code = $this->codes()->create( 'claude' );
		$this->assertMatchesRegularExpression( '/^[A-Za-z0-9_-]{43}$/', $code );
		$this->assertNotSame( $code, $this->codes()->create( 'claude' ) );
	}

	public function test_only_hash_stored() {
		$code = $this->codes()->create( 'claude' );
		$this->assertStringNotContainsString( $code, serialize( $this->options ) );
		$row = $this->options['wpsdc_codes'][0];
		$this->assertSame( hash( 'sha256', $code ), $row['hash'] );
		$this->assertSame( array( 'hash', 'kind', 'expires' ), array_keys( $row ) );
		$this->assertFalse( $this->autoload['wpsdc_codes'] );
	}

	public function test_verify_ok_invalid_expired() {
		$codes = $this->codes();
		$code  = $codes->create( 'claude' );
		$this->assertSame( 'ok', $codes->verify( $code ) );
		$this->assertSame( 'invalid', $codes->verify( str_repeat( 'A', 43 ) ) );
		$this->assertSame( 'invalid', $codes->verify( 'short' ) );
		$this->assertSame( 'invalid', $codes->verify( '' ) );
		$this->assertSame( 'invalid', $codes->verify( $code . "\n" ) );
		$this->time += 3601;
		$this->assertSame( 'expired', $codes->verify( $code ) );
	}

	public function test_claude_code_lasts_one_hour() {
		$codes = $this->codes();
		$code  = $codes->create( 'claude' );
		$this->assertSame( $this->time + 3600, $this->options['wpsdc_codes'][0]['expires'] );
		$this->time += 3599;
		$this->assertSame( 'ok', $codes->verify( $code ) );
		$this->assertSame( 'ok', $codes->verify( $code ) );
	}

	public function test_max_three_claude_codes_drops_oldest() {
		$codes = $this->codes();
		$first = $codes->create( 'claude' );
		$codes->create( 'claude' );
		$codes->create( 'claude' );
		$run = $codes->create( 'run' );
		$codes->create( 'claude' );
		$this->assertSame( 'invalid', $codes->verify( $first ) );
		$claude = array_filter(
			$codes->active(),
			function ( $c ) {
				return 'claude' === $c['kind'];
			}
		);
		$this->assertCount( 3, $claude );
		$this->assertSame( 'ok', $codes->verify( $run ) );
	}

	public function test_run_code_single_use_120s() {
		$codes = $this->codes();
		$code  = $codes->create( 'run' );
		$this->assertSame( $this->time + 120, $this->options['wpsdc_codes'][0]['expires'] );
		$this->assertSame( 'ok', $codes->verify( $code ) );
		$this->assertSame( 'invalid', $codes->verify( $code ) );
		$this->assertSame( 'invalid', $this->codes()->verify( $code ) );

		$late = $codes->create( 'run' );
		$this->time += 121;
		$this->assertSame( 'expired', $codes->verify( $late ) );
	}

	public function test_expired_entries_pruned_on_write() {
		$codes = $this->codes();
		$codes->create( 'run' );
		$this->time += 500;
		$codes->create( 'claude' );
		$this->assertCount( 1, $this->options['wpsdc_codes'] );
		$this->assertSame( 'claude', $this->options['wpsdc_codes'][0]['kind'] );
	}

	public function test_cancel_all() {
		$codes = $this->codes();
		$a     = $codes->create( 'claude' );
		$codes->create( 'run' );
		$codes->cancelAll();
		$this->assertSame( array(), $codes->active() );
		$this->assertSame( 'invalid', $codes->verify( $a ) );
	}

	public function test_active_lists_kind_and_expires_only() {
		$codes = $this->codes();
		$codes->create( 'claude' );
		$this->assertSame( array( array( 'kind' => 'claude', 'expires' => $this->time + 3600 ) ), $codes->active() );
	}

	public function test_failures_last_hour_pruned() {
		$codes = $this->codes();
		$codes->recordFailure();
		$this->time += 1800;
		$codes->recordFailure();
		$this->assertSame( 2, $codes->failuresLastHour() );
		$this->time += 1801;
		$this->assertSame( 1, $codes->failuresLastHour() );
		$codes->recordFailure();
		$this->assertCount( 2, $this->options['wpsdc_failed_tries'] );
		$this->assertFalse( $this->autoload['wpsdc_failed_tries'] );
	}

	public function test_failures_stop_being_written_at_100_in_an_hour() {
		$this->options['wpsdc_failed_tries'] = range( 1000000 - 99, 1000000 - 1 );
		$this->codes()->recordFailure();
		$this->assertCount( 100, $this->options['wpsdc_failed_tries'] );
		$this->assertSame( 1000000, end( $this->options['wpsdc_failed_tries'] ) );

		// At 100 in the last hour, a failed try writes nothing to the database.
		$writes = 0;
		Functions\when( 'update_option' )->alias(
			function () use ( &$writes ) {
				++$writes;
				return true;
			}
		);
		$this->time += 5;
		$this->codes()->recordFailure();
		$this->assertSame( 0, $writes );
		$this->assertSame( 100, $this->codes()->failuresLastHour() );

		// Old data with more rows is not written either while the hour is full.
		$this->options['wpsdc_failed_tries'] = range( 1000000 - 1200, 1000000 - 1 );
		$this->codes()->recordFailure();
		$this->assertSame( 0, $writes );

		// After the hour, writing starts again.
		$this->time += 3600;
		$this->codes()->recordFailure();
		$this->assertSame( 1, $writes );
	}

	public function test_bad_stored_data_is_ignored() {
		$this->options['wpsdc_codes'] = 'junk';
		$this->assertSame( array(), $this->codes()->active() );
		$this->assertSame( 'invalid', $this->codes()->verify( str_repeat( 'A', 43 ) ) );
	}
}
