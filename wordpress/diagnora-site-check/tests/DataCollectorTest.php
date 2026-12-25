<?php
/**
 * Inside data collector tests.
 *
 * @package WPSiteDoctor\Connector
 */

namespace WPSiteDoctor\Connector\Tests;

use Brain\Monkey;
use Brain\Monkey\Functions;
use PHPUnit\Framework\TestCase;
use WPSiteDoctor\Connector\DataCollector;

require_once dirname( __DIR__ ) . '/includes/DataCollector.php';

/**
 * Fake database object.
 */
class FakeWpdb {

	/** @var string */
	public $options = 'wp_options';

	/** @var array */
	public $queries = array();

	/** @var array */
	public $values;

	public function __construct( array $values = array() ) {
		$this->values = $values;
	}

	/** @var string */
	public $base_prefix = 'wp_';

	/** @var array */
	public $log = array();

	public function suppress_errors( $suppress = true ) {
		$this->log[] = 'suppress:' . var_export( $suppress, true );
		return false;
	}

	public function esc_like( $text ) {
		return addcslashes( $text, '_%\\' );
	}

	public function prepare( $query, ...$args ) {
		foreach ( $args as $arg ) {
			$query = preg_replace( '/%s/', "'" . $arg . "'", $query, 1 );
		}
		return $query;
	}

	public function get_var( $query ) {
		$this->log[]     = 'get_var';
		$this->queries[] = $query;
		if ( false !== strpos( $query, 'information_schema' ) ) {
			return array_key_exists( 'db', $this->values ) ? $this->values['db'] : null;
		}
		return array_key_exists( 'autoload', $this->values ) ? $this->values['autoload'] : null;
	}
}

/**
 * Collector that reports a fixed free-space value.
 */
class FreeSpaceCollector extends DataCollector {

	/** @var mixed */
	public $free = false;

	/** @var array */
	public $ini = array();

	protected function ini( string $name ) {
		return array_key_exists( $name, $this->ini ) ? $this->ini[ $name ] : parent::ini( $name );
	}

	protected function disk_free_bytes() {
		return $this->free;
	}
}

class DataCollectorTest extends TestCase {

	/** @var array */
	private $transients = array();

	/** @var array */
	private $plugins = array();

	/** @var array */
	private $active = array();

	/** @var array */
	private $options = array();

	/** @var array */
	private $tmp = array();

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		Functions\when( 'wp_json_encode' )->alias( 'json_encode' );
		Functions\when( 'wp_strip_all_tags' )->alias( 'strip_tags' );
		if ( ! defined( 'WPSDC_VERSION' ) ) {
			define( 'WPSDC_VERSION', '0.1.5' );
		}
		require_once dirname( __DIR__ ) . '/includes/DataCollector.php';

		$this->transients = array();
		$this->plugins    = array();
		$this->active     = array();
		$this->options    = array(
			'blog_public'          => '1',
			'permalink_structure'  => '/%postname%/',
		);

