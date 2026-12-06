<?php
/**
 * Removes everything the plugin stored. Pages return to their original values.
 * Values that the owner chose to write into WordPress (SEO plugin fields, alt text, redirects) belong to the site and stay.
 *
 * @package SeoranklinkConnector
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

/**
 *  Options, transients and scheduled events of one site.
 */
function srl_af_uninstall_site() {
	foreach ( str_split( '0123456789abcdef' ) as $b ) {
		delete_option( 'srl_af_b_' . $b );
	}
	foreach ( array( 'srl_af_conn', 'srl_af_state', 'srl_af_base', 'srl_af_cf', 'srl_af_wd', 'srl_af_bbl', 'srl_af_404', 'srl_af_400' ) as $o ) {
		delete_option( $o );
	}
	delete_transient( 'srl_af_lock' );
	delete_transient( 'srl_af_pings' );
	wp_clear_scheduled_hook( 'srl_af_cron' );
	wp_clear_scheduled_hook( 'srl_af_cron_once' );
}

if ( is_multisite() ) {
	foreach ( get_sites(
		array(
			'fields' => 'ids',
			'number' => 0,
		)
	) as $srl_af_blog ) {
		switch_to_blog( (int) $srl_af_blog );
		srl_af_uninstall_site();
		restore_current_blog();
	}
} else {
	srl_af_uninstall_site();
}
