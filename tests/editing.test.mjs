import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import { fileURLToPath } from 'node:url';
import { runInNewContext } from 'node:vm';
import { casesFor } from './support/unit.mjs';

const check = casesFor('editing');

// #4 – Extend page creation to support user-defined collections
check(
    4,
    'createPage',
    'Creating “Sprint Retro” adds the page to Sprint Tasks immediately and leaves Team Docs unchanged.',
    {
        pages: [
            {
                id: 101,
                title: 'Kickoff Notes',
                content: 'Initial scope.',
                collectionId: 'col-sprint',
                createdAt: '2026-05-01T08:00:00Z',
            },
        ],
        collections: [
            { id: 'col-sprint', name: 'Sprint Tasks', pageIds: [101] },
            { id: 'col-docs', name: 'Team Docs', pageIds: [100] },
        ],
        title: 'Sprint Retro',
        content: 'Review shipped milestones.',
        collectionId: 'col-sprint',
        nextId: 102,
        createdAt: '2026-05-01T09:00:00Z',
    },
    {
        ok: true,
        error: null,
        page: {
            id: 102,
            title: 'Sprint Retro',
            content: 'Review shipped milestones.',
            collectionId: 'col-sprint',
            createdAt: '2026-05-01T09:00:00Z',
        },
        pages: [
            {
                id: 101,
                title: 'Kickoff Notes',
                content: 'Initial scope.',
                collectionId: 'col-sprint',
                createdAt: '2026-05-01T08:00:00Z',
            },
            {
                id: 102,
                title: 'Sprint Retro',
                content: 'Review shipped milestones.',
                collectionId: 'col-sprint',
                createdAt: '2026-05-01T09:00:00Z',
            },
        ],
        collections: [
            { id: 'col-sprint', name: 'Sprint Tasks', pageIds: [101, 102] },
            { id: 'col-docs', name: 'Team Docs', pageIds: [100] },
        ],
    },
);

check(
    4,
    'createPage',
    'Creating “Quick Scratchpad” without a collection saves it as a standalone page.',
    {
        pages: [
            {
                id: 101,
                title: 'Kickoff Notes',
                content: 'Initial scope.',
                collectionId: 'col-sprint',
                createdAt: '2026-05-01T08:00:00Z',
            },
        ],
        collections: [{ id: 'col-sprint', name: 'Sprint Tasks', pageIds: [101] }],
        title: 'Quick Scratchpad',
        content: 'Draft ideas.',
        collectionId: null,
        nextId: 103,
        createdAt: '2026-05-01T09:15:00Z',
    },
    {
        ok: true,
        error: null,
        page: {
            id: 103,
            title: 'Quick Scratchpad',
            content: 'Draft ideas.',
            collectionId: null,
            createdAt: '2026-05-01T09:15:00Z',
        },
        pages: [
            {
                id: 101,
                title: 'Kickoff Notes',
                content: 'Initial scope.',
                collectionId: 'col-sprint',
                createdAt: '2026-05-01T08:00:00Z',
            },
            {
                id: 103,
                title: 'Quick Scratchpad',
                content: 'Draft ideas.',
                collectionId: null,
                createdAt: '2026-05-01T09:15:00Z',
            },
        ],
        collections: [{ id: 'col-sprint', name: 'Sprint Tasks', pageIds: [101] }],
    },
);

check(
    4,
    'createPage',
    'Creating a page in a missing collection fails without saving an orphaned page.',
    {
        pages: [
            {
                id: 101,
                title: 'Kickoff Notes',
                content: 'Initial scope.',
                collectionId: 'col-sprint',
                createdAt: '2026-05-01T08:00:00Z',
            },
        ],
        collections: [{ id: 'col-sprint', name: 'Sprint Tasks', pageIds: [101] }],
        title: 'Orphaned Plan',
        content: 'Should not save.',
        collectionId: 'col-missing',
        nextId: 104,
        createdAt: '2026-05-01T09:30:00Z',
    },
    {
        ok: false,
        error: 'collection_not_found',
        page: null,
        pages: [
            {
                id: 101,
                title: 'Kickoff Notes',
                content: 'Initial scope.',
                collectionId: 'col-sprint',
                createdAt: '2026-05-01T08:00:00Z',
            },
        ],
        collections: [{ id: 'col-sprint', name: 'Sprint Tasks', pageIds: [101] }],
    },
);

check(
    4,
    'reopenPage',
    'Reopening “Release Checklist” restores the paragraph and its Product Releases membership.',
    {
        pageId: 102,
        storedPages: [
            {
                id: 102,
                title: 'Release Checklist',
                markup: '<!-- wp:paragraph --><p>Verify staging deploy.</p><!-- /wp:paragraph -->',
                collectionId: 'col-releases',
                updatedAt: '2026-05-01T09:00:00Z',
            },
        ],
        collections: [{ id: 'col-releases', name: 'Product Releases', pageIds: [101, 102] }],
    },
    {
        id: 102,
        title: 'Release Checklist',
        collectionId: 'col-releases',
        collectionName: 'Product Releases',
        blocks: [{ type: 'paragraph', text: 'Verify staging deploy.' }],
    },
);

// #5 – Extend the block editor with interactive checklists and callouts
check(
    5,
    'buildBlockDocument',
    'Building Weekly Sync keeps the heading, list, toggle, quote, divider and info callout in order.',
    {
        existingBlocks: [],
        nextBlockNumber: 1,
        additions: [
            { type: 'heading', text: 'Weekly Sync' },
            { type: 'list', items: ['Review milestones', 'Confirm owners'] },
            { type: 'toggle', summary: 'Past Decisions', body: 'Adopted weekly demos.' },
            { type: 'quote', text: 'Ship small increments.', citation: 'Team Handbook' },
            { type: 'divider' },
            { type: 'callout', tone: 'info', text: 'Next release freezes Thursday.' },
        ],
    },
    [
        { id: 'b1', type: 'heading', level: 2, text: 'Weekly Sync' },
        { id: 'b2', type: 'list', ordered: false, items: ['Review milestones', 'Confirm owners'] },
        { id: 'b3', type: 'toggle', summary: 'Past Decisions', body: 'Adopted weekly demos.', open: false },
        { id: 'b4', type: 'quote', text: 'Ship small increments.', citation: 'Team Handbook' },
        { id: 'b5', type: 'divider' },
        { id: 'b6', type: 'callout', tone: 'info', icon: 'info', text: 'Next release freezes Thursday.' },
    ],
);