		Functions\when( 'get_bloginfo' )->justReturn( '6.7.1' );
		Functions\when( 'get_site_transient' )->alias(
			function ( $name ) {
				return array_key_exists( $name, $this->transients ) ? $this->transients[ $name ] : false;
			}
		);
		Functions\when( 'get_plugins' )->alias(
			function () {
				return $this->plugins;
			}
		);
		Functions\when( 'is_plugin_active' )->alias(
			function ( $file ) {
				return in_array( $file, $this->active, true );
			}
		);
		Functions\when( 'wp_get_themes' )->justReturn( array() );
		Functions\when( 'get_stylesheet' )->justReturn( 'astra' );
		Functions\when( 'get_users' )->justReturn( array( 1, 2 ) );
		Functions\when( 'username_exists' )->justReturn( null );
		Functions\when( 'get_option' )->alias(
			function ( $name, $default = false ) {
				return array_key_exists( $name, $this->options ) ? $this->options[ $name ] : $default;
			}
		);
		Functions\when( 'wp_using_ext_object_cache' )->justReturn( false );
		Functions\when( '_get_cron_array' )->justReturn( array() );
		Functions\when( 'get_site_option' )->alias(
			function ( $name, $default = false ) {
				return array_key_exists( $name, $this->options ) ? $this->options[ $name ] : $default;
			}
		);
		Functions\when( 'wp_next_scheduled' )->justReturn( false );
		Functions\when( 'is_admin' )->justReturn( false );
	}

	protected function tearDown(): void {
		foreach ( $this->tmp as $file ) {
			if ( file_exists( $file ) ) {
				unlink( $file );
			}
		}
		Monkey\tearDown();
		parent::tearDown();
	}

	private function collector( array $constants = array(), array $db = array(), $class = DataCollector::class ) {
		return new $class( $constants, new FakeWpdb( $db ) );
	}

	private function plugin( string $file, string $name, string $version ): void {
		$this->plugins[ $file ] = array(
			'Name'    => $name,
			'Version' => $version,
		);
	}

	private function tmp_file( string $content ): string {
		$path        = tempnam( sys_get_temp_dir(), 'wpsdc-log' );
		$this->tmp[] = $path;
		file_put_contents( $path, $content );
		return $path;
	}

	public function test_shape_matches_contract(): void {
		$this->plugin( 'akismet/akismet.php', 'Akismet', '5.3' );
		$this->active[] = 'akismet/akismet.php';
		$this->transients['update_plugins'] = (object) array(
			'response' => array(
				'akismet/akismet.php' => (object) array( 'new_version' => '5.3.1' ),
			),
		);
		$this->transients['update_core'] = (object) array(
			'updates' => array( (object) array( 'response' => 'upgrade', 'current' => '6.7.2' ) ),
		);
		$theme = new class() {
			public function get_stylesheet() {
				return 'astra';
			}
			public function get( $key ) {
				return 'Name' === $key ? 'Astra' : '4.6';
			}
		};
		$other = new class() {
			public function get_stylesheet() {
				return 'twentytwentyfour';
			}
			public function get( $key ) {
				return 'Name' === $key ? 'Twenty Twenty-Four' : '1.2';
			}
		};
		Functions\when( 'wp_get_themes' )->justReturn( array( 'astra' => $theme, 'twentytwentyfour' => $other ) );
		$this->transients['update_themes'] = (object) array(
			'response' => array( 'astra' => array( 'new_version' => '4.7' ) ),
		);
		Functions\when( 'username_exists' )->justReturn( 1 );

		$out = $this->collector(
			array(
				'WP_DEBUG'          => true,
				'DB_NAME'           => 'wp',
				'WP_AUTO_UPDATE_CORE' => true,
				'DISALLOW_FILE_EDIT' => true,
			),
			array(
				'db'       => '126353408',
				'autoload' => '819200',
			)
		)->collect();

		$this->assertSame( 1, $out['schema_version'] );
		$this->assertSame( '0.1.5', $out['plugin_version'] );
		$this->assertSame( '6.7.1', $out['wp']['version'] );
		$this->assertSame( '6.7.2', $out['wp']['core_update'] );
		$this->assertSame( 'all', $out['wp']['core_auto_updates'] );
		$this->assertArrayHasKey( 'memory_limit_mb', $out['php'] );
		$this->assertArrayHasKey( 'max_execution_time', $out['php'] );
		$this->assertArrayHasKey( 'upload_max_mb', $out['php'] );
		$this->assertIsString( $out['php']['version'] );
		$this->assertSame(
			array(
				array(
					'slug'    => 'akismet',
					'name'    => 'Akismet',
					'version' => '5.3',
					'active'  => true,
					'update'  => '5.3.1',
				),
			),
			$out['plugins']
		);
		$this->assertSame(
			array(
				'slug'    => 'astra',
				'name'    => 'Astra',
				'version' => '4.6',
				'update'  => '4.7',
			),
			$out['themes']['active']
		);
		$this->assertSame(
			array( array( 'slug' => 'twentytwentyfour', 'version' => '1.2' ) ),
			$out['themes']['inactive']
		);
		$this->assertNull( $out['themes']['parent'] );
		$this->assertSame( array( 'admin_count' => 2, 'admin_login_exists' => true ), $out['users'] );
		$this->assertSame(
			array(
				'file_edit_disabled' => true,
				'wp_debug'           => true,
				'debug_display'      => true,
				'script_debug'       => false,
				'search_discouraged' => false,
				'plain_permalinks'   => false,
			),
			$out['flags']
		);
		$this->assertSame( array(), $out['site_health'] );
		$this->assertSame( 120.5, $out['db']['size_mb'] );
		$this->assertSame( 800, $out['db']['autoload_kb'] );
		$this->assertSame( 0, $out['db']['cron_overdue'] );
		$this->assertFalse( $out['object_cache'] );
		$this->assertFalse( $out['woocommerce'] );
		$this->assertArrayHasKey( 'errors', $out );
		$this->assertFalse( $out['backup_plugin'] );
		$this->assertArrayHasKey( 'disk_free_mb', $out );
		$this->assertSame(
			array(
				'schema_version', 'plugin_version', 'wp', 'php', 'plugins', 'themes', 'users', 'flags',
				'site_health', 'db', 'object_cache', 'woocommerce', 'errors', 'backup_plugin', 'disk_free_mb',
			),
			array_keys( $out )
		);
	}

	public function test_no_names_or_emails(): void {
		Functions\when( 'get_users' )->justReturn(
			array(
				(object) array( 'ID' => 1, 'user_email' => 'boss@example.com', 'user_login' => 'bossman' ),
				(object) array( 'ID' => 2, 'user_email' => 'two@example.com', 'user_login' => 'second' ),
			)
		);
		$this->options['admin_email'] = 'owner@example.com';
		$this->options['blogname']    = 'Secret Blog Name';
		$json                         = json_encode( $this->collector()->collect() );
		foreach ( array( 'boss@example.com', 'bossman', 'two@example.com', 'second', 'owner@example.com', 'Secret Blog Name', 'example.com' ) as $needle ) {
			$this->assertStringNotContainsString( $needle, $json );
		}
	}

	public function test_missing_transients_give_null_updates(): void {
		$this->plugin( 'akismet/akismet.php', 'Akismet', '5.3' );
		$out = $this->collector()->collect();
		$this->assertNull( $out['wp']['core_update'] );
		$this->assertNull( $out['plugins'][0]['update'] );
		$this->assertSame( 'minor', $out['wp']['core_auto_updates'] );
	}

	public function test_error_log_counts_last_7_days(): void {
		$new = gmdate( 'd-M-Y H:i:s', time() - 3600 ) . ' UTC';
		$old = gmdate( 'd-M-Y H:i:s', time() - 30 * 86400 ) . ' UTC';
		$log = "[$new] PHP Fatal error:  Uncaught secret-text in /x.php\n" .
			"[$new] PHP Warning:  a\n[$new] PHP Warning:  b\n" .
			"[$new] PHP Notice:  n\n[$new] PHP Deprecated:  d\n" .
			"[$old] PHP Fatal error:  old\n[$old] PHP Warning:  old\n" .
			"stack trace line without date PHP Warning\n";
		$path = $this->tmp_file( $log );

		$out = $this->collector( array( 'WP_DEBUG_LOG' => $path ) )->collect();
		$this->assertSame(
			array( 'fatal' => 1, 'warning' => 2, 'notice' => 1, 'deprecated' => 1 ),
			$out['errors']
		);
		$this->assertStringNotContainsString( 'secret-text', json_encode( $out ) );
	}

	public function test_debug_log_true_uses_content_dir(): void {
		$dir = sys_get_temp_dir() . '/wpsdc-content-' . uniqid();
		mkdir( $dir );
		$new = gmdate( 'd-M-Y H:i:s' ) . ' UTC';
		file_put_contents( $dir . '/debug.log', "[$new] PHP Notice:  x\n" );
		$this->tmp[] = $dir . '/debug.log';
		$out         = $this->collector( array( 'WP_DEBUG_LOG' => true, 'WP_CONTENT_DIR' => $dir ) )->collect();
		$this->assertSame( 1, $out['errors']['notice'] );
		unlink( $dir . '/debug.log' );
		rmdir( $dir );
	}

	public function test_unreadable_log_gives_null(): void {
		$dir = sys_get_temp_dir() . '/wpsdc-dir-' . uniqid();
		mkdir( $dir );
		$out = $this->collector( array( 'WP_DEBUG_LOG' => $dir ) )->collect();
		$this->assertNull( $out['errors'], 'a directory is not a regular file' );
		rmdir( $dir );

		$out = $this->collector( array( 'WP_DEBUG_LOG' => '/nonexistent/wpsdc/debug.log' ) )->collect();
		$this->assertNull( $out['errors'] );

		$out = $this->collector()->collect();
		$this->assertNull( $out['errors'], 'logging off' );
	}

	public function test_log_over_20mb_gives_null(): void {
		$path        = tempnam( sys_get_temp_dir(), 'wpsdc-big' );
		$this->tmp[] = $path;
		$handle      = fopen( $path, 'w' );
		ftruncate( $handle, 20 * 1024 * 1024 + 1 );
		fclose( $handle );
		$out = $this->collector( array( 'WP_DEBUG_LOG' => $path ) )->collect();
		$this->assertNull( $out['errors'] );
	}

	public function test_disk_free_space_disabled_gives_null(): void {
		$collector       = $this->collector( array(), array(), FreeSpaceCollector::class );
		$collector->free = false;
		$this->assertNull( $collector->collect()['disk_free_mb'] );

		$collector->free = 20480 * 1048576 + 5;
		$this->assertSame( 20480, $collector->collect()['disk_free_mb'] );
	}

	public function test_300_plugins_json_under_60kb(): void {
		for ( $i = 1; $i <= 300; $i++ ) {
			$file = "plugin-number-$i/plugin-number-$i.php";
			$this->plugin( $file, "Plugin Number $i With A Fairly Long Display Name", "$i.2.3" );
			$this->active[] = $file;
		}
		$out = $this->collector()->collect();
		$this->assertCount( 300, $out['plugins'] );
		$this->assertLessThan( 60000, strlen( json_encode( $out ) ) );
	}

	public function test_oversized_output_is_trimmed_and_plugins_capped_at_400(): void {
		for ( $i = 1; $i <= 450; $i++ ) {
			$file = "p$i/p$i.php";
			$this->plugin( $file, str_repeat( 'N', 300 ), str_repeat( '9', 300 ) );
			$this->active[] = $file;
		}
		$out = $this->collector()->collect();
		$this->assertLessThan( 60000, strlen( json_encode( $out ) ) );
		$this->assertLessThanOrEqual( 400, count( $out['plugins'] ) );
		$this->assertSame( 200, strlen( $out['plugins'][0]['name'] ) );
	}

	public function test_plain_permalinks_flag(): void {
		$this->options['permalink_structure'] = '';
		$this->assertTrue( $this->collector()->collect()['flags']['plain_permalinks'] );
		$this->options['permalink_structure'] = '/%postname%/';
		$this->assertFalse( $this->collector()->collect()['flags']['plain_permalinks'] );
	}

	public function test_file_mods_off_also_turns_the_file_editor_off(): void {
		$this->assertTrue( $this->collector( array( 'DISALLOW_FILE_MODS' => true ) )->collect()['flags']['file_edit_disabled'] );
		$this->assertTrue( $this->collector( array( 'DISALLOW_FILE_EDIT' => true ) )->collect()['flags']['file_edit_disabled'] );
		$this->assertFalse( $this->collector()->collect()['flags']['file_edit_disabled'] );
	}

	public function test_search_discouraged_flag(): void {
		$this->options['blog_public'] = '0';
		$this->assertTrue( $this->collector()->collect()['flags']['search_discouraged'] );
	}

	public function test_strings_are_stripped_and_clamped(): void {
		$this->plugin( 'x/x.php', '<b>Bold</b>' . str_repeat( 'a', 300 ), '1.0<script>alert(1)</script>' );
		$out = $this->collector()->collect();
		$this->assertSame( 200, strlen( $out['plugins'][0]['name'] ) );
		$this->assertStringStartsWith( 'Bold', $out['plugins'][0]['name'] );
		$this->assertSame( '1.0alert(1)', $out['plugins'][0]['version'] );
	}

	public function test_single_file_plugin_slug_and_backup_plugin(): void {
		$this->plugin( 'hello.php', 'Hello', '1' );
		$this->plugin( 'updraftplus/updraftplus.php', 'UpdraftPlus', '1' );
		$out = $this->collector()->collect();
		$slugs = array_column( $out['plugins'], 'slug' );
		sort( $slugs );
		$this->assertSame( array( 'hello', 'updraftplus' ), $slugs );
		$this->assertFalse( $out['backup_plugin'], 'inactive backup plugin does not count' );
		$this->active[] = 'updraftplus/updraftplus.php';
		$this->assertTrue( $this->collector()->collect()['backup_plugin'] );
	}

	public function test_php_limits_are_converted(): void {
		$set = function ( $mem, $upload, $post ) {
			$c      = $this->collector( array(), array(), FreeSpaceCollector::class );
			$c->ini = array(
				'memory_limit'        => $mem,
				'max_execution_time'  => '30',
				'upload_max_filesize' => $upload,
				'post_max_size'       => $post,
			);
			return $c;
		};
		$php = $set( '256M', '64M', '32M' )->collect()['php'];
		$this->assertSame( 256, $php['memory_limit_mb'] );
		$this->assertSame( 30, $php['max_execution_time'] );
		$this->assertSame( 32, $php['upload_max_mb'] );

		$php = $set( '1G', '2M', '8M' )->collect()['php'];
		$this->assertSame( 1024, $php['memory_limit_mb'] );
		$this->assertSame( 2, $php['upload_max_mb'] );

		$php = $set( '-1', '1024K', '0' )->collect()['php'];
		$this->assertSame( -1, $php['memory_limit_mb'] );
		$this->assertSame( 1, $php['upload_max_mb'] );

		$this->assertSame( 128, $set( '134217728', '64M', '64M' )->collect()['php']['memory_limit_mb'] );

		$php = $set( 'lots', 'x', 'y' )->collect()['php'];
		$this->assertNull( $php['memory_limit_mb'] );
		$this->assertNull( $php['upload_max_mb'] );
	}

	public function test_cron_overdue_counts_events_over_one_hour_late(): void {
		$now = time();
		Functions\when( '_get_cron_array' )->justReturn(
			array(
				$now - 7200 => array( 'a' => array( 'k' => array() ), 'b' => array( 'k' => array() ) ),
				$now - 1800 => array( 'c' => array( 'k' => array() ) ),
				$now + 600  => array( 'd' => array( 'k' => array() ) ),
				'version'   => 2,
			)
		);
		$this->assertSame( 2, $this->collector()->collect()['db']['cron_overdue'] );
	}

	public function test_db_failures_give_null(): void {
		$out = $this->collector( array(), array() )->collect();
		$this->assertNull( $out['db']['size_mb'] );
		$this->assertNull( $out['db']['autoload_kb'] );
	}

	public function test_site_health_runs_only_listed_local_tests(): void {
		require_once __DIR__ . '/fakes/WP_Site_Health.php';
		\WP_Site_Health::$called = array();
		Functions\when( 'wp_next_scheduled' )->justReturn( time() + 3600 );
		$out = $this->collector()->collect();
		$this->assertSame(
			array(
				array( 'test' => 'php_extensions', 'status' => 'recommended' ),
				array( 'test' => 'ssl_support', 'status' => 'good' ),
			),
			$out['site_health']
		);
		$this->assertSame( array( 'php_extensions', 'sql_server', 'ssl_support' ), \WP_Site_Health::$called );
	}

	public function test_site_health_skipped_without_scheduled_event_and_writes_nothing(): void {
		require_once __DIR__ . '/fakes/WP_Site_Health.php';
		\WP_Site_Health::$called    = array();
		\WP_Site_Health::$instances = 0;
		Functions\when( 'wp_next_scheduled' )->justReturn( false );
		Functions\expect( 'wp_schedule_event' )->never();
		Functions\expect( 'update_option' )->never();
		$out = $this->collector()->collect();
		$this->assertSame( array(), $out['site_health'] );
		$this->assertSame( 0, \WP_Site_Health::$instances, 'constructor must not run' );
		$this->assertSame( array(), \WP_Site_Health::$called );
	}

	/**
	 * @dataProvider auto_update_cases
	 */
	public function test_core_auto_updates( array $constants, array $options, array $filters, string $expected ): void {
		$this->options = array_merge( $this->options, $options );
		Functions\when( 'apply_filters' )->alias(
			function ( $tag, $value ) use ( $filters ) {
				return array_key_exists( $tag, $filters ) ? $filters[ $tag ] : $value;
			}
		);
		$this->assertSame( $expected, $this->collector( $constants )->collect()['wp']['core_auto_updates'] );
	}

	public function auto_update_cases(): array {
		return array(
			'default is minor'               => array( array(), array(), array(), 'minor' ),
			'constant true is all'           => array( array( 'WP_AUTO_UPDATE_CORE' => true ), array(), array(), 'all' ),
			'constant beta is all'           => array( array( 'WP_AUTO_UPDATE_CORE' => 'beta' ), array(), array(), 'all' ),
			'constant rc is all'             => array( array( 'WP_AUTO_UPDATE_CORE' => 'rc' ), array(), array(), 'all' ),
			'constant development is all'    => array( array( 'WP_AUTO_UPDATE_CORE' => 'development' ), array(), array(), 'all' ),
			'constant minor is minor'        => array( array( 'WP_AUTO_UPDATE_CORE' => 'minor' ), array( 'auto_update_core_major' => 'enabled' ), array(), 'minor' ),
			'constant false is off'          => array( array( 'WP_AUTO_UPDATE_CORE' => false ), array(), array(), 'off' ),
			'updater disabled is off'        => array( array( 'AUTOMATIC_UPDATER_DISABLED' => true ), array(), array(), 'off' ),
			'file mods disallowed is off'    => array( array( 'DISALLOW_FILE_MODS' => true ), array(), array(), 'off' ),
			'disabled filter is off'         => array( array(), array(), array( 'automatic_updater_disabled' => true ), 'off' ),
			'site option enabled is all'     => array( array(), array( 'auto_update_core_major' => 'enabled' ), array(), 'all' ),
			'site option disabled is minor'  => array( array(), array( 'auto_update_core_major' => 'disabled' ), array(), 'minor' ),
			'major filter true is all'       => array( array(), array(), array( 'allow_major_auto_core_updates' => true ), 'all' ),
			'minor filter false is off'      => array( array(), array(), array( 'allow_minor_auto_core_updates' => false ), 'off' ),
		);
	}

	public function test_database_errors_are_suppressed_and_restored(): void {
		$wpdb      = new FakeWpdb( array( 'db' => false, 'autoload' => null ) );
		$collector = new DataCollector( array( 'DB_NAME' => 'secretdb' ), $wpdb );
		$out       = $collector->collect();
		$this->assertSame(
			array( 'suppress:true', 'get_var', 'get_var', 'suppress:false' ),
			$wpdb->log
		);
		$this->assertNull( $out['db']['size_mb'] );
		$this->assertNull( $out['db']['autoload_kb'] );
		$this->assertStringContainsString( "table_name LIKE 'wp\\_%'", $wpdb->queries[0] );
	}

	public function test_child_theme_parent_is_reported_not_inactive(): void {
		$make   = function ( $slug, $name, $version ) {
			return new class( $slug, $name, $version ) {
				private $d;
				public function __construct( $slug, $name, $version ) {
					$this->d = array( $slug, $name, $version );
				}
				public function get_stylesheet() {
					return $this->d[0];
				}
				public function get( $key ) {
					return 'Name' === $key ? $this->d[1] : $this->d[2];
				}
			};
		};
		Functions\when( 'get_stylesheet' )->justReturn( 'astra-child' );
		Functions\when( 'get_template' )->justReturn( 'astra' );
		Functions\when( 'wp_get_themes' )->justReturn(
			array(
				'astra-child' => $make( 'astra-child', 'Astra Child', '1.0' ),
				'astra'       => $make( 'astra', 'Astra', '4.6' ),
				'old'         => $make( 'old', 'Old', '0.1' ),
			)
		);
		$this->transients['update_themes'] = (object) array( 'response' => array( 'astra' => array( 'new_version' => '4.7' ) ) );
		$themes                            = $this->collector()->collect()['themes'];
		$this->assertSame( 'astra-child', $themes['active']['slug'] );
		$this->assertSame(
			array( 'slug' => 'astra', 'name' => 'Astra', 'version' => '4.6', 'update' => '4.7' ),
			$themes['parent']
		);
		$this->assertSame( array( array( 'slug' => 'old', 'version' => '0.1' ) ), $themes['inactive'] );
	}

	public function test_stale_core_update_is_ignored(): void {
		$this->transients['update_core'] = (object) array(
			'updates' => array( (object) array( 'response' => 'upgrade', 'current' => '6.7.1' ) ),
		);
		$this->assertNull( $this->collector()->collect()['wp']['core_update'] );
	}

	public function test_invalid_utf8_does_not_break_the_size_trim(): void {
		for ( $i = 1; $i <= 400; $i++ ) {
			$this->plugin( "p$i/p$i.php", str_repeat( 'N', 150 ), '1' );
		}
		$this->plugins['p1/p1.php']['Name'] = "Bad \xB1\xB2 bytes";
		$out                                = $this->collector()->collect();
		$this->assertLessThan( 60000, strlen( json_encode( $out, JSON_INVALID_UTF8_SUBSTITUTE ) ) );
	}

	public function test_admin_screen_uses_front_end_memory_limit(): void {
		Functions\when( 'is_admin' )->justReturn( true );
		$c      = $this->collector( array( 'WP_MEMORY_LIMIT' => '64M' ), array(), FreeSpaceCollector::class );
		$c->ini = array( 'memory_limit' => '256M' );
		$this->assertSame( 64, $c->collect()['php']['memory_limit_mb'] );
	}

	public function test_result_encodes_to_json_and_back(): void {
		$this->plugin( 'akismet/akismet.php', 'Akismet', '5.3' );
		$this->active[] = 'akismet/akismet.php';
		$json           = json_encode( $this->collector( array( 'DB_NAME' => 'wp' ), array( 'db' => '1048576', 'autoload' => '2048' ) )->collect() );
		$this->assertNotFalse( $json );
		$decoded = json_decode( $json, true );
		$this->assertSame( 1, $decoded['schema_version'] );
		$this->assertSame( 'akismet', $decoded['plugins'][0]['slug'] );
		if ( getenv( 'WPSDC_DUMP_JSON' ) ) {
			file_put_contents( getenv( 'WPSDC_DUMP_JSON' ), $json );
		}
	}

	/**
	 * The real collector output, with every part filled in, matches the shared fixture
	 * that the scanner's InsideReport test reads (shared/fixtures/inside-report.json).
	 */
	public function test_output_matches_shared_inside_report_fixture(): void {
		require_once __DIR__ . '/fakes/WP_Site_Health.php';
		\WP_Site_Health::$called = array();
		Functions\when( 'wp_next_scheduled' )->justReturn( time() + 3600 );
		$this->plugin( 'akismet/akismet.php', 'Akismet', '5.3' );
		$this->plugin( 'hello.php', 'Hello Dolly', '1.7.2' );
		$this->active[]                     = 'akismet/akismet.php';
		$this->transients['update_plugins'] = (object) array(
			'response' => array( 'akismet/akismet.php' => (object) array( 'new_version' => '5.3.1' ) ),
		);
		$this->transients['update_core']    = (object) array(
			'updates' => array( (object) array( 'response' => 'upgrade', 'current' => '6.7.2' ) ),
		);
		$make = function ( $slug, $name, $version ) {
			return new class( $slug, $name, $version ) {
				private $d;
				public function __construct( $slug, $name, $version ) {
					$this->d = array( $slug, $name, $version );
				}
				public function get_stylesheet() {
					return $this->d[0];
				}
				public function get( $key ) {
					return 'Name' === $key ? $this->d[1] : $this->d[2];
				}
			};
		};
		Functions\when( 'get_stylesheet' )->justReturn( 'astra-child' );
		Functions\when( 'get_template' )->justReturn( 'astra' );
		Functions\when( 'wp_get_themes' )->justReturn(
			array(
				'astra-child'      => $make( 'astra-child', 'Astra Child', '1.0' ),
				'astra'            => $make( 'astra', 'Astra', '4.6' ),
				'twentytwentyfour' => $make( 'twentytwentyfour', 'Twenty Twenty-Four', '1.2' ),
			)
		);
		$this->transients['update_themes'] = (object) array( 'response' => array( 'astra' => array( 'new_version' => '4.7' ) ) );
		$new                               = gmdate( 'd-M-Y H:i:s', time() - 3600 ) . ' UTC';
		$log                               = $this->tmp_file( "[$new] PHP Warning:  a\n[$new] PHP Notice:  n\n" );
		$c                                 = $this->collector(
			array(
				'DB_NAME'      => 'wp',
				'WP_DEBUG_LOG' => $log,
			),
			array(
				'db'       => '126353408',
				'autoload' => '819200',
			),
			FreeSpaceCollector::class
		);
		$c->free                           = 21474836480;
		$out                               = json_decode( (string) json_encode( $c->collect() ), true );

		$path = fixture_path( 'inside-report.json' );
		if ( getenv( 'WPSDC_WRITE_FIXTURES' ) ) {
			file_put_contents( $path, json_encode( $out, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) . "\n" );
		}
		$fixture = json_decode( (string) file_get_contents( $path ), true );
		$this->assertIsArray( $fixture, 'shared/fixtures/inside-report.json is missing' );
		$this->assertSame( shape( $fixture ), shape( $out ), 'The collector output changed shape. Update the fixture with WPSDC_WRITE_FIXTURES=1 and run the scanner tests.' );
		$this->assertIsArray( $out['themes']['parent'] );
		$this->assertIsArray( $out['errors'] );
		$this->assertNotSame( array(), $out['site_health'] );
	}
}
