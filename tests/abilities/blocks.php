<?php
/**
 * Integration tests for wp-mem MCP block abilities (features #5-#14, #24-#25).
 *
 * Initial users in test fixture: admin ID 1, editor ID 2, subscriber ID 3.
 *
 * @package wp-mem
 */

$blocks_make_page = static function ( string $title, string $content = '', string $status = 'publish', int $author = 1 ): int {
	$postarr = array(
		'post_type'    => 'page',
		'post_status'  => $status,
		'post_title'   => $title,
		'post_content' => $content,
		'post_author'  => $author,
	);
	if ( 'publish' === $status ) {
		$postarr['wp_mem_public'] = true;
	}
	$id = wp_insert_post( wp_slash( $postarr ), true );
	mcp_assert( ! is_wp_error( $id ) && $id > 0, "Failed to create fixture page: $title" );
	return (int) $id;
};

// ============================================================================
// #5 — Headings, lists, checklists, toggles, quotes, dividers and callouts
// ============================================================================
wp_set_current_user( 1 );

$catalog = mcp_call( 'list-block-types' );
$catalog_types = array_column( $catalog['blocks'], 'type' );
foreach ( array( 'paragraph', 'heading', 'list', 'checklist', 'details', 'quote', 'separator', 'callout', 'code', 'table', 'page-link', 'button' ) as $required_type ) {
	mcp_assert( in_array( $required_type, $catalog_types, true ), "#5 catalog missing block type: $required_type" );
}

$p5 = $blocks_make_page( 'Structured Workspace Notes' );

mcp_call( 'insert-block', array( 'pageId' => $p5, 'type' => 'heading', 'level' => 2, 'text' => 'Weekly Sync', 'anchor' => 'weekly-sync' ) );
mcp_call( 'insert-block', array( 'pageId' => $p5, 'type' => 'list', 'items' => array( 'Review milestones', 'Confirm owners' ) ) );
$cl_res = mcp_call(
	'insert-block',
	array(
		'pageId'         => $p5,
		'type'           => 'checklist',
		'checklistItems' => array(
			array( 'id' => 't1', 'text' => 'Book conference room', 'checked' => false ),
			array( 'id' => 't2', 'text' => 'Send meeting summary', 'checked' => false ),
			array( 'id' => 't3', 'text' => 'Update roadmap', 'checked' => true ),
		),
	)
);
mcp_call( 'insert-block', array( 'pageId' => $p5, 'type' => 'details', 'summary' => 'Past Decisions', 'body' => array( 'Adopted weekly demos.' ), 'open' => false ) );
mcp_call( 'insert-block', array( 'pageId' => $p5, 'type' => 'quote', 'text' => 'Ship small increments.', 'citation' => 'Team Handbook' ) );
mcp_call( 'insert-block', array( 'pageId' => $p5, 'type' => 'separator' ) );
mcp_call( 'insert-block', array( 'pageId' => $p5, 'type' => 'callout', 'tone' => 'warning', 'text' => 'Next release freezes Thursday.' ) );

// Reopen and verify every listed block persisted with plugin attributes.
$read5 = mcp_call( 'get-document-blocks', array( 'pageId' => $p5 ) );
mcp_assert( 7 === $read5['blockCount'], '#5 expected 7 blocks persisted' );
$names5 = array_column( $read5['blocks'], 'blockName' );
mcp_assert(
	array( 'core/heading', 'core/list', 'wp-mem/checklist', 'core/details', 'core/quote', 'core/separator', 'wp-mem/callout' ) === $names5,
	'#5 persisted block types mismatch'
);
mcp_assert( 'weekly-sync' === $read5['blocks'][0]['anchor'], '#5 manual anchor on heading must be preserved' );
mcp_assert( 'Past Decisions' === $read5['blocks'][3]['attrs']['summary'], '#5 details summary persisted' );
mcp_assert( 'Adopted weekly demos.' === $read5['blocks'][3]['innerBlocks'][0]['text'], '#5 details nested paragraph persisted' );
mcp_assert( 'Team Handbook' === $read5['blocks'][4]['attrs']['citation'], '#5 quote citation persisted' );
mcp_assert( 'warning' === $read5['blocks'][6]['attrs']['tone'] && 'alert' === $read5['blocks'][6]['attrs']['icon'], '#5 callout tone/default icon persisted' );

// Verify rendered HTML renders the wp-mem callout and interactive checklist safely.
$rendered5 = wp_mem_document_render_content( get_post( $p5 ) );
mcp_assert( false !== strpos( $rendered5, 'wp-mem-callout--warning' ), '#5 rendered callout tone missing' );
mcp_assert( false !== strpos( $rendered5, 'Book conference room' ), '#5 rendered checklist text missing' );

// Toggle checklist item t2 -> true and verify persisted state.
$toggle_res = mcp_call(
	'set-checklist-item',
	array(
		'pageId'   => $p5,
		'blockRef' => $cl_res['block']['blockRef'],
		'itemId'   => 't2',
		'checked'  => true,
		'version'  => $read5['version'],
	)
);
mcp_assert( true === $toggle_res['checked'], '#5 set-checklist-item returned checked=true' );

$read5_after = mcp_call( 'get-document-blocks', array( 'pageId' => $p5 ) );
$cl_items_after = $read5_after['blocks'][2]['attrs']['items'];
mcp_assert( false === $cl_items_after[0]['checked'] && true === $cl_items_after[1]['checked'] && true === $cl_items_after[2]['checked'], '#5 checklist item state must persist' );
mcp_assert( 'warning' === $read5_after['blocks'][6]['attrs']['tone'], '#5 adjacent callout must remain intact' );

// Reject checklist change and block insertion for a read-only subscriber (ID 3).
wp_set_current_user( 3 );
// Readers get rendered documents. Serialized block source can include private attributes.
mcp_denied( 'get-document-blocks', array( 'pageId' => $p5, 'includeMarkup' => true ), 403 );
mcp_denied( 'set-checklist-item', array( 'pageId' => $p5, 'itemId' => 't1', 'checked' => true ), 403 );
mcp_denied( 'insert-block', array( 'pageId' => $p5, 'type' => 'paragraph', 'text' => 'Unauthorized' ), 403 );

// Verify explicit guest sharing edit grant allows subscriber ID 3 to toggle checklist without blanket edit_pages cap.
wp_set_current_user( 1 );
wp_mem_sharing_save_grants(
	$p5,
	array(
		array(
			'page_id'    => $p5,
			'user_id'    => 3,
			'level'      => 'edit',
			'revoked_at' => 0,
			'expires_at' => 0,
		),
	)
);
wp_set_current_user( 3 );
$guest_toggle = mcp_call( 'set-checklist-item', array( 'pageId' => $p5, 'itemId' => 't1', 'checked' => true ) );
mcp_assert( true === $guest_toggle['checked'] && true === $guest_toggle['items'][0]['checked'], '#5 explicit sharing edit grant must allow checklist update' );
wp_set_current_user( 1 );
wp_mem_sharing_save_grants( $p5, array() );

// Regression #5: colored multi-paragraph callout with citation, palette callout, and strict reader sanitization.
$p5_callout = $blocks_make_page( 'Styled Callouts' );
$c5_custom  = mcp_call(
	'insert-block',
	array(
		'pageId'          => $p5_callout,
		'type'            => 'callout',
		'tone'            => 'warning',
		'body'            => array( 'Freeze starts Thursday.', 'Escalate blockers in #release.' ),
		'citation'        => 'Ops Handbook',
		'backgroundColor' => '#e0f2fe',
		'textColor'       => '#14532d',
	)
);
$c5_palette = mcp_call(
	'insert-block',
	array(
		'pageId'          => $p5_callout,
		'type'            => 'callout',
		'tone'            => 'info',
		'text'            => 'Palette styled callout.',
		'backgroundColor' => 'pale-pink',
		'textColor'       => 'vivid-red',
		'version'         => $c5_custom['version'],
	)
);
mcp_denied(
	'insert-block',
	array(
		'pageId'          => $p5_callout,
		'type'            => 'callout',
		'text'            => 'Bad color',
		'backgroundColor' => 'red;position:fixed',
	),
	400
);

$r5_callout = mcp_call( 'get-document-blocks', array( 'pageId' => $p5_callout ) );
mcp_assert( 2 === $r5_callout['blockCount'], '#5 both styled callouts persisted' );
mcp_assert( 'warning' === $r5_callout['blocks'][0]['attrs']['tone'] && 'alert' === $r5_callout['blocks'][0]['attrs']['icon'], '#5 warning callout icon persisted' );
mcp_assert( 'Ops Handbook' === $r5_callout['blocks'][0]['attrs']['citation'], '#5 callout citation persisted' );
mcp_assert( '#e0f2fe' === $r5_callout['blocks'][0]['attrs']['backgroundColor'] && '#14532d' === $r5_callout['blocks'][0]['attrs']['textColor'], '#5 custom callout colors persisted' );
mcp_assert( 2 === count( $r5_callout['blocks'][0]['innerBlocks'] ), '#5 multi-paragraph callout innerBlocks persisted' );
mcp_assert( 'pale-pink' === $r5_callout['blocks'][1]['attrs']['backgroundColor'] && 'vivid-red' === $r5_callout['blocks'][1]['attrs']['textColor'], '#5 palette callout colors persisted' );

$rendered5_callout = wp_mem_document_render_content( get_post( $p5_callout ) );
mcp_assert( false !== strpos( $rendered5_callout, 'data-icon="alert"' ), '#5 reader output keeps data-icon for client icon portal' );
mcp_assert( false !== strpos( $rendered5_callout, 'background-color:#e0f2fe' ) && false !== strpos( $rendered5_callout, 'color:#14532d' ), '#5 reader output preserves safe callout custom colors' );
mcp_assert( false !== strpos( $rendered5_callout, 'has-pale-pink-background-color' ) && false !== strpos( $rendered5_callout, 'has-vivid-red-color' ), '#5 reader output preserves callout palette classes' );
mcp_assert( false !== strpos( $rendered5_callout, 'Ops Handbook' ) && false !== strpos( $rendered5_callout, 'Escalate blockers in #release.' ), '#5 reader output preserves nested callout paragraphs and citation' );
mcp_assert( false === strpos( $rendered5_callout, '<svg' ), '#5 server reader sanitizer keeps raw SVG disallowed' );

$unsafe_probe = '<aside class="wp-mem-callout" data-tone="warning" data-icon="alert" style="position:fixed;background-image:url(https://evil.invalid);color:#14532d"><svg onload="alert(1)"><script>alert(1)</script></svg><p>Safe text</p></aside>';
$clean_probe  = wp_mem_document_sanitize_html( $unsafe_probe );
mcp_assert( false === strpos( $clean_probe, '<svg' ) && false === strpos( $clean_probe, 'position:fixed' ) && false === strpos( $clean_probe, 'background-image' ), '#5 reader sanitizer strips raw SVG and arbitrary CSS' );
mcp_assert( false !== strpos( $clean_probe, 'color:#14532d' ) && false !== strpos( $clean_probe, 'data-icon="alert"' ), '#5 reader sanitizer keeps allowlisted color and icon metadata' );

// Regression #549: checklist inline HTML handling across insert-block (plain text escaping),
// format-inline-text, raw unfiltered_html storage, get-document-blocks, set-checklist-item,
// reading view, and subscriber permission boundaries.
wp_set_current_user( 1 );
$p5_sanitize = $blocks_make_page( 'Checklist Inline Sanitization #549' );
$ins549      = mcp_call(
	'insert-block',
	array(
		'pageId'         => $p5_sanitize,
		'type'           => 'checklist',
		'checklistItems' => array(
			array(
				'id'      => 's1',
				'text'    => '<img src=x onerror="synthetic">Review specs',
				'checked' => false,
			),
		),
	)
);
$s1_html = (string) ( $ins549['block']['attrs']['items'][0]['html'] ?? '' );
mcp_assert(
	false === stripos( $s1_html, '<img' ) && false !== strpos( $s1_html, '&lt;img' ),
	'#549 insert-block HTML-escapes plain-text checklistItems without creating executable tags'
);

// Simulate an unfiltered_html editor saving raw checklist markup directly to post_content.
$p5_raw = $blocks_make_page(
	'Checklist Raw Unfiltered #549',
	'<!-- wp:wp-mem/checklist {"items":[{"id":"r1","text":"<img src=x onerror=\"synthetic\">Audit <strong>permissions</strong>, <em>italic</em>, <code>wp eval</code>, <s>old</s>, <mark style=\"background-color:#ffe082;position:fixed\" class=\"has-inline-color\">hi</mark>, <a href=\"https://docs.example.com/audit\" target=\"_BLANK\" rel=\"ugc OpEnEr noopener\" onclick=\"synthetic\">Guide</a>, and <a href=\"docs/setup\">Setup</a>","checked":false},{"id":"r2","text":"<script>synthetic()</script><a href=\"javascript:void(0)\">Fallback</a>","checked":false}]} /-->'
);
$r549       = mcp_call( 'get-document-blocks', array( 'pageId' => $p5_raw ) );
$r549_item1 = $r549['blocks'][0]['attrs']['items'][0] ?? array();
$r549_item2 = $r549['blocks'][0]['attrs']['items'][1] ?? array();
$r1_html    = (string) ( $r549_item1['html'] ?? '' );
$r2_html    = (string) ( $r549_item2['html'] ?? '' );
mcp_assert(
	'Audit permissions, italic, wp eval, old, hi, Guide, and Setup' === ( $r549_item1['text'] ?? '' )
		&& false === stripos( $r1_html, '<img' )
		&& false === stripos( $r1_html, 'onerror' )
		&& false === stripos( $r1_html, 'onclick' )
		&& false === stripos( $r1_html, 'position:fixed' ),
	'#549 get-document-blocks strips disallowed tags, event handlers, and unsafe CSS from raw checklist items'
);
mcp_assert(
	false !== strpos( $r1_html, '<strong>permissions</strong>' )
		&& false !== strpos( $r1_html, '<em>italic</em>' )
		&& false !== strpos( $r1_html, '<code>wp eval</code>' )
		&& false !== strpos( $r1_html, '<s>old</s>' )
		&& false !== strpos( $r1_html, 'background-color:#ffe082' )
		&& false !== strpos( $r1_html, 'https://docs.example.com/audit' )
		&& false !== strpos( $r1_html, 'href="docs/setup"' ),
	'#549 get-document-blocks preserves supported inline formatting on raw checklist items'
);
mcp_assert(
	str_contains( $r1_html, 'rel="ugc noopener noreferrer"' ),
	'#549 get-document-blocks secures new tabs while preserving unrelated link tokens'
);
mcp_assert(
	false === stripos( $r2_html, '<script' ) && false === stripos( $r2_html, 'javascript:' ),
	'#549 get-document-blocks strips script tags and javascript: URLs from raw checklist items'
);

mcp_assert(
	str_contains( do_blocks( get_post_field( 'post_content', $p5_raw, 'raw' ) ), 'rel="ugc noopener noreferrer"' ),
	'#549 native checklist rendering protects links before workspace filtering'
);
$rendered549 = wp_mem_document_render_content( get_post( $p5_raw ) );
mcp_assert(
	false === stripos( $rendered549, '<img' )
		&& false === stripos( $rendered549, 'onerror' )
		&& false === stripos( $rendered549, 'onclick' )
		&& false === stripos( $rendered549, 'position:fixed' )
		&& false === stripos( $rendered549, 'javascript:' )
		&& false !== strpos( $rendered549, '<strong>permissions</strong>' )
		&& false !== strpos( $rendered549, 'https://docs.example.com/audit' ),
	'#549 reading view strips unsafe checklist markup and preserves supported formatting'
);

// Toggling a raw checklist item succeeds and returns sanitized HTML.
$tog549 = mcp_call(
	'set-checklist-item',
	array(
		'pageId'   => $p5_raw,
		'blockRef' => $r549['blocks'][0]['blockRef'],
		'itemId'   => 'r1',
		'checked'  => true,
		'version'  => $r549['version'],
	)
);
mcp_assert(
	true === ( $tog549['checked'] ?? false )
		&& str_contains( (string) ( $tog549['items'][0]['html'] ?? '' ), 'rel="ugc noopener noreferrer"' )
		&& false === stripos( (string) ( $tog549['items'][0]['html'] ?? '' ), '<img' ),
	'#549 set-checklist-item persists toggle and returns sanitized item HTML'
);

// Failure cases: missing checklist item returns 404, unsafe/malformed link URLs on checklist item return 400.
mcp_denied( 'set-checklist-item', array( 'pageId' => $p5_raw, 'itemId' => 'missing-id', 'checked' => true ), 404 );
foreach ( array( 'javascript:void(0)', 'https://', 'https:///evil.example', 'http:evil.example', 'https://\\evil.example', '//evil.example/x' ) as $bad_checklist_url ) {
	mcp_denied(
		'format-inline-text',
		array(
			'pageId'   => $p5_raw,
			'blockRef' => $r549['blocks'][0]['blockRef'],
			'itemId'   => 'r1',
			'action'   => 'add',
			'format'   => 'link',
			'text'     => 'Audit',
			'url'      => $bad_checklist_url,
		),
		400
	);
}
// Root-relative checklist links remain allowed via format-inline-text.
$rel_link549 = mcp_call(
	'format-inline-text',
	array(
		'pageId'   => $p5_raw,
		'blockRef' => $r549['blocks'][0]['blockRef'],
		'itemId'   => 'r1',
		'action'   => 'add',
		'format'   => 'link',
		'text'     => 'Audit',
		'url'      => '/docs/setup',
	)
);
mcp_assert(
	false !== strpos( (string) ( $rel_link549['block']['attrs']['items'][0]['html'] ?? '' ), 'href="/docs/setup"' ),
	'#549 format-inline-text preserves root-relative links on checklist items'
);

// Cross-editor read: a second editor (ID 2) calling get-document-blocks receives sanitized HTML/text.
wp_set_current_user( 2 );
$ed_read549 = mcp_call( 'get-document-blocks', array( 'pageId' => $p5_raw ) );
$ed_item549 = $ed_read549['blocks'][0]['attrs']['items'][0] ?? array();
mcp_assert(
	false === stripos( (string) ( $ed_item549['html'] ?? '' ), '<img' )
		&& false !== strpos( (string) ( $ed_item549['html'] ?? '' ), '<strong>permissions</strong>' ),
	'#549 second editor reading raw checklist via get-document-blocks receives sanitized HTML with formatting preserved'
);

