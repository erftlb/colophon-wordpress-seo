<?php
/**
 * Auto social-card generation.
 *
 * When a page has no explicit social image and no featured image, Colophon can
 * render a branded card on the fly (the page title in the studio's mono type)
 * so every share still gets a proper 1200x630 image instead of a bare link.
 * Two layouts: "mono" (title on black, the original look) and "dimmed" (the
 * page's own photo, darkened, with the title over it). A page can also FORCE a
 * layout via the per-page "Card style" field, which is the only way "dimmed"
 * ever gets a real photo to work with: a real featured/OG image already wins
 * over the auto-card by default (erf_seo_image_resolve), so an explicit
 * per-page choice is what lets the branded dimmed card replace a bare photo on
 * purpose. A small "VIDEO" badge overlays either layout when the page has a
 * video URL set. Cards are generated once and cached as real files under
 * uploads, keyed by post id + a hash of everything that affects the pixels.
 *
 * Degrades safely: if GD/FreeType is unavailable, or the feature is off, the
 * filter returns null and head.php simply emits no og:image (today's behaviour).
 */

if ( ! defined( 'ABSPATH' ) ) { exit; }

define( 'ERF_SEO_OG_W', 1200 );
define( 'ERF_SEO_OG_H', 630 );

function erf_seo_og() {
    $o = get_option( 'erf_seo_og', array() );
    return wp_parse_args( is_array( $o ) ? $o : array(), array( 'enabled' => 0 ) );
}

function erf_seo_og_can_render() {
    return function_exists( 'imagecreatetruecolor' ) && function_exists( 'imagettftext' )
        && file_exists( ERF_SEO_PATH . 'assets/fonts/JetBrainsMono-Regular.ttf' );
}

/** Valid layout keys. '' (only stored per-page) means "use the default behaviour". */
function erf_seo_og_styles() { return array( 'mono', 'dimmed' ); }

/* -------------------------------------------------------------------------
 * The image resolver hook. Normally only kicks in when there is NO image
 * anywhere (explicit, featured, or sitewide default) - the original fallback
 * behaviour, unchanged. The one exception: a page whose "Card style" field
 * explicitly forces mono or dimmed gets the branded card even if a real photo
 * was resolved, because that is the whole point of choosing a style.
 * ---------------------------------------------------------------------- */

add_filter( 'erf_seo_image', function ( $img ) {
    if ( ! is_singular() ) { return $img; }
    $o = erf_seo_og();
    if ( empty( $o['enabled'] ) || ! erf_seo_og_can_render() ) { return $img; }

    $id    = get_queried_object_id();
    $style = erf_seo_meta( $id, 'og_style' );
    $force = in_array( $style, erf_seo_og_styles(), true );

    if ( $img && ! $force ) { return $img; } // a real image wins unless a style was explicitly chosen

    $url = erf_seo_og_card_url( $id, $img );
    if ( ! $url ) { return $img; }
    return array( 'id' => 0, 'url' => $url, 'width' => ERF_SEO_OG_W, 'height' => ERF_SEO_OG_H );
}, 20 );

/**
 * Return the URL of the cached card for a post, generating it if missing.
 * $resolved_img is whatever erf_seo_image_resolve() already found (or null),
 * used as the photo source for the "dimmed" layout.
 */
function erf_seo_og_card_url( $post_id, $resolved_img = null ) {
    $title = wp_strip_all_tags( get_the_title( $post_id ) );
    if ( '' === trim( $title ) ) { return ''; }

    $style = erf_seo_meta( $post_id, 'og_style' );
    if ( ! in_array( $style, erf_seo_og_styles(), true ) ) { $style = 'mono'; } // the historical default

    $src_id  = ( 'dimmed' === $style && $resolved_img ) ? (int) $resolved_img['id'] : 0;
    $has_vid = '' !== erf_seo_meta( $post_id, 'video' );

    $hash = substr( md5( $title . '|' . get_bloginfo( 'name' ) . '|' . $style . '|' . $src_id . '|' . ( $has_vid ? 1 : 0 ) ), 0, 8 );
    $up   = wp_get_upload_dir();
    $dir  = trailingslashit( $up['basedir'] ) . 'erf-og';
    $file = $dir . '/card-' . (int) $post_id . '-' . $hash . '.png';
    $url  = trailingslashit( $up['baseurl'] ) . 'erf-og/card-' . (int) $post_id . '-' . $hash . '.png';

    if ( file_exists( $file ) ) { return $url; }
    if ( ! wp_mkdir_p( $dir ) ) { return ''; }

    $src_path = $src_id ? (string) get_attached_file( $src_id ) : '';
    return erf_seo_og_render( $title, $file, $style, $src_path, $has_vid ) ? $url : '';
}

/**
 * Render the card to $file. Returns true on success. $style is 'mono' (title on
 * black) or 'dimmed' (a darkened photo behind the title; falls back to mono if
 * no usable $src_path is given). $has_video overlays a small VIDEO badge.
 */
