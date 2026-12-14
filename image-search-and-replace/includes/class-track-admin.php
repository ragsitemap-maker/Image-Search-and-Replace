<?php
namespace ISC;
defined( 'ABSPATH' ) || exit;

/** Admission and presentation for saved searches; image mutation remains owned by Admin/Replacer. */
final class Track_Admin {
    public static function boot() {
        add_action( 'admin_init', array( 'ISC\\Tracking', 'initialize' ) );
        add_action( 'admin_post_isc_search', array( __CLASS__, 'search' ) );
        add_action( 'admin_post_isc_remove_search', array( __CLASS__, 'remove' ) );
        add_action( 'wp_ajax_isc_tracking', array( __CLASS__, 'ajax' ) );
    }
    private static function field( $input, $key, $default = '' ) { return isset( $input[ $key ] ) && is_string( $input[ $key ] ) ? wp_unslash( $input[ $key ] ) : $default; }
    public static function url( $task = 0, $extra = array() ) {
        return add_query_arg( array_merge( array( 'page' => 'image-search-and-replace', 'isc_task' => $task ?: false ), $extra ), admin_url( 'tools.php' ) );
    }
    public static function admit( $input, $method ) {
        if ( 'POST' !== $method ) { return new \WP_Error( 'isc_method', 'Tracking requires a POST request.' ); }
        if ( ! current_user_can( 'manage_options' ) ) { return new \WP_Error( 'isc_access', 'You do not have permission to manage saved searches.' ); }
        foreach ( $input as $value ) { if ( ! is_string( $value ) ) { return new \WP_Error( 'isc_shape', 'Invalid tracking request.' ); } }
        if ( ! wp_verify_nonce( self::field( $input, '_wpnonce' ), 'isc_tracking' ) ) { return new \WP_Error( 'isc_nonce', 'This page has expired. Reload before continuing.' ); }
        return true;
    }
    private static function guard() {
        $allowed = self::admit( $_POST, $_SERVER['REQUEST_METHOD'] ?? '' );
        if ( is_wp_error( $allowed ) ) { wp_die( esc_html( $allowed->get_error_message() ), '', array( 'response' => 'isc_method' === $allowed->get_error_code() ? 405 : 403 ) ); }
    }
    public static function search() {
        self::guard();
        $task = Tracking::start( self::field( $_POST, 'isc_q' ) );
        if ( is_wp_error( $task ) ) { wp_die( esc_html( $task->get_error_message() ), '', array( 'response' => 400 ) ); }
        // Populate a bounded first batch so the normal post/redirect/get flow has useful results.
        $step = Tracking::search_step( (int) $task['id'], $task['job']['id'], 0 );
        $extra = array( 'isc_q' => $task['keyword'], 'isc_state' => self::field( $_POST, 'isc_state', 'all' ), 'isc_run' => $task['job']['id'] );
        $image = Admin::positive_id( self::field( $_POST, 'isc_image' ) );
        if ( $image ) { Tracking::include_image( (int) $task['id'], $image ); }
        if ( is_wp_error( $step ) ) { unset( $extra['isc_run'] ); }
        wp_safe_redirect( self::url( $task['id'], $extra ) ); exit;
    }
    public static function remove() {
        self::guard();
        $id = Admin::positive_id( self::field( $_POST, 'isc_task' ) );
        $result = $id ? Tracking::remove( $id ) : new \WP_Error( 'isc_id', 'Invalid saved search.' );
        if ( is_wp_error( $result ) ) { wp_die( esc_html( $result->get_error_message() ), '', array( 'response' => 400 ) ); }
        wp_safe_redirect( self::url() ); exit;
    }
    public static function dispatch( $input, $method ) {
        $allowed = self::admit( $input, $method ); if ( is_wp_error( $allowed ) ) { return $allowed; }
        $op = self::field( $input, 'op' ); $task = Admin::positive_id( self::field( $input, 'task' ) ); $id = Admin::positive_id( self::field( $input, 'image' ) );
        $project = in_array( $op, array( 'search_step', 'queue_get', 'queue_start', 'queue_pause', 'queue_resume', 'queue_cancel', 'queue_step' ), true );
        if ( ! $task || ! in_array( $op, array( 'search_step', 'usage_get', 'usage_start', 'usage_step', 'check', 'uncheck', 'queue_get', 'queue_start', 'queue_pause', 'queue_resume', 'queue_cancel', 'queue_step' ), true ) || ( ! $project && ! $id ) ) { return new \WP_Error( 'isc_id', 'Invalid tracking operation or ID.' ); }
        try {
            if ( ! Tracking::task( $task ) || ( ! $project && ! Tracking::item( $task, $id ) ) ) { return new \WP_Error( 'isc_removed', 'This saved search or image was removed. Reload the page.' ); }
            if ( 0 === strpos( $op, 'queue_' ) ) {
                if ( 'queue_get' !== $op ) {
                    $token = self::field( $input, 'job' );
                    if ( ! preg_match( '/^[a-f0-9]{32}$/D', $token ) && ! ( 'queue_start' === $op && '' === $token ) ) { return new \WP_Error( 'isc_queue', 'Invalid project scan token.' ); }
                    $runner = self::field( $input, 'runner' );
                    if ( '' !== $runner && ! preg_match( '/^[a-f0-9]{32}$/D', $runner ) ) { return new \WP_Error( 'isc_queue', 'Invalid scan session.' ); }
                    if ( 'queue_step' === $op ) {
                        $cursor = self::field( $input, 'step' );
                        if ( ! $runner || ! preg_match( '/^(0|[1-9][0-9]{0,17})$/D', $cursor ) || (float) $cursor > PHP_INT_MAX ) { return new \WP_Error( 'isc_cursor', 'Invalid scan cursor or session.' ); }
                        $queue = Tracking::queue_step( $task, $token, (int) $cursor, $runner );
                    } else { $queue = Tracking::queue_control( $task, substr( $op, 6 ), $token, $runner ); }
                    if ( is_wp_error( $queue ) ) { return $queue; }
                }
                return Tracking::queue_status( $task );
            }
            if ( in_array( $op, array( 'search_step', 'usage_step' ), true ) ) {
                $token = self::field( $input, 'job' ); $cursor = self::field( $input, 'step' );
                if ( ! preg_match( '/^[a-f0-9]{32}$/D', $token ) || ! preg_match( '/^(0|[1-9][0-9]{0,17})$/D', $cursor ) || (float) $cursor > PHP_INT_MAX ) { return new \WP_Error( 'isc_cursor', 'Invalid scan cursor.' ); }
                $job = 'search_step' === $op ? Tracking::search_step( $task, $token, (int) $cursor ) : Tracking::usage_step( $task, $id, $token, (int) $cursor );
                return is_wp_error( $job ) ? $job : array( 'job' => $job );
            }
            if ( 'usage_start' === $op ) { $job = Tracking::start_usage( $task, $id ); return is_wp_error( $job ) ? $job : array( 'job' => $job ); }
            if ( 'check' === $op || 'uncheck' === $op ) {
                $result = Tracking::set_checked( $task, $id, self::field( $input, 'token' ), 'check' === $op );
                return is_wp_error( $result ) ? $result : array( 'ok' => true );
            }
            $page = max( 1, Admin::positive_id( self::field( $input, 'result_page', '1' ) ) );
            $item = Tracking::item( $task, $id ); $rows = Tracking::usage_rows( $task, $id, $page );
            ob_start(); self::media_parent( $id ); self::usage_results( $rows, $item['usage_job'] ); $html = ob_get_clean();
            return array( 'job' => $item['usage_job'], 'html' => $html, 'queued' => Tracking::usage_queued( $task, $id ) );
        } catch ( \Throwable $error ) { return new \WP_Error( 'isc_tracking', 'Tracking data could not be read. Reload and try again.' ); }
    }
    public static function ajax() {
        $result = self::dispatch( $_POST, $_SERVER['REQUEST_METHOD'] ?? '' );
        if ( is_wp_error( $result ) ) { wp_send_json_error( array( 'message' => $result->get_error_message() ), 400 ); }
        wp_send_json_success( $result );
    }
    public static function tabs( $active ) {
        $tasks = Tracking::tasks();
        if ( ! $tasks ) { return; }
        echo '<h2 class="isc-project-heading" id="isc-project-heading">Tracking projects</h2><nav class="isc-tabs" aria-labelledby="isc-project-heading">';
        foreach ( $tasks as $task ) {
            echo '<a class="isc-tab' . ( (int) $task['id'] === (int) $active ? ' is-active' : '' ) . '" href="' . esc_url( self::url( $task['id'] ) ) . '"' . ( (int) $task['id'] === (int) $active ? ' aria-current="page"' : '' ) . '><span class="isc-tab-title"><strong>' . esc_html( $task['keyword'] ) . '</strong><span class="isc-tab-count">' . esc_html( number_format_i18n( $task['total'] ) ) . '<span class="screen-reader-text"> images</span></span></span><span class="isc-tab-progress">' . esc_html( sprintf( '%d replaced · %d saved checks', $task['replaced'], $task['checked'] ) ) . '</span></a>';
        }
        echo '</nav>';
    }
    public static function toolbar( $task, $state, $total ) {
        $job = $task['job']; $run = self::field( $_GET, 'isc_run' );
        $auto = isset( $job['id'] ) && hash_equals( $job['id'], $run );
        $queue = Tracking::queue_status( $task['id'] );
        $rescan = ! empty( $queue['queue']['id'] );
        ?>
        <section class="isc-tracker" data-task="<?php echo esc_attr( $task['id'] ); ?>" data-job="<?php echo esc_attr( wp_json_encode( $job ) ); ?>" data-auto="<?php echo $auto ? '1' : '0'; ?>">
            <div class="isc-project-header">
            <div class="isc-project-title"><h2>Tracking: <?php echo esc_html( $task['keyword'] ); ?></h2><p>Images and progress stay in this project after renaming.</p></div>
            <div class="isc-track-tools isc-project-actions">
                <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>"><input type="hidden" name="action" value="isc_search"><input type="hidden" name="isc_q" value="<?php echo esc_attr( $task['keyword'] ); ?>"><?php wp_nonce_field( 'isc_tracking' ); ?><button class="button">Search again</button></form>
                <button type="button" class="button isc-queue-start <?php echo $rescan ? 'isc-scan-rescan' : 'isc-scan-start'; ?>" aria-describedby="isc-queue-help"><?php echo $rescan ? 'Rescan usage' : 'Scan usage'; ?></button>
                <?php if ( ( $job['status'] ?? '' ) === 'running' ) : ?><button type="button" class="button isc-search-resume">Resume search</button><button type="button" class="button isc-search-pause" hidden>Pause</button><?php endif; ?>
                <form method="post" class="isc-remove-search" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>"><input type="hidden" name="action" value="isc_remove_search"><input type="hidden" name="isc_task" value="<?php echo esc_attr( $task['id'] ); ?>"><?php wp_nonce_field( 'isc_tracking' ); ?><button class="button isc-remove">Remove saved search</button></form>
            </div>
            </div>
            <p class="isc-search-progress" role="status"><?php echo esc_html( 'complete' === ( $job['status'] ?? '' ) ? sprintf( 'Last search: %s · %d matches · %d new images.', wp_date( 'Y-m-d H:i', $job['ended'] ), $job['matched'], $job['added'] ) : 'Search incomplete. Resume to continue; saved results are retained.' ); ?></p>
            <div class="isc-queue isc-scan-summary" data-state="<?php echo esc_attr( wp_json_encode( $queue ) ); ?>">
                <div class="isc-queue-header">
                    <div class="isc-scan-heading"><strong>Image usage · Project scan</strong><p class="isc-scan-status" role="status"><?php esc_html_e( 'Checking scan status…', 'image-search-and-replace' ); ?></p><p class="isc-scan-hint"></p></div>
                    <div class="isc-track-tools"><button type="button" class="button button-primary isc-scan-control isc-scan-pause isc-queue-pause" hidden><span class="isc-scan-icon-pause" aria-hidden="true"></span>Pause scan</button><button type="button" class="button button-primary isc-scan-control isc-scan-resume isc-queue-resume" hidden><span class="isc-scan-icon-resume" aria-hidden="true"></span>Resume scan</button><button type="button" class="button isc-queue-cancel" hidden>Stop scan</button></div>
                </div>
                <p class="isc-queue-progress" role="status">No project scan saved yet.</p><progress class="isc-queue-meter" max="1" value="0" aria-label="Documents scanned" hidden></progress>
                <p class="isc-queue-help" id="isc-queue-help">Scans all saved images in this project, including other pages and filters. Switching tabs, switching windows or minimizing the browser keeps the scan running. Keep this scan page open; closing it or navigating to another page pauses the scan after any in-flight batch. Saved results remain. Reopen this page and select Resume scan to continue.</p>
            </div>
            <details class="isc-project-help"><summary>About tracking</summary><p>Images stay here even when they no longer match the keyword. Replaced and manually checked are separate statuses. Records remain until you remove this saved search.</p></details>
            <div class="isc-results-head isc-project-filterbar"><h3>Images <span><?php echo esc_html( number_format_i18n( $total ) ); ?></span></h3><nav class="isc-track-filters" aria-label="Saved image status"><?php foreach ( array( 'all' => 'All', 'pending' => 'Not replaced', 'done' => 'Replaced', 'review' => 'Needs checking', 'checked' => 'Checked' ) as $key => $label ) : ?><a <?php if ( $state === $key ) { echo 'aria-current="page"'; } ?> href="<?php echo esc_url( self::url( $task['id'], array( 'isc_state' => $key ) ) ); ?>"><?php echo esc_html( $label ); ?></a><?php endforeach; ?></nav></div>
        </section>
        <?php
    }
    public static function existing_status( $item, $record = array() ) {
        $tx = $item['last_transaction'] ?? ( $record['transaction'] ?? '' );
        if ( ! preg_match( '/^[a-f0-9-]{36}$/D', $tx ) ) { return; }
        $receipt = Tracking::media_receipt( $tx, null, false );
        if ( ! $receipt || 'review' === $receipt['phase'] ) { return; }
        $ids = array_keys( $receipt['originals'] ?? array( $receipt['source'] => $receipt['before'] ) );
        $names = '#' . implode( ', #', $ids );
        if ( count( $ids ) > 1 ) { echo '<p>Shared originals: ' . esc_html( $names ) . '</p>'; }
        if ( ! empty( $receipt['result']['remaining_ids'] ) ) { echo '<p>Remaining attachments: ' . esc_html( '#' . implode( ', #', $receipt['result']['remaining_ids'] ) ) . '</p>'; }
        $labels = array( 'retained' => 'Original retained', 'deleted' => 'Original deleted', 'incomplete' => 'Cleanup incomplete', 'pending' => 'Cleanup pending' );
        echo '<p class="isc-existing-outcome">Replaced with existing media <a href="' . esc_url( $receipt['after']['url'] ) . '" target="_blank" rel="noopener">#' . esc_html( $receipt['target'] ) . '</a><br>' . esc_html( $labels[ $receipt['result']['cleanup'] ] ?? 'Check operation' ) . '</p>';
        if ( in_array( $receipt['result']['cleanup'], array( 'pending','incomplete' ), true ) && $receipt['user'] === get_current_user_id() ) {
            echo '<button type="button" class="button isc-saved-cleanup" data-originals="' . esc_attr( $names ) . '" data-source="' . esc_attr( $receipt['source'] ) . '" data-receipt="' . esc_attr( $tx ) . '">Retry original cleanup</button><span class="isc-cleanup-status" role="status"></span>';
        }
    }

