const EDITORIAL_ROLES = new Set(['editor', 'administrator', 'admin']);

function canAccessAnchoredNotes(viewerRole) {
    return typeof viewerRole === 'string' && EDITORIAL_ROLES.has(viewerRole.trim().toLowerCase());
}

function applyRangeEdit(range, edit) {
    if (range.orphaned || !edit || typeof edit !== 'object') {
        return range;
    }

    if (edit.type === 'insert') {
        if (!Number.isInteger(edit.index) || edit.index < 0 || typeof edit.text !== 'string') {
            return range;
        }
        const delta = edit.text.length;
        if (delta === 0) {
            return range;
        }
        if (edit.index <= range.start) {
            return { ...range, start: range.start + delta, end: range.end + delta };
        }
        if (edit.index < range.end) {
            return { ...range, end: range.end + delta, modifiedInside: true };
        }
        return range;
    }

    if (edit.type === 'delete') {
        if (!Number.isInteger(edit.index) || edit.index < 0 || !Number.isInteger(edit.length) || edit.length < 0) {
            return range;
        }
        if (edit.length === 0) {
            return range;
        }
        const delStart = edit.index;
        const delEnd = delStart + edit.length;

        let nextStart = range.start;
        let nextEnd = range.end;
        let modifiedInside = range.modifiedInside;

        if (delEnd <= range.start) {
            nextStart -= edit.length;
            nextEnd -= edit.length;
        } else if (delStart < range.end) {
            modifiedInside = true;
            if (delStart < range.start) {
                nextStart = delStart;
            }
            if (delEnd < range.end) {
                nextEnd -= edit.length;
            } else {
                nextEnd = delStart;
            }
        }

        if (nextStart >= nextEnd) {
            return { start: null, end: null, orphaned: true, modifiedInside: true };
        }

        return { start: nextStart, end: nextEnd, orphaned: false, modifiedInside };
    }

    if (edit.type === 'replace') {
        const afterDelete = applyRangeEdit(range, {
            type: 'delete',
            index: edit.index,
            length: edit.length,
        });
        return applyRangeEdit(afterDelete, {
            type: 'insert',
            index: edit.index,
            text: edit.text,
        });
    }

    return range;
}

/**
 * Resolve text-anchored editorial notes for a block after subsequent text edits.
 * Readers receive no editorial notes; deleted or mismatched anchors become orphaned.
 */
export function resolveAnchoredNotes(input) {
    if (!input || typeof input !== 'object') {
        return [];
    }

    const { viewerRole = 'reader', block, editsSinceAnchor = [], notes = [] } = input;

    if (!canAccessAnchoredNotes(viewerRole) || !block || typeof block.text !== 'string') {
        return [];
    }

    const edits = Array.isArray(editsSinceAnchor) ? editsSinceAnchor : [];
    const noteList = Array.isArray(notes) ? notes : [];
    const resolved = [];

    for (const note of noteList) {
        if (!note || note.blockId !== block.id) {
            continue;
        }

        const validInitialOffsets =
            Number.isInteger(note.start) &&
            Number.isInteger(note.end) &&
            note.start >= 0 &&
            note.end > note.start;

        let range = validInitialOffsets
            ? { start: note.start, end: note.end, orphaned: false, modifiedInside: false }
            : { start: null, end: null, orphaned: true, modifiedInside: false };

        for (const edit of edits) {
            if (edit && edit.blockId != null && edit.blockId !== block.id) {
                continue;
            }
            range = applyRangeEdit(range, edit);
            if (range.orphaned) {
                break;
            }
        }

        let isAnchored =
            !range.orphaned &&
            range.start >= 0 &&
            range.end <= block.text.length &&
            range.start < range.end;

        let selectedText = isAnchored ? block.text.slice(range.start, range.end) : null;

        if (isAnchored && typeof note.quote === 'string' && note.quote.length > 0 && selectedText !== note.quote) {
            if (!range.modifiedInside) {
                isAnchored = false;
                selectedText = null;
            }
        }

        resolved.push({
            id: note.id,
            blockId: note.blockId,
            status: isAnchored ? 'anchored' : 'orphaned',
            start: isAnchored ? range.start : null,
            end: isAnchored ? range.end : null,
            selectedText: isAnchored ? selectedText : null,
            authorId: note.authorId,
            body: note.body,
        });
    }

    return resolved;
}
