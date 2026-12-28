import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { test } from 'node:test';
import { fileURLToPath } from 'node:url';

const recordsPhp = fileURLToPath(new URL('../includes/records.php', import.meta.url));
const databasesPhp = fileURLToPath(new URL('../includes/databases.php', import.meta.url));

function runPhp(body) {
    const prelude = `
define( 'ABSPATH', '/tmp/' );
define( 'WP_MEM_URL', 'https://example.test/wp-content/plugins/wp-mem/' );
define( 'WP_MEM_VERSION', '0.0.18' );

$GLOBALS['actions'] = array();
$GLOBALS['filters'] = array();
$GLOBALS['posts'] = array();
$GLOBALS['meta'] = array();
$GLOBALS['meta_ids'] = array();
$GLOBALS['meta_by_id'] = array();
$GLOBALS['extra_meta_rows'] = array();
$GLOBALS['next_meta_id'] = 1;
$GLOBALS['options'] = array();
$GLOBALS['next_post_id'] = 100;
$GLOBALS['current_user_id'] = 1;
$GLOBALS['editable_posts'] = array();
$GLOBALS['readable_posts'] = array();
$GLOBALS['fail_update_post'] = false;
$GLOBALS['fail_meta_writes'] = array();
$GLOBALS['on_post_saved'] = null;
$GLOBALS['on_before_cas'] = null;
$GLOBALS['on_before_lock'] = null;
$GLOBALS['on_meta_write'] = null;

function add_action( $tag, $cb, $p = 10, $args = 1 ) { $GLOBALS['actions'][$tag][] = $cb; }
function add_filter( $tag, $cb, $p = 10, $args = 1 ) { $GLOBALS['filters'][$tag][] = $cb; }
function has_filter( $tag, $cb = false ) { return false; }
function remove_filter( $tag, $cb ) {}
function __( $s ) { return $s; }
function sanitize_text_field( $s ) { return trim( (string) $s ); }
function sanitize_key( $s ) { return strtolower( preg_replace( '/[^a-z0-9_\\-]/', '', (string) $s ) ); }
function wp_slash( $v ) { return $v; }
function wp_unslash( $v ) { return $v; }
function wp_kses_post( $s ) { return (string) $s; }
function current_time( $type, $gmt = 0 ) { return '2026-12-28 01:00:00'; }
function get_current_user_id() { return (int) $GLOBALS['current_user_id']; }
function is_user_logged_in() { return $GLOBALS['current_user_id'] > 0; }
function current_user_can( $cap, $id = 0 ) {
    if ( 'read' === $cap || 'publish_pages' === $cap ) return true;
    if ( 'edit_post' === $cap ) return ! empty( $GLOBALS['editable_posts'][(int) $id] );
    if ( 'read_post' === $cap ) return ! empty( $GLOBALS['readable_posts'][(int) $id] ) || ! empty( $GLOBALS['editable_posts'][(int) $id] );
    return false;
}
function user_can( $user_id, $cap, $id = 0 ) { return current_user_can( $cap, $id ); }
function get_userdata( $id ) { return (object) array( 'ID' => (int) $id, 'display_name' => 'User ' . (int) $id ); }
function get_users( $args = array() ) { return array( get_userdata( 1 ) ); }
function maybe_serialize( $data ) { return ( is_array( $data ) || is_object( $data ) ) ? serialize( $data ) : $data; }
function wp_cache_delete( $key, $group = '' ) {}
function clean_post_cache( $id ) {}
function rest_ensure_response( $data ) { return new WP_REST_Response( $data, 200 ); }
function wp_mem_entry_workspace_url() { return 'https://example.test/'; }
function wp_mem_schema_version( $id ) { return 1; }
function wp_strip_all_tags( $s ) { return strip_tags( (string) $s ); }
function wp_html_excerpt( $s, $count, $more = '' ) { return substr( strip_tags( (string) $s ), 0, (int) $count ); }

class WP_Post {
    public $ID;
    public $post_type;
    public $post_status;
    public $post_title;
    public $post_content;
    public $post_author;
    public $post_date;
    public $post_date_gmt;
    public $post_modified;
    public $post_modified_gmt;
    public $post_password = '';
    public $post_name = '';
    public function __construct( array $a ) {
        foreach ( $a as $k => $v ) { $this->$k = $v; }
    }
}

class WP_Error {
    public $code;
    public $message;
    public $data;
    public function __construct( $code, $message = '', $data = array() ) {
        $this->code = $code;
        $this->message = $message;
        $this->data = $data;
    }
    public function get_error_code() { return $this->code; }
    public function get_error_message() { return $this->message; }
    public function get_error_data() { return $this->data; }
}
function is_wp_error( $thing ) { return $thing instanceof WP_Error; }

class WP_REST_Response {
    public $data;
    public $status;
    public function __construct( $data, $status = 200 ) { $this->data = $data; $this->status = $status; }
    public function get_status() { return $this->status; }
    public function get_data() { return $this->data; }
}

class WP_REST_Request {
    private $params;
    private $json;
    public function __construct( array $params = array(), array $json = array() ) {
        $this->params = $params;
        $this->json = $json;
    }
    public function get_url_params() { return $this->params; }
    public function get_param( $key ) { return $this->params[$key] ?? ( $this->json[$key] ?? null ); }
    public function get_params() { return array_merge( $this->params, $this->json ); }
    public function get_json_params() { return $this->json; }
}

function fake_meta_id( $post_id, $key ) {
    $k = $post_id . ':' . $key;
    if ( ! isset( $GLOBALS['meta_ids'][$k] ) ) {
        $id = $GLOBALS['next_meta_id']++;
        $GLOBALS['meta_ids'][$k] = $id;
        $GLOBALS['meta_by_id'][$id] = array( (int) $post_id, (string) $key );
    }
    return $GLOBALS['meta_ids'][$k];
}

class Fake_WPDB {
    public $postmeta = 'wp_postmeta';
    public $options = 'wp_options';
    public $insert_id = 0;
    public function prepare( $sql, ...$args ) {
        if ( 1 === count( $args ) && is_array( $args[0] ) ) $args = $args[0];
        return array( 'sql' => $sql, 'args' => $args );
    }
    public function get_var( $prepared ) {
        $sql = $prepared['sql'];
        $args = $prepared['args'];
        if ( str_contains( $sql, 'FROM wp_postmeta' ) ) {
            $post_id = (int) $args[0];
            $key = (string) $args[1];
            return array_key_exists( $key, $GLOBALS['meta'][$post_id] ?? array() ) ? (string) $GLOBALS['meta'][$post_id][$key] : null;
        }
        if ( str_contains( $sql, 'FROM wp_options' ) ) {
            $name = (string) $args[0];
            return array_key_exists( $name, $GLOBALS['options'] ) ? $GLOBALS['options'][$name] : null;
        }
        return null;
    }
    public function get_results( $prepared ) {
        $sql = $prepared['sql'];
        $args = $prepared['args'];
        if ( str_contains( $sql, 'FROM wp_postmeta' ) ) {
            $post_id = (int) $args[0];
            $key = (string) $args[1];
            $rows = array();
            if ( array_key_exists( $key, $GLOBALS['meta'][$post_id] ?? array() ) ) {
                $meta_id = fake_meta_id( $post_id, $key );
                $val = $GLOBALS['meta'][$post_id][$key];
                $rows[] = (object) array(
                    'meta_id' => $meta_id,
                    'meta_value' => null === $val ? null : (string) $val,
                );
            }
            foreach ( $GLOBALS['extra_meta_rows'] as $extra ) {
                if ( $extra['post_id'] === $post_id && $extra['meta_key'] === $key ) {
                    $rows[] = (object) array(
                        'meta_id' => $extra['meta_id'],
                        'meta_value' => $extra['meta_value'],
                    );
                }
            }
            usort( $rows, static fn( $a, $b ) => (int) $a->meta_id <=> (int) $b->meta_id );
            return $rows;
        }
        return array();
    }
    public function query( $prepared ) {
        $sql = $prepared['sql'];
        $args = $prepared['args'];
        if ( str_contains( $sql, 'INSERT INTO wp_postmeta' ) ) {
            $post_id = (int) $args[0];
            $key = (string) $args[1];
            $value = (string) $args[2];
            if ( is_callable( $GLOBALS['on_before_cas'] ) ) {
                $cb = $GLOBALS['on_before_cas'];
                $cb( $post_id, null, $value );
            }
            $meta_id = $GLOBALS['next_meta_id']++;
            if ( array_key_exists( $key, $GLOBALS['meta'][$post_id] ?? array() ) ) {
                $GLOBALS['extra_meta_rows'][$meta_id] = array(
                    'meta_id' => $meta_id,
                    'post_id' => $post_id,
                    'meta_key' => $key,
                    'meta_value' => $value,
                );
            } else {
                $GLOBALS['meta'][$post_id][$key] = $value;
                $GLOBALS['meta_ids'][$post_id . ':' . $key] = $meta_id;
                $GLOBALS['meta_by_id'][$meta_id] = array( $post_id, $key );
            }
            $this->insert_id = $meta_id;
            return 1;
        }
        if ( str_contains( $sql, 'UPDATE wp_postmeta SET meta_value' ) ) {
            $next = (string) $args[0];
            $meta_id = (int) $args[1];
            $expected_hex = (string) $args[2];
            $expected = (string) $args[3];
            $pair = $GLOBALS['meta_by_id'][$meta_id] ?? null;
            if ( ! $pair ) return 0;
            $post_id = $pair[0];
            $key = $pair[1];
            if ( is_callable( $GLOBALS['on_before_cas'] ) ) {
                $cb = $GLOBALS['on_before_cas'];
                $cb( $post_id, $expected, $next );
            }
            if ( ! array_key_exists( $key, $GLOBALS['meta'][$post_id] ?? array() ) ) return 0;
            $stored = $GLOBALS['meta'][$post_id][$key];
            $hex_matches = ( null !== $stored && strtoupper( bin2hex( (string) $stored ) ) === $expected_hex );
            $null_matches = ( null === $stored && '' === $expected );
            if ( ! $hex_matches && ! $null_matches ) return 0;
            $GLOBALS['meta'][$post_id][$key] = $next;
            return 1;
        }
        if ( str_contains( $sql, 'DELETE FROM wp_postmeta' ) ) {
            $meta_id = (int) $args[0];
            $post_id = (int) $args[1];
            $key = (string) $args[2];
            if ( isset( $GLOBALS['extra_meta_rows'][$meta_id] ) ) {
                unset( $GLOBALS['extra_meta_rows'][$meta_id] );
                return 1;
            }
            $k = $post_id . ':' . $key;
            if ( ( $GLOBALS['meta_ids'][$k] ?? 0 ) === $meta_id ) {
                unset( $GLOBALS['meta'][$post_id][$key], $GLOBALS['meta_ids'][$k], $GLOBALS['meta_by_id'][$meta_id] );
                return 1;
            }
            return 0;
        }
        if ( str_contains( $sql, 'INSERT IGNORE INTO wp_options' ) ) {
            $name = (string) $args[0];
            if ( is_callable( $GLOBALS['on_before_lock'] ) ) {
                $cb = $GLOBALS['on_before_lock'];
                $cb( $name );
            }
            if ( array_key_exists( $name, $GLOBALS['options'] ) ) return 0;
            $GLOBALS['options'][$name] = (string) $args[1];
            return 1;
        }
        if ( str_contains( $sql, 'UPDATE wp_options SET option_value' ) ) {
            $next = (string) $args[0];
            $name = (string) $args[1];
            $expected = (string) $args[2];
            if ( ! array_key_exists( $name, $GLOBALS['options'] ) ) return 0;
            $stored = $GLOBALS['options'][$name];
            $matches = ( $stored === $expected ) || ( '' === $expected && null === $stored );
            if ( ! $matches ) return 0;
            $GLOBALS['options'][$name] = $next;
            return 1;
        }
        if ( str_contains( $sql, 'DELETE FROM wp_options' ) ) {
            $name = (string) $args[0];
            if ( isset( $args[1] ) && (string) ( $GLOBALS['options'][$name] ?? '' ) !== (string) $args[1] ) return 0;
            unset( $GLOBALS['options'][$name] );
            return 1;
        }
        return 0;
    }
    public function insert( $table, $data ) {
        if ( 'wp_postmeta' === $table ) {
            $post_id = (int) $data['post_id'];
            $key = (string) $data['meta_key'];
            $GLOBALS['meta'][$post_id][$key] = (string) $data['meta_value'];
            $this->insert_id = fake_meta_id( $post_id, $key );
            return 1;
        }
        return 0;
    }
}
$GLOBALS['wpdb'] = new Fake_WPDB();

function get_post( $id ) { return $GLOBALS['posts'][(int) $id] ?? null; }
function get_post_type( $id ) { $p = get_post( $id ); return $p ? $p->post_type : false; }
function metadata_exists( $type, $id, $key ) { return array_key_exists( $key, $GLOBALS['meta'][(int) $id] ?? array() ); }
function get_post_meta( $id, $key, $single = false ) {
    if ( ! metadata_exists( 'post', $id, $key ) ) return $single ? '' : array();
    $v = $GLOBALS['meta'][(int) $id][$key];
    return $single ? $v : array( $v );
}
function update_post_meta( $id, $key, $value ) {
    $id = (int) $id;
    if ( is_callable( $GLOBALS['on_meta_write'] ) ) {
        $cb = $GLOBALS['on_meta_write'];
        $cb( $id, $key, $value );
    }
    if ( ! empty( $GLOBALS['fail_meta_writes']["$id:$key"] ) ) return false;
    if ( metadata_exists( 'post', $id, $key ) && maybe_serialize( $GLOBALS['meta'][$id][$key] ) === maybe_serialize( $value ) ) {
        return false;
    }
    $GLOBALS['meta'][$id][$key] = $value;
    fake_meta_id( $id, $key );
    return true;
}
function delete_post_meta( $id, $key ) {
    $id = (int) $id;
    $k = $id . ':' . $key;
    $mid = $GLOBALS['meta_ids'][$k] ?? 0;
    unset( $GLOBALS['meta'][$id][$key], $GLOBALS['meta_ids'][$k] );
    if ( $mid ) unset( $GLOBALS['meta_by_id'][$mid] );
    return true;
}
function wp_insert_post( $arr, $wp_error = false ) {
    $id = $GLOBALS['next_post_id']++;
    $post = new WP_Post( array(
        'ID' => $id,
        'post_type' => $arr['post_type'] ?? 'wp_mem_record',
        'post_status' => $arr['post_status'] ?? 'publish',
        'post_title' => $arr['post_title'] ?? '',
        'post_content' => $arr['post_content'] ?? '',
        'post_author' => (int) ( $arr['post_author'] ?? 1 ),
        'post_date' => '2026-12-28 00:00:00',
        'post_date_gmt' => '2026-12-28 00:00:00',
        'post_modified' => '2026-12-28 00:00:00',
        'post_modified_gmt' => '2026-12-28 00:00:00',
    ) );
    $GLOBALS['posts'][$id] = $post;
    $GLOBALS['readable_posts'][$id] = true;
    $GLOBALS['editable_posts'][$id] = true;
    if ( is_callable( $GLOBALS['on_post_saved'] ) ) {
        $cb = $GLOBALS['on_post_saved'];
        $cb( $id, $post, false );
    }
    return $id;
}
function wp_update_post( $arr, $wp_error = false ) {
    if ( $GLOBALS['fail_update_post'] ) {
        return new WP_Error( 'empty_content', 'Simulated post update failure.', array( 'status' => 500 ) );
    }
    $id = (int) $arr['ID'];
    $post = $GLOBALS['posts'][$id] ?? null;
    if ( ! $post ) return new WP_Error( 'not_found', 'Missing post', array( 'status' => 404 ) );
    foreach ( array( 'post_title', 'post_content', 'post_author', 'post_date', 'post_date_gmt' ) as $k ) {
        if ( array_key_exists( $k, $arr ) ) $post->$k = $arr[$k];
    }
    wp_mem_record_saved( $id, $post, true );
    if ( is_callable( $GLOBALS['on_post_saved'] ) ) {
        $cb = $GLOBALS['on_post_saved'];
        $cb( $id, $post, true );
    }
    return $id;
}
function wp_delete_post( $id, $force = false ) {
    $id = (int) $id;
    unset( $GLOBALS['posts'][$id], $GLOBALS['meta'][$id] );
    return true;
}

require_once ${JSON.stringify(recordsPhp)};
require_once ${JSON.stringify(databasesPhp)};

function seed_db( $id, $title, $schema ) {
    $GLOBALS['posts'][$id] = new WP_Post( array(
        'ID' => $id,
        'post_type' => 'wp_mem_db',
        'post_status' => 'publish',
        'post_title' => $title,
        'post_content' => '',
        'post_author' => 1,
        'post_date' => '2026-12-28 00:00:00',
        'post_date_gmt' => '2026-12-28 00:00:00',
        'post_modified' => '2026-12-28 00:00:00',
        'post_modified_gmt' => '2026-12-28 00:00:00',
    ) );
    $GLOBALS['meta'][$id]['_wp_mem_db_schema'] = $schema;
    $GLOBALS['readable_posts'][$id] = true;
    $GLOBALS['editable_posts'][$id] = true;
}

function seed_record( $id, $db_id, $title, $fields = array(), $rev = 1 ) {
    $GLOBALS['posts'][$id] = new WP_Post( array(
        'ID' => $id,
        'post_type' => 'wp_mem_record',
        'post_status' => 'publish',
        'post_title' => $title,
        'post_content' => '',
        'post_author' => 1,
        'post_date' => '2026-12-28 00:00:00',
        'post_date_gmt' => '2026-12-28 00:00:00',
        'post_modified' => '2026-12-28 00:00:00',
        'post_modified_gmt' => '2026-12-28 00:00:00',
    ) );
    $GLOBALS['meta'][$id]['_wp_mem_db'] = $db_id;
    $GLOBALS['meta'][$id]['_wp_mem_fields'] = $fields;
    if ( null !== $rev ) {
        $GLOBALS['meta'][$id]['_wp_mem_record_rev'] = (string) $rev;
        fake_meta_id( $id, '_wp_mem_record_rev' );
    }
    $GLOBALS['readable_posts'][$id] = true;
    $GLOBALS['editable_posts'][$id] = true;
}
`;
    const out = execFileSync('php', ['-r', prelude + '\n' + body], { encoding: 'utf8' });
    return JSON.parse(out);
}

