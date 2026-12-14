<?php
namespace ISC;
defined( 'ABSPATH' ) || exit;

final class Library {
    public static function term( $value ) {
        $value = trim( $value );
        if ( preg_match( '~^https?://~i', $value ) ) {
            $path = wp_parse_url( $value, PHP_URL_PATH );
            $value = is_string( $path ) ? basename( $path ) : $value;
        }
        return sanitize_text_field( rawurldecode( $value ) );
    }

    private static function predicate( $term, $state = 'all' ) {
        global $wpdb;
        $like = '%' . $wpdb->esc_like( self::term( $term ) ) . '%';
        $where = "p.post_type = 'attachment' AND p.post_status <> 'trash' AND p.post_mime_type LIKE 'image/%'";
        if ( '' !== self::term( $term ) ) {
            $where .= $wpdb->prepare(
                " AND (p.post_title LIKE %s OR p.post_excerpt LIKE %s OR p.post_content LIKE %s OR EXISTS
                (SELECT 1 FROM {$wpdb->postmeta} m WHERE m.post_id=p.ID AND m.meta_key IN ('_wp_attached_file','_wp_attachment_image_alt','_wp_attachment_metadata','_wp_attachment_backup_sizes') AND m.meta_value LIKE %s))",
                $like, $like, $like, $like
            );
        }
        if ( 'all' !== $state ) {
            $where .= ( 'pending' === $state ? ' AND NOT EXISTS' : ' AND EXISTS' ) . " (SELECT 1 FROM {$wpdb->postmeta} r WHERE r.post_id=p.ID AND r.meta_key='_isc_last_replaced')";
        }
        return $where;
    }

    public static function search( $term, $page = 1, $state = 'all' ) {
        global $wpdb;
        $where = self::predicate( $term, $state );
        // Search and saved-search batches share this prepared predicate.
        $total = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} p WHERE $where" );
        $pages = max( 1, (int) ceil( $total / 20 ) );
        $page = min( max( 1, (int) $page ), $pages );
        $ids = $wpdb->get_col( $wpdb->prepare( "SELECT p.ID FROM {$wpdb->posts} p WHERE $where ORDER BY p.ID DESC LIMIT %d OFFSET %d", 20, ( $page - 1 ) * 20 ) );
        return compact( 'ids', 'total', 'pages', 'page' );
    }

    public static function matching( $term, $cursor, $ceiling, $limit = 50 ) {
        global $wpdb;
        if ( '' === self::term( $term ) ) { throw new \RuntimeException( 'Enter a keyword before searching.' ); }
        $where = self::predicate( $term );
        $ids = $wpdb->get_col( $wpdb->prepare( "SELECT p.ID FROM {$wpdb->posts} p WHERE $where AND p.ID>%d AND p.ID<=%d ORDER BY p.ID LIMIT %d", $cursor, $ceiling, $limit ) );
        if ( $wpdb->last_error ) { throw new \RuntimeException( 'Image search could not be completed.' ); }
        return array_map( 'intval', $ids );
    }

    /** Lightweight saved identity; never renders content or reads image bytes. */
    public static function identity( $id ) {
        $post = get_post( $id );
        if ( ! $post || 'attachment' !== $post->post_type || 'trash' === $post->post_status || 0 !== strpos( $post->post_mime_type, 'image/' ) ) { return null; }
        $url = wp_get_attachment_url( $id );
        $file = get_post_meta( $id, '_wp_attached_file', true );
        $meta = wp_get_attachment_metadata( $id );
        $backups = get_post_meta( $id, '_wp_attachment_backup_sizes', true );
        $urls = $url ? array( $url ) : array();
        $dir = $url ? substr( $url, 0, strrpos( $url, '/' ) + 1 ) : '';
        $variants = is_array( $meta ) && ! empty( $meta['sizes'] ) ? $meta['sizes'] : array();
        if ( is_array( $backups ) ) { $variants = array_merge( $variants, $backups ); }
        if ( is_array( $meta ) && ! empty( $meta['original_image'] ) ) { $variants[] = array( 'file' => $meta['original_image'] ); }
        foreach ( $variants as $variant ) {
            if ( $dir && is_array( $variant ) && ! empty( $variant['file'] ) && is_string( $variant['file'] ) ) { $urls[] = $dir . basename( $variant['file'] ); }
        }
        global $wpdb;
        $optimized_values = $wpdb->get_col( $wpdb->prepare( "SELECT meta_value FROM {$wpdb->postmeta} WHERE post_id=%d AND meta_key='quickwebp_data'", $id ) );
        if ( $wpdb->last_error ) { throw new \RuntimeException( 'Unable to read optimized image usage.' ); }
        $optimized_raw = 1 === count( $optimized_values ) ? $optimized_values[0] : '';
        $optimized = is_serialized( $optimized_raw ) ? @unserialize( $optimized_raw, array( 'allowed_classes' => false ) ) : array();
        $uploads = wp_upload_dir( null, false );
        $prefix = trailingslashit( wp_normalize_path( $uploads['basedir'] ) );
        foreach ( is_array( $optimized ) ? $optimized : array() as $entry ) {
            if ( ! is_array( $entry ) || ! isset( $entry['path'] ) || ! is_string( $entry['path'] ) || 0 !== strpos( $entry['path'], $prefix ) ) { continue; }
            $relative = substr( $entry['path'], strlen( $prefix ) );
            if ( '' !== $relative && ! preg_match( '~[\x00-\x1f\\\\:]|^/|//|(?:^|/)\.{1,2}(?:/|$)~', $relative ) ) { $urls[] = trailingslashit( $uploads['baseurl'] ) . $relative; }
        }
        $record = get_post_meta( $id, '_isc_last_replaced', true );
        $record = is_array( $record ) ? $record : array();
        return array( 'id' => (int) $id, 'name' => basename( (string) $file ), 'url' => (string) $url, 'urls' => array_values( array_unique( $urls ) ), 'record' => $record,
            'revision' => hash( 'sha256', serialize( array( $file, $url, $meta, $backups, $record ) ) ) );
    }
}