function erf_seo_og_render( $title, $file, $style = 'mono', $src_path = '', $has_video = false ) {
    $W    = ERF_SEO_OG_W; $H = ERF_SEO_OG_H;
    $font = ERF_SEO_PATH . 'assets/fonts/JetBrainsMono-Regular.ttf';

    $im = imagecreatetruecolor( $W, $H );
    if ( ! $im ) { return false; }

    $painted = ( 'dimmed' === $style && '' !== $src_path ) ? erf_seo_og_paint_dimmed_bg( $im, $src_path, $W, $H ) : false;
    if ( ! $painted ) {
        $black = imagecolorallocate( $im, 10, 10, 10 );
        imagefilledrectangle( $im, 0, 0, $W, $H, $black );
    }

    $white = imagecolorallocate( $im, 244, 244, 244 );
    $grey  = imagecolorallocate( $im, 120, 120, 116 );
    $line  = imagecolorallocate( $im, 60, 60, 58 );

    $pad  = 90;
    $maxw = $W - ( $pad * 2 );

    // Fit the title: shrink the point size until the wrapped block fits the box.
    $title_u = mb_strtoupper( $title );
    $size    = 64;
    $lines   = array();
    for ( ; $size >= 30; $size -= 4 ) {
        $lines = erf_seo_og_wrap( $title_u, $font, $size, $maxw );
        $lineh = $size * 1.5;
        if ( count( $lines ) * $lineh <= 360 && count( $lines ) <= 5 ) { break; }
    }

    // Vertically centre the title block.
    $lineh = $size * 1.5;
    $block = count( $lines ) * $lineh;
    $y     = (int) ( ( $H - $block ) / 2 ) + $size;
    foreach ( $lines as $ln ) {
        imagettftext( $im, $size, 0, $pad, $y, $white, $font, $ln );
        $y += (int) $lineh;
    }

    // Footer: rule + site name mark, letter-spaced.
    imagefilledrectangle( $im, $pad, $H - 110, $pad + 46, $H - 109, $white );
    $mark = mb_strtolower( get_bloginfo( 'name' ) );
    imagettftext( $im, 20, 0, $pad, $H - 70, $grey, $font, $mark );
    // Top-corner tick as a small brand signal.
    imagefilledrectangle( $im, $pad, $pad - 30, $pad + 22, $pad - 28, $line );

    if ( $has_video ) { erf_seo_og_paint_video_badge( $im, $font, $W, $pad ); }

    $ok = imagepng( $im, $file, 6 );
    imagedestroy( $im );
    return (bool) $ok;
}

/**
 * Paint $src_path into $im as a cover-fit crop, darkened with a semi-transparent
 * wash so white title text stays legible over any photo. Returns false (leaving
 * $im untouched) when the source cannot be loaded, so the caller falls back to
 * the flat mono background.
 */
function erf_seo_og_paint_dimmed_bg( $im, $src_path, $W, $H ) {
    if ( '' === $src_path || ! file_exists( $src_path ) ) { return false; }
    $info = @getimagesize( $src_path );
    if ( ! $info ) { return false; }

    switch ( $info[2] ) {
        case IMAGETYPE_JPEG: $src = @imagecreatefromjpeg( $src_path ); break;
        case IMAGETYPE_PNG:  $src = @imagecreatefrompng( $src_path ); break;
        case IMAGETYPE_GIF:  $src = @imagecreatefromgif( $src_path ); break;
        case IMAGETYPE_WEBP: $src = function_exists( 'imagecreatefromwebp' ) ? @imagecreatefromwebp( $src_path ) : false; break;
        default: $src = false;
    }
    if ( ! $src ) { return false; }

    $sw = imagesx( $src ); $sh = imagesy( $src );
    if ( $sw < 1 || $sh < 1 ) { imagedestroy( $src ); return false; }

    // Cover-fit: scale up to fill W x H, then crop the centre.
    $scale = max( $W / $sw, $H / $sh );
    $nw    = max( 1, (int) ceil( $sw * $scale ) );
    $nh    = max( 1, (int) ceil( $sh * $scale ) );
    $tmp   = imagecreatetruecolor( $nw, $nh );
    imagecopyresampled( $tmp, $src, 0, 0, 0, 0, $nw, $nh, $sw, $sh );
    imagedestroy( $src );

    $ox = (int) max( 0, ( $nw - $W ) / 2 );
    $oy = (int) max( 0, ( $nh - $H ) / 2 );
    imagecopy( $im, $tmp, 0, 0, $ox, $oy, $W, $H );
    imagedestroy( $tmp );

    // Dim: a semi-transparent black wash so the title reads over any photo.
    imagealphablending( $im, true );
    $wash = imagecolorallocatealpha( $im, 8, 8, 8, 40 ); // 0 = opaque, 127 = transparent
    imagefilledrectangle( $im, 0, 0, $W, $H, $wash );

    return true;
}

