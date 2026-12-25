<?php
/**
 * Plugin Name:       Diagnora Site Check
 * Description:       Free, read-only health check for your WordPress site. Shows a plain-English report and lets Claude run a deep check with a short-lived code.
 * Version:           0.1.5
 * Requires at least: 6.0
 * Requires PHP:      7.4
 * Author:            Ashot S.
 * Author URI:        https://www.linkedin.com/in/ashot-sanamyan
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       diagnora-site-check
 *
 * @package WPSiteDoctor\Connector
 */

defined( 'ABSPATH' ) || exit;

define( 'WPSDC_VERSION', '0.1.5' );
define( 'WPSDC_FILE', __FILE__ );

spl_autoload_register(
	function ( $class_name ) {
		$prefix = 'WPSiteDoctor\\Connector\\';
		if ( strncmp( $class_name, $prefix, strlen( $prefix ) ) !== 0 ) {
			return;
		}
		$relative = substr( $class_name, strlen( $prefix ) );
		$path     = __DIR__ . '/includes/' . str_replace( '\\', '/', $relative ) . '.php';
		if ( is_readable( $path ) ) {
			require_once $path;
		}
	}
);

\WPSiteDoctor\Connector\Plugin::boot();