test('#575 revision compare-and-swap enforces strict monotonicity, initializes legacy rows once, and suppresses double bumps', () => {
    const result = runPhp(`
seed_db( 10, 'Tasks', array( array( 'id' => 'notes', 'name' => 'Notes', 'type' => 'text', 'options' => array(), 'default' => '' ) ) );
seed_record( 20, 10, 'Legacy item', array( 'notes' => 'start' ), null );

$first_legacy  = wp_mem_record_compare_and_swap_revision( 20, 1, 2 );
$second_legacy = wp_mem_record_compare_and_swap_revision( 20, 1, 2 );
$backward_cas  = wp_mem_record_compare_and_swap_revision( 20, 2, 1 );
$same_cas      = wp_mem_record_compare_and_swap_revision( 20, 2, 2 );
$after_legacy  = wp_mem_record_get_revision( 20, true );

// Simulate one concurrent CAS race during increment_revision().
$raced = false;
$GLOBALS['on_before_cas'] = function ( $post_id, $expected ) use ( &$raced ) {
    if ( ! $raced && 20 === $post_id && '2' === $expected ) {
        $raced = true;
        $GLOBALS['meta'][20]['_wp_mem_record_rev'] = '3';
    }
};
$bumped = wp_mem_record_increment_revision( 20 );
$GLOBALS['on_before_cas'] = null;

// Verify suppression prevents double bump inside wp_update_post().
wp_mem_record_saved_hook_suppressed( 20, true );
wp_mem_record_saved( 20, get_post( 20 ), true );
$rev_while_suppressed = wp_mem_record_get_revision( 20, true );
wp_mem_record_saved_hook_suppressed( 20, false );
wp_mem_record_saved( 20, get_post( 20 ), true );
$rev_after_unsuppressed = wp_mem_record_get_revision( 20, true );

echo json_encode( compact(
    'first_legacy', 'second_legacy', 'backward_cas', 'same_cas',
    'after_legacy', 'bumped', 'rev_while_suppressed', 'rev_after_unsuppressed'
) );
`);
    assert.deepEqual(result, {
        first_legacy: true,
        second_legacy: false,
        backward_cas: false,
        same_cas: false,
        after_legacy: 2,
        bumped: 4,
        rev_while_suppressed: 4,
        rev_after_unsuppressed: 5,
    });
});

