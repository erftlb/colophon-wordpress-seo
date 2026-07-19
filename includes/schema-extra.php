<?php
/**
 * Richer structured data, layered on top of Stage 3's @graph via the
 * erf_seo_schema_graph filter so schema.php stays untouched:
 *
 *   - BreadcrumbList  on every non-front singular view (also drives the
 *     breadcrumb trail helper the Elementor widget renders).
 *   - LocalBusiness   site-wide, from a self-contained settings block. Empty by
 *     default: nothing is emitted until the address is filled in (no fake data).
 *   - VideoObject     per page, from the _erf_seo_video meta field. Turns a work
 *     page into a video rich result for a studio whose product IS video.
 *   - Person          the article author, upgraded from a bare name to a linked
 *     node with a profile url.
 *
 * All local, no external calls.
 */

if ( ! defined( 'ABSPATH' ) ) { exit; }

/* -------------------------------------------------------------------------
 * LocalBusiness settings (own option, own form, own save). Rendered under the
 * main settings form via the erf_seo_settings_after hook.
 * ---------------------------------------------------------------------- */

function erf_seo_local() {
    $defaults = array(
        'enabled'    => 0,
        'type'       => 'LocalBusiness', // schema.org type (LocalBusiness, ProfessionalService, etc.)
        'name'       => '',
        'street'     => '',
        'locality'   => '',  // city
        'region'     => '',  // province/state
        'postal'     => '',
        'country'    => '',  // ISO like CA
        'phone'      => '',
        'price'      => '',  // e.g. $$
        'lat'        => '',
        'lng'        => '',
        'hours'      => '',  // free text, e.g. "Mo-Fr 09:00-18:00"
    );
    $saved = get_option( 'erf_seo_local', array() );
    return wp_parse_args( is_array( $saved ) ? $saved : array(), $defaults );
}

add_action( 'admin_init', function () {
    if ( ! is_admin() || empty( $_POST['erf_seo_local_save'] ) ) { return; }
    if ( ! current_user_can( 'manage_options' ) || ! check_admin_referer( 'erf_seo_local' ) ) { return; }
    $in  = isset( $_POST['erf_seo_local'] ) && is_array( $_POST['erf_seo_local'] ) ? wp_unslash( $_POST['erf_seo_local'] ) : array();
    $out = array(
        'enabled'  => empty( $in['enabled'] ) ? 0 : 1,
        'type'     => sanitize_text_field( $in['type'] ?? 'LocalBusiness' ),
        'name'     => sanitize_text_field( $in['name'] ?? '' ),
        'street'   => sanitize_text_field( $in['street'] ?? '' ),
        'locality' => sanitize_text_field( $in['locality'] ?? '' ),
        'region'   => sanitize_text_field( $in['region'] ?? '' ),
        'postal'   => sanitize_text_field( $in['postal'] ?? '' ),
        'country'  => sanitize_text_field( $in['country'] ?? '' ),
        'phone'    => sanitize_text_field( $in['phone'] ?? '' ),
        'price'    => sanitize_text_field( $in['price'] ?? '' ),
        'lat'      => sanitize_text_field( $in['lat'] ?? '' ),
        'lng'      => sanitize_text_field( $in['lng'] ?? '' ),
        'hours'    => sanitize_text_field( $in['hours'] ?? '' ),
    );
    update_option( 'erf_seo_local', $out, false );
    add_settings_error( 'erf_seo_local', 'saved', __( 'Local business details saved.', 'erf-seo' ), 'updated' );
} );