check(
    5,
    'toggleChecklistItem',
    'Checking “Send meeting summary” preserves the other two check states and all task text.',
    {
        blocks: [
            {
                id: 'b1',
                type: 'checklist',
                items: [
                    { id: 't1', text: 'Book conference room', checked: false },
                    { id: 't2', text: 'Send meeting summary', checked: false },
                    { id: 't3', text: 'Update roadmap', checked: true },
                ],
            },
        ],
        blockId: 'b1',
        itemId: 't2',
    },
    [
        {
            id: 'b1',
            type: 'checklist',
            items: [
                { id: 't1', text: 'Book conference room', checked: false },
                { id: 't2', text: 'Send meeting summary', checked: true },
                { id: 't3', text: 'Update roadmap', checked: true },
            ],
        },
    ],
);

check(
    5,
    'toggleChecklistItem',
    'Unchecking “Update roadmap” leaves its neighbors and the adjacent warning callout unchanged.',
    {
        blocks: [
            {
                id: 'b1',
                type: 'checklist',
                items: [
                    { id: 't1', text: 'Book conference room', checked: true },
                    { id: 't2', text: 'Send meeting summary', checked: false },
                    { id: 't3', text: 'Update roadmap', checked: true },
                ],
            },
            {
                id: 'b2',
                type: 'callout',
                tone: 'warning',
                icon: 'alert',
                text: 'Budget approval closes Friday.',
            },
        ],
        blockId: 'b1',
        itemId: 't3',
    },
    [
        {
            id: 'b1',
            type: 'checklist',
            items: [
                { id: 't1', text: 'Book conference room', checked: true },
                { id: 't2', text: 'Send meeting summary', checked: false },
                { id: 't3', text: 'Update roadmap', checked: false },
            ],
        },
        { id: 'b2', type: 'callout', tone: 'warning', icon: 'alert', text: 'Budget approval closes Friday.' },
    ],
);

check(
    5,
    'reopenStructuredDocument',
    'Reloading saved meeting notes preserves checked and unchecked task states and warning callout styling in both editing and reading views.',
    {
        savedMarkup: [
            '<!-- wp:wp-mem/checklist {"items":[{"text":"Book conference room","checked":true},{"text":"Send meeting summary","checked":false}]} /-->',
            '<!-- wp:wp-mem/callout {"tone":"warning","icon":"alert"} -->',
            '<p>Budget approval closes Friday.</p>',
            '<!-- /wp:wp-mem/callout -->',
        ].join('\n'),
    },
    {
        editingView: [
            {
                type: 'checklist',
                editable: true,
                items: [
                    { text: 'Book conference room', checked: true },
                    { text: 'Send meeting summary', checked: false },
                ],
            },
            {
                type: 'callout',
                editable: true,
                tone: 'warning',
                icon: 'alert',
                text: 'Budget approval closes Friday.',
            },
        ],
        readingView: [
            {
                type: 'checklist',
                editable: false,
                items: [
                    { text: 'Book conference room', checked: true },
                    { text: 'Send meeting summary', checked: false },
                ],
            },
            {
                type: 'callout',
                editable: false,
                tone: 'warning',
                icon: 'alert',
                text: 'Budget approval closes Friday.',
            },
        ],
    },
);

check(
    5,
    'pressEnterInChecklist',
    'Pressing Enter between two words in a checklist splits the task at the caret without dropping text.',
    {
        blocks: [
            {
                id: 'b1',
                type: 'checklist',
                items: [{ id: 't1', text: 'Draft launch notes', checked: false }],
            },
        ],
        blockId: 'b1',
        itemId: 't1',
        caretOffset: 6,
    },
    {
        blocks: [
            {
                id: 'b1',
                type: 'checklist',
                items: [
                    { id: 't1', text: 'Draft ', checked: false },
                    { id: 't2', text: 'launch notes', checked: false },
                ],
            },
        ],
        focusedBlockId: 'b1',
        focusedItemId: 't2',
        exited: false,
    },
);

check(
    5,
    'pressEnterInChecklist',
    'Pressing Enter on an empty final checklist row removes the blank task and exits into a paragraph.',
    {
        blocks: [
            {
                id: 'b1',
                type: 'checklist',
                items: [
                    { id: 't1', text: 'Confirm release window', checked: false },
                    { id: 't2', text: '', checked: false },
                ],
            },
        ],
        blockId: 'b1',
        itemId: 't2',
        nextBlockId: 'b2',
    },
    {
        blocks: [
            {
                id: 'b1',
                type: 'checklist',
                items: [{ id: 't1', text: 'Confirm release window', checked: false }],
            },
            { id: 'b2', type: 'paragraph', text: '' },
        ],
        focusedBlockId: 'b2',
        focusedItemId: null,
        exited: true,
    },
);

check(
    5,
    'reopenStructuredDocument',
    'Reloading a nested callout with custom background color and citation preserves styling and content in editing and reading views.',
    {
        savedMarkup: [
            '<!-- wp:wp-mem/callout {"tone":"warning","icon":"alert","citation":"Team Handbook","style":{"color":{"background":"#e0f2fe","text":"#14532d"}}} -->',
            '<!-- wp:paragraph --><p>Freeze starts Thursday.</p><!-- /wp:paragraph -->',
            '<!-- wp:paragraph --><p>Escalate blockers early.</p><!-- /wp:paragraph -->',
            '<!-- /wp:wp-mem/callout -->',
        ].join('\n'),
    },
    {
        editingView: [
            {
                type: 'callout',
                editable: true,
                tone: 'warning',
                icon: 'alert',
                text: 'Freeze starts Thursday.\nEscalate blockers early.',
                citation: 'Team Handbook',
                backgroundColor: '#e0f2fe',
                textColor: '#14532d',
            },
        ],
        readingView: [
            {
                type: 'callout',
                editable: false,
                tone: 'warning',
                icon: 'alert',
                text: 'Freeze starts Thursday.\nEscalate blockers early.',
                citation: 'Team Handbook',
                backgroundColor: '#e0f2fe',
                textColor: '#14532d',
            },
        ],
    },
);

// #6 – Verify inline formatting, links and code
check(
    6,
    'applyInlineFormats',
    'Formatting five ranges in one paragraph applies bold, italic, highlight, link and code only to the selected words.',
    {
        text: 'Review the launch brief, check urgent risks, open Design Hub, and run wp eval.',
        marks: [],
        operations: [
            { type: 'bold', start: 0, end: 6 },
            { type: 'italic', start: 11, end: 23 },
            { type: 'highlight', start: 31, end: 43, color: 'yellow' },
            { type: 'link', start: 50, end: 60, href: 'https://docs.example.com/design' },
            { type: 'code', start: 70, end: 77 },
        ],
    },
    {
        ok: true,
        error: null,
        text: 'Review the launch brief, check urgent risks, open Design Hub, and run wp eval.',
        html: '<strong>Review</strong> the <em>launch brief</em>, check <mark data-color="yellow">urgent risks</mark>, open <a href="https://docs.example.com/design">Design Hub</a>, and run <code>wp eval</code>.',
        marks: [
            { type: 'bold', start: 0, end: 6 },
            { type: 'italic', start: 11, end: 23 },
            { type: 'highlight', start: 31, end: 43, color: 'yellow' },
            { type: 'link', start: 50, end: 60, href: 'https://docs.example.com/design' },
            { type: 'code', start: 70, end: 77 },
        ],
    },
);

