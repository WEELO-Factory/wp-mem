import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import {
    checkBudgetLedgerModel,
    checkCoupledBlueFinchModel,
    checkIssueFilingModel,
    checkLeaseSchedulerModel,
    verifyFloatRoundTripBounds,
} from './formal/blue-finch.mts';

const budgetSource = readFileSync(new URL('../scripts/blue-finch/budget.ts', import.meta.url), 'utf8');
const runtimeSource = readFileSync(new URL('../scripts/blue-finch/runtime.ts', import.meta.url), 'utf8');
const formalSource = readFileSync(new URL('./formal/blue-finch.mts', import.meta.url), 'utf8');

function unique(values) {
    return [...new Set(values)];
}

function parseBudgetContract(source) {
    const limit = source.match(/const limit = ([0-9_]+);/);
    const days = source.match(/days: ([0-9 |]+) = 1/);
    const duration = source.match(/days \* ([0-9]+)/);
    const weekWindow = source.match(/window\?\.id === ([0-9]+) \? limit \* ([0-9]+) : limit/);
    const firstWindow = source.match(/previous\?\.id !== ([0-9]+)/);
    assert.ok(limit, 'budget.ts must declare the daily microdollar cap');
    assert.ok(days, 'budget.ts must declare the allowed pilot durations');
    assert.ok(duration, 'budget.ts must convert pilot days into a millisecond window');
    assert.ok(weekWindow, 'budget.ts must keep the week-window ceiling');
    assert.ok(firstWindow, 'budget.ts must keep the first pilot window id');
    return {
        dailyCap: Number(limit[1].replaceAll('_', '')),
        durations: days[1].split('|').map((value) => Number(value.trim())),
        dayMs: Number(duration[1]),
        weekWindowId: Number(weekWindow[1]),
        weekMultiplier: Number(weekWindow[2]),
        firstWindowId: Number(firstWindow[1]),
    };
}

function parseRuntimeStages(source) {
    const stages = [...source.matchAll(/stage\s*=\s*'([a-z-]+)'/g)].map((match) => match[1]);
    for (const match of source.matchAll(/stage IN \(([^)]+)\)/g)) {
        stages.push(...[...match[1].matchAll(/'([a-z-]+)'/g)].map((item) => item[1]));
    }
    if (source.includes("VALUES(?,?,?,'ready')")) stages.push('ready');
    if (source.includes("? 'created' : 'closed'")) stages.push('created', 'closed');
    return unique(stages).sort();
}

function parseFormalContract(source) {
    const windowIds = source.match(/id: ([0-9 |]+);/);
    const dailyCap = source.match(/dailyCap \?\? ([0-9_]+)/);
    const weekMultiplier = source.match(/weekMultiplier \?\? ([0-9]+)/);
    const coupledDaily = source.match(/const DAILY_CAP = ([0-9_]+);/);
    const coupledPilot = source.match(/const PILOT_CAP = ([0-9_]+);/);
    const jobStage = source.match(/export type JobStage =([\s\S]*?);/);
    const coupledStages = source.match(/jobStage: ([^;]+);/);
    assert.ok(windowIds, 'formal model must declare pilot window ids');
    assert.ok(dailyCap, 'formal model must default to the production daily cap');
    assert.ok(weekMultiplier, 'formal model must default to the production week multiplier');
    assert.ok(coupledDaily, 'coupled model must keep the daily cap');
    assert.ok(coupledPilot, 'coupled model must keep the pilot cap');
    assert.ok(jobStage, 'formal model must declare issue-filing stages');
    assert.ok(coupledStages, 'coupled model must declare issue-filing stages');
    return {
        windowIds: windowIds[1].split('|').map((value) => Number(value.trim())),
        dailyCap: Number(dailyCap[1].replaceAll('_', '')),
        weekMultiplier: Number(weekMultiplier[1]),
        coupledDailyCap: Number(coupledDaily[1].replaceAll('_', '')),
        coupledPilotCap: Number(coupledPilot[1].replaceAll('_', '')),
        jobStages: unique([...jobStage[1].matchAll(/'([a-z-]+)'/g)].map((match) => match[1])).sort(),
        coupledStages: unique([...coupledStages[1].matchAll(/'([a-z-]+)'/g)].map((match) => match[1])).sort(),
    };
}

export function blueFinchFormalCouplingErrors({
    budget = budgetSource,
    runtime = runtimeSource,
    formal = formalSource,
} = {}) {
    const production = parseBudgetContract(budget);
    const modeled = parseFormalContract(formal);
    const runtimeStages = parseRuntimeStages(runtime);
    const errors = [];
    if (production.dailyCap !== modeled.dailyCap || production.dailyCap !== modeled.coupledDailyCap) {
        errors.push('daily cap drifted between budget.ts and the formal model');
    }
    if (production.dailyCap !== modeled.coupledPilotCap) {
        errors.push('pilot cap drifted between budget.ts and the coupled formal model');
    }
    if (production.weekMultiplier !== modeled.weekMultiplier) {
        errors.push('week multiplier drifted between budget.ts and the formal model');
    }
    if (production.dayMs !== 86_400_000) {
        errors.push('pilot window duration drifted from one calendar day in milliseconds');
    }
    const expectedWindowIds = [production.firstWindowId, production.weekWindowId];
    if (production.durations.length !== expectedWindowIds.length) {
        errors.push('pilot stage count drifted between budget.ts durations and window ids');
    }
    if (JSON.stringify(modeled.windowIds) !== JSON.stringify(expectedWindowIds)) {
        errors.push('formal pilot window ids drifted from budget.ts');
    }
    for (const stage of runtimeStages) {
        if (!modeled.jobStages.includes(stage)) {
            errors.push(`runtime stage '${stage}' is missing from the formal JobStage model`);
        }
    }
    for (const stage of modeled.coupledStages) {
        if (stage !== 'none' && !modeled.jobStages.includes(stage)) {
            errors.push(`coupled stage '${stage}' is missing from the formal JobStage model`);
        }
    }
    return errors;
}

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

test('#605 Blue Finch formal model stays coupled to budget windows, caps, and filing stages', () => {
    assert.deepEqual(blueFinchFormalCouplingErrors(), []);
    const driftedBudget = budgetSource.replace('days: 1 | 7 = 1', 'days: 1 | 7 | 9 = 1');
    assert.deepEqual(blueFinchFormalCouplingErrors({ budget: driftedBudget }), [
        'pilot stage count drifted between budget.ts durations and window ids',
    ]);
    const driftedFormal = formalSource.replace('id: 1 | 2;', 'id: 1 | 2 | 3;');
    assert.deepEqual(blueFinchFormalCouplingErrors({ formal: driftedFormal }), [
        'formal pilot window ids drifted from budget.ts',
    ]);
    const driftedRuntime = runtimeSource.replace("stage='backlog'", "stage='archived'");
    assert.ok(
        blueFinchFormalCouplingErrors({ runtime: driftedRuntime }).includes(
            "runtime stage 'archived' is missing from the formal JobStage model",
        ),
    );
});

test('#473 Blue Finch coupled protocol exhaustive BFS verifies all three core safety invariants jointly', () => {
    const coupled = checkCoupledBlueFinchModel();
    assert.equal(coupled.ok, true, coupled.counterexample?.reason);
    assert.ok(coupled.statesExplored > 50_000);
    for (const [name, reached] of Object.entries(coupled.witnessesReached)) {
        assert.equal(reached, true, `Expected coupled witness '${name}' to be reachable`);
    }
});
