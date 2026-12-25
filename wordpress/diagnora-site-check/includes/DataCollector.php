<?php
/**
 * Read-only inside health summary. Pure data: no user names, emails, option values
 * (except the flags listed in the contract), file contents or database content.
 *
 * @package WPSiteDoctor\Connector
 */

namespace WPSiteDoctor\Connector;

defined( 'ABSPATH' ) || exit;

class DataCollector {

	const MAX_STRING     = 200;
	const MAX_PLUGINS    = 400;
	const MAX_THEMES     = 100;
	const MAX_JSON_BYTES = 60000;
	const MAX_LOG_BYTES  = 20971520;
	const LOG_DAYS       = 7;
	const CRON_LATE      = 3600;

	/**
	 * Site Health direct (local, synchronous) tests. php_version is left out on purpose:
	 * it calls wp_check_php_version(), which can call api.wordpress.org.
	 */
	const SITE_HEALTH_TESTS = array(
		'php_extensions',
		'php_default_timezone',
		'sql_server',
		'utf8mb4_support',
		'ssl_support',
		'scheduled_events',
		'http_requests',
		'file_uploads',
		'plugin_theme_auto_updates',
		'is_in_debug_mode',
	);

	const BACKUP_SLUGS = array(
		'updraftplus',
		'backwpup',
		'duplicator',
		'all-in-one-wp-migration',
		'blogvault-real-time-backup',
		'wpvivid-backuprestore',
		'backup-backup',
		'backupbuddy',
		'solid-backups',
	);

	/**
	 * Constant overrides (tests). Real constants are used when a name is not set here.
	 *
	 * @var array
	 */
	private $constants;

	/**
	 * Database object.
	 *
	 * @var object|null
	 */
	private $wpdb;

	/**
	 * @param array       $constants Optional constant overrides.
	 * @param object|null $wpdb      Optional database object. Defaults to the global $wpdb.
	 */
	public function __construct( array $constants = array(), $wpdb = null ) {
		$this->constants = $constants;
		$this->wpdb      = $wpdb;
	}

	/**
	 * Build the report (schema_version 1).
	 */
	public function collect(): array {
		$plugins = $this->plugins();
		$report  = array(
			'schema_version' => 1,
			'plugin_version' => $this->clean( $this->constant( 'WPSDC_VERSION', '' ) ),
			'wp'             => $this->wp(),
			'php'            => $this->php(),
			'plugins'        => $plugins['list'],
			'themes'         => $this->themes(),
			'users'          => $this->users(),
			'flags'          => $this->flags(),
			'site_health'    => $this->site_health(),
			'db'             => $this->db(),
			'object_cache'   => (bool) $this->safe( 'wp_using_ext_object_cache', false ),
			'woocommerce'    => class_exists( 'WooCommerce' ),
			'errors'         => $this->errors(),
			'backup_plugin'  => $plugins['backup'],
			'disk_free_mb'   => $this->disk_free_mb(),
		);

		return $this->trim( $report );
	}

	/**
	 * Keep the answer under the scanner's 64 KB probe cap by dropping plugins from the end.
	 * Encodes the report once, then works from per-row sizes.
	 *
	 * @param array $report Report.
	 */
	private function trim( array $report ): array {
		$flags = JSON_INVALID_UTF8_SUBSTITUTE;
		$size  = strlen( (string) wp_json_encode( $report, $flags ) );
		while ( $size > self::MAX_JSON_BYTES && count( $report['plugins'] ) > 0 ) {
			$row   = array_pop( $report['plugins'] );
			$size -= strlen( (string) wp_json_encode( $row, $flags ) ) + 1;
		}
		return $report;
	}

	private function constant( string $name, $default = null ) {
		if ( array_key_exists( $name, $this->constants ) ) {
			return $this->constants[ $name ];
		}
		return defined( $name ) ? constant( $name ) : $default;
	}

	private function safe( string $function, $default ) {
		if ( ! function_exists( $function ) ) {
			return $default;
		}
		try {
			return $function();
		} catch ( \Throwable $e ) {
			return $default;
		}
	}

	/**
	 * Strip tags and cut to 200 characters.
	 *
	 * @param mixed $value Raw value.
	 */
	private function clean( $value ): string {
		if ( ! is_scalar( $value ) ) {
			return '';
		}
		$value = trim( wp_strip_all_tags( (string) $value ) );
		if ( function_exists( 'mb_substr' ) ) {
			return mb_substr( $value, 0, self::MAX_STRING, 'UTF-8' );
		}
		return substr( $value, 0, self::MAX_STRING );
	}

