function resolveNextBlockId(blocks, providedId) {
    if (providedId !== undefined && providedId !== null && providedId !== '') {
        return providedId;
    }
    const existingIds = new Set(blocks.map((block) => block.id));
    let counter = blocks.length + 1;
    while (existingIds.has(`b${counter}`)) {
        counter += 1;
    }
    return `b${counter}`;
}

/**
 * Execute individual block menu actions (duplicate, copy, paste, move, delete)
 * immutably without altering unrelated blocks or clipboard state unexpectedly.
 */
export function runBlockAction({ blocks = [], clipboard = null, nextBlockId, action } = /** @type {any} */ ({})) {
    const nextBlocks = structuredClone(blocks);
    let nextClipboard = clipboard === null || clipboard === undefined ? null : structuredClone(clipboard);

    if (!action || typeof action.type !== 'string') {
        return {
            blocks: nextBlocks,
            clipboard: nextClipboard,
        };
    }

    switch (action.type) {
        case 'duplicate': {
            const index = nextBlocks.findIndex((block) => block.id === action.blockId);
            if (index !== -1) {
                const { id: _originalId, ...rest } = structuredClone(nextBlocks[index]);
                const duplicate = {
                    id: resolveNextBlockId(nextBlocks, nextBlockId),
                    ...rest,
                };
                nextBlocks.splice(index + 1, 0, duplicate);
            }
            break;
        }
        case 'copy': {
            const source = nextBlocks.find((block) => block.id === action.blockId);
            if (source) {
                const { id: _originalId, ...payload } = structuredClone(source);
                nextClipboard = payload;
            }
            break;
        }
        case 'paste': {
            if (nextClipboard) {
                const pasted = {
                    id: resolveNextBlockId(nextBlocks, nextBlockId),
                    ...structuredClone(nextClipboard),
                };
                if (action.afterBlockId !== undefined && action.afterBlockId !== null) {
                    const anchorIndex = nextBlocks.findIndex(
                        (block) => block.id === action.afterBlockId,
                    );
                    if (anchorIndex !== -1) {
                        nextBlocks.splice(anchorIndex + 1, 0, pasted);
                    } else {
                        nextBlocks.push(pasted);
                    }
                } else if (action.beforeBlockId !== undefined && action.beforeBlockId !== null) {
                    const anchorIndex = nextBlocks.findIndex(
                        (block) => block.id === action.beforeBlockId,
                    );
                    if (anchorIndex !== -1) {
                        nextBlocks.splice(anchorIndex, 0, pasted);
                    } else {
                        nextBlocks.unshift(pasted);
                    }
                } else {
                    nextBlocks.push(pasted);
                }
            }
            break;
        }
        case 'move': {
            const index = nextBlocks.findIndex((block) => block.id === action.blockId);
            if (index !== -1) {
                if (action.direction === 'up' && index > 0) {
                    const [moved] = nextBlocks.splice(index, 1);
                    nextBlocks.splice(index - 1, 0, moved);
                } else if (action.direction === 'down' && index < nextBlocks.length - 1) {
                    const [moved] = nextBlocks.splice(index, 1);
                    nextBlocks.splice(index + 1, 0, moved);
                }
            }
            break;
        }
        case 'delete': {
            const index = nextBlocks.findIndex((block) => block.id === action.blockId);
            if (index !== -1) {
                nextBlocks.splice(index, 1);
            }
            break;
        }
        default:
            break;
    }

    return {
        blocks: nextBlocks,
        clipboard: nextClipboard,
    };
}