test('#575 legacy revision init handles concurrent revision 1 row appearance and init lock contention via meta-cas', () => {
    const result = runPhp(`
seed_db( 10, 'Tasks', array() );
seed_record( 21, 10, 'Legacy appears at rev 1', array(), null );
seed_record( 22, 10, 'Legacy appears at rev 2', array(), null );
seed_record( 23, 10, 'Legacy empty value row', array(), null );

// Case 1: concurrent writer materializes '1' while our first-write CAS tries to initialize -> retries once and wins 1 -> 2.
$seeded_21 = false;
$GLOBALS['on_before_cas'] = function ( $post_id, $expected ) use ( &$seeded_21 ) {
    if ( ! $seeded_21 && 21 === $post_id && null === $expected ) {
        $seeded_21 = true;
        $GLOBALS['meta'][21]['_wp_mem_record_rev'] = '1';
        fake_meta_id( 21, '_wp_mem_record_rev' );
    }
};
$cas_21_ok = wp_mem_record_compare_and_swap_revision( 21, 1, 2 );
$rev_21 = wp_mem_record_get_revision( 21, true );

// Case 2: concurrent writer materializes '2' while our first-write CAS tries to initialize -> increment_revision advances 2 -> 3.
$seeded_22 = false;
$GLOBALS['on_before_cas'] = function ( $post_id, $expected ) use ( &$seeded_22 ) {
    if ( ! $seeded_22 && 22 === $post_id && null === $expected ) {
        $seeded_22 = true;
        $GLOBALS['meta'][22]['_wp_mem_record_rev'] = '2';
        fake_meta_id( 22, '_wp_mem_record_rev' );
    }
};
$inc_22 = wp_mem_record_increment_revision( 22 );
$GLOBALS['on_before_cas'] = null;
$rev_22 = wp_mem_record_get_revision( 22, true );

// Case 3: legacy row with empty string '' or '0' transitions cleanly from implicit rev 1 -> 2.
$GLOBALS['meta'][23]['_wp_mem_record_rev'] = '0';
fake_meta_id( 23, '_wp_mem_record_rev' );
$cas_23_ok = wp_mem_record_compare_and_swap_revision( 23, 1, 2 );
$rev_23 = wp_mem_record_get_revision( 23, true );

echo json_encode( compact( 'cas_21_ok', 'rev_21', 'inc_22', 'rev_22', 'cas_23_ok', 'rev_23' ) );
`);
    assert.deepEqual(result, {
        cas_21_ok: true,
        rev_21: 2,
        inc_22: 3,
        rev_22: 3,
        cas_23_ok: true,
        rev_23: 2,
    });
});

