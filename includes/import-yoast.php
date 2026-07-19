<?php
/**
 * Stage 5: one-time import of existing Yoast SEO data into Erf SEO.
 *
 * Copies Yoast's per-page meta into the _erf_seo_* keys, and only fills a field
 * that is still empty in Erf SEO (never clobbers anything set here). Yoast
 * "template" values that contain %%...%% tokens (e.g. the default title
 * "%%title%% %%sep%% %%sitename%%") are skipped, since Erf SEO's own fallback
 * already produces the equivalent and importing the raw template would print
 * literal percent tokens.
 *
 * Mapping:
 *   _yoast_wpseo_title                 -> _erf_seo_title      (skip if has %%)
 *   _yoast_wpseo_metadesc              -> _erf_seo_desc       (skip if has %%)
 *   _yoast_wpseo_canonical             -> _erf_seo_canonical
 *   _yoast_wpseo_opengraph-image-id    -> _erf_seo_og_image
 *   _yoast_wpseo_meta-robots-noindex   -> _erf_seo_noindex    ('1' = noindex)
 *   _yoast_wpseo_meta-robots-nofollow  -> _erf_seo_nofollow   ('1' = nofollow)
 *
 * Idempotent: safe to run more than once (already-filled fields are left alone).
 * Runs from a button on Settings -> ERF SEO, or wp-cli: erf_seo_import_yoast().
 */

if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Do the import. Returns a per-field count report. $dry_run reports what would
 * change without writing.
 */
function erf_seo_import_yoast( $dry_run = false ) {
    global $wpdb;

    $report = array(
        'scanned' => 0, 'title' => 0, 'desc' => 0, 'canonical' => 0,
        'og_image' => 0, 'noindex' => 0, 'nofollow' => 0, 'skipped_template' => 0,
    );

    $like = $wpdb->esc_like( '_yoast_wpseo_' ) . '%';
    $ids  = $wpdb->get_col( $wpdb->prepare(
        "SELECT DISTINCT post_id FROM {$wpdb->postmeta} WHERE meta_key LIKE %s",
        $like
    ) );

    $noindex_changed = false;

    foreach ( $ids as $pid ) {
        $pid = (int) $pid;
        if ( ! get_post( $pid ) ) { continue; }
        $report['scanned']++;

        // Title
        $yt = (string) get_post_meta( $pid, '_yoast_wpseo_title', true );
        if ( '' !== $yt && '' === erf_seo_meta( $pid, 'title' ) ) {
            if ( false !== strpos( $yt, '%%' ) ) {
                $report['skipped_template']++;
            } else {
                if ( ! $dry_run ) { update_post_meta( $pid, '_erf_seo_title', sanitize_text_field( $yt ) ); }
                $report['title']++;
            }
        }

        // Description
        $yd = (string) get_post_meta( $pid, '_yoast_wpseo_metadesc', true );
        if ( '' !== $yd && '' === erf_seo_meta( $pid, 'desc' ) ) {
            if ( false !== strpos( $yd, '%%' ) ) {
                $report['skipped_template']++;
            } else {
                if ( ! $dry_run ) { update_post_meta( $pid, '_erf_seo_desc', sanitize_textarea_field( $yd ) ); }
                $report['desc']++;
            }
        }

        // Canonical
        $yc = (string) get_post_meta( $pid, '_yoast_wpseo_canonical', true );
        if ( '' !== $yc && '' === erf_seo_meta( $pid, 'canonical' ) ) {
            if ( ! $dry_run ) { update_post_meta( $pid, '_erf_seo_canonical', esc_url_raw( $yc ) ); }
            $report['canonical']++;
        }

        // Social image (attachment ID)
        $yimg = (int) get_post_meta( $pid, '_yoast_wpseo_opengraph-image-id', true );
        if ( $yimg && 0 === (int) erf_seo_meta( $pid, 'og_image' ) ) {
            if ( ! $dry_run ) { update_post_meta( $pid, '_erf_seo_og_image', (string) $yimg ); }
            $report['og_image']++;
        }

        // noindex (Yoast: '1' = noindex, '2' = index, else default)
        if ( '1' === (string) get_post_meta( $pid, '_yoast_wpseo_meta-robots-noindex', true ) && '' === erf_seo_meta( $pid, 'noindex' ) ) {
            if ( ! $dry_run ) { update_post_meta( $pid, '_erf_seo_noindex', '1' ); }
            $report['noindex']++;
            $noindex_changed = true;
        }

        // nofollow (Yoast: '1' = nofollow)
        if ( '1' === (string) get_post_meta( $pid, '_yoast_wpseo_meta-robots-nofollow', true ) && '' === erf_seo_meta( $pid, 'nofollow' ) ) {
            if ( ! $dry_run ) { update_post_meta( $pid, '_erf_seo_nofollow', '1' ); }
            $report['nofollow']++;
        }
    }

    if ( ! $dry_run ) {
        // update_post_meta does not fire save_post, so bump the sitemap cache by
        // hand when we newly noindexed anything.
        if ( $noindex_changed && function_exists( 'erf_seo_sitemap_bump_ver' ) ) {
            erf_seo_sitemap_bump_ver();
        }
        update_option( 'erf_seo_yoast_imported', current_time( 'mysql' ) );
    }

    return $report;
}

