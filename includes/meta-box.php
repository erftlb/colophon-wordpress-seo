<?php
/**
 * Stage 1: the editor meta box. Shows on Pages, Posts, and every public custom
 * post type. Fields: SEO title, meta description, social image, noindex,
 * nofollow, canonical override. Saved as post meta, nonce-protected, each value
 * sanitized on the way in.
 */

if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Register the box on all public post types (attachments excluded).
 */
add_action( 'add_meta_boxes', 'erf_seo_add_meta_box' );
function erf_seo_add_meta_box() {
    $types = get_post_types( array( 'public' => true ), 'names' );
    unset( $types['attachment'] );
    foreach ( $types as $type ) {
        add_meta_box(
            'erf_seo_box',
            __( 'Erf SEO', 'erf-seo' ),
            'erf_seo_render_meta_box',
            $type,
            'normal',
            'high'
        );
    }
}

/**
 * Render the box. A small Google-style snippet preview sits on top, then the
 * fields. The preview and the live title/description fallbacks are wired up in
 * assets/admin.js.
 */
function erf_seo_render_meta_box( $post ) {
    wp_nonce_field( 'erf_seo_save', 'erf_seo_nonce' );

    $title     = erf_seo_meta( $post->ID, 'title' );
    $desc      = erf_seo_meta( $post->ID, 'desc' );
    $og_id     = (int) erf_seo_meta( $post->ID, 'og_image' );
    $noindex   = '1' === erf_seo_meta( $post->ID, 'noindex' );
    $nofollow  = '1' === erf_seo_meta( $post->ID, 'nofollow' );
    $canonical = erf_seo_meta( $post->ID, 'canonical' );
    $video     = erf_seo_meta( $post->ID, 'video' );
    $og_style  = erf_seo_meta( $post->ID, 'og_style' );

    $og_url = $og_id ? wp_get_attachment_image_url( $og_id, 'medium' ) : '';
    $opts   = erf_seo_options();
    ?>
    <div class="erf-seo-box">

        <div class="erf-seo-preview" aria-hidden="true">
            <div class="erf-seo-preview-url"><?php echo esc_html( get_permalink( $post ) ?: home_url( '/' ) ); ?></div>
            <div class="erf-seo-preview-title" data-empty="<?php esc_attr_e( 'Add a title', 'erf-seo' ); ?>"></div>
            <div class="erf-seo-preview-desc" data-empty="<?php esc_attr_e( 'Add a meta description to control the snippet shown in search results.', 'erf-seo' ); ?>"></div>
        </div>

        <p class="erf-seo-field">
            <label for="erf_seo_title"><strong><?php esc_html_e( 'SEO Title', 'erf-seo' ); ?></strong></label>
            <input type="text" id="erf_seo_title" name="erf_seo_title" class="widefat"
                   value="<?php echo esc_attr( $title ); ?>"
                   placeholder="<?php echo esc_attr( str_replace( array( '%title%', '%sitename%' ), array( get_the_title( $post ), $opts['site_name'] ), $opts['title_format'] ) ); ?>">
            <span class="erf-seo-hint"><?php esc_html_e( 'Leave blank to use the page title.', 'erf-seo' ); ?> <span class="erf-seo-count" data-for="erf_seo_title" data-ideal="60"></span></span>
        </p>

        <p class="erf-seo-field">
            <label for="erf_seo_desc"><strong><?php esc_html_e( 'Meta Description', 'erf-seo' ); ?></strong></label>
            <textarea id="erf_seo_desc" name="erf_seo_desc" class="widefat" rows="3"><?php echo esc_textarea( $desc ); ?></textarea>
            <span class="erf-seo-hint"><?php esc_html_e( 'Leave blank to use the excerpt.', 'erf-seo' ); ?> <span class="erf-seo-count" data-for="erf_seo_desc" data-ideal="155"></span></span>
        </p>

        <p class="erf-seo-field">
            <label><strong><?php esc_html_e( 'Social / OG Image', 'erf-seo' ); ?></strong></label>
            <span class="erf-seo-media">
                <span class="erf-seo-media-preview<?php echo $og_url ? ' has-image' : ''; ?>">
                    <?php if ( $og_url ) : ?><img src="<?php echo esc_url( $og_url ); ?>" alt=""><?php endif; ?>
                </span>
                <span class="erf-seo-media-buttons">
                    <button type="button" class="button erf-seo-media-pick"><?php esc_html_e( 'Choose image', 'erf-seo' ); ?></button>
                    <button type="button" class="button-link erf-seo-media-clear"<?php echo $og_id ? '' : ' style="display:none"'; ?>><?php esc_html_e( 'Remove', 'erf-seo' ); ?></button>
                </span>
                <input type="hidden" id="erf_seo_og_image" name="erf_seo_og_image" value="<?php echo esc_attr( $og_id ); ?>">
            </span>
            <span class="erf-seo-hint"><?php esc_html_e( 'Leave blank to use the Featured Image.', 'erf-seo' ); ?></span>
        </p>

        <p class="erf-seo-field">
            <label for="erf_seo_og_style"><strong><?php esc_html_e( 'Card style', 'erf-seo' ); ?></strong></label>
            <select id="erf_seo_og_style" name="erf_seo_og_style">
                <option value="" <?php selected( $og_style, '' ); ?>><?php esc_html_e( 'Default (branded card only if this page has no image at all)', 'erf-seo' ); ?></option>
                <option value="mono" <?php selected( $og_style, 'mono' ); ?>><?php esc_html_e( 'Always use the branded card: title on black', 'erf-seo' ); ?></option>
                <option value="dimmed" <?php selected( $og_style, 'dimmed' ); ?>><?php esc_html_e( 'Always use the branded card: this page\'s photo, dimmed, with the title over it', 'erf-seo' ); ?></option>
            </select>
            <span class="erf-seo-hint"><?php esc_html_e( 'Only takes effect when the auto social card is enabled in Colophon settings. "Always" replaces this page\'s own social/featured image with the branded card.', 'erf-seo' ); ?></span>
        </p>

        <p class="erf-seo-field erf-seo-toggles">
            <label><input type="checkbox" name="erf_seo_noindex" value="1" <?php checked( $noindex ); ?>> <?php esc_html_e( 'noindex (hide from search engines)', 'erf-seo' ); ?></label>
            <label><input type="checkbox" name="erf_seo_nofollow" value="1" <?php checked( $nofollow ); ?>> <?php esc_html_e( 'nofollow (do not follow links on this page)', 'erf-seo' ); ?></label>
        </p>

        <p class="erf-seo-field">
            <label for="erf_seo_canonical"><strong><?php esc_html_e( 'Canonical URL', 'erf-seo' ); ?></strong></label>
            <input type="url" id="erf_seo_canonical" name="erf_seo_canonical" class="widefat"
                   value="<?php echo esc_attr( $canonical ); ?>"
                   placeholder="<?php echo esc_attr( get_permalink( $post ) ?: '' ); ?>">
            <span class="erf-seo-hint"><?php esc_html_e( 'Optional. Only set this to point at a different canonical page.', 'erf-seo' ); ?></span>
        </p>

        <p class="erf-seo-field">
            <label for="erf_seo_video"><strong><?php esc_html_e( 'Video URL', 'erf-seo' ); ?></strong></label>
            <input type="url" id="erf_seo_video" name="erf_seo_video" class="widefat"
                   value="<?php echo esc_attr( $video ); ?>" placeholder="https://…/reel.mp4">
            <span class="erf-seo-hint"><?php esc_html_e( 'Optional. Set the video for this page to emit VideoObject structured data (rich video results).', 'erf-seo' ); ?></span>
        </p>

        <?php erf_seo_render_checklist( $post ); ?>

    </div>
    <?php
}

