function generateDuplicateId(block, existingIds, nextNumericId) {
    if (typeof block.id === 'number') {
        let candidate = nextNumericId.value;
        while (existingIds.has(candidate)) {
            candidate += 1;
        }
        nextNumericId.value = candidate + 1;
        existingIds.add(candidate);
        return candidate;
    }

    let suffix = 1;
    let candidate = `${block.id}-copy`;
    while (existingIds.has(candidate)) {
        suffix += 1;
        candidate = `${block.id}-copy-${suffix}`;
    }
    existingIds.add(candidate);
    return candidate;
}

export function editBlockSelection({ blocks = [], selection, action, afterId } = /** @type {any} */ ({})) {
    const cloned = structuredClone(blocks);
    if (!selection || selection.startId === undefined || selection.endId === undefined) {
        return cloned;
    }

    const startIndex = cloned.findIndex((block) => block.id === selection.startId);
    const endIndex = cloned.findIndex((block) => block.id === selection.endId);
    if (startIndex === -1 || endIndex === -1) {
        return cloned;
    }

    const from = Math.min(startIndex, endIndex);
    const to = Math.max(startIndex, endIndex);
    const selected = cloned.slice(from, to + 1);
    const remaining = [...cloned.slice(0, from), ...cloned.slice(to + 1)];

    if (action === 'delete') {
        return remaining;
    }

    if (action === 'duplicate') {
        const existingIds = new Set(cloned.map((block) => block.id));
        const maxNumericId = cloned.reduce(
            (max, block) => (typeof block.id === 'number' && block.id > max ? block.id : max),
            0,
        );
        const nextNumericId = { value: maxNumericId + 1 };

        const copies = selected.map((block) => {
            const copy = structuredClone(block);
            copy.id = generateDuplicateId(block, existingIds, nextNumericId);
            return copy;
        });

        return [...cloned.slice(0, to + 1), ...copies, ...cloned.slice(to + 1)];
    }

    if (action === 'move') {
        if (afterId === null) {
            return [...selected, ...remaining];
        }

        const selectedIds = new Set(selected.map((block) => block.id));
        if (selectedIds.has(afterId)) {
            return cloned;
        }

        const targetIndex = remaining.findIndex((block) => block.id === afterId);
        if (targetIndex === -1) {
            return cloned;
        }

        return [
            ...remaining.slice(0, targetIndex + 1),
            ...selected,
            ...remaining.slice(targetIndex + 1),
        ];
    }

    return cloned;
}
