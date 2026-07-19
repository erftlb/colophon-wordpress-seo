<?php
/**
 * Plugin Name: Colophon
 * Plugin URI:  https://erf.studio
 * Description: Lightweight, no-nonsense SEO. Per-page meta, clean head output, sitemap, and minimal schema. Replaces Yoast without the bloat, upsells, or telemetry. Developed and commissioned by Erf Talebi. (Internal slug: erf-seo.)
 * Version:     0.5.6
 * Author:      Erf Talebi
 * Author URI:  https://erf.studio
 * License:     GPL2
 * Text Domain: erf-seo
 *
 * Copyright (c) 2026 Erfan Talebi ("Erf Talebi"). Developed and commissioned by Erf Talebi for Erf Studio.
 *
 * Philosophy: essential SEO only. No readability scoring, no keyword analysis,
 * no "upgrade to pro", no external calls. Plain WordPress APIs throughout so it
 * stays fast and easy to maintain.
 *
 * Build order (this file loads each piece as it lands):
 *   Stage 1  meta box + head output   <-- shipped
 *   Stage 2  XML sitemap
 *   Stage 3  JSON-LD schema
 *   Stage 4  settings page
 */

if ( ! defined( 'ABSPATH' ) ) { exit; }

define( 'ERF_SEO_VERSION', '0.5.6' );
define( 'ERF_SEO_FILE', __FILE__ );
define( 'ERF_SEO_PATH', plugin_dir_path( __FILE__ ) );
define( 'ERF_SEO_URL', plugin_dir_url( __FILE__ ) );

// Meta keys are all namespaced and hidden (leading underscore keeps them out of
// the generic Custom Fields box). One place to see them all:
//   _erf_seo_title      SEO title override (string)
//   _erf_seo_desc       meta description (string)
//   _erf_seo_og_image   social image attachment ID (int)
//   _erf_seo_noindex    '1' when the page should be noindexed
//   _erf_seo_nofollow   '1' when links should be nofollowed
//   _erf_seo_canonical  canonical URL override (string)

require_once ERF_SEO_PATH . 'includes/admin-ui.php';  // shared "Erf Admin" topbar/credit chrome
require_once ERF_SEO_PATH . 'includes/helpers.php';   // shared option + context getters
require_once ERF_SEO_PATH . 'includes/meta-box.php';  // Stage 1: editor UI
require_once ERF_SEO_PATH . 'includes/head.php';      // Stage 1: <head> output
require_once ERF_SEO_PATH . 'includes/sitemap.php';   // Stage 2: XML sitemap
require_once ERF_SEO_PATH . 'includes/schema.php';    // Stage 3: JSON-LD schema
require_once ERF_SEO_PATH . 'includes/schema-extra.php'; // breadcrumb + local + video + person nodes
require_once ERF_SEO_PATH . 'includes/settings.php';  // Stage 4: settings page
require_once ERF_SEO_PATH . 'includes/redirects.php';    // redirect manager + 404 log
require_once ERF_SEO_PATH . 'includes/indexnow.php';     // instant indexing ping
require_once ERF_SEO_PATH . 'includes/og-image.php';     // auto social-card generation
require_once ERF_SEO_PATH . 'includes/import-yoast.php'; // Stage 5: one-time Yoast import
require_once ERF_SEO_PATH . 'includes/views.php';        // privacy-friendly view counter
require_once ERF_SEO_PATH . 'includes/clicks.php';       // privacy-friendly link click counter
require_once ERF_SEO_PATH . 'includes/link-suggest.php'; // internal-link suggestions
require_once ERF_SEO_PATH . 'includes/bulk-editor.php';  // bulk SEO editor screen
require_once ERF_SEO_PATH . 'includes/updater.php';      // self-hosted update client

/* -------------------------------------------------------------------------
 * Title handling. We take ownership of <title> the modern way: ensure the
 * theme supports the title-tag feature, then filter the computed document
 * title. That avoids fighting themes that hardcode <title>, and keeps a
 * single source of truth (erf_seo_build_title()).
 * ---------------------------------------------------------------------- */
add_action( 'after_setup_theme', function () {
    add_theme_support( 'title-tag' );
}, 20 );

add_filter( 'pre_get_document_title', 'erf_seo_document_title', 20 );
function erf_seo_document_title( $title ) {
    if ( erf_seo_is_kit_defer() ) { return $title; } // Kit sets its own title
    if ( erf_seo_is_theme_defer() ) { return $title; } // e.g. a client's own established SEO system
    $built = erf_seo_build_title();
    return $built !== '' ? $built : $title;
}

/* -------------------------------------------------------------------------
 * Avoid duplicate tags. WordPress core prints its own rel=canonical; we print
 * ours (which supports the per-page override), so drop the core one.
 * ---------------------------------------------------------------------- */
add_action( 'init', function () {
    remove_action( 'wp_head', 'rel_canonical' );
} );

/* -------------------------------------------------------------------------
 * Activation / deactivation. Register the sitemap rewrite rules first (they are
 * normally added on 'init', which has not fired during the activation request),
 * then flush once. Deactivation flushes to drop our rules. Never on a normal
 * page load.
 * ---------------------------------------------------------------------- */
register_activation_hook( __FILE__, function () {
    erf_seo_sitemap_rewrites();
    flush_rewrite_rules();
} );

register_deactivation_hook( __FILE__, function () {
    flush_rewrite_rules();
} );
