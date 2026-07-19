<?php
/**
 * Stage 4: the settings page under Settings -> ERF SEO.
 *
 * One options array ('erf_seo_options'), one option group ('erf_seo'), the
 * WordPress Settings API for rendering + saving, and a single sanitize callback
 * that cleans every field. The values here feed erf_seo_options(), which every
 * other stage already reads, so wiring is automatic.
 */

if ( ! defined( 'ABSPATH' ) ) { exit; }

// The social networks we expose as sameAs fields. Add rows here to add fields.
function erf_seo_social_networks() {
    return array(
        'youtube'   => 'YouTube',
        'instagram' => 'Instagram',
        'tiktok'    => 'TikTok',
        'x'         => 'X / Twitter',
        'linkedin'  => 'LinkedIn',
        'facebook'  => 'Facebook',
        'vimeo'     => 'Vimeo',
    );
}

/* -------------------------------------------------------------------------
 * Menu + registration
 * ---------------------------------------------------------------------- */
add_action( 'admin_menu', 'erf_seo_settings_menu' );
function erf_seo_settings_menu() {
    add_menu_page(
        __( 'Colophon', 'erf-seo' ),
        __( 'Colophon', 'erf-seo' ),
        'manage_options',
        'erf-seo',
        'erf_seo_settings_page',
        erf_seo_menu_icon(),
        80 // below Settings
    );
    // Rename the auto-created first submenu (it otherwise repeats the title).
    add_submenu_page( 'erf-seo', __( 'Colophon Settings', 'erf-seo' ), __( 'Settings', 'erf-seo' ), 'manage_options', 'erf-seo', 'erf_seo_settings_page' );
}

/**
 * Monochrome magnifier icon as a base64 SVG data URI. WordPress recolours it to
 * match the admin scheme.
 */
function erf_seo_menu_icon() {
    $svg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20"><path fill="black" d="M8 2a6 6 0 104.47 10.03l4.25 4.25 1.41-1.41-4.25-4.25A6 6 0 008 2zm0 2a4 4 0 110 8 4 4 0 010-8z"/></svg>';
    return 'data:image/svg+xml;base64,' . base64_encode( $svg );
}

add_action( 'admin_init', 'erf_seo_settings_register' );
function erf_seo_settings_register() {
    register_setting( 'erf_seo', 'erf_seo_options', array(
        'type'              => 'array',
        'sanitize_callback' => 'erf_seo_sanitize_options',
    ) );
    // Sections are rendered by hand in the page callback (simpler than dozens of
    // add_settings_field calls for a form this small), but we register the
    // setting through the API so nonce + capability handling is standard.
}

/* -------------------------------------------------------------------------
 * Sanitize everything on save. Unchecked boxes are absent from POST, so each
 * toggle is coerced explicitly to 0/1.
 * ---------------------------------------------------------------------- */
function erf_seo_sanitize_options( $input ) {
    $in  = is_array( $input ) ? $input : array();
    $out = array();

    // General
    $out['site_name']    = isset( $in['site_name'] ) ? sanitize_text_field( $in['site_name'] ) : '';
    $out['title_format'] = isset( $in['title_format'] ) && '' !== trim( $in['title_format'] ) ? sanitize_text_field( $in['title_format'] ) : '%title% · %sitename%';
    $out['default_desc'] = isset( $in['default_desc'] ) ? sanitize_textarea_field( $in['default_desc'] ) : '';
    $out['default_og']   = isset( $in['default_og'] ) ? absint( $in['default_og'] ) : 0;

    // Organization / schema
    $out['org_name'] = isset( $in['org_name'] ) ? sanitize_text_field( $in['org_name'] ) : '';
    $out['org_logo'] = isset( $in['org_logo'] ) ? absint( $in['org_logo'] ) : 0;

    $out['social'] = array();
    $networks      = erf_seo_social_networks();
    if ( isset( $in['social'] ) && is_array( $in['social'] ) ) {
        foreach ( $networks as $key => $label ) {
            $url = isset( $in['social'][ $key ] ) ? esc_url_raw( trim( $in['social'][ $key ] ) ) : '';
            if ( '' !== $url ) { $out['social'][ $key ] = $url; }
        }
    }

    $out['schema_website'] = empty( $in['schema_website'] ) ? 0 : 1;
    $out['schema_org']     = empty( $in['schema_org'] ) ? 0 : 1;
    $out['schema_article'] = empty( $in['schema_article'] ) ? 0 : 1;

    // Sitemap
    $out['enable_sitemap']        = empty( $in['enable_sitemap'] ) ? 0 : 1;
    $out['sitemap_exclude_types'] = array();
    if ( isset( $in['sitemap_exclude_types'] ) && is_array( $in['sitemap_exclude_types'] ) ) {
        $valid = get_post_types( array( 'public' => true ), 'names' );
        foreach ( $in['sitemap_exclude_types'] as $t ) {
            $t = sanitize_key( $t );
            if ( isset( $valid[ $t ] ) && 'attachment' !== $t ) { $out['sitemap_exclude_types'][] = $t; }
        }
    }

    // Advanced
    $out['disable_core_sitemap'] = empty( $in['disable_core_sitemap'] ) ? 0 : 1;
    $out['schema_on_noindex']    = empty( $in['schema_on_noindex'] ) ? 0 : 1;
    $out['enable_views']         = empty( $in['enable_views'] ) ? 0 : 1;
    $out['enable_click_tracking'] = empty( $in['enable_click_tracking'] ) ? 0 : 1;
    $out['robots_custom']        = isset( $in['robots_custom'] ) ? sanitize_textarea_field( $in['robots_custom'] ) : '';

    // Flushing rewrite rules is needed when the sitemap master switch flips.
    $was = erf_seo_options();
    if ( (int) $was['enable_sitemap'] !== (int) $out['enable_sitemap'] ) {
        // register/unregister happens on next init; schedule a one-off flush.
        update_option( 'erf_seo_needs_flush', 1 );
    }

    return $out;
}

