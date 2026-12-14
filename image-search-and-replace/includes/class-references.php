<?php
namespace ISC;
defined( 'ABSPATH' ) || exit;

/** Exact URL rewriting and the database participant of a rename operation. */
final class References {
    private $map = array();
    private $patterns = array();
    private $needles = array();
    private $rows = array();
    private $active = false;
    private $tokens = 0;
    private $media;

    public function __construct( array $urls, $media = null ) {
        $this->media = $media;
        foreach ( $urls as $old => $new ) {
            foreach ( array( false, true ) as $encoded ) {
                $a = $encoded ? self::encoded_url( $old ) : rawurldecode( $old );
                $b = $encoded ? self::encoded_url( $new ) : rawurldecode( $new );
                $pairs = array( $a => $b );
                if ( preg_match( '~^https?://~', $a ) ) {
                    $tail_a = preg_replace( '~^https?:~', '', $a );
                    $tail_b = preg_replace( '~^https?:~', '', $b );
                    $pairs[ $tail_a ] = $tail_b;
                    $pairs[ 'http:' . $tail_a ] = 'http:' . $tail_b;
                    $pairs[ 'https:' . $tail_a ] = 'https:' . $tail_b;
                    $pairs[ wp_parse_url( $a, PHP_URL_PATH ) ] = wp_parse_url( $b, PHP_URL_PATH );
                }
                foreach ( $pairs as $search => $replace ) {
                    if ( ! is_string( $search ) || strlen( $search ) < 2 || $search === $replace ) { continue; }
                    $this->add( $search, $replace );
                    foreach ( array( 0, JSON_UNESCAPED_UNICODE, JSON_UNESCAPED_SLASHES ) as $flags ) {
                        $this->add( substr( wp_json_encode( $search, $flags ), 1, -1 ), substr( wp_json_encode( $replace, $flags ), 1, -1 ) );
                    }
                    $basename = basename( wp_parse_url( $search, PHP_URL_PATH ) ?: $search );
                    $this->needles[ $basename ] = true;
                    $this->needles[ substr( wp_json_encode( $basename ), 1, -1 ) ] = true;
                }
            }
        }
        uksort( $this->map, function( $a, $b ) { return strlen( $b ) - strlen( $a ); } );
        // PCRE limits compiled pattern size. Keep URL variants/aliases in small
        // groups; an unusually long single URL remains a standalone pattern.
        $alternatives = array(); $bytes = 0;
        foreach ( array_keys( $this->map ) as $key ) {
            $quoted = preg_quote( $key, '~' );
            if ( $alternatives && $bytes + strlen( $quoted ) + 1 > 8192 ) {
                $this->patterns[] = self::pattern( $alternatives );
                $alternatives = array(); $bytes = 0;
            }
            $alternatives[] = $quoted; $bytes += strlen( $quoted ) + 1;
        }
        if ( $alternatives ) { $this->patterns[] = self::pattern( $alternatives ); }
    }

    private static function pattern( array $alternatives ) {
        // Do not rewrite a matching path inside another host or a similarly named file.
        return '~(?<![A-Za-z0-9_./%:\\-])(?:' . implode( '|', $alternatives ) . ')(?=$|[?&#\\s"\x27<>),;\\]\\}\\\\])~';
    }

    private function add( $old, $new ) {
        if ( isset( $this->map[ $old ] ) && $this->map[ $old ] !== $new ) {
            // An ASCII source can share raw, JSON and URL-encoded aliases while
            // a Unicode target differs in spelling. Keep the first equivalent URL.
            $current = json_decode( '"' . $this->map[ $old ] . '"' );
            $candidate = json_decode( '"' . $new . '"' );
            if ( is_string( $current ) && is_string( $candidate ) && rawurldecode( $current ) === rawurldecode( $candidate ) ) { return; }
            throw new \RuntimeException( 'Image URL mappings conflict. Renaming stopped.' );
        }
        $this->map[ $old ] = $new;
    }

    private static function encoded_url( $url ) {
        $path = wp_parse_url( $url, PHP_URL_PATH );
        if ( ! is_string( $path ) ) { return $url; }
        $encoded = implode( '/', array_map( 'rawurlencode', explode( '/', rawurldecode( $path ) ) ) );
        return str_replace( $path, $encoded, $url );
    }