	private function wp(): array {
		$core_update = null;
		$current     = (string) get_bloginfo( 'version' );
		$transient   = get_site_transient( 'update_core' );
		if ( is_object( $transient ) && ! empty( $transient->updates ) && is_array( $transient->updates ) ) {
			$first = reset( $transient->updates );
			if ( is_object( $first ) && isset( $first->response ) && 'upgrade' === $first->response ) {
				$version = isset( $first->current ) ? $first->current : ( isset( $first->version ) ? $first->version : '' );
				// The transient can be stale after a manual update, so only report a newer version.
				if ( '' !== (string) $version && version_compare( (string) $version, $current, '>' ) ) {
					$core_update = $this->clean( $version );
				}
			}
		}

		return array(
			'version'           => $this->clean( $current ),
			'core_update'       => $core_update,
			'core_auto_updates' => $this->core_auto_updates(),
		);
	}

	/**
	 * "all", "minor" or "off". Follows core: WP_Automatic_Updater::is_disabled() and
	 * core_auto_updates_settings() in wp-admin/update-core.php.
	 */
	private function core_auto_updates(): string {
		$disabled = (bool) $this->constant( 'AUTOMATIC_UPDATER_DISABLED', false ) || (bool) $this->constant( 'DISALLOW_FILE_MODS', false );
		$disabled = (bool) apply_filters( 'automatic_updater_disabled', $disabled ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core filter, read to match core's own decision.

		$constant = $this->constant( 'WP_AUTO_UPDATE_CORE', null );
		if ( false === $constant || 'false' === $constant ) {
			return 'off';
		}
		if ( null !== $constant ) {
			$major = in_array( $constant, array( true, 'true', 'beta', 'rc', 'development', 'branch-development' ), true );
			$minor = true;
		} else {
			$major = 'enabled' === get_site_option( 'auto_update_core_major', 'unset' );
			$minor = true;
		}
		$major = (bool) apply_filters( 'allow_major_auto_core_updates', $major ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core filter, read to match core's own decision.
		$minor = (bool) apply_filters( 'allow_minor_auto_core_updates', $minor ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core filter, read to match core's own decision.

		if ( $disabled || ! $minor ) {
			return 'off';
		}
		return $major ? 'all' : 'minor';
	}

	/**
	 * Convert an ini size ("128M", "1G", "512K", plain bytes) to MB.
	 * Returns -1 for "-1", null when it cannot be read.
	 *
	 * @param mixed $value Raw ini value.
	 * @return int|float|null
	 */
	private function to_mb( $value ) {
		if ( ! is_string( $value ) && ! is_int( $value ) ) {
			return null;
		}
		$value = strtolower( trim( (string) $value ) );
		if ( '-1' === $value ) {
			return -1;
		}
		if ( ! preg_match( '/^(\d+)\s*([kmg]?)b?$/', $value, $m ) ) {
			return null;
		}
		$bytes = (float) $m[1];
		if ( 'g' === $m[2] ) {
			$bytes *= 1073741824;
		} elseif ( 'm' === $m[2] ) {
			$bytes *= 1048576;
		} elseif ( 'k' === $m[2] ) {
			$bytes *= 1024;
		}
		$mb = round( $bytes / 1048576, 1 );
		return floor( $mb ) === $mb ? (int) $mb : $mb;
	}

	/**
	 * Read a PHP setting. Overridable for tests.
	 *
	 * @param string $name Setting name.
	 * @return string|false
	 */
	protected function ini( string $name ) {
		return function_exists( 'ini_get' ) ? ini_get( $name ) : false;
	}

	private function php(): array {
		$raw = $this->ini( 'memory_limit' );
		// In wp-admin core has already raised memory_limit. Report the front end value instead.
		if ( function_exists( 'is_admin' ) && is_admin() && null !== $this->constant( 'WP_MEMORY_LIMIT', null ) ) {
			$raw = $this->constant( 'WP_MEMORY_LIMIT' );
		}
		$memory = $this->to_mb( $raw );

		$limits = array();
		foreach ( array( 'upload_max_filesize', 'post_max_size' ) as $name ) {
			$mb = $this->to_mb( $this->ini( $name ) );
			if ( null !== $mb && $mb > 0 ) {
				$limits[] = $mb;
			}
		}
		$time = $this->ini( 'max_execution_time' );
		// Unreadable becomes 0, which PHP also uses for "no limit".

		return array(
			'version'            => $this->clean( PHP_VERSION ),
			'memory_limit_mb'    => $memory,
			'max_execution_time' => is_numeric( $time ) ? (int) $time : 0,
			'upload_max_mb'      => $limits ? min( $limits ) : null,
		);
	}

	private function plugin_slug( string $file ): string {
		$dir = dirname( $file );
		if ( '.' !== $dir && '' !== $dir ) {
			$parts = explode( '/', str_replace( '\\', '/', $file ) );
			return $this->clean( $parts[0] );
		}
		return $this->clean( preg_replace( '/\.php$/', '', basename( $file ) ) );
	}

	private function plugins(): array {
		if ( ! function_exists( 'get_plugins' ) && is_readable( ABSPATH . 'wp-admin/includes/plugin.php' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$all = function_exists( 'get_plugins' ) ? $this->safe( 'get_plugins', array() ) : array();
		$all = is_array( $all ) ? $all : array();

		$updates = get_site_transient( 'update_plugins' );
		$updates = ( is_object( $updates ) && ! empty( $updates->response ) && is_array( $updates->response ) ) ? $updates->response : array();

		$active   = array();
		$inactive = array();
		$backup   = false;
		foreach ( $all as $file => $data ) {
			if ( ! is_string( $file ) || ! is_array( $data ) ) {
				continue;
			}
			$slug      = $this->plugin_slug( $file );
			$is_active = (bool) is_plugin_active( $file );
			$update    = null;
			if ( isset( $updates[ $file ] ) && is_object( $updates[ $file ] ) && isset( $updates[ $file ]->new_version ) ) {
				$update = $this->clean( $updates[ $file ]->new_version );
			}
			$row = array(
				'slug'    => $slug,
				'name'    => $this->clean( isset( $data['Name'] ) ? $data['Name'] : '' ),
				'version' => $this->clean( isset( $data['Version'] ) ? $data['Version'] : '' ),
				'active'  => $is_active,
				'update'  => '' === (string) $update ? null : $update,
			);
			if ( $is_active ) {
				$active[] = $row;
				if ( in_array( $slug, self::BACKUP_SLUGS, true ) ) {
					$backup = true;
				}
			} else {
				$inactive[] = $row;
			}
		}

		return array(
			'list'   => array_slice( array_merge( $active, $inactive ), 0, self::MAX_PLUGINS ),
			'backup' => $backup,
		);
	}

	/**
	 * One theme row.
	 *
	 * @param object $theme   Theme object.
	 * @param array  $updates update_themes response.
	 */
	private function theme_row( $theme, array $updates ): array {
		$slug   = (string) $theme->get_stylesheet();
		$update = null;
		if ( isset( $updates[ $slug ]['new_version'] ) ) {
			$update = $this->clean( $updates[ $slug ]['new_version'] );
		}
		return array(
			'slug'    => $this->clean( $slug ),
			'name'    => $this->clean( $theme->get( 'Name' ) ),
			'version' => $this->clean( $theme->get( 'Version' ) ),
			'update'  => '' === (string) $update ? null : $update,
		);
	}

	private function themes(): array {
		$all      = $this->safe( 'wp_get_themes', array() );
		$all      = is_array( $all ) ? $all : array();
		$active   = (string) $this->safe( 'get_stylesheet', '' );
		$template = (string) $this->safe( 'get_template', '' );
		if ( '' === $template ) {
			$template = $active;
		}

		$updates = get_site_transient( 'update_themes' );
		$updates = ( is_object( $updates ) && ! empty( $updates->response ) && is_array( $updates->response ) ) ? $updates->response : array();

		$active_row = array(
			'slug'    => $this->clean( $active ),
			'name'    => '',
			'version' => '',
			'update'  => null,
		);
		$parent_row = null;
		$inactive   = array();
		foreach ( $all as $theme ) {
			if ( ! is_object( $theme ) ) {
				continue;
			}
			$slug = (string) $theme->get_stylesheet();
			if ( $slug === $active ) {
				$active_row = $this->theme_row( $theme, $updates );
			} elseif ( $slug === $template ) {
				// The parent of an active child theme is in use. It is not an unused theme.
				$parent_row = $this->theme_row( $theme, $updates );
			} elseif ( count( $inactive ) < self::MAX_THEMES ) {
				$inactive[] = array(
					'slug'    => $this->clean( $slug ),
					'version' => $this->clean( $theme->get( 'Version' ) ),
				);
			}
		}

		return array(
			'active'   => $active_row,
			'inactive' => $inactive,
			'parent'   => $parent_row,
		);
	}

	private function users(): array {
		$admins = get_users(
			array(
				'role'        => 'administrator',
				'fields'      => 'ID',
				'count_total' => false,
			)
		);
		return array(
			'admin_count'        => is_array( $admins ) ? count( $admins ) : 0,
			'admin_login_exists' => (bool) $this->safe_username_exists(),
		);
	}

	private function safe_username_exists(): bool {
		return function_exists( 'username_exists' ) && (bool) username_exists( 'admin' );
	}

	private function flags(): array {
		$debug = (bool) $this->constant( 'WP_DEBUG', false );
		return array(
			// DISALLOW_FILE_MODS also turns the file editor off in WordPress.
			'file_edit_disabled' => (bool) $this->constant( 'DISALLOW_FILE_EDIT', false ) || (bool) $this->constant( 'DISALLOW_FILE_MODS', false ),
			'wp_debug'           => $debug,
			'debug_display'      => $debug && (bool) $this->constant( 'WP_DEBUG_DISPLAY', true ),
			'script_debug'       => (bool) $this->constant( 'SCRIPT_DEBUG', false ),
			'search_discouraged' => '0' === (string) get_option( 'blog_public', '1' ),
			'plain_permalinks'   => '' === (string) get_option( 'permalink_structure', '' ),
		);
	}

	private function site_health(): array {
		// The WP_Site_Health constructor schedules its own cron event when it is missing,
		// which is a database write. Only run the tests when the event already exists.
		if ( ! function_exists( 'wp_next_scheduled' ) || ! wp_next_scheduled( 'wp_site_health_scheduled_check' ) ) {
			return array();
		}
		if ( ! function_exists( 'wp_is_auto_update_enabled_for_type' ) && is_readable( ABSPATH . 'wp-admin/includes/update.php' ) ) {
			require_once ABSPATH . 'wp-admin/includes/update.php';
		}
		if ( ! class_exists( 'WP_Site_Health' ) && is_readable( ABSPATH . 'wp-admin/includes/class-wp-site-health.php' ) ) {
			try {
				require_once ABSPATH . 'wp-admin/includes/class-wp-site-health.php';
			} catch ( \Throwable $e ) {
				return array();
			}
		}
		if ( ! class_exists( 'WP_Site_Health' ) ) {
			return array();
		}

		$health = null;
		try {
			$health = method_exists( 'WP_Site_Health', 'get_instance' ) ? \WP_Site_Health::get_instance() : new \WP_Site_Health();
		} catch ( \Throwable $e ) {
			return array();
		}

		$out = array();
		foreach ( self::SITE_HEALTH_TESTS as $test ) {
			$method = 'get_test_' . $test;
			if ( ! is_object( $health ) || ! method_exists( $health, $method ) ) {
				continue;
			}
			try {
				$result = $health->$method();
			} catch ( \Throwable $e ) {
				continue;
			}
			if ( is_object( $result ) ) {
				$result = (array) $result;
			}
			if ( is_array( $result ) && isset( $result['status'] ) && is_string( $result['status'] ) ) {
				$out[] = array(
					'test'   => $test,
					'status' => $this->clean( $result['status'] ),
				);
			}
		}
		return $out;
	}

	private function db(): array {
		$wpdb = $this->wpdb;
		if ( null === $wpdb && isset( $GLOBALS['wpdb'] ) ) {
			$wpdb = $GLOBALS['wpdb'];
		}

		$size     = null;
		$autoload = null;
		if ( is_object( $wpdb ) ) {
			// wpdb prints errors (with the query and database name) when display is on. Keep it quiet.
			$old = method_exists( $wpdb, 'suppress_errors' ) ? $wpdb->suppress_errors( true ) : null;
			try {
				$name   = (string) $this->constant( 'DB_NAME', '' );
				$prefix = method_exists( $wpdb, 'esc_like' ) && isset( $wpdb->base_prefix ) ? $wpdb->esc_like( $wpdb->base_prefix ) : '';
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- read-only size lookup in information_schema, fresh value wanted, no user input.
				$raw    = $wpdb->get_var(
					$wpdb->prepare(
						'SELECT SUM(data_length + index_length) FROM information_schema.TABLES WHERE table_schema = %s AND table_name LIKE %s',
						$name,
						$prefix . '%'
					)
				);
				if ( is_numeric( $raw ) ) {
					$size = round( (float) $raw / 1048576, 1 );
				}
			} catch ( \Throwable $e ) {
				$size = null;
			}
			try {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- read-only size of auto-loaded options, fresh value wanted, no user input.
				$raw = $wpdb->get_var(
					"SELECT SUM(LENGTH(option_value)) FROM {$wpdb->options} WHERE autoload IN ('yes','on','auto-on','auto')" // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- only the core table name from $wpdb, no user input.
				);
				if ( is_numeric( $raw ) ) {
					$autoload = (int) round( (float) $raw / 1024 );
				}
			} catch ( \Throwable $e ) {
				$autoload = null;
			}
			if ( method_exists( $wpdb, 'suppress_errors' ) ) {
				$wpdb->suppress_errors( $old );
			}
		}

		return array(
			'size_mb'      => $size,
			'autoload_kb'  => $autoload,
			'cron_overdue' => $this->cron_overdue(),
		);
	}

	private function cron_overdue(): int {
		$cron = $this->safe( '_get_cron_array', array() );
		if ( ! is_array( $cron ) ) {
			return 0;
		}
		$limit = time() - self::CRON_LATE;
		$count = 0;
		foreach ( $cron as $timestamp => $hooks ) {
			if ( ! is_int( $timestamp ) || ! is_array( $hooks ) || $timestamp >= $limit ) {
				continue;
			}
			foreach ( $hooks as $events ) {
				$count += is_array( $events ) ? count( $events ) : 1;
			}
		}
		return $count;
	}

	/**
	 * Free disk space in bytes, or false. Overridable for tests.
	 *
	 * @return int|float|false
	 */
	protected function disk_free_bytes() {
		if ( ! function_exists( 'disk_free_space' ) ) {
			return false;
		}
		return @disk_free_space( ABSPATH ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
	}

	private function disk_free_mb(): ?int {
		$bytes = $this->disk_free_bytes();
		return ( is_int( $bytes ) || is_float( $bytes ) ) && $bytes >= 0 ? (int) floor( $bytes / 1048576 ) : null;
	}

	/**
	 * Counts only. Never returns or keeps any line content.
	 *
	 * @return array|null
	 */
	private function errors(): ?array {
		$setting = $this->constant( 'WP_DEBUG_LOG', false );
		if ( true === $setting ) {
			$path = rtrim( (string) $this->constant( 'WP_CONTENT_DIR', '' ), '/\\' ) . '/debug.log';
		} elseif ( is_string( $setting ) && '' !== $setting && 'false' !== strtolower( $setting ) && 'true' !== strtolower( $setting ) ) {
			$path = $setting;
		} else {
			return null;
		}

		if ( ! @is_file( $path ) || ! @is_readable( $path ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			return null;
		}
		$size = @filesize( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		if ( false === $size || $size > self::MAX_LOG_BYTES ) {
			return null;
		}
		$handle = @fopen( $path, 'rb' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- read-only, line by line so a big log never loads into memory; WP_Filesystem has no line reader. @ because hosts may block the path.
		if ( ! $handle ) {
			return null;
		}

		$counts = array(
			'fatal'      => 0,
			'warning'    => 0,
			'notice'     => 0,
			'deprecated' => 0,
		);
		$types  = array(
			'PHP Fatal error'  => 'fatal',
			'PHP Warning'      => 'warning',
			'PHP Notice'       => 'notice',
			'PHP Deprecated'   => 'deprecated',
		);
		$since  = time() - self::LOG_DAYS * 86400;

		while ( false !== ( $line = fgets( $handle, 8192 ) ) ) { // phpcs:ignore WordPress.CodeAnalysis.AssignmentInCondition.FoundInWhileCondition
			if ( ! preg_match( '/^\[(\d{2}-[A-Za-z]{3}-\d{4}[^\]]*)\]/', $line, $m ) ) {
				continue;
			}
			$time = strtotime( $m[1] );
			if ( false === $time || $time < $since ) {
				continue;
			}
			foreach ( $types as $needle => $key ) {
				if ( false !== strpos( $line, $needle ) ) {
					++$counts[ $key ];
					break;
				}
			}
		}
		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- closes the read-only handle opened above.
		return $counts;
	}
}
