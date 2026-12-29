import assert from 'node:assert/strict';
import { test } from 'node:test';

import { runLockModelCheck } from './formal/lock-model.mjs';

test('#600 bounded lock model preserves mutual exclusion, reclaim liveness, and reentrant depth', () => {
    const twoActors = runLockModelCheck({ actors: 2, maxClock: 4, ttl: 2, maxDepth: 2 });
    assert.equal(twoActors.ok, true, twoActors.violation ? `${twoActors.violation.invariant}: ${twoActors.violation.detail}` : '');
    assert.equal(twoActors.sawReentrant, true);
    assert.equal(twoActors.sawMalformedReclaim, true);
    assert.equal(twoActors.sawExpiryReclaim, true);
    assert.equal(twoActors.sawOlderHandle, true);
    assert.equal(twoActors.sawStaleRelease, true);
    assert.ok(twoActors.statesExplored > 20);

    const threeActors = runLockModelCheck({ actors: 3, maxClock: 3, ttl: 2, maxDepth: 2, maxStates: 50000 });
    assert.equal(
        threeActors.ok,
        true,
        threeActors.violation ? `${threeActors.violation.invariant}: ${threeActors.violation.detail}` : '',
    );
});