/**
 * A deterministic pre-publish checklist. NOT a score and NOT keyword analysis:
 * just the handful of concrete things that are either set or not, computed from
 * what the page currently has. Refreshes on save/reload.
 */
function erf_seo_render_checklist( $post ) {
    $rows = array();

    // Effective title length (custom, else the page title through the format).
    $opts  = erf_seo_options();
    $ctitle = erf_seo_meta( $post->ID, 'title' );
    $etitle = '' !== $ctitle ? $ctitle : str_replace( array( '%title%', '%sitename%' ), array( get_the_title( $post ), $opts['site_name'] ), $opts['title_format'] );
    $tlen  = mb_strlen( wp_strip_all_tags( $etitle ) );
    if ( 0 === $tlen ) {
        $rows[] = array( 'warn', __( 'No title - add one.', 'erf-seo' ) );
    } elseif ( $tlen < 30 ) {
        $rows[] = array( 'info', sprintf( __( 'Title is short (%d chars). 30–60 reads best.', 'erf-seo' ), $tlen ) );
    } elseif ( $tlen > 62 ) {
        $rows[] = array( 'info', sprintf( __( 'Title is long (%d chars) and may be cut off in results.', 'erf-seo' ), $tlen ) );
    } else {
        $rows[] = array( 'ok', sprintf( __( 'Title length is good (%d chars).', 'erf-seo' ), $tlen ) );
    }

    // Effective description length.
    $cdesc = erf_seo_meta( $post->ID, 'desc' );
    $edesc = '' !== $cdesc ? $cdesc : ( has_excerpt( $post->ID ) ? get_the_excerpt( $post ) : '' );
    $dlen  = mb_strlen( wp_strip_all_tags( $edesc ) );
    if ( 0 === $dlen ) {
        $rows[] = array( 'info', __( 'No description or excerpt - search engines will guess the snippet.', 'erf-seo' ) );
    } elseif ( $dlen < 70 ) {
        $rows[] = array( 'info', sprintf( __( 'Description is short (%d chars). 70–160 is the sweet spot.', 'erf-seo' ), $dlen ) );
    } elseif ( $dlen > 165 ) {
        $rows[] = array( 'info', sprintf( __( 'Description is long (%d chars) and may be truncated.', 'erf-seo' ), $dlen ) );
    } else {
        $rows[] = array( 'ok', sprintf( __( 'Description length is good (%d chars).', 'erf-seo' ), $dlen ) );
    }

    // Social image present (explicit, featured, or auto-card if enabled).
    $has_img = (int) erf_seo_meta( $post->ID, 'og_image' ) || get_post_thumbnail_id( $post->ID ) || (int) $opts['default_og'];
    $auto    = function_exists( 'erf_seo_og' ) && ! empty( erf_seo_og()['enabled'] );
    if ( $has_img ) {
        $rows[] = array( 'ok', __( 'Has a social/share image.', 'erf-seo' ) );
    } elseif ( $auto ) {
        $rows[] = array( 'info', __( 'No image set - an auto social card will be generated.', 'erf-seo' ) );
    } else {
        $rows[] = array( 'warn', __( 'No social image, featured image, or auto card - shares will have no picture.', 'erf-seo' ) );
    }

    // Indexing sanity.
    if ( '1' === erf_seo_meta( $post->ID, 'noindex' ) ) {
        $rows[] = array( 'warn', __( 'This page is set to noindex - it will not appear in search.', 'erf-seo' ) );
    }

    // Images missing alt text in the content.
    $content = (string) $post->post_content;
    if ( preg_match_all( '/<img\b[^>]*>/i', $content, $imgs ) ) {
        $missing = 0;
        foreach ( $imgs[0] as $tag ) {
            if ( ! preg_match( '/\balt\s*=\s*["\'][^"\']+["\']/i', $tag ) ) { $missing++; }
        }
        if ( $missing > 0 ) {
            $rows[] = array( 'info', sprintf( _n( '%d image is missing alt text.', '%d images are missing alt text.', $missing, 'erf-seo' ), $missing ) );
        } else {
            $rows[] = array( 'ok', __( 'All content images have alt text.', 'erf-seo' ) );
        }
    }
    ?>
    <div class="erf-seo-checklist">
        <strong><?php esc_html_e( 'Checklist', 'erf-seo' ); ?></strong>
        <ul>
            <?php foreach ( $rows as $r ) :
                $icon = 'ok' === $r[0] ? '✓' : ( 'warn' === $r[0] ? '!' : '·' );
            ?>
            <li class="erf-seo-chk erf-seo-chk-<?php echo esc_attr( $r[0] ); ?>"><span class="erf-seo-chk-i"><?php echo esc_html( $icon ); ?></span> <?php echo esc_html( $r[1] ); ?></li>
            <?php endforeach; ?>
        </ul>
    </div>
    <?php
}

