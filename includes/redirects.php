<?php
/**
 * Redirect manager + 404 log.
 *
 * The thing Yoast charges for. Two halves, both deterministic and local:
 *
 *   1. Redirects: an editable map of source path -> target + status (301/302).
 *      Checked on template_redirect before WordPress decides the page is a 404,
 *      so a moved/renamed URL sends the visitor straight on instead of dead-ending.
 *
 *   2. 404 log: every unmatched request that resolves to a 404 is recorded
 *      (path, hit count, last seen, referrer). The admin turns a logged 404 into
 *      a redirect with one click, so real broken links get fixed instead of lost.
 *
 * Storage is options (autoload off), no custom table, so it installs by copying
 * the folder like the rest of Colophon. Both lists are capped so they cannot grow
 * without bound on a site that gets hammered by a scanner.
 */

if ( ! defined( 'ABSPATH' ) ) { exit; }

define( 'ERF_SEO_REDIRECTS_OPT', 'erf_seo_redirects' );   // array of rows
define( 'ERF_SEO_404LOG_OPT', 'erf_seo_404log' );          // array keyed by path
define( 'ERF_SEO_404LOG_MAX', 300 );                       // distinct paths kept
define( 'ERF_SEO_REDIRECT_SUGGEST_MIN', 50 );               // minimum similar_text() % to show a suggestion

/**
 * Normalise a request path for matching: the path only (no host, no query),
 * lowercased, with a single leading slash and no trailing slash (except root).
 */
function erf_seo_norm_path( $path ) {
    $path = (string) $path;
    // Strip scheme+host if a full URL was given.
    $parsed = wp_parse_url( $path );
    if ( isset( $parsed['path'] ) ) { $path = $parsed['path']; }
    $path = '/' . ltrim( rawurldecode( $path ), '/' );
    $path = strtolower( $path );
    if ( '/' !== $path ) { $path = rtrim( $path, '/' ); }
    return $path;
}

/** The stored redirect rows: [ ['from'=>'/old','to'=>'/new','type'=>301,'hits'=>N,'created'=>ts], ... ] */
function erf_seo_get_redirects() {
    $rows = get_option( ERF_SEO_REDIRECTS_OPT, array() );
    return is_array( $rows ) ? $rows : array();
}

function erf_seo_save_redirects( $rows ) {
    update_option( ERF_SEO_REDIRECTS_OPT, array_values( $rows ), false );
}

/* -------------------------------------------------------------------------
 * Front-end: apply redirects, then log genuine 404s.
 * ---------------------------------------------------------------------- */

// Priority 0: run before the theme's 404 template loads and before our own
// 404 logger, so a matched source never counts as a broken link.
add_action( 'template_redirect', 'erf_seo_apply_redirect', 0 );
function erf_seo_apply_redirect() {
    if ( is_admin() || empty( $_SERVER['REQUEST_URI'] ) ) { return; }
    $req  = erf_seo_norm_path( wp_unslash( $_SERVER['REQUEST_URI'] ) );
    $rows = erf_seo_get_redirects();
    if ( empty( $rows ) ) { return; }

    foreach ( $rows as $i => $r ) {
        if ( erf_seo_norm_path( $r['from'] ) !== $req ) { continue; }
        $to = (string) $r['to'];
        // Relative target -> resolve against home; absolute target used as-is.
        if ( '' === $to ) { return; }
        if ( ! preg_match( '#^https?://#i', $to ) ) { $to = home_url( '/' . ltrim( $to, '/' ) ); }
        $type = in_array( (int) $r['type'], array( 301, 302, 307 ), true ) ? (int) $r['type'] : 301;

        // Count the hit (throttled write: only persist occasionally to avoid a
        // DB write on every single redirected request).
        $rows[ $i ]['hits'] = (int) ( $r['hits'] ?? 0 ) + 1;
        if ( 0 === $rows[ $i ]['hits'] % 5 || $rows[ $i ]['hits'] < 5 ) {
            erf_seo_save_redirects( $rows );
        }

        wp_redirect( esc_url_raw( $to ), $type );
        exit;
    }
}

