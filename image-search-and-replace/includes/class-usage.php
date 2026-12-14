<?php
namespace ISC;
defined( 'ABSPATH' ) || exit;

/** Bounded stored-reference discovery. Never renders content, executes shortcodes or fetches URLs. */
final class Usage {
    const ENGINE = 3;
    const TEXT_BYTES = 2097152;
    private $targets = array();
    private $warnings = array();
    private $locations = array();
    private $visited = array();
    private $bytes = 0;
    private $nodes = 0;

    public function __construct( $id, array $urls ) {
        $map = array();
        foreach ( $urls as $url ) { if ( is_string( $url ) && $url ) { $map[ $url ] = $url . '.isc-reference-match'; } }
        $this->targets[ (int) $id ] = new References( $map );
    }
    public static function multiple( array $targets ) {
        $scan = new self( 0, array() ); $scan->targets = array();
        foreach ( $targets as $id => $urls ) {
            $single = new self( $id, $urls ); $scan->targets[ (int) $id ] = $single->targets[ (int) $id ];
        }
        return $scan;
    }
    public static function eligible() {
        global $wpdb;
        $types = array_unique( array_merge( array_values( get_post_types( array( 'public' => true ) ) ), array( 'elementor_library', 'wp_block', 'sfhp_document' ) ) );
        $types = array_diff( $types, array( 'attachment' ) );
        return $wpdb->prepare( "(post_status IN ('publish','draft','pending','future','private') AND post_type IN (" . implode( ',', array_fill( 0, count( $types ), '%s' ) ) . '))', ...array_values( $types ) );
    }
    private function warn( $message ) { $this->warnings[ $message ] = true; }
    private function hit( $id, $location ) {
        if ( ! isset( $this->locations[ $id ] ) ) { $this->locations[ $id ] = array(); }
        if ( count( $this->locations[ $id ] ) < 100 ) { $this->locations[ $id ][ $location ] = true; }
        else { $this->warn( 'Some reference locations were omitted after the 100-location limit.' ); }
    }
    private function budget( $size, $label ) {
        if ( $size > self::TEXT_BYTES || $this->bytes + $size > 6291456 ) { $this->warn( $label . ': text exceeds the scan budget.' ); return false; }
        $this->bytes += $size; return true;
    }
    private function text( $text, $label ) {
        $decoded = html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
        foreach ( $this->targets as $id => $matcher ) { if ( $matcher->contains( $decoded ) ) { $this->hit( $id, $label . ' (image URL)' ); } }
        if ( preg_match_all( '/\bwp-image-([1-9][0-9]*)(?![0-9])/', $text, $matches ) ) {
            foreach ( $matches[1] as $id ) { if ( isset( $this->targets[ $id ] ) ) { $this->hit( $id, $label . ' (image class)' ); } }
        }
    }
    private function number( $value ) { return ( is_int( $value ) || is_string( $value ) ) && preg_match( '/^[1-9][0-9]*$/D', (string) $value ) ? (int) $value : 0; }
    private function ids( $value, $label ) {
        if ( is_array( $value ) ) {
            foreach ( array_slice( $value, 0, 1000 ) as $entry ) {
                if ( is_array( $entry ) ) { $entry = $entry['id'] ?? 0; }
                $id = $this->number( $entry );
                if ( isset( $this->targets[ $id ] ) ) { $this->hit( $id, $label . ' (image ID)' ); }
            }
            if ( count( $value ) > 1000 ) { $this->warn( $label . ': image list exceeds the scan budget.' ); }
        } else { $id = $this->number( $value ); if ( isset( $this->targets[ $id ] ) ) { $this->hit( $id, $label . ' (image ID)' ); } }
    }
    private function structured( $value, $label, $depth = 0 ) {
        if ( ! is_array( $value ) ) { return; }
        if ( $depth > 30 || ++$this->nodes > 10000 ) { $this->warn( $label . ': structured content exceeds the scan budget.' ); return; }
        foreach ( $value as $key => $entry ) {
            if ( $this->nodes > 10000 ) { break; }
            if ( is_object( $entry ) ) { $this->warn( $label . ': serialized objects are not scanned.' ); continue; }
            // Elementor image/gallery controls, never arbitrary numeric settings.
            if ( is_string( $key ) && preg_match( '/(?:^|_)(?:image|images|gallery|logo)(?:_|$)/', $key ) ) {
                $this->ids( is_array( $entry ) && isset( $entry['id'] ) ? $entry['id'] : $entry, $label . ' / ' . $key );
            }
            if ( 'template_id' === $key && $this->number( $entry ) ) { $this->document( $this->number( $entry ), $label . ' → template #' . $entry, $depth + 1, array( 'elementor_library' ) ); }
            if ( is_array( $entry ) ) { $this->structured( $entry, $label, $depth + 1 ); }
        }
    }
    /** Raw SQL bypasses WordPress's metadata unserialization; unwrap its storage layer safely. */
    private function elementor( $value, $label, $depth ) {
        $value = trim( $value );
        if ( is_serialized( $value ) ) {
            // Never load classes or run their wakeup methods. Invalid data is reported below.
            $raw = $value;
            $value = @unserialize( $raw, array( 'allowed_classes' => false, 'max_depth' => 512 ) );
            if ( false === $value && 'b:0;' !== $raw ) { $this->warn( $label . ': invalid or excessively nested serialized Elementor metadata; image-ID and template checks were skipped.' ); return; }
        }
        if ( is_string( $value ) ) {
            $value = trim( $value );
            if ( '' === $value ) { return; }
            // Elementor uses PHP's default JSON depth; traversal has its own tighter work budgets.
            $value = json_decode( $value, true, 512 );
            if ( JSON_ERROR_NONE !== json_last_error() ) { $this->warn( $label . ': invalid Elementor JSON (' . json_last_error_msg() . '); image-ID and template checks were skipped.' ); return; }
        }
        // Elementor normalizes empty metadata (including null/false) to an empty element list.
        if ( empty( $value ) ) { return; }
        if ( ! is_array( $value ) ) { $this->warn( $label . ': unsupported Elementor data type (' . gettype( $value ) . '); expected an element array. Image-ID and template checks were skipped.' ); return; }
        $this->structured( $value, $label, $depth );
    }
    private function blocks( $blocks, $label, $depth = 0 ) {
        if ( $depth > 30 ) { $this->warn( $label . ': block nesting exceeds the scan budget.' ); return; }
        foreach ( $blocks as $block ) {
            if ( ++$this->nodes > 10000 ) { $this->warn( $label . ': block count exceeds the scan budget.' ); break; }
            $name = $block['blockName'] ?? ''; $attrs = $block['attrs'] ?? array();
            if ( in_array( $name, array( 'core/image', 'core/cover', 'core/media-text' ), true ) ) { $this->ids( $attrs['id'] ?? $attrs['mediaId'] ?? 0, $label . ' / ' . $name ); }
            if ( 'core/gallery' === $name ) { $this->ids( $attrs['ids'] ?? array(), $label . ' / gallery' ); }
            if ( 'core/block' === $name && ! empty( $attrs['ref'] ) ) { $this->document( $this->number( $attrs['ref'] ), $label . ' → reusable block #' . $this->number( $attrs['ref'] ), $depth + 1, array( 'wp_block' ) ); }
            if ( ! empty( $block['innerBlocks'] ) ) { $this->blocks( $block['innerBlocks'], $label, $depth + 1 ); }
        }
    }
    private function content( $text, $label, $depth ) {
        $this->text( $text, $label );
        if ( false !== strpos( $text, '<!-- wp:' ) ) { $this->blocks( parse_blocks( $text ), $label, $depth ); }
        if ( preg_match_all( '/\[(gallery|elementor-template|sfhp_html_inline|sfhp_html|sfhp_html_page)\b([^\]]*)\]/i', $text, $matches, PREG_SET_ORDER ) ) {
            foreach ( array_slice( $matches, 0, 100 ) as $match ) {
                $attrs = shortcode_parse_atts( $match[2] ); if ( ! is_array( $attrs ) ) { continue; }
                $tag = strtolower( $match[1] );
                if ( 'gallery' === $tag ) { $this->ids( preg_split( '/\s*,\s*/', $attrs['ids'] ?? $attrs['include'] ?? '' ), $label . ' / gallery shortcode' ); }
                else {
                    $id = $this->number( $attrs['id'] ?? 0 );
                    if ( $id ) { $this->document( $id, $label . ' → ' . $tag . ' #' . $id, $depth + 1, array( 'elementor-template' === $tag ? 'elementor_library' : 'sfhp_document' ) ); }
                }
            }
            if ( count( $matches ) > 100 ) { $this->warn( $label . ': shortcode count exceeds the scan budget.' ); }
        }
    }
    private function document( $id, $label, $depth = 0, $types = null ) {
        global $wpdb;
        if ( ! $id || isset( $this->visited[ $id ] ) ) { return; }
        if ( $depth > 30 || count( $this->visited ) >= 20 ) { $this->warn( $label . ': embedded-document limit reached.' ); return; }
        $head = $wpdb->get_row( $wpdb->prepare( "SELECT post_type,post_status,OCTET_LENGTH(post_content) AS bytes,OCTET_LENGTH(post_excerpt) AS excerpt_bytes FROM {$wpdb->posts} WHERE ID=%d", $id ), ARRAY_A );
        if ( $wpdb->last_error ) { throw new \RuntimeException( 'Unable to read page content.' ); }
        if ( ! $head || ! in_array( $head['post_status'], array( 'publish', 'draft', 'pending', 'future', 'private' ), true ) || ( $types && ! in_array( $head['post_type'], $types, true ) ) ) { return; }
        if ( 'publish' !== $head['post_status'] && ! current_user_can( 'edit_post', $id ) ) { $this->warn( $label . ': content is not accessible with your permissions.' ); return; }
        $this->visited[ $id ] = true;
        if ( $this->budget( (int) $head['bytes'], $label ) ) {
            $content = $wpdb->get_var( $wpdb->prepare( "SELECT post_content FROM {$wpdb->posts} WHERE ID=%d", $id ) );
            if ( $wpdb->last_error ) { throw new \RuntimeException( 'Unable to read page content.' ); }
            $this->content( (string) $content, $label . ' / content', $depth );
        }
        if ( $head['excerpt_bytes'] && $this->budget( (int) $head['excerpt_bytes'], $label . ' / excerpt' ) ) {
            $excerpt = $wpdb->get_var( $wpdb->prepare( "SELECT post_excerpt FROM {$wpdb->posts} WHERE ID=%d", $id ) );
            if ( $wpdb->last_error ) { throw new \RuntimeException( 'Unable to read page excerpt.' ); }
            $this->content( (string) $excerpt, $label . ' / excerpt', $depth );
        }
        $metas = $wpdb->get_results( $wpdb->prepare( "SELECT meta_id,meta_key,OCTET_LENGTH(meta_value) AS bytes FROM {$wpdb->postmeta} WHERE post_id=%d ORDER BY meta_id LIMIT 201", $id ), ARRAY_A );
        if ( $wpdb->last_error ) { throw new \RuntimeException( 'Unable to read page metadata.' ); }
        if ( count( $metas ) > 200 ) { $this->warn( $label . ': metadata count exceeds the scan budget.' ); }
        // Fetch accepted values together, bounded before allocating their contents.
        $accepted = array(); $reserved = $this->bytes;
        foreach ( array_slice( $metas, 0, 200 ) as $meta ) {
            $where = $label . ' / ' . $meta['meta_key'];
            $size = (int) $meta['bytes'];
            if ( $size > self::TEXT_BYTES || $reserved + $size > 6291456 ) { $this->warn( $where . ': text exceeds the scan budget.' ); continue; }
            $reserved += $size; $accepted[ (int) $meta['meta_id'] ] = $meta;
        }
        $values = array();
        if ( $accepted ) {
            $ids = array_keys( $accepted );
            $values = $wpdb->get_results( $wpdb->prepare( "SELECT meta_id,meta_value FROM {$wpdb->postmeta} WHERE meta_id IN (" . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ') ORDER BY meta_id', ...$ids ), ARRAY_A );
            if ( $wpdb->last_error ) { throw new \RuntimeException( 'Unable to read page metadata.' ); }
        }
        foreach ( $values as $record ) {
            $meta = $accepted[ (int) $record['meta_id'] ]; $where = $label . ' / ' . $meta['meta_key'];
            if ( ! $this->budget( (int) $meta['bytes'], $where ) ) { continue; }
            $value = (string) $record['meta_value'];
            $this->text( $value, $where );
            if ( '_thumbnail_id' === $meta['meta_key'] ) { $this->ids( $value, $where ); }
            if ( '_elementor_data' === $meta['meta_key'] ) {
                $this->elementor( $value, $where, $depth );
            }
            // SFHP renders stored HTML literally; it does not execute nested shortcodes.
        }
    }
    public function batch( $cursor, $ceiling, $limit = 5 ) {
        global $wpdb;
        $limit = min( 10, max( 1, (int) $limit ) ); $deadline = microtime( true ) + 2;
        $where = self::eligible();
        $posts = $wpdb->get_results( $wpdb->prepare( "SELECT ID,post_type,post_status,post_title FROM {$wpdb->posts} WHERE $where AND ID>%d AND ID<=%d ORDER BY ID LIMIT %d", $cursor, $ceiling, $limit ), ARRAY_A );
        if ( $wpdb->last_error ) { throw new \RuntimeException( 'Unable to list pages for scanning.' ); }
        $rows = array(); $scanned = 0;
        foreach ( $posts as $post ) {
            if ( $scanned && microtime( true ) >= $deadline ) { break; }
            ++$scanned;
            $this->locations = array(); $this->visited = array(); $this->bytes = 0; $this->nodes = 0;
            $id = (int) $post['ID']; $cursor = $id;
            $this->document( $id, 'Document #' . $id );
            if ( ! $this->locations ) { continue; }
            $source = in_array( $post['post_type'], array( 'elementor_library', 'wp_block', 'sfhp_document' ), true );
            $unpublished = 'publish' !== $post['post_status'];
            foreach ( $this->locations as $image => $locations ) {
                $rows[] = array( 'image' => (int) $image, 'id' => $id, 'kind' => $source ? 'source' : ( $unpublished ? 'unpublished' : 'page' ), 'title' => $post['post_title'] ?: '(Untitled)', 'url' => $source || $unpublished ? get_edit_post_link( $id, 'raw' ) : get_permalink( $id ), 'locations' => array_keys( $locations ) );
            }
        }
        return array( 'rows' => $rows, 'cursor' => $cursor, 'scanned' => $scanned, 'complete' => $scanned === count( $posts ) && count( $posts ) < $limit, 'warnings' => array_keys( $this->warnings ) );
    }
}