// Permission boundary: read-only subscriber (ID 3) is denied get-document-blocks, set-checklist-item, and format-inline-text.
wp_set_current_user( 3 );
mcp_denied( 'get-document-blocks', array( 'pageId' => $p5_raw ), 403 );
mcp_denied( 'get-document-blocks', array( 'pageId' => $p5_raw, 'includeMarkup' => true ), 403 );
mcp_denied( 'set-checklist-item', array( 'pageId' => $p5_raw, 'itemId' => 'r1', 'checked' => false ), 403 );
mcp_denied(
	'format-inline-text',
	array(
		'pageId'   => $p5_raw,
		'blockRef' => $r549['blocks'][0]['blockRef'],
		'itemId'   => 'r1',
		'action'   => 'add',
		'format'   => 'bold',
		'text'     => 'Audit',
	),
	403
);
wp_set_current_user( 1 );

mcp_feature( 5 );

// ============================================================================
// #6 — Inline text styles, links and code
// ============================================================================
wp_set_current_user( 1 );
$sentence = 'Review the launch brief, check urgent risks, open Design Hub, and run wp eval.';
$p6 = $blocks_make_page( 'Inline Formatting', "<!-- wp:paragraph -->\n<p>{$sentence}</p>\n<!-- /wp:paragraph -->" );
$r6 = mcp_call( 'get-document-blocks', array( 'pageId' => $p6 ) );
$b6 = $r6['blocks'][0]['blockRef'];
$v6 = $r6['version'];

$f1 = mcp_call( 'format-inline-text', array( 'pageId' => $p6, 'blockRef' => $b6, 'action' => 'add', 'format' => 'bold', 'text' => 'Review', 'version' => $v6 ) );
$f2 = mcp_call( 'format-inline-text', array( 'pageId' => $p6, 'blockRef' => $b6, 'action' => 'add', 'format' => 'italic', 'text' => 'launch brief', 'version' => $f1['version'] ) );
$f3 = mcp_call( 'format-inline-text', array( 'pageId' => $p6, 'blockRef' => $b6, 'action' => 'add', 'format' => 'highlight', 'text' => 'urgent risks', 'color' => '#fff3a3', 'version' => $f2['version'] ) );
$f4 = mcp_call( 'format-inline-text', array( 'pageId' => $p6, 'blockRef' => $b6, 'action' => 'add', 'format' => 'link', 'text' => 'Design Hub', 'url' => 'https://docs.example.com/design', 'version' => $f3['version'] ) );
$f5 = mcp_call( 'format-inline-text', array( 'pageId' => $p6, 'blockRef' => $b6, 'action' => 'add', 'format' => 'code', 'text' => 'wp eval', 'version' => $f4['version'] ) );

// Verify unsafe URLs and stale version / stale selection are rejected without altering saved content.
$before_bad_url = get_post( $p6 )->post_content;
mcp_denied( 'format-inline-text', array( 'pageId' => $p6, 'blockRef' => $b6, 'action' => 'update', 'format' => 'link', 'text' => 'Design Hub', 'url' => 'javascript:alert(1)' ), 400 );
mcp_denied( 'format-inline-text', array( 'pageId' => $p6, 'blockRef' => $b6, 'action' => 'update', 'format' => 'link', 'text' => 'Design Hub', 'url' => 'data:text/html,<script>alert(1)</script>' ), 400 );
mcp_denied( 'format-inline-text', array( 'pageId' => $p6, 'blockRef' => $b6, 'action' => 'update', 'format' => 'link', 'text' => 'Design Hub', 'url' => 'java&#x09;script:alert(1)' ), 400 );
mcp_denied( 'format-inline-text', array( 'pageId' => $p6, 'blockRef' => $b6, 'action' => 'add', 'format' => 'bold', 'text' => 'nonexistent phrase' ), 409 );
mcp_denied( 'format-inline-text', array( 'pageId' => $p6, 'blockRef' => $b6, 'action' => 'add', 'format' => 'bold', 'text' => 'check', 'start' => 0, 'end' => 5 ), 409 );
mcp_denied( 'format-inline-text', array( 'pageId' => $p6, 'blockRef' => $b6, 'action' => 'add', 'format' => 'bold', 'text' => 'check', 'version' => $v6 ), 409 );
mcp_assert( get_post( $p6 )->post_content === $before_bad_url, '#6 rejected inline edits must leave saved document untouched' );

// Retarget link to v2, then remove link, and verify adjacent strong, em, mark, and code survive reload.
$f6 = mcp_call( 'format-inline-text', array( 'pageId' => $p6, 'blockRef' => $b6, 'action' => 'update', 'format' => 'link', 'text' => 'Design Hub', 'url' => 'https://docs.example.com/v2', 'version' => $f5['version'] ) );
mcp_assert( false !== strpos( $f6['block']['innerHtml'], 'href="https://docs.example.com/v2"' ), '#6 link retarget should update href' );
mcp_assert( false !== strpos( $f6['block']['innerHtml'], '<strong>Review</strong>' ), '#6 adjacent bold survives link retarget' );
mcp_assert( false !== strpos( $f6['block']['innerHtml'], '<em>launch brief</em>' ), '#6 adjacent italic survives link retarget' );
mcp_assert( false !== strpos( $f6['block']['innerHtml'], '<code>wp eval</code>' ), '#6 adjacent code survives link retarget' );

$f7 = mcp_call( 'format-inline-text', array( 'pageId' => $p6, 'blockRef' => $b6, 'action' => 'remove', 'format' => 'link', 'text' => 'Design Hub', 'version' => $f6['version'] ) );
$reloaded6 = mcp_call( 'get-document-blocks', array( 'pageId' => $p6 ) );
$html6 = $reloaded6['blocks'][0]['innerHtml'];
mcp_assert( $reloaded6['blocks'][0]['text'] === $sentence, '#6 visible plain text must remain intact after removing link' );
mcp_assert( false === strpos( $html6, '<a ' ), '#6 removed link tag must be gone after reload' );
mcp_assert( false !== strpos( $html6, '<strong>Review</strong>' ), '#6 bold survives link removal' );
mcp_assert( false !== strpos( $html6, '<em>launch brief</em>' ), '#6 italic survives link removal' );
mcp_assert( false !== strpos( $html6, '<mark' ) && false !== strpos( $html6, 'urgent risks</mark>' ), '#6 highlight survives link removal' );
mcp_assert( false !== strpos( $html6, '<code>wp eval</code>' ), '#6 inline code survives link removal' );
// Verify partial bold removal and inline formatting across <br> line breaks.
$p6_partial = $blocks_make_page( 'Partial Inline', "<!-- wp:paragraph -->\n<p><strong>foo bar baz</strong><br />second line</p>\n<!-- /wp:paragraph -->" );
$r6p = mcp_call( 'get-document-blocks', array( 'pageId' => $p6_partial ) );
$b6p = $r6p['blocks'][0]['blockRef'];
$rm_mid = mcp_call( 'format-inline-text', array( 'pageId' => $p6_partial, 'blockRef' => $b6p, 'action' => 'remove', 'format' => 'bold', 'text' => 'bar' ) );
mcp_assert( false !== strpos( $rm_mid['block']['innerHtml'], '<strong>foo </strong>bar<strong> baz</strong>' ), '#6 partial bold removal keeps surrounding bold slices' );
$add_after_br = mcp_call( 'format-inline-text', array( 'pageId' => $p6_partial, 'blockRef' => $b6p, 'action' => 'add', 'format' => 'italic', 'text' => 'second' ) );
mcp_assert( false !== strpos( $add_after_br['block']['innerHtml'], '<em>second</em> line' ), '#6 inline formatting works accurately after <br />' );

// Regression #6: distinct highlight background colors, text-color-only palette/custom marks, unsafe CSS rejection, and reader rendering.
$p6_colors = $blocks_make_page( 'Inline Color Matrix', "<!-- wp:paragraph -->\n<p>Alpha beta gamma delta epsilon.</p>\n<!-- /wp:paragraph -->" );
$r6c       = mcp_call( 'get-document-blocks', array( 'pageId' => $p6_colors ) );
$b6c       = $r6c['blocks'][0]['blockRef'];

$fc1 = mcp_call( 'format-inline-text', array( 'pageId' => $p6_colors, 'blockRef' => $b6c, 'action' => 'add', 'format' => 'highlight', 'text' => 'Alpha', 'backgroundColor' => '#fcb900', 'version' => $r6c['version'] ) );
$fc2 = mcp_call( 'format-inline-text', array( 'pageId' => $p6_colors, 'blockRef' => $b6c, 'action' => 'add', 'format' => 'highlight', 'text' => 'beta', 'backgroundColor' => 'rgba(142, 209, 252, 0.8)', 'version' => $fc1['version'] ) );
$fc3 = mcp_call( 'format-inline-text', array( 'pageId' => $p6_colors, 'blockRef' => $b6c, 'action' => 'add', 'format' => 'highlight', 'text' => 'gamma', 'textColor' => 'vivid-red', 'version' => $fc2['version'] ) );
$fc4 = mcp_call( 'format-inline-text', array( 'pageId' => $p6_colors, 'blockRef' => $b6c, 'action' => 'add', 'format' => 'highlight', 'text' => 'delta', 'textColor' => '#cf2e2e', 'version' => $fc3['version'] ) );
$fc5 = mcp_call( 'format-inline-text', array( 'pageId' => $p6_colors, 'blockRef' => $b6c, 'action' => 'add', 'format' => 'link', 'text' => 'epsilon', 'url' => 'https://docs.example.com/colors', 'version' => $fc4['version'] ) );

$raw6_colors = get_post( $p6_colors )->post_content;
mcp_denied( 'format-inline-text', array( 'pageId' => $p6_colors, 'blockRef' => $b6c, 'action' => 'add', 'format' => 'highlight', 'text' => 'Alpha', 'backgroundColor' => 'red;position:fixed' ), 400 );
mcp_denied( 'format-inline-text', array( 'pageId' => $p6_colors, 'blockRef' => $b6c, 'action' => 'add', 'format' => 'highlight', 'text' => 'beta', 'textColor' => 'url(https://evil.invalid)' ), 400 );
mcp_denied( 'format-inline-text', array( 'pageId' => $p6_colors, 'blockRef' => $b6c, 'action' => 'add', 'format' => 'highlight', 'text' => 'gamma', 'color' => '#fcb900', 'backgroundColor' => '#00d084' ), 400 );
mcp_assert( get_post( $p6_colors )->post_content === $raw6_colors, '#6 invalid color values leave saved document untouched' );

wp_set_current_user( 3 );
mcp_denied( 'format-inline-text', array( 'pageId' => $p6_colors, 'blockRef' => $b6c, 'action' => 'add', 'format' => 'bold', 'text' => 'Alpha' ), 403 );
wp_set_current_user( 1 );

$rendered6_colors = wp_mem_document_render_content( get_post( $p6_colors ) );
mcp_assert( false !== strpos( $rendered6_colors, 'background-color:#fcb900' ), '#6 reader preserves first highlight background color' );
mcp_assert( false !== strpos( $rendered6_colors, 'background-color:rgba(142, 209, 252, 0.8)' ), '#6 reader preserves second distinct rgba highlight background color' );
mcp_assert( false !== strpos( $rendered6_colors, 'background-color:rgba(0, 0, 0, 0)' ) && false !== strpos( $rendered6_colors, 'has-vivid-red-color' ), '#6 reader preserves text-color-only transparent mark and palette class' );
mcp_assert( false !== strpos( $rendered6_colors, 'color:#cf2e2e' ), '#6 reader preserves custom text-color-only color' );
mcp_assert( false !== strpos( $rendered6_colors, 'href="https://docs.example.com/colors"' ), '#6 reader preserves adjacent inline link' );

// Regression #550: reject backslash, protocol-relative, entity-encoded authority prefix, and DEL control-char URLs in inline link abilities and strip them from rendered page HTML.
foreach (
	array(
		'/\\evil.example/phish',
		'//evil.example/phish',
		'\\/evil.example/phish',
		'\\\\evil.example/phish',
		'https:/\\evil.example/phish',
		'/&#47;evil.example/phish',
		'/&#92;evil.example/phish',
		'/&#x2f;evil.example/phish',
		'/&#x5c;evil.example/phish',
		'/&sol;evil.example/phish',
		'/&bsol;evil.example/phish',
		"java\x7fscript:alert(1)",
		"/docs/pay\x7froll",
	) as $bad_url_550
) {
	mcp_denied(
		'format-inline-text',
		array(
			'pageId'   => $p6_colors,
			'blockRef' => $b6c,
			'action'   => 'add',
			'format'   => 'link',
			'text'     => 'Alpha',
			'url'      => $bad_url_550,
		),
		400
	);
}
$p550_raw_html = '<p><a href="/\\evil.example/phish">Payroll</a> <a href="//evil.example/proto">Proto</a> <a href="/&#92;evil.example/entity">Entity</a> <picture><source srcset="/\\evil.example/x.png 1x" /><img src="/\\evil.example/x.png" alt="Remote" /></picture> <picture><source srcset="https://cdn.example.invalid/img.jpg?resize=800,600 800w, trend.jpg 1x" /><img src="trend.jpg" alt="Responsive" /></picture> <a href="/docs/payroll">Safe Path</a> <a href="https://wordpress.org/documentation/">Safe Docs</a> <a href="#/read/' . $p6_colors . '">Safe Route</a></p>';
$p550_clean    = wp_mem_document_sanitize_html( $p550_raw_html );
mcp_assert( false === strpos( $p550_clean, 'evil.example' ), '#550 server reader sanitizer strips backslash, protocol-relative, entity-encoded, and srcset evil.example URLs' );
mcp_assert( false !== strpos( $p550_clean, 'Payroll' ) && false !== strpos( $p550_clean, 'Proto' ) && false !== strpos( $p550_clean, 'Entity' ), '#550 server reader sanitizer preserves visible link text' );
mcp_assert( false !== strpos( $p550_clean, 'srcset="https://cdn.example.invalid/img.jpg?resize=800,600 800w, trend.jpg 1x"' ), '#550 server reader sanitizer preserves bare relative and comma-query srcset candidates' );
mcp_assert( false !== strpos( $p550_clean, 'href="/docs/payroll"' ) && false !== strpos( $p550_clean, 'href="https://wordpress.org/documentation/"' ) && false !== strpos( $p550_clean, 'href="#/read/' . $p6_colors . '"' ), '#550 server reader sanitizer preserves safe relative, HTTPS, and hash links' );

$p550_page = wp_insert_post(
	wp_slash(
		array(
			'post_type'    => 'page',
			'post_title'   => 'Backslash Link Page 550',
			'post_status'  => 'publish',
			'post_content' => "<!-- wp:paragraph -->\n" . $p550_raw_html . "\n<!-- /wp:paragraph -->",
			'post_author'  => 1,
		)
	)
);
mcp_assert( false !== strpos( get_post( $p550_page )->post_content, '/\\evil.example/phish' ), '#550 fixture stored literal backslash href in post_content' );
$p550_read = mcp_call( 'get-document', array( 'pageId' => $p550_page ) );
mcp_assert( false === strpos( $p550_read['html'], 'evil.example' ), '#550 get-document ability returns rendered HTML without backslash or protocol-relative hrefs' );
mcp_assert( false !== strpos( $p550_read['html'], 'href="/docs/payroll"' ), '#550 get-document ability keeps safe root-relative links' );
$p550_private = wp_insert_post(
	wp_slash(
		array(
			'post_type'    => 'page',
			'post_title'   => 'Private Backslash Page 550',
			'post_status'  => 'private',
			'post_content' => "<!-- wp:paragraph -->\n<p><a href=\"/\\evil.example/private\">Secret</a></p>\n<!-- /wp:paragraph -->",
			'post_author'  => 1,
		)
	)
);
wp_set_current_user( 3 );
mcp_denied( 'get-document', array( 'pageId' => $p550_private ), 403 );
wp_set_current_user( 1 );
mcp_feature( 6 );

// ============================================================================
// #7 — Insert blocks with a slash menu
// ============================================================================
$slash_q = mcp_call( 'list-block-types', array( 'query' => '/todo' ) );
mcp_assert( 1 === $slash_q['count'] && 'wp-mem/checklist' === $slash_q['blocks'][0]['name'], '#7 slash alias /todo should resolve wp-mem/checklist' );

$p7 = $blocks_make_page( 'Slash Menu Doc', "<!-- wp:heading -->\n<h2 class=\"wp-block-heading\">Project Plan</h2>\n<!-- /wp:heading -->" );
$ins_q = mcp_call( 'insert-block', array( 'pageId' => $p7, 'command' => '/quote', 'text' => 'Stay focused.', 'position' => 1 ) );
mcp_assert( 'core/quote' === $ins_q['block']['blockName'], '#7 /quote command inserts core/quote' );

$ins_c = mcp_call( 'insert-block', array( 'pageId' => $p7, 'command' => '/checklist', 'items' => array( 'Ship milestone' ), 'position' => 2 ) );
mcp_assert( 'wp-mem/checklist' === $ins_c['block']['blockName'], '#7 /checklist command inserts wp-mem/checklist' );

// Unknown slash command must fail without modifying the saved post.
$raw7_before = get_post( $p7 )->post_content;
mcp_denied( 'insert-block', array( 'pageId' => $p7, 'command' => '/nonexistent-widget', 'text' => 'Nope' ), 400 );
mcp_assert( get_post( $p7 )->post_content === $raw7_before, '#7 unknown slash command must leave document untouched' );

$r7 = mcp_call( 'get-document-blocks', array( 'pageId' => $p7 ) );
mcp_assert(
	array( 'core/heading', 'core/quote', 'wp-mem/checklist' ) === array_column( $r7['blocks'], 'blockName' ),
	'#7 earlier heading preserved and quote + checklist inserted in order'
);
mcp_assert( 'Project Plan' === $r7['blocks'][0]['text'] && 'Stay focused.' === $r7['blocks'][1]['text'] && 'Ship milestone' === $r7['blocks'][2]['text'], '#7 block texts match' );
// Verify additional slash command aliases (/h3, /ol, /warning).
$ins_h3 = mcp_call( 'insert-block', array( 'pageId' => $p7, 'command' => '/h3', 'text' => 'Subheading', 'position' => 3 ) );
mcp_assert( 'core/heading' === $ins_h3['block']['blockName'] && 3 === $ins_h3['block']['attrs']['level'], '#7 /h3 alias creates level-3 heading' );
$ins_ol = mcp_call( 'insert-block', array( 'pageId' => $p7, 'command' => '/ol', 'items' => array( 'Step 1', 'Step 2' ), 'position' => 4 ) );
mcp_assert( 'core/list' === $ins_ol['block']['blockName'] && true === $ins_ol['block']['attrs']['ordered'], '#7 /ol alias creates ordered list' );
mcp_feature( 7 );

// ============================================================================
// #8 — Type Markdown to format a block
// ============================================================================
$p8 = $blocks_make_page( 'Markdown Doc', "<!-- wp:paragraph -->\n<p>Existing intro.</p>\n<!-- /wp:paragraph -->" );
$md_input = implode(
	"\n\n",
	array(
		'## Agenda',
		"- Budget\n- Timeline",
		"1. First step\n2. Second step",
		'> Ship small increments.',
		'##NoSpace',
	)
);
$md_res = mcp_call( 'insert-markdown-blocks', array( 'pageId' => $p8, 'markdown' => $md_input, 'position' => 1 ) );
mcp_assert( 5 === $md_res['insertedCount'], '#8 expected 5 blocks inserted from markdown prefixes + literal line' );

