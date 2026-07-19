<?php
/**
 * IndexNow: tell Bing, Yandex and other participating engines the moment a URL
 * is published or updated, instead of waiting for a crawl. An open protocol, no
 * account, no API key from anyone: the site generates its own key, hosts it at
 * a well-known URL to prove ownership, and POSTs changed URLs to the endpoint.
 *
 * Fits Colophon's ethos: the only outbound call is the ping itself (that IS the
 * feature), it carries nothing but the public URL that just changed, and it is
 * off until switched on.
 */

if ( ! defined( 'ABSPATH' ) ) { exit; }

define( 'ERF_SEO_INDEXNOW_ENDPOINT', 'https://api.indexnow.org/indexnow' );

function erf_seo_indexnow() {
    $o = get_option( 'erf_seo_indexnow', array() );
    $o = wp_parse_args( is_array( $o ) ? $o : array(), array( 'enabled' => 0, 'key' => '' ) );
    // Generate a stable key on first read so the key file + pings agree.
    if ( '' === $o['key'] ) {
        $o['key'] = strtolower( wp_generate_password( 32, false, false ) );
        update_option( 'erf_seo_indexnow', $o, false );
    }
    return $o;
}

/* -------------------------------------------------------------------------
 * Serve the ownership key file at /{key}.txt (its body is just the key).
 * Uses a rewrite tag + template_redirect so it works without a real file.
 * ---------------------------------------------------------------------- */

add_action( 'init', function () {
    // Key charset is [a-z0-9] (strtolower of wp_generate_password with no special
    // chars), so match that - not just hex, or any key with g-z letters 404s.
    add_rewrite_rule( '^([a-z0-9]{32})\.txt$', 'index.php?erf_indexnow_key=$matches[1]', 'top' );
} );
add_filter( 'query_vars', function ( $v ) { $v[] = 'erf_indexnow_key'; return $v; } );

add_action( 'template_redirect', function () {
    $req = get_query_var( 'erf_indexnow_key' );
    if ( ! $req ) { return; }
    $o = erf_seo_indexnow();
    if ( hash_equals( $o['key'], (string) $req ) ) {
        header( 'Content-Type: text/plain; charset=utf-8' );
        echo esc_html( $o['key'] );
    } else {
        status_header( 404 );
    }
    exit;
} );

/* -------------------------------------------------------------------------
 * Physical key file. The virtual endpoint above is enough on a plain host, but
 * some managed stacks (Newfold/Bluehost) short-circuit any non-existent *.txt
 * to a static 404 before WordPress runs, so the rewrite never fires. Writing
 * the key as a real file in the web root is served directly by the web server
 * and works everywhere; the endpoint above stays as a fallback. IndexNow's spec
 * expects a real file anyway.
 * ---------------------------------------------------------------------- */

function erf_seo_indexnow_keyfile_path( $key ) {
    return ABSPATH . $key . '.txt';
}

/**
 * Ensure the key file on disk matches the current key, and remove the file from
 * a previous key if it rotated. Cheap no-op once the file is correct. Best
 * effort: if the web root is not writable, the virtual endpoint still answers on
 * hosts that allow it.
 */
function erf_seo_indexnow_sync_keyfile() {
    $key = erf_seo_indexnow()['key'];
    if ( '' === $key ) { return; }
    $path = erf_seo_indexnow_keyfile_path( $key );

    // Clean up a stale file left by a previous key (only our own 32-char names).
    $prev = (string) get_option( 'erf_seo_indexnow_keyfile', '' );
    if ( '' !== $prev && $prev !== $path && preg_match( '#/[a-z0-9]{32}\.txt$#', $prev ) && file_exists( $prev ) ) {
        @unlink( $prev );
    }

    if ( ! file_exists( $path ) || trim( (string) @file_get_contents( $path ) ) !== $key ) {
        if ( false === @file_put_contents( $path, $key ) ) { return; }
    }
    if ( $prev !== $path ) { update_option( 'erf_seo_indexnow_keyfile', $path, false ); }
}
// Self-heal on any admin request (after the save handler below has run).
add_action( 'admin_init', 'erf_seo_indexnow_sync_keyfile', 20 );

/* -------------------------------------------------------------------------
 * Ping on publish / update of a public, indexable post. Deduped per URL for a
 * short window so a burst of saves does not hammer the endpoint.
 * ---------------------------------------------------------------------- */