check(
    6,
    'parseInlineParagraph',
    'Reopening a saved paragraph restores the original ranges for bold, italics, yellow highlight, the Design Hub link target, and inline code.',
    {
        html: '<strong>Review</strong> the <em>launch brief</em>, check <mark data-color="yellow">urgent risks</mark>, open <a href="https://docs.example.com/design">Design Hub</a>, and run <code>wp eval</code>.',
    },
    {
        text: 'Review the launch brief, check urgent risks, open Design Hub, and run wp eval.',
        marks: [
            { type: 'bold', start: 0, end: 6 },
            { type: 'italic', start: 11, end: 23 },
            { type: 'highlight', start: 31, end: 43, color: 'yellow' },
            { type: 'link', start: 50, end: 60, href: 'https://docs.example.com/design' },
            { type: 'code', start: 70, end: 77 },
        ],
    },
);

check(
    6,
    'applyInlineFormats',
    'Attempting to add a link with an unsafe script address rejects the link and keeps the existing inline code span intact.',
    {
        text: 'Run wp eval before opening Help Desk.',
        marks: [{ type: 'code', start: 4, end: 11 }],
        operations: [{ type: 'link', start: 27, end: 36, href: 'javascript:alert(1)' }],
    },
    {
        ok: false,
        error: 'invalid_link_url',
        text: 'Run wp eval before opening Help Desk.',
        html: 'Run <code>wp eval</code> before opening Help Desk.',
        marks: [{ type: 'code', start: 4, end: 11 }],
    },
);

check(
    6,
    'applyInlineFormats',
    'Highlighting two ranges in distinct colors and setting a third to a palette text color keeps each mark separate.',
    {
        text: 'Check gold alert, mint note, and crimson text.',
        marks: [],
        operations: [
            { type: 'highlight', start: 6, end: 16, backgroundColor: '#fcb900' },
            { type: 'highlight', start: 18, end: 27, backgroundColor: '#7bdcb5' },
            { type: 'highlight', start: 33, end: 45, textColorSlug: 'vivid-red' },
        ],
    },
    {
        ok: true,
        error: null,
        text: 'Check gold alert, mint note, and crimson text.',
        html: 'Check <mark style="background-color:#fcb900">gold alert</mark>, <mark style="background-color:#7bdcb5">mint note</mark>, and <mark class="has-inline-color has-vivid-red-color" style="background-color:rgba(0, 0, 0, 0)">crimson text</mark>.',
        marks: [
            { type: 'highlight', start: 6, end: 16, backgroundColor: '#fcb900' },
            { type: 'highlight', start: 18, end: 27, backgroundColor: '#7bdcb5' },
            { type: 'highlight', start: 33, end: 45, textColorSlug: 'vivid-red' },
        ],
    },
);

check(
    6,
    'applyInlineFormats',
    'Rejects unsafe CSS injection in highlight color values while preserving existing marks.',
    {
        text: 'Inspect alert color.',
        marks: [{ type: 'bold', start: 0, end: 7 }],
        operations: [{ type: 'highlight', start: 8, end: 13, backgroundColor: 'red;background-image:url(https://evil.invalid)' }],
    },
    {
        ok: false,
        error: 'invalid_color',
        text: 'Inspect alert color.',
        html: '<strong>Inspect</strong> alert color.',
        marks: [{ type: 'bold', start: 0, end: 7 }],
    },
);

check(
    6,
    'applyInlineFormats',
    'Rejects backslash-authority link hrefs while preserving existing marks (#550).',
    {
        text: 'Open Payroll link.',
        marks: [{ type: 'bold', start: 0, end: 4 }],
        operations: [{ type: 'link', start: 5, end: 12, href: '/\\evil.example/phish' }],
    },
    {
        ok: false,
        error: 'invalid_link_url',
        text: 'Open Payroll link.',
        html: '<strong>Open</strong> Payroll link.',
        marks: [{ type: 'bold', start: 0, end: 4 }],
    },
);

check(
    6,
    'applyInlineFormats',
    'Rejects ASCII DEL (0x7F) control characters in link hrefs while preserving existing marks (#550).',
    {
        text: 'Open Payroll link.',
        marks: [{ type: 'bold', start: 0, end: 4 }],
        operations: [{ type: 'link', start: 5, end: 12, href: '/docs/pay\u007froll' }],
    },
    {
        ok: false,
        error: 'invalid_link_url',
        text: 'Open Payroll link.',
        html: '<strong>Open</strong> Payroll link.',
        marks: [{ type: 'bold', start: 0, end: 4 }],
    },
);

check(
    6,
    'applyInlineFormats',
    'Rejects ASCII DEL (0x7F) inside obfuscated link schemes while preserving existing marks (#550).',
    {
        text: 'Open Payroll link.',
        marks: [{ type: 'bold', start: 0, end: 4 }],
        operations: [{ type: 'link', start: 5, end: 12, href: 'java\u007fscript:alert(1)' }],
    },
    {
        ok: false,
        error: 'invalid_link_url',
        text: 'Open Payroll link.',
        html: '<strong>Open</strong> Payroll link.',
        marks: [{ type: 'bold', start: 0, end: 4 }],
    },
);

// #7 – Verify keyboard block insertion from the slash menu
check(
    7,
    'applySlashCommand',
    'Confirming the first quote match in the slash menu inserts a focused quote and keeps the preceding heading.',
    {
        blocks: [
            { id: 'b1', type: 'heading', text: 'Project Plan' },
            { id: 'b2', type: 'paragraph', text: '/quo' },
        ],
        activeBlockId: 'b2',
        catalog: [
            { type: 'heading', title: 'Heading', keywords: ['title', 'h2'] },
            { type: 'quote', title: 'Quote', keywords: ['blockquote', 'cite'] },
            { type: 'callout', title: 'Callout', keywords: ['note', 'notice'] },
            { type: 'checklist', title: 'Checklist', keywords: ['tasks', 'todo'] },
        ],
        action: 'select',
        selectedIndex: 0,
    },
    {
        blocks: [
            { id: 'b1', type: 'heading', text: 'Project Plan' },
            { id: 'b2', type: 'quote', text: '' },
        ],
        focusedBlockId: 'b2',
        caretOffset: 0,
        menuOpen: false,
        readyForInput: true,
    },
);

