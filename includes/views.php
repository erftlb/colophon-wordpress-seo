<?php
/**
 * Views: a lightweight, privacy-friendly page-view counter surfaced in the
 * Colophon panel. No external analytics, no cookies, nothing phones home, no
 * personal data stored (only a per-post integer and a site total).
 *
 * Cache-safe by design. erf.studio sits behind a 2h edge cache, so PHP does not
 * run on a cached page load, which means a server-side "increment on render"
 * counter would miss almost every view. Instead a tiny beacon fires from the
 * browser to a REST route (POST is never edge-cached), so the count is accurate
 * whether the HTML came from PHP or the CDN. The beacon markup is itself baked
 * into the cached HTML, so it ships with every page.
 *
 * Storage:
 *   _erf_seo_views  (post meta, int) per-post total
 *   erf_seo_views_total (option, int) site total
 */

if ( ! defined( 'ABSPATH' ) ) { exit; }

const ERF_SEO_VIEWS_META  = '_erf_seo_views';
const ERF_SEO_VIEWS_TOTAL = 'erf_seo_views_total';
const ERF_SEO_VIEWS_DAILY = 'erf_seo_daily'; // 'Y-m-d' => array( v => views, u => unique visitors )

function erf_seo_views_on() {
    return ! empty( erf_seo_options()['enable_views'] );
}

/* -------------------------------------------------------------------------
 * REST: POST /wp-json/erf-seo/v1/view  { "id": <post id> }
 * Public (it is a view beacon), but the callback validates hard and writes
 * nothing except a bounded counter.
 * ---------------------------------------------------------------------- */
add_action( 'rest_api_init', function () {
    register_rest_route( 'erf-seo/v1', '/view', array(
        'methods'             => 'POST',
        'callback'            => 'erf_seo_views_record',
        'permission_callback' => '__return_true',
        'args'                => array(
            'id' => array( 'required' => true, 'sanitize_callback' => 'absint' ),
        ),
    ) );
} );

function erf_seo_views_record( WP_REST_Request $req ) {
    if ( ! erf_seo_views_on() ) {
        return new WP_REST_Response( array( 'ok' => false ), 200 );
    }

    $id   = absint( $req->get_param( 'id' ) );
    $post = $id ? get_post( $id ) : null;

    // Only count real, published, public content. Anything else is ignored.
    if ( ! $post || 'publish' !== $post->post_status ) {
        return new WP_REST_Response( array( 'ok' => false ), 200 );
    }
    $pt = get_post_type_object( $post->post_type );
    if ( ! $pt || empty( $pt->public ) ) {
        return new WP_REST_Response( array( 'ok' => false ), 200 );
    }

    // Dedupe: at most one count per IP+post per 6 hours. Uses REMOTE_ADDR only
    // (not a spoofable forwarded header), which also caps write volume so the
    // public endpoint cannot be used to hammer the database.
    $ip  = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
    $day = gmdate( 'Y-m-d', current_time( 'timestamp' ) ); // site-timezone day bucket

    // Unique daily visitor: first hit from this IP today, on any page. Tracked
    // before the per-page dedupe so a returning visitor still counts once/day.
    // Only a hashed IP in a 24h transient, never stored; the daily table keeps
    // counts only, no addresses.
    $vkey = 'erf_seo_uv_' . $day . '_' . md5( $ip );
    if ( ! get_transient( $vkey ) ) {
        set_transient( $vkey, 1, DAY_IN_SECONDS );
        erf_seo_daily_add( $day, 0, 1 );
    }

    // Per-page view dedupe: one count per IP+post per 6 hours.
    $key = 'erf_seo_v_' . md5( $ip . '|' . $id );
    if ( get_transient( $key ) ) {
        return new WP_REST_Response( array( 'ok' => true, 'dup' => true ), 200 );
    }
    set_transient( $key, 1, 6 * HOUR_IN_SECONDS );

    erf_seo_daily_add( $day, 1, 0 );
    $n = (int) get_post_meta( $id, ERF_SEO_VIEWS_META, true ) + 1;
    update_post_meta( $id, ERF_SEO_VIEWS_META, $n );
    update_option( ERF_SEO_VIEWS_TOTAL, (int) get_option( ERF_SEO_VIEWS_TOTAL, 0 ) + 1, false );

    return new WP_REST_Response( array( 'ok' => true, 'views' => $n ), 200 );
}

/**
 * Add to a day's view / visitor tallies. Keeps ~60 days, pruning the oldest.
 * A counts-only table: no IPs, no personal data.
 */
function erf_seo_daily_add( $day, $views, $visitors ) {
    $d = get_option( ERF_SEO_VIEWS_DAILY, array() );
    if ( ! is_array( $d ) ) { $d = array(); }
    if ( ! isset( $d[ $day ] ) ) { $d[ $day ] = array( 'v' => 0, 'u' => 0 ); }
    $d[ $day ]['v'] += (int) $views;
    $d[ $day ]['u'] += (int) $visitors;
    if ( count( $d ) > 70 ) { ksort( $d ); $d = array_slice( $d, -60, null, true ); }
    update_option( ERF_SEO_VIEWS_DAILY, $d, false );
}

/**
 * The N most-viewed published pages: array of array( id, title, views ).
 */