add_action( 'erf_seo_settings_after', function () {
    $l = erf_seo_local();
    settings_errors( 'erf_seo_local' );
    ?>
    <form method="post" style="max-width:820px;margin-top:26px">
        <?php wp_nonce_field( 'erf_seo_local' ); ?>
        <h2 class="title"><?php esc_html_e( 'Local business (schema)', 'erf-seo' ); ?></h2>
        <p class="description"><?php esc_html_e( 'Fill this in for a physical or local service business to appear in the local pack and "near me" results. Leave the box unchecked to emit nothing.', 'erf-seo' ); ?></p>
        <table class="form-table" role="presentation">
            <tr><th scope="row"><?php esc_html_e( 'Enable', 'erf-seo' ); ?></th>
                <td><label><input type="checkbox" name="erf_seo_local[enabled]" value="1" <?php checked( ! empty( $l['enabled'] ) ); ?>> <?php esc_html_e( 'Emit LocalBusiness structured data', 'erf-seo' ); ?></label></td></tr>
            <tr><th scope="row"><label><?php esc_html_e( 'Schema type', 'erf-seo' ); ?></label></th>
                <td><input type="text" name="erf_seo_local[type]" class="regular-text" value="<?php echo esc_attr( $l['type'] ); ?>">
                    <p class="description"><?php esc_html_e( 'e.g. LocalBusiness, ProfessionalService, PhotographyBusiness.', 'erf-seo' ); ?></p></td></tr>
            <tr><th scope="row"><label><?php esc_html_e( 'Business name', 'erf-seo' ); ?></label></th>
                <td><input type="text" name="erf_seo_local[name]" class="regular-text" value="<?php echo esc_attr( $l['name'] ); ?>" placeholder="<?php echo esc_attr( get_bloginfo( 'name' ) ); ?>"></td></tr>
            <tr><th scope="row"><label><?php esc_html_e( 'Street address', 'erf-seo' ); ?></label></th>
                <td><input type="text" name="erf_seo_local[street]" class="regular-text" value="<?php echo esc_attr( $l['street'] ); ?>"></td></tr>
            <tr><th scope="row"><label><?php esc_html_e( 'City / region / postal', 'erf-seo' ); ?></label></th>
                <td>
                    <input type="text" name="erf_seo_local[locality]" value="<?php echo esc_attr( $l['locality'] ); ?>" placeholder="<?php esc_attr_e( 'City', 'erf-seo' ); ?>" style="width:150px">
                    <input type="text" name="erf_seo_local[region]" value="<?php echo esc_attr( $l['region'] ); ?>" placeholder="<?php esc_attr_e( 'Region', 'erf-seo' ); ?>" style="width:120px">
                    <input type="text" name="erf_seo_local[postal]" value="<?php echo esc_attr( $l['postal'] ); ?>" placeholder="<?php esc_attr_e( 'Postal', 'erf-seo' ); ?>" style="width:110px">
                    <input type="text" name="erf_seo_local[country]" value="<?php echo esc_attr( $l['country'] ); ?>" placeholder="CA" style="width:60px">
                </td></tr>
            <tr><th scope="row"><label><?php esc_html_e( 'Phone / price', 'erf-seo' ); ?></label></th>
                <td>
                    <input type="text" name="erf_seo_local[phone]" value="<?php echo esc_attr( $l['phone'] ); ?>" placeholder="+1 416 …" style="width:180px">
                    <input type="text" name="erf_seo_local[price]" value="<?php echo esc_attr( $l['price'] ); ?>" placeholder="$$" style="width:70px">
                </td></tr>
            <tr><th scope="row"><label><?php esc_html_e( 'Geo (lat / lng)', 'erf-seo' ); ?></label></th>
                <td>
                    <input type="text" name="erf_seo_local[lat]" value="<?php echo esc_attr( $l['lat'] ); ?>" placeholder="43.6532" style="width:130px">
                    <input type="text" name="erf_seo_local[lng]" value="<?php echo esc_attr( $l['lng'] ); ?>" placeholder="-79.3832" style="width:130px">
                </td></tr>
            <tr><th scope="row"><label><?php esc_html_e( 'Opening hours', 'erf-seo' ); ?></label></th>
                <td><input type="text" name="erf_seo_local[hours]" class="regular-text" value="<?php echo esc_attr( $l['hours'] ); ?>" placeholder="Mo-Fr 09:00-18:00">
                    <p class="description"><?php esc_html_e( 'Schema.org opening-hours format. Optional.', 'erf-seo' ); ?></p></td></tr>
        </table>
        <p><button class="button button-primary" name="erf_seo_local_save" value="1"><?php esc_html_e( 'Save local details', 'erf-seo' ); ?></button></p>
    </form>
    <?php
} );

/* -------------------------------------------------------------------------
 * Breadcrumb trail: [ ['name'=>…,'url'=>…], … ] from Home to the current view.
 * Shared by the schema below and the Elementor widget's render.
 * ---------------------------------------------------------------------- */