$r8 = mcp_call( 'get-document-blocks', array( 'pageId' => $p8 ) );
mcp_assert( 6 === $r8['blockCount'], '#8 existing block preserved alongside 5 converted blocks' );
mcp_assert( 'Existing intro.' === $r8['blocks'][0]['text'], '#8 existing intro block preserved' );
mcp_assert( 'core/heading' === $r8['blocks'][1]['blockName'] && 2 === $r8['blocks'][1]['attrs']['level'] && 'Agenda' === $r8['blocks'][1]['text'], '#8 ## heading converted' );
mcp_assert( 'core/list' === $r8['blocks'][2]['blockName'] && false === $r8['blocks'][2]['attrs']['ordered'] && array( 'Budget', 'Timeline' ) === $r8['blocks'][2]['attrs']['items'], '#8 bullet list converted' );
mcp_assert( 'core/list' === $r8['blocks'][3]['blockName'] && true === $r8['blocks'][3]['attrs']['ordered'] && array( 'First step', 'Second step' ) === $r8['blocks'][3]['attrs']['items'], '#8 numbered list converted' );
mcp_assert( 'core/quote' === $r8['blocks'][4]['blockName'] && 'Ship small increments.' === $r8['blocks'][4]['text'], '#8 quote converted' );
mcp_assert( 'core/paragraph' === $r8['blocks'][5]['blockName'] && '##NoSpace' === $r8['blocks'][5]['text'], '#8 hash with no space stays literal paragraph' );

// Regression #8: Markdown task-list items (- [ ], - [x], * [X], [] , [x] ), literal edge cases, fenced code, and read-only denial.
$p8_tasks = $blocks_make_page( 'Markdown Task Lists' );
$md_tasks = implode(
	"\n\n",
	array(
		"- [ ] Open task\n- [x] Done task\n* [X] Shipped task\n- [ ] ",
		"[] Shortcut open\n[x] Shortcut done",
		'Keep [] inline',
		'[]NoSpace',
		'- [ ]NoSpace',
		'\[] Escaped shortcut',
		'- \[ ] Literal bullet',
		'\- [ ] Literal dash',
		"```\n- [ ] Code task\n```",
		"- Plain bullet\n- Second bullet",
		"1. Ordered item",
		'> Native quote',
	)
);
$md_task_res = mcp_call( 'insert-markdown-blocks', array( 'pageId' => $p8_tasks, 'markdown' => $md_tasks ) );
mcp_assert( 12 === $md_task_res['insertedCount'], '#8 expected 12 blocks from task-list and edge-case Markdown' );

$r8t = mcp_call( 'get-document-blocks', array( 'pageId' => $p8_tasks ) );
mcp_assert( 'wp-mem/checklist' === $r8t['blocks'][0]['blockName'], '#8 GFM task list maps to wp-mem/checklist' );
mcp_assert(
	array(
		array( 'text' => 'Open task', 'checked' => false ),
		array( 'text' => 'Done task', 'checked' => true ),
		array( 'text' => 'Shipped task', 'checked' => true ),
		array( 'text' => '', 'checked' => false ),
	) === array_map(
		static fn( array $it ): array => array( 'text' => $it['text'], 'checked' => $it['checked'] ),
		$r8t['blocks'][0]['attrs']['items']
	),
	'#8 GFM task items preserve checked states and empty task item'
);
mcp_assert( 'wp-mem/checklist' === $r8t['blocks'][1]['blockName'], '#8 standalone []/[x] lines map to wp-mem/checklist' );
mcp_assert(
	array(
		array( 'text' => 'Shortcut open', 'checked' => false ),
		array( 'text' => 'Shortcut done', 'checked' => true ),
	) === array_map(
		static fn( array $it ): array => array( 'text' => $it['text'], 'checked' => $it['checked'] ),
		$r8t['blocks'][1]['attrs']['items']
	),
	'#8 standalone shortcut lines preserve checked states'
);
mcp_assert( 'core/paragraph' === $r8t['blocks'][2]['blockName'] && 'Keep [] inline' === $r8t['blocks'][2]['text'], '#8 inline [] stays literal paragraph' );
mcp_assert( 'core/paragraph' === $r8t['blocks'][3]['blockName'] && '[]NoSpace' === $r8t['blocks'][3]['text'], '#8 []NoSpace stays literal paragraph' );
mcp_assert( 'core/list' === $r8t['blocks'][4]['blockName'] && array( '[ ]NoSpace' ) === $r8t['blocks'][4]['attrs']['items'], '#8 - [ ]NoSpace stays ordinary list item' );
mcp_assert( 'core/paragraph' === $r8t['blocks'][5]['blockName'] && '[] Escaped shortcut' === $r8t['blocks'][5]['text'], '#8 escaped shortcut stays literal paragraph' );
mcp_assert( 'core/list' === $r8t['blocks'][6]['blockName'] && array( '[ ] Literal bullet' ) === $r8t['blocks'][6]['attrs']['items'], '#8 escaped task bullet stays ordinary list item' );
mcp_assert( 'core/paragraph' === $r8t['blocks'][7]['blockName'] && '- [ ] Literal dash' === $r8t['blocks'][7]['text'], '#8 escaped leading dash stays literal paragraph' );
mcp_assert( 'core/code' === $r8t['blocks'][8]['blockName'] && '- [ ] Code task' === $r8t['blocks'][8]['attrs']['code'], '#8 fenced code block keeps task syntax literal' );
mcp_assert( 'core/list' === $r8t['blocks'][9]['blockName'] && false === $r8t['blocks'][9]['attrs']['ordered'], '#8 ordinary bullet list stays core/list' );
mcp_assert( 'core/list' === $r8t['blocks'][10]['blockName'] && true === $r8t['blocks'][10]['attrs']['ordered'], '#8 ordered list stays ordered core/list' );
mcp_assert( 'core/quote' === $r8t['blocks'][11]['blockName'] && 'Native quote' === $r8t['blocks'][11]['text'], '#8 > quote stays core/quote' );

wp_set_current_user( 3 );
mcp_denied( 'insert-markdown-blocks', array( 'pageId' => $p8_tasks, 'markdown' => '- [ ] Unauthorized' ), 403 );
wp_set_current_user( 1 );
mcp_feature( 8 );

// ============================================================================
// #9 — Actions on individual blocks (read/copy, duplicate, move, delete)
// ============================================================================
$p9_content = implode(
	"\n\n",
	array(
		'<!-- wp:paragraph {"anchor":"launch-plan"} --><p id="launch-plan"><strong>Launch</strong> day plan.</p><!-- /wp:paragraph -->',
		'<!-- wp:list --><ul class="wp-block-list"><!-- wp:list-item --><li>QA signoff</li><!-- /wp:list-item --><!-- wp:list-item --><li>Publish</li><!-- /wp:list-item --></ul><!-- /wp:list -->',
		'<!-- wp:paragraph --><p>Temporary scratch note.</p><!-- /wp:paragraph -->',
	)
);
$p9 = $blocks_make_page( 'Single Block Actions', $p9_content );
$r9 = mcp_call( 'get-document-blocks', array( 'pageId' => $p9 ) );
$para_ref    = $r9['blocks'][0]['blockRef'];
$list_ref    = $r9['blocks'][1]['blockRef'];
$scratch_ref = $r9['blocks'][2]['blockRef'];

// Read single block path for copying.
$copy_read = mcp_call( 'get-document-blocks', array( 'pageId' => $p9, 'blockRef' => $para_ref, 'includeMarkup' => true ) );
mcp_assert( 1 === count( $copy_read['blocks'] ) && false !== strpos( $copy_read['blocks'][0]['markup'], '<strong>Launch</strong>' ), '#9 single block read returns markup for copying' );

// Duplicate the formatted paragraph and verify fresh unique identity and deep link.
$dup9 = mcp_call( 'duplicate-blocks', array( 'pageId' => $p9, 'blockRef' => $para_ref, 'version' => $r9['version'] ) );
mcp_assert( 1 === $dup9['duplicatedCount'], '#9 duplicate count is 1' );
$dup_block = $dup9['duplicatedBlocks'][0];
mcp_assert( $dup_block['blockId'] !== $r9['blocks'][0]['blockId'], '#9 duplicated block must get a fresh wpMemBlockId' );
mcp_assert( $dup_block['anchor'] !== $r9['blocks'][0]['anchor'], '#9 duplicated block must get a unique anchor/deep link' );
mcp_assert( $dup_block['deepLink'] !== $r9['blocks'][0]['deepLink'] && '' !== $dup_block['deepLink'], '#9 duplicated block has unique deep link' );

// Move list block above the duplicated paragraph.
$mv9 = mcp_call( 'move-blocks', array( 'pageId' => $p9, 'blockRef' => $list_ref, 'beforeBlockRef' => $dup_block['blockRef'], 'version' => $dup9['version'] ) );
mcp_assert(
	array( 'core/paragraph', 'core/list', 'core/paragraph', 'core/paragraph' ) === array_column( $mv9['blocks'], 'blockName' ),
	'#9 list moved above duplicated paragraph'
);

// Delete temporary scratch paragraph and reload.
$del9 = mcp_call( 'delete-blocks', array( 'pageId' => $p9, 'blockRef' => $scratch_ref, 'version' => $mv9['version'] ) );
mcp_assert( 1 === $del9['deletedCount'] && 3 === $del9['blockCount'], '#9 deleted scratch block' );

$r9_final = mcp_call( 'get-document-blocks', array( 'pageId' => $p9 ) );
mcp_assert( array( 'core/paragraph', 'core/list', 'core/paragraph' ) === array_column( $r9_final['blocks'], 'blockName' ), '#9 final persisted order matches' );
mcp_assert( array( 'QA signoff', 'Publish' ) === $r9_final['blocks'][1]['attrs']['items'], '#9 nested list items survived move' );
mcp_assert( 'launch-plan' === $r9_final['blocks'][0]['anchor'], '#9 original manual anchor preserved' );
mcp_assert( $r9_final['blocks'][0]['deepLink'] !== $r9_final['blocks'][2]['deepLink'], '#9 original and duplicate retain unique deep links after reload' );
// Verify read without markup over GET query coercion works.
$no_markup9 = mcp_call( 'get-document-blocks', array( 'pageId' => $p9, 'includeMarkup' => false ) );
mcp_assert( '' === $no_markup9['blocks'][0]['markup'], '#9 includeMarkup=false omits serialized markup' );

// Copy (duplicate) list block to end of document and verify fresh nested identity.
$copy_to_end = mcp_call( 'duplicate-blocks', array( 'pageId' => $p9, 'blockRef' => $list_ref, 'position' => 3, 'version' => $r9_final['version'] ) );
mcp_assert( 4 === $copy_to_end['blockCount'] && $copy_to_end['duplicatedBlocks'][0]['blockId'] !== $r9_final['blocks'][1]['blockId'], '#9 copy-to-position creates distinct block ID' );
mcp_feature( 9 );

// ============================================================================
// #10 — Convert one block type to another
// ============================================================================
$p10_content = implode(
	"\n\n",
	array(
		'<!-- wp:paragraph --><p>See <a href="https://docs.example.com/api">API Guide</a> for token setup.</p><!-- /wp:paragraph -->',
		'<!-- wp:list --><ul class="wp-block-list"><!-- wp:list-item --><li>Draft agenda</li><!-- /wp:list-item --><!-- wp:list-item --><li>Share <a href="https://docs.example.com/releases">Release Notes</a> with QA</li><!-- /wp:list-item --></ul><!-- /wp:list -->',
		'<!-- wp:quote --><blockquote class="wp-block-quote"><!-- wp:paragraph --><p>Keep customer feedback visible.</p><!-- /wp:paragraph --></blockquote><!-- /wp:quote -->',
		'<!-- wp:separator --><hr class="wp-block-separator has-alpha-channel-opacity"/><!-- /wp:separator -->',
	)
);
$p10 = $blocks_make_page( 'Transform Blocks', $p10_content );
$r10 = mcp_call( 'get-document-blocks', array( 'pageId' => $p10 ) );
$p_id_before = $r10['blocks'][0]['blockId'];

// Paragraph -> Heading (retains inline link + wpMemBlockId) -> back to Paragraph.
$t1 = mcp_call( 'transform-block', array( 'pageId' => $p10, 'blockRef' => $r10['blocks'][0]['blockRef'], 'targetType' => 'heading', 'level' => 2 ) );
mcp_assert( 'core/heading' === $t1['toBlockName'], '#10 paragraph converted to heading' );
mcp_assert( false !== strpos( $t1['block']['innerHtml'], 'href="https://docs.example.com/api"' ), '#10 inline link preserved on paragraph->heading' );
mcp_assert( $p_id_before === $t1['block']['blockId'], '#10 stable wpMemBlockId preserved on paragraph->heading' );

$t1_back = mcp_call( 'transform-block', array( 'pageId' => $p10, 'blockRef' => $t1['block']['blockRef'], 'targetType' => 'paragraph' ) );
mcp_assert( 'core/paragraph' === $t1_back['toBlockName'] && $p_id_before === $t1_back['block']['blockId'], '#10 heading converted back to paragraph with same ID' );
mcp_assert( false !== strpos( $t1_back['block']['innerHtml'], 'href="https://docs.example.com/api"' ), '#10 inline link preserved on heading->paragraph' );

// List -> Checklist (retains items and inline link).
$t2 = mcp_call( 'transform-block', array( 'pageId' => $p10, 'blockRef' => $r10['blocks'][1]['blockRef'], 'targetType' => 'checklist' ) );
mcp_assert( 'wp-mem/checklist' === $t2['toBlockName'] && 2 === count( $t2['block']['attrs']['items'] ), '#10 list converted to checklist with 2 items' );
mcp_assert( false !== strpos( $t2['block']['attrs']['items'][1]['html'], 'https://docs.example.com/releases' ), '#10 inline link preserved in checklist item' );

// Quote -> Callout.
$t3 = mcp_call( 'transform-block', array( 'pageId' => $p10, 'blockRef' => $r10['blocks'][2]['blockRef'], 'targetType' => 'callout' ) );
mcp_assert( 'wp-mem/callout' === $t3['toBlockName'] && 'Keep customer feedback visible.' === $t3['block']['text'], '#10 quote converted to callout preserving text' );

// Incompatible separator -> heading conversion must fail without saving.
$raw10_before = get_post( $p10 )->post_content;
mcp_denied( 'transform-block', array( 'pageId' => $p10, 'blockRef' => 'pos:3', 'targetType' => 'heading' ), 400 );
mcp_assert( get_post( $p10 )->post_content === $raw10_before, '#10 incompatible separator conversion must not alter saved document' );

// Regression #10: lossless Quote <-> Callout (multi-paragraph + link + emphasis + citation), ordered nested List <-> Checklist, lossy decline, and read-only denial.
$p10_lossless_content = implode(
	"\n\n",
	array(
		'<!-- wp:quote --><blockquote class="wp-block-quote"><!-- wp:paragraph --><p>Read <strong>core</strong> <a href="https://docs.example.com/guide">Guide</a>.</p><!-- /wp:paragraph --><!-- wp:paragraph --><p>Follow rollout steps.</p><!-- /wp:paragraph --><cite>Team Handbook</cite></blockquote><!-- /wp:quote -->',
		'<!-- wp:list {"ordered":true} --><ol class="wp-block-list"><!-- wp:list-item --><li>Step one<!-- wp:list --><ul class="wp-block-list"><!-- wp:list-item --><li>Nested <em>check</em> with <a href="https://docs.example.com/sub">Spec</a></li><!-- /wp:list-item --></ul><!-- /wp:list --></li><!-- /wp:list-item --><!-- wp:list-item --><li>Step two</li><!-- /wp:list-item --></ol><!-- /wp:list -->',
		'<!-- wp:wp-mem/callout {"tone":"info","icon":"info"} -->' . "\n" . '<!-- wp:paragraph --><p>Checklist container</p><!-- /wp:paragraph -->' . "\n" . '<!-- wp:wp-mem/checklist {"items":[{"id":"n1","text":"Nested item","checked":false}]} /-->' . "\n" . '<!-- /wp:wp-mem/callout -->',
	)
);
$p10_ll = $blocks_make_page( 'Lossless Transforms', $p10_lossless_content );
$r10_ll = mcp_call( 'get-document-blocks', array( 'pageId' => $p10_ll ) );

// Quote -> Callout -> Quote preserves both paragraphs, link, emphasis, and citation.
$q_to_c = mcp_call( 'transform-block', array( 'pageId' => $p10_ll, 'blockRef' => $r10_ll['blocks'][0]['blockRef'], 'targetType' => 'callout', 'version' => $r10_ll['version'] ) );
mcp_assert( 'wp-mem/callout' === $q_to_c['toBlockName'], '#10 quote converted to callout' );
mcp_assert( 'Team Handbook' === $q_to_c['block']['attrs']['citation'], '#10 quote citation preserved on quote->callout' );
mcp_assert( 2 === count( $q_to_c['block']['innerBlocks'] ), '#10 multi-paragraph quote innerBlocks preserved on quote->callout' );
mcp_assert( false !== strpos( $q_to_c['block']['innerBlocks'][0]['innerHtml'], '<strong>core</strong>' ) && false !== strpos( $q_to_c['block']['innerBlocks'][0]['innerHtml'], 'https://docs.example.com/guide' ), '#10 inline emphasis and link preserved on quote->callout' );

$c_to_q = mcp_call( 'transform-block', array( 'pageId' => $p10_ll, 'blockRef' => $q_to_c['block']['blockRef'], 'targetType' => 'quote', 'version' => $q_to_c['version'] ) );
mcp_assert( 'core/quote' === $c_to_q['toBlockName'] && 'Team Handbook' === $c_to_q['block']['attrs']['citation'], '#10 citation preserved on callout->quote round-trip' );
mcp_assert( 2 === count( $c_to_q['block']['innerBlocks'] ) && 'Follow rollout steps.' === $c_to_q['block']['innerBlocks'][1]['text'], '#10 all paragraphs preserved on callout->quote round-trip' );
mcp_assert( false !== strpos( $c_to_q['block']['innerBlocks'][0]['innerHtml'], 'https://docs.example.com/guide' ), '#10 link preserved on callout->quote round-trip' );