    public static function row_status( $item, $snapshot ) {
        $checked = $item && $item['checked_at'];
        $stale = $checked && ( is_wp_error( $snapshot ) || ! hash_equals( $item['checked_token'], $snapshot['token'] ) );
        echo '<p class="isc-check-state' . ( $checked && ! $stale ? ' is-checked' : '' ) . '">' . esc_html( $stale ? 'Changed since last check' : ( $checked ? 'Checked ' . wp_date( 'Y-m-d H:i', $item['checked_at'] ) : 'Needs checking' ) ) . '</p>';
    }
    public static function actions( $task, $id, $item, $snapshot ) {
        if ( ! $task ) { echo '<button type="submit" class="button" form="isc-main-search" name="isc_image" value="' . esc_attr( $id ) . '">Save search to view usage</button>'; return; }
        echo '<button type="button" class="button isc-usage-toggle" aria-controls="isc-usage-' . esc_attr( $id ) . '" aria-expanded="false">View usage</button>';
        if ( ! is_wp_error( $snapshot ) ) {
            $checked = ! empty( $item['checked_at'] ) && hash_equals( $item['checked_token'], $snapshot['token'] );
            echo '<button type="button" class="button isc-check" data-op="' . ( $checked ? 'uncheck' : 'check' ) . '" data-token="' . esc_attr( $snapshot['token'] ) . '">' . ( $checked ? 'Undo check' : 'Mark checked' ) . '</button>';
        }
        echo '<span class="isc-track-status" role="status"></span>';
    }
    public static function usage_panel( $task, $id ) {
        if ( ! $task ) { return; }
        ?>
        <tr class="isc-usage-row" id="isc-usage-<?php echo esc_attr( $id ); ?>" hidden><td colspan="4"><section class="isc-usage-panel" aria-labelledby="isc-usage-title-<?php echo esc_attr( $id ); ?>">
            <h3 id="isc-usage-title-<?php echo esc_attr( $id ); ?>">Image usage for #<?php echo esc_html( $id ); ?></h3>
            <p>Finds content references in published, draft, pending, scheduled and private posts, pages, public content types and explicit embedded templates you can access. Media Library associations and template sources are labeled separately. Dynamic conditions, external CSS, JavaScript and CDN output need manual checking.</p>
            <div class="isc-usage-scan isc-scan-summary">
                <div class="isc-scan-heading"><p class="isc-scan-status" role="status"><?php esc_html_e( 'Checking scan status…', 'image-search-and-replace' ); ?></p><p class="isc-scan-hint"></p></div>
                <div class="isc-track-tools"><button type="button" class="button button-primary isc-scan-control isc-scan-pause isc-usage-pause" hidden><span class="isc-scan-icon-pause" aria-hidden="true"></span>Pause scan</button><button type="button" class="button button-primary isc-scan-control isc-scan-resume isc-usage-resume" hidden><span class="isc-scan-icon-resume" aria-hidden="true"></span>Resume scan</button><button type="button" class="button isc-usage-start isc-scan-rescan">Rescan usage</button><button type="button" class="button isc-usage-close">Close</button></div>
            </div>
            <p class="isc-usage-progress" role="status">Loading saved results…</p><div class="isc-usage-results"></div>
        </section></td></tr>
        <?php
    }
    private static function media_parent( $id ) {
        $attachment = get_post( $id );
        if ( ! $attachment || 'attachment' !== $attachment->post_type || ! $attachment->post_parent ) { return; }
        $parent = get_post( $attachment->post_parent );
        echo '<div class="isc-media-parent"><h4>Media Library association</h4>';
        if ( ! $parent || ! current_user_can( 'edit_post', $parent->ID ) ) {
            echo '<p>The linked content is missing or is not accessible with your permissions.</p>';
        } else {
            $status = get_post_status_object( $parent->post_status );
            echo '<p><a href="' . esc_url( get_edit_post_link( $parent->ID, 'raw' ) ) . '" target="_blank" rel="noopener">' . esc_html( $parent->post_title ?: '(Untitled)' ) . '</a> <span>#' . esc_html( $parent->ID ) . ' · ' . esc_html( $status ? $status->label : $parent->post_status ) . '</span></p>';
        }
        echo '<p>This is the attachment’s linked content in the Media Library. It does not confirm an image reference and is not included in the content-reference count below.</p></div>';
    }
    private static function usage_results( $result, $job ) {
        echo '<h4>Saved content references</h4>';
        if ( ! $result['rows'] ) { echo '<p>No content references saved for this image. This does not prove that the image is unused.</p>'; }
        else {
            echo '<ul class="isc-usage-list">';
            foreach ( $result['rows'] as $row ) {
                $post = get_post( $row['post_id'] );
                if ( ( $post && 'publish' !== $post->post_status && ! current_user_can( 'edit_post', $post->ID ) ) || ( ! $post && 'page' !== $row['kind'] ) ) {
                    echo '<li>Saved reference unavailable: the content is missing or is not accessible with your permissions.</li>'; continue;
                }
                $kind = 'source' === $row['kind'] ? 'Template / stored source' : 'Content';
                $url = $row['url'];
                if ( $post ) {
                    $post_status = get_post_status_object( $post->post_status );
                    $kind .= ' · ' . ( $post_status ? $post_status->label : $post->post_status );
                    $url = 'publish' === $post->post_status && 'source' !== $row['kind'] ? get_permalink( $post ) : get_edit_post_link( $post->ID, 'raw' );
                }
                $current = ( $job['id'] ?? '' ) === $row['seen_job'];
                $status = $current ? 'Found in this scan' : ( 'complete' === ( $job['status'] ?? '' ) && empty( $job['warning_count'] ) ? 'Historical reference — not found in latest scan' : 'Historical reference — latest presence unconfirmed' );
                echo '<li><div><a href="' . esc_url( $url ) . '" target="_blank" rel="noopener">' . esc_html( $row['title'] ) . '</a> <span>#' . esc_html( $row['post_id'] ) . ' · ' . esc_html( $kind ) . '</span></div><p>' . esc_html( $status . ' · Last found ' . wp_date( 'Y-m-d H:i', $row['last_seen'] ) ) . '</p><details><summary>Reference locations</summary><ul>';
                foreach ( Tracking::decode( $row['locations'] ) as $location ) { echo '<li>' . esc_html( $location ) . '</li>'; }
                echo '</ul></details></li>';
            }
            echo '</ul>';
        }
        if ( ! empty( $job['warnings'] ) ) { echo '<div class="isc-scan-warnings"><strong>Scan limits / unreadable content</strong><ul>'; foreach ( $job['warnings'] as $warning ) { echo '<li>' . esc_html( $warning ) . '</li>'; } echo '</ul></div>'; }
        if ( ! $result['total'] ) { return; }
        echo '<div class="isc-track-tools">';
        if ( $result['page'] > 1 ) { echo '<button type="button" class="button isc-usage-page" data-page="' . esc_attr( $result['page'] - 1 ) . '">Previous references</button>'; }
        echo '<span>' . esc_html( sprintf( '%d saved content references · Page %d / %d', $result['total'], $result['page'], $result['pages'] ) ) . '</span>';
        if ( $result['page'] < $result['pages'] ) { echo '<button type="button" class="button isc-usage-page" data-page="' . esc_attr( $result['page'] + 1 ) . '">Next references</button>'; }
        echo '</div>';
    }
    public static function history( $task ) {
        $result = Tracking::history( $task, Admin::positive_id( self::field( $_GET, 'isc_history', '1' ) ) );
        echo '<details class="isc-history"><summary>Search and replacement history (' . esc_html( $result['total'] ) . ')</summary><ol>';
        $labels = array( 'search_started' => 'Search started', 'search_completed' => 'Search completed', 'replaced' => 'Image replaced', 'replacement_observed' => 'Latest replacement recovered during search', 'checked' => 'Manually checked', 'unchecked' => 'Check removed', 'usage_started' => 'Page scan started', 'usage_completed' => 'Page scan completed', 'usage_failed' => 'Page scan needs retry: image changed', 'queue_started' => 'Project page scan started', 'queue_completed' => 'Project page scan finished' );
        foreach ( $result['rows'] as $row ) {
            $data = Tracking::decode( $row['data'] );
            echo '<li><strong>' . esc_html( $labels[ $row['kind'] ] ?? $row['kind'] ) . '</strong> ' . esc_html( $row['attachment_id'] ? '#' . $row['attachment_id'] : '' ) . ' · ' . esc_html( wp_date( 'Y-m-d H:i:s', $row['occurred_at'] ) );
            if ( ! empty( $data['after'] ) ) {
                echo '<p>' . esc_html( ( $data['before']['name'] ?? '(Earlier filename unavailable)' ) . ' → ' . $data['after']['name'] ) . '</p>';
                foreach ( array( 'before' => 'Previous URL', 'after' => 'Updated URL' ) as $key => $label ) { if ( ! empty( $data[ $key ]['url'] ) ) { echo '<p>' . esc_html( $label ) . ': <a href="' . esc_url( $data[ $key ]['url'] ) . '" target="_blank" rel="noopener">' . esc_html( $data[ $key ]['url'] ) . '</a></p>'; } }
            }
            if ( 'existing' === ( $data['mode'] ?? '' ) ) { echo '<p>' . esc_html( 'Existing media #' . $data['after']['id'] . ' · Original cleanup: ' . ( $data['result']['cleanup'] ?? 'unknown' ) ) . '</p>'; }
            if ( isset( $data['matched'] ) ) { echo '<p>' . esc_html( sprintf( '%d matches · %d new images', $data['matched'], $data['added'] ) ) . '</p>'; }
            if ( isset( $data['found'] ) ) { echo '<p>' . esc_html( sprintf( '%d page/source references · %d scan warnings', $data['found'], $data['warnings'] ) ) . '</p>'; }
            echo '</li>';
        }
        echo '</ol><p>Page ' . esc_html( $result['page'] . ' / ' . $result['pages'] ) . '</p>';
        foreach ( array( -1 => 'Newer records', 1 => 'Older records' ) as $offset => $label ) { $page = $result['page'] + $offset; if ( $page >= 1 && $page <= $result['pages'] ) { echo '<a class="button" href="' . esc_url( self::url( $task, array( 'isc_history' => $page ) ) ) . '">' . esc_html( $label ) . '</a> '; } }
        echo '</details>';
    }
}
