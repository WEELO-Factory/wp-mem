import assert from 'node:assert/strict';
import { test } from 'node:test';

import { runRecordAtomicityModelCheck } from './formal/record-atomicity-model.mjs';

test('#573 #574 #575 bounded record atomicity model verifies add and remove commit/rollback invariants', () => {
    const addResult = runRecordAtomicityModelCheck({ mode: 'add' });
    assert.equal(
        addResult.ok,
        true,
        addResult.violation
            ? `${addResult.violation.invariant}: ${addResult.violation.detail} (${addResult.trace.join(' -> ')})`
            : '',
    );
    assert.equal(addResult.sawConcurrentSourceRollback, true);
    assert.equal(addResult.sawConcurrentTargetRollback, true);
    assert.equal(addResult.sawBothConcurrentRollback, true);
    assert.equal(addResult.sawSameRevConflict, true);
    assert.equal(addResult.sawEarlyExitFailure, true);
    assert.ok(addResult.statesExplored > 50);

    const removeResult = runRecordAtomicityModelCheck({ mode: 'remove' });
    assert.equal(
        removeResult.ok,
        true,
        removeResult.violation
            ? `${removeResult.violation.invariant}: ${removeResult.violation.detail} (${removeResult.trace.join(' -> ')})`
            : '',
    );
    assert.equal(removeResult.sawConcurrentSourceRollback, true);
    assert.equal(removeResult.sawConcurrentTargetRollback, true);
    assert.equal(removeResult.sawBothConcurrentRollback, true);
});

test('#573 #574 #575 bounded record atomicity model catches pre-fix rollback ordering and ABA hazards', () => {
    const orderingBug = runRecordAtomicityModelCheck({
        mode: 'add',
        sourceRepairBeforeTargetRollback: true,
    });
    assert.equal(orderingBug.ok, false);
    assert.equal(orderingBug.violation?.invariant, 'QuiescentReciprocalSymmetry');

    const abaBug = runRecordAtomicityModelCheck({
        mode: 'add',
        backwardRevisionRollback: true,
    });
    assert.equal(abaBug.ok, false);
    assert.equal(abaBug.violation?.invariant, 'MonotonicRevisions');
});
