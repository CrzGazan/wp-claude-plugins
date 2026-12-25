<?php
/**
 * Shared contract fixtures: one copy in shared/fixtures, read by both the scanner and the plugin tests.
 *
 * Set WPSDC_WRITE_FIXTURES=1 to write a fixture again from the plugin's real output.
 *
 * @package WPSiteDoctor\Connector
 */

namespace WPSiteDoctor\Connector\Tests;

/**
 * Path of a shared fixture file.
 */
function fixture_path( string $name ): string {
	return dirname( __DIR__, 4 ) . '/shared/fixtures/' . $name;
}

/**
 * The shape of a decoded JSON value: keys and value types, not the values.
 * A list's shape is the sorted set of its items' shapes.
 *
 * @param mixed $v Decoded JSON value.
 * @return mixed
 */
function shape( $v ) {
	if ( is_array( $v ) ) {
		if ( array() === $v || array_keys( $v ) === range( 0, count( $v ) - 1 ) ) {
			$items = array_values( array_unique( array_map( 'json_encode', array_map( __NAMESPACE__ . '\shape', $v ) ) ) );
			sort( $items );
			return array( '[list]' => $items );
		}
		$out = array();
		foreach ( $v as $k => $x ) {
			$out[ $k ] = shape( $x );
		}
		ksort( $out );
		return $out;
	}
	if ( is_float( $v ) ) {
		return 'float';
	}
	return gettype( $v );
}