function erf_seo_top_pages( $n = 10 ) {
    global $wpdb;
    $rows = $wpdb->get_results( $wpdb->prepare(
        "SELECT p.ID, p.post_title, m.meta_value AS views
           FROM {$wpdb->postmeta} m
           JOIN {$wpdb->posts} p ON p.ID = m.post_id
          WHERE m.meta_key = %s AND p.post_status = 'publish'
       ORDER BY ( m.meta_value + 0 ) DESC
          LIMIT %d",
        ERF_SEO_VIEWS_META, $n
    ) );
    $out = array();
    foreach ( (array) $rows as $r ) {
        $out[] = array( 'id' => (int) $r->ID, 'title' => $r->post_title ? $r->post_title : ( '#' . $r->ID ), 'views' => (int) $r->views );
    }
    return $out;
}

/**
 * Public analytics summary for the last $days days. Safe to call from anywhere
 * (e.g. the Erf Studio dashboard) once Colophon is active.
 *
 * @return array series[], range_views, range_visitors, today_views,
 *               today_visitors, total_views, top[], days
 */
function erf_seo_analytics( $days = 30 ) {
    $days  = max( 1, min( 60, (int) $days ) );
    $daily = get_option( ERF_SEO_VIEWS_DAILY, array() );
    if ( ! is_array( $daily ) ) { $daily = array(); }

    $now_ts = current_time( 'timestamp' );
    $today  = gmdate( 'Y-m-d', $now_ts );
    $series = array();
    $sum_v  = 0; $sum_u = 0; $today_v = 0; $today_u = 0;

    for ( $i = $days - 1; $i >= 0; $i-- ) {
        $day = gmdate( 'Y-m-d', $now_ts - $i * DAY_IN_SECONDS );
        $v   = isset( $daily[ $day ]['v'] ) ? (int) $daily[ $day ]['v'] : 0;
        $u   = isset( $daily[ $day ]['u'] ) ? (int) $daily[ $day ]['u'] : 0;
        $series[] = array( 'day' => $day, 'v' => $v, 'u' => $u );
        $sum_v += $v; $sum_u += $u;
        if ( $day === $today ) { $today_v = $v; $today_u = $u; }
    }

    return array(
        'series'         => $series,
        'range_views'    => $sum_v,
        'range_visitors' => $sum_u,
        'today_views'    => $today_v,
        'today_visitors' => $today_u,
        'total_views'    => (int) get_option( ERF_SEO_VIEWS_TOTAL, 0 ),
        'top'            => erf_seo_top_pages( 5 ),
        'days'           => $days,
    );
}

/* -------------------------------------------------------------------------
 * The beacon. Printed in the footer of singular front-end pages; fires once on
 * load. sendBeacon when available (survives the page unloading), else a
 * keepalive fetch. Same-origin, so no CORS.
 * ---------------------------------------------------------------------- */
add_action( 'wp_footer', 'erf_seo_views_beacon', 99 );
function erf_seo_views_beacon() {
    if ( is_admin() || is_feed() || is_embed() || ! is_singular() || ! erf_seo_views_on() ) { return; }
    $id = get_queried_object_id();
    if ( ! $id ) { return; }
    $url = esc_url_raw( rest_url( 'erf-seo/v1/view' ) );
    ?>
<script>(function(){try{var u=<?php echo wp_json_encode( $url ); ?>,d=JSON.stringify({id:<?php echo (int) $id; ?>});
if(navigator.sendBeacon){navigator.sendBeacon(u,new Blob([d],{type:'application/json'}));}
else{fetch(u,{method:'POST',headers:{'Content-Type':'application/json'},body:d,keepalive:true});}}catch(e){}})();</script>
    <?php
}

/* -------------------------------------------------------------------------
 * Panel readout: site total + the ten most-viewed pages, in the Colophon panel.
 * ---------------------------------------------------------------------- */
add_action( 'erf_seo_settings_after', 'erf_seo_views_panel', 5 ); // above the Yoast import box
function erf_seo_views_panel() {
    if ( ! current_user_can( 'manage_options' ) || ! erf_seo_views_on() ) { return; }

    $total = (int) get_option( ERF_SEO_VIEWS_TOTAL, 0 );
    $rows  = erf_seo_top_pages( 10 );
    ?>
    <hr>
    <h2 class="title"><?php esc_html_e( 'Views', 'erf-seo' ); ?></h2>
    <p class="description"><?php esc_html_e( 'Privacy-friendly page views, counted in the browser so the edge cache does not hide them. No cookies, no external analytics.', 'erf-seo' ); ?></p>
    <p style="font-size:15px"><strong><?php echo esc_html( number_format_i18n( $total ) ); ?></strong> <?php esc_html_e( 'total views', 'erf-seo' ); ?></p>
    <?php if ( $rows ) : ?>
        <table class="widefat striped" style="max-width:560px">
            <thead><tr><th><?php esc_html_e( 'Page', 'erf-seo' ); ?></th><th style="width:90px;text-align:right"><?php esc_html_e( 'Views', 'erf-seo' ); ?></th></tr></thead>
            <tbody>
            <?php foreach ( $rows as $r ) : ?>
                <tr>
                    <td><a href="<?php echo esc_url( get_permalink( $r['id'] ) ); ?>" target="_blank" rel="noopener"><?php echo esc_html( $r['title'] ); ?></a></td>
                    <td style="text-align:right"><?php echo esc_html( number_format_i18n( $r['views'] ) ); ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    <?php else : ?>
        <p class="description"><?php esc_html_e( 'No views recorded yet.', 'erf-seo' ); ?></p>
    <?php endif; ?>
    <?php
}
