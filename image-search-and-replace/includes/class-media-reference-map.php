<?php
namespace ISC;
defined( 'ABSPATH' ) || exit;

/** Typed, side-effect-free media transforms used only by References. */
final class Media_Reference_Map {
    public $source;
    public $source_ids;
    public $target;
    public $warnings = array();
    public $fallbacks = array();
    public $urls = array();
    private $dimensions = array();
    private $full;
    private $nodes = 0;

    public function __construct( $source, $target, $old, $new ) {
        $this->source = $source; $this->source_ids = array( $source ); $this->target = $target;
        $this->full = array( $new['meta']['width'], $new['meta']['height'] );
        $dir = dirname( $new['relative'] ); $dir = '.' === $dir ? '' : $dir . '/';
        $old_dir = dirname( $old['relative'] ); $old_dir = '.' === $old_dir ? '' : $old_dir . '/';
        foreach ( $old['files'] as $relative => $file ) {
            $to = $new['relative'];
            if ( $relative !== $old['relative'] ) {
                $matched = false;
                foreach ( $old['meta']['sizes'] ?? array() as $name => $size ) {
                    if ( $old_dir . $size['file'] === $relative && isset( $new['meta']['sizes'][ $name ] ) ) {
                        $candidate = $dir . $new['meta']['sizes'][ $name ]['file'];
                        if ( isset( $new['files'][ $candidate ] ) && $new['files'][ $candidate ]['exists'] ) { $to = $candidate; $matched = true; break; }
                    }
                }
                if ( ! $matched ) { $this->fallbacks[] = basename( $relative ); }
            }
            $url = trailingslashit( $new['baseurl'] ) . $to;
            $dims = $new['files'][ $to ];
            $this->dimensions[ $url ] = array( $dims['width'], $dims['height'] );
            $this->urls[ trailingslashit( $old['baseurl'] ) . $relative ] = $url;
            $this->urls[ substr( $old['url'], 0, strrpos( $old['url'], '/' ) + 1 ) . basename( $relative ) ] = $url;
        }
        foreach ( array( 'thumb', 'source_image', 'animated_video', 'animated_video_poster' ) as $key ) {
            if ( empty( $old['meta'][ $key ] ) ) { continue; }
            $name = $old['meta'][ $key ];
            if ( ! is_string( $name ) || basename( $name ) !== $name ) { throw new \RuntimeException( 'Unsafe companion image reference.' ); }
            Replacer::path( $old_dir . $name, $old['root'] );
            $this->urls[ trailingslashit( $old['baseurl'] ) . $old_dir . $name ] = $new['url'];
            $this->fallbacks[] = $name;
        }
    }
    public static function for_family( $source, $target, $members, $new ) {
        $map = new self( $source, $target, $members[ $source ], $new );
        foreach ( $members as $id => $old ) {
            if ( $id === $source ) { continue; }
            $peer = new self( $id, $target, $old, $new );
            foreach ( $peer->urls as $url => $to ) {
                if ( isset( $map->urls[ $url ] ) && $map->urls[ $url ] !== $to ) { throw new \RuntimeException( 'Shared images map the same file to different target sizes. Resolve their metadata before replacement.' ); }
                $map->urls[ $url ] = $to;
            }
            $map->dimensions += $peer->dimensions;
            $map->fallbacks = array_values( array_unique( array_merge( $map->fallbacks, $peer->fallbacks ) ) );
        }
        $map->source_ids = array_keys( $members ); sort( $map->source_ids, SORT_NUMERIC );
        return $map;
    }
    private function id( $value ) { return ( is_int( $value ) || is_string( $value ) ) && in_array( (string) $value, array_map( 'strval', $this->source_ids ), true ); }
    private function id_pattern() { return '(?:' . implode( '|', $this->source_ids ) . ')'; }
    /** SQL callers pass one literal, preserving ICU candidate-search performance. */
    public function candidate_pattern( $lookaround = true, $source = null ) {
        $id = null === $source ? $this->id_pattern() : (string) (int) $source;
        return $lookaround ? '(?<![A-Za-z0-9_])' . $id . '(?![A-Za-z0-9_])' : '(^|[^A-Za-z0-9_])' . $id . '([^A-Za-z0-9_]|$)';
    }
    private function replace_id( $value ) { return $this->id( $value ) ? ( is_string( $value ) ? (string) $this->target : $this->target ) : $value; }
    private function warn( $text ) { $this->warnings[ $text ] = $text; }

