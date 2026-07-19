<?php
/**
 * Bulk SEO editor.
 *
 * One table of published content with inline SEO title, meta description, and
 * noindex, so a whole site can be tuned without opening each page. Writes the
 * same meta keys the per-page box uses (_erf_seo_title/_erf_seo_desc/
 * _erf_seo_noindex). Capability-checked, nonce-protected, paginated.
 */

if ( ! defined( 'ABSPATH' ) ) { exit; }

add_action( 'admin_menu', function () {
    add_submenu_page( 'erf-seo', __( 'Bulk SEO editor', 'erf-seo' ), __( 'Bulk editor', 'erf-seo' ), 'manage_options', 'erf-seo-bulk', 'erf_seo_bulk_page' );
}, 20 );

/** Save posted rows before render (handles its own redirect-free notice). */
function erf_seo_bulk_maybe_save() {
    if ( empty( $_POST['erf_seo_bulk_save'] ) ) { return 0; }
    if ( ! current_user_can( 'manage_options' ) || ! check_admin_referer( 'erf_seo_bulk' ) ) { return 0; }
    $rows = isset( $_POST['erf'] ) && is_array( $_POST['erf'] ) ? wp_unslash( $_POST['erf'] ) : array();
    $ids  = isset( $_POST['erf_ids'] ) && is_array( $_POST['erf_ids'] ) ? array_map( 'absint', $_POST['erf_ids'] ) : array();
    $saved = 0;
    foreach ( $ids as $id ) {
        if ( ! $id || ! current_user_can( 'edit_post', $id ) ) { continue; }
        $r     = isset( $rows[ $id ] ) && is_array( $rows[ $id ] ) ? $rows[ $id ] : array();
        $title = isset( $r['title'] ) ? sanitize_text_field( $r['title'] ) : '';
        $desc  = isset( $r['desc'] ) ? sanitize_textarea_field( $r['desc'] ) : '';
        $noidx = ! empty( $r['noindex'] );
        // Only touch meta when it actually changes, to keep revisions/caches quiet.
        if ( $title !== (string) get_post_meta( $id, '_erf_seo_title', true ) ) {
            '' === $title ? delete_post_meta( $id, '_erf_seo_title' ) : update_post_meta( $id, '_erf_seo_title', $title );
        }
        if ( $desc !== (string) get_post_meta( $id, '_erf_seo_desc', true ) ) {
            '' === $desc ? delete_post_meta( $id, '_erf_seo_desc' ) : update_post_meta( $id, '_erf_seo_desc', $desc );
        }
        $was = '1' === (string) get_post_meta( $id, '_erf_seo_noindex', true );
        if ( $noidx !== $was ) {
            $noidx ? update_post_meta( $id, '_erf_seo_noindex', '1' ) : delete_post_meta( $id, '_erf_seo_noindex' );
        }
        $saved++;
    }
    return $saved;
}

