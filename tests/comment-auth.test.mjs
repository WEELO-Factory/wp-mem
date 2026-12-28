import test from 'node:test';
import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { fileURLToPath } from 'node:url';

const recordsFile = fileURLToPath(new URL('../includes/records.php', import.meta.url));
const notesFile = fileURLToPath(new URL('../includes/features/65.php', import.meta.url));

function runPhp(code) {
    const stdout = execFileSync('php', ['-r', code], { encoding: 'utf8' });
    return JSON.parse(stdout);
}

test('#556 #557 record comment query filter scopes guest and logged-in queries deterministically', () => {
    const result = runPhp(`
        define('ABSPATH', '/tmp/');
        function absint($val) { return abs((int) $val); }
        require ${JSON.stringify(recordsFile)};

        $out = [
            'guestUnscoped' => wp_mem_record_filter_comment_query_vars(
                ['post_type' => '', 'status' => 'approve'],
                [
                    'loggedIn' => false,
                    'registeredPostTypes' => ['post', 'page', 'wp_mem_record', 'wp_mem_db'],
                    'deniedPostIds' => [77],
                ]
            ),
            'guestRecordsOnly' => wp_mem_record_filter_comment_query_vars(
                ['post_type' => ['wp_mem_record', 'wp_mem_db']],
                [
                    'loggedIn' => false,
                    'registeredPostTypes' => ['post', 'page', 'wp_mem_record', 'wp_mem_db'],
                ]
            ),
            'loggedInDenied' => wp_mem_record_filter_comment_query_vars(
                ['post_type' => '', 'post__not_in' => [99, 12]],
                [
                    'loggedIn' => true,
                    'deniedPostIds' => [42, 12, 5],
                ]
            ),
            'loggedInAllReadable' => wp_mem_record_filter_comment_query_vars(
                ['post_type' => '', 'status' => 'approve'],
                [
                    'loggedIn' => true,
                    'deniedPostIds' => [],
                ]
            ),
            'singleDeniedRecord' => wp_mem_record_filter_comment_query_vars(
                ['post_id' => 42],
                [
                    'loggedIn' => true,
                    'singlePostIsRecord' => true,
                    'singlePostReadable' => false,
                ]
            ),
            'singleReadableRecord' => wp_mem_record_filter_comment_query_vars(
                ['post_id' => 42],
                [
                    'loggedIn' => true,
                    'singlePostIsRecord' => true,
                    'singlePostReadable' => true,
                ]
            ),
            'postInPartial' => wp_mem_record_filter_comment_query_vars(
                ['post__in' => [10, 42, 55]],
                [
                    'loggedIn' => true,
                    'deniedPostIds' => [42],
                ]
            ),
            'postInAllDenied' => wp_mem_record_filter_comment_query_vars(
                ['post__in' => [42, 43]],
                [
                    'loggedIn' => true,
                    'deniedPostIds' => [42, 43],
                ]
            ),
        ];

        echo json_encode($out);
    `);

    assert.deepEqual(result.guestUnscoped.post_type, ['post', 'page']);
    assert.deepEqual(result.guestUnscoped.post__not_in, [77]);
    assert.deepEqual(result.guestRecordsOnly.comment__in, [0]);
    assert.deepEqual(result.loggedInDenied.post__not_in, [5, 12, 42, 99]);
    assert.equal('post__not_in' in result.loggedInAllReadable, false);
    assert.deepEqual(result.singleDeniedRecord.comment__in, [0]);
    assert.equal('comment__in' in result.singleReadableRecord, false);
    assert.deepEqual(result.postInPartial.post__in, [10, 55]);
    assert.deepEqual(result.postInAllDenied.comment__in, [0]);
});

test('#555 private note query type scope classifies default, comment, note, reaction, all and pings queries', () => {
    const result = runPhp(`
        define('ABSPATH', '/tmp/');
        require ${JSON.stringify(notesFile)};

        $out = [
            'defaultEmpty' => wp_mem_core_notes_query_type_scope(''),
            'commentOnly' => wp_mem_core_notes_query_type_scope('comment'),
            'noteOnly' => wp_mem_core_notes_query_type_scope('note'),
            'reactionOnly' => wp_mem_core_notes_query_type_scope('reaction'),
            'noteAndReaction' => wp_mem_core_notes_query_type_scope('', ['note', 'reaction']),
            'allTypes' => wp_mem_core_notes_query_type_scope('all'),
            'allExcludingCoreNotes' => wp_mem_core_notes_query_type_scope('all', [], ['note', 'reaction']),
            'pingsOnly' => wp_mem_core_notes_query_type_scope('pings'),
            'mixedCommentAndNote' => wp_mem_core_notes_query_type_scope('', ['comment', 'note']),
        ];

        echo json_encode($out);
    `);

    assert.deepEqual(result.defaultEmpty, {
        privateTypes: ['wp_mem_note', 'wp_mem_editorial_note', 'editorial_note'],
        privateOnly: false,
        canMatchMetaFlag: true,
    });
    assert.deepEqual(result.commentOnly, {
        privateTypes: [],
        privateOnly: false,
        canMatchMetaFlag: true,
    });
    assert.deepEqual(result.noteOnly, {
        privateTypes: ['note'],
        privateOnly: true,
        canMatchMetaFlag: false,
    });
    assert.deepEqual(result.reactionOnly, {
        privateTypes: ['reaction'],
        privateOnly: true,
        canMatchMetaFlag: false,
    });
    assert.deepEqual(result.noteAndReaction, {
        privateTypes: ['note', 'reaction'],
        privateOnly: true,
        canMatchMetaFlag: false,
    });
    assert.deepEqual(result.allTypes, {
        privateTypes: ['note', 'reaction', 'wp_mem_note', 'wp_mem_editorial_note', 'editorial_note'],
        privateOnly: false,
        canMatchMetaFlag: true,
    });
    assert.deepEqual(result.allExcludingCoreNotes, {
        privateTypes: ['wp_mem_note', 'wp_mem_editorial_note', 'editorial_note'],
        privateOnly: false,
        canMatchMetaFlag: true,
    });
    assert.deepEqual(result.pingsOnly, {
        privateTypes: [],
        privateOnly: false,
        canMatchMetaFlag: false,
    });
    assert.deepEqual(result.mixedCommentAndNote, {
        privateTypes: ['note'],
        privateOnly: false,
        canMatchMetaFlag: true,
    });
});