// Ordered nested List -> Checklist -> List preserves ordered flag, nesting depth, and inline link/emphasis.
$l_to_cl = mcp_call( 'transform-block', array( 'pageId' => $p10_ll, 'blockRef' => $r10_ll['blocks'][1]['blockRef'], 'targetType' => 'checklist', 'version' => $c_to_q['version'] ) );
mcp_assert( 'wp-mem/checklist' === $l_to_cl['toBlockName'] && true === ( $l_to_cl['block']['attrs']['ordered'] ?? false ), '#10 ordered list flag preserved on list->checklist' );
mcp_assert( 3 === count( $l_to_cl['block']['attrs']['items'] ), '#10 nested list flattened with depth on list->checklist' );
mcp_assert( 1 === ( $l_to_cl['block']['attrs']['items'][1]['depth'] ?? 0 ), '#10 nested sublist item depth preserved on list->checklist' );
mcp_assert( false !== strpos( $l_to_cl['block']['attrs']['items'][1]['html'], '<em>check</em>' ) && false !== strpos( $l_to_cl['block']['attrs']['items'][1]['html'], 'https://docs.example.com/sub' ), '#10 nested sublist emphasis and link preserved on list->checklist' );

$cl_to_l = mcp_call( 'transform-block', array( 'pageId' => $p10_ll, 'blockRef' => $l_to_cl['block']['blockRef'], 'targetType' => 'list', 'version' => $l_to_cl['version'] ) );
mcp_assert( 'core/list' === $cl_to_l['toBlockName'] && true === $cl_to_l['block']['attrs']['ordered'], '#10 checklist->list restores ordered list (<ol>)' );
mcp_assert( 2 === count( $cl_to_l['block']['innerBlocks'] ) && 1 === count( $cl_to_l['block']['innerBlocks'][0]['innerBlocks'] ), '#10 checklist->list restores nested sublist block structure' );
mcp_assert( 'core/list' === $cl_to_l['block']['innerBlocks'][0]['innerBlocks'][0]['blockName'], '#10 nested sublist restored as core/list' );
mcp_assert( false !== strpos( $cl_to_l['block']['innerBlocks'][0]['innerBlocks'][0]['innerBlocks'][0]['innerHtml'], 'https://docs.example.com/sub' ), '#10 nested sublist link restored on checklist->list' );

// Lossy callout (contains nested non-paragraph block) -> paragraph must be declined cleanly without altering post.
$raw10_ll = get_post( $p10_ll )->post_content;
mcp_denied( 'transform-block', array( 'pageId' => $p10_ll, 'blockRef' => $r10_ll['blocks'][2]['blockRef'], 'targetType' => 'paragraph', 'version' => $cl_to_l['version'] ), 400 );
mcp_assert( get_post( $p10_ll )->post_content === $raw10_ll, '#10 lossy callout->paragraph rejected without altering saved content' );

wp_set_current_user( 3 );
mcp_denied( 'transform-block', array( 'pageId' => $p10_ll, 'blockRef' => $c_to_q['block']['blockRef'], 'targetType' => 'callout' ), 403 );
wp_set_current_user( 1 );
mcp_feature( 10 );

// ============================================================================
// #11 — Drag blocks into a new order (preserve nested toggle, anchors & IDs, stale guard)
// ============================================================================
$p11_content = implode(
	"\n\n",
	array(
		'<!-- wp:heading {"anchor":"annual-report"} --><h2 class="wp-block-heading" id="annual-report">Annual Report</h2><!-- /wp:heading -->',
		'<!-- wp:list --><ul class="wp-block-list"><!-- wp:list-item --><li>Q1 target</li><!-- /wp:list-item --><!-- wp:list-item --><li>Q2 target</li><!-- /wp:list-item --></ul><!-- /wp:list -->',
		'<!-- wp:details --><details class="wp-block-details"><summary>Notes</summary><!-- wp:paragraph --><p>Nested detail.</p><!-- /wp:paragraph --></details><!-- /wp:details -->',
		'<!-- wp:paragraph --><p>Closing note.</p><!-- /wp:paragraph -->',
	)
);
$p11 = $blocks_make_page( 'Drag Reorder', $p11_content );
$r11 = mcp_call( 'get-document-blocks', array( 'pageId' => $p11 ) );
$ids_before = array_column( $r11['blocks'], 'blockId' );
$v11_old    = $r11['version'];

// Move list block past nested toggle and closing note.
$mv11_down = mcp_call(
	'move-blocks',
	array(
		'pageId'        => $p11,
		'blockRef'      => $r11['blocks'][1]['blockRef'],
		'afterBlockRef' => $r11['blocks'][3]['blockRef'],
		'version'       => $v11_old,
	)
);
mcp_assert(
	array( 'core/heading', 'core/details', 'core/paragraph', 'core/list' ) === array_column( $mv11_down['blocks'], 'blockName' ),
	'#11 list moved past nested toggle and closing note'
);

// Guard against moving stale positions using the outdated version token.
mcp_denied(
	'move-blocks',
	array(
		'pageId'   => $p11,
		'blockRef' => 'pos:1',
		'toIndex'  => 0,
		'version'  => $v11_old,
	),
	409
);

// Move list back to index 1 and verify persisted order, nested toggle text, anchors, and original identities.
$mv11_back = mcp_call(
	'move-blocks',
	array(
		'pageId'   => $p11,
		'blockRef' => $r11['blocks'][1]['blockRef'],
		'toIndex'  => 1,
		'version'  => $mv11_down['version'],
	)
);
$r11_after = mcp_call( 'get-document-blocks', array( 'pageId' => $p11 ) );
mcp_assert( array( 'core/heading', 'core/list', 'core/details', 'core/paragraph' ) === array_column( $r11_after['blocks'], 'blockName' ), '#11 original order restored' );
mcp_assert( $ids_before === array_column( $r11_after['blocks'], 'blockId' ), '#11 original block identities preserved across moves' );
mcp_assert( 'annual-report' === $r11_after['blocks'][0]['anchor'], '#11 manual anchor preserved' );
mcp_assert( 'Notes' === $r11_after['blocks'][2]['attrs']['summary'] && 'Nested detail.' === $r11_after['blocks'][2]['innerBlocks'][0]['text'], '#11 nested toggle content intact' );
mcp_feature( 11 );

// ============================================================================
// #12 — Select several blocks together (move, copy/duplicate, delete range + atomic validation)
// ============================================================================
$p12_content = implode(
	"\n\n",
	array(
		'<!-- wp:paragraph --><p>Intro block</p><!-- /wp:paragraph -->',
		'<!-- wp:heading --><h2 class="wp-block-heading">Alpha heading</h2><!-- /wp:heading -->',
		'<!-- wp:paragraph --><p>Beta body</p><!-- /wp:paragraph -->',
		'<!-- wp:paragraph --><p>Closing block</p><!-- /wp:paragraph -->',
	)
);
$p12 = $blocks_make_page( 'Multi-Block Selection', $p12_content );
$r12 = mcp_call( 'get-document-blocks', array( 'pageId' => $p12 ) );
$alpha_ref   = $r12['blocks'][1]['blockRef'];
$beta_ref    = $r12['blocks'][2]['blockRef'];
$closing_ref = $r12['blocks'][3]['blockRef'];

// Reject range with an invalid endpoint without any partial save.
$raw12_before = get_post( $p12 )->post_content;
mcp_denied(
	'delete-blocks',
	array(
		'pageId' => $p12,
		'range'  => array( 'startBlockRef' => $alpha_ref, 'endBlockRef' => 'b-doesnotexist' ),
	),
	404
);
mcp_denied(
	'move-blocks',
	array(
		'pageId'    => $p12,
		'blockRefs' => array( $alpha_ref, 'b-invalid999' ),
		'toIndex'   => 0,
	),
	404
);
mcp_assert( get_post( $p12 )->post_content === $raw12_before, '#12 invalid selection endpoint must not cause partial save' );

// Move the two-block range [Alpha heading, Beta body] after Closing block.
$mv12 = mcp_call(
	'move-blocks',
	array(
		'pageId'        => $p12,
		'range'         => array( 'startBlockRef' => $alpha_ref, 'endBlockRef' => $beta_ref ),
		'afterBlockRef' => $closing_ref,
		'version'       => $r12['version'],
	)
);
mcp_assert(
	array( 'Intro block', 'Closing block', 'Alpha heading', 'Beta body' ) === array_column( $mv12['blocks'], 'text' ),
	'#12 two-block range moved together after Closing block'
);

// Duplicate the two-block range and verify fresh identities on duplicates.
$dup12 = mcp_call(
	'duplicate-blocks',
	array(
		'pageId'  => $p12,
		'range'   => array( 'startBlockRef' => $alpha_ref, 'endBlockRef' => $beta_ref ),
		'version' => $mv12['version'],
	)
);
mcp_assert( 2 === $dup12['duplicatedCount'] && 6 === $dup12['blockCount'], '#12 duplicated two-block range' );
mcp_assert(
	$dup12['duplicatedBlocks'][0]['blockId'] !== $r12['blocks'][1]['blockId'] &&
	$dup12['duplicatedBlocks'][1]['blockId'] !== $r12['blocks'][2]['blockId'],
	'#12 duplicated range received fresh unique block IDs'
);

// Delete the duplicated two-block range and verify untouched neighbors survive.
$del12 = mcp_call(
	'delete-blocks',
	array(
		'pageId'    => $p12,
		'blockRefs' => array(
			$dup12['duplicatedBlocks'][0]['blockRef'],
			$dup12['duplicatedBlocks'][1]['blockRef'],
		),
		'version'   => $dup12['version'],
	)
);
mcp_assert( 2 === $del12['deletedCount'], '#12 deleted two-block selection' );
mcp_assert(
	array( 'Intro block', 'Closing block', 'Alpha heading', 'Beta body' ) === array_column( $del12['blocks'], 'text' ),
	'#12 untouched neighbors intact after range delete'
);
// Reject reversed range (start > end) without touching document.
$raw12_after_del = get_post( $p12 )->post_content;
mcp_denied(
	'delete-blocks',
	array(
		'pageId' => $p12,
		'range'  => array( 'startBlockRef' => $beta_ref, 'endBlockRef' => $alpha_ref ),
	),
	400
);
mcp_assert( get_post( $p12 )->post_content === $raw12_after_del, '#12 reversed range rejected without saving' );
mcp_feature( 12 );

// ============================================================================
// #13 — Formatted code snippets (whitespace, XML, literal HTML entity, no XSS)
// ============================================================================
$p13 = $blocks_make_page( 'Code Snippets' );
$code_snippet = "\t<config>\n\t\t<flag>a & b</flag>\n\n\t\t<entity>&amp;</entity>\n\t\t<script>alert(1)</script>\n\t</config>";
$ins13 = mcp_call( 'insert-block', array( 'pageId' => $p13, 'type' => 'code', 'code' => $code_snippet ) );
mcp_assert( 'core/code' === $ins13['block']['blockName'], '#13 inserted core/code block' );

$r13 = mcp_call( 'get-document-blocks', array( 'pageId' => $p13 ) );
mcp_assert( $code_snippet === $r13['blocks'][0]['text'], '#13 stored code text must round-trip verbatim with tabs, blank lines, XML and &amp;' );
mcp_assert( $code_snippet === $r13['blocks'][0]['attrs']['code'], '#13 attrs.code matches exact snippet' );

$raw13      = get_post( $p13 )->post_content;
$rendered13 = wp_mem_document_render_content( get_post( $p13 ) );
mcp_assert( false === strpos( $raw13, '<script>' ) && false === strpos( $rendered13, '<script>' ), '#13 snippet must never become executable markup' );
mcp_assert( false !== strpos( $raw13, '&amp;amp;' ), '#13 literal &amp; entity must be escaped in storage' );

// Verify long line, Gutenberg numeric entities, and <br> line breaks round-trip verbatim through REST/MCP reads.
$long_line_snippet = "const url = \"https://example.test/api[0]\";\n  const payload = \"" . str_repeat( 'a', 200 ) . "\";";
$p13_long = $blocks_make_page(
	'Long Code Snippet',
	'<!-- wp:code --><pre class="wp-block-code"><code>const url = "https:&#47;&#47;example.test/api&#91;0&#93;";<br />  const payload = "' . str_repeat( 'a', 200 ) . '";</code></pre><!-- /wp:code -->'
);
$r13_long = mcp_call( 'get-document-blocks', array( 'pageId' => $p13_long ) );
mcp_assert( $long_line_snippet === $r13_long['blocks'][0]['text'], '#13 long line with Gutenberg numeric entities and <br> extracts verbatim' );

$p13_private = $blocks_make_page( 'Private Code', "<!-- wp:code --><pre class=\"wp-block-code\"><code>secret()</code></pre><!-- /wp:code -->", 'private' );
wp_set_current_user( 3 );
$reader_code_doc = mcp_call( 'get-document', array( 'pageId' => $p13 ) );
mcp_assert(
	str_contains( $reader_code_doc['html'], 'wp-block-code' )
	&& str_contains( $reader_code_doc['html'], '<code>' )
	&& str_contains( $reader_code_doc['html'], '&amp;amp;' ),
	'#13 authorized reader gets literal code block through get-document'
);
mcp_denied( 'get-document-blocks', array( 'pageId' => $p13 ), 403 );
mcp_denied( 'get-document', array( 'pageId' => $p13_private ), 403 );
wp_set_current_user( 1 );
mcp_feature( 13 );

// ============================================================================
// #14 — Simple grids inside documents (table with head/body/foot, row insert, col delete)
// ============================================================================
$p14 = $blocks_make_page( 'Comparison Grid' );

// Reject non-rectangular table input before saving.
$raw14_empty = get_post( $p14 )->post_content;
mcp_denied(
	'edit-table-block',
	array(
		'pageId'    => $p14,
		'operation' => 'create',
		'head'      => array( array( 'Plan', 'Storage', 'Price' ) ),
		'body'      => array( array( 'Starter', '10 GB' ) ), // Mismatched column count.
	),
	400
);
mcp_assert( get_post( $p14 )->post_content === $raw14_empty, '#14 malformed non-rectangular table rejected before saving' );

// Create structured table with head, body, foot and special HTML characters in a cell.
$tbl_create = mcp_call(
	'edit-table-block',
	array(
		'pageId'    => $p14,
		'operation' => 'create',
		'head'      => array( array( 'Plan', 'Storage', 'Price' ) ),
		'body'      => array(
			array( 'Starter', '10 GB', '$0' ),
			array( 'Business <Pro>', '1 TB', '$25' ),
		),
		'foot'      => array( array( 'Summary', '2 tiers', '$25' ) ),
	)
);
$tbl_ref = $tbl_create['blockRef'];
mcp_assert( 3 === $tbl_create['table']['columnCount'] && 2 === $tbl_create['table']['rowCount'], '#14 table created with 3 columns and 2 body rows' );

// Reject inserting a row with wrong column count.
mcp_denied(
	'edit-table-block',
	array(
		'pageId'    => $p14,
		'operation' => 'insert-row',
		'blockRef'  => $tbl_ref,
		'section'   => 'body',
		'rowIndex'  => 1,
		'cells'     => array( 'Team', '100 GB' ),
	),
	400
);

// Insert a row at body index 1.
$tbl_row = mcp_call(
	'edit-table-block',
	array(
		'pageId'    => $p14,
		'operation' => 'insert-row',
		'blockRef'  => $tbl_ref,
		'section'   => 'body',
		'rowIndex'  => 1,
		'cells'     => array( 'Team', '100 GB', '$12' ),
		'version'   => $tbl_create['version'],
	)
);
mcp_assert( 3 === $tbl_row['table']['rowCount'] && array( 'Team', '100 GB', '$12' ) === $tbl_row['table']['body'][1], '#14 inserted Team row at index 1' );

// Delete the middle "Storage" column (index 1) across head, body, and foot.
$tbl_del_col = mcp_call(
	'edit-table-block',
	array(
		'pageId'      => $p14,
		'operation'   => 'delete-column',
		'blockRef'    => $tbl_ref,
		'columnIndex' => 1,
		'version'     => $tbl_row['version'],
	)
);
$r14 = mcp_call( 'get-document-blocks', array( 'pageId' => $p14 ) );
$final_table = $r14['blocks'][0]['attrs']['table'];
mcp_assert( array( array( 'Plan', 'Price' ) ) === $final_table['head'], '#14 head aligned after column deletion' );
mcp_assert(
	array(
		array( 'Starter', '$0' ),
		array( 'Team', '$12' ),
		array( 'Business <Pro>', '$25' ),
	) === $final_table['body'],
	'#14 body aligned and escaped cell text preserved'
);
mcp_assert( array( array( 'Summary', '$25' ) ) === $final_table['foot'], '#14 foot aligned after column deletion' );
mcp_assert( false !== strpos( get_post( $p14 )->post_content, 'Business &lt;Pro&gt;' ), '#14 cell HTML characters must be escaped in persisted markup' );
// Update a cell, insert a column, and verify last-column / last-body-row protections.
$tbl_cell = mcp_call(
	'edit-table-block',
	array(
		'pageId'      => $p14,
		'operation'   => 'update-cell',
		'blockRef'    => $tbl_ref,
		'section'     => 'body',
		'rowIndex'    => 0,
		'columnIndex' => 1,
		'value'       => 'Free',
		'version'     => $tbl_del_col['version'],
	)
);
mcp_assert( 'Free' === $tbl_cell['table']['body'][0][1], '#14 update-cell updates targeted cell' );

$tbl_add_col = mcp_call(
	'edit-table-block',
	array(
		'pageId'      => $p14,
		'operation'   => 'insert-column',
		'blockRef'    => $tbl_ref,
		'columnIndex' => 2,
		'headCells'   => array( 'SLA' ),
		'bodyCells'   => array( 'Community', '99.5%', '99.9%' ),
		'footCells'   => array( 'N/A' ),
		'version'     => $tbl_cell['version'],
	)
);
mcp_assert( 3 === $tbl_add_col['table']['columnCount'] && 'SLA' === $tbl_add_col['table']['head'][0][2], '#14 insert-column keeps all sections aligned' );

$tbl_del_row = mcp_call(
	'edit-table-block',
	array(
		'pageId'    => $p14,
		'operation' => 'delete-row',
		'blockRef'  => $tbl_ref,
		'section'   => 'body',
		'rowIndex'  => 2,
		'version'   => $tbl_add_col['version'],
	)
);
mcp_assert( 2 === $tbl_del_row['table']['rowCount'], '#14 delete-row removes targeted body row' );

mcp_denied( 'edit-table-block', array( 'pageId' => $p14, 'operation' => 'delete-column', 'blockRef' => $tbl_ref, 'columnIndex' => 99 ), 400 );