// Log a real 404 (front-end, GET, not a bot probe, not already logged to death).
add_action( 'template_redirect', 'erf_seo_log_404', 20 );
function erf_seo_log_404() {
    if ( ! is_404() || is_admin() || empty( $_SERVER['REQUEST_URI'] ) ) { return; }
    if ( ! isset( $_SERVER['REQUEST_METHOD'] ) || 'GET' !== $_SERVER['REQUEST_METHOD'] ) { return; }

    $path = erf_seo_norm_path( wp_unslash( $_SERVER['REQUEST_URI'] ) );
    // Ignore obvious junk so the log stays about real broken links, not scanners.
    if ( strlen( $path ) > 300 ) { return; }
    if ( preg_match( '#\.(php|env|git|sql|bak|zip|asp|aspx|cgi)$#i', $path ) ) { return; }

    $log = get_option( ERF_SEO_404LOG_OPT, array() );
    if ( ! is_array( $log ) ) { $log = array(); }

    $ref = isset( $_SERVER['HTTP_REFERER'] ) ? esc_url_raw( wp_unslash( $_SERVER['HTTP_REFERER'] ) ) : '';
    if ( isset( $log[ $path ] ) ) {
        $log[ $path ]['count']++;
        $log[ $path ]['last'] = time();
        if ( $ref ) { $log[ $path ]['ref'] = $ref; }
    } else {
        // Cap distinct paths: when full, drop the least-recently-seen entry.
        if ( count( $log ) >= ERF_SEO_404LOG_MAX ) {
            uasort( $log, function ( $a, $b ) { return ( $a['last'] ?? 0 ) <=> ( $b['last'] ?? 0 ); } );
            array_shift( $log );
        }
        $log[ $path ] = array( 'count' => 1, 'last' => time(), 'ref' => $ref );
    }
    update_option( ERF_SEO_404LOG_OPT, $log, false );
}

/* -------------------------------------------------------------------------
 * Redirect-target suggestions for the 404 log. Pure string matching against
 * existing permalinks (basename and title), no external calls. Candidates are
 * cached briefly since building the list means one query.
 * ---------------------------------------------------------------------- */

function erf_seo_redirect_candidates() {
    $key = 'erf_seo_redir_candidates';
    $c   = get_transient( $key );
    if ( is_array( $c ) ) { return $c; }

    $out = array();
    if ( function_exists( 'erf_seo_sitemap_post_types' ) ) {
        $ids = get_posts( array(
            'post_type'        => erf_seo_sitemap_post_types(),
            'post_status'      => 'publish',
            'posts_per_page'   => 2000,
            'no_found_rows'    => true,
            'suppress_filters' => true,
            'fields'           => 'ids',
        ) );
        foreach ( $ids as $id ) {
            $url = get_permalink( $id );
            if ( ! $url ) { continue; }
            $out[] = array( 'path' => erf_seo_norm_path( $url ), 'title' => get_the_title( $id ) );
        }
    }
    set_transient( $key, $out, 10 * MINUTE_IN_SECONDS );
    return $out;
}
add_action( 'save_post', function () { delete_transient( 'erf_seo_redir_candidates' ); } );
add_action( 'deleted_post', function () { delete_transient( 'erf_seo_redir_candidates' ); } );

/**
 * Best-guess redirect target for a dead $path: fuzzy match its last path
 * segment against every candidate's last segment AND its title (an old slug
 * sometimes matches the new title better than the new slug does), and keep the
 * best score. Returns array('path'=>string, 'score'=>0-100).
 */
function erf_seo_suggest_redirect( $path ) {
    $seg = str_replace( array( '-', '_' ), ' ', trim( (string) basename( $path ), '/' ) );
    $best = array( 'path' => '', 'score' => 0 );
    if ( '' === $seg ) { return $best; }

    foreach ( erf_seo_redirect_candidates() as $c ) {
        if ( $c['path'] === $path ) { continue; }
        $cseg = str_replace( array( '-', '_' ), ' ', trim( (string) basename( $c['path'] ), '/' ) );
        similar_text( strtolower( $seg ), strtolower( $cseg ), $by_slug );
        similar_text( strtolower( $seg ), strtolower( (string) $c['title'] ), $by_title );
        $score = max( $by_slug, $by_title );
        if ( $score > $best['score'] ) { $best = array( 'path' => $c['path'], 'score' => $score ); }
    }
    return $best;
}

/* -------------------------------------------------------------------------
 * Admin: a submenu under Colophon with the redirect table + 404 log.
 * ---------------------------------------------------------------------- */

add_action( 'admin_menu', function () {
    add_submenu_page(
        'erf-seo',
        __( 'Redirects & 404s', 'erf-seo' ),
        __( 'Redirects & 404s', 'erf-seo' ),
        'manage_options',
        'erf-seo-redirects',
        'erf_seo_redirects_page'
    );
}, 20 );

