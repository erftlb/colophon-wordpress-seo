<?php
/**
 * Stage 3: JSON-LD structured data, printed as a single @graph in wp_head.
 *
 * Nodes are cross-linked by @id so search engines read them as one connected
 * graph: Article/WebPage -> isPartOf WebSite, Article -> publisher Organization.
 *
 * Everything pulls from erf_seo_options() (the same values the settings page in
 * Stage 4 edits), with graceful fallbacks:
 *   site_name  -> get_bloginfo('name')
 *   org_name   -> site_name
 *   org_logo   -> site icon (get_site_icon_url)
 *   social[]   -> sameAs (empty when unset)
 * Per-type output is gated by the schema_website / schema_org / schema_article
 * toggles (all default ON).
 */

if ( ! defined( 'ABSPATH' ) ) { exit; }

add_action( 'wp_head', 'erf_seo_print_schema', 5 );
function erf_seo_print_schema() {
    if ( is_admin() || is_feed() || is_embed() ) { return; }
    if ( erf_seo_is_kit_defer() ) { return; } // Kit emits its own SoftwareApplication schema
    if ( erf_seo_is_theme_defer() ) { return; } // e.g. a client's own established SEO system
    if ( erf_seo_suppress_social() ) { return; } // no schema on noindexed pages (unless allowed)

    $opts  = erf_seo_options();
    $graph = array();

    if ( ! empty( $opts['schema_website'] ) ) {
        $graph[] = erf_seo_schema_website( $opts );
    }
    if ( ! empty( $opts['schema_org'] ) ) {
        $graph[] = erf_seo_schema_organization( $opts );
    }

    // The per-page node: Article on posts, WebPage on everything else singular.
    if ( is_singular() ) {
        $id   = get_queried_object_id();
        $type = get_post_type( $id );

        if ( 'post' === $type && ! empty( $opts['schema_article'] ) ) {
            $graph[] = erf_seo_schema_article( $id, $opts );
        } elseif ( 'post' !== $type ) {
            $node = erf_seo_schema_webpage( $id, $opts );
            // Let a site customise per post type, e.g. erf_seo_schema_page / erf_seo_schema_{cpt}.
            $node = apply_filters( "erf_seo_schema_{$type}", $node, $id );
            if ( ! empty( $node ) ) { $graph[] = $node; }
        }
    }

    // Final chance to modify the whole graph before output.
    $graph = apply_filters( 'erf_seo_schema_graph', array_values( array_filter( $graph ) ) );
    if ( empty( $graph ) ) { return; }

    $data = array(
        '@context' => 'https://schema.org',
        '@graph'   => $graph,
    );

    // wp_json_encode gives valid JSON; the unescaped-slashes flag keeps URLs clean.
    echo "\n" . '<script type="application/ld+json">'
        . wp_json_encode( $data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE )
        . '</script>' . "\n";
}

/**
 * WebSite node with a sitelinks SearchAction pointing at the site search.
 */
function erf_seo_schema_website( $opts ) {
    $node = array(
        '@type' => 'WebSite',
        '@id'   => home_url( '/#website' ),
        'url'   => home_url( '/' ),
        'name'  => $opts['site_name'] !== '' ? $opts['site_name'] : get_bloginfo( 'name' ),
    );
    if ( ! empty( $opts['schema_org'] ) ) {
        $node['publisher'] = array( '@id' => home_url( '/#organization' ) );
    }
    $node['potentialAction'] = array(
        array(
            '@type'       => 'SearchAction',
            'target'      => array(
                '@type'       => 'EntryPoint',
                'urlTemplate' => home_url( '/?s={search_term_string}' ),
            ),
            'query-input' => 'required name=search_term_string',
        ),
    );
    return $node;
}

/**
 * Organization node: name, url, logo (ImageObject), sameAs social profiles.
 */
function erf_seo_schema_organization( $opts ) {
    $node = array(
        '@type' => 'Organization',
        '@id'   => home_url( '/#organization' ),
        'name'  => $opts['org_name'] !== '' ? $opts['org_name'] : ( $opts['site_name'] !== '' ? $opts['site_name'] : get_bloginfo( 'name' ) ),
        'url'   => home_url( '/' ),
    );

    $logo_url = $opts['org_logo'] ? wp_get_attachment_image_url( (int) $opts['org_logo'], 'full' ) : '';
    if ( ! $logo_url ) { $logo_url = get_site_icon_url(); } // fallback to the site icon
    if ( $logo_url ) {
        $node['logo']  = array(
            '@type' => 'ImageObject',
            '@id'   => home_url( '/#logo' ),
            'url'   => $logo_url,
        );
        $node['image'] = array( '@id' => home_url( '/#logo' ) );
    }

    $same_as = erf_seo_social_urls();
    if ( $same_as ) { $node['sameAs'] = $same_as; }

    return $node;
}

/**
 * Article node for a single post.
 */
function erf_seo_schema_article( $id, $opts ) {
    $permalink = get_permalink( $id );
    $author_id = (int) get_post_field( 'post_author', $id );

    $node = array(
        '@type'            => 'Article',
        '@id'              => $permalink . '#article',
        'isPartOf'         => array( '@id' => home_url( '/#website' ) ),
        'headline'         => html_entity_decode( wp_strip_all_tags( get_the_title( $id ) ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ),
        'datePublished'    => get_post_time( 'c', true, $id ),
        'dateModified'     => get_post_modified_time( 'c', true, $id ),
        'author'           => array(
            '@type' => 'Person',
            'name'  => get_the_author_meta( 'display_name', $author_id ),
        ),
        'mainEntityOfPage' => array( '@id' => $permalink ),
    );

    if ( ! empty( $opts['schema_org'] ) ) {
        $node['publisher'] = array( '@id' => home_url( '/#organization' ) );
    }

    $img = erf_seo_image();
    if ( $img ) {
        $node['image'] = array(
            '@type'  => 'ImageObject',
            'url'    => $img['url'],
            'width'  => $img['width'],
            'height' => $img['height'],
        );
    }

    return $node;
}

/**
 * WebPage node for a page or custom post type.
 */
function erf_seo_schema_webpage( $id, $opts ) {
    $permalink = get_permalink( $id );
    $node = array(
        '@type'    => 'WebPage',
        '@id'      => $permalink . '#webpage',
        'url'      => $permalink,
        'name'     => html_entity_decode( wp_strip_all_tags( get_the_title( $id ) ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ),
        'isPartOf' => array( '@id' => home_url( '/#website' ) ),
    );

    $img = erf_seo_image();
    if ( $img ) {
        $node['primaryImageOfPage'] = array( '@type' => 'ImageObject', 'url' => $img['url'] );
    }

    return $node;
}
