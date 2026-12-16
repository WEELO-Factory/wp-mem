function compareOperationOrder(a, b) {
    const aMs = typeof a.timestamp === 'string' ? Date.parse(a.timestamp) : Number.NaN;
    const bMs = typeof b.timestamp === 'string' ? Date.parse(b.timestamp) : Number.NaN;

    if (!Number.isNaN(aMs) && !Number.isNaN(bMs) && aMs !== bMs) {
        return aMs - bMs;
    }

    const aTs = String(a.timestamp ?? '');
    const bTs = String(b.timestamp ?? '');
    if (aTs !== bTs) {
        return aTs < bTs ? -1 : 1;
    }

    const aSession = String(a.sessionId ?? '');
    const bSession = String(b.sessionId ?? '');
    if (aSession !== bSession) {
        return aSession < bSession ? -1 : 1;
    }

    const aId = String(a.id ?? '');
    const bId = String(b.id ?? '');
    if (aId !== bId) {
        return aId < bId ? -1 : 1;
    }

    return 0;
}

function transformAtomAgainstCommitted(atom, committed) {
    if (atom.blockId !== committed.blockId) {
        return [atom];
    }

    if (committed.type === 'insert') {
        const pIdx = committed.index;
        const pLen = committed.text.length;
        if (pLen === 0) {
            return [atom];
        }

        if (atom.type === 'insert') {
            if (pIdx < atom.index || (pIdx === atom.index && compareOperationOrder(committed, atom) < 0)) {
                return [{ ...atom, index: atom.index + pLen }];
            }
            return [atom];
        }

        if (atom.type === 'delete') {
            if (atom.length <= 0) {
                return [];
            }
            if (pIdx <= atom.index) {
                return [{ ...atom, index: atom.index + pLen }];
            }
            if (pIdx >= atom.index + atom.length) {
                return [atom];
            }
            // Split around concurrent insertion; order right-to-left so indices stay valid when applied sequentially.
            const leftLength = pIdx - atom.index;
            const rightLength = atom.index + atom.length - pIdx;
            return [
                { ...atom, index: pIdx + pLen, length: rightLength },
                { ...atom, index: atom.index, length: leftLength },
            ];
        }
    }

    if (committed.type === 'delete') {
        const pIdx = committed.index;
        const pLen = committed.length;
        const pEnd = pIdx + pLen;
        if (pLen <= 0) {
            return [atom];
        }

        if (atom.type === 'insert') {
            if (atom.index <= pIdx) {
                return [atom];
            }
            if (atom.index >= pEnd) {
                return [{ ...atom, index: atom.index - pLen }];
            }
            return [{ ...atom, index: pIdx }];
        }

        if (atom.type === 'delete') {
            const oIdx = atom.index;
            const oEnd = oIdx + atom.length;
            if (oEnd <= pIdx) {
                return [atom];
            }
            if (oIdx >= pEnd) {
                return [{ ...atom, index: oIdx - pLen }];
            }

            const overlap = Math.min(oEnd, pEnd) - Math.max(oIdx, pIdx);
            const remaining = atom.length - overlap;
            if (remaining <= 0) {
                return [];
            }
            const nextIndex = oIdx < pIdx ? oIdx : pIdx;
            return [{ ...atom, index: nextIndex, length: remaining }];
        }
    }

    return [atom];
}

function toAtomicOperations(operation) {
    if (!operation || typeof operation !== 'object') {
        throw new TypeError('Each collaborative operation must be an object.');
    }

    const { id, sessionId, timestamp, blockId, type, index } = operation;

    if (typeof blockId !== 'string' || blockId === '') {
        throw new TypeError('Collaborative operation requires a non-empty blockId.');
    }
    if (!Number.isInteger(index) || index < 0) {
        throw new RangeError(`Collaborative operation "${id ?? ''}" has an invalid index: ${index}`);
    }

    if (type === 'insert') {
        if (typeof operation.text !== 'string') {
            throw new TypeError(`Insert operation "${id ?? ''}" requires string text.`);
        }
        return [{ id, sessionId, timestamp, blockId, type: 'insert', index, text: operation.text }];
    }

    if (type === 'delete') {
        if (!Number.isInteger(operation.length) || operation.length < 0) {
            throw new RangeError(`Delete operation "${id ?? ''}" requires a non-negative integer length.`);
        }
        return [{ id, sessionId, timestamp, blockId, type: 'delete', index, length: operation.length }];
    }

    if (type === 'replace') {
        if (!Number.isInteger(operation.length) || operation.length < 0) {
            throw new RangeError(`Replace operation "${id ?? ''}" requires a non-negative integer length.`);
        }
        if (typeof operation.text !== 'string') {
            throw new TypeError(`Replace operation "${id ?? ''}" requires string text.`);
        }
        const atoms = [];
        if (operation.length > 0) {
            atoms.push({ id, sessionId, timestamp, blockId, type: 'delete', index, length: operation.length });
        }
        if (operation.text.length > 0) {
            atoms.push({ id, sessionId, timestamp, blockId, type: 'insert', index, text: operation.text });
        }
        return atoms;
    }

    throw new TypeError(`Unsupported collaborative operation type: ${String(type)}`);
}

