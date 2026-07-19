<?php
/**
 * Link click tracking: a lightweight, privacy-friendly counter for which links
 * on the site actually get clicked. Same shape as the view counter and the 404
 * log next to it: no cookies, no external analytics, nothing phones home
 * except an aggregate count per link. No custom table, so it installs by
 * copying the folder like the rest of Colophon; storage is a single capped
 * option, evicting the least-recently-clicked link when full.
 *
 * Cache-safe by design, for the same reason as the view counter: erf.studio
 * sits behind a 2h edge cache, so a server-side "record on render" approach
 * cannot see clicks at all. A capture-phase click listener in the browser
 * fires a beacon on every real link click instead, POSTing to a REST route
 * (never edge-cached), so a click is recorded regardless of whether the page
 * itself came from PHP or the CDN.
 *
 * Kit is explicitly excluded. Every Kit tool page tells the visitor "runs
 * entirely in your browser, nothing is uploaded" as a literal, load-bearing
 * claim; adding a click beacon there would make that claim false. See
 * erf_seo_clicks_beacon() below.
 *
 * Storage:
 *   erf_seo_clicks_log (option, array keyed by md5(href))
 */

if ( ! defined( 'ABSPATH' ) ) { exit; }

define( 'ERF_SEO_CLICKS_OPT', 'erf_seo_clicks_log' ); // array keyed by md5(href)
define( 'ERF_SEO_CLICKS_MAX', 500 );                  // distinct links kept

function erf_seo_clicks_on() {
    return ! empty( erf_seo_options()['enable_click_tracking'] );
}

/* -------------------------------------------------------------------------
 * REST: POST /wp-json/erf-seo/v1/click  { "href": "...", "text": "...", "source": "..." }
 * Public (it is a click beacon), but the callback validates hard and writes
 * nothing except a bounded, capped counter.
 * ---------------------------------------------------------------------- */
add_action( 'rest_api_init', function () {
    register_rest_route( 'erf-seo/v1', '/click', array(
        'methods'             => 'POST',
        'callback'            => 'erf_seo_clicks_record',
        'permission_callback' => '__return_true',
        'args'                => array(
            'href'   => array( 'required' => true, 'sanitize_callback' => 'esc_url_raw' ),
            'text'   => array( 'required' => false, 'sanitize_callback' => 'sanitize_text_field' ),
            'source' => array( 'required' => false, 'sanitize_callback' => 'esc_url_raw' ),
        ),
    ) );
} );

function erf_seo_clicks_record( WP_REST_Request $req ) {
    if ( ! erf_seo_clicks_on() ) {
        return new WP_REST_Response( array( 'ok' => false ), 200 );
    }

    $href = (string) $req->get_param( 'href' );
    if ( '' === $href || strlen( $href ) > 500 ) {
        return new WP_REST_Response( array( 'ok' => false ), 200 );
    }

    // Rate limit by IP, not by link: caps write volume from any one visitor so
    // the public endpoint cannot be used to hammer the database, without
    // preventing a real visitor from having two genuine clicks counted.
    $ip  = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
    $rl  = 'erf_seo_click_rl_' . md5( $ip );
    $hit = (int) get_transient( $rl );
    if ( $hit >= 60 ) { // generous; a real visitor does not click 60 links a minute
        return new WP_REST_Response( array( 'ok' => false ), 200 );
    }
    set_transient( $rl, $hit + 1, MINUTE_IN_SECONDS );

    $text   = (string) $req->get_param( 'text' );
    $text   = $text ? mb_substr( trim( $text ), 0, 120 ) : '';
    $source = (string) $req->get_param( 'source' );

    $log = get_option( ERF_SEO_CLICKS_OPT, array() );
    if ( ! is_array( $log ) ) { $log = array(); }

    $key = md5( $href );
    if ( isset( $log[ $key ] ) ) {
        $log[ $key ]['count']++;
        $log[ $key ]['last'] = time();
        if ( $text ) { $log[ $key ]['text'] = $text; }
        if ( $source ) { $log[ $key ]['source'] = $source; }
    } else {
        // Cap distinct links: when full, drop the least-recently-clicked one.
        if ( count( $log ) >= ERF_SEO_CLICKS_MAX ) {
            uasort( $log, function ( $a, $b ) { return ( $a['last'] ?? 0 ) <=> ( $b['last'] ?? 0 ); } );
            array_shift( $log );
        }
        $log[ $key ] = array(
            'href'   => $href,
            'text'   => $text,
            'source' => $source,
            'count'  => 1,
            'last'   => time(),
        );
    }
    update_option( ERF_SEO_CLICKS_OPT, $log, false );

    return new WP_REST_Response( array( 'ok' => true ), 200 );
}

/**
 * The N most-clicked links: array of array( href, text, source, count, last ),
 * sorted by count descending.
 */
