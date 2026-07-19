<?php
/**
 * Internal-link suggestions.
 *
 * On the edit screen, list other published pages whose title is named in this
 * page's text but not yet linked. Pure, deterministic string matching: no
 * external calls, no AI, no "SEO score". It only suggests; nothing is changed.
 * This is the honest version of the Yoast-Premium internal-linking feature.
 */

if ( ! defined( 'ABSPATH' ) ) { exit; }

/** Readable plain text of a post: stripped content plus Elementor text values. */
function erf_seo_post_text( $post ) {
    $text  = wp_strip_all_tags( (string) $post->post_content );
    $edata = get_post_meta( $post->ID, '_elementor_data', true );
    if ( is_string( $edata ) && '' !== $edata
        && preg_match_all( '#"(?:title|editor|text|description|caption|heading_title)":"([^"]*)"#i', $edata, $m ) ) {
        foreach ( $m[1] as $frag ) { $text .= ' ' . wp_strip_all_tags( stripslashes( $frag ) ); }
    }
    return html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
}

/** Suggestions for $post: other published posts/pages named but not linked. */
function erf_seo_link_suggestions( $post, $limit = 8 ) {
    $text = erf_seo_post_text( $post );
    if ( '' === trim( $text ) ) { return array(); }
    $haystack = ' ' . strtolower( preg_replace( '/\s+/', ' ', $text ) ) . ' ';

    // URLs already present anywhere in this page (content + Elementor), so a page
    // that is already linked is not suggested again.
    $linked_blob = strtolower( (string) $post->post_content . ' ' . (string) get_post_meta( $post->ID, '_elementor_data', true ) );

    $candidates = get_posts( array(
        'post_type'        => array( 'post', 'page' ),
        'post_status'      => 'publish',
        'posts_per_page'   => 500,
        'post__not_in'     => array( $post->ID ),
        'orderby'          => 'title',
        'order'            => 'ASC',
        'no_found_rows'    => true,
        'suppress_filters' => true,
    ) );

    $out = array();
    foreach ( $candidates as $c ) {
        $title = trim( wp_strip_all_tags( html_entity_decode( $c->post_title, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) );
        if ( mb_strlen( $title ) < 4 ) { continue; }                          // too short to match safely
        if ( false === strpos( $haystack, ' ' . strtolower( $title ) . ' ' ) ) { continue; } // not named
        $url = get_permalink( $c );
        if ( $url && false !== strpos( $linked_blob, strtolower( rtrim( $url, '/' ) ) ) ) { continue; } // already linked
        $out[] = array( 'id' => $c->ID, 'title' => $title, 'url' => $url );
        if ( count( $out ) >= $limit ) { break; }
    }
    return apply_filters( 'erf_seo_link_suggestions', $out, $post );
}

/* meta box on the standard edit screen for public types */
add_action( 'add_meta_boxes', function () {
    foreach ( get_post_types( array( 'public' => true ), 'names' ) as $pt ) {
        if ( 'attachment' === $pt ) { continue; }
        add_meta_box( 'erf-seo-links', __( 'Internal link suggestions', 'erf-seo' ), 'erf_seo_link_meta_box', $pt, 'side', 'low' );
    }
} );

function erf_seo_link_meta_box( $post ) {
    $s = erf_seo_link_suggestions( $post );
    if ( empty( $s ) ) {
        echo '<p class="description">' . esc_html__( 'No unlinked mentions of your other pages found in this content. Pages you name in the text but have not linked will show up here.', 'erf-seo' ) . '</p>';
        return;
    }
    echo '<p class="description">' . esc_html__( 'Named in this content but not linked yet:', 'erf-seo' ) . '</p><ul style="margin:0">';
    foreach ( $s as $row ) {
        printf(
            '<li style="margin-bottom:8px"><strong>%s</strong><br><a href="%s" target="_blank" rel="noopener" style="font-size:11px;word-break:break-all">%s</a></li>',
            esc_html( $row['title'] ),
            esc_url( (string) $row['url'] ),
            esc_html( (string) $row['url'] )
        );
    }
    echo '</ul><p class="description" style="margin-top:8px">' . esc_html__( 'Copy a URL to link the mention. Suggestions only.', 'erf-seo' ) . '</p>';
}