/**
 * Transform an incoming collaborative operation against a sequence of already-committed atomic operations.
 */
export function transformCollaborativeOperation(operation, committedAtoms) {
    let atoms = toAtomicOperations(operation);
    const history = Array.isArray(committedAtoms) ? committedAtoms : [];

    for (const committed of history) {
        const nextAtoms = [];
        for (const atom of atoms) {
            nextAtoms.push(...transformAtomAgainstCommitted(atom, committed));
        }
        atoms = nextAtoms;
    }

    return atoms;
}

function applyAtomToBlock(block, atom) {
    if (atom.type === 'insert') {
        if (atom.index < 0 || atom.index > block.text.length) {
            throw new RangeError(
                `Insert index ${atom.index} out of bounds for block "${block.id}" (length ${block.text.length}).`,
            );
        }
        block.text = block.text.slice(0, atom.index) + atom.text + block.text.slice(atom.index);
        return;
    }

    if (atom.type === 'delete') {
        if (atom.index < 0 || atom.index + atom.length > block.text.length) {
            throw new RangeError(
                `Delete range [${atom.index}, ${atom.index + atom.length}) out of bounds for block "${block.id}" (length ${block.text.length}).`,
            );
        }
        block.text = block.text.slice(0, atom.index) + block.text.slice(atom.index + atom.length);
    }
}

/**
 * Merge concurrent and replayed offline block-text operations using Operational Transformation.
 */
export function mergeCollaborativeEdits(input) {
    if (!input || typeof input !== 'object') {
        throw new TypeError('mergeCollaborativeEdits requires an input object.');
    }

    const { baseRevision, blocks, operations, acknowledgedOperationIds = [] } = input;

    if (!Number.isInteger(baseRevision) || baseRevision < 0) {
        throw new RangeError('baseRevision must be a non-negative integer.');
    }
    if (!Array.isArray(blocks)) {
        throw new TypeError('blocks must be an array.');
    }
    if (!Array.isArray(operations)) {
        throw new TypeError('operations must be an array.');
    }

    const nextBlocks = blocks.map((block) => {
        if (!block || typeof block.id !== 'string' || typeof block.text !== 'string') {
            throw new TypeError('Each block must have string id and text fields.');
        }
        return { ...block };
    });

    const blockMap = new Map(nextBlocks.map((block) => [block.id, block]));
    const seenIds = new Set(Array.isArray(acknowledgedOperationIds) ? acknowledgedOperationIds : []);
    const committedHistory = [];
    const appliedOperationIds = [];
    let revision = baseRevision;

    for (const operation of operations) {
        if (!operation || typeof operation !== 'object') {
            throw new TypeError('Each operation must be an object.');
        }

        if (operation.id != null && seenIds.has(operation.id)) {
            continue;
        }

        const opBaseRevision = operation.baseRevision ?? baseRevision;
        if (!Number.isInteger(opBaseRevision) || opBaseRevision < baseRevision || opBaseRevision > revision) {
            throw new RangeError(
                `Operation "${operation.id ?? ''}" has baseRevision ${opBaseRevision} outside valid window [${baseRevision}, ${revision}].`,
            );
        }

        const targetBlock = blockMap.get(operation.blockId);
        if (!targetBlock) {
            throw new Error(`Unknown blockId "${operation.blockId}" in operation "${operation.id ?? ''}".`);
        }

        const missedAtoms = [];
        for (let i = opBaseRevision - baseRevision; i < committedHistory.length; i += 1) {
            missedAtoms.push(...committedHistory[i]);
        }

        const transformedAtoms = transformCollaborativeOperation(operation, missedAtoms);
        for (const atom of transformedAtoms) {
            applyAtomToBlock(targetBlock, atom);
        }

        committedHistory.push(transformedAtoms);
        revision += 1;

        if (operation.id != null) {
            seenIds.add(operation.id);
            appliedOperationIds.push(operation.id);
        }
    }

    return {
        revision,
        blocks: nextBlocks,
        appliedOperationIds,
    };
}