    /** Read-only matching for usage discovery; does not plan or write database rows. */
    public function contains( $value ) {
        if ( ! is_string( $value ) ) { return false; }
        foreach ( $this->patterns as $pattern ) {
            if ( null !== $this->next_match( $pattern, $value, 0 ) ) { return true; }
        }
        return false;
    }

    private function next_match( $pattern, $value, $offset ) {
        $found = preg_match( $pattern, $value, $match, PREG_OFFSET_CAPTURE, $offset );
        if ( false === $found ) {
            $code = preg_last_error();
            // Fixed diagnostics work on PHP 7.4 and never include source data.
            $reasons = array(
                PREG_INTERNAL_ERROR => 'pattern compilation or internal error',
                PREG_BACKTRACK_LIMIT_ERROR => 'backtrack limit reached',
                PREG_RECURSION_LIMIT_ERROR => 'recursion limit reached',
                PREG_BAD_UTF8_ERROR => 'invalid UTF-8',
                PREG_BAD_UTF8_OFFSET_ERROR => 'invalid UTF-8 offset',
                PREG_JIT_STACKLIMIT_ERROR => 'JIT stack limit reached',
            );
            $reason = $reasons[ $code ] ?? 'unknown matching error';
            throw new \RuntimeException( 'Reference URL matching failed (PCRE ' . $code . ': ' . $reason . '). No data has been written.' );
        }
        return $found ? $match[0] : null;
    }

    private function plain( $value ) {
        if ( ! $this->map ) { return $value; }
        $matches = array(); $offset = 0; $result = '';
        // Merge next matches against the ORIGINAL bytes, preserving leftmost /
        // longest precedence across groups. Never re-match replacement output.
        while ( true ) {
            $next = null;
            foreach ( $this->patterns as $index => $pattern ) {
                if ( ! array_key_exists( $index, $matches ) || ( null !== $matches[ $index ] && $matches[ $index ][1] < $offset ) ) {
                    $matches[ $index ] = $this->next_match( $pattern, $value, $offset );
                }
                $match = $matches[ $index ];
                if ( null !== $match && ( null === $next || $match[1] < $next[1] || ( $match[1] === $next[1] && strlen( $match[0] ) > strlen( $next[0] ) ) ) ) { $next = $match; }
            }
            if ( null === $next ) { return $result . substr( $value, $offset ); }
            $result .= substr( $value, $offset, $next[1] - $offset ) . $this->map[ $next[0] ];
            $offset = $next[1] + strlen( $next[0] );
        }
    }

    public function transform( $value, $depth = 0 ) {
        if ( $depth > 64 ) { throw new \RuntimeException( 'Reference data is nested too deeply. Update stopped.' ); }
        if ( $this->plain( $value ) === $value ) { return $value; }
        if ( is_serialized( $value ) || preg_match( '/^(?:a|O|C|s):\d+:/', $value ) ) {
            $pos = 0;
            $this->tokens = 0;
            $result = $this->serialized( $value, $pos, $depth + 1 );
            if ( $pos !== strlen( $value ) ) { throw new \RuntimeException( 'A reference contains serialized data that cannot be updated safely.' ); }
            return $result;
        }
        return $this->plain( $value );
    }

