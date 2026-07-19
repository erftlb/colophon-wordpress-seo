<?php
/**
 * Stage 2: XML sitemap.
 *
 * Serves a sitemap index at /sitemap.xml that links to one sub-sitemap per
 * public post type (paginated at 1,000 URLs each):
 *
 *   /sitemap.xml            the index
 *   /sitemap-page.xml       first 1,000 published pages
 *   /sitemap-post.xml       first 1,000 published posts
 *   /sitemap-post-2.xml     the next 1,000, etc.
 *   /sitemap-{cpt}.xml      each public custom post type
 *
 * Each <url> also carries the Google image + video sitemap extensions
 * (<image:image> / <video:video>) built from the post's media - see the
 * extension helpers lower down.
 *
 * We use the post type's real key in the URL (page, post, the CPT name) so the
 * slug parses back to a registered type with no ambiguity.
 *
 * Nothing is written to disk: rewrite rules route the pretty URLs to a query
 * var, and template_redirect prints the XML and exits. Flushing happens on
 * activation / deactivation only.
 *
 * Note: Yoast also serves a sitemap (/sitemap_index.xml). We do NOT disable
 * Yoast here; the plugin switchover is handled manually. We DO disable WP core's
 * /wp-sitemap.xml (below) so there are never two of ours competing.
 */

if ( ! defined( 'ABSPATH' ) ) { exit; }

// URLs per sub-sitemap. The spec allows 50,000; smaller chunks stay fast.
if ( ! defined( 'ERF_SEO_SITEMAP_MAX' ) ) {
    define( 'ERF_SEO_SITEMAP_MAX', 1000 );
}

/* -------------------------------------------------------------------------
 * Turn off WordPress core's own sitemap so ours is the only one (Advanced
 * toggle, default on). Also a master switch for our own sitemap.
 * ---------------------------------------------------------------------- */
add_filter( 'wp_sitemaps_enabled', 'erf_seo_core_sitemap_enabled' );
function erf_seo_core_sitemap_enabled( $enabled ) {
    $opts = erf_seo_options();
    return empty( $opts['disable_core_sitemap'] ) ? $enabled : false;
}

/** Master switch: is our sitemap turned on? */
function erf_seo_sitemap_enabled() {
    $opts = erf_seo_options();
    return ! empty( $opts['enable_sitemap'] );
}

/* -------------------------------------------------------------------------
 * Routing: one query var, two rewrite rules (index + everything else). The
 * catch-all captures the full middle slug ("post", "post-2", "case-study-3")
 * and PHP splits off any trailing page number by checking it against real
 * registered post types.
 * ---------------------------------------------------------------------- */
add_filter( 'query_vars', 'erf_seo_sitemap_query_var' );
function erf_seo_sitemap_query_var( $vars ) {
    $vars[] = 'erf_seo_sitemap';
    return $vars;
}

add_action( 'init', 'erf_seo_sitemap_rewrites' );
function erf_seo_sitemap_rewrites() {
    if ( ! erf_seo_sitemap_enabled() ) { return; }
    add_rewrite_rule( '^sitemap\.xml$', 'index.php?erf_seo_sitemap=index', 'top' );
    add_rewrite_rule( '^sitemap-([^/]+?)\.xml$', 'index.php?erf_seo_sitemap=$matches[1]', 'top' );
}

/* -------------------------------------------------------------------------
 * Add the index to robots.txt (only affects the virtual robots.txt; if a
 * physical robots.txt exists this filter does not run, which is correct).
 * ---------------------------------------------------------------------- */
add_filter( 'robots_txt', 'erf_seo_sitemap_robots', 10, 1 );
function erf_seo_sitemap_robots( $output ) {
    if ( ! erf_seo_sitemap_enabled() ) { return $output; }
    $output .= "\nSitemap: " . esc_url( home_url( '/sitemap.xml' ) ) . "\n";
    return $output;
}

