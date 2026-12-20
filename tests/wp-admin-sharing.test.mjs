import { casesFor } from './support/unit.mjs';

const check = casesFor('admin/sharing');

check(
    86,
    'pageControls',
    "A commenter may reply but cannot edit, share or join an editor session.",
    {
        "read": true,
        "comment": true,
        "edit": false,
        "share": false
    },
    {
        "discuss": true,
        "edit": false,
        "share": false,
        "presence": false
    },
);

check(
    86,
    'pageControls',
    "A loss of read access removes stale controls immediately.",
    {
        "read": false,
        "comment": true,
        "edit": true,
        "share": true
    },
    {
        "discuss": false,
        "edit": false,
        "share": false,
        "presence": false
    },
);

check(
    86,
    'pageControls',
    "An authorized owner sees discussion, edit, sharing and live presence controls.",
    {
        "read": true,
        "comment": true,
        "edit": true,
        "share": true
    },
    {
        "discuss": true,
        "edit": true,
        "share": true,
        "presence": true
    },
);

check(
    86,
    'acceptRevision',
    "A stale server revision cannot silently replace a locally edited draft.",
    {
        "draftDirty": true,
        "localRevision": 8,
        "remoteRevision": 7
    },
    false,
);

// #62 – Extend editor presence with live participants and cursors

check(
    62,
    'buildPresencePayload',
    'Opening Edit together from reading view reports editing mode with the active block and selection.',
    {
        routeView: 'read',
        dialog: 'live',
        sessionId: 'wm_2_sess',
        cursor: {
            blockId: 'blk-1',
            blockLabel: 'Block 1',
            selection: { start: 0, end: 13 },
        },
    },
    {
        session_id: 'wm_2_sess',
        mode: 'editing',
        block_id: 'blk-1',
        block_label: 'Block 1',
        selection: { start: 0, end: 13 },
    },
);

check(
    62,
    'buildPresencePayload',
    'Reading a page without Edit together keeps viewing mode and strips stale block cursors.',
    {
        routeView: 'read',
        dialog: 'presence',
        sessionId: 'wm_1_sess',
        cursor: {
            blockId: 'blk-2',
            blockLabel: 'Block 2',
            selection: { start: 2, end: 6 },
        },
    },
    {
        session_id: 'wm_1_sess',
        mode: 'viewing',
        block_id: '',
        block_label: '',
        selection: null,
    },
);

check(
    62,
    'buildPresencePayload',
    'Embedded editor view reports editing mode and normalizes reversed selection bounds.',
    {
        routeView: 'edit',
        dialog: null,
        sessionId: 'wm_2_edit',
        cursor: {
            blockId: 'blk-3',
            blockLabel: 'Block 3 · Paragraph',
            selection: { start: 14, end: 4 },
        },
    },
    {
        session_id: 'wm_2_edit',
        mode: 'editing',
        block_id: 'blk-3',
        block_label: 'Block 3 · Paragraph',
        selection: { start: 4, end: 14 },
    },
);

check(
    62,
    'activePresenceRoster',
    'Active presence roster retains viewing readers and editing cursors while expiring idle peers via controlled time.',
    {
        participants: [
            {
                sessionId: 'sess-admin',
                userId: 1,
                name: 'admin',
                mode: 'viewing',
                blockId: 'stale-blk',
                blockLabel: 'Block 9',
                selection: { start: 1, end: 3 },
                lastSeen: 1000,
            },
            {
                sessionId: 'sess-editor',
                userId: 2,
                name: 'editor',
                mode: 'editing',
                blockId: 'blk-2',
                blockLabel: 'Block 2',
                selection: { start: 5, end: 5 },
                lastSeen: 995,
            },
            {
                sessionId: 'sess-idle',
                userId: 3,
                name: 'stale-editor',
                mode: 'editing',
                blockId: 'blk-1',
                blockLabel: 'Block 1',
                selection: null,
                lastSeen: 960,
            },
        ],
        serverTime: 1000,
        receivedAtMs: 50000,
        nowMs: 55000,
        ttlSeconds: 30,
    },
    [
        {
            sessionId: 'sess-admin',
            userId: 1,
            name: 'admin',
            mode: 'viewing',
            blockId: '',
            blockLabel: '',
            selection: null,
            lastSeen: 1000,
        },
        {
            sessionId: 'sess-editor',
            userId: 2,
            name: 'editor',
            mode: 'editing',
            blockId: 'blk-2',
            blockLabel: 'Block 2',
            selection: { start: 5, end: 5 },
            lastSeen: 995,
        },
    ],
);

check(
    62,
    'activePresenceRoster',
    'Active presence roster expires stale cached peers when disconnected past the presence TTL.',
    {
        participants: [
            {
                sessionId: 'sess-editor',
                userId: 2,
                name: 'editor',
                mode: 'editing',
                blockId: 'blk-1',
                blockLabel: 'Block 1',
                selection: null,
                lastSeen: 1000,
            },
        ],
        serverTime: 1000,
        receivedAtMs: 50000,
        nowMs: 81000,
        ttlSeconds: 30,
    },
    [],
);

check(
    62,
    'activePresenceRoster',
    'A response delayed beyond the presence window cannot revive expired collaborators.',
    {
        participants: [{ sessionId: 'stale', mode: 'editing', lastSeen: 1000 }],
        serverTime: 1000,
        requestedAtMs: 50000,
        receivedAtMs: 85000,
        nowMs: 85001,
    },
    [],
);

check(
    62,
    'formatPresenceParticipant',
    'Formatting an active Edit together writer includes editing mode and block label.',
    {
        name: 'editor',
        mode: 'editing',
        blockLabel: 'Block 2',
    },
    'editor · editing · Block 2',
);

check(
    62,
    'formatPresenceParticipant',
    'Formatting a viewing reader never displays a stale block label.',
    {
        name: 'admin',
        mode: 'viewing',
        blockLabel: 'Block 1',
    },
    'admin · viewing',
);