test('#575 record lock delegates to shared lock layer with reentrant depth, malformed lease recovery, and 409 contention', () => {
    const result = runPhp(`
seed_db( 10, 'DB A', array(
    array( 'id' => 'notes', 'name' => 'Notes', 'type' => 'text', 'options' => array(), 'default' => '' ),
    array( 'id' => 'rel_b', 'name' => 'Rel B', 'type' => 'relation', 'targetDb' => 11, 'reciprocalFieldId' => 'back_a', 'options' => array(), 'default' => array() ),
) );
seed_db( 11, 'DB B', array(
    array( 'id' => 'back_a', 'name' => 'Back A', 'type' => 'relation', 'targetDb' => 10, 'reciprocalFieldId' => 'rel_b', 'options' => array(), 'default' => array() ),
) );
seed_record( 80, 10, 'Locked Source', array( 'notes' => 'orig', 'rel_b' => array() ), 3 );
seed_record( 81, 11, 'Locked Target', array( 'back_a' => array() ), 2 );

// 1. Nested reentrant lock depth: inner unlock keeps outer lease alive; outer unlock removes the option row.
$outer = wp_mem_record_lock( 80, array( 'reentrant' => true, 'ttl' => 15, 'now' => 100 ) );
$inner = wp_mem_record_lock( 80, array( 'reentrant' => true, 'ttl' => 15, 'now' => 100 ) );
wp_mem_record_unlock( $inner );
$row_after_inner = isset( $GLOBALS['options'][ wp_mem_record_lock_key( 80 ) ] );
$outer_still_owns = is_array( $outer ) && wp_mem_lock_owns( $outer );
wp_mem_record_unlock( $outer );
$row_after_outer = isset( $GLOBALS['options'][ wp_mem_record_lock_key( 80 ) ] );

// 2. Malformed lease rows ('', '0', '0:bad', 'corrupt') are safely reclaimed instead of deadlocking.
$malformed_reclaimed = array();
foreach ( array( '', '0', '0:deadbeef', 'corrupt-lease' ) as $bad_val ) {
    $GLOBALS['options'][ wp_mem_record_lock_key( 80 ) ] = $bad_val;
    $h = wp_mem_record_lock( 80, array( 'ttl' => 15, 'wait_ms' => 0, 'now' => 200 ) );
    $malformed_reclaimed[] = is_array( $h );
    if ( is_array( $h ) ) {
        wp_mem_record_unlock( $h );
    }
}

// 3. Source lock contention returns 409 wp_mem_revision_conflict with fresh record (never 503).
$held_src = wp_mem_record_lock( 80, array( 'ttl' => 30 ) );
$res_src_busy = wp_mem_databases_rest_update_record( new WP_REST_Request(
    array( 'id' => 10, 'recordId' => 80 ),
    array( 'revision' => 3, 'fields' => array( 'notes' => 'contended' ) )
) );
wp_mem_record_unlock( $held_src );

// 4. Target lock contention during reciprocal sync returns 409 wp_mem_revision_conflict and rolls back source monotonically.
$held_tgt = wp_mem_record_lock( 81, array( 'ttl' => 30 ) );
$res_tgt_busy = wp_mem_databases_rest_update_record( new WP_REST_Request(
    array( 'id' => 10, 'recordId' => 80 ),
    array( 'revision' => 3, 'fields' => array( 'notes' => 'rolled back', 'rel_b' => array( 81 ) ) )
) );
wp_mem_record_unlock( $held_tgt );

echo json_encode( array(
    'inner_depth' => is_array( $inner ) ? $inner['depth'] : 0,
    'row_after_inner' => $row_after_inner,
    'outer_still_owns' => $outer_still_owns,
    'row_after_outer' => $row_after_outer,
    'malformed_reclaimed' => $malformed_reclaimed,
    'src_busy_code' => is_wp_error( $res_src_busy ) ? $res_src_busy->get_error_code() : null,
    'src_busy_status' => is_wp_error( $res_src_busy ) ? $res_src_busy->get_error_data()['status'] : 200,
    'src_busy_has_record' => is_wp_error( $res_src_busy ) && ! empty( $res_src_busy->get_error_data()['record']['id'] ),
    'tgt_busy_code' => is_wp_error( $res_tgt_busy ) ? $res_tgt_busy->get_error_code() : null,
    'tgt_busy_status' => is_wp_error( $res_tgt_busy ) ? $res_tgt_busy->get_error_data()['status'] : 200,
    'src_notes_after_tgt_busy' => get_post_meta( 80, '_wp_mem_fields', true )['notes'],
    'src_rel_after_tgt_busy' => get_post_meta( 80, '_wp_mem_fields', true )['rel_b'],
    'src_rev_after_tgt_busy' => wp_mem_record_get_revision( 80, true ),
) );
`);
    assert.deepEqual(result, {
        inner_depth: 2,
        row_after_inner: true,
        outer_still_owns: true,
        row_after_outer: false,
        malformed_reclaimed: [true, true, true, true],
        src_busy_code: 'wp_mem_revision_conflict',
        src_busy_status: 409,
        src_busy_has_record: true,
        tgt_busy_code: 'wp_mem_revision_conflict',
        tgt_busy_status: 409,
        src_notes_after_tgt_busy: 'orig',
        src_rel_after_tgt_busy: [],
        src_rev_after_tgt_busy: 5,
    });
});

test('#573 create-record rolls back the new post and any synced target monotonically when reciprocal sync fails', () => {
    const result = runPhp(`
seed_db( 10, 'DB A', array(
    array( 'id' => 'rel_b', 'name' => 'Rel B', 'type' => 'relation', 'targetDb' => 11, 'reciprocalFieldId' => 'back_a', 'options' => array(), 'default' => array() ),
) );
seed_db( 11, 'DB B', array(
    array( 'id' => 'back_a', 'name' => 'Back A', 'type' => 'relation', 'targetDb' => 10, 'reciprocalFieldId' => 'rel_b', 'options' => array(), 'default' => array() ),
) );
seed_record( 30, 11, 'Target B1', array( 'back_a' => array() ), 2 );
seed_record( 31, 11, 'Target B2', array( 'back_a' => array() ), 4 );

// Case 1: permission on B1 is revoked after pre-check and before reciprocal sync.
$GLOBALS['on_post_saved'] = function () {
    $GLOBALS['editable_posts'][30] = false;
};
$res_perm = wp_mem_databases_rest_create_record( new WP_REST_Request(
    array( 'id' => 10 ),
    array( 'title' => 'Orphan candidate', 'fields' => array( 'rel_b' => array( 30 ) ) )
) );
$GLOBALS['on_post_saved'] = null;
$GLOBALS['editable_posts'][30] = true;
$orphan_after_perm = isset( $GLOBALS['posts'][100] );

// Case 2: B1 succeeds (rev 2 -> 3), B2 meta write fails -> B1 rolls back fields and advances rev monotonically (3 -> 4), new post deleted.
$GLOBALS['fail_meta_writes']['31:_wp_mem_fields'] = true;
$res_fail = wp_mem_databases_rest_create_record( new WP_REST_Request(
    array( 'id' => 10 ),
    array( 'title' => 'Partial sync candidate', 'fields' => array( 'rel_b' => array( 30, 31 ) ) )
) );
unset( $GLOBALS['fail_meta_writes']['31:_wp_mem_fields'] );
$orphan_after_fail = isset( $GLOBALS['posts'][101] );
$b1_fields_after_fail = get_post_meta( 30, '_wp_mem_fields', true );
$b1_rev_after_fail = wp_mem_record_get_revision( 30, true );
$b2_fields_after_fail = get_post_meta( 31, '_wp_mem_fields', true );
$b2_rev_after_fail = wp_mem_record_get_revision( 31, true );

// Case 3: positive create links both ends and returns 201.
$res_ok = wp_mem_databases_rest_create_record( new WP_REST_Request(
    array( 'id' => 10 ),
    array( 'title' => 'Valid linked record', 'fields' => array( 'rel_b' => array( 30 ) ) )
) );
$created_id = $res_ok->get_data()['record']['id'];
$b1_fields_after_ok = get_post_meta( 30, '_wp_mem_fields', true );

echo json_encode( array(
    'perm_code' => is_wp_error( $res_perm ) ? $res_perm->get_error_code() : null,
    'perm_status' => is_wp_error( $res_perm ) ? $res_perm->get_error_data()['status'] : $res_perm->get_status(),
    'orphan_after_perm' => $orphan_after_perm,
    'fail_code' => is_wp_error( $res_fail ) ? $res_fail->get_error_code() : null,
    'fail_status' => is_wp_error( $res_fail ) ? $res_fail->get_error_data()['status'] : $res_fail->get_status(),
    'orphan_after_fail' => $orphan_after_fail,
    'b1_fields_after_fail' => $b1_fields_after_fail,
    'b1_rev_after_fail' => $b1_rev_after_fail,
    'b2_fields_after_fail' => $b2_fields_after_fail,
    'b2_rev_after_fail' => $b2_rev_after_fail,
    'ok_status' => $res_ok->get_status(),
    'created_id' => $created_id,
    'b1_fields_after_ok' => $b1_fields_after_ok,
) );
`);
    assert.deepEqual(result, {
        perm_code: 'wp_mem_reciprocal_forbidden',
        perm_status: 403,
        orphan_after_perm: false,
        fail_code: 'wp_mem_reciprocal_sync_failed',
        fail_status: 500,
        orphan_after_fail: false,
        b1_fields_after_fail: { back_a: [] },
        b1_rev_after_fail: 4,
        b2_fields_after_fail: { back_a: [] },
        b2_rev_after_fail: 5,
        ok_status: 201,
        created_id: 102,
        b1_fields_after_ok: { back_a: [102] },
    });
});