// Verify rendered document retains thead/tbody/tfoot markup and enforces capability restrictions.
$doc14 = mcp_call( 'get-document', array( 'pageId' => $p14 ) );
mcp_assert(
	str_contains( $doc14['html'], '<thead><tr><th>Plan</th><th>Price</th><th>SLA</th></tr></thead>' )
	&& str_contains( $doc14['html'], '<tfoot><tr><td>Summary</td><td>$25</td><td>N/A</td></tr></tfoot>' ),
	'#14 get-document preserves table header and footer markup'
);
$p14_private = $blocks_make_page( 'Private Table', get_post( $p14 )->post_content, 'private' );
wp_set_current_user( 3 );
$reader_doc14 = mcp_call( 'get-document', array( 'pageId' => $p14 ) );
mcp_assert( str_contains( $reader_doc14['html'], 'wp-block-table' ) && str_contains( $reader_doc14['html'], '<td>Free</td>' ), '#14 authorized reader sees updated table cells through get-document' );
mcp_denied( 'edit-table-block', array( 'pageId' => $p14, 'operation' => 'update-cell', 'blockRef' => $tbl_ref, 'section' => 'body', 'rowIndex' => 0, 'columnIndex' => 1, 'value' => 'Hacked' ), 403 );
mcp_denied( 'get-document', array( 'pageId' => $p14_private ), 403 );
wp_set_current_user( 1 );
mcp_feature( 14 );

// ============================================================================
// #24 — Links between pages (permitted lookup, link, retarget, backlinks)
// ============================================================================
wp_set_current_user( 1 );
$target_a  = $blocks_make_page( 'Release Checklist Target', '<!-- wp:paragraph --><p>Checklist body.</p><!-- /wp:paragraph -->', 'publish', 1 );
$target_b  = $blocks_make_page( 'Hotfix Runbook Target', '<!-- wp:paragraph --><p>Hotfix steps.</p><!-- /wp:paragraph -->', 'publish', 1 );
$trashed_p = $blocks_make_page( 'Old Release Plan Target', '<!-- wp:paragraph --><p>Retired.</p><!-- /wp:paragraph -->', 'publish', 1 );
wp_trash_post( $trashed_p );
$private_p = $blocks_make_page( 'Secret Release Budget', '<!-- wp:paragraph --><p>Confidential.</p><!-- /wp:paragraph -->', 'private', 1 );

// Verify search-link-targets excludes trashed pages for admin and private pages for subscriber.
$lookup_admin = mcp_call( 'search-link-targets', array( 'query' => 'Release' ) );
$admin_ids    = array_column( $lookup_admin['pages'], 'id' );
mcp_assert( in_array( $target_a, $admin_ids, true ), '#24 readable target included in lookup' );
mcp_assert( ! in_array( $trashed_p, $admin_ids, true ), '#24 trashed page excluded from lookup' );

wp_set_current_user( 3 );
$lookup_reader = mcp_call( 'search-link-targets', array( 'query' => 'Release' ) );
$reader_ids    = array_column( $lookup_reader['pages'], 'id' );
mcp_assert( in_array( $target_a, $reader_ids, true ), '#24 published target visible to subscriber' );
mcp_assert( ! in_array( $private_p, $reader_ids, true ), '#24 private page hidden from subscriber lookup' );
mcp_assert( ! in_array( $trashed_p, $reader_ids, true ), '#24 trashed page hidden from subscriber lookup' );

// Link phrase "release guide" to Release Checklist Target, verify visible label and backlinks.
wp_set_current_user( 1 );
$guide = $blocks_make_page( 'Shipping Guide', '<!-- wp:paragraph --><p>Read the release guide before shipping.</p><!-- /wp:paragraph -->' );
$rg    = mcp_call( 'get-document-blocks', array( 'pageId' => $guide ) );
$gb    = $rg['blocks'][0]['blockRef'];

// Reject linking to trashed target.
mcp_denied(
	'format-inline-text',
	array(
		'pageId'       => $guide,
		'blockRef'     => $gb,
		'action'       => 'add',
		'format'       => 'link',
		'text'         => 'release guide',
		'targetPageId' => $trashed_p,
	),
	403
);

$linked = mcp_call(
	'format-inline-text',
	array(
		'pageId'       => $guide,
		'blockRef'     => $gb,
		'action'       => 'add',
		'format'       => 'link',
		'text'         => 'release guide',
		'targetPageId' => $target_a,
		'version'      => $rg['version'],
	)
);
mcp_assert( $target_a === $linked['targetPageId'], '#24 linked phrase to target_a' );
mcp_assert( 'Read the release guide before shipping.' === $linked['block']['text'], '#24 visible text preserved when linking' );
$bl_a1 = wp_mem_feature_26_get_visible_backlinks( $target_a, 1 );
mcp_assert( in_array( $guide, array_column( $bl_a1, 'id' ), true ), '#24 backlinks index updated for target_a on save' );

// Retarget link to Hotfix Runbook Target without losing label; verify backlinks move from target_a to target_b.
$retargeted = mcp_call(
	'format-inline-text',
	array(
		'pageId'       => $guide,
		'blockRef'     => $gb,
		'action'       => 'update',
		'format'       => 'link',
		'text'         => 'release guide',
		'targetPageId' => $target_b,
		'version'      => $linked['version'],
	)
);
mcp_assert( $target_b === $retargeted['targetPageId'], '#24 retargeted link to target_b' );
mcp_assert( 'Read the release guide before shipping.' === $retargeted['block']['text'], '#24 visible label preserved on retarget' );
mcp_assert( false !== strpos( $retargeted['block']['innerHtml'], get_permalink( $target_b ) ), '#24 href updated to target_b permalink' );

$bl_a2 = wp_mem_feature_26_get_visible_backlinks( $target_a, 1 );
$bl_b2 = wp_mem_feature_26_get_visible_backlinks( $target_b, 1 );
mcp_assert( ! in_array( $guide, array_column( $bl_a2, 'id' ), true ), '#24 old target_a backlink removed after retarget' );
mcp_assert( in_array( $guide, array_column( $bl_b2, 'id' ), true ), '#24 new target_b backlink added after retarget' );

// Guest editor (subscriber with edit grant on $guide) cannot link to inaccessible private page.
wp_mem_sharing_save_grants(
	$guide,
	array(
		array(
			'page_id'    => $guide,
			'user_id'    => 3,
			'level'      => 'edit',
			'revoked_at' => 0,
			'expires_at' => 0,
		),
	)
);
wp_set_current_user( 3 );
mcp_denied(
	'format-inline-text',
	array(
		'pageId'       => $guide,
		'blockRef'     => $gb,
		'action'       => 'update',
		'format'       => 'link',
		'text'         => 'release guide',
		'targetPageId' => $private_p,
	),
	403
);
wp_set_current_user( 1 );

// Regression #491: search-link-targets finds Internal, Private, Draft, and granted pages,
// enforces password locks, trash, revocation, public search isolation, many inaccessible
// matches ordered before a readable one, and protects wider-audience labels/paths/counts.
$prefix_internal = wp_insert_post(
	array(
		'post_type'    => 'page',
		'post_status'  => 'private',
		'post_title'   => 'Link491 Internal Guide',
		'post_content' => '<!-- wp:paragraph --><p>Internal guide body.</p><!-- /wp:paragraph -->',
		'post_author'  => 1,
		'meta_input'   => array( '_wp_mem_audience' => 'internal' ),
	),
	true
);
$prefix_private = $blocks_make_page( 'Link491 Private Plan', '<!-- wp:paragraph --><p>Private plan body.</p><!-- /wp:paragraph -->', 'private', 1 );
$prefix_draft   = $blocks_make_page( 'Link491 Draft Notes', '<!-- wp:paragraph --><p>Draft notes body.</p><!-- /wp:paragraph -->', 'draft', 1 );
$prefix_locked  = wp_insert_post(
	array(
		'post_type'     => 'page',
		'post_status'   => 'publish',
		'post_title'    => 'Link491 Password Locked',
		'post_content'  => '<!-- wp:paragraph --><p>Locked body.</p><!-- /wp:paragraph -->',
		'post_author'   => 1,
		'post_password' => 'secret491',
		'meta_input'    => array( '_wp_mem_explicit_public' => '1' ),
	),
	true
);
$prefix_trashed = $blocks_make_page( 'Link491 Trashed Doc', '<!-- wp:paragraph --><p>Trashed body.</p><!-- /wp:paragraph -->', 'publish', 1 );
wp_trash_post( $prefix_trashed );

// Editor (user 2) finds Internal, Private, Draft, and Locked (can edit_post), excludes Trashed,
// and receives ID-based URLs for non-public targets.
wp_set_current_user( 2 );
$ed_491     = mcp_call( 'search-link-targets', array( 'query' => 'Link491' ) );
$ed_491_ids = array_column( $ed_491['pages'], 'id' );
mcp_assert( in_array( $prefix_internal, $ed_491_ids, true ), '#491 editor finds Internal page via search-link-targets' );
mcp_assert( in_array( $prefix_private, $ed_491_ids, true ), '#491 editor finds Private page via search-link-targets' );
mcp_assert( in_array( $prefix_draft, $ed_491_ids, true ), '#491 editor finds Draft page via search-link-targets' );
mcp_assert( ! in_array( $prefix_trashed, $ed_491_ids, true ), '#491 trashed page excluded from search-link-targets' );
$ed_491_by_id = array_column( $ed_491['pages'], null, 'id' );
mcp_assert( str_contains( $ed_491_by_id[ $prefix_internal ]['url'], 'page_id=' . $prefix_internal ), '#491 Internal target uses ID-based URL' );
mcp_assert( str_contains( $ed_491_by_id[ $prefix_private ]['url'], 'page_id=' . $prefix_private ), '#491 Private target uses ID-based URL' );

// Restricted subscriber (user 3) finds Internal page, hides Private, Draft, Password-locked, and Trashed.
wp_set_current_user( 3 );
$rd_491     = mcp_call( 'search-link-targets', array( 'query' => 'Link491' ) );
$rd_491_ids = array_column( $rd_491['pages'], 'id' );
mcp_assert( in_array( $prefix_internal, $rd_491_ids, true ), '#491 site member finds Internal page via search-link-targets' );
mcp_assert( ! in_array( $prefix_private, $rd_491_ids, true ), '#491 restricted reader cannot see Private page in search-link-targets' );
mcp_assert( ! in_array( $prefix_draft, $rd_491_ids, true ), '#491 restricted reader cannot see Draft page in search-link-targets' );
mcp_assert( ! in_array( $prefix_locked, $rd_491_ids, true ), '#491 restricted reader cannot see password-locked page in search-link-targets' );
mcp_assert( ! in_array( $prefix_trashed, $rd_491_ids, true ), '#491 restricted reader cannot see trashed page in search-link-targets' );

// Individual grant exposes Private + Draft targets; revocation hides them again immediately.
wp_set_current_user( 1 );
wp_mem_sharing_save_grants(
	$prefix_private,
	array(
		array( 'id' => 'grt_491_priv', 'page_id' => $prefix_private, 'user_id' => 3, 'level' => 'view', 'created_at' => time(), 'revoked_at' => 0 ),
	)
);
wp_mem_sharing_save_grants(
	$prefix_draft,
	array(
		array( 'id' => 'grt_491_draft', 'page_id' => $prefix_draft, 'user_id' => 3, 'level' => 'view', 'created_at' => time(), 'revoked_at' => 0 ),
	)
);
wp_set_current_user( 3 );
$rd_491_granted     = mcp_call( 'search-link-targets', array( 'query' => 'Link491' ) );
$rd_491_granted_ids = array_column( $rd_491_granted['pages'], 'id' );
mcp_assert( in_array( $prefix_private, $rd_491_granted_ids, true ), '#491 granted Private page appears in search-link-targets' );
mcp_assert( in_array( $prefix_draft, $rd_491_granted_ids, true ), '#491 granted Draft page appears in search-link-targets' );

wp_set_current_user( 1 );
wp_mem_sharing_save_grants( $prefix_private, array() );
wp_mem_sharing_save_grants( $prefix_draft, array() );
wp_set_current_user( 3 );
$rd_491_revoked     = mcp_call( 'search-link-targets', array( 'query' => 'Link491' ) );
$rd_491_revoked_ids = array_column( $rd_491_revoked['pages'], 'id' );
mcp_assert( ! in_array( $prefix_private, $rd_491_revoked_ids, true ), '#491 revoked Private page hidden from search-link-targets' );
mcp_assert( ! in_array( $prefix_draft, $rd_491_revoked_ids, true ), '#491 revoked Draft page hidden from search-link-targets' );

// Verify public /wp/v2/search is NOT broadened and /wp-mem/v1/link-targets requires auth.
wp_set_current_user( 0 );
$pub_search_req = new WP_REST_Request( 'GET', '/wp/v2/search' );
$pub_search_req->set_param( 'search', 'Link491' );
$pub_search_req->set_param( 'type', 'post' );
$pub_search_res  = rest_do_request( $pub_search_req );
$pub_search_ids  = is_array( $pub_search_res->get_data() ) ? array_column( $pub_search_res->get_data(), 'id' ) : array();
mcp_assert( ! in_array( $prefix_internal, $pub_search_ids, true ), '#491 public /wp/v2/search never exposes Internal pages' );
mcp_assert( ! in_array( $prefix_private, $pub_search_ids, true ), '#491 public /wp/v2/search never exposes Private pages' );
mcp_assert( ! in_array( $prefix_draft, $pub_search_ids, true ), '#491 public /wp/v2/search never exposes Draft pages' );

$anon_targets_req = new WP_REST_Request( 'GET', '/wp-mem/v1/link-targets' );
$anon_targets_req->set_param( 'search', 'Link491' );
$anon_targets_res = rest_do_request( $anon_targets_req );
mcp_assert( 401 === $anon_targets_res->get_status(), '#491 unauthenticated /wp-mem/v1/link-targets returns 401' );

// Verify many inaccessible matches (> 100 batch size) ordered before a readable match still surface the readable match.
wp_set_current_user( 1 );
for ( $i = 1; $i <= 110; $i++ ) {
	$blocks_make_page( sprintf( 'A%03d Flood491 Secret', $i ), '<!-- wp:paragraph --><p>Hidden.</p><!-- /wp:paragraph -->', 'private', 1 );
}
$flood_readable = wp_insert_post(
	array(
		'post_type'    => 'page',
		'post_status'  => 'private',
		'post_title'   => 'Z999 Flood491 Readable',
		'post_content' => '<!-- wp:paragraph --><p>Readable internal page.</p><!-- /wp:paragraph -->',
		'post_author'  => 1,
		'meta_input'   => array( '_wp_mem_audience' => 'internal' ),
	),
	true
);
wp_set_current_user( 3 );
$flood_res = mcp_call( 'search-link-targets', array( 'query' => 'Flood491', 'limit' => 5 ) );
mcp_assert( 1 === $flood_res['count'] && array( $flood_readable ) === array_column( $flood_res['pages'], 'id' ), '#491 search-link-targets finds readable match after 110 inaccessible matches without leaking count' );

// Verify wider-audience source protects generated labels, paths, backlinks, and Related pages with no wiki configured.
wp_set_current_user( 1 );
$pub_491_src = $blocks_make_page(
	'Public 491 Hub',
	sprintf(
		'<!-- wp:paragraph --><p>See <a href="%1$s" data-type="page" data-id="%2$d">Link491 Private Plan</a> and <a href="%3$s" data-type="page" data-id="%4$d">Link491 Internal Guide</a> plus custom pointer.</p><!-- /wp:paragraph -->',
		esc_url( add_query_arg( 'page_id', $prefix_private, home_url( '/' ) ) ),
		$prefix_private,
		esc_url( add_query_arg( 'page_id', $prefix_internal, home_url( '/' ) ) ),
		$prefix_internal
	),
	'publish',
	1
);
$pub_491_raw = get_post( $pub_491_src )->post_content;
mcp_assert( ! str_contains( $pub_491_raw, 'Link491 Private Plan' ), '#491 wider-audience public source does not persist restricted target generated title' );
mcp_assert( ! str_contains( $pub_491_raw, 'Link491 Internal Guide' ), '#491 wider-audience public source does not persist internal target generated title' );

$pub_491_blocks = mcp_call( 'get-document-blocks', array( 'pageId' => $pub_491_src ) );
mcp_call(
	'format-inline-text',
	array(
		'pageId'       => $pub_491_src,
		'blockRef'     => $pub_491_blocks['blocks'][0]['blockRef'],
		'action'       => 'add',
		'format'       => 'link',
		'text'         => 'custom pointer',
		'targetPageId' => $prefix_private,
		'version'      => $pub_491_blocks['version'],
	)
);

// Admin sees live titles, links, and both targets in Related pages, plus deduplicated backlink on private/internal targets.
$admin_491_doc = mcp_call( 'get-document', array( 'pageId' => $pub_491_src ) );
mcp_assert( str_contains( $admin_491_doc['html'], 'Link491 Private Plan' ), '#491 authorized editor sees live Private target title on render' );
mcp_assert( str_contains( $admin_491_doc['html'], 'Link491 Internal Guide' ), '#491 authorized editor sees live Internal target title on render' );
mcp_assert( str_contains( $admin_491_doc['html'], 'custom pointer' ), '#491 custom link text preserved' );
$admin_491_bl = mcp_call( 'get-backlinks', array( 'pageId' => $prefix_private ) );
mcp_assert( 1 === $admin_491_bl['count'] && array( $pub_491_src ) === array_column( $admin_491_bl['backlinks'], 'id' ), '#491 deduplicated backlink indexed on Private target with no wiki' );

// Reader sees Internal target live title + link + Related page, but NEVER Private target title, href, or Related page.
wp_set_current_user( 3 );
$reader_491_doc = mcp_call( 'get-document', array( 'pageId' => $pub_491_src ) );
mcp_assert( str_contains( $reader_491_doc['html'], 'Link491 Internal Guide' ), '#491 site member sees live Internal target title on render' );
mcp_assert( ! str_contains( $reader_491_doc['html'], 'Link491 Private Plan' ), '#491 restricted reader never sees Private target generated title' );
mcp_assert( ! str_contains( $reader_491_doc['html'], 'page_id=' . $prefix_private ), '#491 restricted reader never receives href to unreadable Private target' );
mcp_assert( str_contains( $reader_491_doc['html'], 'custom pointer' ), '#491 custom prose kept without href for unauthorized reader' );
$reader_491_rel_ids = array_column( $reader_491_doc['relatedPages'] ?? array(), 'id' );
mcp_assert( in_array( $prefix_internal, $reader_491_rel_ids, true ), '#491 site member sees Internal target in relatedPages' );
mcp_assert( ! in_array( $prefix_private, $reader_491_rel_ids, true ), '#491 restricted reader never sees Private target in relatedPages' );
mcp_denied( 'get-document', array( 'pageId' => $prefix_private ), 403 );
mcp_denied( 'get-backlinks', array( 'pageId' => $prefix_private ), 403 );
$reader_int_bl = mcp_call( 'get-backlinks', array( 'pageId' => $prefix_internal ) );
mcp_assert( 1 === $reader_int_bl['count'] && array( $pub_491_src ) === array_column( $reader_int_bl['backlinks'], 'id' ), '#491 site member sees backlink on Internal target with no wiki' );