    /** Parse serialization tokens without instantiating objects or executing wakeup methods. */
    private function serialized( $data, &$pos, $depth ) {
        if ( $depth > 64 || ++$this->tokens > 100000 ) { throw new \RuntimeException( 'Serialized reference data exceeds safe processing limits.' ); }
        $rest = substr( $data, $pos );
        if ( preg_match( '/^(?:N;|b:[01];|[iRr]:-?[0-9]+;|d:(?:-?INF|NAN|[-+0-9.eE]+);)/', $rest, $m ) ) { $pos += strlen( $m[0] ); return $m[0]; }
        if ( preg_match( '/^s:(\d+):"/', $rest, $m ) ) {
            $length = (int) $m[1];
            $pos += strlen( $m[0] );
            $text = substr( $data, $pos, $length );
            $pos += $length;
            if ( strlen( $text ) !== $length || substr( $data, $pos, 2 ) !== '";' ) { throw new \RuntimeException( 'A serialized string has an invalid length. Update stopped.' ); }
            $pos += 2;
            $text = $this->transform( $text, $depth + 1 );
            return 's:' . strlen( $text ) . ':"' . $text . '";';
        }
        if ( preg_match( '/^a:(\d+):\{/', $rest, $m ) || preg_match( '/^O:(\d+):"([^"\x00]*)":(\d+):\{/', $rest, $m ) ) {
            $object = 'O' === $rest[0];
            if ( $object && (int) $m[1] !== strlen( $m[2] ) ) { throw new \RuntimeException( 'A serialized object name has an invalid length.' ); }
            $count = (int) $m[ $object ? 3 : 1 ];
            if ( $count > 50000 ) { throw new \RuntimeException( 'Serialized reference data contains too many entries.' ); }
            $pos += strlen( $m[0] );
            $result = $m[0];
            $keys = array();
            for ( $i = 0; $i < $count; ++$i ) {
                $key = $this->serialized( $data, $pos, $depth + 1 );
                if ( isset( $keys[ $key ] ) ) { throw new \RuntimeException( 'Renaming would create duplicate data keys. Update stopped.' ); }
                $keys[ $key ] = true;
                $result .= $key . $this->serialized( $data, $pos, $depth + 1 );
            }
            if ( substr( $data, $pos, 1 ) !== '}' ) { throw new \RuntimeException( 'Serialized reference data is incomplete.' ); }
            ++$pos;
            return $result . '}';
        }
        // Opaque custom-serialized objects cannot be rewritten safely. Preserve unchanged tokens.
        if ( preg_match( '/^C:(\d+):"([^"\x00]*)":(\d+):\{/', $rest, $m ) ) {
            $size = strlen( $m[0] ) + (int) $m[3] + 1;
            $token = substr( $data, $pos, $size );
            if ( strlen( $token ) === $size && '}' === substr( $token, -1 ) && $this->plain( $token ) === $token ) { $pos += $size; return $token; }
        }
        if ( preg_match( '/^E:(\d+):"([^"\x00]*)";/', $rest, $m ) && (int) $m[1] === strlen( $m[2] ) && $this->plain( $m[0] ) === $m[0] ) { $pos += strlen( $m[0] ); return $m[0]; }
        throw new \RuntimeException( 'A reference contains unsupported or damaged serialized data. No images have been changed.' );
    }

    private function tables() {
        global $wpdb;
        $tables = array(
            array( $wpdb->posts, 'ID', 'post_content', 'ID', 'post' ),
            array( $wpdb->posts, 'ID', 'post_excerpt', 'ID', 'post' ),
            array( $wpdb->postmeta, 'meta_id', 'meta_value', 'post_id', 'post_meta' ),
            array( $wpdb->options, 'option_id', 'option_value', 'option_name', 'options' ),
            array( $wpdb->termmeta, 'meta_id', 'meta_value', 'term_id', 'term_meta' ),
            array( $wpdb->commentmeta, 'meta_id', 'meta_value', 'comment_id', 'comment_meta' ),
            array( $wpdb->comments, 'comment_ID', 'comment_content', 'comment_ID', 'comment' ),
            array( $wpdb->term_taxonomy, 'term_taxonomy_id', 'description', 'term_id', 'term' ),
        );
        if ( ! is_multisite() ) { $tables[] = array( $wpdb->usermeta, 'umeta_id', 'meta_value', 'user_id', 'user_meta' ); }
        return $tables;
    }

    /** Necessary guards per spelling group; every exact LIKE remains authoritative. */
    private function filename_condition( $field ) {
        global $wpdb;
        $groups = array();
        foreach ( array_keys( $this->needles ) as $needle ) { $groups[ substr( $needle, 0, 12 ) ][] = $needle; }
        $conditions = array();
        foreach ( $groups as $needles ) {
            $prefix = count( $needles ) > 1 ? $needles[0] : '';
            $exact = array();
            foreach ( $needles as $needle ) {
                $length = min( strlen( $prefix ), strlen( $needle ) ); $i = 0;
                while ( $i < $length && $prefix[ $i ] === $needle[ $i ] ) { ++$i; }
                $prefix = substr( $prefix, 0, $i );
                $exact[] = $wpdb->prepare( "`$field` LIKE %s", '%' . $wpdb->esc_like( $needle ) . '%' );
            }
            $condition = '(' . implode( ' OR ', $exact ) . ')';
            // Raw Unicode, JSON escapes and percent-encoded paths need separate
            // guards. A single global prefix is empty for these equivalent forms.
            if ( strlen( $prefix ) >= 12 && preg_match( '//u', $prefix ) ) {
                $condition = $wpdb->prepare( "CASE WHEN `$field` LIKE %s THEN ", '%' . $wpdb->esc_like( $prefix ) . '%' ) . $condition . ' ELSE 0 END';
            }
            $conditions[] = '(' . $condition . ')';
        }
        return implode( ' OR ', $conditions );
    }

