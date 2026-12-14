<?php
namespace ISC;
defined( 'ABSPATH' ) || exit;

/** Persistent per-site searches. Batch/locking pattern informed by Missing Media 404. */
final class Tracking {
    const SCHEMA = '3';
    const OPTION = 'isc_tracking_schema';
    const QUEUE_HOOK = 'isc_usage_queue';

    public static function table( $kind ) {
        global $wpdb;
        if ( ! in_array( $kind, array( 'tasks', 'items', 'events', 'usage' ), true ) ) { throw new \InvalidArgumentException( 'Unknown tracking table.' ); }
        return $wpdb->prefix . 'isc_' . $kind;
    }
    public static function ready() { return self::SCHEMA === get_option( self::OPTION ); }
    public static function install() {
        global $wpdb;
        $previous = $wpdb->suppress_errors( true );
        try {
            require_once ABSPATH . 'wp-admin/includes/upgrade.php';
            $collate = $wpdb->get_charset_collate();
            $tasks = self::table( 'tasks' ); $items = self::table( 'items' ); $events = self::table( 'events' ); $usage = self::table( 'usage' );
            dbDelta( "CREATE TABLE $tasks (
                id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
                term_hash char(64) NOT NULL,
                keyword text NOT NULL,
                job longtext NOT NULL,
                usage_queue longtext NULL,
                created_at bigint(20) unsigned NOT NULL,
                searched_at bigint(20) unsigned NOT NULL DEFAULT 0,
                PRIMARY KEY  (id),
                UNIQUE KEY term_hash (term_hash)
            ) ENGINE=InnoDB $collate;" );
            dbDelta( "CREATE TABLE $items (
                task_id bigint(20) unsigned NOT NULL,
                attachment_id bigint(20) unsigned NOT NULL,
                original_name text NOT NULL,
                original_url text NOT NULL,
                known_urls longtext NOT NULL,
                seen_job varchar(32) NOT NULL DEFAULT '',
                first_found bigint(20) unsigned NOT NULL,
                last_seen bigint(20) unsigned NOT NULL,
                last_transaction varchar(64) NOT NULL DEFAULT '',
                replaced_at bigint(20) unsigned NOT NULL DEFAULT 0,
                checked_token varchar(64) NOT NULL DEFAULT '',
                checked_at bigint(20) unsigned NOT NULL DEFAULT 0,
                checked_user bigint(20) unsigned NOT NULL DEFAULT 0,
                usage_job longtext NOT NULL,
                queued_job varchar(32) NOT NULL DEFAULT '',
                PRIMARY KEY  (task_id,attachment_id),
                KEY attachment_id (attachment_id)
            ) ENGINE=InnoDB $collate;" );
            dbDelta( "CREATE TABLE $events (
                id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
                task_id bigint(20) unsigned NOT NULL,
                attachment_id bigint(20) unsigned NOT NULL DEFAULT 0,
                kind varchar(32) NOT NULL,
                event_key varchar(96) NOT NULL,
                occurred_at bigint(20) unsigned NOT NULL,
                data longtext NOT NULL,
                PRIMARY KEY  (id),
                UNIQUE KEY task_event (task_id,event_key),
                KEY task_history (task_id,id)
            ) ENGINE=InnoDB $collate;" );
            dbDelta( "CREATE TABLE $usage (
                task_id bigint(20) unsigned NOT NULL,
                attachment_id bigint(20) unsigned NOT NULL,
                post_id bigint(20) unsigned NOT NULL,
                kind varchar(16) NOT NULL,
                title text NOT NULL,
                url text NOT NULL,
                locations longtext NOT NULL,
                seen_job varchar(32) NOT NULL,
                first_found bigint(20) unsigned NOT NULL,
                last_seen bigint(20) unsigned NOT NULL,
                PRIMARY KEY  (task_id,attachment_id,post_id)
            ) ENGINE=InnoDB $collate;" );
            $required = array(
                $tasks => 'id term_hash keyword job usage_queue created_at searched_at',
                $items => 'task_id attachment_id original_name original_url known_urls seen_job first_found last_seen last_transaction replaced_at checked_token checked_at checked_user usage_job queued_job',
                $events => 'id task_id attachment_id kind event_key occurred_at data',
                $usage => 'task_id attachment_id post_id kind title url locations seen_job first_found last_seen',
            );
            foreach ( $required as $table => $columns ) {
                $engine = $wpdb->get_var( $wpdb->prepare( 'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=%s', $table ) );
                if ( 'innodb' !== strtolower( (string) $engine ) ) { return false; }
                $actual = $wpdb->get_col( "SHOW COLUMNS FROM $table" );
                if ( $wpdb->last_error || array_diff( explode( ' ', $columns ), $actual ) ) { return false; }
            }
            if ( $wpdb->last_error ) { return false; }
            self::retire_queue_schedule();
            $cursor = 0;
            do {
                $records = $wpdb->get_results( $wpdb->prepare( "SELECT id,usage_queue FROM $tasks WHERE id>%d ORDER BY id LIMIT 50", $cursor ), ARRAY_A );
                if ( $wpdb->last_error ) { return false; }
                foreach ( $records as $record ) {
                    $cursor = (int) $record['id']; $queue = self::decode( $record['usage_queue'] );
                    if ( Usage::ENGINE !== ( $queue['engine'] ?? 0 ) && in_array( $queue['status'] ?? '', array( 'running', 'paused' ), true ) ) {
                        $queue['status'] = 'paused'; $queue['current'] = 0; $queue['runner'] = ''; $queue['error'] = 'Earlier background scan stopped after this update. Start a new scan; saved results are retained.';
                        if ( false === $wpdb->update( $tasks, array( 'usage_queue' => wp_json_encode( $queue ) ), array( 'id' => $cursor ) ) ) { return false; }
                    }
                }
            } while ( count( $records ) === 50 );
            update_option( self::OPTION, self::SCHEMA, false );
            return self::ready();
        } finally { $wpdb->suppress_errors( $previous ); }
    }
    public static function initialize() {
        if ( current_user_can( 'manage_options' ) && ! self::ready() ) { self::install(); }
    }
    public static function boot_queue() {
        // Retirement only: an event left by 1.3.x can never advance a scan.
        add_action( self::QUEUE_HOOK, array( __CLASS__, 'retire_queue_schedule' ), 10, 0 );
    }
    public static function retire_queue_schedule() { wp_unschedule_hook( self::QUEUE_HOOK ); }
    private static function save_queue( $task, $queue ) {
        global $wpdb;
        $table = self::table( 'tasks' );
        self::query( $wpdb->prepare( "UPDATE $table SET usage_queue=%s WHERE id=%d", self::json( $queue ), $task ) );
    }
    public static function usage_queued( $task, $id ) {
        $record = self::require_task( $task ); $queue = $record['usage_queue'];
        if ( Usage::ENGINE !== ( $queue['engine'] ?? 0 ) || ! in_array( $queue['status'] ?? '', array( 'running', 'paused' ), true ) || $id <= $queue['cursor'] ) { return false; }
        $item = self::item( $task, $id );
        return $item && $item['queued_job'] === $queue['id'];
    }
    public static function queue_status( $task ) {
        $record = self::require_task( $task ); $queue = $record['usage_queue'];
        return array( 'queue' => $queue );
    }
    public static function queue_control( $task, $operation, $token = '', $runner = '' ) {
        return self::atomic( static function () use ( $task, $operation, $token, $runner ) {
            global $wpdb;
            $record = self::require_task( $task ); $queue = $record['usage_queue'];
            if ( ! in_array( $operation, array( 'start', 'pause', 'resume', 'cancel' ), true ) ) { return new \WP_Error( 'isc_queue', 'Invalid project scan operation.' ); }
            if ( ! hash_equals( $queue['id'] ?? '', (string) $token ) ) { return new \WP_Error( 'isc_queue', 'The project scan changed. Reload its progress before continuing.' ); }
            if ( $runner && ! hash_equals( $queue['runner'] ?? '', (string) $runner ) ) { return new \WP_Error( 'isc_queue_runner', 'This page no longer owns the scan. Its saved results are unchanged.' ); }
            $active = in_array( $queue['status'] ?? '', array( 'running', 'paused' ), true );
            if ( 'start' === $operation && ( ! $active || Usage::ENGINE !== ( $queue['engine'] ?? 0 ) ) ) {
                $items = self::table( 'items' ); $where = Usage::eligible();
                $count = (int) self::checked_read( $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM $items WHERE task_id=%d", $task ) ) );
                $stats = self::checked_read( $wpdb->get_row( "SELECT COALESCE(MAX(ID),0) AS ceiling,COUNT(*) AS total FROM {$wpdb->posts} WHERE $where", ARRAY_A ) );
                $queue = array( 'engine' => Usage::ENGINE, 'id' => bin2hex( random_bytes( 16 ) ), 'runner' => bin2hex( random_bytes( 16 ) ), 'status' => $count ? 'running' : 'complete', 'total' => $count, 'processed' => 0, 'failed' => 0, 'found' => 0, 'warnings' => 0, 'cursor' => 0, 'group' => array(), 'document_cursor' => 0, 'document_ceiling' => (int) $stats['ceiling'], 'document_total' => (int) $stats['total'], 'scanned' => 0, 'work_total' => (int) $stats['total'] * (int) ceil( $count / 50 ), 'step' => 0, 'started' => time(), 'updated' => time(), 'error' => '' );
                self::query( $wpdb->prepare( "UPDATE $items SET queued_job=%s WHERE task_id=%d", $queue['id'], $task ) );
                self::event( $task, 0, 'queue_started', $queue['id'] . ':queue-start', array() );
            } elseif ( 'resume' === $operation && $active ) {
                if ( Usage::ENGINE !== ( $queue['engine'] ?? 0 ) ) { return new \WP_Error( 'isc_queue', 'Start a new scan after this update. Earlier results are retained.' ); }
                $queue['status'] = 'running'; $queue['error'] = ''; $queue['runner'] = bin2hex( random_bytes( 16 ) );
            } elseif ( 'pause' === $operation && $active ) {
                $queue['status'] = 'paused'; $queue['runner'] = '';
            } elseif ( 'cancel' === $operation && $active ) {
                $queue['status'] = 'cancelled'; $queue['runner'] = '';
            }
            if ( ! $queue ) { return new \WP_Error( 'isc_queue', 'No project scan is saved yet.' ); }
            $queue['updated'] = time(); self::save_queue( $task, $queue );
            return $queue;
        } );
    }
    /** One document batch, matching a bounded group of images in a single traversal. */
    public static function queue_step( $task, $token, $step, $runner ) {
        return self::atomic( static function () use ( $task, $token, $step, $runner ) {
            global $wpdb;
            $record = self::require_task( $task ); $queue = $record['usage_queue'];
            if ( Usage::ENGINE !== ( $queue['engine'] ?? 0 ) || ! hash_equals( $queue['id'] ?? '', (string) $token ) ) { return new \WP_Error( 'isc_queue_stale', 'Start a new project scan. The previous scan was changed or removed.' ); }
            if ( ! $runner || ! hash_equals( $queue['runner'] ?? '', (string) $runner ) ) { return new \WP_Error( 'isc_queue_runner', 'This scan is paused or was resumed in another page.' ); }
            if ( 'running' !== $queue['status'] || (int) $step !== $queue['step'] ) { return $queue; }
            $items = self::table( 'items' );
            if ( ! $queue['group'] ) {
                $queue['group'] = array_map( 'intval', self::checked_read( $wpdb->get_col( $wpdb->prepare( "SELECT attachment_id FROM $items WHERE task_id=%d AND queued_job=%s AND attachment_id>%d ORDER BY attachment_id LIMIT 50", $task, $token, $queue['cursor'] ) ) ) );
                $queue['document_cursor'] = 0;
                foreach ( $queue['group'] as $id ) { self::start_usage_locked( $task, $id, array( 'ceiling' => $queue['document_ceiling'], 'total' => $queue['document_total'] ), $token ); }
            }
            $targets = array(); $jobs = array();
            foreach ( $queue['group'] as $id ) {
                $item = self::item( $task, $id ); $job = $item['usage_job'];
                if ( 'running' !== $job['status'] ) { continue; }
                $identity = Library::identity( $id );
                if ( ( $identity ? $identity['revision'] : 'missing' ) !== $job['revision'] ) {
                    $job['status'] = 'failed'; $job['warnings'][] = 'Image changed during the project scan. Scan this image again.'; ++$job['warning_count'];
                    self::save_usage_job( $task, $id, $job );
                    self::event( $task, $id, 'usage_failed', $job['id'] . ':usage-failed', array() );
                    ++$queue['failed']; ++$queue['processed']; ++$queue['warnings']; continue;
                }
                $targets[ $id ] = array_values( array_unique( array_merge( $item['known_urls'], $identity ? $identity['urls'] : array() ) ) ); $jobs[ $id ] = $job;
            }
            $batch = $targets ? Usage::multiple( $targets )->batch( $queue['document_cursor'], $queue['document_ceiling'], 10 ) : array( 'rows' => array(), 'cursor' => $queue['document_cursor'], 'scanned' => 0, 'complete' => true, 'warnings' => array() );
            self::store_usage_rows( $task, $batch['rows'], $jobs );
            foreach ( $batch['rows'] as $row ) { ++$jobs[ $row['image'] ]['found']; }
            foreach ( $jobs as $id => $job ) {
                $job['cursor'] = $batch['cursor']; $job['scanned'] += $batch['scanned'];
                $job['warning_count'] += count( $batch['warnings'] );
                $job['warnings'] = array_slice( array_values( array_unique( array_merge( $job['warnings'], $batch['warnings'] ) ) ), 0, 20 );
                if ( $batch['complete'] ) {
                    $job['status'] = 'complete'; $job['ended'] = time(); ++$queue['processed'];
                    self::event( $task, $id, 'usage_completed', $job['id'] . ':usage-complete', array( 'found' => $job['found'], 'warnings' => $job['warning_count'] ) );
                }
                self::save_usage_job( $task, $id, $job );
            }
            $queue['document_cursor'] = $batch['cursor']; $queue['scanned'] += $batch['scanned'];
            $queue['found'] += count( $batch['rows'] ); $queue['warnings'] += count( $batch['warnings'] );
            if ( $batch['complete'] && $queue['group'] ) { $queue['cursor'] = max( $queue['group'] ); $queue['group'] = array(); }
            ++$queue['step']; $queue['updated'] = time();
            if ( $queue['processed'] >= $queue['total'] ) {
                $queue['status'] = 'complete'; $queue['ended'] = time();
                self::event( $task, 0, 'queue_completed', $queue['id'] . ':queue-complete', array( 'found' => $queue['found'], 'warnings' => $queue['warnings'] ) );
            }
            self::save_queue( $task, $queue ); return $queue;
        } );
    }
    private static function store_usage_rows( $task, $rows, $jobs ) {
        global $wpdb;
        $table = self::table( 'usage' ); $values = array(); $bytes = 0;
        $prefix = "INSERT INTO $table (task_id,attachment_id,post_id,kind,title,url,locations,seen_job,first_found,last_seen) VALUES ";
        $suffix = ' ON DUPLICATE KEY UPDATE kind=VALUES(kind),title=VALUES(title),url=VALUES(url),locations=VALUES(locations),seen_job=VALUES(seen_job),last_seen=VALUES(last_seen)';
        foreach ( $rows as $row ) {
            $value = $wpdb->prepare( '(%d,%d,%d,%s,%s,%s,%s,%s,%d,%d)', $task, $row['image'], $row['id'], $row['kind'], $row['title'], $row['url'], self::json( $row['locations'] ), $jobs[ $row['image'] ]['id'], time(), time() );
            if ( $values && ( count( $values ) >= 50 || $bytes + strlen( $value ) > 1048576 ) ) { self::query( $prefix . implode( ',', $values ) . $suffix ); $values = array(); $bytes = 0; }
            $values[] = $value; $bytes += strlen( $value );
        }
        if ( $values ) { self::query( $prefix . implode( ',', $values ) . $suffix ); }
    }
    public static function deactivate( $network = false ) {
        if ( $network && is_multisite() ) {
            for ( $offset = 0; ; $offset += 100 ) {
                $sites = get_sites( array( 'fields' => 'ids', 'number' => 100, 'offset' => $offset ) );
                foreach ( $sites as $site ) { switch_to_blog( $site ); try { self::deactivate( false ); } finally { restore_current_blog(); } }
                if ( count( $sites ) < 100 ) { break; }
            }
            return;
        }
        if ( self::ready() ) {
            foreach ( self::tasks() as $task ) {
                $record = self::task( $task['id'] ); $queue = $record['usage_queue'];
                if ( 'running' === ( $queue['status'] ?? '' ) ) { self::queue_control( (int) $task['id'], 'pause', $queue['id'] ); }
            }
        }
        wp_unschedule_hook( self::QUEUE_HOOK );
    }
    public static function query( $sql ) {
        global $wpdb;
        $result = $wpdb->query( $sql );
        if ( false === $result ) { throw new \RuntimeException( 'Tracking data could not be saved. Retry the operation.' ); }
        return $result;
    }
    private static function checked_read( $value ) {
        global $wpdb;
        if ( $wpdb->last_error ) { throw new \RuntimeException( 'Tracking data could not be read. Retry the operation.' ); }
        return $value;
    }
    public static function atomic( $callback ) {
        global $wpdb;
        if ( ! self::ready() ) { return new \WP_Error( 'isc_tracking', 'Saved searches are unavailable. Reload this admin page and try again.' ); }
        $previous = $wpdb->suppress_errors( true ); $locked = false;
        $key = 'isc_track_' . substr( hash( 'sha256', DB_NAME . '|' . $wpdb->prefix ), 0, 40 );
        try {
            $locked = '1' === (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s,0)', $key ) );
            if ( ! $locked ) { return new \WP_Error( 'isc_busy', 'Another tracking operation is running. Try again shortly.' ); }
            self::query( 'START TRANSACTION' );
            $result = $callback();
            if ( is_wp_error( $result ) ) { return $result; }
            self::query( 'COMMIT' );
            return $result;
        } catch ( \Throwable $error ) {
            return new \WP_Error( 'isc_tracking', $error instanceof \RuntimeException ? $error->getMessage() : 'Tracking could not be completed. Retry the operation.' );
        } finally {
            if ( $locked ) { $wpdb->query( 'ROLLBACK' ); $wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $key ) ); }
            $wpdb->suppress_errors( $previous );
        }
    }
    public static function decode( $json ) { $value = json_decode( (string) $json, true ); return is_array( $value ) ? $value : array(); }
    private static function json( $value ) {
        $json = wp_json_encode( $value );
        if ( false === $json || strlen( $json ) > 4194304 ) { throw new \RuntimeException( 'This tracking record is too large to save completely.' ); }
        return $json;
    }
    public static function task( $id ) {
        global $wpdb;
        if ( ! self::ready() ) { return null; }
        $table = self::table( 'tasks' );
        $row = self::checked_read( $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $table WHERE id=%d", $id ), ARRAY_A ) );
        if ( $row ) { $row['job'] = self::decode( $row['job'] ); $row['usage_queue'] = self::decode( $row['usage_queue'] ); }
        return $row;
    }
    private static function require_task( $id ) {
        $task = self::task( $id );
        if ( ! $task ) { throw new \RuntimeException( 'This saved search was removed or is unavailable.' ); }
        return $task;
    }
    public static function item( $task, $id ) {
        global $wpdb;
        $table = self::table( 'items' );
        $row = self::checked_read( $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $table WHERE task_id=%d AND attachment_id=%d", $task, $id ), ARRAY_A ) );
        if ( $row ) { $row['known_urls'] = self::decode( $row['known_urls'] ); $row['usage_job'] = self::decode( $row['usage_job'] ); }
        return $row;
    }
    private static function event( $task, $id, $kind, $key, $data, $time = 0 ) {
        global $wpdb;
        $table = self::table( 'events' );
        self::query( $wpdb->prepare( "INSERT INTO $table (task_id,attachment_id,kind,event_key,occurred_at,data) VALUES (%d,%d,%s,%s,%d,%s) ON DUPLICATE KEY UPDATE event_key=VALUES(event_key)", $task, $id, $kind, $key, $time ?: time(), self::json( $data ) ) );
    }

    /** Stream complete rows; a reversible delta avoids duplicating unchanged page text. */
    public static function pack_media_journal( iterable $journal ) {
        if ( ! function_exists( 'deflate_init' ) ) { throw new \RuntimeException( 'The server needs PHP zlib to save replacement recovery data.' ); }
        $context = deflate_init( ZLIB_ENCODING_GZIP, array( 'level' => 6 ) );
        if ( false === $context ) { throw new \RuntimeException( 'Unable to encode replacement recovery data.' ); }
        $bytes = 0; $frame_bytes = 0; $packed = ''; $seen = array();
        foreach ( $journal as $index => $row ) {
            if ( ! is_array( $row ) || ( ! is_int( $index ) && ! is_string( $index ) ) || isset( $seen[ $index ] ) ) { throw new \RuntimeException( 'Invalid replacement recovery row.' ); }
            foreach ( $row as $value ) { if ( ! is_scalar( $value ) && null !== $value ) { throw new \RuntimeException( 'Invalid replacement recovery row value.' ); } }
            $seen[ $index ] = true;
            if ( count( $seen ) > 10000 ) { throw new \RuntimeException( 'Replacement recovery data exceeds 10,000 fields.' ); }
            foreach ( array( 'old', 'new' ) as $field ) {
                if ( ! isset( $row[ $field ] ) || ! is_string( $row[ $field ] ) ) { throw new \RuntimeException( 'Invalid replacement recovery bytes.' ); }
                $raw = base64_decode( $row[ $field ], true );
                if ( false === $raw || base64_encode( $raw ) !== $row[ $field ] ) { throw new \RuntimeException( 'Invalid replacement recovery bytes.' ); }
                $row[ $field ] = $raw;
            }
            $bytes += strlen( $row['old'] ) + strlen( $row['new'] );
            if ( $bytes > 134217728 ) { throw new \RuntimeException( 'Replacement recovery data exceeds 128 MiB of complete old/new values.' ); }
            $prefix = strspn( $row['old'] ^ $row['new'], "\0" );
            $suffix = strspn( strrev( substr( $row['old'], $prefix ) ) ^ strrev( substr( $row['new'], $prefix ) ), "\0" );
            $row['new'] = array( $prefix, $suffix, substr( $row['new'], $prefix, strlen( $row['new'] ) - $prefix - $suffix ) );
            $chunk = serialize( array( $index, $row ) );
            if ( strlen( $chunk ) > 16777216 ) { throw new \RuntimeException( 'One replacement recovery row exceeds 16 MiB.' ); }
            $chunk = pack( 'N', strlen( $chunk ) ) . $chunk;
            $frame_bytes += strlen( $chunk );
            if ( $frame_bytes > 167772160 ) { throw new \RuntimeException( 'Replacement recovery frames exceed 160 MiB.' ); }
            $next = deflate_add( $context, $chunk, ZLIB_NO_FLUSH );
            if ( false === $next ) { throw new \RuntimeException( 'Unable to encode replacement recovery data.' ); }
            $packed .= $next;
            if ( strlen( $packed ) > 6291456 ) { throw new \RuntimeException( 'The replacement recovery record exceeds the database storage limit: ' . number_format( strlen( $packed ) / 1048576, 2, '.', '' ) . ' MiB compressed; maximum 6 MiB.' ); }
        }
        $tail = deflate_add( $context, '', ZLIB_FINISH );
        if ( false === $tail ) { throw new \RuntimeException( 'Unable to encode replacement recovery data.' ); }
        $packed .= $tail;
        if ( strlen( $packed ) > 6291456 ) { throw new \RuntimeException( 'The replacement recovery record exceeds the database storage limit: ' . number_format( strlen( $packed ) / 1048576, 2, '.', '' ) . ' MiB compressed; maximum 6 MiB.' ); }
        return array( 'encoding' => 'gzip-base64-v3', 'data' => base64_encode( $packed ) );
    }

    /** Bounded frames let normal status/retry paths validate without retaining all text. */
    private static function unpack_media_rows( array $envelope ) {
        if ( ( $envelope['encoding'] ?? '' ) !== 'gzip-base64-v3' || ! function_exists( 'inflate_init' ) || ! isset( $envelope['data'] ) || ! is_string( $envelope['data'] ) || strlen( $envelope['data'] ) > 8388608 ) { throw new \RuntimeException( 'The replacement recovery record cannot be decoded.' ); }
        $packed = base64_decode( $envelope['data'], true );
        if ( false === $packed || base64_encode( $packed ) !== $envelope['data'] ) { throw new \RuntimeException( 'The replacement recovery record is damaged.' ); }
        $context = inflate_init( ZLIB_ENCODING_GZIP );
        if ( false === $context ) { throw new \RuntimeException( 'Unable to decode replacement recovery data.' ); }
        $buffer = ''; $size = null; $decoded_bytes = 0; $value_bytes = 0; $seen = array();
        for ( $offset = 0; $offset < strlen( $packed ); $offset += 1024 ) {
            $out = @inflate_add( $context, substr( $packed, $offset, 1024 ), ZLIB_SYNC_FLUSH );
            if ( false === $out ) { throw new \RuntimeException( 'The replacement recovery record is damaged.' ); }
            $decoded_bytes += strlen( $out );
            if ( $decoded_bytes > 167772160 ) { throw new \RuntimeException( 'Replacement recovery frames exceed 160 MiB.' ); }
            $buffer .= $out; unset( $out );
            while ( true ) {
                if ( null === $size ) {
                    if ( strlen( $buffer ) < 4 ) { break; }
                    $size = unpack( 'Nsize', substr( $buffer, 0, 4 ) )['size']; $buffer = substr( $buffer, 4 );
                    if ( $size < 1 || $size > 16777216 ) { throw new \RuntimeException( 'Invalid replacement recovery frame size.' ); }
                }
                if ( strlen( $buffer ) < $size ) { break; }
                $frame = substr( $buffer, 0, $size ); $buffer = substr( $buffer, $size ); $size = null;
                $item = @unserialize( $frame, array( 'allowed_classes' => false, 'max_depth' => 64 ) );
                if ( ! is_array( $item ) || array_keys( $item ) !== array( 0, 1 ) || serialize( $item ) !== $frame || ( ! is_int( $item[0] ) && ! is_string( $item[0] ) ) || isset( $seen[ $item[0] ] ) ) { throw new \RuntimeException( 'Invalid replacement recovery frame.' ); }
                unset( $frame ); $index = $item[0]; $row = $item[1]; unset( $item );
                if ( ! is_array( $row ) || ! isset( $row['old'], $row['new'] ) || ! is_string( $row['old'] ) || ! is_array( $row['new'] ) || array_keys( $row['new'] ) !== array( 0, 1, 2 ) ) { throw new \RuntimeException( 'Invalid replacement recovery delta.' ); }
                list( $prefix, $suffix, $insert ) = $row['new'];
                if ( ! is_int( $prefix ) || ! is_int( $suffix ) || $prefix < 0 || $suffix < 0 || $prefix + $suffix > strlen( $row['old'] ) || ! is_string( $insert ) ) { throw new \RuntimeException( 'Invalid replacement recovery delta.' ); }
                $value_bytes += strlen( $row['old'] ) + $prefix + $suffix + strlen( $insert );
                $seen[ $index ] = true;
                if ( $value_bytes > 134217728 || count( $seen ) > 10000 ) { throw new \RuntimeException( 'The replacement recovery record exceeds its complete-value bounds.' ); }
                $row['new'] = base64_encode( substr( $row['old'], 0, $prefix ) . $insert . ( $suffix ? substr( $row['old'], -$suffix ) : '' ) );
                $row['old'] = base64_encode( $row['old'] );
                foreach ( $row as $value ) { if ( ! is_scalar( $value ) && null !== $value ) { throw new \RuntimeException( 'Invalid replacement recovery row value.' ); } }
                yield $index => $row;
            }
            if ( inflate_get_status( $context ) === ZLIB_STREAM_END ) { break; }
        }
        if ( inflate_get_status( $context ) !== ZLIB_STREAM_END || inflate_get_read_len( $context ) !== strlen( $packed ) || '' !== $buffer || null !== $size ) { throw new \RuntimeException( 'The replacement recovery record is truncated or contains trailing data.' ); }
    }

    /** Public full-value export, one row at a time from a validated compact receipt. */
    public static function media_journal_rows( array $receipt ) {
        $journal = $receipt['journal'] ?? array();
        if ( isset( $journal['encoding'] ) ) { yield from self::unpack_media_rows( $journal ); }
        else { foreach ( $journal as $index => $row ) { yield $index => $row; } }
    }

    /** Durable operation authority, including sources without saved-search membership. */
    public static function media_receipt( $uuid, $value = null, $decode_journal = true ) {
        global $wpdb;
        if ( ! is_string( $uuid ) || ! preg_match( '/^[a-f0-9-]{36}$/D', $uuid ) ) { throw new \RuntimeException( 'Invalid replacement receipt.' ); }
        $key = 'isc_media_tx_' . $uuid;
        if ( null !== $value ) {
            $stored = $value;
            if ( isset( $stored['journal'] ) ) {
                if ( isset( $stored['journal']['encoding'] ) ) {
                    if ( 'gzip-base64-v3' !== $stored['journal']['encoding'] ) { throw new \RuntimeException( 'Unsupported compact recovery journal for writing.' ); }
                    foreach ( self::unpack_media_rows( $stored['journal'] ) as $row ) { /* Validate every frame before changing storage. */ }
                    unset( $row );
                } else { $stored['journal'] = self::pack_media_journal( $stored['journal'] ); }
            }
            $packet = (int) $wpdb->get_var( 'SELECT @@max_allowed_packet' );
            if ( $wpdb->last_error || $packet <= 65536 ) { throw new \RuntimeException( 'Unable to verify the database recovery storage limit.' ); }
            $storage_bytes = strlen( serialize( $stored ) ); $storage_limit = min( 8388608, $packet - 65536 );
            if ( $storage_bytes > $storage_limit ) { throw new \RuntimeException( 'The replacement recovery record exceeds the database storage limit: needs ' . number_format( $storage_bytes / 1048576, 2, '.', '' ) . ' MiB; available ' . number_format( $storage_limit / 1048576, 2, '.', '' ) . ' MiB.' ); }
            update_option( $key, $stored, false );
            if ( in_array( $value['phase'] ?? '', array( 'references_replaced','cleanup_incomplete','complete' ), true ) ) { update_option( 'isc_media_latest_' . $value['user'], $uuid, false ); }
            wp_cache_delete( $key, 'options' );
            if ( get_option( $key ) !== $stored ) { throw new \RuntimeException( 'The replacement receipt could not be saved.' ); }
            return $value;
        }
        $stored = get_option( $key, null );
        if ( is_array( $stored ) && isset( $stored['journal']['encoding'] ) ) {
            $envelope = $stored['journal'];
            if ( 'gzip-base64-v3' === $envelope['encoding'] ) {
                $rows = array();
                foreach ( self::unpack_media_rows( $envelope ) as $index => $row ) {
                    if ( $decode_journal ) {
                        $memory = wp_convert_hr_to_bytes( ini_get( 'memory_limit' ) );
                        if ( $memory > 0 && memory_get_usage( true ) + 16777216 + 3 * ( strlen( $row['old'] ) + strlen( $row['new'] ) ) > $memory ) { throw new \RuntimeException( 'The full journal does not fit in this request. Read the compact receipt with the streaming journal reader.' ); }
                        $rows[ $index ] = $row;
                    }
                }
                if ( $decode_journal ) { $stored['journal'] = $rows; }
                return $stored;
            }
            if ( ! in_array( $envelope['encoding'], array( 'gzip-base64-v1','gzip-base64-v2' ), true ) || ! function_exists( 'gzdecode' ) || ! isset( $envelope['data'] ) || ! is_string( $envelope['data'] ) || strlen( $envelope['data'] ) > 8388608 ) { throw new \RuntimeException( 'The replacement recovery record cannot be decoded.' ); }
            $packed = base64_decode( $envelope['data'], true );
            $journal = false === $packed ? false : @gzdecode( $packed, 67108864 );
            $decoded = false === $journal ? false : @unserialize( $journal, array( 'allowed_classes' => false, 'max_depth' => 64 ) );
            if ( ! is_array( $decoded ) || count( $decoded ) > 10000 ) { throw new \RuntimeException( 'The replacement recovery record is damaged.' ); }
            unset( $journal, $packed );
            if ( 'gzip-base64-v2' === $envelope['encoding'] ) {
                foreach ( $decoded as &$row ) {
                    if ( ! is_array( $row ) || ! isset( $row['old'], $row['new'] ) || ! is_string( $row['old'] ) || ! is_string( $row['new'] ) ) { throw new \RuntimeException( 'The replacement recovery row is damaged.' ); }
                    $row['old'] = base64_encode( $row['old'] ); $row['new'] = base64_encode( $row['new'] );
                }
                unset( $row );
            }
            // Legacy receipts may be replayed without migrating their stored bytes.
            $stored['journal'] = $decode_journal ? $decoded : self::pack_media_journal( $decoded );
        } elseif ( is_array( $stored ) && isset( $stored['journal'] ) && ! $decode_journal ) {
            $stored['journal'] = self::pack_media_journal( $stored['journal'] );
        }
        return $stored;
    }

    public static function existing_replaced( $receipt ) {
        return self::atomic( static function () use ( $receipt ) {
            global $wpdb;
            $table = self::table( 'items' ); $tx = $receipt['uuid'];
            $originals = $receipt['originals'] ?? array( $receipt['source'] => $receipt['before'] );
            foreach ( $originals as $id => $before ) {
                unset( $before['token'] );
                $tasks = self::checked_read( $wpdb->get_col( $wpdb->prepare( "SELECT task_id FROM $table WHERE attachment_id=%d", $id ) ) );
                foreach ( $tasks as $task ) {
                    self::query( $wpdb->prepare( "UPDATE $table SET last_transaction=%s,replaced_at=%d,checked_token='',checked_at=0,checked_user=0 WHERE task_id=%d AND attachment_id=%d", $tx, $receipt['time'], $task, $id ) );
                    $key = 'existing:' . $tx . ':' . $receipt['phase'] . ( count( $originals ) > 1 ? ':' . $id : '' );
                    self::event( $task, $id, 'replaced', $key, array( 'before' => $before, 'after' => $receipt['after'], 'mode' => 'existing', 'user' => $receipt['user'], 'result' => $receipt['result'] ), $receipt['time'] );
                }
            }
            return true;
        } );
    }
    private static function save_job( $task, $job ) {
        global $wpdb;
        $table = self::table( 'tasks' );
        self::query( $wpdb->prepare( "UPDATE $table SET job=%s WHERE id=%d", self::json( $job ), $task ) );
    }
    public static function start( $keyword ) {
        if ( ! is_string( $keyword ) ) { return new \WP_Error( 'isc_keyword', 'Enter a keyword or image URL.' ); }
        $keyword = Library::term( $keyword );
        if ( '' === $keyword || strlen( $keyword ) > 512 ) { return new \WP_Error( 'isc_keyword', 'Enter a keyword of no more than 512 bytes.' ); }
        return self::atomic( static function () use ( $keyword ) {
            global $wpdb;
            $table = self::table( 'tasks' ); $hash = hash( 'sha256', strtolower( $keyword ) );
            self::query( $wpdb->prepare( "INSERT INTO $table (term_hash,keyword,job,created_at) VALUES (%s,%s,'{}',%d) ON DUPLICATE KEY UPDATE id=LAST_INSERT_ID(id)", $hash, $keyword, time() ) );
            $id = (int) $wpdb->insert_id;
            $ceiling = (int) self::checked_read( $wpdb->get_var( "SELECT COALESCE(MAX(ID),0) FROM {$wpdb->posts} WHERE post_type='attachment'" ) );
            $job = array( 'id' => bin2hex( random_bytes( 16 ) ), 'status' => 'running', 'phase' => 'discover', 'step' => 0, 'cursor' => 0, 'ceiling' => $ceiling, 'matched' => 0, 'added' => 0, 'started' => time() );
            self::save_job( $id, $job );
            self::query( $wpdb->prepare( "UPDATE $table SET searched_at=%d WHERE id=%d", time(), $id ) );
            self::event( $id, 0, 'search_started', $job['id'] . ':start', array( 'keyword' => $keyword ) );
            return self::task( $id );
        } );
    }
    private static function remember( $task, $id, $job = '' ) {
        global $wpdb;
        $identity = Library::identity( $id );
        if ( ! $identity ) { return false; }
        $table = self::table( 'items' ); $record = $identity['record'];
        $added = self::query( $wpdb->prepare( "INSERT INTO $table (task_id,attachment_id,original_name,original_url,known_urls,seen_job,first_found,last_seen,last_transaction,replaced_at,usage_job) VALUES (%d,%d,%s,%s,%s,%s,%d,%d,%s,%d,'{}') ON DUPLICATE KEY UPDATE attachment_id=VALUES(attachment_id)", $task, $id, $identity['name'], $identity['url'], self::json( $identity['urls'] ), $job, time(), time(), $record['transaction'] ?? '', $record['time'] ?? 0 ) );
        if ( $job ) { self::query( $wpdb->prepare( "UPDATE $table SET seen_job=%s,last_seen=%d WHERE task_id=%d AND attachment_id=%d", $job, time(), $task, $id ) ); }
        return 1 === $added;
    }
    public static function include_image( $task, $id ) {
        return self::atomic( static function () use ( $task, $id ) { self::require_task( $task ); if ( ! Library::identity( $id ) ) { throw new \RuntimeException( 'Image not available.' ); } self::remember( $task, $id ); return true; } );
    }
    private static function observe( $task, $id, $before = null, $result = null ) {
        global $wpdb;
        $item = self::item( $task, $id ); $identity = Library::identity( $id );
        if ( ! $item || ! $identity ) { return; }
        $urls = array_values( array_unique( array_merge( $item['known_urls'], $identity['urls'], $before ? $before['urls'] : array() ) ) );
        $table = self::table( 'items' ); $record = $identity['record']; $tx = $record['transaction'] ?? '';
        self::query( $wpdb->prepare( "UPDATE $table SET known_urls=%s WHERE task_id=%d AND attachment_id=%d", self::json( $urls ), $task, $id ) );
        if ( $tx && $tx !== $item['last_transaction'] ) {
            self::query( $wpdb->prepare( "UPDATE $table SET last_transaction=%s,replaced_at=%d,checked_token='',checked_at=0,checked_user=0 WHERE task_id=%d AND attachment_id=%d", $tx, $record['time'] ?? time(), $task, $id ) );
            self::event( $task, $id, $before ? 'replaced' : 'replacement_observed', 'replace:' . $id . ':' . $tx, array( 'before' => $before ? array( 'name' => $before['name'], 'url' => $before['url'] ) : null, 'after' => array( 'name' => $identity['name'], 'url' => $identity['url'] ), 'mode' => $record['mode'] ?? 'file', 'user' => $record['user'] ?? 0, 'result' => $result ), $record['time'] ?? time() );
        }
    }
    public static function replaced( $id, $before, $result ) {
        if ( ! self::ready() ) { return true; }
        return self::atomic( static function () use ( $id, $before, $result ) {
            global $wpdb;
            $table = self::table( 'items' );
            $tasks = self::checked_read( $wpdb->get_col( $wpdb->prepare( "SELECT task_id FROM $table WHERE attachment_id=%d", $id ) ) );
            foreach ( $tasks as $task ) { self::observe( (int) $task, $id, $before, $result ); }
            return true;
        } );
    }
    public static function search_step( $task_id, $token, $step ) {
        return self::atomic( static function () use ( $task_id, $token, $step ) {
            global $wpdb;
            $task = self::require_task( $task_id ); $job = $task['job'];
            if ( ! isset( $job['id'] ) || ! hash_equals( $job['id'], (string) $token ) ) { throw new \RuntimeException( 'This search was restarted or removed. Reload the saved search.' ); }
            // A replayed response cannot consume the next batch.
            if ( 'running' !== $job['status'] || (int) $step !== (int) $job['step'] ) { return $job; }
            if ( 'discover' === $job['phase'] ) {
                $ids = Library::matching( $task['keyword'], $job['cursor'], $job['ceiling'], 50 );
                foreach ( $ids as $id ) { $job['added'] += self::remember( $task_id, $id, $job['id'] ) ? 1 : 0; ++$job['matched']; $job['cursor'] = $id; }
                if ( count( $ids ) < 50 ) { $job['phase'] = 'refresh'; $job['cursor'] = -1; }
            } else {
                $table = self::table( 'items' );
                $ids = self::checked_read( $wpdb->get_col( $wpdb->prepare( "SELECT attachment_id FROM $table WHERE task_id=%d AND attachment_id>%d ORDER BY attachment_id LIMIT 50", $task_id, max( 0, $job['cursor'] ) ) ) );
                foreach ( $ids as $id ) { self::observe( $task_id, (int) $id ); $job['cursor'] = (int) $id; }
                if ( count( $ids ) < 50 ) {
                    $job['status'] = 'complete'; $job['ended'] = time();
                    self::event( $task_id, 0, 'search_completed', $job['id'] . ':complete', array( 'matched' => $job['matched'], 'added' => $job['added'] ) );
                }
            }
            ++$job['step'];
            self::save_job( $task_id, $job );
            return $job;
        } );
    }
    public static function set_checked( $task, $id, $token, $checked ) {
        return self::atomic( static function () use ( $task, $id, $token, $checked ) {
            global $wpdb;
            self::require_task( $task );
            if ( ! self::item( $task, $id ) ) { throw new \RuntimeException( 'This image is not in the saved search.' ); }
            if ( $checked ) {
                $snapshot = Replacer::snapshot( $id );
                if ( is_wp_error( $snapshot ) || ! is_string( $token ) || ! hash_equals( $snapshot['token'], $token ) ) { throw new \RuntimeException( 'The image changed after this page loaded. Refresh and inspect it again.' ); }
            }
            $table = self::table( 'items' );
            self::query( $wpdb->prepare( "UPDATE $table SET checked_token=%s,checked_at=%d,checked_user=%d WHERE task_id=%d AND attachment_id=%d", $checked ? $token : '', $checked ? time() : 0, $checked ? get_current_user_id() : 0, $task, $id ) );
            self::event( $task, $id, $checked ? 'checked' : 'unchecked', wp_generate_uuid4(), array( 'user' => get_current_user_id() ) );
            return true;
        } );
    }
    public static function remove( $task ) {
        return self::atomic( static function () use ( $task ) {
            global $wpdb;
            $record = self::require_task( $task );
            if ( ! empty( $record['usage_queue']['id'] ) ) { wp_clear_scheduled_hook( self::QUEUE_HOOK, array( (int) $task, $record['usage_queue']['id'] ) ); }
            foreach ( array( 'usage', 'events', 'items' ) as $kind ) { $table = self::table( $kind ); self::query( $wpdb->prepare( "DELETE FROM $table WHERE task_id=%d", $task ) ); }
            $table = self::table( 'tasks' ); self::query( $wpdb->prepare( "DELETE FROM $table WHERE id=%d", $task ) );
            return true;
        } );
    }
    public static function tasks() {
        global $wpdb;
        if ( ! self::ready() ) { return array(); }
        $tasks = self::table( 'tasks' ); $items = self::table( 'items' );
        return self::checked_read( $wpdb->get_results( "SELECT t.id,t.keyword,t.searched_at,COUNT(i.attachment_id) AS total,SUM(i.replaced_at>0) AS replaced,SUM(i.checked_at>0) AS checked FROM $tasks t LEFT JOIN $items i ON i.task_id=t.id GROUP BY t.id,t.keyword,t.searched_at ORDER BY t.id", ARRAY_A ) );
    }
    public static function results( $task, $page = 1, $state = 'all' ) {
        global $wpdb;
        $table = self::table( 'items' ); $where = $wpdb->prepare( 'task_id=%d', $task );
        if ( 'pending' === $state ) { $where .= ' AND replaced_at=0'; }
        elseif ( 'done' === $state ) { $where .= ' AND replaced_at>0'; }
        elseif ( 'checked' === $state ) { $where .= ' AND checked_at>0'; }
        elseif ( 'review' === $state ) { $where .= ' AND checked_at=0'; }
        $total = (int) self::checked_read( $wpdb->get_var( "SELECT COUNT(*) FROM $table WHERE $where" ) );
        $pages = max( 1, (int) ceil( $total / 20 ) ); $page = min( max( 1, (int) $page ), $pages );
        $rows = self::checked_read( $wpdb->get_results( $wpdb->prepare( "SELECT * FROM $table WHERE $where ORDER BY attachment_id DESC LIMIT 20 OFFSET %d", ( $page - 1 ) * 20 ), ARRAY_A ) );
        $ids = array_column( $rows, 'attachment_id' ); $items = array();
        foreach ( $rows as $row ) { $row['usage_job'] = self::decode( $row['usage_job'] ); $items[ $row['attachment_id'] ] = $row; }
        return compact( 'ids', 'items', 'total', 'page', 'pages' );
    }
    public static function history( $task, $page = 1 ) {
        global $wpdb;
        $table = self::table( 'events' );
        $total = (int) self::checked_read( $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM $table WHERE task_id=%d", $task ) ) );
        $pages = max( 1, (int) ceil( $total / 20 ) ); $page = min( max( 1, (int) $page ), $pages );
        $rows = self::checked_read( $wpdb->get_results( $wpdb->prepare( "SELECT * FROM $table WHERE task_id=%d ORDER BY id DESC LIMIT 20 OFFSET %d", $task, ( $page - 1 ) * 20 ), ARRAY_A ) );
        return compact( 'rows', 'total', 'page', 'pages' );
    }
    private static function save_usage_job( $task, $id, $job ) {
        global $wpdb;
        $table = self::table( 'items' ); self::query( $wpdb->prepare( "UPDATE $table SET usage_job=%s WHERE task_id=%d AND attachment_id=%d", self::json( $job ), $task, $id ) );
    }
    public static function start_usage( $task, $id ) {
        return self::atomic( static function () use ( $task, $id ) {
            if ( self::usage_queued( $task, $id ) ) { return new \WP_Error( 'isc_queued', 'This image is in the project scan. Use the project controls above.' ); }
            return self::start_usage_locked( $task, $id );
        } );
    }
    private static function start_usage_locked( $task, $id, $stats = null, $queue_id = '' ) {
            global $wpdb;
            self::require_task( $task ); $item = self::item( $task, $id );
            if ( ! $item ) { throw new \RuntimeException( 'This image is not in the saved search.' ); }
            $identity = Library::identity( $id ); $where = Usage::eligible();
            $stats = $stats ?: self::checked_read( $wpdb->get_row( "SELECT COALESCE(MAX(ID),0) AS ceiling,COUNT(*) AS total FROM {$wpdb->posts} WHERE $where", ARRAY_A ) );
            $job = array( 'engine' => Usage::ENGINE, 'id' => bin2hex( random_bytes( 16 ) ), 'status' => 'running', 'cursor' => 0, 'ceiling' => (int) $stats['ceiling'], 'total' => (int) $stats['total'], 'scanned' => 0, 'found' => 0, 'warnings' => array(), 'warning_count' => 0, 'started' => time(), 'revision' => $identity ? $identity['revision'] : 'missing', 'queue' => $queue_id );
            self::save_usage_job( $task, $id, $job );
            self::event( $task, $id, 'usage_started', $job['id'] . ':usage-start', array() );
            return $job;
    }
    public static function usage_step( $task, $id, $token, $cursor ) {
        return self::atomic( static function () use ( $task, $id, $token, $cursor ) {
            if ( self::usage_queued( $task, $id ) ) { return new \WP_Error( 'isc_queued', 'This image is in the project scan. Use the project controls above.' ); }
            return self::usage_step_locked( $task, $id, $token, $cursor );
        } );
    }
    private static function usage_step_locked( $task, $id, $token, $cursor ) {
            global $wpdb;
            self::require_task( $task ); $item = self::item( $task, $id ); $job = $item ? $item['usage_job'] : array();
            if ( ! isset( $job['id'] ) || ! hash_equals( $job['id'], (string) $token ) ) { throw new \RuntimeException( 'This page scan was restarted or removed. Refresh the image row.' ); }
            if ( Usage::ENGINE !== ( $job['engine'] ?? 0 ) ) { return new \WP_Error( 'isc_usage_scope', 'Select Rescan usage to include unpublished content. Earlier results are retained.' ); }
            if ( 'running' !== $job['status'] || (int) $cursor !== (int) $job['cursor'] ) { return $job; }
            $identity = Library::identity( $id );
            if ( ( $identity ? $identity['revision'] : 'missing' ) !== $job['revision'] ) { return new \WP_Error( 'isc_changed', 'The image changed during this scan. Start a new page scan.' ); }
            $urls = array_values( array_unique( array_merge( $item['known_urls'], $identity ? $identity['urls'] : array() ) ) );
            $scan = new Usage( $id, $urls ); $batch = $scan->batch( $job['cursor'], $job['ceiling'] ); $table = self::table( 'usage' );
            self::store_usage_rows( $task, $batch['rows'], array( $id => $job ) );
            $job['found'] += count( $batch['rows'] );
            $job['cursor'] = $batch['cursor']; $job['scanned'] += $batch['scanned'];
            $job['warning_count'] += count( $batch['warnings'] );
            $job['warnings'] = array_slice( array_values( array_unique( array_merge( $job['warnings'], $batch['warnings'] ) ) ), 0, 20 );
            if ( $batch['complete'] ) {
                $job['status'] = 'complete'; $job['ended'] = time();
                self::event( $task, $id, 'usage_completed', $job['id'] . ':usage-complete', array( 'found' => $job['found'], 'warnings' => $job['warning_count'] ) );
            }
            self::save_usage_job( $task, $id, $job );
            return $job;
    }
    public static function usage_rows( $task, $id, $page = 1 ) {
        global $wpdb;
        $table = self::table( 'usage' );
        $total = (int) self::checked_read( $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM $table WHERE task_id=%d AND attachment_id=%d", $task, $id ) ) );
        $pages = max( 1, (int) ceil( $total / 25 ) ); $page = min( max( 1, (int) $page ), $pages );
        $rows = self::checked_read( $wpdb->get_results( $wpdb->prepare( "SELECT * FROM $table WHERE task_id=%d AND attachment_id=%d ORDER BY kind,post_id LIMIT 25 OFFSET %d", $task, $id, ( $page - 1 ) * 25 ), ARRAY_A ) );
        return compact( 'rows', 'page', 'pages', 'total' );
    }
}