check(
    7,
    'applySlashCommand',
    'Choosing the second match for “c” with the keyboard inserts a focused, empty checklist.',
    {
        blocks: [{ id: 'b2', type: 'paragraph', text: '/c' }],
        activeBlockId: 'b2',
        catalog: [
            { type: 'heading', title: 'Heading', keywords: ['title', 'h2'] },
            { type: 'callout', title: 'Callout', keywords: ['note', 'notice'] },
            { type: 'checklist', title: 'Checklist', keywords: ['tasks', 'todo'] },
        ],
        action: 'select',
        selectedIndex: 1,
    },
    {
        blocks: [{ id: 'b2', type: 'checklist', items: [{ text: '', checked: false }] }],
        focusedBlockId: 'b2',
        caretOffset: 0,
        menuOpen: false,
        readyForInput: true,
    },
);

check(
    7,
    'applySlashCommand',
    'Cancelling a second slash search closes the menu, clears the temporary query from the empty paragraph, and leaves preceding blocks unchanged.',
    {
        blocks: [
            { id: 'b1', type: 'heading', text: 'Project Plan' },
            { id: 'b2', type: 'quote', text: 'Stay focused.' },
            { id: 'b3', type: 'paragraph', text: '/cal' },
        ],
        activeBlockId: 'b3',
        catalog: [
            { type: 'callout', title: 'Callout', keywords: ['note', 'notice'] },
            { type: 'checklist', title: 'Checklist', keywords: ['tasks', 'todo'] },
        ],
        action: 'cancel',
        selectedIndex: 0,
    },
    {
        blocks: [
            { id: 'b1', type: 'heading', text: 'Project Plan' },
            { id: 'b2', type: 'quote', text: 'Stay focused.' },
            { id: 'b3', type: 'paragraph', text: '' },
        ],
        focusedBlockId: 'b3',
        caretOffset: 0,
        menuOpen: false,
        readyForInput: true,
    },
);

check(
    7,
    'applySlashCommand',
    'Typing a slash inside a paragraph that already has text does not trigger block replacement and preserves the paragraph wording.',
    {
        blocks: [{ id: 'b2', type: 'paragraph', text: 'Check /quo later' }],
        activeBlockId: 'b2',
        catalog: [{ type: 'quote', title: 'Quote', keywords: ['blockquote', 'cite'] }],
        action: 'select',
        selectedIndex: 0,
    },
    {
        blocks: [{ id: 'b2', type: 'paragraph', text: 'Check /quo later' }],
        focusedBlockId: 'b2',
        caretOffset: 16,
        menuOpen: false,
        readyForInput: true,
    },
);

// #8 – Verify Markdown shortcuts for block formatting
check(
    8,
    'applyMarkdownShortcut',
    'Typing two hash marks and a space in a paragraph converts it into an editable level 2 heading and records the prior text for undo.',
    { blocks: [{ id: 'b1', type: 'paragraph', text: '## ' }], activeBlockId: 'b1', history: [] },
    {
        blocks: [{ id: 'b1', type: 'heading', level: 2, text: '' }],
        history: [{ blockId: 'b1', previous: { id: 'b1', type: 'paragraph', text: '## ' } }],
        transformed: true,
    },
);

check(
    8,
    'applyMarkdownShortcut',
    'Typing a hyphen and a space in the second paragraph converts it into an editable unordered list while leaving the heading above intact.',
    {
        blocks: [
            { id: 'b1', type: 'heading', level: 2, text: 'Agenda' },
            { id: 'b2', type: 'paragraph', text: '- ' },
        ],
        activeBlockId: 'b2',
        history: [],
    },
    {
        blocks: [
            { id: 'b1', type: 'heading', level: 2, text: 'Agenda' },
            { id: 'b2', type: 'list', ordered: false, items: [''] },
        ],
        history: [{ blockId: 'b2', previous: { id: 'b2', type: 'paragraph', text: '- ' } }],
        transformed: true,
    },
);

check(
    8,
    'applyMarkdownShortcut',
    'Typing a numbered list marker and a space in the third paragraph converts it into an editable ordered list while preserving earlier blocks.',
    {
        blocks: [
            { id: 'b1', type: 'heading', level: 2, text: 'Agenda' },
            { id: 'b2', type: 'list', ordered: false, items: ['Budget'] },
            { id: 'b3', type: 'paragraph', text: '1. ' },
        ],
        activeBlockId: 'b3',
        history: [],
    },
    {
        blocks: [
            { id: 'b1', type: 'heading', level: 2, text: 'Agenda' },
            { id: 'b2', type: 'list', ordered: false, items: ['Budget'] },
            { id: 'b3', type: 'list', ordered: true, items: [''] },
        ],
        history: [{ blockId: 'b3', previous: { id: 'b3', type: 'paragraph', text: '1. ' } }],
        transformed: true,
    },
);

check(
    8,
    'undoLastTransform',
    'Undoing a heading shortcut restores the two hash marks and space without changing the adjacent blocks.',
    {
        blocks: [
            { id: 'b1', type: 'heading', level: 2, text: '' },
            { id: 'b2', type: 'paragraph', text: 'Keep this note.' },
        ],
        history: [{ blockId: 'b1', previous: { id: 'b1', type: 'paragraph', text: '## ' } }],
    },
    {
        blocks: [
            { id: 'b1', type: 'paragraph', text: '## ' },
            { id: 'b2', type: 'paragraph', text: 'Keep this note.' },
        ],
        history: [],
        undone: true,
    },
);

check(
    8,
    'applyMarkdownShortcut',
    'Typing two hash marks without a following space leaves the paragraph unchanged and adds no undo entry.',
    { blocks: [{ id: 'b1', type: 'paragraph', text: '##NoSpace' }], activeBlockId: 'b1', history: [] },
    { blocks: [{ id: 'b1', type: 'paragraph', text: '##NoSpace' }], history: [], transformed: false },
);

check(
    8,
    'applyMarkdownShortcut',
    'Typing [] followed by a space converts a paragraph into an unchecked checklist and records undo state.',
    { blocks: [{ id: 'b1', type: 'paragraph', text: '[] Task' }], activeBlockId: 'b1', history: [] },
    {
        blocks: [{ id: 'b1', type: 'checklist', items: [{ text: 'Task', checked: false }] }],
        history: [{ blockId: 'b1', previous: { id: 'b1', type: 'paragraph', text: '[] Task' } }],
        transformed: true,
    },
);

check(
    8,
    'applyMarkdownShortcut',
    'Typing - [x] followed by a space converts a paragraph into a checked checklist item.',
    { blocks: [{ id: 'b1', type: 'paragraph', text: '- [x] Done' }], activeBlockId: 'b1', history: [] },
    {
        blocks: [{ id: 'b1', type: 'checklist', items: [{ text: 'Done', checked: true }] }],
        history: [{ blockId: 'b1', previous: { id: 'b1', type: 'paragraph', text: '- [x] Done' } }],
        transformed: true,
    },
);