/* -------------------------------------------------------------------------
 * Which post types get a sitemap: public, not attachments, not
 * exclude_from_search. Filterable.
 * ---------------------------------------------------------------------- */
function erf_seo_sitemap_post_types() {
    $excluded = (array) erf_seo_options()['sitemap_exclude_types'];
    $out      = array();
    foreach ( get_post_types( array( 'public' => true ), 'objects' ) as $pt ) {
        if ( 'attachment' === $pt->name ) { continue; }
        if ( ! empty( $pt->exclude_from_search ) ) { continue; }
        if ( in_array( $pt->name, $excluded, true ) ) { continue; } // settings opt-out
        $out[] = $pt->name;
    }
    return apply_filters( 'erf_seo_sitemap_post_types', $out );
}

/**
 * Shared query args for a post type: published, not password protected, not
 * noindexed (reuses the Stage 1 meta key _erf_seo_noindex), minus any IDs the
 * site owner excludes via the filter. Meta/term caches are left cold since we
 * only need the ID, permalink, and modified date.
 */
function erf_seo_sitemap_base_args( $post_type ) {
    return array(
        'post_type'              => $post_type,
        'post_status'            => 'publish',
        'has_password'           => false,
        'ignore_sticky_posts'    => true,
        'orderby'                => 'modified',
        'order'                  => 'DESC',
        'update_post_meta_cache' => false,
        'update_post_term_cache' => false,
        'post__not_in'           => array_map( 'absint', (array) apply_filters( 'erf_seo_sitemap_excluded_ids', array(), $post_type ) ),
        // include posts with no noindex meta OR noindex != '1'
        'meta_query'             => array(
            'relation' => 'OR',
            array( 'key' => '_erf_seo_noindex', 'compare' => 'NOT EXISTS' ),
            array( 'key' => '_erf_seo_noindex', 'value' => '1', 'compare' => '!=' ),
        ),
    );
}

/**
 * Total published+indexable count and the newest modified time for a type.
 * One lightweight query (fetches a single post, but asks for the full count).
 *
 * @return array array( 'count' => int, 'lastmod' => string ISO8601 or '' )
 */
function erf_seo_sitemap_type_summary( $post_type ) {
    $q = new WP_Query( array_merge( erf_seo_sitemap_base_args( $post_type ), array(
        'posts_per_page' => 1,
        'no_found_rows'  => false, // we need the total
    ) ) );

    $count   = (int) $q->found_posts;
    $lastmod = ( $count && ! empty( $q->posts[0] ) ) ? get_post_modified_time( 'c', true, $q->posts[0] ) : '';
    return array( 'count' => $count, 'lastmod' => $lastmod );
}

/**
 * Absolute URL for a sitemap. Page 1 has no suffix.
 */
function erf_seo_sitemap_url( $type, $page = 1 ) {
    if ( 'index' === $type ) {
        return home_url( '/sitemap.xml' );
    }
    $slug = 'sitemap-' . $type . ( $page > 1 ? '-' . $page : '' );
    return home_url( '/' . $slug . '.xml' );
}

/**
 * Split an incoming slug ("post", "post-2", "case-study", "case-study-3") into
 * a registered post type and a page number, or null if it is not one of ours.
 */
function erf_seo_parse_sitemap_slug( $slug ) {
    $types = erf_seo_sitemap_post_types();
    if ( in_array( $slug, $types, true ) ) {
        return array( 'type' => $slug, 'page' => 1 );
    }
    if ( preg_match( '/^(.+)-(\d+)$/', $slug, $m ) && in_array( $m[1], $types, true ) ) {
        return array( 'type' => $m[1], 'page' => max( 1, (int) $m[2] ) );
    }
    return null;
}

/**
 * Escape a value for XML text/attribute content.
 */
function erf_seo_xml( $str ) {
    return htmlspecialchars( (string) $str, ENT_XML1 | ENT_QUOTES, 'UTF-8' );
}