function erf_seo_redirects_page() {
    if ( ! current_user_can( 'manage_options' ) ) { return; }

    // Handle actions.
    if ( isset( $_POST['erf_seo_redir_action'] ) && check_admin_referer( 'erf_seo_redir' ) ) {
        $rows = erf_seo_get_redirects();
        $act  = sanitize_key( $_POST['erf_seo_redir_action'] );

        if ( 'add' === $act ) {
            $from = erf_seo_norm_path( wp_unslash( $_POST['from'] ?? '' ) );
            $to   = trim( (string) wp_unslash( $_POST['to'] ?? '' ) );
            $type = (int) ( $_POST['type'] ?? 301 );
            if ( '' !== $from && '/' !== $from && '' !== $to ) {
                // Replace an existing rule for the same source rather than duplicating.
                $rows = array_filter( $rows, function ( $r ) use ( $from ) { return erf_seo_norm_path( $r['from'] ) !== $from; } );
                $rows[] = array(
                    'from'    => $from,
                    'to'      => preg_match( '#^https?://#i', $to ) ? esc_url_raw( $to ) : erf_seo_norm_path( $to ),
                    'type'    => in_array( $type, array( 301, 302, 307 ), true ) ? $type : 301,
                    'hits'    => 0,
                    'created' => time(),
                );
                erf_seo_save_redirects( $rows );
                echo '<div class="updated notice"><p>Redirect saved.</p></div>';
            } else {
                echo '<div class="error notice"><p>Both a source path and a target are required (and the source cannot be the home page).</p></div>';
            }
        } elseif ( 'delete' === $act ) {
            $del  = erf_seo_norm_path( wp_unslash( $_POST['from'] ?? '' ) );
            $rows = array_filter( $rows, function ( $r ) use ( $del ) { return erf_seo_norm_path( $r['from'] ) !== $del; } );
            erf_seo_save_redirects( $rows );
            echo '<div class="updated notice"><p>Redirect removed.</p></div>';
        }
    }

    if ( isset( $_POST['erf_seo_404_clear'] ) && check_admin_referer( 'erf_seo_redir' ) ) {
        update_option( ERF_SEO_404LOG_OPT, array(), false );
        echo '<div class="updated notice"><p>404 log cleared.</p></div>';
    }
    if ( isset( $_POST['erf_seo_404_ignore'] ) && check_admin_referer( 'erf_seo_redir' ) ) {
        $log = get_option( ERF_SEO_404LOG_OPT, array() );
        $p   = erf_seo_norm_path( wp_unslash( $_POST['path'] ?? '' ) );
        if ( is_array( $log ) && isset( $log[ $p ] ) ) { unset( $log[ $p ] ); update_option( ERF_SEO_404LOG_OPT, $log, false ); }
    }

    $rows = erf_seo_get_redirects();
    $log  = get_option( ERF_SEO_404LOG_OPT, array() );
    if ( ! is_array( $log ) ) { $log = array(); }
    // Show most-hit 404s first.
    uasort( $log, function ( $a, $b ) { return ( $b['count'] ?? 0 ) <=> ( $a['count'] ?? 0 ); } );
    ?>
    <style>
      .erf-rd{max-width:960px}
      .erf-rd .card{background:#fff;border:1px solid #c3c4c7;padding:16px 18px;margin:14px 0}
      .erf-rd table{width:100%;border-collapse:collapse;font-size:13px}
      .erf-rd th,.erf-rd td{text-align:left;padding:7px 8px;border-bottom:1px solid #eee;vertical-align:middle}
      .erf-rd code{font-size:12px}
      .erf-rd .mono{font-family:ui-monospace,monospace}
      .erf-rd .num{font-variant-numeric:tabular-nums;color:#555}
      .erf-rd .inline{display:inline-flex;gap:6px;align-items:center;margin:0}
    </style>
    <div class="wrap erf-rd">
      <?php erf_admin_topbar( 'Colophon', ERF_SEO_VERSION, __( 'developed by Erf Talebi', 'erf-seo' ), __( 'redirects & 404s', 'erf-seo' ) ); ?>
      <p class="description">Move a URL, or turn a broken link people are actually hitting into a redirect. 301 = permanent (passes SEO value), 302 = temporary.</p>

      <div class="card">
        <h2>Add a redirect</h2>
        <form method="post" class="inline">
          <?php wp_nonce_field( 'erf_seo_redir' ); ?>
          <input type="hidden" name="erf_seo_redir_action" value="add">
          <input type="text" name="from" class="regular-text" placeholder="/old-path" style="width:230px">
          <span>&rarr;</span>
          <input type="text" name="to" class="regular-text" placeholder="/new-path or https://…" style="width:260px">
          <select name="type"><option value="301">301</option><option value="302">302</option><option value="307">307</option></select>
          <button class="button button-primary">Add</button>
        </form>
      </div>

      <div class="card">
        <h2>Active redirects <span class="num">(<?php echo count( $rows ); ?>)</span></h2>
        <?php if ( empty( $rows ) ) : ?>
          <p class="description">None yet.</p>
        <?php else : ?>
          <table>
            <tr><th>From</th><th>To</th><th>Type</th><th>Hits</th><th></th></tr>
            <?php foreach ( $rows as $r ) : ?>
              <tr>
                <td class="mono"><code><?php echo esc_html( $r['from'] ); ?></code></td>
                <td class="mono"><code><?php echo esc_html( $r['to'] ); ?></code></td>
                <td><?php echo (int) $r['type']; ?></td>
                <td class="num"><?php echo (int) ( $r['hits'] ?? 0 ); ?></td>
                <td>
                  <form method="post" class="inline">
                    <?php wp_nonce_field( 'erf_seo_redir' ); ?>
                    <input type="hidden" name="erf_seo_redir_action" value="delete">
                    <input type="hidden" name="from" value="<?php echo esc_attr( $r['from'] ); ?>">
                    <button class="button-link delete" style="color:#b32d2e">delete</button>
                  </form>
                </td>
              </tr>
            <?php endforeach; ?>
          </table>
        <?php endif; ?>
      </div>

      <div class="card">
        <h2>Logged 404s <span class="num">(<?php echo count( $log ); ?>)</span></h2>
        <?php if ( empty( $log ) ) : ?>
          <p class="description">No broken links logged. Good sign.</p>
        <?php else : ?>
          <table>
            <tr><th>Path</th><th>Hits</th><th>Last seen</th><th>Referrer</th><th>Fix</th></tr>
            <?php foreach ( $log as $path => $d ) :
                $suggest = erf_seo_suggest_redirect( $path );
                $has_suggestion = $suggest['score'] >= ERF_SEO_REDIRECT_SUGGEST_MIN;
            ?>
              <tr>
                <td class="mono"><code><?php echo esc_html( $path ); ?></code>
                  <?php if ( $has_suggestion ) : ?>
                    <br><span class="description" style="font-size:11px">did you mean <code><?php echo esc_html( $suggest['path'] ); ?></code>? (<?php echo (int) $suggest['score']; ?>% match)</span>
                  <?php endif; ?>
                </td>
                <td class="num"><?php echo (int) ( $d['count'] ?? 0 ); ?></td>
                <td class="num"><?php echo esc_html( human_time_diff( (int) ( $d['last'] ?? 0 ) ) ); ?> ago</td>
                <td class="mono"><?php echo $d['ref'] ? '<code>' . esc_html( wp_parse_url( $d['ref'], PHP_URL_PATH ) ?: $d['ref'] ) . '</code>' : '<span class="description">direct</span>'; ?></td>
                <td>
                  <form method="post" class="inline">
                    <?php wp_nonce_field( 'erf_seo_redir' ); ?>
                    <input type="hidden" name="erf_seo_redir_action" value="add">
                    <input type="hidden" name="from" value="<?php echo esc_attr( $path ); ?>">
                    <input type="text" name="to" placeholder="/redirect-to" value="<?php echo $has_suggestion ? esc_attr( $suggest['path'] ) : ''; ?>" style="width:150px">
                    <select name="type"><option value="301">301</option><option value="302">302</option></select>
                    <button class="button button-small">Redirect</button>
                  </form>
                  <form method="post" class="inline" style="margin-left:6px">
                    <?php wp_nonce_field( 'erf_seo_redir' ); ?>
                    <input type="hidden" name="path" value="<?php echo esc_attr( $path ); ?>">
                    <button class="button-link" name="erf_seo_404_ignore" value="1" style="color:#777">ignore</button>
                  </form>
                </td>
              </tr>
            <?php endforeach; ?>
          </table>
          <form method="post" style="margin-top:12px"><?php wp_nonce_field( 'erf_seo_redir' ); ?>
            <button class="button" name="erf_seo_404_clear" value="1">clear the whole 404 log</button>
          </form>
        <?php endif; ?>
      </div>
    </div>
    <?php
}