check(
    8,
    'applyMarkdownShortcut',
    'Typing an escaped or inline task marker leaves the paragraph literal without recording an undo entry.',
    { blocks: [{ id: 'b1', type: 'paragraph', text: '\\[] Escaped' }], activeBlockId: 'b1', history: [] },
    { blocks: [{ id: 'b1', type: 'paragraph', text: '\\[] Escaped' }], history: [], transformed: false },
);

// #9 – Verify copy, duplicate, move and delete actions on individual blocks
check(
    9,
    'runBlockAction',
    'Duplicating a formatted paragraph inserts an identical copy directly below it while preserving the original paragraph and the following list.',
    {
        blocks: [
            { id: 'b1', type: 'paragraph', html: '<strong>Launch</strong> day plan.' },
            { id: 'b2', type: 'list', ordered: false, items: ['QA signoff', 'Publish'] },
        ],
        clipboard: null,
        nextBlockId: 'b4',
        action: { type: 'duplicate', blockId: 'b1' },
    },
    {
        blocks: [
            { id: 'b1', type: 'paragraph', html: '<strong>Launch</strong> day plan.' },
            { id: 'b4', type: 'paragraph', html: '<strong>Launch</strong> day plan.' },
            { id: 'b2', type: 'list', ordered: false, items: ['QA signoff', 'Publish'] },
        ],
        clipboard: null,
    },
);

check(
    9,
    'runBlockAction',
    'Copying an unordered list places its list items on the clipboard without altering any blocks in the document.',
    {
        blocks: [
            { id: 'b1', type: 'paragraph', html: 'Release notes.' },
            { id: 'b2', type: 'list', ordered: false, items: ['QA signoff', 'Publish'] },
        ],
        clipboard: null,
        nextBlockId: 'b4',
        action: { type: 'copy', blockId: 'b2' },
    },
    {
        blocks: [
            { id: 'b1', type: 'paragraph', html: 'Release notes.' },
            { id: 'b2', type: 'list', ordered: false, items: ['QA signoff', 'Publish'] },
        ],
        clipboard: { type: 'list', ordered: false, items: ['QA signoff', 'Publish'] },
    },
);

check(
    9,
    'runBlockAction',
    'Pasting the copied image after a list keeps its URL and alt text and leaves the clipboard intact.',
    {
        blocks: [
            { id: 'b1', type: 'paragraph', html: 'Release notes.' },
            { id: 'b2', type: 'list', ordered: false, items: ['QA signoff', 'Publish'] },
        ],
        clipboard: { type: 'image', url: 'https://cdn.example.com/wireframe.png', alt: 'Homepage wireframe' },
        nextBlockId: 'b4',
        action: { type: 'paste', afterBlockId: 'b2' },
    },
    {
        blocks: [
            { id: 'b1', type: 'paragraph', html: 'Release notes.' },
            { id: 'b2', type: 'list', ordered: false, items: ['QA signoff', 'Publish'] },
            {
                id: 'b4',
                type: 'image',
                url: 'https://cdn.example.com/wireframe.png',
                alt: 'Homepage wireframe',
            },
        ],
        clipboard: { type: 'image', url: 'https://cdn.example.com/wireframe.png', alt: 'Homepage wireframe' },
    },
);

check(
    9,
    'runBlockAction',
    'Moving a duplicated image block up places it ahead of the original image block without modifying either image or the leading paragraph.',
    {
        blocks: [
            { id: 'b1', type: 'paragraph', html: 'Release notes.' },
            {
                id: 'b3',
                type: 'image',
                url: 'https://cdn.example.com/wireframe.png',
                alt: 'Homepage wireframe',
            },
            {
                id: 'b4',
                type: 'image',
                url: 'https://cdn.example.com/wireframe.png',
                alt: 'Homepage wireframe',
            },
        ],
        clipboard: null,
        nextBlockId: 'b5',
        action: { type: 'move', blockId: 'b4', direction: 'up' },
    },
    {
        blocks: [
            { id: 'b1', type: 'paragraph', html: 'Release notes.' },
            {
                id: 'b4',
                type: 'image',
                url: 'https://cdn.example.com/wireframe.png',
                alt: 'Homepage wireframe',
            },
            {
                id: 'b3',
                type: 'image',
                url: 'https://cdn.example.com/wireframe.png',
                alt: 'Homepage wireframe',
            },
        ],
        clipboard: null,
    },
);

check(
    9,
    'runBlockAction',
    'Deleting a copied list block removes only the copy while leaving the original list, formatted paragraph, and image block intact.',
    {
        blocks: [
            { id: 'b1', type: 'paragraph', html: '<strong>Launch</strong> day plan.' },
            { id: 'b2', type: 'list', ordered: false, items: ['QA signoff', 'Publish'] },
            { id: 'b5', type: 'list', ordered: false, items: ['QA signoff', 'Publish'] },
            {
                id: 'b3',
                type: 'image',
                url: 'https://cdn.example.com/wireframe.png',
                alt: 'Homepage wireframe',
            },
        ],
        clipboard: null,
        nextBlockId: 'b6',
        action: { type: 'delete', blockId: 'b5' },
    },
    {
        blocks: [
            { id: 'b1', type: 'paragraph', html: '<strong>Launch</strong> day plan.' },
            { id: 'b2', type: 'list', ordered: false, items: ['QA signoff', 'Publish'] },
            {
                id: 'b3',
                type: 'image',
                url: 'https://cdn.example.com/wireframe.png',
                alt: 'Homepage wireframe',
            },
        ],
        clipboard: null,
    },
);

// #10 – Verify block conversions preserve text and links
check(
    10,
    'convertBlock',
    'Converting a paragraph containing an API Guide link into a level 2 heading preserves the wording, link range, and target address.',
    {
        block: {
            id: 'b1',
            type: 'paragraph',
            text: 'See API Guide for token setup.',
            links: [{ start: 4, end: 13, href: 'https://docs.example.com/api' }],
        },
        targetType: 'heading',
        options: { level: 2 },
    },
    {
        ok: true,
        error: null,
        block: {
            id: 'b1',
            type: 'heading',
            level: 2,
            text: 'See API Guide for token setup.',
            links: [{ start: 4, end: 13, href: 'https://docs.example.com/api' }],
        },
    },
);