    public function plan( $attachment_id, $managed_ids = array() ) {
        global $wpdb;
        $managed = implode( ',', array_unique( array_merge( array( (int) $attachment_id ), array_map( 'intval', $managed_ids ) ) ) );
        $bytes = 0; $candidates = 0; $scanned_bytes = 0; $started = microtime( true );
        $byte_limit = $this->media ? 134217728 : 33554432;
        $limit = $this->media ? 5 : 200;
        // ICU's default time limit can reject large fields with a leading alternation.
        // Fixed lookarounds preserve the same token boundaries while allowing a literal search.
        $lookaround = false !== stripos( $wpdb->db_server_info(), 'MariaDB' ) || version_compare( $wpdb->db_version(), '8.0.4', '>=' );
        $this->rows = array();
        foreach ( $this->tables() as $definition ) {
            list( $table, $pk, $field, $owner, $cache ) = $definition;
            $cursor = 0;
            $where = array();
            $filenames = $this->filename_condition( $field );
            if ( '' !== $filenames ) { $where[] = '(' . $filenames . ')'; }
            if ( $this->media ) { foreach ( $this->media->source_ids as $source_id ) { $where[] = $wpdb->prepare( "(`$field` LIKE %s AND `$field` REGEXP %s)", '%' . $source_id . '%', $this->media->candidate_pattern( $lookaround, $source_id ) ); } }
            if ( ! $where ) { continue; }
            $condition = '(' . implode( ' OR ', $where ) . ')';
            if ( 'post_meta' === $cache ) { $condition .= " AND NOT (post_id IN ($managed) AND meta_key IN ('_wp_attached_file','_wp_attachment_metadata','_wp_attachment_backup_sizes','_isc_last_replaced','quickwebp_data','quickwebp_already_optimized'))"; }
            if ( $this->media && 'post_meta' === $cache ) { $condition .= " AND meta_key NOT IN ('_wp_attached_file','_wp_attachment_metadata','_wp_attachment_backup_sizes','_isc_last_replaced','_edit_lock','_edit_last')"; }
            if ( $this->media && 'post_meta' === $cache ) { $condition .= " AND post_id NOT IN ($managed)"; }
            if ( $this->media && 'post' === $cache ) { $condition .= " AND ID NOT IN ($managed)"; }
            if ( 'options' === $cache ) { $condition .= " AND LEFT(option_name,10) <> 'isc_media_'"; }
            $extra = 'post_meta' === $cache ? ', meta_key AS context_key' : ( 'options' === $cache ? ', option_name AS context_key' : " , '' AS context_key" );
            if ( 'options' === $cache ) { $condition .= " AND LEFT(option_name,11) <> '_transient_' AND LEFT(option_name,16) <> '_site_transient_'"; }
            $select_value = $this->media ? "IF(OCTET_LENGTH(`$field`)>2097152,NULL,`$field`)" : "`$field`";
            if ( $this->media ) { $extra .= ", OCTET_LENGTH(`$field`) AS value_bytes"; }
            do {
                if ( $this->media && microtime( true ) - $started > 15 ) { throw new \RuntimeException( "Reference review exceeded 15 seconds while scanning $table.$field after row $cursor. No changes were made." ); }
                // Table/column identifiers come only from tables(), never from request data.
                $batch = $wpdb->get_results( $wpdb->prepare( "SELECT `$pk` AS id, $select_value AS value, `$owner` AS owner $extra FROM `$table` WHERE `$pk` > %d AND $condition ORDER BY `$pk` LIMIT $limit", $cursor ), ARRAY_A );
                if ( $wpdb->last_error ) { throw new \RuntimeException( 'Unable to read image references. No replacement has been made.' ); }
                foreach ( $batch as $row ) {
                    $cursor = (int) $row['id'];
                    $new = $row['value'];
                    if ( $this->media ) {
                        $scanned_bytes += strlen( (string) $new );
                        $location = "$table.$field (row $cursor)";
                        if ( null === $new || (int) $row['value_bytes'] > 2097152 ) { throw new \RuntimeException( 'Reference review stopped: ' . $location . ' is ' . number_format( (int) $row['value_bytes'] / 1048576, 2, '.', '' ) . ' MiB; maximum 2 MiB per field. No changes were made.' ); }
                        if ( ++$candidates > 20000 ) { throw new \RuntimeException( 'Reference review exceeded 20,000 candidate fields at ' . $location . '. No changes were made.' ); }
                        if ( $scanned_bytes > 67108864 ) { throw new \RuntimeException( 'Reference review exceeded 64 MiB of candidate data at ' . $location . '. No changes were made.' ); }
                        $new = $this->media->transform( $new, $row['context_key'], $cache, array( $this, 'transform' ) );
                    } else { $new = $this->transform( $new ); }
                    if ( $this->media && in_array( $cache, array( 'post','post_meta' ), true ) && (int) $row['owner'] === $this->media->target ) {
                        if ( $new !== $row['value'] ) { $this->media->warnings['target'] = 'The selected media contains an original-image reference. Its content and metadata stay unchanged; keep the original or resolve that reference before deletion.'; }
                        continue;
                    }
                    if ( $new === $row['value'] ) { continue; }
                    $bytes += strlen( $new ) + strlen( $row['value'] );
                    $location = "$table.$field (row $cursor)";
                    if ( count( $this->rows ) >= 10000 ) { throw new \RuntimeException( 'Reference updates exceed 10,000 changed fields at ' . $location . '. No changes were made.' ); }
                    if ( $bytes > $byte_limit ) { throw new \RuntimeException( 'Reference updates need ' . number_format( $bytes / 1048576, 2, '.', '' ) . ' MiB of old/new data across ' . ( count( $this->rows ) + 1 ) . ' changed fields; maximum ' . ( $byte_limit / 1048576 ) . ' MiB. Stopped at ' . $location . '. No changes were made.' ); }
                    $entry = array( 'table' => $table, 'pk' => $pk, 'field' => $field, 'id' => $cursor, 'owner' => $row['owner'], 'cache' => $cache );
                    if ( $this->media ) {
                        if ( ! function_exists( 'gzencode' ) ) { throw new \RuntimeException( 'The server needs PHP zlib to prepare replacement recovery data.' ); }
                        $entry['payload'] = gzencode( serialize( array( $row['value'], $new ) ), 1 );
                        if ( false === $entry['payload'] ) { throw new \RuntimeException( 'Unable to prepare replacement recovery data.' ); }
                    } else { $entry['old'] = $row['value']; $entry['new'] = $new; }
                    $this->rows[] = $entry;
                }
            } while ( count( $batch ) === $limit );
        }
        return count( $this->rows );
    }