/* -------------------------------------------------------------------------
 * Lightweight cache. Each rendered XML string is stored in a transient keyed
 * by a version number; any save/delete bumps the version so old entries are
 * simply ignored (and expire on their own). Correct and cheap: no scanning for
 * keys to delete.
 * ---------------------------------------------------------------------- */
function erf_seo_sitemap_ver() {
    return (int) get_option( 'erf_seo_sm_ver', 1 );
}
function erf_seo_sitemap_bump_ver() {
    update_option( 'erf_seo_sm_ver', erf_seo_sitemap_ver() + 1 );
}
add_action( 'save_post', 'erf_seo_sitemap_bump_ver' );
add_action( 'deleted_post', 'erf_seo_sitemap_bump_ver' );
add_action( 'trashed_post', 'erf_seo_sitemap_bump_ver' );

/* -------------------------------------------------------------------------
 * Render. On template_redirect, if our query var is present we clear any
 * buffered output (guards against a stray BOM / whitespace from another
 * plugin), send XML headers, print, and exit.
 * ---------------------------------------------------------------------- */
add_action( 'template_redirect', 'erf_seo_sitemap_render' );
function erf_seo_sitemap_render() {
    $req = get_query_var( 'erf_seo_sitemap' );
    if ( '' === $req || null === $req ) { return; }
    if ( ! erf_seo_sitemap_enabled() ) { return; } // master switch off

    // Build (or read from cache) BEFORE sending any headers, so an invalid slug
    // can still 404 cleanly.
    $cache_key = 'erf_seo_sm_' . erf_seo_sitemap_ver() . '_' . md5( (string) $req );
    $xml       = get_transient( $cache_key );

    if ( false === $xml ) {
        $xml = ( 'index' === $req ) ? erf_seo_sitemap_index_xml() : erf_seo_sitemap_urlset_xml( $req );
        if ( null !== $xml ) {
            set_transient( $cache_key, $xml, 12 * HOUR_IN_SECONDS );
        }
    }

    // Unknown slug or empty page: hand back a real 404.
    if ( null === $xml ) {
        global $wp_query;
        $wp_query->set_404();
        status_header( 404 );
        nocache_headers();
        return; // let WP render its 404 template
    }

    // Drop any output buffers so nothing precedes the XML declaration.
    while ( ob_get_level() ) { ob_end_clean(); }

    status_header( 200 );
    header( 'Content-Type: application/xml; charset=UTF-8' );
    header( 'X-Robots-Tag: noindex, follow', true ); // the sitemap itself should not be indexed
    echo $xml; // already fully escaped
    exit;
}

/**
 * Build the sitemap index: one <sitemap> entry per type per page.
 */
function erf_seo_sitemap_index_xml() {
    $entries = '';
    foreach ( erf_seo_sitemap_post_types() as $type ) {
        $summary = erf_seo_sitemap_type_summary( $type );
        if ( $summary['count'] < 1 ) { continue; }

        $pages = (int) ceil( $summary['count'] / ERF_SEO_SITEMAP_MAX );
        for ( $p = 1; $p <= $pages; $p++ ) {
            $entries .= "\t<sitemap>\n";
            $entries .= "\t\t<loc>" . erf_seo_xml( esc_url_raw( erf_seo_sitemap_url( $type, $p ) ) ) . "</loc>\n";
            if ( $summary['lastmod'] ) {
                $entries .= "\t\t<lastmod>" . erf_seo_xml( $summary['lastmod'] ) . "</lastmod>\n";
            }
            $entries .= "\t</sitemap>\n";
        }
    }

    $xml  = '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
    $xml .= '<sitemapindex xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . "\n";
    $xml .= $entries;
    $xml .= '</sitemapindex>' . "\n";
    return $xml;
}