/**
 * Save handler. Guards: nonce, autosave, revision, capability. Then each field
 * is sanitized to its type; empty values delete the meta so the DB stays clean.
 */
add_action( 'save_post', 'erf_seo_save_meta', 10, 2 );
function erf_seo_save_meta( $post_id, $post ) {
    if ( ! isset( $_POST['erf_seo_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['erf_seo_nonce'] ) ), 'erf_seo_save' ) ) {
        return;
    }
    if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) { return; }
    if ( wp_is_post_revision( $post_id ) ) { return; }
    if ( ! current_user_can( 'edit_post', $post_id ) ) { return; }

    // string fields: text-sanitized (title, desc) or URL-sanitized (canonical)
    erf_seo_set( $post_id, 'title', isset( $_POST['erf_seo_title'] ) ? sanitize_text_field( wp_unslash( $_POST['erf_seo_title'] ) ) : '' );
    erf_seo_set( $post_id, 'desc', isset( $_POST['erf_seo_desc'] ) ? sanitize_textarea_field( wp_unslash( $_POST['erf_seo_desc'] ) ) : '' );
    erf_seo_set( $post_id, 'canonical', isset( $_POST['erf_seo_canonical'] ) ? esc_url_raw( wp_unslash( $_POST['erf_seo_canonical'] ) ) : '' );
    erf_seo_set( $post_id, 'video', isset( $_POST['erf_seo_video'] ) ? esc_url_raw( wp_unslash( $_POST['erf_seo_video'] ) ) : '' );

    // image: attachment ID
    $og = isset( $_POST['erf_seo_og_image'] ) ? absint( $_POST['erf_seo_og_image'] ) : 0;
    erf_seo_set( $post_id, 'og_image', $og ? (string) $og : '' );

    // checkboxes: '1' or removed
    erf_seo_set( $post_id, 'noindex', ! empty( $_POST['erf_seo_noindex'] ) ? '1' : '' );
    erf_seo_set( $post_id, 'nofollow', ! empty( $_POST['erf_seo_nofollow'] ) ? '1' : '' );

    // whitelisted select
    $style = isset( $_POST['erf_seo_og_style'] ) ? sanitize_key( wp_unslash( $_POST['erf_seo_og_style'] ) ) : '';
    erf_seo_set( $post_id, 'og_style', in_array( $style, array( 'mono', 'dimmed' ), true ) ? $style : '' );
}

/**
 * Update a value, or delete the meta when the value is empty.
 */
function erf_seo_set( $post_id, $key, $value ) {
    $meta_key = '_erf_seo_' . $key;
    if ( '' === $value || null === $value ) {
        delete_post_meta( $post_id, $meta_key );
    } else {
        update_post_meta( $post_id, $meta_key, $value );
    }
}

/**
 * Editor-only assets: the media picker, character counters, and the live
 * snippet preview. Enqueued strictly on the post edit screens.
 */
add_action( 'admin_enqueue_scripts', 'erf_seo_admin_assets' );
function erf_seo_admin_assets( $hook ) {
    if ( 'post.php' !== $hook && 'post-new.php' !== $hook ) { return; }

    // only load where our box actually renders
    $screen = get_current_screen();
    if ( $screen && ! post_type_supports( $screen->post_type, 'title' ) ) { return; }

    wp_enqueue_media();
    wp_enqueue_style( 'erf-seo-admin', ERF_SEO_URL . 'assets/admin.css', array(), ERF_SEO_VERSION );
    wp_enqueue_script( 'erf-seo-admin', ERF_SEO_URL . 'assets/admin.js', array( 'jquery' ), ERF_SEO_VERSION, true );

    wp_localize_script( 'erf-seo-admin', 'ErfSeo', array(
        'chooseTitle'  => __( 'Choose a social image', 'erf-seo' ),
        'chooseButton' => __( 'Use this image', 'erf-seo' ),
        'siteName'     => erf_seo_options()['site_name'],
        'titleFormat'  => erf_seo_options()['title_format'],
    ) );
}