    private function row_values( $row ) {
        if ( isset( $row['payload'] ) ) {
            $raw = @gzdecode( $row['payload'], 134217792 );
            $values = false === $raw ? false : @unserialize( $raw, array( 'allowed_classes' => false, 'max_depth' => 4 ) );
            if ( ! is_array( $values ) || count( $values ) !== 2 || ! isset( $values[0], $values[1] ) || ! is_string( $values[0] ) || ! is_string( $values[1] ) ) { throw new \RuntimeException( 'The reference plan could not be decoded.' ); }
            unset( $row['payload'] ); $row['old'] = $values[0]; $row['new'] = $values[1];
        }
        return $row;
    }

    public function journal_rows() {
        foreach ( $this->rows as $row ) {
            $row = $this->row_values( $row );
            $row['old'] = base64_encode( $row['old'] ); $row['new'] = base64_encode( $row['new'] );
            yield $row;
        }
    }

    public function journal() { return iterator_to_array( $this->journal_rows() ); }

    /** Exactly hash serialize(journal()), without building either full copy. */
    public function journal_hash() {
        $hash = hash_init( 'sha256' ); hash_update( $hash, 'a:' . count( $this->rows ) . ':{' );
        foreach ( $this->journal_rows() as $index => $row ) { hash_update( $hash, serialize( $index ) ); hash_update( $hash, serialize( $row ) ); }
        hash_update( $hash, '}' ); return hash_final( $hash );
    }