    private function tree( $value, $image = false, $depth = 0 ) {
        if ( ++$this->nodes > 100000 || $depth > 64 ) { throw new \RuntimeException( 'Media reference structure exceeds processing limits.' ); }
        if ( is_object( $value ) ) { throw new \RuntimeException( 'Object-valued media references cannot be rewritten safely.' ); }
        if ( ! is_array( $value ) ) { return $image ? $this->replace_id( $value ) : $value; }
        foreach ( $value as $key => &$child ) {
            $known = is_string( $key ) && is_array( $child ) && preg_match( '/(?:^|_)(?:image|images|gallery|logo)(?:_|$)/', $key ) && ( array_key_exists( 'id', $child ) || array_keys( $child ) === range( 0, count( $child ) - 1 ) );
            if ( $image && 'id' === $key ) { $child = $this->replace_id( $child ); }
            elseif ( $image && is_int( $key ) ) { $child = $this->tree( $child, true, $depth + 1 ); }
            else { $child = $this->tree( $child, (bool) $known, $depth + 1 ); }
        }
        unset( $child );
        return $value;
    }

    private function text( $text, $url_transform ) {
        $text = preg_replace_callback( '/<!--\s+wp:(image|cover|media-text|gallery)\s+(\{.*?\})(\s*\/)?\s*-->/s', function( $m ) {
            $attrs = json_decode( $m[2], true, 64 );
            if ( ! is_array( $attrs ) ) { throw new \RuntimeException( 'A media block has invalid attributes. Repair it before replacement.' ); }
            $before = $attrs;
            $key = 'media-text' === $m[1] ? 'mediaId' : 'id';
            if ( isset( $attrs[ $key ] ) ) { $attrs[ $key ] = $this->replace_id( $attrs[ $key ] ); }
            if ( 'gallery' === $m[1] && isset( $attrs['ids'] ) && is_array( $attrs['ids'] ) ) { $attrs['ids'] = array_map( array( $this, 'replace_id' ), $attrs['ids'] ); }
            if ( $attrs === $before ) { return $m[0]; }
            if ( isset( $attrs['width'] ) && is_numeric( $attrs['width'] ) ) { $attrs['width'] = $this->full[0]; }
            if ( isset( $attrs['height'] ) && is_numeric( $attrs['height'] ) ) { $attrs['height'] = $this->full[1]; }
            return str_replace( $m[2], wp_json_encode( $attrs, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ), $m[0] );
        }, $text );
        $text = preg_replace_callback( '/\[gallery\b[^\]]*\]/i', function( $m ) {
            return preg_replace_callback( '/\b(ids|include)\s*=\s*(["\x27])([0-9,\s]+)\2/i', function( $a ) {
                return $a[1] . '=' . $a[2] . preg_replace( '/(?<!\d)' . $this->id_pattern() . '(?!\d)/', (string) $this->target, $a[3] ) . $a[2];
            }, $m[0] );
        }, $text );
        $text = preg_replace_callback( '/<[^>]+>/s', function( $tag ) use ( $url_transform ) {
            // Classes identify core media only; prose and other numeric IDs stay untouched.
            $html = preg_replace_callback( '/\bclass\s*=\s*(["\x27])(.*?)\1/s', function( $a ) {
                return 'class=' . $a[1] . preg_replace( '/(?<!\S)wp-image-' . $this->id_pattern() . '(?=$|\s)/', 'wp-image-' . $this->target, $a[2] ) . $a[1];
            }, $tag[0] );
            if ( ! preg_match( '/^<img\b/i', $html ) ) { return $html; }
            $dims = null;
            $html = preg_replace_callback( '/\b(src|srcset)\s*=\s*(["\x27])(.*?)\2/s', function( $a ) use ( $url_transform, &$dims ) {
                $value = html_entity_decode( $a[3], ENT_QUOTES, 'UTF-8' );
                if ( 'src' === strtolower( $a[1] ) ) {
                    $new = $url_transform( $value );
                    if ( $new === $value ) { return $a[0]; }
                    $dims = $this->url_dimensions( $new );
                    return $a[1] . '=' . $a[2] . esc_attr( $new ) . $a[2];
                }
                $parts = array(); $changed = false;
                foreach ( explode( ',', $value ) as $part ) {
                    if ( ! preg_match( '/^\s*(\S+)(?:\s+([0-9.]+)([wx]))?\s*$/', $part, $p ) ) { throw new \RuntimeException( 'A media srcset cannot be updated safely.' ); }
                    $new = $url_transform( $p[1] );
                    if ( $new !== $p[1] ) {
                        $changed = true; $size = $this->url_dimensions( $new );
                        // Density descriptors depend on layout pixels; fall back to src only.
                        if ( isset( $p[3] ) && 'x' === $p[3] ) { return ''; }
                        $part = $new . ( isset( $p[3] ) ? ' ' . $size[0] . 'w' : '' );
                    }
                    $parts[ trim( $part ) ] = true;
                }
                return $changed ? $a[1] . '=' . $a[2] . esc_attr( implode( ', ', array_keys( $parts ) ) ) . $a[2] : $a[0];
            }, $html );
            if ( $dims ) {
                $html = preg_replace_callback( '/\b(width|height)\s*=\s*(["\x27])\d+\2/i', function( $a ) use ( $dims ) { return $a[1] . '=' . $a[2] . $dims[ 'width' === strtolower( $a[1] ) ? 0 : 1 ] . $a[2]; }, $html );
            }
            return $html;
        }, $text );
        if ( preg_match( '/<!--\s*wp:[^>]*?(?<![0-9])' . $this->id_pattern() . '(?![0-9])[^>]*-->|\[[a-z][^\]]*\b(?:id|ids|include)\s*=\s*["\x27][^"\x27]*\b' . $this->id_pattern() . '\b/i', $text ) ) {
            $this->warn( 'Unclassified block or shortcode ID remains. Keep the original or update this content before deletion.' );
        }
        return $url_transform( $text );
    }
    private function url_dimensions( $url ) {
        $path = rawurldecode( wp_parse_url( $url, PHP_URL_PATH ) );
        foreach ( $this->dimensions as $known => $dims ) { if ( rawurldecode( wp_parse_url( $known, PHP_URL_PATH ) ) === $path ) { return $dims; } }
        return $this->full;
    }