add_action( 'transition_post_status', function ( $new, $old, $post ) {
    $o = erf_seo_indexnow();
    if ( empty( $o['enabled'] ) || ! $post instanceof WP_Post ) { return; }

    // Only public post types, and only when the post is (or just became) published.
    $pt = get_post_type_object( $post->post_type );
    if ( ! $pt || empty( $pt->public ) ) { return; }
    if ( 'publish' !== $new && 'publish' !== $old ) { return; }
    if ( '1' === get_post_meta( $post->ID, '_erf_seo_noindex', true ) ) { return; }

    $url = get_permalink( $post );
    if ( ! $url ) { return; }

    $dedupe = 'erf_seo_in_' . md5( $url );
    if ( get_transient( $dedupe ) ) { return; }
    set_transient( $dedupe, 1, 2 * MINUTE_IN_SECONDS );

    erf_seo_indexnow_submit( array( $url ) );
}, 10, 3 );

/**
 * POST a batch of URLs to the IndexNow endpoint. Non-blocking so a save never
 * waits on the network; failures are silent (indexing is best-effort).
 */
function erf_seo_indexnow_submit( $urls ) {
    $o = erf_seo_indexnow();
    if ( empty( $o['enabled'] ) || empty( $urls ) ) { return; }
    $host = wp_parse_url( home_url( '/' ), PHP_URL_HOST );
    $body = wp_json_encode( array(
        'host'        => $host,
        'key'         => $o['key'],
        'keyLocation' => home_url( '/' . $o['key'] . '.txt' ),
        'urlList'     => array_values( array_map( 'esc_url_raw', $urls ) ),
    ) );
    wp_remote_post( ERF_SEO_INDEXNOW_ENDPOINT, array(
        'timeout'  => 5,
        'blocking' => false,
        'headers'  => array( 'Content-Type' => 'application/json; charset=utf-8' ),
        'body'     => $body,
    ) );
    update_option( 'erf_seo_indexnow_last', time(), false );
}

/* -------------------------------------------------------------------------
 * Self-contained settings block (own option, own form) under the main page.
 * ---------------------------------------------------------------------- */

add_action( 'admin_init', function () {
    if ( ! is_admin() || empty( $_POST['erf_seo_indexnow_save'] ) ) { return; }
    if ( ! current_user_can( 'manage_options' ) || ! check_admin_referer( 'erf_seo_indexnow' ) ) { return; }
    $o = erf_seo_indexnow();
    $o['enabled'] = empty( $_POST['erf_seo_indexnow_enabled'] ) ? 0 : 1;
    update_option( 'erf_seo_indexnow', $o, false );
    // Make sure the key-file rewrite exists the first time it is switched on.
    flush_rewrite_rules();
    add_settings_error( 'erf_seo_indexnow', 'saved', __( 'IndexNow settings saved.', 'erf-seo' ), 'updated' );
} );

add_action( 'erf_seo_settings_after', function () {
    $o    = erf_seo_indexnow();
    $last = (int) get_option( 'erf_seo_indexnow_last', 0 );
    settings_errors( 'erf_seo_indexnow' );
    ?>
    <form method="post" style="max-width:820px;margin-top:26px">
        <?php wp_nonce_field( 'erf_seo_indexnow' ); ?>
        <h2 class="title"><?php esc_html_e( 'Instant indexing (IndexNow)', 'erf-seo' ); ?></h2>
        <table class="form-table" role="presentation">
            <tr><th scope="row"><?php esc_html_e( 'Enable', 'erf-seo' ); ?></th>
                <td><label><input type="checkbox" name="erf_seo_indexnow_enabled" value="1" <?php checked( ! empty( $o['enabled'] ) ); ?>> <?php esc_html_e( 'Ping search engines when a page is published or updated', 'erf-seo' ); ?></label>
                    <p class="description"><?php esc_html_e( 'Notifies Bing, Yandex and other IndexNow partners immediately. Google does not participate but crawls faster once other engines do.', 'erf-seo' ); ?></p></td></tr>
            <tr><th scope="row"><?php esc_html_e( 'Ownership key', 'erf-seo' ); ?></th>
                <td><code><?php echo esc_html( $o['key'] ); ?></code>
                    <p class="description"><?php printf( esc_html__( 'Served at %s to prove this site owns the key. Generated automatically.', 'erf-seo' ), '<code>' . esc_html( home_url( '/' . $o['key'] . '.txt' ) ) . '</code>' ); ?></p></td></tr>
            <?php if ( $last ) : ?>
            <tr><th scope="row"><?php esc_html_e( 'Last ping', 'erf-seo' ); ?></th>
                <td><?php echo esc_html( human_time_diff( $last ) ); ?> <?php esc_html_e( 'ago', 'erf-seo' ); ?></td></tr>
            <?php endif; ?>
        </table>
        <p><button class="button button-primary" name="erf_seo_indexnow_save" value="1"><?php esc_html_e( 'Save IndexNow settings', 'erf-seo' ); ?></button></p>
    </form>
    <?php
} );