function erf_seo_bulk_page() {
    if ( ! current_user_can( 'manage_options' ) ) { return; }
    $saved = erf_seo_bulk_maybe_save();

    $types   = get_post_types( array( 'public' => true ), 'objects' );
    unset( $types['attachment'] );
    $type    = isset( $_GET['pt'] ) ? sanitize_key( $_GET['pt'] ) : 'page';
    if ( ! isset( $types[ $type ] ) ) { $type = 'page'; }
    $paged   = max( 1, isset( $_GET['paged'] ) ? (int) $_GET['paged'] : 1 );
    $per      = 50;

    $q = new WP_Query( array(
        'post_type'      => $type,
        'post_status'    => 'publish',
        'posts_per_page' => $per,
        'paged'          => $paged,
        'orderby'        => 'title',
        'order'          => 'ASC',
    ) );
    ?>
    <div class="wrap">
      <?php erf_admin_topbar( 'Colophon', ERF_SEO_VERSION, __( 'developed by Erf Talebi', 'erf-seo' ), __( 'bulk SEO editor', 'erf-seo' ) ); ?>
      <?php if ( $saved ) : ?><div class="notice notice-success is-dismissible"><p><?php echo esc_html( sprintf( _n( '%d item updated.', '%d items updated.', $saved, 'erf-seo' ), $saved ) ); ?></p></div><?php endif; ?>
      <p class="description"><?php esc_html_e( 'Empty fields fall back to the defaults (page title, excerpt, indexable). Edits save the same fields as the per-page box.', 'erf-seo' ); ?></p>

      <h2 class="nav-tab-wrapper" style="margin-bottom:12px">
        <?php foreach ( $types as $key => $obj ) :
            $url = add_query_arg( array( 'page' => 'erf-seo-bulk', 'pt' => $key ), admin_url( 'admin.php' ) ); ?>
          <a class="nav-tab <?php echo $key === $type ? 'nav-tab-active' : ''; ?>" href="<?php echo esc_url( $url ); ?>"><?php echo esc_html( $obj->labels->name ); ?></a>
        <?php endforeach; ?>
      </h2>

      <form method="post">
        <?php wp_nonce_field( 'erf_seo_bulk' ); ?>
        <table class="widefat striped">
          <thead><tr>
            <th style="width:22%"><?php esc_html_e( 'Page', 'erf-seo' ); ?></th>
            <th style="width:30%"><?php esc_html_e( 'SEO title', 'erf-seo' ); ?></th>
            <th style="width:40%"><?php esc_html_e( 'Meta description', 'erf-seo' ); ?></th>
            <th style="width:8%;text-align:center"><?php esc_html_e( 'noindex', 'erf-seo' ); ?></th>
          </tr></thead>
          <tbody>
          <?php if ( ! $q->have_posts() ) : ?>
            <tr><td colspan="4"><?php esc_html_e( 'No published items of this type.', 'erf-seo' ); ?></td></tr>
          <?php else : while ( $q->have_posts() ) : $q->the_post(); $id = get_the_ID();
              $t = (string) get_post_meta( $id, '_erf_seo_title', true );
              $d = (string) get_post_meta( $id, '_erf_seo_desc', true );
              $n = '1' === (string) get_post_meta( $id, '_erf_seo_noindex', true ); ?>
            <tr>
              <td>
                <input type="hidden" name="erf_ids[]" value="<?php echo (int) $id; ?>">
                <a href="<?php echo esc_url( (string) get_edit_post_link( $id ) ); ?>"><?php echo esc_html( get_the_title() ?: ( '#' . $id ) ); ?></a>
              </td>
              <td><input type="text" class="widefat" name="erf[<?php echo (int) $id; ?>][title]" value="<?php echo esc_attr( $t ); ?>" placeholder="<?php echo esc_attr( wp_strip_all_tags( get_the_title() ) ); ?>"></td>
              <td><textarea class="widefat" rows="2" name="erf[<?php echo (int) $id; ?>][desc]"><?php echo esc_textarea( $d ); ?></textarea></td>
              <td style="text-align:center"><input type="checkbox" name="erf[<?php echo (int) $id; ?>][noindex]" value="1" <?php checked( $n ); ?>></td>
            </tr>
          <?php endwhile; endif; wp_reset_postdata(); ?>
          </tbody>
        </table>
        <p style="margin-top:12px"><button class="button button-primary" name="erf_seo_bulk_save" value="1"><?php esc_html_e( 'Save all changes', 'erf-seo' ); ?></button></p>
      </form>

      <?php
      $total = (int) $q->max_num_pages;
      if ( $total > 1 ) {
          $base = add_query_arg( array( 'page' => 'erf-seo-bulk', 'pt' => $type, 'paged' => '%#%' ), admin_url( 'admin.php' ) );
          echo '<div class="tablenav"><div class="tablenav-pages">' . wp_kses_post( paginate_links( array(
              'base' => $base, 'format' => '', 'current' => $paged, 'total' => $total, 'type' => 'plain',
          ) ) ) . '</div></div>';
      }
      ?>
    </div>
    <?php
}