// Regression #491 review fixes:
// (a) Auto-draft source context accepted ONLY for its authenticated author (never as a link target or for other users).
wp_set_current_user( 2 );
$ed_autodraft = wp_insert_post(
	array(
		'post_type'   => 'page',
		'post_status' => 'auto-draft',
		'post_title'  => 'Link491 AutoDraft Source',
		'post_author' => 2,
	),
	true
);
$ad_req_author = new WP_REST_Request( 'GET', '/wp-mem/v1/link-targets' );
$ad_req_author->set_param( 'search', 'Link491' );
$ad_req_author->set_param( 'source_id', $ed_autodraft );
$ad_res_author = rest_do_request( $ad_req_author )->get_data();
$ad_by_id      = array_column( $ad_res_author['pages'] ?? array(), null, 'id' );
mcp_assert( ! isset( $ad_by_id[ $ed_autodraft ] ), '#491 auto-draft must never appear as a link target' );
mcp_assert( 'Link491 Internal Guide' === ( $ad_by_id[ $prefix_internal ]['completionLabel'] ?? '' ), '#491 author editable auto-draft keeps real completionLabel for Internal target' );
mcp_assert( 'Link491 Private Plan' === ( $ad_by_id[ $prefix_private ]['completionLabel'] ?? '' ), '#491 author editable auto-draft keeps real completionLabel for Private target' );

// Planned public visibility on the auto-draft still protects restricted labels.
update_post_meta( $ed_autodraft, '_wp_mem_audience', 'public' );
$ad_res_planned = rest_do_request( $ad_req_author )->get_data();
$ad_planned_map = array_column( $ad_res_planned['pages'] ?? array(), null, 'id' );
mcp_assert( 'Restricted page' === ( $ad_planned_map[ $prefix_private ]['completionLabel'] ?? '' ), '#491 auto-draft with planned public visibility protects restricted completionLabel' );
delete_post_meta( $ed_autodraft, '_wp_mem_audience' );

// Another user (admin, user 1) passing user 2's auto-draft ID cannot use it as source context.
wp_set_current_user( 1 );
$ad_req_other = new WP_REST_Request( 'GET', '/wp-mem/v1/link-targets' );
$ad_req_other->set_param( 'search', 'Link491' );
$ad_req_other->set_param( 'source_id', $ed_autodraft );
$ad_res_other = rest_do_request( $ad_req_other )->get_data();
$ad_other_map = array_column( $ad_res_other['pages'] ?? array(), null, 'id' );
mcp_assert( ! isset( $ad_other_map[ $ed_autodraft ] ), '#491 another user auto-draft never appears as link target' );
mcp_assert( 'Restricted page' === ( $ad_other_map[ $prefix_private ]['completionLabel'] ?? '' ), '#491 another user auto-draft source_id is rejected conservatively' );

// Comma-separated exclude parameter on /wp-mem/v1/link-targets excludes all specified IDs.
$excl_req = new WP_REST_Request( 'GET', '/wp-mem/v1/link-targets' );
$excl_req->set_param( 'search', 'Link491' );
$excl_req->set_param( 'exclude', $prefix_internal . ',' . $prefix_private );
$excl_ids = array_column( rest_do_request( $excl_req )->get_data()['pages'] ?? array(), 'id' );
mcp_assert( ! in_array( $prefix_internal, $excl_ids, true ) && ! in_array( $prefix_private, $excl_ids, true ), '#491 comma-separated exclude removes all specified page IDs' );

// (b) Legacy _wp_mem_allowed_user_ids follows actual workspace read permissions (editor can read, subscriber denied until granted, denied on revocation).
wp_set_current_user( 1 );
$legacy_priv = $blocks_make_page( 'Link491 Legacy Allowlist', '<!-- wp:paragraph --><p>Legacy allowlist private content.</p><!-- /wp:paragraph -->', 'private', 1 );
update_post_meta( $legacy_priv, '_wp_mem_allowed_user_ids', array( 1 ) );
$legacy_src = $blocks_make_page(
	'Link491 Legacy Host',
	sprintf(
		'<!-- wp:paragraph --><p>Ref <a href="%1$s" data-type="page" data-id="%2$d">Link491 Legacy Allowlist</a>.</p><!-- /wp:paragraph -->',
		esc_url( add_query_arg( 'page_id', $legacy_priv, home_url( '/' ) ) ),
		$legacy_priv
	),
	'publish',
	1
);
// Editor (user 2) can read via workspace despite not being in legacy _wp_mem_allowed_user_ids.
wp_set_current_user( 2 );
$ed_legacy_doc = mcp_call( 'get-document', array( 'pageId' => $legacy_priv ) );
mcp_assert( 'Link491 Legacy Allowlist' === $ed_legacy_doc['title'], '#491 editor can read legacy-allowlist private page in workspace' );
$ed_legacy_lookup = mcp_call( 'search-link-targets', array( 'query' => 'Legacy Allowlist' ) );
mcp_assert( in_array( $legacy_priv, array_column( $ed_legacy_lookup['pages'], 'id' ), true ), '#491 editor finds legacy-allowlist private page via search-link-targets' );
$ed_legacy_host = mcp_call( 'get-document', array( 'pageId' => $legacy_src ) );
mcp_assert( str_contains( $ed_legacy_host['html'], 'Link491 Legacy Allowlist' ), '#491 editor sees resolved live link for legacy-allowlist private page' );

// Subscriber (user 3) cannot read via workspace -> denied lookup and render until granted, and denied again on revocation.
wp_set_current_user( 3 );
mcp_denied( 'get-document', array( 'pageId' => $legacy_priv ), 403 );
$rd_legacy_before = mcp_call( 'search-link-targets', array( 'query' => 'Legacy Allowlist' ) );
mcp_assert( ! in_array( $legacy_priv, array_column( $rd_legacy_before['pages'], 'id' ), true ), '#491 subscriber without grant cannot find legacy-allowlist private page' );
$rd_legacy_host_before = mcp_call( 'get-document', array( 'pageId' => $legacy_src ) );
mcp_assert( ! str_contains( $rd_legacy_host_before['html'], 'Link491 Legacy Allowlist' ), '#491 subscriber without grant cannot see legacy-allowlist title on render' );

wp_set_current_user( 1 );
wp_mem_sharing_save_grants(
	$legacy_priv,
	array(
		array( 'id' => 'grt_491_legacy', 'page_id' => $legacy_priv, 'user_id' => 3, 'level' => 'view', 'created_at' => time(), 'revoked_at' => 0 ),
	)
);
wp_set_current_user( 3 );
$rd_legacy_granted = mcp_call( 'search-link-targets', array( 'query' => 'Legacy Allowlist' ) );
mcp_assert( in_array( $legacy_priv, array_column( $rd_legacy_granted['pages'], 'id' ), true ), '#491 granted subscriber finds legacy-allowlist private page' );
$rd_legacy_host_granted = mcp_call( 'get-document', array( 'pageId' => $legacy_src ) );
mcp_assert( str_contains( $rd_legacy_host_granted['html'], 'Link491 Legacy Allowlist' ), '#491 granted subscriber sees live link to legacy-allowlist private page' );

wp_set_current_user( 1 );
wp_mem_sharing_save_grants( $legacy_priv, array() );
wp_set_current_user( 3 );
mcp_denied( 'get-document', array( 'pageId' => $legacy_priv ), 403 );
$rd_legacy_revoked = mcp_call( 'search-link-targets', array( 'query' => 'Legacy Allowlist' ) );
mcp_assert( ! in_array( $legacy_priv, array_column( $rd_legacy_revoked['pages'], 'id' ), true ), '#491 revoked subscriber loses lookup access to legacy-allowlist private page' );
$rd_legacy_host_revoked = mcp_call( 'get-document', array( 'pageId' => $legacy_src ) );
mcp_assert( ! str_contains( $rd_legacy_host_revoked['html'], 'Link491 Legacy Allowlist' ), '#491 revoked subscriber no longer sees legacy-allowlist title on render' );

// (c) Custom link labels that merely contain `/slug` are preserved, and `>` inside preceding quoted attributes never breaks save or render rewriting.
wp_set_current_user( 1 );
$attr_target = wp_insert_post(
	array(
		'post_type'    => 'page',
		'post_status'  => 'private',
		'post_title'   => 'Budget 491 Secret',
		'post_name'    => 'budget-491',
		'post_content' => '<!-- wp:paragraph --><p>Private budget.</p><!-- /wp:paragraph -->',
		'post_author'  => 1,
	),
	true
);
$attr_pretty_filter = static function ( $url, $id ) use ( $attr_target ) {
	return (int) $attr_target === (int) $id ? home_url( '/budget-491/' ) : $url;
};
add_filter( 'page_link', $attr_pretty_filter, 10, 2 );

$attr_pub_src = $blocks_make_page(
	'Public 491 Edge Links',
	sprintf(
		'<!-- wp:paragraph --><p><a title="a > b" data-note=\'x > y\' href="%1$s" data-type="page" data-id="%2$d">Budget 491 Secret</a> | <a title="c > d" href="%1$s" data-type="page" data-id="%2$d">Compare /budget-491 options</a> | <a href="%1$s" data-type="page" data-id="%2$d">/budget-491/</a></p><!-- /wp:paragraph -->',
		esc_url( home_url( '/budget-491/' ) ),
		$attr_target
	),
	'publish',
	1
);
$attr_saved_raw = get_post( $attr_pub_src )->post_content;
mcp_assert( ! str_contains( $attr_saved_raw, 'Budget 491 Secret' ), '#491 save rewrites generated title even when preceding attribute contains >' );
mcp_assert( ! str_contains( $attr_saved_raw, 'href="' . home_url( '/budget-491/' ) ), '#491 save rewrites pretty slug href even when preceding attribute contains >' );
mcp_assert( str_contains( $attr_saved_raw, 'Compare /budget-491 options' ), '#491 save preserves deliberate custom label that merely contains /slug' );
mcp_assert( ! str_contains( $attr_saved_raw, '>/budget-491/<' ), '#491 save masks bare target path label' );

// Verify direct render-time protection with > in preceding attribute for both unauthorized reader and authorized editor.
$raw_gt_html = sprintf(
	'<p><a title="a > b" href="%1$s" data-type="page" data-id="%2$d">Budget 491 Secret</a> and <a title="c > d" href="%1$s" data-type="page" data-id="%2$d">Compare /budget-491 options</a></p>',
	esc_url( home_url( '/budget-491/' ) ),
	$attr_target
);
wp_set_current_user( 3 );
$rendered_gt_denied = wp_mem_feature_24_resolve_inline_links_html( $raw_gt_html, 3 );
mcp_assert( ! str_contains( $rendered_gt_denied, 'Budget 491 Secret' ) && ! str_contains( $rendered_gt_denied, 'href=' ) && ! str_contains( $rendered_gt_denied, 'title="a > b"' ), '#491 render strips entire restricted anchor even with > inside preceding attribute' );
mcp_assert( str_contains( $rendered_gt_denied, 'Compare /budget-491 options' ), '#491 render keeps deliberate custom /slug prose without href for unauthorized reader' );

$reader_attr_doc = mcp_call( 'get-document', array( 'pageId' => $attr_pub_src ) );
mcp_assert( ! str_contains( $reader_attr_doc['html'], 'Budget 491 Secret' ) && ! str_contains( $reader_attr_doc['html'], 'href=' ), '#491 get-document protects links with > in attributes for unauthorized reader' );
mcp_assert( str_contains( $reader_attr_doc['html'], 'Compare /budget-491 options' ), '#491 get-document preserves custom /slug prose for unauthorized reader' );

wp_set_current_user( 1 );
$rendered_gt_allowed = wp_mem_feature_24_resolve_inline_links_html( $raw_gt_html, 1 );
mcp_assert( str_contains( $rendered_gt_allowed, 'Budget 491 Secret' ) && str_contains( $rendered_gt_allowed, 'title="a > b"' ) && str_contains( $rendered_gt_allowed, 'Compare /budget-491 options' ), '#491 render preserves attributes and live links for authorized viewer' );

// An unclosed link must not consume later blocks or prevent checking the next link.
$open_491  = sprintf( '<a href="/budget-491/" data-type="page" data-id="%d">', $attr_target );
$raw_491   = '<p>' . $open_491 . 'Budget 491 Secret</p><p><strong>Keep me</strong> ' . $open_491 . 'budget-491</a></p>';
$edge_491  = $blocks_make_page( 'Unclosed private link', '<!-- wp:html -->' . $raw_491 . '<!-- /wp:html -->' );
$saved_491 = get_post( $edge_491 )->post_content;
mcp_assert( str_contains( $saved_491, 'Restricted page</a></p><p><strong>Keep me</strong>' ), '#491 save closes an unclosed private link before the next paragraph' );
mcp_assert( ! str_contains( $saved_491, 'budget-491' ) && 2 === substr_count( $saved_491, 'Restricted page</a>' ), '#491 save masks a later bare slug and both paths' );
$admin_edge_491 = mcp_call( 'get-document', array( 'pageId' => $edge_491 ) );
mcp_assert( 2 === substr_count( $admin_edge_491['html'], 'Budget 491 Secret</a>' ), '#491 authorized reader sees both live link titles' );