test('#574 and #575 update-record preserves reciprocal links with monotonic revisions on early exits and enforces CAS on races', () => {
    const result = runPhp(`
seed_db( 10, 'DB A', array(
    array( 'id' => 'notes', 'name' => 'Notes', 'type' => 'text', 'options' => array(), 'default' => '' ),
    array( 'id' => 'rel_b', 'name' => 'Rel B', 'type' => 'relation', 'targetDb' => 11, 'reciprocalFieldId' => 'back_a', 'options' => array(), 'default' => array() ),
) );
seed_db( 11, 'DB B', array(
    array( 'id' => 'back_a', 'name' => 'Back A', 'type' => 'relation', 'targetDb' => 10, 'reciprocalFieldId' => 'rel_b', 'options' => array(), 'default' => array() ),
) );
seed_record( 40, 10, 'Source A', array( 'notes' => 'orig', 'rel_b' => array( 50 ) ), 3 );
seed_record( 50, 11, 'Target B', array( 'back_a' => array( 40 ) ), 5 );

// #574 Case 1: wp_update_post fails -> target B untouched, source unchanged, and source revision stays monotonic (3 -> 4, never back to 3).
$GLOBALS['fail_update_post'] = true;
$res_post_fail = wp_mem_databases_rest_update_record( new WP_REST_Request(
    array( 'id' => 10, 'recordId' => 40 ),
    array( 'revision' => 3, 'title' => 'Should fail', 'fields' => array( 'rel_b' => array() ) )
) );
$GLOBALS['fail_update_post'] = false;
$after_post_fail = array(
    'status' => is_wp_error( $res_post_fail ) ? $res_post_fail->get_error_data()['status'] : 200,
    'a_title' => get_post( 40 )->post_title,
    'a_rev' => wp_mem_record_get_revision( 40, true ),
    'a_rel_b' => get_post_meta( 40, '_wp_mem_fields', true )['rel_b'],
    'b_back_a' => get_post_meta( 50, '_wp_mem_fields', true )['back_a'],
    'b_rev' => wp_mem_record_get_revision( 50, true ),
);

// #574 Case 2: _wp_mem_fields write fails after post update -> post restored and revision advances monotonically (4 -> 5 -> 6).
$GLOBALS['fail_meta_writes']['40:_wp_mem_fields'] = true;
$res_fields_fail = wp_mem_databases_rest_update_record( new WP_REST_Request(
    array( 'id' => 10, 'recordId' => 40 ),
    array( 'revision' => 4, 'title' => 'Fields fail title', 'fields' => array( 'notes' => 'never', 'rel_b' => array() ) )
) );
unset( $GLOBALS['fail_meta_writes']['40:_wp_mem_fields'] );
$after_fields_fail = array(
    'code' => is_wp_error( $res_fields_fail ) ? $res_fields_fail->get_error_code() : null,
    'a_title' => get_post( 40 )->post_title,
    'a_rev' => wp_mem_record_get_revision( 40, true ),
    'a_fields' => get_post_meta( 40, '_wp_mem_fields', true ),
    'b_rev' => wp_mem_record_get_revision( 50, true ),
);

// #574 Case 3: source post + fields succeed (6 -> 7), then reciprocal sync fails -> source rolls back monotonically (7 -> 8), target rev stays monotonic (5 -> 6).
$GLOBALS['fail_meta_writes']['50:_wp_mem_fields'] = true;
$res_sync_fail = wp_mem_databases_rest_update_record( new WP_REST_Request(
    array( 'id' => 10, 'recordId' => 40 ),
    array( 'revision' => 6, 'title' => 'Should roll back', 'fields' => array( 'notes' => 'rolled', 'rel_b' => array() ) )
) );
unset( $GLOBALS['fail_meta_writes']['50:_wp_mem_fields'] );
$after_sync_fail = array(
    'code' => is_wp_error( $res_sync_fail ) ? $res_sync_fail->get_error_code() : null,
    'a_title' => get_post( 40 )->post_title,
    'a_rev' => wp_mem_record_get_revision( 40, true ),
    'a_fields' => get_post_meta( 40, '_wp_mem_fields', true ),
    'b_back_a' => get_post_meta( 50, '_wp_mem_fields', true )['back_a'],
    'b_rev' => wp_mem_record_get_revision( 50, true ),
);

// #575 Case 4: Concurrent PATCH commits after request A passed initial pre-check and before A acquires lock/CAS -> A fails with 409.
$raced_patch = false;
$res_concurrent_winner = null;
$GLOBALS['on_before_lock'] = function ( $option_name ) use ( &$raced_patch, &$res_concurrent_winner ) {
    if ( ! $raced_patch && 'wp_mem_rec_lock_40' === $option_name ) {
        $raced_patch = true;
        $res_concurrent_winner = wp_mem_databases_rest_update_record( new WP_REST_Request(
            array( 'id' => 10, 'recordId' => 40 ),
            array( 'revision' => 8, 'title' => 'Winner title', 'fields' => array( 'notes' => 'winner' ) )
        ) );
    }
};
$res_concurrent_loser = wp_mem_databases_rest_update_record( new WP_REST_Request(
    array( 'id' => 10, 'recordId' => 40 ),
    array( 'revision' => 8, 'title' => 'Loser title', 'fields' => array( 'notes' => 'loser' ) )
) );
$GLOBALS['on_before_lock'] = null;

$after_race = array(
    'winner_status' => is_wp_error( $res_concurrent_winner ) ? $res_concurrent_winner->get_error_data()['status'] : $res_concurrent_winner->get_status(),
    'winner_rev' => is_wp_error( $res_concurrent_winner ) ? null : $res_concurrent_winner->get_data()['record']['revision'],
    'loser_code' => is_wp_error( $res_concurrent_loser ) ? $res_concurrent_loser->get_error_code() : null,
    'loser_status' => is_wp_error( $res_concurrent_loser ) ? $res_concurrent_loser->get_error_data()['status'] : $res_concurrent_loser->get_status(),
    'a_title' => get_post( 40 )->post_title,
    'a_notes' => get_post_meta( 40, '_wp_mem_fields', true )['notes'],
    'a_rev' => wp_mem_record_get_revision( 40, true ),
);

echo json_encode( compact( 'after_post_fail', 'after_fields_fail', 'after_sync_fail', 'after_race' ) );
`);
    assert.deepEqual(result.after_post_fail, {
        status: 500,
        a_title: 'Source A',
        a_rev: 4,
        a_rel_b: [50],
        b_back_a: [40],
        b_rev: 5,
    });
    assert.deepEqual(result.after_fields_fail, {
        code: 'wp_mem_record_save_failed',
        a_title: 'Source A',
        a_rev: 6,
        a_fields: { notes: 'orig', rel_b: [50] },
        b_rev: 5,
    });
    assert.deepEqual(result.after_sync_fail, {
        code: 'wp_mem_reciprocal_sync_failed',
        a_title: 'Source A',
        a_rev: 8,
        a_fields: { notes: 'orig', rel_b: [50] },
        b_back_a: [40],
        b_rev: 6,
    });
    assert.deepEqual(result.after_race, {
        winner_status: 200,
        winner_rev: 9,
        loser_code: 'wp_mem_revision_conflict',
        loser_status: 409,
        a_title: 'Winner title',
        a_notes: 'winner',
        a_rev: 9,
    });
});