// Flush once after the sitemap switch changed, then clear the marker.
add_action( 'admin_init', function () {
    if ( get_option( 'erf_seo_needs_flush' ) ) {
        erf_seo_sitemap_rewrites();
        flush_rewrite_rules();
        delete_option( 'erf_seo_needs_flush' );
    }
}, 99 );

// Managed robots.txt body. Runs before sitemap.php's filter (priority 10), which
// appends the Sitemap: line after ours. Only fires when no physical robots.txt
// exists (WordPress skips the filter otherwise), which is the correct behaviour.
add_filter( 'robots_txt', function ( $output, $public ) {
    $custom = trim( (string) erf_seo_options()['robots_custom'] );
    return '' === $custom ? $output : $custom . "\n";
}, 9, 2 );

/* -------------------------------------------------------------------------
 * Media uploader script, this screen only.
 * ---------------------------------------------------------------------- */
add_action( 'admin_enqueue_scripts', 'erf_seo_settings_assets' );
function erf_seo_settings_assets( $hook ) {
    // Any of our own screens (top-level + submenus all share the 'erf-seo' hook prefix).
    if ( false !== strpos( (string) $hook, 'erf-seo' ) ) { erf_admin_enqueue( ERF_SEO_URL . 'assets', ERF_SEO_VERSION ); }
    if ( 'toplevel_page_erf-seo' !== $hook ) { return; } // top-level panel hook
    wp_enqueue_media();
    wp_enqueue_script( 'erf-seo-settings', ERF_SEO_URL . 'assets/settings.js', array( 'jquery' ), ERF_SEO_VERSION, true );
}

/* -------------------------------------------------------------------------
 * The page
 * ---------------------------------------------------------------------- */
