<?php
namespace ISC;
defined( 'ABSPATH' ) || exit;

final class Admin {
    private static $plugin;

    public static function boot( $plugin ) {
        self::$plugin = $plugin;
        add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
        add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
        add_action( 'admin_post_isc_replace', array( __CLASS__, 'submit' ) );
        add_action( 'wp_ajax_isc_existing_media', array( __CLASS__, 'existing_media' ) );
        add_filter( 'plugin_action_links_' . plugin_basename( $plugin ), array( __CLASS__, 'links' ) );
    }

    public static function links( $links ) {
        array_unshift( $links, '<a href="' . esc_url( admin_url( 'tools.php?page=image-search-and-replace' ) ) . '">Search images</a>' );
        return $links;
    }

    public static function menu() {
        add_management_page( 'Image Search and Replace', 'Image Replace', 'manage_options', 'image-search-and-replace', array( __CLASS__, 'page' ) );
        // Register after plugins load, following Missing Media 404's late admin_head ordering.
        add_action( 'admin_head', array( __CLASS__, 'order_menu' ), PHP_INT_MAX );
    }

    public static function order_menu() {
        global $submenu;
        if ( empty( $submenu['tools.php'] ) || ! is_array( $submenu['tools.php'] ) ) { return; }
        $items = array_values( $submenu['tools.php'] );
        $own = null;
        $anchor = null;
        foreach ( $items as $index => $item ) {
            if ( isset( $item[2] ) && 'image-search-and-replace' === $item[2] ) { $own = $index; }
            elseif ( isset( $item[2] ) && 'missing-media-404' === $item[2] ) { $anchor = $index; }
        }
        if ( null === $own || null === $anchor || $own === $anchor + 1 ) { return; }
        $item = $items[ $own ];
        array_splice( $items, $own, 1 );
        if ( $own < $anchor ) { --$anchor; }
        array_splice( $items, $anchor + 1, 0, array( $item ) );
        $submenu['tools.php'] = $items;
    }

    public static function assets( $hook ) {
        if ( 'tools_page_image-search-and-replace' !== $hook ) { return; }
        wp_enqueue_style( 'isc-admin', plugins_url( 'assets/admin.css', self::$plugin ), array(), ISC_VERSION );
        wp_enqueue_script( 'isc-admin', plugins_url( 'assets/admin.js', self::$plugin ), array(), ISC_VERSION, true );
        wp_enqueue_script( 'isc-tracking', plugins_url( 'assets/tracking.js', self::$plugin ), array( 'isc-admin' ), ISC_VERSION, true );
        wp_localize_script( 'isc-tracking', 'iscTracking', array(
            'url' => admin_url( 'admin-ajax.php' ),
            'nonce' => wp_create_nonce( 'isc_tracking' ),
            'usageEngine' => Usage::ENGINE,
            'scanStates' => array(
                'idle' => array( __( 'Ready to scan', 'image-search-and-replace' ), '' ),
                'running' => array( __( 'Scanning in progress', 'image-search-and-replace' ), __( 'You can switch tabs or windows while scanning. Keep this scan tab open. Use Pause scan to stop temporarily.', 'image-search-and-replace' ) ),
                'paused' => array( __( 'Scan paused', 'image-search-and-replace' ), __( 'Progress is saved. Select Resume scan to continue.', 'image-search-and-replace' ) ),
                'pausing' => array( __( 'Pausing scan…', 'image-search-and-replace' ), __( 'Waiting for the current batch to finish. No new batches will start.', 'image-search-and-replace' ) ),
                'stopping' => array( __( 'Stopping scan…', 'image-search-and-replace' ), __( 'Waiting for the current batch to finish. No new batches will start.', 'image-search-and-replace' ) ),
                'stopped' => array( __( 'Scan stopped', 'image-search-and-replace' ), __( 'Saved results are retained. Select Rescan usage to start a new scan.', 'image-search-and-replace' ) ),
                'complete' => array( __( 'Scan completed', 'image-search-and-replace' ), '' ),
                'issues' => array( __( 'Scan finished with issues', 'image-search-and-replace' ), __( 'Review the warnings and results below.', 'image-search-and-replace' ) ),
                'error' => array( __( 'Scan needs attention', 'image-search-and-replace' ), __( 'No more batches are being sent. Review the message below, then retry.', 'image-search-and-replace' ) ),
                'updating' => array( __( 'Updating scan…', 'image-search-and-replace' ), __( 'Waiting for the server. Please keep this page open.', 'image-search-and-replace' ) ),
                'queued' => array( __( 'Managed by project scan', 'image-search-and-replace' ), __( 'Use the project scan controls above.', 'image-search-and-replace' ) ),
            ),
        ) );
    }