    public function transform( $value, $key, $cache, $url_transform ) {
        $this->nodes = 0;
        if ( '_thumbnail_id' === $key && $this->id( $value ) ) { return (string) $this->target; }
        $serialized = is_serialized( $value );
        if ( $serialized ) {
            $decoded = @unserialize( $value, array( 'allowed_classes' => false, 'max_depth' => 64 ) );
            if ( false === $decoded && 'b:0;' !== $value ) { throw new \RuntimeException( 'Invalid serialized media reference.' ); }
            $next = $this->structured( $decoded, '_elementor_data' === $key, $url_transform );
            $new = $next === $decoded ? $value : serialize( $next );
        } elseif ( '_elementor_data' === $key ) {
            $new = $this->elementor( $value, $url_transform );
        } elseif ( preg_match( '/^\s*(?:\{|\[\s*[\[{"0-9])/', $value ) ) {
            $decoded = json_decode( $value, true, 64 );
            if ( ! is_array( $decoded ) || JSON_ERROR_NONE !== json_last_error() ) { throw new \RuntimeException( 'A structured media reference contains invalid JSON.' ); }
            $next = $this->structured( $decoded, false, $url_transform );
            $new = $next === $decoded ? $value : wp_json_encode( $next, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
        } else { $new = $this->text( $value, $url_transform ); }
        // Unknown ID-only metadata is never silently considered safe to delete.
        if ( in_array( $cache, array( 'post_meta', 'options', 'term_meta', 'user_meta', 'comment_meta' ), true ) && preg_match( '/' . $this->candidate_pattern() . '/', $new ) ) {
            $this->warn( 'Unclassified ID candidate in ' . $cache . ( $key ? ' / ' . $key : '' ) . '. Review this field before deleting the original.' );
        }
        return $new;
    }
    private function elementor( $value, $url_transform ) {
        if ( '' === trim( $value ) ) { return $value; }
        $data = json_decode( $value, true, 64 );
        if ( ! is_array( $data ) || JSON_ERROR_NONE !== json_last_error() ) { throw new \RuntimeException( 'Elementor data could not be decoded. Repair it before replacement.' ); }
        $next = $this->tree( $data );
        $next = $this->structured( $next, false, $url_transform );
        return $next === $data ? $value : wp_json_encode( $next, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
    }
    private function structured( $value, $elementor, $url_transform, $depth = 0 ) {
        if ( ++$this->nodes > 100000 || $depth > 64 || is_object( $value ) ) { throw new \RuntimeException( 'Unsupported or oversized structured media reference.' ); }
        if ( is_array( $value ) ) {
            if ( $elementor ) { $value = $this->tree( $value ); }
            foreach ( $value as &$child ) { $child = $this->structured( $child, false, $url_transform, $depth + 1 ); } unset( $child );
        } elseif ( is_string( $value ) ) { $value = $elementor ? $this->elementor( $value, $url_transform ) : $this->text( $value, $url_transform ); }
        return $value;
    }
}