    public function begin( $id, $target = 0, $members = array() ) {
        global $wpdb;
        $tables = array( $wpdb->posts, $wpdb->postmeta );
        if ( $this->media ) { $tables[] = $wpdb->options; }
        foreach ( $this->rows as $row ) { $tables[] = $row['table']; }
        foreach ( array_unique( $tables ) as $table ) {
            $status = $wpdb->get_row( $wpdb->prepare( 'SHOW TABLE STATUS WHERE Name = %s', $table ), ARRAY_A );
            if ( ! $status || 'innodb' !== strtolower( $status['Engine'] ) ) { throw new \RuntimeException( 'Renaming and reference updates require InnoDB tables. No images have been changed.' ); }
        }
        if ( false === $wpdb->query( 'START TRANSACTION' ) ) { throw new \RuntimeException( 'Unable to start the reference update transaction.' ); }
        $this->active = true;
        $ids = array_unique( array_filter( array_merge( array( (int) $id, (int) $target ), array_map( 'intval', $members ) ) ) ); sort( $ids, SORT_NUMERIC );
        foreach ( $ids as $id ) {
        $wpdb->get_results( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE ID=%d FOR UPDATE", $id ) );
        if ( $wpdb->last_error ) { throw new \RuntimeException( 'Unable to lock the image record.' ); }
        $wpdb->get_results( $wpdb->prepare( "SELECT meta_id FROM {$wpdb->postmeta} WHERE post_id=%d FOR UPDATE", $id ) );
        if ( $wpdb->last_error ) { throw new \RuntimeException( 'Unable to lock the image metadata.' ); }
        }
        foreach ( $this->rows as $row ) {
            $row = $this->row_values( $row );
            $value = $wpdb->get_var( $wpdb->prepare( "SELECT `{$row['field']}` FROM `{$row['table']}` WHERE `{$row['pk']}`=%d FOR UPDATE", $row['id'] ) );
            if ( $wpdb->last_error || $value !== $row['old'] ) { throw new \RuntimeException( 'Reference content was changed by another operation. Search again and retry.' ); }
        }
    }

    public function apply() {
        global $wpdb;
        foreach ( $this->rows as $row ) {
            $row = $this->row_values( $row );
            $written = $wpdb->query( $wpdb->prepare( "UPDATE `{$row['table']}` SET `{$row['field']}`=%s WHERE `{$row['pk']}`=%d AND BINARY `{$row['field']}`=BINARY %s", $row['new'], $row['id'], $row['old'] ) );
            if ( 1 !== $written ) { throw new \RuntimeException( 'Reference URL update failed. Restoring images and data.' ); }
        }
    }

    public function commit() {
        global $wpdb;
        if ( false === $wpdb->query( 'COMMIT' ) ) { throw new \RuntimeException( 'Unable to confirm the reference update transaction. Check the database.' ); }
        $this->active = false;
    }

    public function rollback() {
        global $wpdb;
        if ( ! $this->active ) { return true; }
        $ok = false !== $wpdb->query( 'ROLLBACK' );
        $this->active = false;
        try { $this->clear_cache( false ); }
        catch ( \Throwable $error ) { $ok = false; }
        return $ok;
    }

    public function clear_cache( $elementor = true ) {
        $warning = '';
        foreach ( $this->rows as $row ) {
            if ( 'post' === $row['cache'] || 'post_meta' === $row['cache'] ) { clean_post_cache( (int) $row['owner'] ); }
            elseif ( 'options' === $row['cache'] ) { wp_cache_delete( $row['owner'], 'options' ); wp_cache_delete( 'alloptions', 'options' ); wp_cache_delete( 'notoptions', 'options' ); }
            elseif ( 'comment' === $row['cache'] ) { clean_comment_cache( (int) $row['owner'] ); }
            elseif ( 'term' === $row['cache'] ) { clean_term_cache( (int) $row['owner'] ); }
            else { wp_cache_delete( (int) $row['owner'], $row['cache'] ); }
        }
        if ( $elementor && class_exists( '\Elementor\Plugin', false ) ) {
            try {
                $plugin = \Elementor\Plugin::$instance;
                if ( ! isset( $plugin->files_manager ) || ! is_callable( array( $plugin->files_manager, 'clear_cache' ) ) ) { throw new \RuntimeException(); }
                $plugin->files_manager->clear_cache();
            } catch ( \Throwable $error ) { $warning = ' The Elementor cache could not be cleared automatically. Regenerate CSS and data in Elementor Tools.'; }
        }
        return $warning;
    }
}
