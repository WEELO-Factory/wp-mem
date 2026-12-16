const RESTORE_ALLOWED_ROLES = new Set(['admin', 'editor', 'author']);

function formatActorRole(role) {
    if (typeof role !== 'string' || role.trim().length === 0) {
        return 'Actor';
    }
    const clean = role.trim();
    return clean[0].toUpperCase() + clean.slice(1).toLowerCase();
}

function canRestoreRevisions(actor) {
    return Boolean(
        actor &&
            typeof actor === 'object' &&
            typeof actor.role === 'string' &&
            RESTORE_ALLOWED_ROLES.has(actor.role.toLowerCase()),
    );
}

/**
 * Compute an ordered line-level diff using Longest Common Subsequence (LCS).
 * Emits removed lines before added lines within each changed hunk.
 */
function diffLines(fromLines, toLines) {
    const m = fromLines.length;
    const n = toLines.length;

    // dp[i][j] = length of LCS of fromLines[i..] and toLines[j..]
    const dp = Array.from({ length: m + 1 }, () => new Uint32Array(n + 1));

    for (let i = m - 1; i >= 0; i -= 1) {
        for (let j = n - 1; j >= 0; j -= 1) {
            if (fromLines[i] === toLines[j]) {
                dp[i][j] = dp[i + 1][j + 1] + 1;
            } else {
                dp[i][j] = dp[i + 1][j] >= dp[i][j + 1] ? dp[i + 1][j] : dp[i][j + 1];
            }
        }
    }

    const changes = [];
    let i = 0;
    let j = 0;

    while (i < m || j < n) {
        if (i < m && j < n && fromLines[i] === toLines[j]) {
            changes.push({ type: 'unchanged', line: fromLines[i] });
            i += 1;
            j += 1;
        } else if (i < m && (j === n || dp[i + 1][j] >= dp[i][j + 1])) {
            changes.push({ type: 'removed', line: fromLines[i] });
            i += 1;
        } else {
            changes.push({ type: 'added', line: toLines[j] });
            j += 1;
        }
    }

    return changes;
}

function generateNextRevisionId(revisions, pageId) {
    const existingIds = new Set(revisions.map((rev) => rev?.id).filter(Boolean));
    let maxNumber = 0;

    for (const rev of revisions) {
        if (!rev || rev.pageId !== pageId || typeof rev.id !== 'string') {
            continue;
        }
        const match = /^rev-(\d+)$/.exec(rev.id);
        if (match) {
            const num = Number(match[1]);
            if (num > maxNumber) {
                maxNumber = num;
            }
        }
    }

    let nextNum = maxNumber + 1;
    while (existingIds.has(`rev-${nextNum}`)) {
        nextNum += 1;
    }
    return `rev-${nextNum}`;
}

/**
 * Compare two saved revisions of the same page, returning author metadata,
 * title change status, and ordered unchanged/removed/added line changes.
 */
export function comparePageRevisions(input) {
    const fail = (error) => ({
        from: null,
        to: null,
        titleChanged: false,
        changes: [],
        error,
    });

    if (!input || !Array.isArray(input.revisions)) {
        return fail('Revisions list is missing or invalid');
    }

    const fromRev = input.revisions.find((rev) => rev && rev.id === input.fromRevisionId);
    if (!fromRev) {
        return fail(`Revision ${input.fromRevisionId} not found`);
    }

    const toRev = input.revisions.find((rev) => rev && rev.id === input.toRevisionId);
    if (!toRev) {
        return fail(`Revision ${input.toRevisionId} not found`);
    }

    if (fromRev.pageId !== toRev.pageId) {
        return fail(`Revisions ${fromRev.id} and ${toRev.id} belong to different pages`);
    }

    const fromLines = Array.isArray(fromRev.lines) ? fromRev.lines : [];
    const toLines = Array.isArray(toRev.lines) ? toRev.lines : [];

    return {
        from: {
            id: fromRev.id,
            author: fromRev.author,
            savedAt: fromRev.savedAt,
        },
        to: {
            id: toRev.id,
            author: toRev.author,
            savedAt: toRev.savedAt,
        },
        titleChanged: fromRev.title !== toRev.title,
        changes: diffLines(fromLines, toLines),
        error: null,
    };
}

/**
 * Restore an earlier revision of a page as a new revision entry while preserving
 * all existing revisions so later edits remain recoverable.
 */
export function restorePageRevision(input) {
    const page = input?.page && typeof input.page === 'object' ? structuredClone(input.page) : null;
    const revisions = Array.isArray(input?.revisions) ? structuredClone(input.revisions) : [];

    const fail = (error) => ({
        page,
        revisions,
        error,
    });

    if (!page) {
        return fail('Page is missing or invalid');
    }

    const actor = input?.actor ?? null;
    if (!canRestoreRevisions(actor)) {
        return fail(`${formatActorRole(actor?.role)} is not allowed to restore page revisions`);
    }

    const targetRevision = revisions.find((rev) => rev && rev.id === input?.targetRevisionId);
    if (!targetRevision) {
        return fail(`Revision ${input?.targetRevisionId} not found`);
    }

    if (targetRevision.pageId !== page.id) {
        return fail(`Revision ${targetRevision.id} does not belong to page ${page.id}`);
    }

    const now = input?.now;
    if (typeof now !== 'string' || !Number.isFinite(Date.parse(now))) {
        return fail('Invalid timestamp for revision restore');
    }

    const nextRevisionId = generateNextRevisionId(revisions, page.id);
    const restoredLines = Array.isArray(targetRevision.lines) ? [...targetRevision.lines] : [];

    const restoredRevision = {
        id: nextRevisionId,
        pageId: page.id,
        author: actor.name ?? actor.id ?? 'Unknown',
        savedAt: now,
        title: targetRevision.title,
        lines: restoredLines,
        restoredFromId: targetRevision.id,
    };

    const updatedPage = {
        ...page,
        title: targetRevision.title,
        lines: [...restoredLines],
        currentRevisionId: nextRevisionId,
    };

    revisions.push(restoredRevision);

    return {
        page: updatedPage,
        revisions,
        error: null,
    };
}