/** A small "VIDEO" pill with a play glyph, top-right corner. */
function erf_seo_og_paint_video_badge( $im, $font, $W, $pad ) {
    $bw = 186; $bh = 46;
    $x1 = $W - $pad - $bw; $y1 = $pad - 34;
    $x2 = $x1 + $bw; $y2 = $y1 + $bh;

    imagealphablending( $im, true );
    $bg = imagecolorallocatealpha( $im, 244, 244, 244, 15 );
    imagefilledrectangle( $im, $x1, $y1, $x2, $y2, $bg );

    $black = imagecolorallocate( $im, 10, 10, 10 );
    $tx    = $x1 + 18;
    $ty    = (int) ( $y1 + ( $bh / 2 ) );
    erf_seo_og_filledpolygon( $im, array( $tx, $ty - 9, $tx, $ty + 9, $tx + 14, $ty ), $black );
    imagettftext( $im, 15, 0, $tx + 26, $ty + 5, $black, $font, 'VIDEO' );
}

/** imagefilledpolygon()'s signature dropped the point-count arg in PHP 8. */
function erf_seo_og_filledpolygon( $im, $points, $color ) {
    if ( PHP_VERSION_ID >= 80000 ) {
        return imagefilledpolygon( $im, $points, $color );
    }
    return imagefilledpolygon( $im, $points, (int) ( count( $points ) / 2 ), $color );
}

/** Greedy word-wrap for imagettftext at a given size/width. */
function erf_seo_og_wrap( $text, $font, $size, $maxw ) {
    $words = preg_split( '/\s+/', trim( $text ) );
    $lines = array();
    $cur   = '';
    foreach ( $words as $w ) {
        $try = '' === $cur ? $w : $cur . ' ' . $w;
        $box = imagettfbbox( $size, 0, $font, $try );
        $wpx = abs( $box[2] - $box[0] );
        if ( $wpx > $maxw && '' !== $cur ) {
            $lines[] = $cur;
            $cur     = $w;
        } else {
            $cur = $try;
        }
    }
    if ( '' !== $cur ) { $lines[] = $cur; }
    return $lines;
}

/* -------------------------------------------------------------------------
 * Regenerate (drop the cache) when a post is saved, so an edited title, style,
 * or video URL's card refreshes on next view. A changed featured image is
 * covered too: the cache filename hashes in the source attachment id, so a new
 * photo simply produces a new file and the old one is just orphaned.
 * ---------------------------------------------------------------------- */

add_action( 'save_post', function ( $post_id ) {
    if ( wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) ) { return; }
    $up  = wp_get_upload_dir();
    $dir = trailingslashit( $up['basedir'] ) . 'erf-og';
    foreach ( (array) glob( $dir . '/card-' . (int) $post_id . '-*.png' ) as $f ) { @unlink( $f ); }
} );

/* -------------------------------------------------------------------------
 * Settings block.
 * ---------------------------------------------------------------------- */

add_action( 'admin_init', function () {
    if ( ! is_admin() || empty( $_POST['erf_seo_og_save'] ) ) { return; }
    if ( ! current_user_can( 'manage_options' ) || ! check_admin_referer( 'erf_seo_og' ) ) { return; }
    update_option( 'erf_seo_og', array( 'enabled' => empty( $_POST['erf_seo_og_enabled'] ) ? 0 : 1 ), false );
    add_settings_error( 'erf_seo_og', 'saved', __( 'Social card settings saved.', 'erf-seo' ), 'updated' );
} );

add_action( 'erf_seo_settings_after', function () {
    $o = erf_seo_og();
    settings_errors( 'erf_seo_og' );
    ?>
    <form method="post" style="max-width:820px;margin-top:26px">
        <?php wp_nonce_field( 'erf_seo_og' ); ?>
        <h2 class="title"><?php esc_html_e( 'Auto social card', 'erf-seo' ); ?></h2>
        <table class="form-table" role="presentation">
            <tr><th scope="row"><?php esc_html_e( 'Enable', 'erf-seo' ); ?></th>
                <td><label><input type="checkbox" name="erf_seo_og_enabled" value="1" <?php checked( ! empty( $o['enabled'] ) ); ?> <?php disabled( ! erf_seo_og_can_render() ); ?>> <?php esc_html_e( 'Generate a branded card for pages with no social or featured image', 'erf-seo' ); ?></label>
                    <?php if ( ! erf_seo_og_can_render() ) : ?>
                        <p class="description" style="color:#b32d2e"><?php esc_html_e( 'GD with FreeType is not available on this server, so cards cannot be rendered. Pages without an image will simply have no og:image.', 'erf-seo' ); ?></p>
                    <?php else : ?>
                        <p class="description"><?php esc_html_e( 'Rendered once and cached. Mono (title on black) by default. A page with its own social or featured image is never overridden, unless that page sets a Card style explicitly (in its Erf SEO box) to force one.', 'erf-seo' ); ?></p>
                    <?php endif; ?>
                </td></tr>
        </table>
        <p><button class="button button-primary" name="erf_seo_og_save" value="1"><?php esc_html_e( 'Save card settings', 'erf-seo' ); ?></button></p>
    </form>
    <?php
} );
