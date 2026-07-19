<?php
/**
 * Shared getters used by every stage: the plugin options, and the per-context
 * builders that decide the title, description, canonical, and social image for
 * whatever is currently being viewed. Keeping this logic in one place means the
 * head output (Stage 1) and the schema (Stage 3) always agree.
 */

if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Plugin options with sane defaults. The settings page (Stage 4) writes the
 * 'erf_seo_options' array; until then these defaults drive everything.
 *
 * @return array
 */
function erf_seo_options() {
    $defaults = array(
        // General
        'site_name'             => get_bloginfo( 'name' ),
        'title_format'          => '%title% · %sitename%', // %title% and %sitename% are the tokens
        'default_desc'          => '',  // fallback meta description when a page and its excerpt are empty
        'default_og'            => 0,   // attachment ID, fallback social image

        // Organization / schema
        'org_name'              => get_bloginfo( 'name' ),
        'org_logo'              => 0,   // attachment ID; falls back to the site icon
        'social'                => array(), // network => URL, used for schema sameAs
        'schema_website'        => 1,   // per-type schema toggles (Stage 3)
        'schema_org'            => 1,
        'schema_article'        => 1,

        // Sitemap
        'enable_sitemap'        => 1,
        'sitemap_exclude_types' => array(), // post type keys to leave out of the sitemap

        // Advanced
        'disable_core_sitemap'  => 1,   // turn off WP core /wp-sitemap.xml
        'schema_on_noindex'     => 0,   // by default, no schema/OG on noindexed pages
        'enable_views'          => 1,   // privacy-friendly view counter
        'enable_click_tracking' => 1,   // privacy-friendly link click counter, sitewide except Kit
        'robots_custom'         => '',  // managed robots.txt body; empty = WP default
    );
    $saved = get_option( 'erf_seo_options', array() );
    $opts  = wp_parse_args( is_array( $saved ) ? $saved : array(), $defaults );
    if ( ! is_array( $opts['social'] ) ) { $opts['social'] = array(); }
    if ( ! is_array( $opts['sitemap_exclude_types'] ) ) { $opts['sitemap_exclude_types'] = array(); }
    return $opts;
}

/**
 * The social profile URLs configured in settings, cleaned and de-duped. Used as
 * the Organization schema sameAs array.
 *
 * @return string[]
 */
function erf_seo_social_urls() {
    $opts = erf_seo_options();
    $urls = array();
    foreach ( (array) $opts['social'] as $url ) {
        $url = trim( (string) $url );
        if ( '' !== $url ) { $urls[] = $url; }
    }
    return array_values( array_unique( $urls ) );
}

/**
 * Kit tool pages carry their own purpose-built SEO (erf-kit's seo.php: per-tool
 * OG image, the Kit social card, SoftwareApplication schema, recipe share cards).
 * Colophon defers to it on those pages so nothing is emitted twice (title, OG,
 * Twitter, schema). erf-kit only recognised Yoast/Rank Math, so with Colophon as
 * the site SEO this is what arbitrates.
 */
function erf_seo_is_kit_defer() {
    return is_singular( 'kit_tool' ) && function_exists( 'erf_kit_seo_title' );
}

/**
 * Some sites' own theme or plugin already ships a complete on-page SEO
 * output (meta, OG, canonical, title, schema) built around real, curated
 * content rather than being a thin stand-in - richer than anything Colophon
 * would generate generically. Rather than hardcoding a check for any one
 * site's function names here, that site's own code declares the defer via
 * this filter (e.g. `add_filter( 'erf_seo_theme_defer', '__return_true' );`
 * from a theme's functions.php, once its own SEO output actually exists).
 * Colophon then defers site-wide, the same way it already defers to Kit on
 * kit_tool pages, so nothing prints twice and the richer output wins.
 */
function erf_seo_is_theme_defer() {
    return (bool) apply_filters( 'erf_seo_theme_defer', false );
}

/**
 * True when the current view is a singular page flagged noindex.
 */
function erf_seo_is_noindexed() {
    if ( ! is_singular() ) { return false; }
    return '1' === erf_seo_meta( get_queried_object_id(), 'noindex' );
}

/**
 * Whether to suppress social tags (OG/Twitter) and JSON-LD for this view.
 * Noindexed pages are suppressed unless the Advanced toggle says otherwise.
 */
function erf_seo_suppress_social() {
    $opts = erf_seo_options();
    return erf_seo_is_noindexed() && empty( $opts['schema_on_noindex'] );
}

/**
 * Read one of our post meta values as a trimmed string.
 *
 * @param int    $post_id
 * @param string $key   short key, e.g. 'title' -> '_erf_seo_title'
 * @return string
 */
function erf_seo_meta( $post_id, $key ) {
    return (string) get_post_meta( $post_id, '_erf_seo_' . $key, true );
}

/**
 * Substitute the title tokens and flatten to plain text.
 */
function erf_seo_apply_title_format( $format, $title, $sitename ) {
    $out = str_replace( array( '%title%', '%sitename%' ), array( $title, $sitename ), $format );
    return trim( wp_strip_all_tags( $out ) );
}

/**
 * The document title for the current view.
 *
 * Rule of thumb: on a singular page an explicit SEO Title is used verbatim (so
 * you can craft the exact string, site name and all). Empty falls back to the
 * post title run through the title format. Archives and specials get sensible
 * formatted titles too.
 */