check(
    10,
    'convertBlock',
    'Converting a level 2 heading with an API Guide link back into a paragraph removes the heading level while keeping the wording and link target intact.',
    {
        block: {
            id: 'b1',
            type: 'heading',
            level: 2,
            text: 'See API Guide for token setup.',
            links: [{ start: 4, end: 13, href: 'https://docs.example.com/api' }],
        },
        targetType: 'paragraph',
        options: {},
    },
    {
        ok: true,
        error: null,
        block: {
            id: 'b1',
            type: 'paragraph',
            text: 'See API Guide for token setup.',
            links: [{ start: 4, end: 13, href: 'https://docs.example.com/api' }],
        },
    },
);

check(
    10,
    'convertBlock',
    'Converting the three-item list to a checklist keeps the Release Notes link and creates three unchecked tasks.',
    {
        block: {
            id: 'b2',
            type: 'list',
            ordered: false,
            items: [
                { text: 'Draft agenda', links: [] },
                {
                    text: 'Share Release Notes with QA',
                    links: [{ start: 6, end: 19, href: 'https://docs.example.com/releases' }],
                },
                { text: 'Publish recap', links: [] },
            ],
        },
        targetType: 'checklist',
        options: {},
    },
    {
        ok: true,
        error: null,
        block: {
            id: 'b2',
            type: 'checklist',
            items: [
                { text: 'Draft agenda', links: [], checked: false },
                {
                    text: 'Share Release Notes with QA',
                    links: [{ start: 6, end: 19, href: 'https://docs.example.com/releases' }],
                    checked: false,
                },
                { text: 'Publish recap', links: [], checked: false },
            ],
        },
    },
);

check(
    10,
    'convertBlock',
    'Attempting to convert a divider into a heading rejects the unsupported conversion and leaves the divider block unchanged.',
    { block: { id: 'b3', type: 'divider' }, targetType: 'heading', options: { level: 2 } },
    { ok: false, error: 'unsupported_conversion', block: { id: 'b3', type: 'divider' } },
);

check(
    10,
    'convertBlock',
    'Converting a quote with paragraphs, links, and a citation to a callout preserves the citation and content.',
    {
        block: {
            id: 'b4',
            type: 'quote',
            text: 'First note with Docs link.\nSecond note.',
            paragraphs: ['First note with Docs link.', 'Second note.'],
            links: [{ start: 16, end: 20, href: 'https://docs.example.com/guide' }],
            citation: 'Team Handbook',
        },
        targetType: 'callout',
        options: {},
    },
    {
        ok: true,
        error: null,
        block: {
            id: 'b4',
            type: 'callout',
            tone: 'neutral',
            icon: 'note',
            text: 'First note with Docs link.\nSecond note.',
            paragraphs: ['First note with Docs link.', 'Second note.'],
            citation: 'Team Handbook',
            links: [{ start: 16, end: 20, href: 'https://docs.example.com/guide' }],
        },
    },
);

check(
    10,
    'convertBlock',
    'Converting an ordered nested list to a checklist and back preserves ordered metadata, hierarchy, and links.',
    {
        block: {
            id: 'b5',
            type: 'checklist',
            ordered: true,
            items: [
                { text: 'Top item', links: [], checked: false },
                {
                    text: 'Nested Guide',
                    depth: 1,
                    links: [{ start: 7, end: 12, href: 'https://docs.example.com/nested' }],
                    checked: false,
                },
            ],
        },
        targetType: 'list',
        options: {},
    },
    {
        ok: true,
        error: null,
        block: {
            id: 'b5',
            type: 'list',
            ordered: true,
            items: [
                { text: 'Top item', links: [] },
                {
                    text: 'Nested Guide',
                    depth: 1,
                    links: [{ start: 7, end: 12, href: 'https://docs.example.com/nested' }],
                },
            ],
        },
    },
);

// #11 – Verify drag-and-drop block reordering
check(
    11,
    'reorderBlocks',
    'Dragging the Executive summary paragraph above the Annual Report heading on the canvas reorders both blocks while keeping the trailing chart image in place.',
    {
        blocks: [
            { id: 'b1', type: 'heading', level: 2, text: 'Annual Report', children: [] },
            { id: 'b2', type: 'paragraph', text: 'Executive summary.', children: [] },
            {
                id: 'b3',
                type: 'image',
                url: 'https://cdn.example.com/chart.png',
                alt: 'Revenue chart',
                children: [],
            },
        ],
        sourceId: 'b2',
        targetId: 'b1',
        position: 'before',
        surface: 'canvas',
    },
    {
        ok: true,
        error: null,
        blocks: [
            { id: 'b2', type: 'paragraph', text: 'Executive summary.', children: [] },
            { id: 'b1', type: 'heading', level: 2, text: 'Annual Report', children: [] },
            {
                id: 'b3',
                type: 'image',
                url: 'https://cdn.example.com/chart.png',
                alt: 'Revenue chart',
                children: [],
            },
        ],
    },
);

check(
    11,
    'reorderBlocks',
    'Reordering the quarterly targets list below the Revenue chart image in List View places the list after the image without altering list items or the heading.',
    {
        blocks: [
            { id: 'b1', type: 'heading', level: 2, text: 'Annual Report', children: [] },
            { id: 'b2', type: 'list', ordered: false, items: ['Q1 target', 'Q2 target'], children: [] },
            {
                id: 'b3',
                type: 'image',
                url: 'https://cdn.example.com/chart.png',
                alt: 'Revenue chart',
                children: [],
            },
        ],
        sourceId: 'b2',
        targetId: 'b3',
        position: 'after',
        surface: 'list_view',
    },
    {
        ok: true,
        error: null,
        blocks: [
            { id: 'b1', type: 'heading', level: 2, text: 'Annual Report', children: [] },
            {
                id: 'b3',
                type: 'image',
                url: 'https://cdn.example.com/chart.png',
                alt: 'Revenue chart',
                children: [],
            },
            { id: 'b2', type: 'list', ordered: false, items: ['Q1 target', 'Q2 target'], children: [] },
        ],
    },
);

check(
    11,
    'reorderBlocks',
    'Attempting to drop a toggle container inside its own nested paragraph rejects the circular move and keeps the original hierarchy unchanged.',
    {
        blocks: [
            {
                id: 'b1',
                type: 'toggle',
                summary: 'Notes',
                children: [{ id: 'b1-1', type: 'paragraph', text: 'Nested detail.', children: [] }],
            },
            { id: 'b2', type: 'paragraph', text: 'Closing note.', children: [] },
        ],
        sourceId: 'b1',
        targetId: 'b1-1',
        position: 'inside',
        surface: 'list_view',
    },
    {
        ok: false,
        error: 'cannot_nest_into_descendant',
        blocks: [
            {
                id: 'b1',
                type: 'toggle',
                summary: 'Notes',
                children: [{ id: 'b1-1', type: 'paragraph', text: 'Nested detail.', children: [] }],
            },
            { id: 'b2', type: 'paragraph', text: 'Closing note.', children: [] },
        ],
    },
);