/* -------------------------------------------------------------------------
 * Image + video sitemap extensions. Google reads <image:image> / <video:video>
 * children of a normal <url>, so we enrich the per-type urlsets rather than
 * serve a separate file. Everything here is deterministic and local: no
 * rendering, no external calls (the anti-bloat ethos), same-site images only.
 * ---------------------------------------------------------------------- */

// Image file extensions we treat as sitemap-worthy.
function erf_seo_sitemap_image_exts() {
    return array( 'jpg', 'jpeg', 'png', 'gif', 'webp', 'avif' );
}

/**
 * Collect indexable image URLs for a post: featured image, <img src> in the
 * stored content (classic/block), and image URLs embedded in Elementor's data
 * (this site is Elementor, so images live in _elementor_data, not post_content).
 * Same-site only, deduped, capped. Requires post meta to be primed.
 *
 * @return string[] absolute, same-site image URLs
 */
function erf_seo_sitemap_post_images( $post ) {
    $found = array();

    // Featured image (first, so it also serves as the video thumbnail).
    $thumb_id = get_post_thumbnail_id( $post );
    if ( $thumb_id ) {
        $u = wp_get_attachment_image_url( $thumb_id, 'full' );
        if ( $u ) { $found[] = $u; }
    }

    // <img src> in the stored content.
    if ( ! empty( $post->post_content ) && false !== stripos( $post->post_content, '<img' )
        && preg_match_all( '/<img\b[^>]*?\bsrc=["\']([^"\']+)["\']/i', $post->post_content, $m ) ) {
        foreach ( $m[1] as $u ) { $found[] = $u; }
    }

    // Any "url":"…"" in Elementor's JSON whose path ends in an image extension.
    // JSON escapes slashes as \/, so unescape before testing the extension.
    $edata = get_post_meta( $post->ID, '_elementor_data', true );
    if ( is_string( $edata ) && '' !== $edata && preg_match_all( '#"url":"([^"]+)"#i', $edata, $m ) ) {
        $exts = erf_seo_sitemap_image_exts();
        foreach ( $m[1] as $raw ) {
            $u    = str_replace( '\\/', '/', $raw );
            $path = strtok( (string) wp_parse_url( $u, PHP_URL_PATH ), '?' );
            if ( in_array( strtolower( (string) pathinfo( $path, PATHINFO_EXTENSION ) ), $exts, true ) ) {
                $found[] = $u;
            }
        }
    }

    // Normalize to absolute, keep same-site only, dedupe (preserve order), cap.
    $home = strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
    $out  = array();
    foreach ( $found as $u ) {
        $u = trim( html_entity_decode( $u, ENT_QUOTES, 'UTF-8' ) );
        if ( '' === $u ) { continue; }
        if ( 0 === strpos( $u, '//' ) )      { $u = ( is_ssl() ? 'https:' : 'http:' ) . $u; }
        elseif ( 0 === strpos( $u, '/' ) )   { $u = home_url( $u ); }
        $host = strtolower( (string) wp_parse_url( $u, PHP_URL_HOST ) );
        if ( '' === $host || $host !== $home ) { continue; }
        $out[ $u ] = $u; // dedupe by URL
    }
    $out = array_values( $out );

    // Default to Google's own per-URL ceiling (1000): for a photo/video studio
    // the images are the product, so don't truncate a case study arbitrarily.
    $max = (int) apply_filters( 'erf_seo_sitemap_max_images', 1000, $post );
    if ( $max > 0 && count( $out ) > $max ) { $out = array_slice( $out, 0, $max ); }

    return apply_filters( 'erf_seo_sitemap_post_images', $out, $post );
}

/**
 * A <video:video> block for the post's _erf_seo_video URL, or '' when there is
 * no video or no thumbnail (the spec requires a thumbnail). A raw media file
 * becomes content_loc; a page/embed (YouTube, Vimeo) becomes player_loc.
 */
