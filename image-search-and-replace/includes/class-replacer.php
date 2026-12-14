<?php
namespace ISC;
defined( 'ABSPATH' ) || exit;

/** Sole owner of attachment-file admission, rendering, and replacement. */
final class Replacer {
    const MAX_BYTES = 26214400;
    const MAX_PIXELS = 24000000;
    const MIMES = array( 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp' );

    private static function existing_pair( $source, $target, $delete ) {
        if ( ! is_int( $source ) || ! is_int( $target ) || $source < 1 || $target < 1 || $source === $target || ! is_bool( $delete ) ) { self::fail( 'Choose a different existing image.' ); }
        if ( ! current_user_can( 'manage_options' ) || ! current_user_can( 'edit_post', $source ) || ! current_user_can( 'edit_post', $target ) || ( $delete && ! current_user_can( 'delete_post', $source ) ) ) { self::fail( 'You do not have permission for this replacement.' ); }
        $snapshots = array();
        foreach ( array( $source, $target ) as $id ) {
            clean_post_cache( $id );
            if ( 'trash' === get_post_status( $id ) ) { self::fail( 'Trashed images cannot be selected.' ); }
            $snapshot = self::snapshot( $id );
            if ( is_wp_error( $snapshot ) ) { self::fail( $snapshot->get_error_message() ); }
            self::source( $snapshot['files'][ $snapshot['relative'] ]['target'] );
            $snapshots[] = $snapshot;
        }
        if ( $snapshots[0]['root'] !== $snapshots[1]['root'] ) { self::fail( 'Both images must belong to this site.' ); }
        return $snapshots;
    }

    /** Exact inventory of every file core may delete. Unknown file contracts fail closed. */
    private static function deletion_inventory( $id, $snapshot, $exclusive = true ) {
        global $wpdb;
        $meta = $snapshot['meta'];
        $allowed = array( 'width','height','file','sizes','image_meta','filesize','original_image','thumb','source_image','animated_video','animated_video_poster','sources' );
        if ( array_diff( array_keys( $meta ), $allowed ) ) { self::fail( 'Unrecognized attachment metadata prevents automatic deletion.' ); }
        $dir = dirname( $snapshot['relative'] ); $dir = '.' === $dir ? '' : $dir . '/';
        self::source_aliases( $meta, $snapshot['relative'], $snapshot );
        foreach ( array( $meta['sizes'] ?? array(), is_array( $snapshot['backups'] ) ? $snapshot['backups'] : array() ) as $sizes ) {
            foreach ( $sizes as $size ) {
                if ( array_diff( array_keys( $size ), array( 'width','height','file','mime-type','filesize','sources' ) ) ) { self::fail( 'Unrecognized thumbnail metadata prevents automatic deletion: ' . $size['file'] ); }
                self::source_aliases( $size, $dir . $size['file'], $snapshot );
            }
        }
        if ( wp_get_attachment_metadata( $id ) !== $meta || wp_normalize_path( get_attached_file( $id ) ) !== $snapshot['files'][ $snapshot['relative'] ]['target'] ) { self::fail( 'Filtered media paths prevent safe deletion.' ); }
        foreach ( array( '_wp_attached_file' => $snapshot['relative'], '_wp_attachment_metadata' => $meta, '_wp_attachment_backup_sizes' => $snapshot['backups'] ) as $key => $expected ) {
            $values = $wpdb->get_col( $wpdb->prepare( "SELECT meta_value FROM {$wpdb->postmeta} WHERE post_id=%d AND meta_key=%s", $id, $key ) );
            if ( $wpdb->last_error || count( $values ) > 1 || ( $values && maybe_unserialize( $values[0] ) !== $expected ) ) { self::fail( 'Ambiguous or filtered attachment metadata prevents deletion.' ); }
        }
        $inventory = $snapshot['files'];
        $dir = dirname( $snapshot['relative'] ); $dir = '.' === $dir ? '' : $dir . '/';
        foreach ( array( 'thumb','source_image','animated_video','animated_video_poster' ) as $key ) {
            if ( empty( $meta[ $key ] ) ) { continue; }
            if ( ! is_string( $meta[ $key ] ) || basename( $meta[ $key ] ) !== $meta[ $key ] ) { self::fail( 'Unsafe companion file metadata.' ); }
            $relative = $dir . $meta[ $key ]; $path = self::path( $relative, $snapshot['root'] );
            if ( file_exists( $path ) && ( ! is_readable( $path ) || ! is_writable( $path ) || ! is_writable( dirname( $path ) ) ) ) { self::fail( 'A companion file cannot be deleted.' ); }
            if ( isset( $inventory[ $relative ] ) ) { continue; }
            $inventory[ $relative ] = array( 'target' => $path, 'hash' => is_file( $path ) ? hash_file( 'sha256', $path ) : 'missing', 'exists' => is_file( $path ) );
        }
        if ( count( $inventory ) > 80 ) { self::fail( 'Deletion inventory exceeds 80 files.' ); }
        if ( $exclusive ) { self::exclusive_inventory( $id, $inventory ); }
        return $inventory;
    }

    private static function exclusive_inventory( $source, $inventory ) {
        global $wpdb;
        $ids = implode( ',', array_map( 'intval', (array) $source ) );
        // A basename match is deliberately conservative: do not delete a possibly shared file.
        foreach ( $inventory as $relative => $file ) {
            $match = $wpdb->get_var( $wpdb->prepare( "SELECT post_id FROM {$wpdb->postmeta} WHERE post_id NOT IN ($ids) AND meta_key IN ('_wp_attached_file','_wp_attachment_metadata','_wp_attachment_backup_sizes','quickwebp_data') AND meta_value LIKE %s LIMIT 1", '%' . $wpdb->esc_like( basename( $relative ) ) . '%' ) );
            if ( $wpdb->last_error ) { self::fail( 'Unable to verify exclusive file ownership.' ); }
            if ( $match ) { self::fail( 'Attachment #' . $match . ' may also own ' . basename( $relative ) . '. Review its registered files before deletion.' ); }
        }
    }

    private static function existing_originals( $receipt ) {
        return $receipt['originals'] ?? array( $receipt['source'] => $receipt['before'] + array( 'token' => $receipt['source_token'] ) );
    }

    private static function existing_family( $source, $target, $old, $delete ) {
        $family = $delete ? self::family_review( $source, $old, true ) : array( 'members' => array( $source => $old ), 'files' => array() );
        if ( is_wp_error( $family ) ) { self::fail( $family->get_error_message() ); }
        if ( isset( $family['members'][ $target ] ) ) { self::fail( 'The selected target shares original files with this family. Choose an independent image.' ); }
        if ( $delete ) { self::exclusive_inventory( array_keys( $family['members'] ), $family['files'] ); }
        $family['originals'] = array();
        foreach ( $family['members'] as $id => $member ) { $family['originals'][ $id ] = array( 'id' => $id, 'name' => basename( $member['relative'] ), 'url' => $member['url'], 'token' => $member['token'] ); }
        return $family;
    }

    public static function preview_existing( $source, $target, $delete ) {
        try {
            list( $old, $new ) = self::existing_pair( $source, $target, $delete );
            $family = self::existing_family( $source, $target, $old, $delete );
            $map = Media_Reference_Map::for_family( $source, $target, $family['members'], $new );
            $references = new References( $map->urls, $map ); $count = $references->plan( $source, array_keys( $family['members'] ) );
            $inventory = $family['files'];
            if ( $delete && $map->warnings ) { self::fail( implode( ' ', array_slice( array_values( $map->warnings ), 0, 5 ) ) ); }
            $receipt = array( 'uuid' => wp_generate_uuid4(), 'user' => get_current_user_id(), 'blog' => get_current_blog_id(), 'time' => time(), 'phase' => 'review', 'source' => $source, 'target' => $target, 'delete' => $delete, 'originals' => $family['originals'], 'source_token' => $old['token'], 'target_token' => $new['token'], 'plan_hash' => $references->journal_hash(), 'inventory' => $inventory, 'root' => $old['root'], 'urls' => $map->urls,
                'before' => array( 'id' => $source, 'name' => basename( $old['relative'] ), 'url' => $old['url'] ), 'after' => array( 'id' => $target, 'name' => basename( $new['relative'] ), 'url' => $new['url'] ),
                'result' => array( 'references' => $count, 'cleanup' => 'not_started', 'remaining' => array(), 'record_deleted' => false ), 'warnings' => array_values( $map->warnings ), 'fallbacks' => $map->fallbacks );
            $receipt['journal'] = Tracking::pack_media_journal( $references->journal_rows() );
            Tracking::media_receipt( $receipt['uuid'], $receipt );
            return self::existing_summary( $receipt );
        } catch ( \Throwable $error ) { return new \WP_Error( 'isc_existing_preview', $error instanceof \RuntimeException ? $error->getMessage() : 'Unable to prepare this replacement.' ); }
    }

    private static function existing_summary( $receipt ) {
        $sources = array_values( self::existing_originals( $receipt ) );
        foreach ( $sources as &$source ) { unset( $source['token'] ); } unset( $source );
        return array( 'sources' => $sources, 'uuid' => $receipt['uuid'], 'phase' => $receipt['phase'], 'source' => $receipt['before'], 'target' => $receipt['after'], 'delete' => $receipt['delete'], 'files' => count( $receipt['inventory'] ), 'result' => $receipt['result'], 'warnings' => $receipt['warnings'], 'fallbacks' => $receipt['fallbacks'] );
    }

    /** The explicit existing-media operation shares the original uploads-root lock. */
    public static function replace_existing( $uuid, $retry = false ) {
        $lock = null; $references = null; $committed = false; $receipt = null;
        try {
            $receipt = Tracking::media_receipt( $uuid, null, false );
            if ( ! $receipt || ! is_bool( $retry ) || $receipt['user'] !== get_current_user_id() || $receipt['blog'] !== get_current_blog_id() || ! current_user_can( 'manage_options' ) || ! current_user_can( 'edit_post', $receipt['target'] ) ) { self::fail( 'This replacement review is unavailable.' ); }
            $lockpath = trailingslashit( get_temp_dir() ) . 'isc-' . hash( 'sha256', $receipt['root'] ) . '.lock';
            if ( is_link( $lockpath ) ) { self::fail( 'The replacement lock file is unsafe.' ); }
            $lock = fopen( $lockpath, 'c' );
            if ( ! $lock || ! flock( $lock, LOCK_EX | LOCK_NB ) ) { self::fail( 'Another image is being updated. Try again shortly.' ); }
            // Reread the compact, validated receipt under the operation lock.
            $receipt = null;
            $receipt = Tracking::media_receipt( $uuid, null, false );
            if ( 'review' !== $receipt['phase'] ) {
                if ( $retry && in_array( $receipt['phase'], array( 'references_replaced', 'cleanup_incomplete' ), true ) && $receipt['delete'] ) { $receipt = self::cleanup_existing( $receipt ); }
                return self::existing_summary( $receipt );
            }
            if ( $retry || time() - $receipt['time'] > 900 ) { self::fail( 'This review has expired. Review the replacement again.' ); }
            list( $old, $new ) = self::existing_pair( $receipt['source'], $receipt['target'], $receipt['delete'] );
            if ( $receipt['source_token'] !== $old['token'] || $receipt['target_token'] !== $new['token'] ) { self::fail( 'An image changed after review. Select it again and review the replacement.' ); }
            $family = self::existing_family( $receipt['source'], $receipt['target'], $old, $receipt['delete'] );
            if ( $family['originals'] !== self::existing_originals( $receipt ) ) { self::fail( 'Shared attachments changed after review. Review the complete family again.' ); }
            $ids = array_keys( $family['members'] );
            $map = Media_Reference_Map::for_family( $receipt['source'], $receipt['target'], $family['members'], $new );
            $references = new References( $map->urls, $map ); $references->plan( $receipt['source'], $ids );
            if ( $receipt['plan_hash'] !== $references->journal_hash() ) { self::fail( 'Image references changed after review. Review the replacement again.' ); }
            if ( $receipt['delete'] && ( $map->warnings || $family['files'] !== $receipt['inventory'] ) ) { self::fail( 'Deletion checks changed. Review the replacement again.' ); }
            $receipt['journal'] = Tracking::pack_media_journal( $references->journal_rows() );
            Tracking::media_receipt( $uuid, $receipt );
            $references->begin( $receipt['source'], $receipt['target'], $ids );
            list( $fresh_old, $fresh_new ) = self::existing_pair( $receipt['source'], $receipt['target'], $receipt['delete'] );
            if ( $old['token'] !== $fresh_old['token'] || $new['token'] !== $fresh_new['token'] ) { self::fail( 'An image changed while acquiring the replacement lock.' ); }
            $fresh_family = self::existing_family( $receipt['source'], $receipt['target'], $fresh_old, $receipt['delete'] );
            if ( $fresh_family['originals'] !== $family['originals'] || $fresh_family['files'] !== $family['files'] ) { self::fail( 'The image family changed while acquiring the replacement lock.' ); }
            $references->apply();
            $record = array( 'time' => time(), 'user' => get_current_user_id(), 'name' => $receipt['after']['name'], 'transaction' => $uuid, 'mode' => 'existing', 'target' => $receipt['target'] );
            $receipt['cleanup_tokens'] = array();
            foreach ( $ids as $id ) {
                if ( false === update_post_meta( $id, '_isc_last_replaced', $record ) ) { self::fail( 'Unable to save the replacement identity for #' . $id . '.' ); }
                $snapshot = self::snapshot( $id );
                if ( is_wp_error( $snapshot ) ) { self::fail( $snapshot->get_error_message() ); }
                $receipt['cleanup_tokens'][ $id ] = $snapshot['token'];
            }
            $receipt['cleanup_source_token'] = $receipt['cleanup_tokens'][ $receipt['source'] ];
            $receipt['phase'] = 'references_replaced'; $receipt['result']['cleanup'] = $receipt['delete'] ? 'pending' : 'retained';
            // Receipt phase commits with references, so a lost response cannot apply twice.
            Tracking::media_receipt( $uuid, $receipt );
            $references->commit(); $committed = true;
            try { $warning = $references->clear_cache(); if ( $warning ) { $receipt['warnings'][] = trim( $warning ); } } catch ( \Throwable $error ) { $receipt['warnings'][] = 'References were updated. Clear site caches manually.'; }
            if ( $receipt['delete'] ) { $receipt = self::cleanup_existing( $receipt ); }
            else { $receipt['phase'] = 'complete'; Tracking::media_receipt( $uuid, $receipt ); self::record_existing_result( $receipt ); }
            return self::existing_summary( $receipt );
        } catch ( \Throwable $error ) {
            if ( $references && ! $committed ) { $references->rollback(); }
            if ( $receipt ) { wp_cache_delete( 'isc_media_tx_' . $uuid, 'options' ); foreach ( array_keys( self::existing_originals( $receipt ) ) as $id ) { clean_post_cache( $id ); } }
            return new \WP_Error( 'isc_existing', $committed ? 'References were replaced. Cleanup or receipt recording could not be confirmed. Reload and inspect the saved operation before retrying cleanup.' : ( $error instanceof \RuntimeException ? $error->getMessage() : 'The replacement could not be completed. No cleanup was attempted.' ) );
        } finally { if ( is_resource( $lock ) ) { flock( $lock, LOCK_UN ); fclose( $lock ); } }
    }

    private static function record_existing_result( &$receipt ) {
        $result = Tracking::existing_replaced( $receipt );
        if ( is_wp_error( $result ) ) { $receipt['warnings'][] = 'References were replaced, but project history could not be saved. The operation receipt is retained.'; Tracking::media_receipt( $receipt['uuid'], $receipt ); }
    }

    private static function cleanup_existing( $receipt ) {
        $guard = null; $ids = array_keys( self::existing_originals( $receipt ) );
        try {
            $target = self::snapshot( $receipt['target'] );
            if ( is_wp_error( $target ) || $target['token'] !== $receipt['target_token'] ) { self::fail( 'The target image changed. Cleanup was not attempted.' ); }
            foreach ( $ids as $source ) {
                clean_post_cache( $source );
                if ( ! get_post( $source ) ) { continue; }
                if ( ! current_user_can( 'edit_post', $source ) || ! current_user_can( 'delete_post', $source ) ) { self::fail( 'Permission to delete original #' . $source . ' has changed.' ); }
                $snapshot = self::snapshot( $source );
                if ( is_wp_error( $snapshot ) ) { self::fail( 'Original #' . $source . ' changed. Cleanup was not attempted.' ); }
                $token = $receipt['cleanup_tokens'][ $source ] ?? ( $source === $receipt['source'] ? ( $receipt['cleanup_source_token'] ?? '' ) : '' );
                if ( $snapshot['token'] !== $token ) { self::fail( 'Original #' . $source . ' changed after reference replacement.' ); }
                if ( ! is_array( $snapshot['record'] ) || ( $snapshot['record']['transaction'] ?? '' ) !== $receipt['uuid'] ) { self::fail( 'A newer operation changed original #' . $source . '.' ); }
                foreach ( self::deletion_inventory( $source, $snapshot, false ) as $relative => $file ) {
                    if ( ! isset( $receipt['inventory'][ $relative ] ) || $receipt['inventory'][ $relative ] !== $file ) { self::fail( 'Original files changed after replacement.' ); }
                }
            }
            self::exclusive_inventory( $ids, $receipt['inventory'] );
            // Fresh complete table scope, including drafts/revisions and every family ID.
            $map = new Media_Reference_Map( $receipt['source'], $receipt['target'], array( 'files' => array(), 'meta' => array(), 'relative' => '', 'url' => '' ), $target );
            $map->source_ids = $ids;
            $check = new References( $receipt['urls'], $map );
            if ( $check->plan( $receipt['source'], $ids ) || $map->warnings ) { self::fail( 'Original references remain or cannot be classified. Cleanup stopped.' ); }
            $allowed = array();
            foreach ( $receipt['inventory'] as $relative => $entry ) {
                $path = self::path( $relative, $receipt['root'] ); clearstatcache( true, $path );
                if ( is_file( $path ) && hash_file( 'sha256', $path ) !== $entry['hash'] ) { self::fail( 'A file changed after replacement. Cleanup was not attempted.' ); }
                $allowed[ $path ] = $entry['hash'];
            }
            // Core hooks still run. Defer ALL files until every reviewed record is gone.
            $delete_files = false;
            $guard = static function( $path ) use ( $allowed, &$delete_files ) {
                $path = wp_normalize_path( $path );
                return $delete_files && isset( $allowed[ $path ] ) && ! is_link( $path ) && is_file( $path ) && hash_file( 'sha256', $path ) === $allowed[ $path ] ? $path : '';
            };
            add_filter( 'wp_delete_file', $guard, PHP_INT_MAX );
            foreach ( $ids as $source ) {
                if ( get_post( $source ) ) { wp_delete_attachment( $source, true ); clean_post_cache( $source ); }
                if ( get_post( $source ) ) { self::fail( 'Original #' . $source . ' could not be deleted. All family files have been kept for cleanup retry.' ); }
            }
            // Hooks may create a new owner/reference; recheck before releasing shared files.
            self::exclusive_inventory( $ids, $receipt['inventory'] );
            $fresh_target = self::snapshot( $receipt['target'] );
            if ( is_wp_error( $fresh_target ) || $fresh_target['token'] !== $receipt['target_token'] || $check->plan( $receipt['source'], $ids ) || $map->warnings ) { self::fail( 'Media or references changed during cleanup. Files have been kept.' ); }
            $delete_files = true;
            foreach ( $allowed as $path => $hash ) { if ( is_file( $path ) ) { wp_delete_file( $path ); } }
        } catch ( \Throwable $error ) { $receipt['warnings'][] = $error instanceof \RuntimeException ? $error->getMessage() : 'Original media cleanup could not be completed.'; }
        finally { if ( $guard ) { remove_filter( 'wp_delete_file', $guard, PHP_INT_MAX ); } }
        $remaining_ids = array();
        foreach ( $ids as $id ) { clean_post_cache( $id ); if ( get_post( $id ) ) { $remaining_ids[] = $id; } }
        $remaining = array();
        foreach ( $receipt['inventory'] as $relative => $entry ) { clearstatcache( true, $entry['target'] ); if ( file_exists( $entry['target'] ) ) { $remaining[] = $relative; } }
        $receipt['result']['remaining'] = $remaining; $receipt['result']['remaining_ids'] = $remaining_ids; $receipt['result']['record_deleted'] = ! $remaining_ids;
        $done = ! $remaining && ! $remaining_ids;
        $receipt['phase'] = $done ? 'complete' : 'cleanup_incomplete'; $receipt['result']['cleanup'] = $done ? 'deleted' : 'incomplete';
        Tracking::media_receipt( $receipt['uuid'], $receipt ); self::record_existing_result( $receipt );
        return $receipt;
    }

    private static function fail( $message ) {
        throw new \RuntimeException( $message );
    }

    /** Require a plain, contained path without symlinks, including intermediate directories. */
    public static function path( $relative, $root ) {
        if ( ! is_string( $relative ) || '' === $relative || preg_match( '~[\x00-\x1f\\\\:]|^/|(?:^|/)\.{1,2}(?:/|$)~', $relative ) ) {
            self::fail( 'Unsafe attachment path. Update stopped.' );
        }
        $parts = explode( '/', $relative );
        $path = $root;
        foreach ( $parts as $part ) {
            if ( '' === $part ) { self::fail( 'The attachment path is incomplete.' ); }
            $path .= '/' . $part;
            if ( is_link( $path ) ) { self::fail( 'Images accessed through symbolic links are not supported.' ); }
        }
        $parent = realpath( dirname( $path ) );
        if ( false === $parent || 0 !== strpos( wp_normalize_path( $parent ) . '/', $root . '/' ) ) {
            self::fail( 'The attachment is outside the uploads directory for this site.' );
        }
        if ( file_exists( $path ) && ! is_file( $path ) ) { self::fail( 'The attachment is not a regular file.' ); }
        return $path;
    }

    private static function mime( $path ) {
        $ext = strtolower( pathinfo( $path, PATHINFO_EXTENSION ) );
        if ( ! isset( self::MIMES[ $ext ] ) ) { self::fail( 'Only JPEG, PNG and static WebP images are supported.' ); }
        return self::MIMES[ $ext ];
    }

    /** Known optimizer records are file ownership, not an exemption from replacement. */
    private static function optimized_inventory( $id, $root ) {
        global $wpdb;
        $rows = $wpdb->get_results( $wpdb->prepare( "SELECT meta_key,meta_value FROM {$wpdb->postmeta} WHERE post_id=%d AND meta_key IN ('quickwebp_data','quickwebp_already_optimized') ORDER BY meta_id", $id ), ARRAY_A );
        if ( $wpdb->last_error ) { self::fail( 'Unable to read optimized image ownership.' ); }
        $raw = array();
        foreach ( $rows as $row ) {
            if ( isset( $raw[ $row['meta_key'] ] ) ) { self::fail( 'Duplicate optimized image metadata prevents complete replacement.' ); }
            $raw[ $row['meta_key'] ] = $row['meta_value'];
        }
        ksort( $raw, SORT_STRING );
        $data = $raw['quickwebp_data'] ?? '';
        if ( isset( $raw['quickwebp_already_optimized'] ) && ! in_array( $raw['quickwebp_already_optimized'], array( '', '0', '1' ), true ) ) { self::fail( 'Invalid optimized image state prevents complete replacement.' ); }
        $data = '' === $data ? array() : ( is_serialized( $data ) ? @unserialize( $data, array( 'allowed_classes' => false ) ) : null );
        if ( ! is_array( $data ) || count( $data ) > 80 ) { self::fail( 'Invalid optimized image metadata prevents complete replacement.' ); }
        $files = array();
        foreach ( $data as $size => $entry ) {
            if ( ! is_string( $size ) || ! is_array( $entry ) || array_diff( array_keys( $entry ), array( 'success','original_size','optimized_size','percent','path','error' ) ) ) { self::fail( 'Unrecognized optimized image metadata prevents complete replacement.' ); }
            foreach ( $entry as $value ) { if ( ! is_scalar( $value ) && null !== $value ) { self::fail( 'Invalid optimized image metadata prevents complete replacement.' ); } }
            if ( empty( $entry['path'] ) ) {
                if ( ! empty( $entry['success'] ) ) { self::fail( 'An optimized image record is missing its file path.' ); }
                continue;
            }
            if ( ! is_string( $entry['path'] ) || 0 !== strpos( $entry['path'], $root . '/' ) ) { self::fail( 'An optimized image is outside this site uploads directory.' ); }
            $relative = substr( $entry['path'], strlen( $root ) + 1 );
            self::path( $relative, $root );
            $files[ $relative ] = true;
        }
        return array( 'raw' => $raw, 'files' => $files );
    }

    /** Keep every derived output registered after retiring obsolete optimizer state. */
    private static function register_optimized_outputs( $before, $targets, &$meta ) {
        $known = array( $meta['file'] => true );
        $dir = dirname( $meta['file'] ); $dir = '.' === $dir ? '' : $dir . '/';
        foreach ( $meta['sizes'] ?? array() as $size ) { $known[ $dir . $size['file'] ] = true; }
        if ( ! empty( $meta['original_image'] ) ) { $known[ $dir . $meta['original_image'] ] = true; }
        foreach ( $before['optimized']['files'] as $old => $unused ) {
            $target = $targets[ $old ];
            if ( isset( $known[ $target['relative'] ] ) ) { continue; }
            $key = 'isc-optimized-' . substr( hash( 'sha256', $old ), 0, 16 );
            if ( isset( $meta['sizes'][ $key ] ) ) { self::fail( 'An optimized image size key conflicts with registered metadata.' ); }
            $meta['sizes'][ $key ] = array( 'file' => basename( $target['relative'] ), 'width' => $target['width'], 'height' => $target['height'], 'mime-type' => $target['mime'], 'filesize' => filesize( $target['target'] ) );
            $known[ $target['relative'] ] = true;
        }
    }

    private static function retire_optimizer_state( $id, $before ) {
        foreach ( $before['optimized']['raw'] as $key => $value ) {
            delete_post_meta( $id, $key );
            if ( metadata_exists( 'post', $id, $key ) ) { self::fail( 'Unable to retire obsolete optimized image metadata.' ); }
        }
    }

    public static function snapshot( $id ) {
        try {
            if ( 'attachment' !== get_post_type( $id ) || ! wp_attachment_is_image( $id ) ) { self::fail( 'Image attachment not found.' ); }
            $uploads = wp_upload_dir( null, false );
            $root = realpath( $uploads['basedir'] );
            if ( $uploads['error'] || false === $root ) { self::fail( 'The site uploads directory is unavailable.' ); }
            $root = untrailingslashit( wp_normalize_path( $root ) );
            $relative = get_post_meta( $id, '_wp_attached_file', true );
            $meta = get_post_meta( $id, '_wp_attachment_metadata', true );
            $backups = get_post_meta( $id, '_wp_attachment_backup_sizes', true );
            if ( ( is_array( $meta ) && isset( $meta['sizes'] ) && ! is_array( $meta['sizes'] ) ) || ( '' !== $backups && ! is_array( $backups ) ) ) { self::fail( 'The attachment thumbnail metadata is invalid.' ); }
            if ( ! is_array( $meta ) || empty( $meta['width'] ) || empty( $meta['height'] ) || ( isset( $meta['file'] ) && $relative !== $meta['file'] ) ) {
                self::fail( 'Attachment dimensions are incomplete or paths do not match. Repair the media metadata first.' );
            }
            $path = self::path( $relative, $root );
            if ( ! is_readable( $path ) ) { self::fail( 'The original image is missing locally or cannot be read. Restore offloaded images to local storage first.' ); }
            $dir = dirname( $relative );
            $dir = '.' === $dir ? '' : $dir . '/';
            $specs = array( $relative => array( (int) $meta['width'], (int) $meta['height'] ) );
            foreach ( array( isset( $meta['sizes'] ) ? $meta['sizes'] : array(), is_array( $backups ) ? $backups : array() ) as $sizes ) {
                foreach ( $sizes as $size ) {
                    if ( ! is_array( $size ) || empty( $size['file'] ) || ! isset( $size['width'], $size['height'] ) || basename( $size['file'] ) !== $size['file'] ) { self::fail( 'Thumbnail metadata is incomplete or unsafe.' ); }
                    $key = $dir . $size['file'];
                    $dims = array( (int) $size['width'], (int) $size['height'] );
                    if ( isset( $specs[ $key ] ) && $specs[ $key ] !== $dims ) { self::fail( 'The same filename has conflicting image dimensions.' ); }
                    $specs[ $key ] = $dims;
                }
            }
            if ( ! empty( $meta['original_image'] ) ) {
                if ( ! is_string( $meta['original_image'] ) || basename( $meta['original_image'] ) !== $meta['original_image'] ) { self::fail( 'The original image metadata is unsafe.' ); }
                $original = $dir . $meta['original_image'];
                $original_path = self::path( $original, $root );
                $info = is_readable( $original_path ) ? wp_getimagesize( $original_path ) : false;
                if ( ! $info ) { self::fail( 'The unscaled original image is missing. Repair the attachment first.' ); }
                $specs[ $original ] = array( $info[0], $info[1] );
            }
            $optimized = self::optimized_inventory( $id, $root );
            foreach ( $optimized['files'] as $relative_file => $unused ) {
                if ( dirname( $relative_file ) !== dirname( $relative ) ) { self::fail( 'An optimized variant is outside its attachment directory.' ); }
                $info = @wp_getimagesize( self::path( $relative_file, $root ) );
                if ( ! $info ) { self::fail( 'A recorded optimized image is missing or unreadable. Repair its metadata before replacement.' ); }
                $dims = array( $info[0], $info[1] );
                if ( isset( $specs[ $relative_file ] ) && $specs[ $relative_file ] !== $dims ) { self::fail( 'An optimized image has conflicting dimensions.' ); }
                $specs[ $relative_file ] = $dims;
            }
            if ( count( $specs ) > 80 ) { self::fail( 'This attachment has more than 80 variants. Clean up its media metadata first.' ); }
            $files = array();
            foreach ( $specs as $name => $dimensions ) {
                list( $width, $height ) = $dimensions;
                if ( $width < 1 || $height < 1 || $width * $height > self::MAX_PIXELS ) { self::fail( 'Image dimensions are invalid or exceed the 24-megapixel limit.' ); }
                $target = self::path( $name, $root );
                $mime = self::mime( $target );
                $exists = file_exists( $target );
                if ( $exists && ( ! is_readable( $target ) || ! is_writable( $target ) || wp_get_image_mime( $target ) !== $mime ) ) { self::fail( 'The image format does not match its extension, or the file cannot be read or written.' ); }
                if ( ! is_writable( dirname( $target ) ) ) { self::fail( 'The image directory is not writable.' ); }
                $hash = $exists ? hash_file( 'sha256', $target ) : 'missing';
                if ( false === $hash ) { self::fail( 'Unable to verify the image contents.' ); }
                $files[ $name ] = compact( 'target', 'mime', 'width', 'height', 'exists', 'hash' );
            }
            $record = get_post_meta( $id, '_isc_last_replaced', true );
            $post = get_post( $id )->to_array();
            $identity = array_intersect_key( $post, array_flip( array( 'post_title', 'post_name', 'post_mime_type', 'guid' ) ) );
            $token = hash( 'sha256', serialize( array( $relative, $meta, $backups, $files, $record, $identity, $optimized ) ) );
            $baseurl = $uploads['baseurl'];
            $url = wp_get_attachment_url( $id );
            return compact( 'root', 'relative', 'meta', 'backups', 'files', 'token', 'record', 'identity', 'baseurl', 'url', 'optimized' );
        } catch ( \Throwable $error ) {
            return new \WP_Error( 'isc_snapshot', $error instanceof \RuntimeException ? $error->getMessage() : 'Unable to read the image metadata.' );
        }
    }

    private static function source( $file ) {
        if ( ! is_file( $file ) || filesize( $file ) < 1 || filesize( $file ) > self::MAX_BYTES ) { self::fail( 'The replacement image must be no larger than 25 MB.' ); }
        $mime = wp_get_image_mime( $file );
        if ( ! in_array( $mime, self::MIMES, true ) ) { self::fail( 'Choose a valid JPEG, PNG or static WebP image.' ); }
        $info = wp_getimagesize( $file );
        if ( ! $info || $info[0] * $info[1] > self::MAX_PIXELS ) { self::fail( 'The replacement image must not exceed 24 megapixels.' ); }
        $handle = fopen( $file, 'rb' );
        if ( ! $handle ) { self::fail( 'Unable to read the replacement image.' ); }
        try {
            $head = fread( $handle, 32 );
            if ( 'image/webp' === $mime && 'VP8X' === substr( $head, 12, 4 ) && ( ord( $head[20] ) & 2 ) ) { self::fail( 'Animated WebP is not supported. Use a static image.' ); }
            if ( 'image/png' === $mime ) {
                fseek( $handle, 8 );
                while ( ! feof( $handle ) ) {
                    $chunk = fread( $handle, 8 );
                    if ( 8 !== strlen( $chunk ) ) { break; }
                    $length = unpack( 'N', substr( $chunk, 0, 4 ) )[1];
                    $type = substr( $chunk, 4, 4 );
                    if ( 'acTL' === $type ) { self::fail( 'Animated PNG is not supported. Use a static image.' ); }
                    if ( 'IEND' === $type || $length > self::MAX_BYTES ) { break; }
                    fseek( $handle, $length + 4, SEEK_CUR );
                }
            }
        } finally { fclose( $handle ); }
        return $info;
    }

    private static function publish( $source, $target, $expected ) {
        $temp = wp_tempnam( 'isc-publish', trailingslashit( dirname( $target ) ) );
        if ( ! $temp ) { self::fail( 'Unable to create a temporary file for writing the image.' ); }
        try {
            if ( dirname( $temp ) !== dirname( $target ) || ! copy( $source, $temp ) || hash_file( 'sha256', $temp ) !== $expected ) { self::fail( 'Image write verification failed.' ); }
            $mode = file_exists( $target ) ? fileperms( $target ) & 0777 : 0644;
            if ( ! chmod( $temp, $mode ) || ! rename( $temp, $target ) ) { self::fail( 'Unable to publish the replacement image.' ); }
            clearstatcache( true, $target );
        } finally { if ( is_file( $temp ) ) { wp_delete_file( $temp ); } }
    }

    private static function destinations( $before, $name, $mime, $id, $filename ) {
        global $wpdb;
        if ( ! is_string( $name ) || '' === trim( $name ) || preg_match( '~[\x00-\x1f/\\\\:]|^\.+$~', $name ) ) { self::fail( 'The uploaded filename must not contain paths or control characters.' ); }
        if ( self::mime( $name ) !== $mime ) { self::fail( 'The file extension does not match the actual image format.' ); }
        $extension = strtolower( pathinfo( $name, PATHINFO_EXTENSION ) );
        if ( ! is_string( $filename ) || preg_match( '~[\x00-\x1f/\\\\:]~', $filename ) ) { self::fail( 'The new filename must not contain paths or control characters.' ); }
        $stem = '' === trim( $filename ) ? pathinfo( $name, PATHINFO_FILENAME ) : preg_replace( '/\.(?:jpe?g|png|webp)$/i', '', trim( $filename ) );
        if ( '' === $stem || preg_match( '/^\.+$/D', $stem ) ) { self::fail( 'Enter a filename before the extension.' ); }
        $name = sanitize_file_name( $stem . '.' . $extension );
        if ( '' === pathinfo( $name, PATHINFO_FILENAME ) || strlen( $name ) > 180 ) { self::fail( 'The new filename, including its automatic extension, must not exceed 180 bytes.' ); }
        $dir = dirname( $before['relative'] );
        $dir = '.' === $dir ? '' : $dir . '/';
        $stem = pathinfo( $name, PATHINFO_FILENAME );
        $extension = strtolower( pathinfo( $name, PATHINFO_EXTENSION ) );
        for ( $attempt = 0; $attempt < 1000; ++$attempt ) {
            $base = $stem . ( $attempt ? '-' . $attempt : '' );
            $used = array();
            $targets = array();
            $collision = false;
            $index = 0;
            foreach ( $before['files'] as $old => $file ) {
                $suffix = $old === $before['relative'] ? '' : '-' . $file['width'] . 'x' . $file['height'];
                $new = $dir . $base . $suffix . '.' . $extension;
                if ( isset( $used[ $new ] ) ) { $new = $dir . $base . $suffix . '-v' . $index . '.' . $extension; }
                $used[ $new ] = true;
                $path = self::path( $new, $before['root'] );
                if ( file_exists( $path ) || isset( $before['files'][ $new ] ) ) { $collision = true; break; }
                $targets[ $old ] = array_merge( $file, array( 'target' => $path, 'relative' => $new, 'mime' => $mime, 'exists' => false, 'hash' => 'missing' ) );
                ++$index;
            }
            if ( ! $collision ) { return $targets; }
        }
        self::fail( 'No available filename was found. Choose a different name.' );
    }

    private static function url_map( $before, $targets ) {
        $map = array();
        foreach ( $targets as $old => $file ) {
            $map[ trailingslashit( $before['baseurl'] ) . $old ] = trailingslashit( $before['baseurl'] ) . $file['relative'];
            if ( $before['url'] ) {
                $dir = substr( $before['url'], 0, strrpos( $before['url'], '/' ) + 1 );
                $map[ $dir . basename( $old ) ] = $dir . basename( $file['relative'] );
            }
        }
        return $map;
    }

    /** Resolve exact registered paths from raw metadata without instantiating objects. */
    private static function registered_paths( $id ) {
        global $wpdb;
        $rows = $wpdb->get_results( $wpdb->prepare( "SELECT meta_key,meta_value FROM {$wpdb->postmeta} WHERE post_id=%d AND meta_key IN ('_wp_attached_file','_wp_attachment_metadata','_wp_attachment_backup_sizes') ORDER BY meta_id", $id ), ARRAY_A );
        if ( $wpdb->last_error ) { self::fail( 'Unable to read registered image ownership.' ); }
        $values = array();
        foreach ( $rows as $row ) {
            if ( isset( $values[ $row['meta_key'] ] ) ) { self::fail( 'Duplicate image metadata prevents complete ownership verification.' ); }
            $values[ $row['meta_key'] ] = $row['meta_value'];
        }
        $relative = $values['_wp_attached_file'] ?? '';
        if ( ! is_string( $relative ) || '' === $relative ) { self::fail( 'An orphaned image variant prevents complete ownership verification.' ); }
        $dir = dirname( $relative ); $dir = '.' === $dir ? '' : $dir . '/';
        $paths = array( $relative => true );
        foreach ( array( '_wp_attachment_metadata','_wp_attachment_backup_sizes' ) as $key ) {
            if ( ! isset( $values[ $key ] ) || '' === $values[ $key ] ) { continue; }
            $value = is_serialized( $values[ $key ] ) ? @unserialize( $values[ $key ], array( 'allowed_classes' => false ) ) : null;
            if ( ! is_array( $value ) ) { self::fail( 'Invalid image metadata prevents complete ownership verification.' ); }
            if ( '_wp_attachment_metadata' === $key ) {
                if ( ! empty( $value['file'] ) ) { $paths[ $value['file'] ] = true; }
                if ( ! empty( $value['original_image'] ) ) {
                    if ( ! is_string( $value['original_image'] ) || basename( $value['original_image'] ) !== $value['original_image'] ) { self::fail( 'Unsafe original image metadata prevents ownership verification.' ); }
                    $paths[ $dir . $value['original_image'] ] = true;
                }
                foreach ( array( 'thumb','source_image','animated_video','animated_video_poster' ) as $key ) {
                    if ( empty( $value[ $key ] ) ) { continue; }
                    if ( ! is_string( $value[ $key ] ) || basename( $value[ $key ] ) !== $value[ $key ] ) { self::fail( 'Unsafe companion ownership metadata.' ); }
                    $paths[ $dir . $value[ $key ] ] = true;
                }
                $value = $value['sizes'] ?? array();
            }
            if ( ! is_array( $value ) ) { self::fail( 'Invalid image variants prevent ownership verification.' ); }
            foreach ( $value as $size ) {
                if ( ! is_array( $size ) || ! isset( $size['file'] ) || ! is_string( $size['file'] ) || basename( $size['file'] ) !== $size['file'] ) { self::fail( 'Unsafe image variant metadata prevents ownership verification.' ); }
                $paths[ $dir . $size['file'] ] = true;
            }
        }
        foreach ( array_keys( $paths ) as $path ) {
            if ( ! is_string( $path ) || '' === $path || preg_match( '~[\x00-\x1f\\\\:]|^/|//|(?:^|/)\.{1,2}(?:/|$)~', $path ) ) { self::fail( 'Unsafe registered image path prevents complete ownership verification.' ); }
        }
        $uploads = wp_upload_dir( null, false );
        $root = realpath( $uploads['basedir'] );
        if ( false === $root || $uploads['error'] ) { self::fail( 'The uploads directory is unavailable for ownership review.' ); }
        $optimized = self::optimized_inventory( $id, untrailingslashit( wp_normalize_path( $root ) ) );
        return $paths + $optimized['files'];
    }

    /** Candidate LIKE matches never establish ownership; exact registered paths do. */
    private static function file_owners( $files ) {
        global $wpdb;
        if ( ! $files ) { return array(); }
        $where = array();
        foreach ( array_unique( array_map( 'basename', array_keys( $files ) ) ) as $name ) { $where[] = $wpdb->prepare( 'meta_value LIKE %s', '%' . $wpdb->esc_like( $name ) . '%' ); }
        $ids = $wpdb->get_col( "SELECT DISTINCT post_id FROM {$wpdb->postmeta} WHERE meta_key IN ('_wp_attached_file','_wp_attachment_metadata','_wp_attachment_backup_sizes','quickwebp_data') AND (" . implode( ' OR ', $where ) . ') ORDER BY post_id LIMIT 201' );
        if ( $wpdb->last_error ) { self::fail( 'Unable to check shared image ownership. No images have been changed.' ); }
        if ( count( $ids ) > 200 ) { self::fail( 'Image ownership exceeds the review limit. No images have been changed.' ); }
        $owners = array();
        foreach ( $ids as $id ) { if ( array_intersect_key( self::registered_paths( (int) $id ), $files ) ) { $owners[] = (int) $id; } }
        return $owners;
    }

    /** Review the complete connected family of registered originals and variants. */
    public static function rename_review( $id, $before = null ) { return self::family_review( $id, $before, false ); }

    private static function family_review( $id, $before, $deleting ) {
        try {
            if ( null === $before ) { $before = self::snapshot( $id ); }
            if ( is_wp_error( $before ) ) { self::fail( $before->get_error_message() ); }
            global $wpdb;
            $members = array(); $tokens = array(); $files = array(); $queried = array(); $pending = array( (int) $id );
            while ( $pending ) {
                $member_id = array_shift( $pending );
                if ( isset( $members[ $member_id ] ) ) { continue; }
                if ( count( $members ) >= 50 ) { self::fail( 'The connected image family exceeds 50 attachments. No images have been changed.' ); }
                clean_post_cache( $member_id );
                if ( 'attachment' !== get_post_type( $member_id ) || 'trash' === get_post_status( $member_id ) || ! current_user_can( 'edit_post', $member_id ) || ( $deleting && ! current_user_can( 'delete_post', $member_id ) ) ) { self::fail( 'Shared attachment #' . $member_id . ' must be available with permission for this operation.' ); }
                $member = self::snapshot( $member_id );
                if ( is_wp_error( $member ) ) { self::fail( 'Shared image #' . $member_id . ': ' . $member->get_error_message() ); }
                if ( $member['root'] !== $before['root'] ) { self::fail( 'Shared image uploads roots do not match.' ); }
                foreach ( array( '_wp_attached_file' => $member['relative'], '_wp_attachment_metadata' => $member['meta'], '_wp_attachment_backup_sizes' => $member['backups'] ) as $key => $expected ) {
                    $values = $wpdb->get_col( $wpdb->prepare( "SELECT meta_value FROM {$wpdb->postmeta} WHERE post_id=%d AND meta_key=%s", $member_id, $key ) );
                    $raw = $values ? ( is_serialized( $values[0] ) ? @unserialize( $values[0], array( 'allowed_classes' => false ) ) : $values[0] ) : '';
                    if ( $wpdb->last_error || count( $values ) > 1 || $raw !== $expected ) { self::fail( 'Ambiguous or filtered shared metadata prevents safe renaming.' ); }
                }
                if ( ! $deleting ) { self::rename_metadata( $member, null ); }
                $inventory = $deleting ? self::deletion_inventory( $member_id, $member, false ) : $member['files'];
                foreach ( $inventory as $relative => $file ) {
                    if ( isset( $files[ $relative ] ) && $files[ $relative ] !== $file ) { self::fail( 'Shared images have conflicting registered file specifications.' ); }
                    $files[ $relative ] = $file;
                }
                if ( count( $files ) > 80 ) { self::fail( 'The connected image family exceeds 80 files. No images have been changed.' ); }
                $members[ $member_id ] = $member; $tokens[ $member_id ] = $member['token'];
                $next = array_diff_key( $files, $queried ); $queried += $next;
                foreach ( self::file_owners( $next ) as $owner ) { if ( ! isset( $members[ $owner ] ) ) { $pending[] = $owner; } }
            }
            ksort( $members, SORT_NUMERIC ); ksort( $tokens, SORT_NUMERIC ); ksort( $files, SORT_STRING );
            return array( 'members' => $members, 'files' => $files, 'token' => hash( 'sha256', serialize( array( $tokens, $files ) ) ) );
        } catch ( \Throwable $error ) { return new \WP_Error( 'isc_rename_review', $error instanceof \RuntimeException ? $error->getMessage() : 'Unable to review shared images.' ); }
    }

    /** Sources are supported only as aliases of the same registered file. */
    private static function source_aliases( $value, $relative, $before ) {
        if ( ! array_key_exists( 'sources', $value ) ) { return; }
        if ( ! is_array( $value['sources'] ) || count( $value['sources'] ) > 1 ) { self::fail( 'Unrecognized sources metadata for ' . basename( $relative ) . '.' ); }
        foreach ( $value['sources'] as $mime => $source ) {
            if ( ! is_array( $source ) || array_diff( array_keys( $source ), array( 'file', 'filesize' ) ) || ( $source['file'] ?? null ) !== basename( $relative ) || ! isset( $before['files'][ $relative ] ) || $mime !== $before['files'][ $relative ]['mime'] ) { self::fail( 'Source alias is outside the registered inventory for ' . basename( $relative ) . '. Repair its metadata before replacement.' ); }
        }
    }

    private static function rename_sources( &$value, $relative, $before, $targets ) {
        self::source_aliases( $value, $relative, $before );
        if ( ! empty( $value['sources'] ) && null !== $targets ) {
            $target = $targets[ $relative ];
            $value['sources'] = array( $target['mime'] => array( 'file' => basename( $target['relative'] ), 'filesize' => filesize( $target['target'] ) ) );
        }
    }

    private static function rename_metadata( $before, $targets ) {
        $meta = $before['meta']; $backups = $before['backups'];
        if ( array_diff( array_keys( $meta ), array( 'width','height','file','sizes','image_meta','filesize','original_image','sources' ) ) ) { self::fail( 'Unrecognized attachment metadata prevents safe renaming.' ); }
        $dir = dirname( $before['relative'] ); $dir = '.' === $dir ? '' : $dir . '/';
        self::rename_sources( $meta, $before['relative'], $before, $targets );
        if ( isset( $meta['sizes'] ) ) {
            foreach ( $meta['sizes'] as &$size ) {
                $relative = $dir . $size['file'];
                self::rename_sources( $size, $relative, $before, $targets );
                if ( null !== $targets ) { $target = $targets[ $relative ]; $size['file'] = basename( $target['relative'] ); $size['width'] = $target['width']; $size['height'] = $target['height']; $size['mime-type'] = $target['mime']; $size['filesize'] = filesize( $target['target'] ); }
            }
            unset( $size );
        }
        if ( is_array( $backups ) ) {
            foreach ( $backups as &$size ) {
                $relative = $dir . $size['file']; self::rename_sources( $size, $relative, $before, $targets );
                if ( null !== $targets ) {
                    $target = $targets[ $relative ];
                    $size['file'] = basename( $target['relative'] ); $size['width'] = $target['width']; $size['height'] = $target['height']; $size['filesize'] = filesize( $target['target'] );
                    if ( isset( $size['mime-type'] ) ) { $size['mime-type'] = $target['mime']; }
                }
            }
            unset( $size );
        }
        if ( null !== $targets ) {
            $main = $targets[ $before['relative'] ];
            $meta['file'] = $main['relative']; $meta['width'] = $main['width']; $meta['height'] = $main['height']; $meta['filesize'] = filesize( $main['target'] ); $meta['image_meta'] = array();
            if ( ! empty( $meta['original_image'] ) ) { $meta['original_image'] = basename( $targets[ $dir . $meta['original_image'] ]['relative'] ); }
            self::register_optimized_outputs( $before, $targets, $meta );
        }
        return array( $meta, $backups );
    }

    /** Preserve full uploads; fit derivatives without discarding content or enlarging them. */
    private static function upload_dimensions( $files, $members, $source ) {
        $editor = wp_get_image_editor( $source, array( 'mime_type' => wp_get_image_mime( $source ) ) );
        if ( is_wp_error( $editor ) ) { self::fail( 'The server image editor does not support this image.' ); }
        if ( is_wp_error( $editor->maybe_exif_rotate() ) ) { self::fail( 'Image orientation correction failed. No replacement has been made.' ); }
        $size = $editor->get_size();
        unset( $editor );
        $full = array();
        foreach ( $members as $member ) {
            $full[ $member['relative'] ] = true;
            $dir = dirname( $member['relative'] ); $dir = '.' === $dir ? '' : $dir . '/';
            if ( ! empty( $member['meta']['original_image'] ) ) { $full[ $dir . $member['meta']['original_image'] ] = true; }
            if ( is_array( $member['backups'] ) ) {
                foreach ( $member['backups'] as $key => $backup ) {
                    if ( 0 === strpos( $key, 'full-' ) ) { $full[ $dir . $backup['file'] ] = true; }
                }
            }
        }
        foreach ( $files as $relative => &$file ) {
            $dimensions = isset( $full[ $relative ] ) ? array( $size['width'], $size['height'] ) : wp_constrain_dimensions( $size['width'], $size['height'], $file['width'], $file['height'] );
            $file['width'] = $dimensions[0]; $file['height'] = $dimensions[1];
        }
        unset( $file );
        return $files;
    }

    /** Caller supplies a trusted local upload; actor, mode and fingerprint are rechecked here. */
    public static function replace( $id, $source, $token, $name, $mode = 'file', $filename = '', $group_token = '', $crop = false ) {
        if ( ! in_array( $mode, array( 'file', 'rename' ), true ) ) { return new \WP_Error( 'isc_mode', 'Invalid replacement mode.' ); }
        if ( ! is_bool( $crop ) ) { return new \WP_Error( 'isc_crop', 'Invalid cropping option.' ); }
        if ( ! current_user_can( 'manage_options' ) || ! current_user_can( 'upload_files' ) || ! current_user_can( 'edit_post', $id ) ) { return new \WP_Error( 'isc_denied', 'You do not have permission to replace this image.' ); }
        if ( ! is_string( $token ) || ! preg_match( '/^[a-f0-9]{64}$/D', $token ) ) { return new \WP_Error( 'isc_stale', 'Invalid page verification data. Search again.' ); }
        require_once ABSPATH . 'wp-admin/includes/file.php';
        require_once ABSPATH . 'wp-admin/includes/image.php';
        $lock = null;
        $work = null;
        $before = null;
        $changed = array();
        $saved = array();
        $keep = false;
        $metadata_touched = false;
        $record_touched = false;
        $targets = array();
        $removed = array();
        $references = null;
        $reference_count = 0;
        $transaction_started = false;
        $members = array(); $identities = array(); $group = null;
        try {
            self::source( $source );
            $before = self::snapshot( $id );
            if ( is_wp_error( $before ) ) { self::fail( $before->get_error_message() ); }
            // One lock per uploads root also serializes attachments that share a physical file.
            $lockpath = trailingslashit( get_temp_dir() ) . 'isc-' . hash( 'sha256', $before['root'] ) . '.lock';
            if ( is_link( $lockpath ) ) { self::fail( 'The replacement lock file is unsafe.' ); }
            $lock = fopen( $lockpath, 'c' );
            if ( ! $lock || ! flock( $lock, LOCK_EX | LOCK_NB ) ) { self::fail( 'Another image is being updated. Try again shortly.' ); }
            clean_post_cache( $id );
            $before = self::snapshot( $id );
            if ( is_wp_error( $before ) ) { self::fail( $before->get_error_message() ); }
            if ( ! hash_equals( $before['token'], $token ) ) { self::fail( 'The image has changed. Search again before updating it.' ); }
            if ( 'rename' === $mode || ! $crop ) {
                $group = self::rename_review( $id, $before );
                if ( is_wp_error( $group ) ) { self::fail( $group->get_error_message() ); }
                if ( 'rename' === $mode || count( $group['members'] ) > 1 ) { $members = $group['members']; }
                if ( ! is_string( $group_token ) || ( count( $members ) > 1 || '' !== $group_token ) && ! hash_equals( $group['token'], $group_token ) ) { self::fail( 'The shared image review is missing or changed. Reload and review all affected attachment IDs before replacing.' ); }
                $before['files'] = $group['files'];
            }
            $planned = $before;
            if ( ! $crop ) { $planned['files'] = self::upload_dimensions( $before['files'], $members ?: array( $id => $before ), $source ); }
            $targets = $planned['files'];
            foreach ( $targets as $relative => &$target ) { $target['relative'] = $relative; }
            unset( $target );
            if ( 'rename' === $mode ) { $targets = self::destinations( $planned, $name, wp_get_image_mime( $source ), $id, $filename ); }
            if ( $members ) {
                foreach ( array_keys( $members ) as $member_id ) { $identities[ $member_id ] = Library::identity( $member_id ); }
                $urls = array();
                if ( 'rename' === $mode ) { foreach ( $members as $member ) { $urls += self::url_map( $member, array_intersect_key( $targets, $member['files'] ) ); } }
                $references = new References( $urls );
                if ( 'rename' === $mode ) { $reference_count = $references->plan( $id, array_keys( $members ) ); }
            }
            $work = trailingslashit( get_temp_dir() ) . 'isc-' . wp_generate_uuid4();
            if ( ! mkdir( $work, 0700 ) ) { self::fail( 'Unable to create the temporary replacement directory.' ); }
            $journal = array( 'attachment_id' => $id, 'mode' => $mode, 'crop' => $crop, 'files' => $before['files'], 'targets' => $targets, 'relative' => $before['relative'], 'metadata' => $before['meta'], 'backup_sizes' => $before['backups'], 'optimized' => $before['optimized'], 'identity' => $before['identity'], 'record' => $before['record'], 'references_base64' => $references ? $references->journal() : array() );
            if ( $members ) { $journal['members'] = $members; }
            if ( false === file_put_contents( $work . '/recovery.json', wp_json_encode( $journal ) ) ) { self::fail( 'Unable to create the recovery record.' ); }
            $index = 0;
            foreach ( $targets as $relative => $file ) {
                $backup = $work . '/' . $index . '.backup';
                $original = $before['files'][ $relative ];
                if ( $original['exists'] && ( ! copy( $original['target'], $backup ) || hash_file( 'sha256', $backup ) !== $original['hash'] ) ) { self::fail( 'Unable to back up the original image. No replacement has been made.' ); }
                // PHP upload temporary filenames do not carry an image extension.
                $editor = wp_get_image_editor( $source, array( 'mime_type' => wp_get_image_mime( $source ) ) );
                if ( is_wp_error( $editor ) ) { self::fail( 'The server image editor does not support this image.' ); }
                $orientation = $editor->maybe_exif_rotate();
                if ( is_wp_error( $orientation ) ) { self::fail( 'Image orientation correction failed. No replacement has been made.' ); }
                $size = $editor->get_size();
                if ( $crop ) {
                    $ratio = max( $file['width'] / $size['width'], $file['height'] / $size['height'] );
                    $sw = min( $size['width'], max( 1, (int) round( $file['width'] / $ratio ) ) );
                    $sh = min( $size['height'], max( 1, (int) round( $file['height'] / $ratio ) ) );
                    $processed = $editor->crop( (int) floor( ( $size['width'] - $sw ) / 2 ), (int) floor( ( $size['height'] - $sh ) / 2 ), $sw, $sh, $file['width'], $file['height'] );
                } else {
                    $processed = true;
                    if ( $size['width'] !== $file['width'] || $size['height'] !== $file['height'] ) { $processed = $editor->resize( $original['width'], $original['height'], false ); }
                }
                if ( is_wp_error( $processed ) ) { self::fail( 'Image processing failed. No replacement has been made.' ); }
                $editor->set_quality( 90 );
                $out = $editor->save( $work . '/' . $index . '.' . pathinfo( $file['target'], PATHINFO_EXTENSION ), $file['mime'] );
                unset( $editor );
                if ( is_wp_error( $out ) ) { self::fail( 'Image conversion failed. No replacement has been made.' ); }
                $info = wp_getimagesize( $out['path'] );
                if ( ! $info || $info[0] !== $file['width'] || $info[1] !== $file['height'] || wp_get_image_mime( $out['path'] ) !== $file['mime'] ) { self::fail( 'Output image dimensions or format do not match. Replacement stopped.' ); }
                $saved[ $relative ] = array( 'new' => $out['path'], 'backup' => $backup, 'sha' => hash_file( 'sha256', $out['path'] ) );
                ++$index;
            }
            // Detect edits by actors outside this plugin while rendering.
            if ( $references ) {
                $references->begin( $id, 0, array_keys( $members ) ); $transaction_started = true;
                $fresh_group = self::rename_review( $id );
                if ( is_wp_error( $fresh_group ) || ! hash_equals( $group['token'], $fresh_group['token'] ) ) { self::fail( 'Shared images changed during processing. Reload and review them again.' ); }
            }
            clean_post_cache( $id );
            $current = self::snapshot( $id );
            if ( is_wp_error( $current ) || ! hash_equals( $before['token'], $current['token'] ) ) { self::fail( 'The image changed during processing. Search again.' ); }
            foreach ( $targets as $relative => $file ) {
                if ( 'rename' === $mode && ( file_exists( $file['target'] ) || is_link( $file['target'] ) ) ) { self::fail( 'The new filename was taken by another operation. Try the update again.' ); }
                self::publish( $saved[ $relative ]['new'], $file['target'], $saved[ $relative ]['sha'] );
                $changed[] = $relative;
            }
            $record = array( 'time' => time(), 'user' => get_current_user_id(), 'name' => sanitize_file_name( $name ), 'transaction' => basename( $work ), 'mode' => $mode, 'crop' => $crop );
            if ( $references ) {
                $after_tokens = array();
                foreach ( $members as $member_id => $member ) {
                    list( $member_meta, $member_backups ) = self::rename_metadata( $member, $targets );
                    if ( is_array( $member_backups ) ) {
                        update_post_meta( $member_id, '_wp_attachment_backup_sizes', wp_slash( $member_backups ) );
                        if ( get_post_meta( $member_id, '_wp_attachment_backup_sizes', true ) !== $member_backups ) { self::fail( 'Unable to update edited-image variant metadata.' ); }
                    }
                    update_post_meta( $member_id, '_wp_attached_file', wp_slash( $member_meta['file'] ) );
                    if ( get_post_meta( $member_id, '_wp_attached_file', true ) !== $member_meta['file'] ) { self::fail( 'Unable to update a shared attachment filename.' ); }
                    if ( 'rename' === $mode ) {
                        $title = pathinfo( basename( $member_meta['file'] ), PATHINFO_FILENAME );
                        $updated = wp_update_post( wp_slash( array( 'ID' => $member_id, 'post_title' => $title, 'post_name' => sanitize_title( $title ), 'post_mime_type' => wp_get_image_mime( $source ) ) ), true );
                        if ( is_wp_error( $updated ) || ! $updated ) { self::fail( 'Unable to update a shared media title.' ); }
                        global $wpdb;
                        $new_url = trailingslashit( $member['baseurl'] ) . $member_meta['file'];
                        if ( false === $wpdb->update( $wpdb->posts, array( 'guid' => $new_url ), array( 'ID' => $member_id ) ) ) { self::fail( 'Unable to update a shared attachment URL.' ); }
                    }
                    update_post_meta( $member_id, '_wp_attachment_metadata', wp_slash( $member_meta ) );
                    if ( get_post_meta( $member_id, '_wp_attachment_metadata', true ) !== $member_meta ) { self::fail( 'Unable to update shared image metadata.' ); }
                    self::retire_optimizer_state( $member_id, $member );
                    update_post_meta( $member_id, '_isc_last_replaced', $record );
                    if ( get_post_meta( $member_id, '_isc_last_replaced', true ) !== $record ) { self::fail( 'Unable to save a shared replacement record.' ); }
                    clean_post_cache( $member_id );
                    if ( 'rename' === $mode && ( get_post_field( 'post_title', $member_id, 'raw' ) !== $title || get_post_mime_type( $member_id ) !== wp_get_image_mime( $source ) || get_post_field( 'guid', $member_id ) !== $new_url ) ) { self::fail( 'Shared attachment identity verification failed.' ); }
                    $after = self::snapshot( $member_id );
                    if ( is_wp_error( $after ) ) { self::fail( 'Unable to verify an updated shared image.' ); }
                    $after_tokens[ $member_id ] = $after['token'];
                    if ( $member_id === (int) $id ) { $meta = $member_meta; }
                }
                $new_url = trailingslashit( $before['baseurl'] ) . $meta['file'];
                $references->apply();
                $updated_group = self::rename_review( $id );
                if ( is_wp_error( $updated_group ) || array_keys( $updated_group['members'] ) !== array_keys( $members ) ) { self::fail( 'Shared image records changed during the update. Restoring the entire group.' ); }
                foreach ( $after_tokens as $member_id => $after_token ) { if ( ! hash_equals( $after_token, $updated_group['members'][ $member_id ]['token'] ) ) { self::fail( 'A shared image changed during the update. Restoring the entire group.' ); } }
                // Other actors may have registered these files while we rendered/wrote.
                if ( 'rename' === $mode && self::file_owners( $before['files'] ) ) { self::fail( 'An attachment still owns an old image variant. Restoring the entire group.' ); }
            } else {
                $meta = $before['meta'];
                $meta['file'] = $targets[ $before['relative'] ]['relative'];
                $meta['width'] = $targets[ $before['relative'] ]['width'];
                $meta['height'] = $targets[ $before['relative'] ]['height'];
                $meta['filesize'] = filesize( $targets[ $before['relative'] ]['target'] );
                $meta['image_meta'] = array();
                $dir = dirname( $before['relative'] ); $dir = '.' === $dir ? '' : $dir . '/';
                if ( isset( $meta['sizes'] ) ) {
                    foreach ( $meta['sizes'] as &$size ) { $target = $targets[ $dir . $size['file'] ]; $size['width'] = $target['width']; $size['height'] = $target['height']; $size['filesize'] = filesize( $target['target'] ); }
                    unset( $size );
                }
                self::register_optimized_outputs( $before, $targets, $meta );
                $metadata_touched = true;
                if ( is_array( $before['backups'] ) ) {
                    $backups = $before['backups'];
                    foreach ( $backups as &$size ) { $target = $targets[ $dir . $size['file'] ]; $size['width'] = $target['width']; $size['height'] = $target['height']; $size['filesize'] = filesize( $target['target'] ); }
                    unset( $size );
                    update_post_meta( $id, '_wp_attachment_backup_sizes', wp_slash( $backups ) );
                    if ( get_post_meta( $id, '_wp_attachment_backup_sizes', true ) !== $backups ) { self::fail( 'Unable to update edited-image variant metadata.' ); }
                }
                update_post_meta( $id, '_wp_attachment_metadata', wp_slash( $meta ) );
                if ( get_post_meta( $id, '_wp_attachment_metadata', true ) !== $meta ) { self::fail( 'Unable to update the image metadata.' ); }
                self::retire_optimizer_state( $id, $before );
                $record_touched = true;
                update_post_meta( $id, '_isc_last_replaced', $record );
                if ( get_post_meta( $id, '_isc_last_replaced', true ) !== $record ) { self::fail( 'Unable to save the replacement record.' ); }
                clean_post_cache( $id );
            }
            if ( $references ) {
                if ( 'rename' === $mode ) {
                    foreach ( $before['files'] as $relative => $file ) {
                        clearstatcache( true, $file['target'] );
                        if ( ! $file['exists'] ) {
                            if ( file_exists( $file['target'] ) || is_link( $file['target'] ) ) { self::fail( 'An old image appeared during processing. Restoring the entire group.' ); }
                            continue;
                        }
                        if ( hash_file( 'sha256', $file['target'] ) !== $file['hash'] ) { self::fail( 'The original image changed during the update. Removal stopped.' ); }
                        $removed[] = $relative;
                        wp_delete_file( $file['target'] );
                        clearstatcache( true, $file['target'] );
                        if ( file_exists( $file['target'] ) ) { self::fail( 'Unable to remove the original image. Rolling back the replacement.' ); }
                    }
                }
                $references->commit();
                try { $warning = $references->clear_cache(); foreach ( array_keys( $members ) as $member_id ) { clean_post_cache( $member_id ); } }
                catch ( \Throwable $cache_error ) { $warning = ' Data was updated, but cache clearing failed. Clear the site and Elementor caches manually.'; }
                return array( 'files' => count( $changed ), 'references' => $reference_count, 'filename' => basename( $meta['file'] ), 'url' => $new_url, 'warning' => $warning, 'attachments' => array_keys( $members ), 'before' => $identities );
            }
            return count( $changed );
        } catch ( \Throwable $error ) {
            $restored = true;
            $database_restored = true;
            if ( $references ) {
                try { $database_restored = $references->rollback(); }
                catch ( \Throwable $ignored ) { $database_restored = false; }
                if ( ! $database_restored ) { $restored = false; }
            }
            if ( is_array( $before ) ) {
                foreach ( array_reverse( $changed ) as $relative ) {
                    $file = $before['files'][ $relative ];
                    try {
                        if ( 'rename' === $mode ) {
                            // If database state is uncertain, retain both URL targets for recovery.
                            if ( ! $database_restored ) { continue; }
                            $target = $targets[ $relative ];
                            if ( is_file( $target['target'] ) && hash_file( 'sha256', $target['target'] ) === $saved[ $relative ]['sha'] ) { wp_delete_file( $target['target'] ); }
                            if ( file_exists( $target['target'] ) ) { $restored = false; }
                        }
                        elseif ( $file['exists'] ) { self::publish( $saved[ $relative ]['backup'], $file['target'], $file['hash'] ); }
                        else { wp_delete_file( $file['target'] ); if ( file_exists( $file['target'] ) ) { $restored = false; } }
                    } catch ( \Throwable $ignored ) { $restored = false; }
                }
                foreach ( $removed as $relative ) {
                    $file = $before['files'][ $relative ];
                    try { self::publish( $saved[ $relative ]['backup'], $file['target'], $file['hash'] ); }
                    catch ( \Throwable $ignored ) { $restored = false; }
                }
                if ( $metadata_touched && ! $references ) {
                    if ( is_array( $before['backups'] ) ) {
                        update_post_meta( $id, '_wp_attachment_backup_sizes', wp_slash( $before['backups'] ) );
                        if ( get_post_meta( $id, '_wp_attachment_backup_sizes', true ) !== $before['backups'] ) { $restored = false; }
                    }
                    update_post_meta( $id, '_wp_attachment_metadata', wp_slash( $before['meta'] ) );
                    if ( get_post_meta( $id, '_wp_attachment_metadata', true ) !== $before['meta'] ) { $restored = false; }
                    foreach ( $before['optimized']['raw'] as $key => $raw ) {
                        $value = is_serialized( $raw ) ? @unserialize( $raw, array( 'allowed_classes' => false ) ) : $raw;
                        update_post_meta( $id, $key, wp_slash( $value ) );
                        if ( get_post_meta( $id, $key, true ) !== $value ) { $restored = false; }
                    }
                }
                if ( $record_touched && ! $references ) {
                    if ( '' === $before['record'] ) { delete_post_meta( $id, '_isc_last_replaced' ); }
                    else { update_post_meta( $id, '_isc_last_replaced', wp_slash( $before['record'] ) ); }
                    if ( get_post_meta( $id, '_isc_last_replaced', true ) !== $before['record'] ) { $restored = false; }
                }
                if ( $transaction_started ) {
                    foreach ( array_keys( $members ) as $member_id ) {
                        try { clean_post_cache( $member_id ); }
                        catch ( \Throwable $ignored ) { $restored = false; }
                    }
                }
            }
            $keep = ! $restored;
            $message = $error instanceof \RuntimeException ? $error->getMessage() : 'Image update failed. Check the server environment.';
            if ( $keep ) { $message = 'The update is incomplete and automatic recovery failed. Stop further changes and ask an administrator to restore the backups from ' . basename( $work ) . ' in the PHP temporary directory.'; }
            elseif ( $changed ) { $message .= ' The original images have been restored.'; }
            return new \WP_Error( 'isc_replace', $message );
        } finally {
            if ( $work && is_dir( $work ) && ! $keep ) {
                foreach ( glob( $work . '/*' ) as $temp ) { if ( is_file( $temp ) ) { wp_delete_file( $temp ); } }
                rmdir( $work );
            }
            if ( is_resource( $lock ) ) { flock( $lock, LOCK_UN ); fclose( $lock ); }
        }
    }
}