function erf_seo_build_title() {
    $opts   = erf_seo_options();
    $format = $opts['title_format'] !== '' ? $opts['title_format'] : '%title%';
    $site   = $opts['site_name'];

    if ( is_singular() ) {
        $id     = get_queried_object_id();
        $custom = erf_seo_meta( $id, 'title' );
        if ( '' !== $custom ) { return $custom; }
        return erf_seo_apply_title_format( $format, get_the_title( $id ), $site );
    }

    if ( is_front_page() ) {
        // A static front page may carry its own SEO Title.
        if ( 'page' === get_option( 'show_on_front' ) ) {
            $custom = erf_seo_meta( (int) get_option( 'page_on_front' ), 'title' );
            if ( '' !== $custom ) { return $custom; }
        }
        $tagline = get_bloginfo( 'description' );
        return $tagline ? $site . ' · ' . $tagline : $site;
    }

    if ( is_home() ) { // posts index when the front page is static
        $pid = (int) get_option( 'page_for_posts' );
        $t   = $pid ? get_the_title( $pid ) : __( 'Blog', 'erf-seo' );
        return erf_seo_apply_title_format( $format, $t, $site );
    }

    if ( is_category() || is_tag() || is_tax() ) {
        return erf_seo_apply_title_format( $format, single_term_title( '', false ), $site );
    }
    if ( is_post_type_archive() ) {
        return erf_seo_apply_title_format( $format, post_type_archive_title( '', false ), $site );
    }
    if ( is_author() ) {
        return erf_seo_apply_title_format( $format, get_the_author_meta( 'display_name', (int) get_query_var( 'author' ) ), $site );
    }
    if ( is_search() ) {
        return erf_seo_apply_title_format( $format, sprintf( __( 'Search results for "%s"', 'erf-seo' ), get_search_query() ), $site );
    }
    if ( is_404() ) {
        return erf_seo_apply_title_format( $format, __( 'Page not found', 'erf-seo' ), $site );
    }
    if ( is_archive() ) { // date and other archives
        return erf_seo_apply_title_format( $format, wp_strip_all_tags( get_the_archive_title() ), $site );
    }

    return $site;
}

/**
 * The meta description for the current view: explicit value, then a clean
 * fallback (excerpt, else trimmed content), else the site tagline.
 */
function erf_seo_build_desc() {
    if ( is_singular() ) {
        $id = get_queried_object_id();
        $d  = erf_seo_meta( $id, 'desc' );
        if ( '' !== $d ) { return $d; }

        $post = get_post( $id );
        if ( $post ) {
            if ( has_excerpt( $id ) ) {
                return trim( wp_strip_all_tags( get_the_excerpt( $id ) ) );
            }
            $text = wp_strip_all_tags( strip_shortcodes( (string) $post->post_content ) );
            $text = trim( preg_replace( '/\s+/', ' ', $text ) );
            if ( $text !== '' ) { return wp_trim_words( $text, 30, '' ); }
        }
    }
    // Site-wide fallback: the configured default description, else the tagline.
    $opts = erf_seo_options();
    $default = trim( (string) $opts['default_desc'] );
    if ( '' !== $default ) { return $default; }
    return get_bloginfo( 'description' );
}

/**
 * The canonical URL for the current view (override respected on singular).
 */
function erf_seo_canonical_url() {
    if ( is_singular() ) {
        $id = get_queried_object_id();
        $c  = erf_seo_meta( $id, 'canonical' );
        if ( '' !== $c ) { return $c; }
        $url = get_permalink( $id );
        return $url ? $url : '';
    }
    if ( is_front_page() ) { return home_url( '/' ); }
    if ( is_home() ) {
        $pid = (int) get_option( 'page_for_posts' );
        return $pid ? get_permalink( $pid ) : home_url( '/' );
    }
    if ( is_category() || is_tag() || is_tax() ) {
        $term = get_queried_object();
        if ( $term && ! is_wp_error( $term ) ) {
            $link = get_term_link( $term );
            return is_wp_error( $link ) ? '' : $link;
        }
    }
    if ( is_post_type_archive() ) {
        $pt = get_query_var( 'post_type' );
        if ( is_array( $pt ) ) { $pt = reset( $pt ); }
        $link = $pt ? get_post_type_archive_link( $pt ) : '';
        return $link ? $link : '';
    }
    if ( is_author() ) {
        return get_author_posts_url( (int) get_query_var( 'author' ) );
    }
    return '';
}

/**
 * The social image for the current view. Priority on a singular page:
 * per-page social image, then Featured Image, then the site default.
 *
 * Filtered through 'erf_seo_image' so a fallback provider (e.g. the auto OG
 * card generator) can supply an image when none is set. The filter receives
 * the resolved value (array or null); returning an array shape overrides it.
 *
 * @return array|null  array('id','url','width','height') or null
 */
function erf_seo_image() {
    return apply_filters( 'erf_seo_image', erf_seo_image_resolve() );
}

function erf_seo_image_resolve() {
    $att = 0;
    if ( is_singular() ) {
        $id  = get_queried_object_id();
        $att = (int) erf_seo_meta( $id, 'og_image' );
        if ( ! $att ) { $att = (int) get_post_thumbnail_id( $id ); }
    }
    if ( ! $att ) {
        $opts = erf_seo_options();
        $att  = (int) $opts['default_og'];
    }
    if ( ! $att ) { return null; }

    $src = wp_get_attachment_image_src( $att, 'full' );
    if ( ! $src ) { return null; }

    return array(
        'id'     => $att,
        'url'    => $src[0],
        'width'  => (int) $src[1],
        'height' => (int) $src[2],
    );
}
