import { canEditDatabase, canViewRecord } from './40.mjs';

const UNASSIGNED_LANE = 'Unassigned';

function isPlainObject(value) {
    return typeof value === 'object' && value !== null && !Array.isArray(value);
}

/**
 * Groups records into ordered status lanes, preserving empty lanes and placing
 * records with no status (or an unknown status) into an Unassigned lane when present.
 * Every record appears at most once across all lanes.
 */
export function projectKanbanBoard({
    statusField = 'status',
    laneOrder = [],
    records = [],
    viewerId,
} = /** @type {any} */ ({})) {
    const orderedStatuses = [];
    const seenStatuses = new Set();
    for (const status of Array.isArray(laneOrder) ? laneOrder : []) {
        if (typeof status === 'string' && !seenStatuses.has(status)) {
            seenStatuses.add(status);
            orderedStatuses.push(status);
        }
    }

    const cardsByLane = new Map(orderedStatuses.map((status) => [status, []]));
    const unassignedCards = [];
    const seenRecordIds = new Set();

    for (const record of Array.isArray(records) ? records : []) {
        if (!isPlainObject(record) || seenRecordIds.has(record.id)) {
            continue;
        }
        if (!canViewRecord(record, viewerId)) {
            continue;
        }
        seenRecordIds.add(record.id);

        const rawStatus = isPlainObject(record.fields) ? record.fields[statusField] : undefined;
        const clonedCard = structuredClone(record);

        if (typeof rawStatus === 'string' && cardsByLane.has(rawStatus)) {
            cardsByLane.get(rawStatus).push(clonedCard);
        } else {
            unassignedCards.push(clonedCard);
        }
    }

    const lanes = orderedStatuses.map((status) => ({
        status,
        cards: cardsByLane.get(status),
    }));

    if (unassignedCards.length > 0) {
        const existingUnassigned = lanes.find((lane) => lane.status === UNASSIGNED_LANE);
        if (existingUnassigned) {
            existingUnassigned.cards.push(...unassignedCards);
        } else {
            lanes.push({
                status: UNASSIGNED_LANE,
                cards: unassignedCards,
            });
        }
    }

    return {
        statusField,
        lanes,
    };
}

/**
 * Moves a Kanban card to a target status lane, updating the underlying record and
 * re-projecting all lanes. Rejects unknown target lanes or unauthorized moves cleanly.
 */
export function moveKanbanCard({
    statusField = 'status',
    laneOrder = [],
    records = [],
    recordId,
    targetStatus,
    permissions,
    viewerId,
} = /** @type {any} */ ({})) {
    const clonedRecords = Array.isArray(records) ? structuredClone(records) : [];
    const validLanes = new Set(Array.isArray(laneOrder) ? laneOrder : []);

    if (
        permissions !== undefined &&
        !canEditDatabase({ permissions }, viewerId)
    ) {
        return {
            ok: false,
            code: 'ACCESS_DENIED',
            records: clonedRecords,
            lanes: projectKanbanBoard({ statusField, laneOrder, records: clonedRecords, viewerId }).lanes,
        };
    }

    if (typeof targetStatus !== 'string' || !validLanes.has(targetStatus)) {
        return {
            ok: false,
            code: 'INVALID_STATUS',
            records: clonedRecords,
            lanes: projectKanbanBoard({ statusField, laneOrder, records: clonedRecords, viewerId }).lanes,
        };
    }

    const index = clonedRecords.findIndex((record) => record && record.id === recordId);
    if (index === -1) {
        return {
            ok: false,
            code: 'RECORD_NOT_FOUND',
            records: clonedRecords,
            lanes: projectKanbanBoard({ statusField, laneOrder, records: clonedRecords, viewerId }).lanes,
        };
    }

    if (!canViewRecord(clonedRecords[index], viewerId)) {
        return {
            ok: false,
            code: 'ACCESS_DENIED',
            records: clonedRecords,
            lanes: projectKanbanBoard({ statusField, laneOrder, records: clonedRecords, viewerId }).lanes,
        };
    }

    const targetRecord = clonedRecords[index];
    clonedRecords[index] = {
        ...targetRecord,
        fields: {
            ...(isPlainObject(targetRecord.fields) ? targetRecord.fields : {}),
            [statusField]: targetStatus,
        },
    };

    return {
        ok: true,
        records: clonedRecords,
        lanes: projectKanbanBoard({ statusField, laneOrder, records: clonedRecords, viewerId }).lanes,
    };
}