function erf_seo_breadcrumb_trail() {
    $trail = array( array( 'name' => __( 'Home', 'erf-seo' ), 'url' => home_url( '/' ) ) );

    if ( is_singular() ) {
        $id   = get_queried_object_id();
        $post = get_post( $id );
        if ( ! $post ) { return $trail; }

        // For a hierarchical type, walk the real ancestors.
        if ( is_post_type_hierarchical( $post->post_type ) ) {
            $ancestors = array_reverse( get_post_ancestors( $id ) );
            foreach ( $ancestors as $anc ) {
                $trail[] = array( 'name' => wp_strip_all_tags( get_the_title( $anc ) ), 'url' => get_permalink( $anc ) );
            }
        } elseif ( 'post' === $post->post_type ) {
            // Posts: primary category in the trail.
            $cats = get_the_category( $id );
            if ( $cats ) {
                $c = $cats[0];
                $trail[] = array( 'name' => $c->name, 'url' => get_category_link( $c->term_id ) );
            }
        } else {
            // A CPT: link its archive if it has one.
            $pt = get_post_type_object( $post->post_type );
            if ( $pt && $pt->has_archive ) {
                $link = get_post_type_archive_link( $post->post_type );
                if ( $link ) { $trail[] = array( 'name' => $pt->labels->name, 'url' => $link ); }
            }
        }
        $trail[] = array( 'name' => wp_strip_all_tags( get_the_title( $id ) ), 'url' => get_permalink( $id ) );
    } elseif ( is_category() || is_tag() || is_tax() ) {
        $trail[] = array( 'name' => single_term_title( '', false ), 'url' => '' );
    } elseif ( is_post_type_archive() ) {
        $trail[] = array( 'name' => post_type_archive_title( '', false ), 'url' => '' );
    } elseif ( is_search() ) {
        $trail[] = array( 'name' => sprintf( __( 'Search: %s', 'erf-seo' ), get_search_query() ), 'url' => '' );
    } elseif ( is_author() ) {
        $trail[] = array( 'name' => get_the_author_meta( 'display_name', (int) get_query_var( 'author' ) ), 'url' => '' );
    } elseif ( is_archive() ) {
        $trail[] = array( 'name' => wp_strip_all_tags( get_the_archive_title() ), 'url' => '' );
    }

    return apply_filters( 'erf_seo_breadcrumb_trail', $trail );
}

/**
 * Render the trail as accessible nav markup. The JSON-LD BreadcrumbList is
 * emitted separately in the graph, so this is purely the visible trail; classes
 * are namespaced so a theme/widget can style it.
 *
 * @param array $args  'sep' => separator string, 'home' => show home (bool)
 */
function erf_seo_breadcrumbs_html( $args = array() ) {
    $args  = wp_parse_args( $args, array( 'sep' => '/', 'home' => true ) );
    $trail = erf_seo_breadcrumb_trail();
    if ( empty( $args['home'] ) ) { array_shift( $trail ); }
    if ( count( $trail ) < 1 ) { return ''; }

    $out = '<nav class="erf-crumbs" aria-label="' . esc_attr__( 'Breadcrumb', 'erf-seo' ) . '"><ol>';
    $last = count( $trail ) - 1;
    foreach ( $trail as $i => $step ) {
        $out .= '<li class="erf-crumbs-item">';
        if ( $i < $last && ! empty( $step['url'] ) ) {
            $out .= '<a href="' . esc_url( $step['url'] ) . '">' . esc_html( $step['name'] ) . '</a>';
        } else {
            $out .= '<span aria-current="page">' . esc_html( $step['name'] ) . '</span>';
        }
        if ( $i < $last ) { $out .= '<span class="erf-crumbs-sep" aria-hidden="true">' . esc_html( $args['sep'] ) . '</span>'; }
        $out .= '</li>';
    }
    $out .= '</ol></nav>';
    return $out;
}

add_shortcode( 'erf_breadcrumbs', function ( $atts ) {
    $atts = shortcode_atts( array( 'sep' => '/', 'home' => '1' ), $atts, 'erf_breadcrumbs' );
    return erf_seo_breadcrumbs_html( array( 'sep' => $atts['sep'], 'home' => '1' === (string) $atts['home'] ) );
} );

/* -------------------------------------------------------------------------
 * Layer the extra nodes onto the graph.
 * ---------------------------------------------------------------------- */