test('#573 and #574 partial rollback ordering keeps both link directions symmetric when source has newer edits and unrelated links', () => {
    const result = runPhp(`
seed_db( 10, 'DB A', array(
    array( 'id' => 'notes', 'name' => 'Notes', 'type' => 'text', 'options' => array(), 'default' => '' ),
    array( 'id' => 'rel_b', 'name' => 'Rel B', 'type' => 'relation', 'targetDb' => 11, 'reciprocalFieldId' => 'back_a', 'options' => array(), 'default' => array() ),
) );
seed_db( 11, 'DB B', array(
    array( 'id' => 'notes', 'name' => 'Notes', 'type' => 'text', 'options' => array(), 'default' => '' ),
    array( 'id' => 'back_a', 'name' => 'Back A', 'type' => 'relation', 'targetDb' => 10, 'reciprocalFieldId' => 'rel_b', 'options' => array(), 'default' => array() ),
) );
seed_record( 41, 10, 'Source S', array( 'notes' => 'orig', 'rel_b' => array() ), 1 );
seed_record( 51, 11, 'Target T1', array( 'notes' => 't1 orig', 'back_a' => array() ), 1 );
seed_record( 52, 11, 'Target T2', array( 'notes' => 't2 orig', 'back_a' => array() ), 1 );
seed_record( 53, 11, 'Target T3', array( 'notes' => 't3 orig', 'back_a' => array() ), 1 );

// Exact Point 1 scenario (ADD): Writer A links S -> [T1, T2]. T1 syncs (rev 1 -> 2), then BEFORE T2 fails:
// - Writer B commits a newer edit on S (rev 2 -> 3) updating notes AND adding unrelated link T3,
// - Writer C commits a newer edit on T1 (rev 2 -> 3) updating T1.notes.
// Then T2 fails. Both S and T1 must drop S <-> T1 symmetrically while preserving B's notes + T3 link and C's T1.notes!
$interleaved_add = false;
$b_add_res = null;
$c_add_res = null;
$GLOBALS['fail_meta_writes']['52:_wp_mem_fields'] = true;
$GLOBALS['on_meta_write'] = function ( $id, $key ) use ( &$interleaved_add, &$b_add_res, &$c_add_res ) {
    if ( ! $interleaved_add && 52 === $id && '_wp_mem_fields' === $key ) {
        $interleaved_add = true;
        $b_add_res = wp_mem_databases_rest_update_record( new WP_REST_Request(
            array( 'id' => 10, 'recordId' => 41 ),
            array( 'revision' => 2, 'title' => 'Writer B Source', 'fields' => array( 'notes' => 'from B', 'rel_b' => array( 51, 52, 53 ) ) )
        ) );
        $c_add_res = wp_mem_databases_rest_update_record( new WP_REST_Request(
            array( 'id' => 11, 'recordId' => 51 ),
            array( 'revision' => 2, 'fields' => array( 'notes' => 'from C' ) )
        ) );
    }
};
$add_fail = wp_mem_databases_rest_update_record( new WP_REST_Request(
    array( 'id' => 10, 'recordId' => 41 ),
    array( 'revision' => 1, 'title' => 'Writer A Failed', 'fields' => array( 'notes' => 'from A', 'rel_b' => array( 51, 52 ) ) )
) );
$GLOBALS['on_meta_write'] = null;
unset( $GLOBALS['fail_meta_writes']['52:_wp_mem_fields'] );

$add_case = array(
    'a_status' => is_wp_error( $add_fail ) ? $add_fail->get_error_data()['status'] : 200,
    'b_status' => is_wp_error( $b_add_res ) ? $b_add_res->get_error_data()['status'] : $b_add_res->get_status(),
    'c_status' => is_wp_error( $c_add_res ) ? $c_add_res->get_error_data()['status'] : $c_add_res->get_status(),
    's_title' => get_post( 41 )->post_title,
    's_notes' => get_post_meta( 41, '_wp_mem_fields', true )['notes'],
    's_rel_b' => get_post_meta( 41, '_wp_mem_fields', true )['rel_b'],
    's_rev' => wp_mem_record_get_revision( 41, true ),
    't1_notes' => get_post_meta( 51, '_wp_mem_fields', true )['notes'],
    't1_back_a' => get_post_meta( 51, '_wp_mem_fields', true )['back_a'],
    't1_rev' => wp_mem_record_get_revision( 51, true ),
    't2_back_a' => get_post_meta( 52, '_wp_mem_fields', true )['back_a'],
    't3_back_a' => get_post_meta( 53, '_wp_mem_fields', true )['back_a'],
);

// Exact Point 1 scenario (REMOVE): S starts linked to [T1, T2]. Writer A removes [T1, T2]; T1 unlinks,
// Writer B commits S.notes = 'from B remove', then T2 fails -> both S and T1 restore S <-> T1 symmetrically!
seed_record( 42, 10, 'Remove Source', array( 'notes' => 'orig', 'rel_b' => array( 54, 55 ) ), 1 );
seed_record( 54, 11, 'Remove T1', array( 'notes' => 't1', 'back_a' => array( 42 ) ), 1 );
seed_record( 55, 11, 'Remove T2', array( 'notes' => 't2', 'back_a' => array( 42 ) ), 1 );

$interleaved_rm = false;
$b_rm_res = null;
$GLOBALS['fail_meta_writes']['55:_wp_mem_fields'] = true;
$GLOBALS['on_meta_write'] = function ( $id, $key ) use ( &$interleaved_rm, &$b_rm_res ) {
    if ( ! $interleaved_rm && 55 === $id && '_wp_mem_fields' === $key ) {
        $interleaved_rm = true;
        $b_rm_res = wp_mem_databases_rest_update_record( new WP_REST_Request(
            array( 'id' => 10, 'recordId' => 42 ),
            array( 'revision' => 2, 'fields' => array( 'notes' => 'from B remove' ) )
        ) );
    }
};
$rm_fail = wp_mem_databases_rest_update_record( new WP_REST_Request(
    array( 'id' => 10, 'recordId' => 42 ),
    array( 'revision' => 1, 'fields' => array( 'notes' => 'from A remove', 'rel_b' => array() ) )
) );
$GLOBALS['on_meta_write'] = null;
unset( $GLOBALS['fail_meta_writes']['55:_wp_mem_fields'] );

$remove_case = array(
    'a_status' => is_wp_error( $rm_fail ) ? $rm_fail->get_error_data()['status'] : 200,
    'b_status' => is_wp_error( $b_rm_res ) ? $b_rm_res->get_error_data()['status'] : $b_rm_res->get_status(),
    's_notes' => get_post_meta( 42, '_wp_mem_fields', true )['notes'],
    's_rel_b' => get_post_meta( 42, '_wp_mem_fields', true )['rel_b'],
    's_rev' => wp_mem_record_get_revision( 42, true ),
    't1_back_a' => get_post_meta( 54, '_wp_mem_fields', true )['back_a'],
    't1_rev' => wp_mem_record_get_revision( 54, true ),
    't2_back_a' => get_post_meta( 55, '_wp_mem_fields', true )['back_a'],
);

echo json_encode( compact( 'add_case', 'remove_case' ) );
`);
    assert.deepEqual(result.add_case, {
        a_status: 500,
        b_status: 200,
        c_status: 200,
        s_title: 'Writer B Source',
        s_notes: 'from B',
        s_rel_b: [53],
        s_rev: 5,
        t1_notes: 'from C',
        t1_back_a: [],
        t1_rev: 4,
        t2_back_a: [],
        t3_back_a: [41],
    });
    assert.deepEqual(result.remove_case, {
        a_status: 500,
        b_status: 200,
        s_notes: 'from B remove',
        s_rel_b: [54, 55],
        s_rev: 5,
        t1_back_a: [42],
        t1_rev: 3,
        t2_back_a: [42],
    });
});

