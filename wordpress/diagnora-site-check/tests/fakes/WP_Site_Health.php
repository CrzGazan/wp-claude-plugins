<?php
/**
 * Fake WP_Site_Health for tests. Not a test file.
 *
 * @package WPSiteDoctor\Connector
 */

// phpcs:disable

/**
 * Minimal stand-in. Records which methods were called.
 */
class WP_Site_Health {

	/** @var array */
	public static $called = array();

	/** @var int */
	public static $instances = 0;

	public function __construct() {
		++self::$instances;
	}

	public static function get_instance() {
		return new self();
	}

	public function get_test_php_version() {
		self::$called[] = 'php_version';
		return array( 'status' => 'good' );
	}

	public function get_test_php_extensions() {
		self::$called[] = 'php_extensions';
		return array( 'status' => 'recommended' );
	}

	public function get_test_sql_server() {
		self::$called[] = 'sql_server';
		throw new \RuntimeException( 'boom' );
	}

	public function get_test_ssl_support() {
		self::$called[] = 'ssl_support';
		return array( 'status' => 'good' );
	}

	public function get_test_https_status() {
		self::$called[] = 'https_status';
		return array( 'status' => 'good' );
	}

	public function get_test_dotorg_communication() {
		self::$called[] = 'dotorg_communication';
		return array( 'status' => 'good' );
	}
}
