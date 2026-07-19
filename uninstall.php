<?php
/**
 * Uninstall cleanup for Colophon.
 *
 * Runs only when the plugin is DELETED from the Plugins screen (never on
 * deactivate). Drops every option, post meta key, and transient it created, plus
 * the IndexNow key file, so a removal leaves nothing behind. Deliberately quiet:
 * no output, no side effects beyond its own data.
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) { exit; }

global $wpdb;

// Remove the physical IndexNow key file if one was written.
$keyfile = get_option( 'erf_seo_indexnow_keyfile' );
if ( is_string( $keyfile ) && '' !== $keyfile && preg_match( '#/[a-z0-9]{32}\.txt$#', $keyfile ) && file_exists( $keyfile ) ) {
    @unlink( $keyfile );
}

// Named options (autoloaded or not), plus a sweep of the erf_seo_ namespace.
$options = array(
    'erf_seo_options', 'erf_seo_local', 'erf_seo_indexnow', 'erf_seo_indexnow_last',
    'erf_seo_indexnow_keyfile', 'erf_seo_og', 'erf_seo_redirects', 'erf_seo_404log',
    'erf_seo_sm_ver', 'erf_seo_needs_flush', 'erf_seo_views_total', 'erf_seo_daily',
    'erf_seo_yoast_imported',
);
foreach ( $options as $o ) { delete_option( $o ); }
$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE 'erf_seo\_%'" );

// Per-post meta this plugin owns.
$wpdb->query( "DELETE FROM {$wpdb->postmeta} WHERE meta_key LIKE '\_erf_seo\_%'" );

// Transients (view dedupe, sitemap cache, indexnow checksum cache, etc.).
$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '\_transient\_erf_seo\_%' OR option_name LIKE '\_transient\_timeout\_erf_seo\_%'" );
