<?php
/**
 * Stage 1: everything that goes in <head>.
 *
 * Two hooks:
 *   - wp_robots filter adds noindex/nofollow (the modern, dedupe-safe way; core
 *     already prints a single robots tag, we just add our directives to it).
 *   - wp_head action prints description, canonical, Open Graph, and Twitter.
 * The <title> itself is handled by the pre_get_document_title filter in the
 * main plugin file, so it is not repeated here.
 */

if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Add noindex / nofollow to the core robots tag when the page opts in.
 * Using the filter (rather than printing our own tag) guarantees there is
 * exactly one robots meta on the page.
 */
add_filter( 'wp_robots', 'erf_seo_robots' );
function erf_seo_robots( $robots ) {
    if ( is_singular() ) {
        $id = get_queried_object_id();
        if ( '1' === erf_seo_meta( $id, 'noindex' ) ) {
            $robots['noindex'] = true;
        }
        if ( '1' === erf_seo_meta( $id, 'nofollow' ) ) {
            $robots['nofollow'] = true;
        }
    }
    return $robots;
}

/**
 * Print the meta tags. Priority 1 so we sit high in <head>, before most theme
 * and plugin output.
 */
add_action( 'wp_head', 'erf_seo_print_head', 1 );
function erf_seo_print_head() {
    if ( is_admin() || is_feed() || is_embed() ) { return; }
    if ( erf_seo_is_kit_defer() ) { return; } // Kit emits its own head
    if ( erf_seo_is_theme_defer() ) { return; } // e.g. a client's own established SEO system

    $opts  = erf_seo_options();
    $title = erf_seo_build_title();
    $desc  = erf_seo_build_desc();
    $canon = erf_seo_canonical_url();
    $img   = erf_seo_image();

    // Posts read as "article", everything else as "website".
    $is_article = is_singular() && ! is_front_page() && 'post' === get_post_type( get_queried_object_id() );
    $og_type    = $is_article ? 'article' : 'website';

    echo "\n<!-- Erf SEO " . esc_html( ERF_SEO_VERSION ) . " -->\n";

    if ( '' !== $desc ) {
        echo '<meta name="description" content="' . esc_attr( $desc ) . '">' . "\n";
    }
    if ( '' !== $canon ) {
        echo '<link rel="canonical" href="' . esc_url( $canon ) . '">' . "\n";
    }

    // On noindexed pages, skip the social graph unless the Advanced toggle allows it.
    if ( erf_seo_suppress_social() ) {
        echo "<!-- /Erf SEO -->\n";
        return;
    }

    /* Open Graph -------------------------------------------------------- */
    echo '<meta property="og:locale" content="' . esc_attr( get_locale() ) . '">' . "\n";
    echo '<meta property="og:type" content="' . esc_attr( $og_type ) . '">' . "\n";
    echo '<meta property="og:title" content="' . esc_attr( $title ) . '">' . "\n";
    if ( '' !== $desc ) {
        echo '<meta property="og:description" content="' . esc_attr( $desc ) . '">' . "\n";
    }
    if ( '' !== $canon ) {
        echo '<meta property="og:url" content="' . esc_url( $canon ) . '">' . "\n";
    }
    echo '<meta property="og:site_name" content="' . esc_attr( $opts['site_name'] ) . '">' . "\n";

    if ( $img ) {
        echo '<meta property="og:image" content="' . esc_url( $img['url'] ) . '">' . "\n";
        if ( $img['width'] )  { echo '<meta property="og:image:width" content="' . esc_attr( $img['width'] ) . '">' . "\n"; }
        if ( $img['height'] ) { echo '<meta property="og:image:height" content="' . esc_attr( $img['height'] ) . '">' . "\n"; }
    }

    // Article timestamps are useful signal for posts.
    if ( $is_article ) {
        $id = get_queried_object_id();
        echo '<meta property="article:published_time" content="' . esc_attr( get_post_time( 'c', true, $id ) ) . '">' . "\n";
        echo '<meta property="article:modified_time" content="' . esc_attr( get_post_modified_time( 'c', true, $id ) ) . '">' . "\n";
    }

    /* Twitter ----------------------------------------------------------- */
    echo '<meta name="twitter:card" content="' . ( $img ? 'summary_large_image' : 'summary' ) . '">' . "\n";
    echo '<meta name="twitter:title" content="' . esc_attr( $title ) . '">' . "\n";
    if ( '' !== $desc ) {
        echo '<meta name="twitter:description" content="' . esc_attr( $desc ) . '">' . "\n";
    }
    if ( $img ) {
        echo '<meta name="twitter:image" content="' . esc_url( $img['url'] ) . '">' . "\n";
    }

    echo "<!-- /Erf SEO -->\n";
}
