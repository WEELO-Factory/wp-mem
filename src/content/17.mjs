const EDITOR_REGIONS = ['top-bar', 'canvas', 'sidebar'];

const FORMAT_COMMAND_TO_MARK = {
    'Ctrl+B': 'bold',
    'Meta+B': 'bold',
    'Ctrl+I': 'italic',
    'Meta+I': 'italic',
    'Ctrl+U': 'underline',
    'Meta+U': 'underline',
};

function nextBlockId(blocks) {
    const maxNumericId = blocks.reduce(
        (max, block) => (typeof block.id === 'number' && block.id > max ? block.id : max),
        0,
    );
    return maxNumericId + 1;
}

function createSnapshot(current) {
    return {
        region: current.region,
        activeBlockIndex: current.activeBlockIndex,
        blocks: structuredClone(current.blocks),
        selection: structuredClone(current.selection),
    };
}

function splitMarksAt(marks, offset) {
    const before = [];
    const after = [];
    for (const mark of marks ?? []) {
        if (mark.end <= offset) {
            before.push({ ...mark });
        } else if (mark.start >= offset) {
            after.push({ ...mark, start: mark.start - offset, end: mark.end - offset });
        } else {
            before.push({ ...mark, end: offset });
            after.push({ ...mark, start: 0, end: mark.end - offset });
        }
    }
    return { before, after };
}

function toggleMark(marks, type, start, end) {
    const existingIndex = marks.findIndex(
        (mark) => mark.type === type && mark.start === start && mark.end === end,
    );
    if (existingIndex !== -1) {
        return [...marks.slice(0, existingIndex), ...marks.slice(existingIndex + 1)];
    }
    return [...marks, { type, start, end }];
}

export function runKeyboardCommands({ state, commands = [] } = {}) {
    const current = {
        region: state.region,
        activeBlockIndex: state.activeBlockIndex ?? 0,
        blocks: structuredClone(state.blocks ?? []),
        selection: structuredClone(state.selection ?? null),
        openMenu: structuredClone(state.openMenu ?? null),
        focusVisible: Boolean(state.focusVisible),
        dirty: Boolean(state.dirty),
    };

    let caret = null;
    const undoStack = [];
    const redoStack = [];
    let savedSnapshotJson = JSON.stringify(current.blocks);

    function syncDirty() {
        current.dirty = JSON.stringify(current.blocks) !== savedSnapshotJson;
    }

    function pushUndo() {
        undoStack.push(createSnapshot(current));
        redoStack.length = 0;
    }

    for (const command of commands) {
        current.focusVisible = true;

        if (command === 'Escape') {
            if (current.openMenu) {
                const returnFocus = current.openMenu.returnFocus;
                if (returnFocus?.region) {
                    current.region = returnFocus.region;
                }
                if (typeof returnFocus?.blockIndex === 'number') {
                    current.activeBlockIndex = Math.max(
                        0,
                        Math.min(returnFocus.blockIndex, Math.max(0, current.blocks.length - 1)),
                    );
                }
                current.openMenu = null;
            } else if (current.selection !== null) {
                current.selection = null;
            }
            continue;
        }

        if (command === 'Shift+Alt+N' || command === 'Shift+Alt+P') {
            const direction = command === 'Shift+Alt+N' ? 1 : -1;
            const regionIndex = EDITOR_REGIONS.indexOf(current.region);
            const nextIndex =
                regionIndex === -1
                    ? 0
                    : (regionIndex + direction + EDITOR_REGIONS.length) % EDITOR_REGIONS.length;
            current.region = EDITOR_REGIONS[nextIndex];
            continue;
        }

        if (command === 'Ctrl+S' || command === 'Meta+S') {
            savedSnapshotJson = JSON.stringify(current.blocks);
            current.dirty = false;
            continue;
        }

        if (command === 'Ctrl+Z' || command === 'Meta+Z') {
            const previous = undoStack.pop();
            if (previous) {
                redoStack.push(createSnapshot(current));
                current.region = previous.region;
                current.activeBlockIndex = previous.activeBlockIndex;
                current.blocks = previous.blocks;
                current.selection = previous.selection;
                caret = null;
                syncDirty();
            }
            continue;
        }

        if (command === 'Ctrl+Shift+Z' || command === 'Meta+Shift+Z' || command === 'Ctrl+Y') {
            const next = redoStack.pop();
            if (next) {
                undoStack.push(createSnapshot(current));
                current.region = next.region;
                current.activeBlockIndex = next.activeBlockIndex;
                current.blocks = next.blocks;
                current.selection = next.selection;
                caret = null;
                syncDirty();
            }
            continue;
        }

        if (current.region !== 'canvas' || current.blocks.length === 0) {
            continue;
        }

        const activeBlock = current.blocks[current.activeBlockIndex];
        if (!activeBlock) {
            continue;
        }

        if (command === 'Ctrl+A' || command === 'Meta+A') {
            const textLength = String(activeBlock.text ?? '').length;
            current.selection = { start: 0, end: textLength };
            caret = textLength;
            continue;
        }

        if (Object.prototype.hasOwnProperty.call(FORMAT_COMMAND_TO_MARK, command)) {
            const markType = FORMAT_COMMAND_TO_MARK[command];
            const selection = current.selection;
            if (selection && selection.end > selection.start) {
                pushUndo();
                const marks = Array.isArray(activeBlock.marks) ? activeBlock.marks : [];
                activeBlock.marks = toggleMark(marks, markType, selection.start, selection.end);
                syncDirty();
            }
            continue;
        }

        if (command === 'ArrowDown') {
            current.activeBlockIndex = Math.min(current.blocks.length - 1, current.activeBlockIndex + 1);
            current.selection = null;
            caret = null;
            continue;
        }

        if (command === 'ArrowUp') {
            current.activeBlockIndex = Math.max(0, current.activeBlockIndex - 1);
            current.selection = null;
            caret = null;
            continue;
        }

        if (command === 'Home') {
            caret = 0;
            current.selection = null;
            continue;
        }

        if (command === 'End') {
            caret = String(activeBlock.text ?? '').length;
            current.selection = null;
            continue;
        }

        if (command === 'Enter') {
            pushUndo();
            const text = String(activeBlock.text ?? '');
            const splitOffset = caret === null ? text.length : Math.max(0, Math.min(caret, text.length));
            const { before, after } = splitMarksAt(activeBlock.marks, splitOffset);

            activeBlock.text = text.slice(0, splitOffset);
            activeBlock.marks = before;

            const insertedBlock = {
                id: nextBlockId(current.blocks),
                type: 'paragraph',
                text: text.slice(splitOffset),
                marks: after,
            };

            current.blocks.splice(current.activeBlockIndex + 1, 0, insertedBlock);
            current.activeBlockIndex += 1;
            current.selection = null;
            caret = 0;
            syncDirty();
        }
    }

    return current;
}