check(
    11,
    'reopenBlockTree',
    'Reopening the reordered page preserves its reading order, nested detail and list below the chart.',
    {
        savedMarkup: [
            '<!-- wp:paragraph --><p>Executive summary.</p><!-- /wp:paragraph -->',
            '<!-- wp:heading --><h2 class="wp-block-heading">Annual Report</h2><!-- /wp:heading -->',
            '<!-- wp:details --><details class="wp-block-details"><summary>Notes</summary>',
            '<!-- wp:paragraph --><p>Nested detail.</p><!-- /wp:paragraph -->',
            '</details><!-- /wp:details -->',
            '<!-- wp:image --><figure class="wp-block-image"><img src="https://cdn.example.com/chart.png" alt="Revenue chart"/></figure><!-- /wp:image -->',
            '<!-- wp:list --><ul class="wp-block-list">',
            '<!-- wp:list-item --><li>Q1 target</li><!-- /wp:list-item -->',
            '<!-- wp:list-item --><li>Q2 target</li><!-- /wp:list-item -->',
            '</ul><!-- /wp:list -->',
        ].join('\n'),
    },
    {
        blocks: [
            { type: 'paragraph', text: 'Executive summary.', children: [] },
            { type: 'heading', level: 2, text: 'Annual Report', children: [] },
            {
                type: 'toggle',
                summary: 'Notes',
                children: [{ type: 'paragraph', text: 'Nested detail.', children: [] }],
            },
            { type: 'image', url: 'https://cdn.example.com/chart.png', alt: 'Revenue chart', children: [] },
            { type: 'list', ordered: false, items: ['Q1 target', 'Q2 target'], children: [] },
        ],
        readingOrder: ['paragraph', 'heading', 'toggle', 'paragraph', 'image', 'list'],
    },
);

