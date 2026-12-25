<?php
/**
 * Test bootstrap.
 *
 * @package WPSiteDoctor\Connector
 */

require_once dirname( __DIR__ ) . '/vendor/autoload.php';

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', sys_get_temp_dir() . '/wpsdc-abspath/' );
}

require_once __DIR__ . '/fakes/wp-rest.php';
require_once __DIR__ . '/fakes/contract.php';