add_filter( 'erf_seo_schema_graph', 'erf_seo_schema_extra_nodes' );
function erf_seo_schema_extra_nodes( $graph ) {
    // BreadcrumbList on singular non-front pages.
    if ( is_singular() && ! is_front_page() ) {
        $trail = erf_seo_breadcrumb_trail();
        if ( count( $trail ) > 1 ) {
            $items = array();
            foreach ( $trail as $i => $step ) {
                $item = array(
                    '@type'    => 'ListItem',
                    'position' => $i + 1,
                    // Decode HTML entities (&#8217; etc.) so structured data carries
                    // clean text, not markup escapes. The visible trail re-escapes.
                    'name'     => html_entity_decode( (string) $step['name'], ENT_QUOTES | ENT_HTML5, 'UTF-8' ),
                );
                if ( ! empty( $step['url'] ) ) { $item['item'] = $step['url']; }
                $items[] = $item;
            }
            $graph[] = array(
                '@type'           => 'BreadcrumbList',
                '@id'             => get_permalink() . '#breadcrumb',
                'itemListElement' => $items,
            );
        }

        // VideoObject from a per-page video URL (studio work pages).
        $vid = erf_seo_meta( get_queried_object_id(), 'video' );
        if ( '' !== $vid ) {
            $img = erf_seo_image();
            $node = array(
                '@type'        => 'VideoObject',
                '@id'          => get_permalink() . '#video',
                'name'         => wp_strip_all_tags( get_the_title() ),
                'description'  => erf_seo_build_desc(),
                'uploadDate'   => get_post_time( 'c', true ),
                'contentUrl'   => esc_url_raw( $vid ),
            );
            if ( $img ) { $node['thumbnailUrl'] = $img['url']; }
            $graph[] = $node;
        }
    }

    // LocalBusiness site-wide, only when enabled and given an address.
    $l = erf_seo_local();
    if ( ! empty( $l['enabled'] ) && ( '' !== $l['street'] || '' !== $l['locality'] ) ) {
        $node = array(
            '@type' => $l['type'] !== '' ? $l['type'] : 'LocalBusiness',
            '@id'   => home_url( '/#localbusiness' ),
            'name'  => $l['name'] !== '' ? $l['name'] : get_bloginfo( 'name' ),
            'url'   => home_url( '/' ),
        );
        $addr = array_filter( array(
            '@type'           => 'PostalAddress',
            'streetAddress'   => $l['street'],
            'addressLocality' => $l['locality'],
            'addressRegion'   => $l['region'],
            'postalCode'      => $l['postal'],
            'addressCountry'  => $l['country'],
        ) );
        if ( count( $addr ) > 1 ) { $node['address'] = $addr; }
        if ( '' !== $l['phone'] ) { $node['telephone'] = $l['phone']; }
        if ( '' !== $l['price'] ) { $node['priceRange'] = $l['price']; }
        if ( '' !== $l['lat'] && '' !== $l['lng'] ) {
            $node['geo'] = array( '@type' => 'GeoCoordinates', 'latitude' => $l['lat'], 'longitude' => $l['lng'] );
        }
        if ( '' !== $l['hours'] ) { $node['openingHours'] = $l['hours']; }
        $img = ( function_exists( 'erf_seo_image' ) ) ? erf_seo_image() : null;
        if ( $img ) { $node['image'] = $img['url']; }
        $node['sameAs'] = erf_seo_social_urls();
        if ( empty( $node['sameAs'] ) ) { unset( $node['sameAs'] ); }
        $graph[] = $node;
    }

    // Upgrade the Article author (already a Person by name) to a linked node
    // with a profile url. Done here on the whole graph because schema.php builds
    // the Article node without a per-node filter.
    if ( is_singular( 'post' ) ) {
        $author_id = (int) get_post_field( 'post_author', get_queried_object_id() );
        if ( $author_id ) {
            foreach ( $graph as $k => $node ) {
                if ( isset( $node['@type'] ) && 'Article' === $node['@type'] ) {
                    $graph[ $k ]['author'] = array(
                        '@type' => 'Person',
                        'name'  => get_the_author_meta( 'display_name', $author_id ),
                        'url'   => get_author_posts_url( $author_id ),
                    );
                }
            }
        }
    }

    return $graph;
}