test('#555 private note access check requires current edit permission and ignores authorship', () => {
    const result = runPhp(`
        define('ABSPATH', '/tmp/');
        class WP_Post {
            public $ID;
            public $post_type;
            public function __construct($id, $type) { $this->ID = $id; $this->post_type = $type; }
        }
        class WP_Comment {
            public $comment_ID;
            public $comment_type;
            public $comment_post_ID;
            public $user_id;
            public function __construct($id, $type, $post_id, $uid) {
                $this->comment_ID = $id;
                $this->comment_type = $type;
                $this->comment_post_ID = $post_id;
                $this->user_id = $uid;
            }
        }
        function absint($val) { return abs((int) $val); }
        function get_current_user_id() { return $GLOBALS['uid']; }
        function get_post($id) {
            $map = [
                10 => new WP_Post(10, 'page'),
                20 => new WP_Post(20, 'wp_mem_record'),
                30 => new WP_Post(30, 'custom_cpt'),
            ];
            return $map[$id] ?? null;
        }
        function get_comment_meta($id, $key, $single = false) {
            return $id === 103 && $key === '_wp_mem_private' ? '1' : '';
        }
        function wp_mem_sharing_can($post_id, $level, $user_id) {
            // User 5 is a former editor (now view only) on page 10; user 6 is an active editor on page 10 and record 20.
            return $level === 'edit' && $user_id === 6 && in_array($post_id, [10, 20], true);
        }
        function user_can($user_id, $cap, $post_id = 0) {
            if ($cap === 'moderate_comments') return $user_id === 1;
            if ($cap === 'edit_post' && $post_id === 30) return $user_id === 6;
            return false;
        }
        require ${JSON.stringify(notesFile)};

        $GLOBALS['uid'] = 5;
        $out = [
            'anonDenied' => wp_mem_core_notes_user_can_access_post(10, 0),
            'formerEditorDenied' => wp_mem_core_notes_user_can_access_post(10, 5),
            'activeEditorAllowed' => wp_mem_core_notes_user_can_access_post(10, 6),
            'recordEditorAllowed' => wp_mem_core_notes_user_can_access_post(20, 6),
            'recordFormerDenied' => wp_mem_core_notes_user_can_access_post(20, 5),
            'customCptEditorAllowed' => wp_mem_core_notes_user_can_access_post(30, 6),
            'customCptNonEditorDenied' => wp_mem_core_notes_user_can_access_post(30, 5),
            'orphanModAllowed' => wp_mem_core_notes_user_can_access_post(0, 1),
            'orphanNonModDenied' => wp_mem_core_notes_user_can_access_post(0, 5),
            'missingPostDenied' => wp_mem_core_notes_user_can_access_post(999, 6),
            'noteIsPrivate' => wp_mem_core_notes_is_private_comment(new WP_Comment(101, 'note', 10, 5)),
            'reactionIsPrivate' => wp_mem_core_notes_is_private_comment(new WP_Comment(102, 'reaction', 10, 5)),
            'privateMetaIsPrivate' => wp_mem_core_notes_is_private_comment(new WP_Comment(103, 'comment', 10, 5)),
            'publicCommentNotPrivate' => wp_mem_core_notes_is_private_comment(new WP_Comment(104, 'comment', 10, 5)),
        ];

        echo json_encode($out);
    `);

    assert.equal(result.anonDenied, false);
    assert.equal(result.formerEditorDenied, false);
    assert.equal(result.activeEditorAllowed, true);
    assert.equal(result.recordEditorAllowed, true);
    assert.equal(result.recordFormerDenied, false);
    assert.equal(result.customCptEditorAllowed, true);
    assert.equal(result.customCptNonEditorDenied, false);
    assert.equal(result.orphanModAllowed, true);
    assert.equal(result.orphanNonModDenied, false);
    assert.equal(result.missingPostDenied, false);
    assert.equal(result.noteIsPrivate, true);
    assert.equal(result.reactionIsPrivate, true);
    assert.equal(result.privateMetaIsPrivate, true);
    assert.equal(result.publicCommentNotPrivate, false);
});