function erf_seo_top_clicks( $n = 20 ) {
    $log = get_option( ERF_SEO_CLICKS_OPT, array() );
    if ( ! is_array( $log ) ) { return array(); }
    uasort( $log, function ( $a, $b ) { return ( $b['count'] ?? 0 ) <=> ( $a['count'] ?? 0 ); } );
    return array_slice( array_values( $log ), 0, $n );
}

/* -------------------------------------------------------------------------
 * The beacon. Printed in the footer of every front-end page except the Kit
 * surface. A single capture-phase listener on document catches every link
 * click sitewide, including ones added by page builders after load, without
 * attaching a listener per link. sendBeacon survives the page unloading (the
 * whole point, since a link click is immediately followed by navigation);
 * fetch+keepalive is the fallback where sendBeacon is unavailable.
 * ---------------------------------------------------------------------- */
add_action( 'wp_footer', 'erf_seo_clicks_beacon', 99 );
function erf_seo_clicks_beacon() {
    if ( is_admin() || is_feed() || is_embed() || ! erf_seo_clicks_on() ) { return; }
    // Kit's own pages promise "runs entirely in your browser, nothing is
    // uploaded"; a click beacon there would contradict that literal claim.
    if ( function_exists( 'erf_kit_is_kit_surface' ) && erf_kit_is_kit_surface() ) { return; }

    $url = esc_url_raw( rest_url( 'erf-seo/v1/click' ) );
    ?>
<script>(function(){try{
  var u=<?php echo wp_json_encode( $url ); ?>;
  function send(href,text){
    var d=JSON.stringify({href:href,text:text,source:location.href});
    if(navigator.sendBeacon){navigator.sendBeacon(u,new Blob([d],{type:'application/json'}));}
    else{fetch(u,{method:'POST',headers:{'Content-Type':'application/json'},body:d,keepalive:true});}
  }
  document.addEventListener('click',function(e){
    var a=e.target&&e.target.closest?e.target.closest('a[href]'):null;
    if(!a)return;
    var href=a.href;
    if(!href||href.indexOf('javascript:')===0)return;
    var text=(a.textContent||a.getAttribute('aria-label')||'').replace(/\s+/g,' ').trim().slice(0,120);
    send(href,text);
  },true);
}catch(e){}})();</script>
    <?php
}

/* -------------------------------------------------------------------------
 * Panel readout: the twenty most-clicked links, in the Colophon panel, right
 * below Views.
 * ---------------------------------------------------------------------- */
add_action( 'erf_seo_settings_after', 'erf_seo_clicks_panel', 6 );
function erf_seo_clicks_panel() {
    if ( ! current_user_can( 'manage_options' ) || ! erf_seo_clicks_on() ) { return; }

    $rows = erf_seo_top_clicks( 20 );
    ?>
    <hr>
    <h2 class="title"><?php esc_html_e( 'Link clicks', 'erf-seo' ); ?></h2>
    <p class="description"><?php esc_html_e( 'Privacy-friendly link click counts, sitewide except Kit (which promises nothing leaves the browser). No cookies, no external analytics.', 'erf-seo' ); ?></p>
    <?php if ( $rows ) : ?>
        <table class="widefat striped" style="max-width:820px">
            <thead><tr>
                <th><?php esc_html_e( 'Link', 'erf-seo' ); ?></th>
                <th><?php esc_html_e( 'Clicked from', 'erf-seo' ); ?></th>
                <th style="width:70px;text-align:right"><?php esc_html_e( 'Clicks', 'erf-seo' ); ?></th>
                <th style="width:120px"><?php esc_html_e( 'Last', 'erf-seo' ); ?></th>
            </tr></thead>
            <tbody>
            <?php foreach ( $rows as $r ) : ?>
                <tr>
                    <td>
                        <a href="<?php echo esc_url( $r['href'] ); ?>" target="_blank" rel="noopener"><?php echo esc_html( $r['text'] ? $r['text'] : $r['href'] ); ?></a>
                        <?php if ( $r['text'] ) : ?><div class="description" style="font-size:11px"><?php echo esc_html( $r['href'] ); ?></div><?php endif; ?>
                    </td>
                    <td><?php echo $r['source'] ? '<a href="' . esc_url( $r['source'] ) . '" target="_blank" rel="noopener">' . esc_html( wp_parse_url( $r['source'], PHP_URL_PATH ) ?: $r['source'] ) . '</a>' : '&middot;'; ?></td>
                    <td style="text-align:right"><?php echo esc_html( number_format_i18n( $r['count'] ) ); ?></td>
                    <td><?php echo esc_html( human_time_diff( $r['last'] ) . ' ago' ); ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    <?php else : ?>
        <p class="description"><?php esc_html_e( 'No clicks recorded yet.', 'erf-seo' ); ?></p>
    <?php endif; ?>
    <?php
}
