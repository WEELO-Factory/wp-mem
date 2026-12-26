import assert from 'node:assert/strict';
import test from 'node:test';
import {
    checkBudgetLedgerModel,
    checkCoupledBlueFinchModel,
    checkIssueFilingModel,
    checkLeaseSchedulerModel,
    verifyFloatRoundTripBounds,
} from './formal/blue-finch.mts';

test('#473 Blue Finch budget ledger exhaustive BFS verifies daily, pilot, and weekly caps and reservation durability', () => {
    const dailyAndPilot = checkBudgetLedgerModel({ modelName: 'BudgetLedger(daily-and-pilot)' });
    assert.equal(dailyAndPilot.ok, true, dailyAndPilot.counterexample?.reason);
    assert.ok(dailyAndPilot.statesExplored > 10_000);
    for (const [name, reached] of Object.entries(dailyAndPilot.witnessesReached)) {
        assert.equal(reached, true, `Expected witness '${name}' to be reachable`);
    }

    const weekly = checkBudgetLedgerModel({
        modelName: 'BudgetLedger(weekly-ceiling)',
        dailyCap: 5_000_000,
        weekMultiplier: 2,
        maxDays: 3,
        maxCosts: 3,
        amounts: [2_836_160, 5_000_000],
        includeOverage: false,
        startInWeekPilot: true,
    });
    assert.equal(weekly.ok, true, weekly.counterexample?.reason);
    for (const [name, reached] of Object.entries(weekly.witnessesReached)) {
        assert.equal(reached, true, `Expected weekly witness '${name}' to be reachable`);
    }

    const floats = verifyFloatRoundTripBounds();
    assert.equal(floats.ok, true, floats.failure ?? undefined);
    assert.equal(floats.checkedRemaining, 5_000_001);
});

test('#473 Blue Finch lease scheduler exhaustive BFS verifies 2-visit concurrency and uncertain write holds', () => {
    const fixed = checkLeaseSchedulerModel({ atomicBeforeWrite: true });
    assert.equal(fixed.ok, true, fixed.counterexample?.reason);
    assert.ok(fixed.statesExplored > 10_000);
    for (const [name, reached] of Object.entries(fixed.witnessesReached)) {
        assert.equal(reached, true, `Expected witness '${name}' to be reachable`);
    }

    // Confirm the checker catches the pre-fix non-atomic beforeWrite race.
    const preFix = checkLeaseSchedulerModel({ atomicBeforeWrite: false });
    assert.equal(preFix.ok, false);
    assert.equal(preFix.counterexample?.invariant, 'UncertainWriteAlwaysHeld');
});

test('#473 Blue Finch issue-filing exhaustive BFS verifies no double-filing and crash-resumable placement', () => {
    const single = checkIssueFilingModel({ mode: 'single', dedupeNormalizedJobs: true });
    assert.equal(single.ok, true, single.counterexample?.reason);
    for (const [name, reached] of Object.entries(single.witnessesReached)) {
        assert.equal(reached, true, `Expected witness '${name}' to be reachable`);
    }

    const multi = checkIssueFilingModel({ mode: 'multi', dedupeNormalizedJobs: true });
    assert.equal(multi.ok, true, multi.counterexample?.reason);
    assert.equal(multi.witnessesReached.reachesBacklogWithoutDoubleFiling, true);

    // Confirm the checker catches the pre-fix normalized-title double-filing bug.
    const preFix = checkIssueFilingModel({ mode: 'multi', dedupeNormalizedJobs: false });
    assert.equal(preFix.ok, false);
    assert.equal(preFix.counterexample?.invariant, 'NeverDoubleFileByNormalizedTitle');
});

test('#473 Blue Finch coupled protocol exhaustive BFS verifies all three core safety invariants jointly', () => {
    const coupled = checkCoupledBlueFinchModel();
    assert.equal(coupled.ok, true, coupled.counterexample?.reason);
    assert.ok(coupled.statesExplored > 50_000);
    for (const [name, reached] of Object.entries(coupled.witnessesReached)) {
        assert.equal(reached, true, `Expected coupled witness '${name}' to be reachable`);
    }
});