function erf_seo_settings_page() {
    if ( ! current_user_can( 'manage_options' ) ) { return; }
    $o = erf_seo_options();
    ?>
    <style>
        .erf-seo-panel { max-width: 820px; }
        .erf-seo-panel .form-table th { width: 220px; }
        .erf-seo-panel h2.title { margin-top: 28px; padding-top: 18px; border-top: 1px solid #dcdcde; }
    </style>
    <div class="wrap erf-seo-panel">
        <?php erf_admin_topbar( 'Colophon', ERF_SEO_VERSION, __( 'developed by Erf Talebi', 'erf-seo' ), __( 'lightweight SEO · Erf Studio', 'erf-seo' ) ); ?>
        <p class="description"><?php esc_html_e( 'Empty fields fall back to sensible defaults (page title, featured image, permalink).', 'erf-seo' ); ?></p>

        <form method="post" action="options.php">
            <?php settings_fields( 'erf_seo' ); // nonce + option group ?>

            <h2 class="title"><?php esc_html_e( 'General', 'erf-seo' ); ?></h2>
            <table class="form-table" role="presentation">
                <tr>
                    <th scope="row"><label for="erf_seo_site_name"><?php esc_html_e( 'Site name', 'erf-seo' ); ?></label></th>
                    <td><input name="erf_seo_options[site_name]" id="erf_seo_site_name" type="text" class="regular-text" value="<?php echo esc_attr( $o['site_name'] ); ?>">
                        <p class="description"><?php esc_html_e( 'Used in the title format and schema.', 'erf-seo' ); ?></p></td>
                </tr>
                <tr>
                    <th scope="row"><label for="erf_seo_title_format"><?php esc_html_e( 'Title format', 'erf-seo' ); ?></label></th>
                    <td><input name="erf_seo_options[title_format]" id="erf_seo_title_format" type="text" class="regular-text" value="<?php echo esc_attr( $o['title_format'] ); ?>">
                        <p class="description"><?php esc_html_e( 'Tokens: %title% and %sitename%. Example: %title% · %sitename%', 'erf-seo' ); ?></p></td>
                </tr>
                <tr>
                    <th scope="row"><label for="erf_seo_default_desc"><?php esc_html_e( 'Default meta description', 'erf-seo' ); ?></label></th>
                    <td><textarea name="erf_seo_options[default_desc]" id="erf_seo_default_desc" class="large-text" rows="3"><?php echo esc_textarea( $o['default_desc'] ); ?></textarea>
                        <p class="description"><?php esc_html_e( 'Fallback when a page has no description and no usable excerpt.', 'erf-seo' ); ?></p></td>
                </tr>
                <?php erf_seo_media_row( 'default_og', __( 'Default social image', 'erf-seo' ), (int) $o['default_og'], __( 'Used for og:image when a page has no social image and no featured image.', 'erf-seo' ) ); ?>
            </table>

            <h2 class="title"><?php esc_html_e( 'Organization / Schema', 'erf-seo' ); ?></h2>
            <table class="form-table" role="presentation">
                <tr>
                    <th scope="row"><label for="erf_seo_org_name"><?php esc_html_e( 'Organization name', 'erf-seo' ); ?></label></th>
                    <td><input name="erf_seo_options[org_name]" id="erf_seo_org_name" type="text" class="regular-text" value="<?php echo esc_attr( $o['org_name'] ); ?>"></td>
                </tr>
                <?php erf_seo_media_row( 'org_logo', __( 'Organization logo', 'erf-seo' ), (int) $o['org_logo'], __( 'Used for Organization schema logo. Falls back to the site icon.', 'erf-seo' ) ); ?>
                <tr>
                    <th scope="row"><?php esc_html_e( 'Social profiles', 'erf-seo' ); ?></th>
                    <td>
                        <?php foreach ( erf_seo_social_networks() as $key => $label ) :
                            $val = isset( $o['social'][ $key ] ) ? $o['social'][ $key ] : ''; ?>
                            <p><label style="display:inline-block;min-width:110px"><?php echo esc_html( $label ); ?></label>
                            <input name="erf_seo_options[social][<?php echo esc_attr( $key ); ?>]" type="url" class="regular-text" value="<?php echo esc_attr( $val ); ?>" placeholder="https://"></p>
                        <?php endforeach; ?>
                        <p class="description"><?php esc_html_e( 'Full profile URLs. Output as the Organization schema sameAs list.', 'erf-seo' ); ?></p>
                    </td>
                </tr>
                <tr>
                    <th scope="row"><?php esc_html_e( 'Schema types', 'erf-seo' ); ?></th>
                    <td>
                        <?php erf_seo_checkbox( 'schema_website', __( 'WebSite schema', 'erf-seo' ), $o['schema_website'] ); ?>
                        <?php erf_seo_checkbox( 'schema_org', __( 'Organization schema', 'erf-seo' ), $o['schema_org'] ); ?>
                        <?php erf_seo_checkbox( 'schema_article', __( 'Article schema (posts)', 'erf-seo' ), $o['schema_article'] ); ?>
                    </td>
                </tr>
            </table>

            <h2 class="title"><?php esc_html_e( 'Sitemap', 'erf-seo' ); ?></h2>
            <table class="form-table" role="presentation">
                <tr>
                    <th scope="row"><?php esc_html_e( 'XML sitemap', 'erf-seo' ); ?></th>
                    <td><?php erf_seo_checkbox( 'enable_sitemap', __( 'Enable the XML sitemap at /sitemap.xml', 'erf-seo' ), $o['enable_sitemap'] ); ?></td>
                </tr>
                <tr>
                    <th scope="row"><?php esc_html_e( 'Exclude post types', 'erf-seo' ); ?></th>
                    <td>
                        <?php
                        $excluded = (array) $o['sitemap_exclude_types'];
                        foreach ( get_post_types( array( 'public' => true ), 'objects' ) as $pt ) :
                            if ( 'attachment' === $pt->name ) { continue; } ?>
                            <label style="display:block">
                                <input type="checkbox" name="erf_seo_options[sitemap_exclude_types][]" value="<?php echo esc_attr( $pt->name ); ?>" <?php checked( in_array( $pt->name, $excluded, true ) ); ?>>
                                <?php echo esc_html( $pt->labels->name . ' (' . $pt->name . ')' ); ?>
                            </label>
                        <?php endforeach; ?>
                        <p class="description"><?php esc_html_e( 'Checked types are left out of the sitemap.', 'erf-seo' ); ?></p>
                    </td>
                </tr>
            </table>

            <h2 class="title"><?php esc_html_e( 'Advanced', 'erf-seo' ); ?></h2>
            <table class="form-table" role="presentation">
                <tr>
                    <th scope="row"><?php esc_html_e( 'Core sitemap', 'erf-seo' ); ?></th>
                    <td><?php erf_seo_checkbox( 'disable_core_sitemap', __( 'Disable WordPress core sitemap (/wp-sitemap.xml)', 'erf-seo' ), $o['disable_core_sitemap'] ); ?></td>
                </tr>
                <tr>
                    <th scope="row"><?php esc_html_e( 'Noindexed pages', 'erf-seo' ); ?></th>
                    <td><?php erf_seo_checkbox( 'schema_on_noindex', __( 'Output schema and Open Graph on noindexed pages', 'erf-seo' ), $o['schema_on_noindex'] ); ?></td>
                </tr>
                <tr>
                    <th scope="row"><?php esc_html_e( 'View counter', 'erf-seo' ); ?></th>
                    <td><?php erf_seo_checkbox( 'enable_views', __( 'Count page views (privacy-friendly, no external analytics)', 'erf-seo' ), $o['enable_views'] ); ?></td>
                </tr>
                <tr>
                    <th scope="row"><?php esc_html_e( 'Link click tracking', 'erf-seo' ); ?></th>
                    <td><?php erf_seo_checkbox( 'enable_click_tracking', __( 'Count link clicks sitewide (privacy-friendly, no external analytics, excludes Kit)', 'erf-seo' ), $o['enable_click_tracking'] ); ?></td>
                </tr>
                <tr>
                    <th scope="row"><label for="erf_seo_robots"><?php esc_html_e( 'robots.txt', 'erf-seo' ); ?></label></th>
                    <td>
                        <textarea name="erf_seo_options[robots_custom]" id="erf_seo_robots" class="large-text code" rows="6" spellcheck="false" placeholder="User-agent: *&#10;Disallow: /wp-admin/&#10;Allow: /wp-admin/admin-ajax.php"><?php echo esc_textarea( $o['robots_custom'] ); ?></textarea>
                        <p class="description"><?php esc_html_e( 'Managed robots.txt body. Leave empty for the WordPress default. When set, this is served verbatim and the sitemap line is appended automatically. Only applies when no physical robots.txt file exists in the site root.', 'erf-seo' ); ?></p>
                    </td>
                </tr>
            </table>

            <?php submit_button(); ?>
        </form>

        <?php do_action( 'erf_seo_settings_after' ); // Stage 5 import box, etc. ?>

        <?php erf_admin_credit( __( 'Colophon · an Erf Studio tool, developed and commissioned by Erf Talebi.', 'erf-seo' ) ); ?>
    </div>
    <?php
}

/** A single checkbox bound to erf_seo_options[$key]. */
function erf_seo_checkbox( $key, $label, $checked ) {
    printf(
        '<label style="display:block;margin-bottom:6px"><input type="checkbox" name="erf_seo_options[%1$s]" value="1" %2$s> %3$s</label>',
        esc_attr( $key ),
        checked( ! empty( $checked ), true, false ),
        esc_html( $label )
    );
}

/** A media-picker table row: preview + Choose/Remove + hidden attachment ID. */
function erf_seo_media_row( $key, $label, $att_id, $desc ) {
    $url = $att_id ? wp_get_attachment_image_url( $att_id, 'medium' ) : '';
    ?>
    <tr>
        <th scope="row"><?php echo esc_html( $label ); ?></th>
        <td>
            <div class="erf-seo-media" data-target="erf_seo_<?php echo esc_attr( $key ); ?>">
                <div class="erf-seo-media-preview" style="width:140px;height:80px;border:1px solid #dcdcde;border-radius:4px;background:#f6f7f7;overflow:hidden;display:flex;align-items:center;justify-content:center;margin-bottom:6px">
                    <?php if ( $url ) : ?><img src="<?php echo esc_url( $url ); ?>" alt="" style="width:100%;height:100%;object-fit:cover"><?php endif; ?>
                </div>
                <button type="button" class="button erf-seo-media-pick"><?php esc_html_e( 'Choose image', 'erf-seo' ); ?></button>
                <button type="button" class="button-link erf-seo-media-clear" style="color:#d63638;<?php echo $att_id ? '' : 'display:none'; ?>"><?php esc_html_e( 'Remove', 'erf-seo' ); ?></button>
                <input type="hidden" id="erf_seo_<?php echo esc_attr( $key ); ?>" name="erf_seo_options[<?php echo esc_attr( $key ); ?>]" value="<?php echo esc_attr( $att_id ); ?>">
            </div>
            <p class="description"><?php echo esc_html( $desc ); ?></p>
        </td>
    </tr>
    <?php
}