$split_labels_491 = array(
	'<!--note--><strong>Budget</strong> 491 Secret',
	'<em>Budget <strong>491</strong> Secret</em>',
	'Budget <span title="x > y">491 Secret</span>',
	'<img src="keep.jpg" alt="">budget-491',
	'<br>budget-<em>491</em>',
	'/budget-<em>491/</em>',
	'Budget <strong>491 Secret, further details</strong>',
	'<span></span>Budget<br>491 Secret',
	'<strong>Budget 491 Secret',
	'Budget</em> 491 Secret',
	'<em>Budget</span> 491 Secret</em>',
	'<img src="chart.jpg" alt="Budget 491 Secret" title="budget-491" aria-label="Budget 491 Secret">Budget 491 Secret',
	'Budget 491 <em title="Budget 491 Secret" data-note="budget-491">Secret, more</em>',
	"Budget\u{2003}491\u{202f}Secret\u{3000}afterwards",
	'<img src="charts/trend:small.jpg?time=10:45" alt="Forecast">Budget 491 Secret',
);
$split_raw_491 = '';
foreach ( $split_labels_491 as $label_491 ) {
	$split_raw_491 .= '<p>' . $open_491 . $label_491 . '</p>';
}
$split_raw_491 .= '<p>Still here: ' . $open_491 . '<em>custom pointer</em></a></p>';
$named_link_491 = str_replace( '<a ', '<a title="Budget 491 Secret" aria-label="budget-491" data-tooltip="Budget 491 Secret" data-layout="compact" ', $open_491 );
$named_link_491 = str_replace( '/budget-491/', '/budget-491/#budget-491', $named_link_491 );
$split_raw_491 .= '<p>' . $named_link_491 . '<img src="trend.jpg" srcset="trend.jpg 1x, /budget-491.jpg 2x" alt="Quarterly trend"><em title="Budget 491 Secret" data-note="budget-491">custom link</em><img src="/Budget%20491%20Secret.jpg" alt="Diagram"></a></p>';
$split_src_491 = $blocks_make_page( 'Split link labels', '<!-- wp:html -->' . $split_raw_491 . '<!-- /wp:html -->' );
$split_saved_491 = get_post( $split_src_491 )->post_content;
mcp_assert( str_contains( $split_saved_491, "Restricted page</a>\u{3000}afterwards" ), '#491 save recognizes Unicode spaces while keeping the original space after the title' );
mcp_assert( str_contains( rawurldecode( $split_saved_491 ), 'charts/trend:small.jpg?time=10:45' ), '#491 save keeps colons in relative image paths and queries' );
mcp_assert( str_contains( $split_saved_491, 'data-layout="compact"' ) && str_contains( $split_saved_491, 'src="trend.jpg"' ) && ! preg_match( '/data-tooltip|data-note|srcset|Budget%20/i', $split_saved_491 ), '#491 save checks every retained attribute and preserves safe custom data and image sources' );
mcp_assert( ! preg_match( '/budget|secret|491/i', wp_strip_all_tags( $split_saved_491 ) ) && count( $split_labels_491 ) === substr_count( $split_saved_491, 'Restricted page' ), '#491 save masks all text of split generated labels, including after comments, images and breaks' );
mcp_assert( str_contains( $split_saved_491, 'keep.jpg' ) && str_contains( $split_saved_491, '<em>custom pointer</em>' ), '#491 save leaves images and deliberate formatted prose in place' );
mcp_assert( str_contains( $split_saved_491, 'Restricted page</a><strong>, further details</strong>' ), '#491 a sentence continuing after a split title keeps its punctuation and formatting' );
mcp_assert( ! preg_match( '/budget|secret/i', $split_saved_491 ) && str_contains( $split_saved_491, 'chart.jpg' ) && str_contains( $split_saved_491, '<em>, more</em>' ), '#491 saved image and formatting attributes never expose restricted labels' );
mcp_assert( str_contains( $split_saved_491, 'alt="Quarterly trend"' ) && preg_match( '~<em\s*>custom link</em>~', $split_saved_491 ), '#491 preserves unrelated alt text and custom prose' );
$allowed_raw_491 = wp_mem_feature_24_resolve_inline_links_html( $split_raw_491, 1 );
mcp_assert( str_contains( $allowed_raw_491, 'title="Budget 491 Secret"' ) && str_contains( $allowed_raw_491, 'data-tooltip="Budget 491 Secret"' ) && str_contains( $allowed_raw_491, '/budget-491.jpg 2x' ), '#491 a permitted reader keeps the original title, data and image attributes on existing links' );
$identity_491 = clone get_post( $attr_target );
$identity_491->post_title = 'Page';
$identity_491->post_name = (string) $attr_target;
$identity_html_491 = wp_mem_feature_24_protect_link_attributes(
	sprintf( '<a data-type="page" data-id="%1$d" href="/?page_id=%1$d#block-notes" data-note="Page">custom</a>', $attr_target ),
	$identity_491,
	true
);
mcp_assert( str_contains( $identity_html_491, 'data-type="page"' ) && str_contains( $identity_html_491, 'data-id="' . $attr_target . '"' ) && str_contains( $identity_html_491, '?page_id=' . $attr_target . '#block-notes' ) && ! str_contains( $identity_html_491, 'data-note' ), '#491 a matching title and slug preserve the WordPress page identity and unrelated link fragment' );
mcp_assert( '' === wp_mem_feature_24_recovered_image( '<img src="javascript&amp;#58;alert(1)">', array(), $attr_target ), '#491 image recovery keeps WordPress protocol protection for encoded schemes' );
mcp_assert( str_contains( wp_mem_feature_24_recovered_image( '<img src="//cdn.example:8080/chart.png">', array(), $attr_target ), '//cdn.example:8080/chart.png' ), '#491 a host port is not encoded as path data' );
$invalid_html_491 = $open_491 . "Bud\xffget 491 Secret</p><p>Résumé</p>";
$invalid_save_491 = wp_mem_feature_24_protect_saved_links( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_content' => wp_slash( $invalid_html_491 ) ), array() );
mcp_assert( str_ends_with( wp_unslash( $invalid_save_491['post_content'] ), 'Restricted page</a></p><p>Résumé</p>' ), '#491 save masks malformed UTF-8 without changing subsequent markup' );
$split_admin_491 = mcp_call( 'get-document', array( 'pageId' => $split_src_491 ) );
mcp_assert( count( $split_labels_491 ) === substr_count( $split_admin_491['html'], 'Budget 491 Secret' ), '#491 authorized reader sees each recovered title exactly once' );

// Backlinks markup is skipped by the outer scanner but can still occur in a
// retained custom label. Scrubbing it must never manufacture a destination.
$inner_491 = sprintf(
	'<aside class="wp-mem-backlinks"><a href="/icons/budget-491.png">nested pointer</a><a href="/?page_id=%1$d">old pointer</a>'
	. '<a href="#/read/%1$d" data-type="page" data-id="%1$d">entity pointer</a>'
	. '<a href="index.php?page_id=%1$d">relative pointer</a><a href="./index.php?tab=1&amp;page_id=%1$d#notes">query pointer</a>'
	. '<a href="index.php?filter=two words&amp;page_id=%1$d">filter pointer</a><a href="admin.php?page=wp-mem#/read/%1$d">relative route</a>'
	. '<a href="../index.php?wp_mem_page=%1$d">workspace pointer</a><a href="/guide/">safe pointer</a></aside>',
	$attr_target
);
$inner_only_491 = wp_mem_feature_24_protect_link_attributes( $inner_491, get_post( $attr_target ) );
mcp_assert( 1 === substr_count( $inner_only_491, 'href=' ) && str_contains( $inner_only_491, 'href="/guide/"' ) && str_contains( $inner_only_491, 'nested pointer' ), '#491 scrubbing inner markup removes the sensitive destination without retargeting it or unrelated links' );
$nested_491 = str_replace( '/budget-491/', '/budget-491/#block-notes', $open_491 ) . 'outer pointer' . $inner_491 . '</a>';
$nested_src_491 = $blocks_make_page( 'Retained nested link', '<!-- wp:html -->' . $nested_491 . '<!-- /wp:html -->' );
$nested_saved_491 = get_post( $nested_src_491 )->post_content;
mcp_assert( 1 === substr_count( $nested_saved_491, '?page_id=' . $attr_target ) && str_contains( $nested_saved_491, '#block-notes' ) && ! str_contains( $nested_saved_491, 'budget-491' ) && str_contains( $nested_saved_491, 'href="/guide/"' ), '#491 only the saved outer page link receives an ID-based destination and keeps its safe fragment' );
mcp_assert( str_contains( wp_mem_feature_24_resolve_inline_links_html( $nested_491, 1 ), '/icons/budget-491.png' ), '#491 the original inner destination is unchanged for an authorized reader' );

$percent_target_491 = $blocks_make_page( 'Ops%2Fplan', '', 'private' );
update_post_meta( $percent_target_491, WP_MEM_PREVIOUS_TITLES_META, array( 'Q1%20notes' ) );
$percent_491 = '<a data-type="page" data-id="' . $percent_target_491 . '" href="/?page_id=' . $percent_target_491 . '#Ops%252Fplan" title="Ops%252Fplan"><img src="/Ops%252Fplan.jpg" srcset="/Q1%2520notes.jpg 2x" alt="Overview"><span data-tooltip="Q1%2520notes">team pointer</span></a>';
$percent_src_491 = $blocks_make_page( 'Link with percent escapes', '<!-- wp:html -->' . $percent_491 . '<!-- /wp:html -->' );
$percent_saved_491 = get_post( $percent_src_491 )->post_content;
mcp_assert( ! preg_match( '/Ops|notes/i', $percent_saved_491 ) && str_contains( $percent_saved_491, 'alt="Overview"' ) && str_contains( $percent_saved_491, '?page_id=' . $percent_target_491 ), '#491 wider saves mask URL-encoded literal escapes in current and previous titles, including fragments' );
mcp_assert( str_contains( wp_mem_feature_24_resolve_inline_links_html( $percent_491, 1 ), 'src="/Ops%252Fplan.jpg"' ), '#491 authorized reads keep the original image with literal percent escapes' );

// Route actions and page IDs are structural even if they coincide with a title or slug.
$route_target_491 = $blocks_make_page( 'Read', '', 'private' );
wp_update_post( array( 'ID' => $route_target_491, 'post_name' => 'edit' ) );
$number_target_491 = $blocks_make_page( 'Numeric route', '', 'private' );
wp_update_post( array( 'ID' => $number_target_491, 'post_title' => (string) $number_target_491 ) );
$routes_491 = array(
	'#/read/' . $route_target_491,
	admin_url( 'admin.php?page=wp-mem' ) . '#/edit/' . $route_target_491,
	'#/read/' . $number_target_491,
);
$admin_base_491 = admin_url( 'admin.php?page=wp-mem' );
foreach ( array( 'Admin', 'Page', 'wp-mem' ) as $admin_label_491 ) {
	$admin_target_491 = $blocks_make_page( $admin_label_491, '', 'private' );
	$routes_491[] = $admin_base_491 . '#/read/' . $admin_target_491;
	$routes_491[] = wp_make_link_relative( $admin_base_491 ) . '#/edit/' . $admin_target_491;
}
$route_html_491 = '';
foreach ( $routes_491 as $route_491 ) {
	$route_html_491 .= '<a href="' . esc_attr( $route_491 ) . '">route pointer</a> ';
}
$route_html_491 .= '<a href="index.php?page_id=' . $attr_target . '#notes">plain pointer</a>';
$route_html_491 .= '<a href="' . esc_attr( $admin_base_491 . '&tab=summary&caption=budget-491#/read/' . $attr_target . '?title=Budget%20491%20Secret' ) . '">filtered pointer</a>';
$amp_target_491 = $blocks_make_page( 'R&D', '', 'private' );
$route_html_491 .= '<a href="' . esc_attr( $admin_base_491 . '&caption=R&D#/read/' . $amp_target_491 ) . '">research pointer</a>';
$spanning_target_491 = $blocks_make_page( 'wp-mem&caption=Atlas', '', 'private' );
update_post_meta( $spanning_target_491, WP_MEM_PREVIOUS_TITLES_META, array( 'Admin', 'admin.php?caption=Atlas' ) );
$route_html_491 .= '<a href="' . esc_attr( $admin_base_491 . '&caption=Atlas#/read/' . $spanning_target_491 ) . '">screen pointer</a>';
$route_html_491 .= '<a href="' . esc_attr( admin_url( 'admin.php?caption=Atlas&page=wp-mem' ) . '#/edit/' . $spanning_target_491 ) . '">path pointer</a>';
$route_src_491 = $blocks_make_page( 'Workspace action links', '<!-- wp:html -->' . $route_html_491 . '<!-- /wp:html -->' );
$route_saved_491 = get_post( $route_src_491 )->post_content;
$route_repeat_491 = wp_mem_feature_24_protect_saved_links( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_content' => wp_slash( $route_saved_491 ) ), array( 'ID' => $route_src_491 ) );
mcp_assert( wp_unslash( $route_repeat_491['post_content'] ) === $route_saved_491, '#491 saving protected workspace links again keeps their exact addresses' );
$route_admin_491 = mcp_call( 'get-document', array( 'pageId' => $route_src_491 ) );
foreach ( $routes_491 as $route_491 ) {
	$expected_href_491 = 'href="' . $route_491 . '"';
	mcp_assert( str_contains( $route_saved_491, $expected_href_491 ) && str_contains( $route_admin_491['html'], $expected_href_491 ), '#491 wider saves keep the full workspace address, action and ID for authorized readers' );
}
mcp_assert( ! preg_match( '/budget|secret/i', $route_saved_491 ), '#491 wider saves keep private labels out of the admin path, query and fragment' );
$filtered_href_491 = 'href="' . $admin_base_491 . '&tab=summary#/read/' . $attr_target . '"';
foreach ( array( $route_saved_491, $route_admin_491['html'] ) as $html_491 ) {
	mcp_assert( str_contains( html_entity_decode( $html_491 ), $filtered_href_491 ), '#491 private parameters are removed without dropping the safe admin destination or other parameters' );
	mcp_assert( str_contains( $html_491, 'href="' . $admin_base_491 . '#/read/' . $amp_target_491 . '"' ), '#491 a private title spanning query separators cannot survive in the retained address' );
	foreach ( array( 'read', 'edit' ) as $action_491 ) {
		$expected_491 = $admin_base_491 . '#/' . $action_491 . '/' . $spanning_target_491;
		mcp_assert( str_contains( $html_491, 'href="' . $expected_491 . '"' ) && ! str_contains( $html_491, 'caption=Atlas' ), '#491 current and previous titles crossing fixed URL components are masked while preserving the admin screen and route' );
	}
}
mcp_assert( ! str_contains( $route_saved_491, 'index.php?' ) && str_contains( $route_saved_491, '?page_id=' . $attr_target . '#notes' ), '#491 an ordinary relative page link uses its canonical ID and keeps a safe fragment' );
foreach ( array( 'index.php?page_id=' . $attr_target . '0', 'https://other.example/index.php?page_id=' . $attr_target, '//other.example/?page_id=' . $attr_target, 'index.php?other=' . $attr_target ) as $unrelated_491 ) {
	mcp_assert( ! wp_mem_feature_24_is_target_url( $unrelated_491, $attr_target ), '#491 similar IDs, unrelated parameters and other origins are not the private page' );
}

wp_set_current_user( 3 );
// Direct rendering also covers older content saved before the visibility change.
$route_doc_491 = mcp_call( 'get-document', array( 'pageId' => $route_src_491 ) );
foreach ( array( wp_mem_feature_24_resolve_inline_links_html( $route_html_491, 3 ), $route_doc_491['html'] ) as $html_491 ) {
	mcp_assert( ! str_contains( $html_491, 'caption=Atlas' ) && str_contains( $html_491, 'screen pointer' ) && str_contains( $html_491, 'path pointer' ), '#491 denied readers keep the text without either spanning title' );
	mcp_assert( ! str_contains( $html_491, 'href=' ) && count( $routes_491 ) === substr_count( $html_491, 'route pointer' ) && str_contains( $html_491, 'plain pointer' ) && str_contains( $html_491, 'filtered pointer' ), '#491 denied readers receive the custom text without the workspace or relative destinations' );
}
$nested_doc_491 = mcp_call( 'get-document', array( 'pageId' => $nested_src_491 ) );
foreach ( array( wp_mem_feature_24_resolve_inline_links_html( $nested_491, 3 ), $nested_doc_491['html'] ) as $html_491 ) {
	mcp_assert( ! preg_match( '/page_id=|budget-491/i', $html_491 ) && str_contains( $html_491, 'nested pointer' ) && str_contains( $html_491, '/guide/' ), '#491 denied readers get no restricted destination through nested links' );
}
$percent_doc_491 = mcp_call( 'get-document', array( 'pageId' => $percent_src_491 ) );
foreach ( array( wp_mem_feature_24_resolve_inline_links_html( $percent_491, 3 ), $percent_doc_491['html'] ) as $html_491 ) {
	mcp_assert( ! preg_match( '/Ops|notes|href=/i', $html_491 ) && str_contains( $html_491, 'team pointer' ) && str_contains( $html_491, 'Overview' ), '#491 denied reads remove encoded copies of literal titles while retaining custom text' );
}
$denied_491 = wp_mem_feature_24_resolve_inline_links_html( $raw_491, 3 );
mcp_assert( ! str_contains( $denied_491, 'budget-491' ) && ! str_contains( $denied_491, 'Budget 491 Secret' ) && 2 === substr_count( $denied_491, 'Restricted page</span>' ), '#491 render independently masks unclosed title and later bare slug' );
$formatted_491 = wp_mem_feature_24_resolve_inline_links_html( $open_491 . '<strong title="a > b">budget-491</strong></p><hr>', 3 );
mcp_assert( ! str_contains( $formatted_491, 'budget-491' ) && str_ends_with( $formatted_491, 'Restricted page</span></p><hr>' ), '#491 unclosed formatted label stays masked without swallowing later markup' );
$reader_edge_491 = mcp_call( 'get-document', array( 'pageId' => $edge_491 ) );
mcp_assert( ! str_contains( $reader_edge_491['html'], 'href=' ) && str_contains( $reader_edge_491['html'], 'Restricted page</span></p><p><strong>Keep me</strong>' ), '#491 denied reader retains the next paragraph without a link' );
$split_reader_491 = mcp_call( 'get-document', array( 'pageId' => $split_src_491 ) );
mcp_assert( str_ends_with( wp_mem_feature_24_resolve_inline_links_html( $invalid_html_491, 3 ), 'Restricted page</span></p><p>Résumé</p>' ), '#491 denied reader cannot recover text through malformed UTF-8' );
$denied_raw_491 = wp_mem_feature_24_resolve_inline_links_html( $split_raw_491, 3 );
mcp_assert( ! preg_match( '/data-note|srcset|Budget%20/i', $denied_raw_491 ), '#491 direct render protects custom attributes' );
foreach ( array( $denied_raw_491, $split_reader_491['html'] ) as $html_491 ) {
	mcp_assert( str_contains( rawurldecode( $html_491 ), 'charts/trend:small.jpg?time=10:45' ), '#491 relative image paths and queries survive document sanitization' );
	mcp_assert( str_contains( $html_491, 'afterwards' ) && str_contains( $html_491, 'custom link' ), '#491 denied readers keep the text following Unicode whitespace and the intended custom link prose' );
	mcp_assert( ! preg_match( '/budget|secret/i', $html_491 ) && str_contains( $html_491, 'chart.jpg' ), '#491 denied reader cannot recover the title from retained HTML attributes' );
	mcp_assert( ! preg_match( '/budget|secret|491/i', wp_strip_all_tags( $html_491 ) ) && ! str_contains( $html_491, 'href=' ), '#491 denied readers cannot see text fragments or URLs on raw or saved links' );
	mcp_assert( count( $split_labels_491 ) === substr_count( $html_491, 'Restricted page' ) && str_contains( $html_491, 'custom pointer' ), '#491 denied readers see one placeholder per generated label and the later prose' );
}
remove_filter( 'page_link', $attr_pretty_filter, 10 );

wp_set_current_user( 1 );
mcp_feature( 24 );

// ============================================================================
// #25 — Standalone page references in a document
// ============================================================================
$index_page = $blocks_make_page( 'Atlas Index', "<!-- wp:heading -->\n<h2 class=\"wp-block-heading\">Atlas Index</h2>\n<!-- /wp:heading -->" );

$ref1 = mcp_call(
	'insert-page-reference',
	array(
		'pageId'       => $index_page,
		'targetPageId' => $target_a,
		'kind'         => 'page-link',
		'label'        => 'Architecture Overview',
		'position'     => 1,
	)
);
mcp_assert( 'core/navigation' === $ref1['block']['blockName'] && $target_a === $ref1['targetPageId'], '#25 inserted native navigation page-link reference' );

$ref2 = mcp_call(
	'insert-page-reference',
	array(
		'pageId'       => $index_page,
		'targetPageId' => $target_b,
		'kind'         => 'button',
		'label'        => 'Open Rollout Plan',
		'position'     => 2,
		'version'      => $ref1['version'],
	)
);
mcp_assert( 'core/buttons' === $ref2['block']['blockName'] && $target_b === $ref2['targetPageId'], '#25 inserted native linked button reference' );

$r25 = mcp_call( 'get-document-blocks', array( 'pageId' => $index_page ) );
mcp_assert( array( 'core/heading', 'core/navigation', 'core/buttons' ) === array_column( $r25['blocks'], 'blockName' ), '#25 both standalone references persisted in order' );
mcp_assert( $target_a === $r25['blocks'][1]['attrs']['references'][0]['targetPageId'], '#25 first reference targets target_a' );
mcp_assert( 'Open Rollout Plan' === $r25['blocks'][2]['attrs']['references'][0]['label'] && get_permalink( $target_b ) === $r25['blocks'][2]['attrs']['references'][0]['url'], '#25 second reference button points to target_b' );

// Verify caller with edit grant on index page CANNOT insert a standalone reference to a private page they cannot read.
wp_mem_sharing_save_grants(
	$index_page,
	array(
		array(
			'page_id'    => $index_page,
			'user_id'    => 3,
			'level'      => 'edit',
			'revoked_at' => 0,
			'expires_at' => 0,
		),
	)
);
wp_set_current_user( 3 );
$raw25_before = get_post( $index_page )->post_content;
mcp_denied( 'insert-page-reference', array( 'pageId' => $index_page, 'targetPageId' => $private_p, 'kind' => 'page-link' ), 403 );
mcp_denied( 'insert-page-reference', array( 'pageId' => $index_page, 'targetPageId' => $trashed_p, 'kind' => 'button' ), 403 );
mcp_assert( get_post( $index_page )->post_content === $raw25_before, '#25 denied references must not modify saved document' );

// Private document read isolation check.
mcp_denied( 'get-document-blocks', array( 'pageId' => $private_p ), 403 );

// Verify default label fallback (when label omitted) and backlinks index registration for standalone references.
wp_set_current_user( 1 );
$ref3 = mcp_call(
	'insert-page-reference',
	array(
		'pageId'       => $index_page,
		'targetPageId' => $target_a,
		'kind'         => 'button',
	)
);
mcp_assert( 'Release Checklist Target' === $ref3['label'], '#25 omitted label defaults to safe target page title' );
$bl_ref = wp_mem_feature_26_get_visible_backlinks( $target_a, 1 );
mcp_assert( in_array( $index_page, array_column( $bl_ref, 'id' ), true ), '#25 standalone page reference updates backlinks index' );

// Verify editor (user ID 2) can edit pages and subscriber cannot read private pages.
wp_set_current_user( 2 );
$ed_ins = mcp_call( 'insert-block', array( 'pageId' => $index_page, 'type' => 'paragraph', 'text' => 'Editor note' ) );
mcp_assert( 'Editor note' === $ed_ins['block']['text'], '#25 editor user can append blocks to editable page' );

// A reference is stored once and rendered to readers with different access.
// Never copy a restricted target's title or pretty slug into a public page.
wp_set_current_user( 1 );
// Plain fixture permalinks would otherwise hide an accidental get_permalink() call.
$pretty_url = static function ( $url, $id ) use ( $private_p ) {
	return $private_p === $id ? home_url( '/secret-release-budget/' ) : $url;
};
add_filter( 'page_link', $pretty_url, 10, 2 );
$public_index = $blocks_make_page( 'Public links', '<!-- wp:paragraph --><p>Links</p><!-- /wp:paragraph -->' );
$inline = mcp_call( 'format-inline-text', array(
	'pageId'       => $public_index,
	'blockRef'     => mcp_call( 'get-document-blocks', array( 'pageId' => $public_index ) )['blocks'][0]['blockRef'],
	'action'       => 'add',
	'format'       => 'link',
	'text'         => 'Links',
	'targetPageId' => $private_p,
) );
mcp_assert( str_contains( $inline['block']['innerHtml'], 'page_id=' . $private_p ), 'A restricted inline link needs an ID-based link' );
foreach ( array( 'button', 'page-link' ) as $presentation ) {
	$ref = mcp_call( 'insert-page-reference', array(
		'pageId'       => $public_index,
		'targetPageId' => $private_p,
		'kind'         => $presentation,
	) );
	mcp_assert( 'Restricted page' === $ref['label'], 'A restricted target needs a safe default label' );
	mcp_assert( str_contains( $ref['url'], 'page_id=' . $private_p ), 'A restricted target needs an ID-based link' );
}
mcp_assert( in_array( $public_index, array_column( wp_mem_feature_26_get_visible_backlinks( $private_p, 1 ), 'id' ), true ), 'Restricted reference lost the backlink' );
remove_filter( 'page_link', $pretty_url, 10 );
wp_set_current_user( 3 );
$visible = mcp_call( 'get-document', array( 'pageId' => $public_index ) );
mcp_assert( ! str_contains( $visible['html'], 'Secret Release Budget' ), 'Public reference discloses a private title' );
mcp_assert( ! str_contains( $visible['html'], 'secret-release-budget' ), 'Public reference discloses a private slug' );

// Regression #25: default labels update on rename while custom button text stays intact,
// trashed targets are omitted, external buttons remain untouched, and grant changes toggle visibility.
wp_set_current_user( 1 );
$dyn_target  = $blocks_make_page( 'Initial Architecture', '<!-- wp:paragraph --><p>Arch body.</p><!-- /wp:paragraph -->' );
$trash_btn_p = $blocks_make_page( 'Retired Playbook', '<!-- wp:paragraph --><p>To be trashed.</p><!-- /wp:paragraph -->' );
$dyn_index   = $blocks_make_page(
	'Dynamic Index',
	'<!-- wp:buttons --><div class="wp-block-buttons"><!-- wp:button --><div class="wp-block-button"><a class="wp-block-button__link wp-element-button" href="https://example.test/external-guide">External Guide</a></div><!-- /wp:button --></div><!-- /wp:buttons -->'
);
mcp_call( 'insert-page-reference', array( 'pageId' => $dyn_index, 'targetPageId' => $dyn_target, 'kind' => 'page-link' ) );
mcp_call( 'insert-page-reference', array( 'pageId' => $dyn_index, 'targetPageId' => $dyn_target, 'kind' => 'button', 'label' => 'Open Custom Arch' ) );
mcp_call( 'insert-page-reference', array( 'pageId' => $dyn_index, 'targetPageId' => $trash_btn_p, 'kind' => 'button', 'label' => 'Read Retired Playbook' ) );

// Rename target without editing Dynamic Index, and trash Retired Playbook.
mcp_call( 'update-document', array( 'pageId' => $dyn_target, 'title' => 'Renamed Platform Architecture' ) );
wp_trash_post( $trash_btn_p );

$dyn_blocks = mcp_call( 'get-document-blocks', array( 'pageId' => $dyn_index ) );
mcp_assert( 'Renamed Platform Architecture' === $dyn_blocks['blocks'][1]['attrs']['references'][0]['label'], '#25 default page-link label updates automatically on rename in MCP blocks' );
mcp_assert( 'Open Custom Arch' === $dyn_blocks['blocks'][2]['attrs']['references'][0]['label'], '#25 deliberate custom button label is preserved after rename' );
mcp_assert( empty( $dyn_blocks['blocks'][3]['attrs']['references'] ), '#25 trashed button reference is omitted from resolved MCP references' );
mcp_assert( 'External Guide' === $dyn_blocks['blocks'][0]['attrs']['references'][0]['label'], '#25 external button link stays untouched' );

wp_set_current_user( 3 );
$dyn_reader_doc = mcp_call( 'get-document', array( 'pageId' => $dyn_index ) );
mcp_assert( str_contains( $dyn_reader_doc['html'], 'Renamed Platform Architecture' ), '#25 reader HTML renders renamed default label' );
mcp_assert( ! str_contains( $dyn_reader_doc['html'], 'Initial Architecture' ), '#25 stale pre-rename default label is replaced' );
mcp_assert( str_contains( $dyn_reader_doc['html'], 'Open Custom Arch' ), '#25 reader HTML preserves deliberate custom button text' );
mcp_assert( ! str_contains( $dyn_reader_doc['html'], 'Read Retired Playbook' ), '#25 reader HTML omits trashed static button reference' );
mcp_assert( str_contains( $dyn_reader_doc['html'], 'External Guide' ), '#25 reader HTML keeps arbitrary external button link intact' );

// Granting then revoking access to a private target toggles standalone reference visibility for reader.
wp_set_current_user( 1 );
wp_mem_sharing_save_grants(
	$private_p,
	array(
		array( 'id' => 'grt_ref_25', 'page_id' => $private_p, 'user_id' => 3, 'level' => 'view', 'created_at' => time(), 'revoked_at' => 0 ),
	)
);
wp_set_current_user( 3 );
$granted_ref_doc = mcp_call( 'get-document', array( 'pageId' => $public_index ) );
mcp_assert( str_contains( $granted_ref_doc['html'], 'Secret Release Budget' ), '#25 granted reader sees live title of shared private page reference' );

wp_set_current_user( 1 );
wp_mem_sharing_save_grants( $private_p, array() );
wp_set_current_user( 3 );
$revoked_ref_doc = mcp_call( 'get-document', array( 'pageId' => $public_index ) );
mcp_assert( ! str_contains( $revoked_ref_doc['html'], 'Secret Release Budget' ), '#25 revoking access hides private page reference again' );
mcp_assert( ! str_contains( $revoked_ref_doc['html'], 'Restricted page' ), '#25 signed-in reader without access sees no dead restricted button' );

wp_set_current_user( 1 );
mcp_feature( 25 );

// ============================================================================
// Regression #544 & #548: context=edit cannot bypass masking, and private post
// links/targets/backlinks obey the same masking and permissions as pages.
// ============================================================================
wp_set_current_user( 1 );
$priv_post_548 = wp_insert_post(
	array(
		'post_type'    => 'post',
		'post_status'  => 'private',
		'post_title'   => 'Staff only post 548',
		'post_content' => '<!-- wp:paragraph --><p>Private post details.</p><!-- /wp:paragraph -->',
		'post_author'  => 1,
	),
	true
);
$internal_post_548 = wp_insert_post(
	array(
		'post_type'    => 'post',
		'post_status'  => 'private',
		'post_title'   => 'Internal post 548',
		'post_content' => '<!-- wp:paragraph --><p>Internal post details.</p><!-- /wp:paragraph -->',
		'post_author'  => 1,
		'meta_input'   => array( '_wp_mem_audience' => 'internal' ),
	),
	true
);
$draft_post_548 = wp_insert_post(
	array(
		'post_type'    => 'post',
		'post_status'  => 'draft',
		'post_title'   => 'Draft post 548',
		'post_content' => '<!-- wp:paragraph --><p>Draft post details.</p><!-- /wp:paragraph -->',
		'post_author'  => 1,
	),
	true
);
$trashed_post_548 = wp_insert_post(
	array(
		'post_type'    => 'post',
		'post_status'  => 'publish',
		'post_title'   => 'Trashed post 548',
		'post_content' => '<!-- wp:paragraph --><p>Trashed post.</p><!-- /wp:paragraph -->',
		'post_author'  => 1,
		'meta_input'   => array( '_wp_mem_explicit_public' => '1' ),
	),
	true
);
wp_trash_post( $trashed_post_548 );

// Editor finds Private, Internal, and Draft posts in search-link-targets and /wp-mem/v1/link-targets with ?p=ID URLs.
wp_set_current_user( 2 );
$ed_548_targets = mcp_call( 'search-link-targets', array( 'query' => 'post 548' ) );
$ed_548_by_id   = array_column( $ed_548_targets['pages'], null, 'id' );
mcp_assert( isset( $ed_548_by_id[ $priv_post_548 ] ) && str_contains( $ed_548_by_id[ $priv_post_548 ]['url'], 'p=' . $priv_post_548 ), '#548 editor finds private post in search-link-targets with ?p=ID URL' );
mcp_assert( isset( $ed_548_by_id[ $internal_post_548 ] ), '#548 editor finds internal post in search-link-targets' );
mcp_assert( isset( $ed_548_by_id[ $draft_post_548 ] ), '#548 editor finds draft post in search-link-targets' );
mcp_assert( ! isset( $ed_548_by_id[ $trashed_post_548 ] ), '#548 trashed post excluded from search-link-targets' );

$post_only_req = new WP_REST_Request( 'GET', '/wp-mem/v1/link-targets' );
$post_only_req->set_param( 'search', 'post 548' );
$post_only_req->set_param( 'subtype', 'post' );
$post_only_res  = rest_do_request( $post_only_req )->get_data();
$post_only_byid = array_column( $post_only_res['pages'], null, 'id' );
mcp_assert( 'post' === ( $post_only_byid[ $priv_post_548 ]['subtype'] ?? '' ), '#548 /wp-mem/v1/link-targets reports subtype=post for post targets' );
mcp_assert( array( 'post' ) === ( $post_only_res['subtypes'] ?? array() ), '#548 /wp-mem/v1/link-targets echoes requested subtypes' );

// Subscriber finds Internal post only, hiding Private, Draft, and Trashed posts.
wp_set_current_user( 3 );
$rd_548_targets = mcp_call( 'search-link-targets', array( 'query' => 'post 548' ) );
$rd_548_ids     = array_column( $rd_548_targets['pages'], 'id' );
mcp_assert( in_array( $internal_post_548, $rd_548_ids, true ), '#548 subscriber finds Internal post in search-link-targets' );
mcp_assert( ! in_array( $priv_post_548, $rd_548_ids, true ), '#548 subscriber cannot see Private post in search-link-targets' );
mcp_assert( ! in_array( $draft_post_548, $rd_548_ids, true ), '#548 subscriber cannot see Draft post in search-link-targets' );
mcp_assert( ! in_array( $trashed_post_548, $rd_548_ids, true ), '#548 subscriber cannot see Trashed post in search-link-targets' );

// Internal page linking to the private post (with raw permalink + title) protects saved content and masks for Subscriber.
wp_set_current_user( 1 );
$priv_post_permalink = (string) get_permalink( $priv_post_548 );
$host_548            = wp_insert_post(
	array(
		'post_type'    => 'page',
		'post_status'  => 'private',
		'post_title'   => 'Internal Host 548',
		'post_content' => sprintf(
			'<!-- wp:paragraph --><p>See <a href="%1$s" data-type="post" data-id="%2$d">Staff only post 548</a> and <a href="%1$s">editorial pointer 548</a>.</p><!-- /wp:paragraph -->',
			esc_url( $priv_post_permalink ),
			$priv_post_548
		),
		'post_author'  => 1,
		'meta_input'   => array( '_wp_mem_audience' => 'internal' ),
	),
	true
);
$host_548_raw = (string) get_post( $host_548 )->post_content;
mcp_assert( ! str_contains( $host_548_raw, 'Staff only post 548' ), '#548 wider-audience Internal page does not persist private post generated title' );
mcp_assert( str_contains( $host_548_raw, 'p=' . $priv_post_548 ), '#548 wider-audience Internal page stores ID-based ?p= URL for private post' );

// Standalone references to a private post also mask/omit for unauthorized readers.
mcp_call( 'insert-page-reference', array( 'pageId' => $host_548, 'targetPageId' => $priv_post_548, 'kind' => 'page-link' ) );
mcp_call( 'insert-page-reference', array( 'pageId' => $host_548, 'targetPageId' => $priv_post_548, 'kind' => 'button' ) );

// Backlinks index links to posts and enforce post read permissions.
$admin_post_bl = mcp_call( 'get-backlinks', array( 'pageId' => $priv_post_548 ) );
mcp_assert( in_array( $host_548, array_column( $admin_post_bl['backlinks'], 'id' ), true ), '#548 admin sees backlink on private post' );

// Editor sees live clickable title for private post; Subscriber sees masked Restricted page and custom non-linking prose.
wp_set_current_user( 2 );
$ed_host_548 = mcp_call( 'get-document', array( 'pageId' => $host_548 ) );
mcp_assert( str_contains( $ed_host_548['html'], 'Staff only post 548' ), '#548 editor sees resolved private post link title' );

// Also verify runtime masking if raw DB content still holds a raw link (e.g., post became private after link save)
// and verify GET /wp-mem/v1/document/{id}?context=edit (#544) cannot bypass masking!
global $wpdb;
$wpdb->update(
	$wpdb->posts,
	array(
		'post_content' => sprintf(
			'<!-- wp:paragraph --><p>Direct <a href="%1$s">Staff only post 548</a> and <a href="%1$s">custom post prose 548</a>.</p><!-- /wp:paragraph -->',
			esc_url( $priv_post_permalink )
		),
	),
	array( 'ID' => $host_548 )
);
clean_post_cache( $host_548 );

wp_set_current_user( 3 );
mcp_denied( 'get-backlinks', array( 'pageId' => $priv_post_548 ), 403 );
$rd_host_548 = mcp_call( 'get-document', array( 'pageId' => $host_548 ) );
mcp_assert( ! str_contains( $rd_host_548['html'], 'Staff only post 548' ), '#548 subscriber does not see private post title even from raw stored link' );
mcp_assert( ! str_contains( $rd_host_548['html'], 'href=' ), '#548 subscriber receives no href to private post' );
mcp_assert( str_contains( $rd_host_548['html'], 'Restricted page' ), '#548 subscriber sees Restricted page placeholder for private post link' );
mcp_assert( str_contains( $rd_host_548['html'], 'custom post prose 548' ), '#548 subscriber retains custom non-linking prose' );

$prev_get_context = $_GET['context'] ?? null;
$_GET['context']  = 'edit';
try {
	$ctx_req = new WP_REST_Request( 'GET', '/wp-mem/v1/document/' . $host_548 );
	$ctx_req->set_param( 'context', 'edit' );
	$ctx_res  = rest_do_request( $ctx_req );
	$ctx_data = $ctx_res->get_data();
	mcp_assert( 200 === $ctx_res->get_status(), '#544 subscriber can still read Internal document with context=edit param' );
	mcp_assert( ! str_contains( (string) ( $ctx_data['html'] ?? '' ), 'Staff only post 548' ), '#544 context=edit on /wp-mem/v1/document/{id} still masks private post link' );
	mcp_assert( str_contains( (string) ( $ctx_data['html'] ?? '' ), 'Restricted page' ), '#544 context=edit returns Restricted page for unauthorized reader' );
} finally {
	if ( null === $prev_get_context ) {
		unset( $_GET['context'] );
	} else {
		$_GET['context'] = $prev_get_context;
	}
}

// Verify PATHINFO index permalinks (/index.php/%year%/%monthnum%/%day%/%postname%/) mask private posts
// and CPT URLs (?post_type=book&name=... or /books/<slug>/) sharing a post slug are never misclassified as posts.
wp_set_current_user( 1 );
global $wp_rewrite;
$prev_permalink_structure = get_option( 'permalink_structure' );
$priv_post_obj_548        = get_post( $priv_post_548 );
$priv_post_slug_548       = (string) $priv_post_obj_548->post_name;
register_post_type(
	'wp_mem_test_book',
	array(
		'public'  => true,
		'rewrite' => array( 'slug' => 'books' ),
	)
);
$wp_rewrite->set_permalink_structure( '/index.php/%year%/%monthnum%/%day%/%postname%/' );
add_rewrite_rule( '^index\.php/catalog/([^/]+)/?$', 'index.php?post_type=wp_mem_test_book&name=$matches[1]', 'top' );
$wp_rewrite->flush_rules( false );
try {
	$index_post_url  = (string) get_permalink( $priv_post_548 );
	$cpt_pretty_url  = home_url( '/index.php/books/' . $priv_post_slug_548 . '/' );
	$cpt_catalog_url = home_url( '/index.php/catalog/' . $priv_post_slug_548 . '/' );
	$cpt_query_url   = add_query_arg(
		array(
			'post_type' => 'wp_mem_test_book',
			'name'      => $priv_post_slug_548,
		),
		home_url( '/' )
	);

	wp_set_current_user( 3 );
	$resolved_index = wp_mem_feature_25_resolve_url_to_page_info( $index_post_url );
	mcp_assert( ! empty( $resolved_index['is_internal_page'] ) && (int) $resolved_index['page_id'] === (int) $priv_post_548, '#548 PATHINFO index permalink resolves private post for unauthorized viewer' );

	$resolved_cpt_pretty = wp_mem_feature_25_resolve_url_to_page_info( $cpt_pretty_url );
	mcp_assert( empty( $resolved_cpt_pretty['is_internal_page'] ), '#548 CPT pretty permalink sharing a private post slug is not misclassified as a post' );

	$resolved_cpt_catalog = wp_mem_feature_25_resolve_url_to_page_info( $cpt_catalog_url );
	mcp_assert( empty( $resolved_cpt_catalog['is_internal_page'] ), '#548 CPT post_type+name rewrite rule sharing a private post slug is not misclassified as a post' );

	$resolved_cpt_query = wp_mem_feature_25_resolve_url_to_page_info( $cpt_query_url );
	mcp_assert( empty( $resolved_cpt_query['is_internal_page'] ), '#548 CPT ?post_type=&name= query sharing a private post slug is not misclassified as a post' );

	$mixed_html_548 = sprintf(
		'<p><a href="%1$s">Staff only post 548</a> | <a href="%2$s">Book Catalog Entry</a> | <a href="%3$s">Book Query Entry</a></p>',
		esc_url( $index_post_url ),
		esc_url( $cpt_pretty_url ),
		esc_url( $cpt_query_url )
	);
	$masked_548 = wp_mem_feature_24_resolve_inline_links_html( $mixed_html_548 );
	mcp_assert( ! str_contains( $masked_548, 'Staff only post 548' ) && str_contains( $masked_548, 'Restricted page' ), '#548 index-permalink private post link is masked for subscriber' );
	mcp_assert( str_contains( $masked_548, 'Book Catalog Entry</a>' ) && str_contains( $masked_548, esc_url( $cpt_pretty_url ) ), '#548 CPT pretty link stays intact' );
	mcp_assert( str_contains( $masked_548, 'Book Query Entry</a>' ), '#548 CPT query link stays intact' );
} finally {
	unregister_post_type( 'wp_mem_test_book' );
	$wp_rewrite->set_permalink_structure( (string) $prev_permalink_structure );
	$wp_rewrite->flush_rules( false );
}

wp_set_current_user( 1 );
