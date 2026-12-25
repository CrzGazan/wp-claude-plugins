<?php
/**
 * Removes the plugin's own options when the plugin is deleted.
 *
 * @package WPSiteDoctor\Connector
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

$wpsdc_option_names = array( 'wpsdc_codes', 'wpsdc_last_report', 'wpsdc_failed_tries' );

if ( is_multisite() ) {
	$wpsdc_site_ids = get_sites(
		array(
			'fields' => 'ids',
			'number' => 0,
		)
	);
	foreach ( $wpsdc_site_ids as $wpsdc_site_id ) {
		switch_to_blog( $wpsdc_site_id );
		foreach ( $wpsdc_option_names as $wpsdc_option_name ) {
			delete_option( $wpsdc_option_name );
		}
		restore_current_blog();
	}
} else {
	foreach ( $wpsdc_option_names as $wpsdc_option_name ) {
		delete_option( $wpsdc_option_name );
	}
}