test('#573 and #574 conditional rollback preserves newer committed target and source edits without downgrading revisions', () => {
    const result = runPhp(`
seed_db( 10, 'DB A', array(
    array( 'id' => 'notes', 'name' => 'Notes', 'type' => 'text', 'options' => array(), 'default' => '' ),
    array( 'id' => 'rel_b', 'name' => 'Rel B', 'type' => 'relation', 'targetDb' => 11, 'reciprocalFieldId' => 'back_a', 'options' => array(), 'default' => array() ),
) );
seed_db( 11, 'DB B', array(
    array( 'id' => 'notes', 'name' => 'Notes', 'type' => 'text', 'options' => array(), 'default' => '' ),
    array( 'id' => 'back_a', 'name' => 'Back A', 'type' => 'relation', 'targetDb' => 10, 'reciprocalFieldId' => 'rel_b', 'options' => array(), 'default' => array() ),
) );
seed_record( 41, 10, 'Existing A', array( 'notes' => 'existing', 'rel_b' => array( 51 ) ), 1 );
seed_record( 42, 10, 'Other A', array( 'notes' => 'other', 'rel_b' => array() ), 1 );
seed_record( 51, 11, 'Target B1', array( 'notes' => 'b1 orig', 'back_a' => array( 41 ) ), 2 );
seed_record( 52, 11, 'Target B2', array( 'notes' => 'b2 orig', 'back_a' => array() ), 2 );

// Case 1 (#573): create-record links [B1, B2]; before B2 fails, a newer edit commits on B1 (rev 3 -> 4).
$interleaved_target = false;
$b1_edit_res = null;
$GLOBALS['fail_meta_writes']['52:_wp_mem_fields'] = true;
$GLOBALS['on_meta_write'] = function ( $id, $key ) use ( &$interleaved_target, &$b1_edit_res ) {
    if ( ! $interleaved_target && 52 === $id && '_wp_mem_fields' === $key ) {
        $interleaved_target = true;
        $b1_edit_res = wp_mem_databases_rest_update_record( new WP_REST_Request(
            array( 'id' => 11, 'recordId' => 51 ),
            array( 'revision' => 3, 'title' => 'B1 Concurrent Title', 'fields' => array( 'notes' => 'b1 concurrent note', 'back_a' => array( 41, 100, 42 ) ) )
        ) );
    }
};
$create_fail = wp_mem_databases_rest_create_record( new WP_REST_Request(
    array( 'id' => 10 ),
    array( 'title' => 'Failing Create', 'fields' => array( 'rel_b' => array( 51, 52 ) ) )
) );
$GLOBALS['on_meta_write'] = null;
unset( $GLOBALS['fail_meta_writes']['52:_wp_mem_fields'] );

$case1 = array(
    'create_status' => is_wp_error( $create_fail ) ? $create_fail->get_error_data()['status'] : 201,
    'b1_edit_status' => is_wp_error( $b1_edit_res ) ? $b1_edit_res->get_error_data()['status'] : $b1_edit_res->get_status(),
    'orphan_exists' => isset( $GLOBALS['posts'][100] ),
    'b1_title' => get_post( 51 )->post_title,
    'b1_notes' => get_post_meta( 51, '_wp_mem_fields', true )['notes'],
    'b1_back_a' => get_post_meta( 51, '_wp_mem_fields', true )['back_a'],
    'b1_rev' => wp_mem_record_get_revision( 51, true ),
    'b2_back_a' => get_post_meta( 52, '_wp_mem_fields', true )['back_a'],
);

// Case 2 (#574): update-record on source A (41) switches [B1] -> [B2]; while rollback is pending,
// a newer edit commits on source A (rev 2 -> 3) before B2 fails.
$interleaved_source = false;
$src_edit_res = null;
$GLOBALS['fail_meta_writes']['52:_wp_mem_fields'] = true;
$GLOBALS['on_meta_write'] = function ( $id, $key ) use ( &$interleaved_source, &$src_edit_res ) {
    if ( ! $interleaved_source && 52 === $id && '_wp_mem_fields' === $key ) {
        $interleaved_source = true;
        $src_edit_res = wp_mem_databases_rest_update_record( new WP_REST_Request(
            array( 'id' => 10, 'recordId' => 41 ),
            array( 'revision' => 2, 'title' => 'Committed Newer Source', 'content' => '<p>Newer body</p>', 'fields' => array( 'notes' => 'newer source note' ) )
        ) );
    }
};
$update_fail = wp_mem_databases_rest_update_record( new WP_REST_Request(
    array( 'id' => 10, 'recordId' => 41 ),
    array( 'revision' => 1, 'title' => 'Failed Source Edit', 'content' => '<p>Failed body</p>', 'fields' => array( 'notes' => 'failed note', 'rel_b' => array( 52 ) ) )
) );
$GLOBALS['on_meta_write'] = null;
unset( $GLOBALS['fail_meta_writes']['52:_wp_mem_fields'] );

$case2 = array(
    'update_status' => is_wp_error( $update_fail ) ? $update_fail->get_error_data()['status'] : 200,
    'src_edit_status' => is_wp_error( $src_edit_res ) ? $src_edit_res->get_error_data()['status'] : $src_edit_res->get_status(),
    'a_title' => get_post( 41 )->post_title,
    'a_content' => get_post( 41 )->post_content,
    'a_notes' => get_post_meta( 41, '_wp_mem_fields', true )['notes'],
    'a_rel_b' => get_post_meta( 41, '_wp_mem_fields', true )['rel_b'],
    'a_rev' => wp_mem_record_get_revision( 41, true ),
    'b1_back_a' => get_post_meta( 51, '_wp_mem_fields', true )['back_a'],
    'b2_back_a' => get_post_meta( 52, '_wp_mem_fields', true )['back_a'],
);

echo json_encode( compact( 'case1', 'case2' ) );
`);
    assert.deepEqual(result.case1, {
        create_status: 500,
        b1_edit_status: 200,
        orphan_exists: false,
        b1_title: 'B1 Concurrent Title',
        b1_notes: 'b1 concurrent note',
        b1_back_a: [41, 42],
        b1_rev: 5,
        b2_back_a: [],
    });
    assert.deepEqual(result.case2, {
        update_status: 500,
        src_edit_status: 200,
        a_title: 'Committed Newer Source',
        a_content: '<p>Newer body</p>',
        a_notes: 'newer source note',
        a_rel_b: [51],
        a_rev: 5,
        b1_back_a: [41, 42],
        b2_back_a: [],
    });
});

test('#573 and #574 multi-touch target rollback preserves concurrent mid-sync edits and re-reads fresh source state per target', () => {
    const result = runPhp(`
seed_db( 10, 'DB A', array(
    array( 'id' => 'rel_1', 'name' => 'Rel 1', 'type' => 'relation', 'targetDb' => 11, 'reciprocalFieldId' => 'back_1', 'options' => array(), 'default' => array() ),
    array( 'id' => 'rel_2', 'name' => 'Rel 2', 'type' => 'relation', 'targetDb' => 11, 'reciprocalFieldId' => 'back_2', 'options' => array(), 'default' => array() ),
) );
seed_db( 11, 'DB B', array(
    array( 'id' => 'notes', 'name' => 'Notes', 'type' => 'text', 'options' => array(), 'default' => '' ),
    array( 'id' => 'back_1', 'name' => 'Back 1', 'type' => 'relation', 'targetDb' => 10, 'reciprocalFieldId' => 'rel_1', 'options' => array(), 'default' => array() ),
    array( 'id' => 'back_2', 'name' => 'Back 2', 'type' => 'relation', 'targetDb' => 10, 'reciprocalFieldId' => 'rel_2', 'options' => array(), 'default' => array() ),
) );
seed_record( 61, 11, 'Multi-touch Target B1', array( 'notes' => 'orig', 'back_1' => array(), 'back_2' => array() ), 2 );
seed_record( 62, 11, 'Failing Target B2', array( 'notes' => 'orig2', 'back_1' => array(), 'back_2' => array() ), 2 );

// Case 1: One sync writes B1 via rel_1 (rev 2 -> 3), then a concurrent edit writes B1.notes (rev 3 -> 4),
// then the same sync writes B1 via rel_2 (rev 4 -> 5), then B2 fails -> rollback MUST NOT restore pre-touch-1 snapshot!
$touches_61 = 0;
$concurrent_between = null;
$GLOBALS['fail_meta_writes']['62:_wp_mem_fields'] = true;
$GLOBALS['on_before_lock'] = function ( $name ) use ( &$touches_61, &$concurrent_between ) {
    if ( 'wp_mem_rec_lock_61' === $name ) {
        ++$touches_61;
        if ( 2 === $touches_61 ) {
            // Between touch 1 (rel_1) and touch 2 (rel_2), commit a concurrent edit on B1 (rev 3 -> 4).
            $concurrent_between = wp_mem_databases_rest_update_record( new WP_REST_Request(
                array( 'id' => 11, 'recordId' => 61 ),
                array( 'revision' => 3, 'fields' => array( 'notes' => 'committed between touches' ) )
            ) );
        }
    }
};
$res_multi = wp_mem_databases_rest_create_record( new WP_REST_Request(
    array( 'id' => 10 ),
    array( 'title' => 'Multi-touch Create', 'fields' => array( 'rel_1' => array( 61 ), 'rel_2' => array( 61, 62 ) ) )
) );
$GLOBALS['on_before_lock'] = null;
unset( $GLOBALS['fail_meta_writes']['62:_wp_mem_fields'] );

$case_multi = array(
    'create_status' => is_wp_error( $res_multi ) ? $res_multi->get_error_data()['status'] : 201,
    'concurrent_status' => is_wp_error( $concurrent_between ) ? $concurrent_between->get_error_data()['status'] : $concurrent_between->get_status(),
    'b1_notes' => get_post_meta( 61, '_wp_mem_fields', true )['notes'],
    'b1_back_1' => get_post_meta( 61, '_wp_mem_fields', true )['back_1'],
    'b1_back_2' => get_post_meta( 61, '_wp_mem_fields', true )['back_2'],
    'b1_rev' => wp_mem_record_get_revision( 61, true ),
);

// Case 2: Source state changes DURING the target rollback loop (after target 72 rolls back monotonically 3 -> 4 and before target 71).
seed_record( 70, 10, 'Source 70', array( 'rel_1' => array( 71, 72 ), 'rel_2' => array() ), 1 );
seed_record( 71, 11, 'Target 71', array( 'notes' => 't71', 'back_1' => array(), 'back_2' => array() ), 3 );
seed_record( 72, 11, 'Target 72', array( 'notes' => 't72', 'back_1' => array(), 'back_2' => array() ), 3 );
$applied_for_loop = array(
    71 => array(
        'had_fields' => true, 'fields' => array( 'notes' => 't71', 'back_1' => array( 70 ), 'back_2' => array() ),
        'prev_rev' => 2, 'bumped_rev' => 3, 'touches' => 1, 'concurrent_intervened' => false,
        'touched_meta' => false,
        'deltas' => array( array( 'field' => 'back_1', 'source_field' => 'rel_1', 'mode' => 'removed', 'source_id' => 70 ) ),
    ),
    72 => array(
        'had_fields' => true, 'fields' => array( 'notes' => 't72', 'back_1' => array( 70 ), 'back_2' => array() ),
        'prev_rev' => 2, 'bumped_rev' => 3, 'touches' => 1, 'concurrent_intervened' => false,
        'touched_meta' => false,
        'deltas' => array( array( 'field' => 'back_1', 'source_field' => 'rel_1', 'mode' => 'removed', 'source_id' => 70 ) ),
    ),
);
// While target 72's rollback runs, a concurrent source edit removes 71 from source 70's rel_1.
$mutated_source_mid_loop = false;
$GLOBALS['on_meta_write'] = function ( $id, $key ) use ( &$mutated_source_mid_loop ) {
    if ( ! $mutated_source_mid_loop && 72 === $id && '_wp_mem_fields' === $key ) {
        $mutated_source_mid_loop = true;
        $GLOBALS['meta'][70]['_wp_mem_fields']['rel_1'] = array( 72 );
    }
};
wp_mem_databases_rollback_reciprocal_targets( $applied_for_loop, 70, true, false );
$GLOBALS['on_meta_write'] = null;

$case_fresh_source = array(
    't72_back_1' => get_post_meta( 72, '_wp_mem_fields', true )['back_1'],
    't72_rev' => wp_mem_record_get_revision( 72, true ),
    't71_back_1' => get_post_meta( 71, '_wp_mem_fields', true )['back_1'],
    't71_rev' => wp_mem_record_get_revision( 71, true ),
);

echo json_encode( compact( 'case_multi', 'case_fresh_source' ) );
`);
    assert.deepEqual(result.case_multi, {
        create_status: 500,
        concurrent_status: 200,
        b1_notes: 'committed between touches',
        b1_back_1: [],
        b1_back_2: [],
        b1_rev: 7,
    });
    assert.deepEqual(result.case_fresh_source, {
        t72_back_1: [70],
        t72_rev: 4,
        t71_back_1: [],
        t71_rev: 3,
    });
});