/* -------------------------------------------------------------------------
 * Admin UI: a "Import from Yoast" box rendered at the bottom of the settings
 * page (via the erf_seo_settings_after hook), plus its POST handler and notice.
 * ---------------------------------------------------------------------- */
add_action( 'erf_seo_settings_after', 'erf_seo_yoast_import_box' );
function erf_seo_yoast_import_box() {
    if ( ! current_user_can( 'manage_options' ) ) { return; }
    global $wpdb;

    $like     = $wpdb->esc_like( '_yoast_wpseo_' ) . '%';
    $rows     = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key LIKE %s", $like ) );
    $imported = get_option( 'erf_seo_yoast_imported' );
    ?>
    <hr>
    <h2 class="title"><?php esc_html_e( 'Import from Yoast', 'erf-seo' ); ?></h2>
    <p class="description"><?php esc_html_e( 'Copies existing Yoast per-page SEO (title, description, canonical, social image, noindex, nofollow) into Erf SEO. Only fills fields you have not already set here. Template titles like %%title%% are skipped. Safe to run more than once.', 'erf-seo' ); ?></p>
    <p>
        <?php echo $rows ? esc_html( sprintf( _n( '%d Yoast meta row found.', '%d Yoast meta rows found.', $rows, 'erf-seo' ), $rows ) ) : esc_html__( 'No Yoast meta found.', 'erf-seo' ); ?>
        <?php if ( $imported ) { echo ' ' . esc_html( sprintf( __( 'Last import: %s', 'erf-seo' ), $imported ) ); } ?>
    </p>
    <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
        <input type="hidden" name="action" value="erf_seo_import_yoast">
        <?php wp_nonce_field( 'erf_seo_import_yoast' ); ?>
        <?php submit_button( __( 'Import from Yoast now', 'erf-seo' ), 'secondary', 'submit', false ); ?>
    </form>
    <?php
}

add_action( 'admin_post_erf_seo_import_yoast', 'erf_seo_handle_yoast_import' );
function erf_seo_handle_yoast_import() {
    if ( ! current_user_can( 'manage_options' ) ) { wp_die( 'Insufficient permissions.' ); }
    check_admin_referer( 'erf_seo_import_yoast' );

    $r   = erf_seo_import_yoast( false );
    $msg = sprintf(
        /* translators: import counts */
        __( 'Yoast import complete: %1$d titles, %2$d descriptions, %3$d canonicals, %4$d images, %5$d noindex, %6$d nofollow (scanned %7$d, %8$d templates skipped).', 'erf-seo' ),
        $r['title'], $r['desc'], $r['canonical'], $r['og_image'], $r['noindex'], $r['nofollow'], $r['scanned'], $r['skipped_template']
    );

    wp_safe_redirect( add_query_arg(
        array( 'page' => 'erf-seo', 'erf_seo_imported' => rawurlencode( $msg ) ),
        admin_url( 'admin.php' ) // top-level ERF SEO panel
    ) );
    exit;
}

add_action( 'admin_notices', 'erf_seo_import_notice' );
function erf_seo_import_notice() {
    if ( isset( $_GET['page'], $_GET['erf_seo_imported'] ) && 'erf-seo' === $_GET['page'] ) { // phpcs:ignore WordPress.Security.NonceVerification
        echo '<div class="notice notice-success is-dismissible"><p>'
            . esc_html( sanitize_text_field( wp_unslash( $_GET['erf_seo_imported'] ) ) ) // phpcs:ignore WordPress.Security.NonceVerification
            . '</p></div>';
    }
}
