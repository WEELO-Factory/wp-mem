import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { test } from 'node:test';
import { fileURLToPath } from 'node:url';

function runVisibility(check) {
    const path = fileURLToPath(new URL('../includes/visibility.php', import.meta.url));
    const result = execFileSync('php', ['-r', `
        define('ABSPATH', dirname($argv[1]) . '/');
        function add_action() {}
        function add_filter() {}
        class WP_Post {
            public $ID = 5, $post_type = 'page', $post_password = '', $post_status = 'private';
            public $audience = 'internal', $record = 0;
        }
        $post = new WP_Post();
        function get_post($id) { return $GLOBALS['post']; }
        function get_post_status($id) { return get_post($id)->post_status; }
        function get_post_meta($id, $key) { return $key === '_wp_mem_audience' ? get_post($id)->audience : ''; }
        function wp_mem_permissions_record_db_id($post) { return $post->record; }
        function is_user_member_of_blog($id) { return in_array($id, [2,3], true); }
        function wp_mem_guest_is_scoped_guest($id) { return $id === 3; }
        function current_user_can() { return true; }
        function get_post_type_object() { return (object)['cap' => (object)['publish_posts'=>'publish_pages','create_posts'=>'edit_pages']]; }
        require $argv[1];
        ${check}
    `, path], { encoding: 'utf8' });
    return JSON.parse(result);
}

test('#20 Internal relaxes only the per-document read check for a member', () => {
    const results = runVisibility(`
        $read = static fn($user) => wp_mem_internal_read_caps(['read_private_pages'], 'read_post', $user, [5]);
        $out = [$read(2), $read(0), $read(3), $read(4),
            wp_mem_internal_read_caps(['do_not_allow'], 'read_post', 2, [5]),
            wp_mem_internal_read_caps(['edit_private_pages'], 'edit_post', 2, [5])];
        foreach (['post_password'=>'locked', 'record'=>12, 'audience'=>'private', 'post_status'=>'future',
            'post_type'=>'wp_mem_db'] as $name=>$value) {
            $post = new WP_Post();
            $post->$name = $value;
            $out[] = $read(2);
        }
        echo json_encode($out);
    `);
    const denied = ['read_private_pages'];
    assert.deepEqual(results, [
        ['read'], denied, denied, denied, ['do_not_allow'], ['edit_private_pages'],
        denied, denied, denied, denied, denied,
    ]);
});

test('#20 choosing visibility preserves the publishing lifecycle and selects the right cron event', () => {
    const results = runVisibility(`
        $result = [];
        foreach (['private', 'internal', 'public'] as $audience) {
            foreach (['draft', 'pending', 'future', 'publish'] as $status) {
                $post->post_status = 'draft';
                $post->audience = '';
                $args = wp_mem_apply_document_visibility(['ID'=>5, 'post_type'=>'page', 'post_status'=>$status], $audience);
                $post->post_status = wp_mem_default_visibility($args, $args)['post_status'];
                $post->audience = $args['meta_input']['_wp_mem_audience'];
                $result[$audience][] = $post->post_status;
                if ($status === 'future') {
                    $event = (object)['hook'=>'publish_future_post', 'args'=>[5]];
                    $result[$audience][] = wp_mem_schedule_visibility($event)->hook;
                }
            }
        }
        echo json_encode($result);
    `);
    const restricted = ['draft', 'pending', 'future', 'wp_mem_publish_restricted', 'private'];
    assert.deepEqual(results, {
        private: restricted,
        internal: restricted,
        public: ['draft', 'pending', 'future', 'publish_future_post', 'publish'],
    });
});