test('#575 standalone omitted revision uses single CAS path and integrates cleanly with #594 boundary validation', () => {
    const result = runPhp(`
seed_db( 10, 'DB A', array(
    array( 'id' => 'notes', 'name' => 'Notes', 'type' => 'text', 'options' => array(), 'default' => '' ),
) );
seed_record( 90, 10, 'Standalone Record', array( 'notes' => 'start' ), 1 );

// 1. Standalone main caller omitting revision succeeds via single CAS (1 -> 2).
$standalone_ok = wp_mem_databases_rest_update_record( new WP_REST_Request(
    array( 'id' => 10, 'recordId' => 90 ),
    array( 'fields' => array( 'notes' => 'standalone edit' ) )
) );

// 2. Standalone omitted-revision caller still rejects concurrent mid-flight edit with 409 (no blind increment clobber).
$raced_omitted = false;
$winner_omitted = null;
$GLOBALS['on_before_lock'] = function ( $name ) use ( &$raced_omitted, &$winner_omitted ) {
    if ( ! $raced_omitted && 'wp_mem_rec_lock_90' === $name ) {
        $raced_omitted = true;
        $winner_omitted = wp_mem_databases_rest_update_record( new WP_REST_Request(
            array( 'id' => 10, 'recordId' => 90 ),
            array( 'revision' => 2, 'fields' => array( 'notes' => 'explicit winner' ) )
        ) );
    }
};
$loser_omitted = wp_mem_databases_rest_update_record( new WP_REST_Request(
    array( 'id' => 10, 'recordId' => 90 ),
    array( 'fields' => array( 'notes' => 'omitted loser' ) )
) );
$GLOBALS['on_before_lock'] = null;

// 3. Simulated #594 REST boundary check ahead of wp_mem_databases_rest_update_record():
// validates positive integer revision (422 revision_required / invalid_revision), then delegates to #590 CAS (409 / 200).
$validate_594_boundary = static function ( WP_REST_Request $req ) {
    $params = $req->get_json_params();
    if ( ! array_key_exists( 'revision', $params ) || null === $params['revision'] || '' === $params['revision'] ) {
        return new WP_Error( 'revision_required', 'Provide the current revision when updating a record.', array( 'status' => 422 ) );
    }
    $raw = $params['revision'];
    $valid = ( is_int( $raw ) && $raw >= 1 ) || ( is_string( $raw ) && preg_match( '/^[1-9][0-9]*$/', trim( $raw ) ) );
    if ( ! $valid ) {
        return new WP_Error( 'invalid_revision', 'revision must be a positive integer.', array( 'status' => 422 ) );
    }
    $params['revision'] = (int) $raw;
    return wp_mem_databases_rest_update_record( new WP_REST_Request( $req->get_url_params(), $params ) );
};

$res_missing = $validate_594_boundary( new WP_REST_Request( array( 'id' => 10, 'recordId' => 90 ), array( 'fields' => array( 'notes' => 'missing' ) ) ) );
$res_zero    = $validate_594_boundary( new WP_REST_Request( array( 'id' => 10, 'recordId' => 90 ), array( 'revision' => 0, 'fields' => array( 'notes' => 'zero' ) ) ) );
$res_alpha   = $validate_594_boundary( new WP_REST_Request( array( 'id' => 10, 'recordId' => 90 ), array( 'revision' => 'abc', 'fields' => array( 'notes' => 'alpha' ) ) ) );
$res_stale   = $validate_594_boundary( new WP_REST_Request( array( 'id' => 10, 'recordId' => 90 ), array( 'revision' => 2, 'fields' => array( 'notes' => 'stale' ) ) ) );
$res_valid   = $validate_594_boundary( new WP_REST_Request( array( 'id' => 10, 'recordId' => 90 ), array( 'revision' => 3, 'fields' => array( 'notes' => 'valid with 594' ) ) ) );

echo json_encode( array(
    'standalone_ok_status' => $standalone_ok->get_status(),
    'standalone_ok_rev' => $standalone_ok->get_data()['record']['revision'],
    'winner_omitted_status' => $winner_omitted->get_status(),
    'loser_omitted_code' => is_wp_error( $loser_omitted ) ? $loser_omitted->get_error_code() : null,
    'loser_omitted_status' => is_wp_error( $loser_omitted ) ? $loser_omitted->get_error_data()['status'] : 200,
    'missing' => array( $res_missing->get_error_code(), $res_missing->get_error_data()['status'] ),
    'zero' => array( $res_zero->get_error_code(), $res_zero->get_error_data()['status'] ),
    'alpha' => array( $res_alpha->get_error_code(), $res_alpha->get_error_data()['status'] ),
    'stale' => array( $res_stale->get_error_code(), $res_stale->get_error_data()['status'] ),
    'valid_status' => $res_valid->get_status(),
    'valid_rev' => $res_valid->get_data()['record']['revision'],
    'final_notes' => get_post_meta( 90, '_wp_mem_fields', true )['notes'],
) );
`);
    assert.deepEqual(result, {
        standalone_ok_status: 200,
        standalone_ok_rev: 2,
        winner_omitted_status: 200,
        loser_omitted_code: 'wp_mem_revision_conflict',
        loser_omitted_status: 409,
        missing: ['revision_required', 422],
        zero: ['invalid_revision', 422],
        alpha: ['invalid_revision', 422],
        stale: ['wp_mem_revision_conflict', 409],
        valid_status: 200,
        valid_rev: 4,
        final_notes: 'valid with 594',
    });
});