// #5 – Regression #549: checklist editor never assigns unsanitized HTML to active-document innerHTML
function loadFeature5Script({ withInertDoc = true, withWpDom = true, withHelpers = true, inertChildren = [] } = {}) {
    const source = readFileSync(new URL('../assets/features/5.js', import.meta.url), 'utf8');
    const helpersSource = readFileSync(new URL('../assets/admin/helpers.js', import.meta.url), 'utf8');
    const activeInnerHtmlWrites = [];
    const inertInnerHtmlWrites = [];
    const wpSafeHtmlCalls = [];
    const registeredBlocks = {};
    const renderedElements = [];

    function makeInertElement(tag, initialHtml = '') {
        let html = initialHtml;
        return {
            nodeType: 1,
            tagName: tag.toUpperCase(),
            attributes: [],
            childNodes: inertChildren,
            children: [],
            parentNode: null,
            firstChild: null,
            get innerHTML() {
                return html;
            },
            set innerHTML(val) {
                inertInnerHtmlWrites.push({ tag, val });
                html = String(val);
            },
            get textContent() {
                return html.replace(/<[^>]*>/g, '');
            },
            querySelectorAll() {
                return [];
            },
            removeAttribute() {},
            setAttribute() {},
            removeChild() {},
            insertBefore() {},
        };
    }

    const document = {
        readyState: 'complete',
        addEventListener() {},
        querySelectorAll() {
            return [];
        },
        createElement(tag) {
            return {
                tagName: tag.toUpperCase(),
                set innerHTML(val) {
                    activeInnerHtmlWrites.push({ tag, val });
                },
                get innerHTML() {
                    return '';
                },
                textContent: '',
                children: [],
                querySelectorAll() {
                    return [];
                },
            };
        },
        implementation: withInertDoc
            ? {
                  createHTMLDocument() {
                      return {
                          body: makeInertElement('body'),
                          createElement(tag) {
                              return makeInertElement(tag);
                          },
                      };
                  },
              }
            : {},
    };

    const window = {
        document,
        URL,
        URLSearchParams,
        wp: {
            dom: withWpDom
                ? {
                      safeHTML(val) {
                          wpSafeHtmlCalls.push(val);
                          return String(val)
                              .replace(/<script\b[^>]*>[\s\S]*?<\/script>/gi, '')
                              .replace(/\son[a-z]+\s*=\s*(?:"[^"]*"|'[^']*'|[^\s>]+)/gi, '');
                      },
                  }
                : undefined,
            blocks: {
                registerBlockType(name, config) {
                    registeredBlocks[name] = config;
                },
                createBlock(name, attrs, inner) {
                    return { name, attributes: attrs, innerBlocks: inner || [] };
                },
            },
            element: {
                createElement(type, props, ...children) {
                    const node = { type, props, children };
                    renderedElements.push(node);
                    return node;
                },
                Fragment: 'Fragment',
                useEffect() {},
                useLayoutEffect() {},
                useRef(v) {
                    return { current: v };
                },
            },
            blockEditor: {
                useBlockProps(p) {
                    return p;
                },
                useInnerBlocksProps(p) {
                    return p;
                },
                InnerBlocks: { Content: 'InnerBlocksContent' },
                RichText: 'RichText',
                InspectorControls: 'InspectorControls',
                BlockControls: 'BlockControls',
            },
            components: {
                PanelBody: 'PanelBody',
                SelectControl: 'SelectControl',
                Button: 'Button',
                Fill: 'Fill',
                ToolbarGroup: 'ToolbarGroup',
                ToolbarDropdownMenu: 'ToolbarDropdownMenu',
                CheckboxControl: 'CheckboxControl',
            },
            i18n: {
                __(s) {
                    return s;
                },
                sprintf(fmt, ...args) {
                    return fmt.replace(/%[sd]/g, () => args.shift());
                },
            },
        },
    };

    const sandbox = { window, document, URL, URLSearchParams };
    if (withHelpers) {
        runInNewContext(helpersSource, sandbox);
        window.wpMemHelpers = sandbox.wpMemHelpers;
    }
    runInNewContext(source, sandbox);
    return {
        registeredBlocks,
        renderedElements,
        activeInnerHtmlWrites,
        inertInnerHtmlWrites,
        wpSafeHtmlCalls,
        wpMemHelpers: window.wpMemHelpers,
    };
}

test('#5 checklist editor parses item, list, and legacy paragraph HTML only in inert documents (#549)', () => {
    const env = loadFeature5Script({ withInertDoc: true, withWpDom: true, withHelpers: true });
    const checklist = env.registeredBlocks['wp-mem/checklist'];
    const callout = env.registeredBlocks['wp-mem/callout'];
    assert.ok(checklist && callout);

    checklist.edit({
        attributes: {
            items: [
                {
                    id: 't1',
                    text: '<img src=x onerror="synthetic">Review <strong>docs</strong>',
                    checked: false,
                },
            ],
        },
        setAttributes() {},
        isSelected: false,
        clientId: 'c1',
    });

    checklist.transforms.from[0].transform(
        { ordered: false, values: '<li><img src=x onerror="synthetic">Item</li>' },
        [],
    );
    callout.transforms.from[1].transform(
        { value: '<p><img src=x onerror="synthetic">Para</p>' },
        [],
    );

    assert.deepEqual(env.activeInnerHtmlWrites, []);
    assert.ok(env.inertInnerHtmlWrites.length >= 3);
    assert.ok(env.wpSafeHtmlCalls.length >= 3);
});

test('#5 checklist editor aligns link validation with canonical URL policy via wpMemHelpers (#549)', () => {
    const env = loadFeature5Script({ withInertDoc: true, withWpDom: true, withHelpers: true });
    const { isSafeLinkUrl } = env.wpMemHelpers;

    for (const allowed of [
        'https://docs.example.com/spec',
        'http://example.com',
        'https://exämple.com',
        'mailto:editor@example.com',
        'tel:+15551212',
        '/docs/guide',
        './relative',
        '../up',
        '#section',
        '?page_id=12',
        'docs/setup',
        'notes.html',
    ]) {
        assert.equal(
            isSafeLinkUrl(allowed, { allowEmpty: false, allowTel: true }),
            true,
            `Expected checklist URL policy to accept ${allowed}`,
        );
    }

    for (const rejected of [
        '',
        'https://',
        'https:///evil.com',
        'http:evil.com',
        'https://\\evil.com',
        'https://[invalid',
        '//evil.com',
        '/\\evil.com',
        '\\/evil.com',
        '\\evil.com',
        '/&#47;evil.com',
        '/&#92;evil.com',
        'docs\\setup',
        'javascript:alert(1)',
        'javascript\u00a0:alert(1)',
        'java&#x09;script:alert(1)',
        'javascript://example.com/%0aalert(1)',
        'data:text/html,hi',
        'vbscript:msgbox(1)',
        'file:///etc/passwd',
    ]) {
        assert.equal(
            isSafeLinkUrl(rejected, { allowEmpty: false, allowTel: true }),
            false,
            `Expected checklist URL policy to reject ${rejected}`,
        );
    }
});

test('#5 checklist conversion protects new tabs even when a link already has rel tokens (#549)', () => {
    for (const [target, rel, expected] of [
        ['_blank', 'opener', 'noopener noreferrer'],
        ['_blank', 'nofollow', 'nofollow noopener noreferrer'],
        ['_BLANK', 'ugc OpEnEr\tNOOPENER noreferrer noopener', 'ugc noopener noreferrer'],
        ['_blank', 'noopener noreferrer', 'noopener noreferrer'],
        ['_self', 'nofollow', 'nofollow'],
    ]) {
        const attrs = { href: '/guide', rel, target };
        const link = {
            nodeType: 1,
            tagName: 'A',
            attributes: Object.entries(attrs).map(([name, value]) => ({ name, value })),
            setAttribute(name, value) { attrs[name] = value; },
            removeAttribute(name) { delete attrs[name]; },
        };
        const { registeredBlocks } = loadFeature5Script({ inertChildren: [link] });
        const fromParagraph = registeredBlocks['wp-mem/checklist'].transforms.from.find(
            (entry) => entry.blocks?.includes('core/paragraph')
        );
        fromParagraph.transform({ content: `<a href="/guide" rel="${rel}" target="${target}">Guide</a>` });
        assert.deepEqual(attrs, { href: '/guide', target: target.toLowerCase(), rel: expected });
    }
});

test('#5 checklist editor falls back safely without touching active-document innerHTML when inert document API is absent (#549)', () => {
    const env = loadFeature5Script({ withInertDoc: false, withWpDom: false, withHelpers: false });
    const checklist = env.registeredBlocks['wp-mem/checklist'];
    const callout = env.registeredBlocks['wp-mem/callout'];

    checklist.edit({
        attributes: {
            items: [
                {
                    id: 't1',
                    text: '<img src=x onerror="synthetic">Fallback text',
                    checked: false,
                },
            ],
        },
        setAttributes() {},
        isSelected: false,
        clientId: 'c1',
    });

    const richText = env.renderedElements.find((n) => n.type === 'RichText');
    assert.equal(richText.props.value, 'Fallback text');

    const checkbox = env.renderedElements.find((n) => n.type === 'CheckboxControl');
    assert.equal(checkbox.props['aria-label'], 'Toggle completion for Fallback text');

    const quoteBlock = callout.transforms.from[1].transform(
        { value: '<p><img src=x onerror="synthetic">Fallback para</p>' },
        [],
    );
    assert.equal(quoteBlock.innerBlocks[0].attributes.content, 'Fallback para');
    assert.deepEqual(env.activeInnerHtmlWrites, []);
});

test('#5 registers wp-dom and wp-mem-helpers as dependencies for the checklist editor script (#549)', () => {
    const repoRoot = fileURLToPath(new URL('..', import.meta.url));
    const php = `
        define('ABSPATH', $argv[1] . '/');
        define('WP_MEM_DIR', $argv[1] . '/');
        define('WP_MEM_URL', 'https://example.test/wp-content/plugins/wp-mem/');
        $registered = array();
        function add_action() {}
        function wp_mem_version() { return '0.0.18'; }
        function __( $s ) { return $s; }
        function wp_register_style() {}
        function register_block_type() {}
        function wp_script_is( $h, $list = 'enqueued' ) { global $registered; return 'registered' === $list && isset( $registered[ $h ] ); }
        function wp_register_script( $h, $src = '', $deps = array() ) { global $registered; $registered[ $h ] = array( 'src' => $src, 'deps' => $deps ); }
        require WP_MEM_DIR . 'includes/helpers.php';
        require WP_MEM_DIR . 'includes/features/5.php';
        wp_mem_feature_5_register_blocks();
        echo json_encode( $registered, JSON_THROW_ON_ERROR );
    `;
    const registered = JSON.parse(execFileSync('php', ['-r', php, repoRoot], { encoding: 'utf8' }));
    assert.ok(registered['wp-mem-helpers'], 'wp-mem-helpers must be registered');
    assert.ok(registered['wp-mem-feature-5-editor'], 'wp-mem-feature-5-editor must be registered');
    assert.ok(
        registered['wp-mem-feature-5-editor'].deps.includes('wp-dom'),
        'wp-mem-feature-5-editor must depend on wp-dom',
    );
    assert.ok(
        registered['wp-mem-feature-5-editor'].deps.includes('wp-mem-helpers'),
        'wp-mem-feature-5-editor must depend on wp-mem-helpers',
    );
});