    private static function existing_assets( $has_images ) {
        $deps = array( 'isc-admin' );
        if ( $has_images && current_user_can( 'upload_files' ) ) {
            wp_enqueue_media();
            $deps[] = 'media-views';
        }
        wp_enqueue_script( 'isc-existing-media', plugins_url( 'assets/existing-media.js', self::$plugin ), $deps, ISC_VERSION, true );
        wp_localize_script( 'isc-existing-media', 'iscExisting', array( 'url' => admin_url( 'admin-ajax.php' ), 'nonce' => wp_create_nonce( 'isc_existing_media' ) ) );
    }

    private static function field( $input, $key, $default = '' ) {
        return isset( $input[ $key ] ) && is_string( $input[ $key ] ) ? wp_unslash( $input[ $key ] ) : $default;
    }

    public static function existing_media() {
        if ( 'POST' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) || ! current_user_can( 'manage_options' ) || ! wp_verify_nonce( self::field( $_POST, 'nonce' ), 'isc_existing_media' ) ) { wp_send_json_error( array( 'message' => 'This request is not authorized. Reload the page.' ), 403 ); }
        foreach ( $_POST as $value ) { if ( ! is_string( $value ) ) { wp_send_json_error( array( 'message' => 'Invalid request fields.' ), 400 ); } }
        $op = self::field( $_POST, 'op' ); $source = self::positive_id( self::field( $_POST, 'source' ) );
        if ( ! $source || ! in_array( $op, array( 'preview', 'execute', 'retry' ), true ) ) { wp_send_json_error( array( 'message' => 'Invalid replacement request.' ), 400 ); }
        try {
            if ( 'preview' === $op ) {
                $target = self::positive_id( self::field( $_POST, 'target' ) ); $delete = self::field( $_POST, 'delete' );
                if ( ! $target || ! in_array( $delete, array( '0','1' ), true ) ) { throw new \RuntimeException( 'Invalid target or deletion choice.' ); }
                $result = Replacer::preview_existing( $source, $target, '1' === $delete );
            } else {
                $uuid = self::field( $_POST, 'uuid' ); $receipt = Tracking::media_receipt( $uuid, null, false );
                if ( ! $receipt || $receipt['source'] !== $source ) { throw new \RuntimeException( 'This review belongs to a different image.' ); }
                $result = Replacer::replace_existing( $uuid, 'retry' === $op );
            }
            if ( is_wp_error( $result ) ) { wp_send_json_error( array( 'message' => $result->get_error_message() ), 400 ); }
            wp_send_json_success( $result );
        } catch ( \Throwable $error ) { wp_send_json_error( array( 'message' => $error instanceof \RuntimeException ? $error->getMessage() : 'Unable to complete the media request.' ), 400 ); }
    }

    private static function existing_form( $id, $preview ) {
        ?>
        <form class="isc-existing-form" id="isc-existing-<?php echo esc_attr( $id ); ?>" role="tabpanel" aria-labelledby="isc-tab-existing-<?php echo esc_attr( $id ); ?>" data-source="<?php echo esc_attr( $id ); ?>" hidden>
            <div class="isc-replace-layout"><div class="isc-replace-settings">
                <h4>Choose an image from the Media Library</h4>
                <p class="description">Reuse one existing image across multiple old images. The selected media and its files stay unchanged.</p>
                <p><button type="button" class="button isc-choose-media" <?php disabled( ! current_user_can( 'upload_files' ) ); ?>>Choose from Media Library</button></p>
                <p class="description"><?php echo current_user_can( 'upload_files' ) ? 'Open the WordPress Media Library to search by filename or title and select an image.' : 'Your account needs Media Library access to choose an existing image.'; ?></p>
                <p class="isc-picker-status" role="status" aria-live="polite"></p>
                <label class="isc-delete-choice"><input type="checkbox" name="delete_original" disabled> Delete original media and its files after replacement</label>
                <p class="description">Permanent deletion, including registered thumbnails. Optimizer and CDN copies are not included. Leave unchecked to keep the original in the Media Library.</p>
            </div><div class="isc-replace-preview">
                <div class="isc-comparison"><div><span>Original image</span><div class="isc-preview-frame"><img src="<?php echo esc_url( $preview ); ?>" alt="Original image"></div></div><div><span>Existing image</span><div class="isc-preview-frame"><img class="isc-existing-preview" alt="Selected existing image" hidden></div><p class="isc-existing-name">No image selected</p></div></div>
                <p class="description">References will point to the selected media ID and URLs. Matching thumbnail sizes are reused; missing sizes use the selected full image. Images are not cropped or resized.</p>
                <p class="description">Covers recognized WordPress and Elementor image references in this site's standard tables. Custom tables, external sites, generated CSS and unclassified plugin IDs are outside this coverage.</p>
            </div></div>
            <div class="isc-existing-review" hidden></div><p class="isc-existing-status" role="status" aria-live="polite"></p>
            <div class="isc-form-actions"><button type="submit" class="button button-primary isc-review-existing" disabled>Review replacement</button><button type="button" class="button button-primary isc-confirm-existing" hidden>Replace references</button><button type="button" class="button isc-retry-cleanup" hidden>Retry original cleanup</button><button type="button" class="button isc-existing-cancel">Cancel</button><a class="button isc-reload-existing" href="<?php echo esc_url( remove_query_arg( 'isc_notice' ) ); ?>" hidden>Refresh results</a></div>
        </form>
        <?php
    }

    public static function positive_id( $value ) {
        if ( ! is_string( $value ) || ! preg_match( '/^[1-9][0-9]*$/D', $value ) || strlen( $value ) > strlen( (string) PHP_INT_MAX ) || ( strlen( $value ) === strlen( (string) PHP_INT_MAX ) && strcmp( $value, (string) PHP_INT_MAX ) > 0 ) ) { return 0; }
        return (int) $value;
    }

    public static function admit( $input ) {
        if ( ! current_user_can( 'manage_options' ) || ! current_user_can( 'upload_files' ) ) { return new \WP_Error( 'isc_access', 'You do not have permission to replace images.' ); }
        $id = self::positive_id( self::field( $input, 'isc_id' ) );
        if ( ! $id || ! current_user_can( 'edit_post', $id ) || 'attachment' !== get_post_type( $id ) ) { return new \WP_Error( 'isc_id', 'Invalid image ID or insufficient edit permissions.' ); }
        if ( ! wp_verify_nonce( self::field( $input, '_wpnonce' ), 'isc_replace_' . $id ) ) { return new \WP_Error( 'isc_nonce', 'This page has expired. Search again before updating.' ); }
        $token = self::field( $input, 'isc_token' );
        if ( ! preg_match( '/^[a-f0-9]{64}$/D', $token ) ) { return new \WP_Error( 'isc_token', 'Invalid image verification data. Search again.' ); }
        $mode = self::field( $input, 'isc_mode', 'file' );
        if ( ( isset( $input['isc_mode'] ) && ! is_string( $input['isc_mode'] ) ) || ! in_array( $mode, array( 'file', 'rename' ), true ) ) { return new \WP_Error( 'isc_mode', 'Invalid replacement mode.' ); }
        if ( isset( $input['isc_filename'] ) && ! is_string( $input['isc_filename'] ) ) { return new \WP_Error( 'isc_filename', 'Invalid new filename.' ); }
        if ( array_key_exists( 'isc_crop', $input ) && '1' !== $input['isc_crop'] ) { return new \WP_Error( 'isc_crop', 'Invalid cropping option.' ); }
        $group_token = self::field( $input, 'isc_group_token' );
        if ( isset( $input['isc_group_token'] ) && ( ! is_string( $input['isc_group_token'] ) || ( '' !== $group_token && ! preg_match( '/^[a-f0-9]{64}$/D', $group_token ) ) ) ) { return new \WP_Error( 'isc_group_token', 'Invalid shared image review. Reload the page.' ); }
        return array( $id, $token, $mode, self::field( $input, 'isc_filename' ), $group_token, isset( $input['isc_crop'] ) );
    }

    public static function submit() {
        if ( 'POST' !== ( isset( $_SERVER['REQUEST_METHOD'] ) ? $_SERVER['REQUEST_METHOD'] : '' ) ) { wp_die( 'Updates require a POST request.', '', array( 'response' => 405 ) ); }
        $admitted = self::admit( $_POST );
        if ( is_wp_error( $admitted ) ) { wp_die( esc_html( $admitted->get_error_message() ), '', array( 'response' => 403 ) ); }
        list( $id, $token, $mode, $filename, $group_token, $crop ) = $admitted;
        $before = Library::identity( $id );
        $task_id = self::positive_id( self::field( $_POST, 'isc_task' ) );
        $task = $task_id ? Tracking::task( $task_id ) : null;
        $upload = isset( $_FILES['isc_file'] ) ? $_FILES['isc_file'] : null;
        $valid = is_array( $upload ) && isset( $upload['error'], $upload['tmp_name'], $upload['name'] ) && is_int( $upload['error'] ) && UPLOAD_ERR_OK === $upload['error'] && is_string( $upload['tmp_name'] ) && is_string( $upload['name'] ) && is_uploaded_file( $upload['tmp_name'] );
        if ( ! $valid ) {
            $result = new \WP_Error( 'isc_upload', 'The upload failed or exceeded the server limit. Select the image again.' );
        } else {
            $checked = wp_check_filetype_and_ext( $upload['tmp_name'], $upload['name'], array( 'jpg|jpeg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp' ) );
            $result = empty( $checked['ext'] ) || empty( $checked['type'] ) ? new \WP_Error( 'isc_type', 'The file extension does not match the actual image format.' ) : Replacer::replace( $id, $upload['tmp_name'], $token, $upload['name'], $mode, $filename, $group_token, $crop );
        }
        $q = sanitize_text_field( self::field( $_POST, 'isc_q' ) );
        $state = self::field( $_POST, 'isc_state', 'all' );
        $page = max( 1, self::positive_id( self::field( $_POST, 'isc_page', '1' ) ) );
        $notice = array( 'ok' => ! is_wp_error( $result ), 'message' => '' );
        if ( is_wp_error( $result ) ) { $notice['message'] = $result->get_error_message(); }
        elseif ( is_array( $result ) ) {
            if ( 'file' === $mode ) {
                $notice['message'] = sprintf( 'Image #%1$d and its shared image family updated. Replaced %2$d files. Original URLs, media titles and attachment IDs are unchanged. Clear your site and CDN caches.', $id, $result['files'] ) . $result['warning'];
            } else {
                $notice['message'] = sprintf( 'Image #%1$d updated to "%2$s". Replaced %3$d files and updated %4$d reference fields. The attachment ID is unchanged; the media title and URL were updated. Clear your site and CDN caches.', $id, $result['filename'], $result['files'], $result['references'] ) . $result['warning'];
                if ( count( $result['attachments'] ) > 1 ) { $notice['message'] .= ' Shared attachments updated together: #' . implode( ', #', $result['attachments'] ) . '. All attachment IDs were retained.'; }
                $notice['url'] = $result['url'];
                $notice['back'] = add_query_arg( array( 'page' => 'image-search-and-replace', 'isc_q' => $q, 'isc_state' => $state, 'isc_page' => $page ), admin_url( 'tools.php' ) );
                if ( ! $task ) { $q = $result['filename']; $state = 'all'; $page = 1; }
            }
        } else { $notice['message'] = sprintf( 'Image #%1$d updated. Replaced %2$d image files. The original URL and attachment ID are unchanged. Clear your site, CDN and browser caches if the old image still appears.', $id, $result ); }
        if ( ! is_wp_error( $result ) ) {
            $affected = is_array( $result ) ? $result['attachments'] : array( $id );
            $tracking_result = $result;
            if ( is_array( $tracking_result ) ) { unset( $tracking_result['before'] ); }
            foreach ( $affected as $affected_id ) {
                $tracked = Tracking::replaced( $affected_id, is_array( $result ) ? $result['before'][ $affected_id ] : $before, $tracking_result );
                if ( is_wp_error( $tracked ) ) { $notice['message'] .= ' Image #' . $affected_id . ' was replaced, but tracking was not saved. Search again to recover its latest status. ' . $tracked->get_error_message(); }
            }
        }
        if ( $task ) { $q = $task['keyword']; $notice['back'] = Track_Admin::url( $task_id ); }
        $key = wp_generate_password( 20, false, false );
        set_transient( 'isc_notice_' . get_current_user_id() . '_' . $key, $notice, 120 );
        $url = add_query_arg( array( 'page' => 'image-search-and-replace', 'isc_task' => $task ? $task_id : false, 'isc_q' => $q, 'isc_state' => $state, 'isc_page' => $page, 'isc_notice' => $key ), admin_url( 'tools.php' ) );
        wp_safe_redirect( $url );
        exit;
    }

    public static function page() {
        if ( ! current_user_can( 'manage_options' ) ) { return; }
        try { self::render(); }
        catch ( \Throwable $error ) { echo '<div class="notice notice-error"><p>Saved search data could not be loaded. Reload or check database availability. Your saved records have not been cleared.</p></div>'; }
    }

    private static function render() {
        $q = sanitize_text_field( self::field( $_GET, 'isc_q' ) );
        $task_id = self::positive_id( self::field( $_GET, 'isc_task' ) );
        $task = $task_id ? Tracking::task( $task_id ) : null;
        if ( $task ) { $q = $task['keyword']; }
        $state = self::field( $_GET, 'isc_state', 'all' );
        $state = in_array( $state, $task ? array( 'all', 'pending', 'done', 'checked', 'review' ) : array( 'all', 'pending', 'done' ), true ) ? $state : 'all';
        $has_search = '' !== Library::term( $q );
        $results = $task ? Tracking::results( $task_id, self::positive_id( self::field( $_GET, 'isc_page', '1' ) ), $state ) : ( $has_search ? Library::search( $q, self::positive_id( self::field( $_GET, 'isc_page', '1' ) ), $state ) : null );
        self::existing_assets( ! empty( $results['ids'] ) );
        $notice_key = self::field( $_GET, 'isc_notice' );
        $notice = preg_match( '/^[a-zA-Z0-9]{20}$/D', $notice_key ) ? get_transient( 'isc_notice_' . get_current_user_id() . '_' . $notice_key ) : false;
        ?>
        <div class="wrap isc-admin">
            <h1>Image Search and Replace</h1>
            <p class="isc-intro">Find images to replace, then upload a new image or reuse existing media. Search for <strong>Pngtree</strong> or paste an image URL.</p>
            <?php if ( is_array( $notice ) ) : ?>
                <div class="notice <?php echo $notice['ok'] ? 'notice-success' : 'notice-error'; ?>"><p><?php echo esc_html( $notice['message'] ); ?></p><?php if ( ! empty( $notice['url'] ) ) : ?><p><a class="isc-result-link" href="<?php echo esc_url( $notice['url'] ); ?>" target="_blank" rel="noopener">View updated image</a> · <a href="<?php echo esc_url( $notice['back'] ); ?>">Back to previous search</a></p><?php endif; ?></div>
            <?php endif; ?>
            <?php $latest = get_option( 'isc_media_latest_' . get_current_user_id(), '' ); $pending = preg_match( '/^[a-f0-9-]{36}$/D', $latest ) ? Tracking::media_receipt( $latest, null, false ) : null; if ( $pending && in_array( $pending['phase'], array( 'references_replaced','cleanup_incomplete' ), true ) ) : ?><div class="notice notice-warning"><p>References were replaced. Original media cleanup needs attention.</p><?php Track_Admin::existing_status( array( 'last_transaction' => $latest ) ); ?></div><?php endif; ?>
            <?php if ( $task_id && ! $task ) : ?><div class="notice notice-warning"><p>This saved search was removed or is unavailable.</p></div><?php endif; ?>
            <?php if ( ! Tracking::ready() ) : ?><div class="notice notice-error"><p>Saved searches could not be initialized. Reload or check database permissions. Existing images are unchanged.</p></div><?php endif; ?>
            <form method="post" class="isc-search" id="isc-main-search" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
                <input type="hidden" name="action" value="isc_search">
                <?php wp_nonce_field( 'isc_tracking' ); ?>
                <input type="hidden" name="page" value="image-search-and-replace">
                <label for="isc-q">Search images</label>
                <div class="isc-search-line">
                    <input type="search" id="isc-q" name="isc_q" value="<?php echo esc_attr( $q ); ?>" placeholder="Pngtree, filename, title, alt text or image URL" required>
                    <label class="screen-reader-text" for="isc-state">Replacement status</label>
                    <select id="isc-state" name="isc_state">
                        <option value="all" <?php selected( $state, 'all' ); ?>>All statuses</option>
                        <option value="pending" <?php selected( $state, 'pending' ); ?>>Not replaced by this plugin</option>
                        <option value="done" <?php selected( $state, 'done' ); ?>>Replaced by this plugin</option>
                    </select>
                    <button class="button button-primary">Search</button>
                    <a class="button" href="<?php echo esc_url( admin_url( 'tools.php?page=image-search-and-replace' ) ); ?>">Reset</a>
                </div>
                <p class="description">Search the Media Library on this site by filename, title, alt text, description or image URL. Each search creates or updates a saved keyword tab. Unregistered files, external images and watermark recognition are not included.</p>
            </form>
            <?php Track_Admin::tabs( $task ? $task_id : 0 ); ?>
            <section class="isc-workspace" aria-label="Image projects and results">
            <?php if ( $task ) { Track_Admin::toolbar( $task, $state, $results['total'] ); } ?>
            <?php if ( ! $has_search ) : ?>
                <p class="isc-search-prompt">Enter a keyword or image URL, then select Search to display image results.</p>
            <?php else : ?>
            <?php if ( ! $task ) : ?><div class="isc-results-head"><h2>Search results <span><?php echo esc_html( number_format_i18n( $results['total'] ) ); ?></span></h2><span>Review and update one image at a time</span></div><?php endif; ?>
            <div class="isc-table-wrap"><table class="widefat isc-table">
                <thead><tr><th scope="col" class="isc-preview">Preview</th><th scope="col">Image file</th><th scope="col" class="isc-state">Replacement status</th><th scope="col" class="isc-actions">Actions</th></tr></thead>
                <?php foreach ( $results['ids'] as $id ) :
                    $id = (int) $id;
                    $item = $task ? ( $results['items'][ $id ] ?? null ) : null;
                    $post = get_post( $id );
                    if ( ! $post || 'attachment' !== $post->post_type || 'trash' === $post->post_status ) {
                        ?><tbody class="isc-result" data-isc-id="<?php echo esc_attr( $id ); ?>"><tr><td colspan="3"><strong><?php echo esc_html( $item['original_name'] ?? 'Missing image' ); ?></strong><p>Image #<?php echo esc_html( $id ); ?> is no longer available in the Media Library. Saved history and page references are retained.</p><?php Track_Admin::existing_status( $item ); ?></td><td><?php Track_Admin::actions( $task_id, $id, $item, new \WP_Error( 'missing' ) ); ?></td></tr><?php Track_Admin::usage_panel( $task_id, $id ); ?></tbody><?php
                        continue;
                    }
                    $url = wp_get_attachment_url( $id );
                    $file = get_post_meta( $id, '_wp_attached_file', true );
                    $record = get_post_meta( $id, '_isc_last_replaced', true );
                    $meta = wp_get_attachment_metadata( $id );
                    $snapshot = Replacer::snapshot( $id );
                    $can_upload = current_user_can( 'upload_files' );
                    $can_replace = ! is_wp_error( $snapshot ) && current_user_can( 'edit_post', $id );
                    $rename_review = $can_replace ? Replacer::rename_review( $id, $snapshot ) : null;
                    $thumb = wp_get_attachment_image_url( $id, 'thumbnail' );
                    $preview = $thumb ? $thumb : $url;
                    if ( is_array( $record ) && isset( $record['transaction'] ) ) { $preview = add_query_arg( 'isc_v', $record['transaction'], $preview ); }
                    $full_preview = is_array( $record ) && isset( $record['transaction'] ) ? add_query_arg( 'isc_v', $record['transaction'], $url ) : $url;
                    ?>
                    <tbody class="isc-result" data-isc-id="<?php echo esc_attr( $id ); ?>">
                    <tr class="isc-result-row">
                        <td class="isc-preview"><a href="<?php echo esc_url( $url ); ?>" target="_blank" rel="noopener"><img src="<?php echo esc_url( $preview ); ?>" alt="<?php echo esc_attr( $post->post_title ); ?>" loading="lazy"></a></td>
                        <td class="isc-file"><strong><?php echo esc_html( basename( $file ) ); ?></strong><div><?php echo esc_html( $post->post_title ); ?></div>
                            <p class="description">#<?php echo esc_html( $id ); ?> · <?php echo esc_html( is_array( $meta ) && isset( $meta['width'], $meta['height'] ) ? $meta['width'] . ' × ' . $meta['height'] . ' px' : 'Unknown dimensions' ); ?> · <?php echo esc_html( get_post_mime_type( $id ) ); ?></p>
                            <input class="isc-url" type="text" readonly value="<?php echo esc_url( $url ); ?>" aria-label="<?php echo esc_attr( 'Image #' . $id . ' URL' ); ?>">
                            <?php if ( $item && $item['original_name'] !== basename( $file ) ) : ?><p class="description isc-original-name">Originally: <?php echo esc_html( $item['original_name'] ); ?></p><?php endif; ?>
                            <?php if ( is_wp_error( $snapshot ) ) : ?><p class="isc-error"><?php echo esc_html( $snapshot->get_error_message() ); ?></p><?php endif; ?>
                        </td>
                        <td class="isc-state"><?php if ( is_array( $record ) && isset( $record['time'] ) ) : ?><span class="isc-badge">Replaced</span><p><?php echo esc_html( wp_date( 'Y-m-d H:i', $record['time'] ) ); ?></p><?php else : ?><span class="isc-pending">Not replaced</span><?php endif; ?><?php Track_Admin::existing_status( $item, is_array( $record ) ? $record : array() ); if ( $task ) { Track_Admin::row_status( $item, $snapshot ); } ?></td>
                        <td class="isc-actions">
                            <div class="isc-row-actions">
                            <?php if ( $can_replace ) : ?>
                            <button type="button" class="button button-primary isc-update" aria-expanded="false" aria-controls="isc-panel-<?php echo esc_attr( $id ); ?>">Update</button>
                            <?php else : ?><button class="button" disabled>Unavailable</button><?php endif; ?>
                            <?php Track_Admin::actions( $task ? $task_id : 0, $id, $item, $snapshot ); ?>
                            </div>
                            <div class="isc-file-tools"><a class="isc-text-action" href="<?php echo esc_url( $url ); ?>" download>Download</a><button type="button" class="isc-text-action isc-copy">Copy URL</button><span class="isc-copy-status screen-reader-text" role="status"></span></div>
                        </td>
                    </tr>
                    <?php if ( $can_replace ) : ?>
                    <tr class="isc-editor-row" id="isc-panel-<?php echo esc_attr( $id ); ?>" hidden>
                        <td colspan="4">
                            <div class="isc-replacement-editor">
                                <div class="isc-editor-heading"><h3 id="isc-heading-<?php echo esc_attr( $id ); ?>">Replace image #<?php echo esc_html( $id ); ?></h3><p class="isc-target-name"><?php echo esc_html( basename( $file ) ); ?></p></div>
                                <div class="isc-source-tabs" role="tablist" aria-label="Replacement source">
                                    <button type="button" role="tab" id="isc-tab-upload-<?php echo esc_attr( $id ); ?>" aria-controls="isc-upload-<?php echo esc_attr( $id ); ?>" aria-selected="true" data-source-tab="upload" <?php disabled( ! $can_upload ); ?>>Upload new image</button>
                                    <button type="button" role="tab" id="isc-tab-existing-<?php echo esc_attr( $id ); ?>" aria-controls="isc-existing-<?php echo esc_attr( $id ); ?>" aria-selected="false" tabindex="-1" data-source-tab="existing">Use existing media</button>
                                </div>
                                <form method="post" enctype="multipart/form-data" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="isc-replace-form" id="isc-upload-<?php echo esc_attr( $id ); ?>" role="tabpanel" aria-labelledby="isc-tab-upload-<?php echo esc_attr( $id ); ?>">
                                    <input type="hidden" name="action" value="isc_replace">
                                    <input type="hidden" name="isc_id" value="<?php echo esc_attr( $id ); ?>">
                                    <input type="hidden" name="isc_token" value="<?php echo esc_attr( $snapshot['token'] ); ?>">
                                    <input type="hidden" name="isc_group_token" value="<?php echo esc_attr( is_array( $rename_review ) ? $rename_review['token'] : '' ); ?>">
                                    <input type="hidden" name="isc_q" value="<?php echo esc_attr( $q ); ?>">
                                    <input type="hidden" name="isc_task" value="<?php echo esc_attr( $task ? $task_id : 0 ); ?>">
                                    <input type="hidden" name="isc_state" value="<?php echo esc_attr( $state ); ?>">
                                    <input type="hidden" name="isc_page" value="<?php echo esc_attr( $results['page'] ); ?>">
                                    <?php wp_nonce_field( 'isc_replace_' . $id ); ?>
                                    <div class="isc-replace-layout"><div class="isc-replace-settings">
                                    <label for="isc-file-<?php echo esc_attr( $id ); ?>">Choose a replacement file</label>
                                    <div class="isc-upload-control"><label class="button isc-file-picker" for="isc-file-<?php echo esc_attr( $id ); ?>">Choose file<input class="isc-native-file" type="file" id="isc-file-<?php echo esc_attr( $id ); ?>" name="isc_file" accept="image/jpeg,image/png,image/webp" required></label><span class="isc-selected-name" aria-live="polite">No file selected</span></div>
                                    <fieldset class="isc-modes"><legend>Replacement mode</legend>
                                        <label><input type="radio" name="isc_mode" value="file" checked> Replace file only</label><p class="description">Keep the original filename, format, media title and URL.</p>
                                        <label><input type="radio" name="isc_mode" value="rename" data-rename-unavailable="<?php echo is_wp_error( $rename_review ) ? '1' : '0'; ?>" <?php disabled( is_wp_error( $rename_review ) ); ?>> Replace file, name and references</label><p class="description">Use a new filename and the uploaded format. Update the media title and image/thumbnail references in the site database. Keep the attachment ID.</p>
                                        <?php if ( is_wp_error( $rename_review ) ) : ?><p class="isc-error"><?php echo esc_html( $rename_review->get_error_message() ); ?></p><?php elseif ( count( $rename_review['members'] ) > 1 ) : ?><p class="isc-shared-images">This image family includes attachments <?php echo esc_html( '#' . implode( ', #', array_keys( $rename_review['members'] ) ) ); ?>. Rename mode updates all of them and all related original/thumbnail references together, keeps every attachment ID, and removes the old files. Without cropping, file-only mode updates the same family while keeping names and URLs. With cropping selected, file-only mode updates only this attachment's registered files.</p><?php endif; ?>
                                    </fieldset>
                                    <p><label><input type="checkbox" name="isc_crop" value="1"> Crop to the original dimensions</label></p><p class="description">Leave unchecked to keep the uploaded image's dimensions and full content. Thumbnails keep the same proportions without upscaling. Check to center-crop or scale each file to its previous dimensions. Page layout and image display settings are unchanged.</p>
                                    <div class="isc-rename-options" hidden><label for="isc-name-<?php echo esc_attr( $id ); ?>">New filename (without extension)</label><input type="text" name="isc_filename" id="isc-name-<?php echo esc_attr( $id ); ?>" aria-describedby="isc-extension-<?php echo esc_attr( $id ); ?>" maxlength="180" placeholder="Enter a name; the extension is automatic" disabled><p class="description isc-extension-hint" id="isc-extension-<?php echo esc_attr( $id ); ?>" aria-live="polite">The extension will be added from the uploaded file.</p><p class="description">Enter the name only, or leave it blank to use the uploaded filename. A number is added if the filename is taken. The media title uses the new filename without its extension. Alt text and description are kept. Updates include posts, settings and Elementor data, excluding external sites, custom tables and CSS files on disk.</p></div>
                                    </div><div class="isc-replace-preview">
                                    <div class="isc-comparison"><div><span>Current image</span><div class="isc-preview-frame"><img src="<?php echo esc_url( $full_preview ); ?>" alt="Current image"></div><p class="isc-image-dimensions isc-current-dimensions"><?php echo esc_html( $meta['width'] . ' × ' . $meta['height'] . ' px' ); ?></p></div><div><span>Uploaded image</span><div class="isc-preview-frame"><img class="isc-new-preview" data-width="<?php echo esc_attr( $meta['width'] ); ?>" data-height="<?php echo esc_attr( $meta['height'] ); ?>" hidden alt="Uploaded image, shown without cropping"><span class="isc-preview-empty">No file selected</span></div><p class="isc-image-dimensions isc-new-dimensions"></p><p class="isc-file-status" role="status">No file selected</p></div></div>
                                    <p class="isc-ratio-status" role="status" hidden></p>
                                    <p>Both modes preserve the uploaded image unless cropping is selected.<?php if ( is_array( $rename_review ) ) : ?> The reviewed image family contains <?php echo esc_html( count( $rename_review['files'] ) ); ?> files. Rename mode removes the old files after the new images and references are updated.<?php endif; ?></p>
                                    <p class="description">JPEG, PNG or static WebP. Limit: <?php echo esc_html( size_format( min( Replacer::MAX_BYTES, wp_max_upload_size() ) ) ); ?> / 24 megapixels. This overwrites the images; download the original first if you need a copy.</p>
                                    </div></div>
                                    <div class="isc-form-actions"><button class="button button-primary isc-submit" type="submit">Upload and replace</button> <button type="button" class="button isc-cancel">Cancel</button></div>
                                </form>
                                <?php self::existing_form( $id, $full_preview ); ?>
                            </div>
                        </td>
                    </tr>
                    <?php endif; ?>
                    <?php Track_Admin::usage_panel( $task ? $task_id : 0, $id ); ?>
                    </tbody>
                <?php endforeach; ?>
                <?php if ( ! $results['ids'] ) : ?><tbody><tr><td colspan="4" class="isc-empty">No matching Media Library images found. Try a shorter keyword, such as Pngtree. Files stored only on the server must be registered in the Media Library first.</td></tr></tbody><?php endif; ?>
            </table></div>
            <nav class="isc-pagination" aria-label="Search result pages">
                <?php if ( $results['page'] > 1 ) : ?><a class="button" href="<?php echo esc_url( add_query_arg( array( 'isc_page' => $results['page'] - 1, 'isc_notice' => false ) ) ); ?>">Previous</a><?php endif; ?>
                <span>Page <?php echo esc_html( $results['page'] . ' / ' . $results['pages'] ); ?></span>
                <?php if ( $results['page'] < $results['pages'] ) : ?><a class="button" href="<?php echo esc_url( add_query_arg( array( 'isc_page' => $results['page'] + 1, 'isc_notice' => false ) ) ); ?>">Next</a><?php endif; ?>
            </nav>
            <p class="isc-footnote">Replace file only keeps the original filename. Rename mode can remove Pngtree from filenames and update site references. Use Not replaced by this plugin to find remaining images. Regenerate copies created by other plugins and clear CDN caches separately.</p>
            <?php endif; ?>
            <?php if ( $task ) { Track_Admin::history( $task_id ); } ?>
            </section>
        </div>
        <?php
    }
}