function erf_seo_sitemap_post_video_xml( $post, $thumb_url ) {
    $vid = (string) get_post_meta( $post->ID, '_erf_seo_video', true );
    if ( '' === $vid || '' === (string) $thumb_url ) { return ''; }

    $title = wp_strip_all_tags( get_the_title( $post ) );
    if ( '' === $title ) { $title = get_permalink( $post ); }
    $desc = has_excerpt( $post )
        ? get_the_excerpt( $post )
        : wp_trim_words( wp_strip_all_tags( strip_shortcodes( (string) $post->post_content ) ), 50, '' );
    $desc = trim( $desc );
    if ( '' === $desc ) { $desc = $title; } // description is required

    $path    = strtok( (string) wp_parse_url( $vid, PHP_URL_PATH ), '?' );
    $ext     = strtolower( (string) pathinfo( $path, PATHINFO_EXTENSION ) );
    $loc_tag = in_array( $ext, array( 'mp4', 'webm', 'mov', 'm4v', 'ogv' ), true ) ? 'content_loc' : 'player_loc';

    $x  = "\t\t<video:video>\n";
    $x .= "\t\t\t<video:thumbnail_loc>" . erf_seo_xml( esc_url_raw( $thumb_url ) ) . "</video:thumbnail_loc>\n";
    $x .= "\t\t\t<video:title>" . erf_seo_xml( $title ) . "</video:title>\n";
    $x .= "\t\t\t<video:description>" . erf_seo_xml( $desc ) . "</video:description>\n";
    $x .= "\t\t\t<video:" . $loc_tag . '>' . erf_seo_xml( esc_url_raw( $vid ) ) . '</video:' . $loc_tag . ">\n";
    $x .= "\t\t</video:video>\n";
    return $x;
}

/**
 * Build a sub-sitemap (urlset) for a given slug. Returns null when the slug is
 * not one of ours or the requested page has no posts. Each <url> is enriched
 * with the image + video extensions above.
 */
function erf_seo_sitemap_urlset_xml( $slug ) {
    $parsed = erf_seo_parse_sitemap_slug( $slug );
    if ( null === $parsed ) { return null; }

    $q = new WP_Query( array_merge( erf_seo_sitemap_base_args( $parsed['type'] ), array(
        'posts_per_page'         => ERF_SEO_SITEMAP_MAX,
        'paged'                  => $parsed['page'],
        'no_found_rows'          => true, // page bounds are handled by have_posts()
        'update_post_meta_cache' => true, // we read featured image + elementor + video meta
    ) ) );

    if ( ! $q->have_posts() ) { return null; }

    $urls = '';
    foreach ( $q->posts as $post ) {
        $loc     = get_permalink( $post );
        $lastmod = get_post_modified_time( 'c', true, $post );
        if ( ! $loc ) { continue; }
        $urls .= "\t<url>\n";
        $urls .= "\t\t<loc>" . erf_seo_xml( esc_url_raw( $loc ) ) . "</loc>\n";
        if ( $lastmod ) {
            $urls .= "\t\t<lastmod>" . erf_seo_xml( $lastmod ) . "</lastmod>\n";
        }
        $images = erf_seo_sitemap_post_images( $post );
        foreach ( $images as $img_url ) {
            $urls .= "\t\t<image:image><image:loc>" . erf_seo_xml( esc_url_raw( $img_url ) ) . "</image:loc></image:image>\n";
        }
        $urls .= erf_seo_sitemap_post_video_xml( $post, $images ? $images[0] : '' );
        $urls .= "\t</url>\n";
    }

    $xml  = '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
    $xml .= '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9"'
          . ' xmlns:image="http://www.google.com/schemas/sitemap-image/1.1"'
          . ' xmlns:video="http://www.google.com/schemas/sitemap-video/1.1">' . "\n";
    $xml .= $urls;
    $xml .= '</urlset>' . "\n";
    return $xml;
}
