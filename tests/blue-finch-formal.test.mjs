import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import { isDeepStrictEqual } from 'node:util';
import {
    checkBudgetLedgerModel,
    checkCoupledBlueFinchModel,
    checkIssueFilingModel,
    checkLeaseSchedulerModel,
    checkPilotCeiling,
    pilotDays,
    verifyFloatRoundTripBounds,
} from './formal/blue-finch.mts';

const budgetSource = readFileSync(new URL('../scripts/blue-finch/budget.ts', import.meta.url), 'utf8');
const companySource = readFileSync(new URL('../scripts/blue-finch/company.ts', import.meta.url), 'utf8');
const schedulerSource = readFileSync(new URL('../scripts/blue-finch/scheduler.ts', import.meta.url), 'utf8');
const runtimeSource = readFileSync(new URL('../scripts/blue-finch/runtime.ts', import.meta.url), 'utf8');
const formalSource = readFileSync(new URL('./formal/blue-finch.mts', import.meta.url), 'utf8');

function unique(values) {
    return [...new Set(values)];
}

function parseBudgetContract(budget, company) {
    const companyDays = company.match(/export const companyDays = (\d+);/);
    assert.ok(companyDays, 'company.ts must declare the campaign duration');
    const source = budget.replaceAll(/(?:typeof )?\bcompanyDays\b/g, companyDays[1]);
    const limit = source.match(/const limit = ([0-9_]+);/);
    const days = source.match(/type Duration = ([0-9 |]+);/);
    const duration = source.match(/days \* ([0-9]+)/);
    const expected = source.match(/const expected = ([^;]+);/);
    const ceiling = source.match(/const ceiling = limit \* \(([^;]+) : (\d+)\);/);
    assert.ok(limit, 'budget.ts must declare the daily microdollar cap');
    assert.ok(days, 'budget.ts must declare the allowed pilot durations');
    assert.ok(duration, 'budget.ts must convert pilot days into a millisecond window');
    assert.ok(expected, 'budget.ts must declare each required prior window');
    assert.ok(ceiling, 'budget.ts must keep the pilot ceilings');
    return {
        dailyCap: Number(limit[1].replaceAll('_', '')),
        durations: days[1].split('|').map((value) => Number(value.trim())),
        dayMs: Number(duration[1]),
        // SQLite assigns consecutive ids, beginning with 1.
        windows: [...expected[1].matchAll(/days === (\d+) \? (\d+)/g)]
            .map(([, days, previous]) => [Number(previous) + 1, Number(days)]),
        multipliers: {
            1: Number(ceiling[2]),
            ...Object.fromEntries([...ceiling[1].matchAll(/window\?\.id === (\d+) \? (\d+)/g)]
                .map(([, id, multiplier]) => [id, Number(multiplier)])),
        },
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
    const dailyCap = source.match(/dailyCap \?\? ([0-9_]+)/);
    const coupledDaily = source.match(/const DAILY_CAP = ([0-9_]+);/);
    const coupledPilot = source.match(/const PILOT_CAP = ([0-9_]+);/);
    const jobStage = source.match(/export type JobStage =([\s\S]*?);/);
    const coupledStages = source.match(/jobStage: ([^;]+);/);
    assert.ok(dailyCap, 'formal model must default to the production daily cap');
    assert.ok(coupledDaily, 'coupled model must keep the daily cap');
    assert.ok(coupledPilot, 'coupled model must keep the pilot cap');
    assert.ok(jobStage, 'formal model must declare issue-filing stages');
    assert.ok(coupledStages, 'coupled model must declare issue-filing stages');
    return {
        dailyCap: Number(dailyCap[1].replaceAll('_', '')),
        coupledDailyCap: Number(coupledDaily[1].replaceAll('_', '')),
        coupledPilotCap: Number(coupledPilot[1].replaceAll('_', '')),
        jobStages: unique([...jobStage[1].matchAll(/'([a-z-]+)'/g)].map((match) => match[1])).sort(),
        coupledStages: unique([...coupledStages[1].matchAll(/'([a-z-]+)'/g)].map((match) => match[1])).sort(),
    };
}

/**
 * @param {{ budget?: string, company?: string, scheduler?: string, windows?: Record<string, number>, runtime?: string, formal?: string }} [input]
 * @returns {string[]}
 */
export function blueFinchFormalCouplingErrors({
    budget = budgetSource,
    company = companySource,
    scheduler = schedulerSource,
    windows = pilotDays,
    runtime = runtimeSource,
    formal = formalSource,
} = {}) {
    const production = parseBudgetContract(budget, company);
    const modeled = parseFormalContract(formal);
    const runtimeStages = parseRuntimeStages(runtime);
    const errors = [];
    if (production.dailyCap !== modeled.dailyCap || production.dailyCap !== modeled.coupledDailyCap) {
        errors.push('daily cap drifted between budget.ts and the formal model');
    }
    if (production.dailyCap !== modeled.coupledPilotCap) {
        errors.push('pilot cap drifted between budget.ts and the coupled formal model');
    }
    if (production.dayMs !== 86_400_000) {
        errors.push('pilot window duration drifted from one calendar day in milliseconds');
    }
    if (!isDeepStrictEqual(production.durations, Object.values(windows))) {
        errors.push('pilot durations drifted from the formal model');
    }
    const stages = Object.entries(windows).map(([id, days]) => [Number(id), days]);
    if (!isDeepStrictEqual(production.windows, stages)) {
        errors.push('pilot succession drifted from the formal model');
    }
    if (!isDeepStrictEqual(production.multipliers, windows)) {
        errors.push('pilot ceilings drifted from the formal model');
    }
    const companyStage = scheduler.match(/if \(run\?\.id === (\d+)\) \{\s*const clock = \(\) => companyTime/);
    if (Number(companyStage?.[1]) !== stages.at(-1)[0]) {
        errors.push('company schedule drifted from the final pilot stage');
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

    const weekly = checkPilotCeiling(2);
    assert.equal(weekly.ok, true, weekly.counterexample?.reason);
    for (const [name, reached] of Object.entries(weekly.witnessesReached)) {
        assert.equal(reached, true, `Expected weekly witness '${name}' to be reachable`);
    }

    const floats = verifyFloatRoundTripBounds();
    assert.equal(floats.ok, true, floats.failure ?? undefined);
    assert.equal(floats.checkedRemaining, 5_000_001);
});

test('#526 Blue Finch starts the company after the week and counts holds against its $45 ceiling', () => {
    assert.deepEqual(pilotDays, { 1: 1, 2: 7, 3: 9 });
    const company = checkPilotCeiling(3);
    assert.equal(company.ok, true, company.counterexample?.reason);
    assert.equal(company.witnessesReached.fillsPilotWithHeldReservation, true);
    assert.equal(company.witnessesReached.exhaustsPilotAcrossMidnight, true);
    for (const [name, reached] of Object.entries(company.witnessesReached)) {
        assert.equal(reached, true, `Expected company witness '${name}' to be reachable`);
    }
});

test('#526 Blue Finch delivers once per visit and holds an interrupted delivery across restart', () => {
    const result = checkLeaseSchedulerModel({ companyDelivery: true });
    assert.equal(result.ok, true, result.counterexample?.reason);
    assert.equal(result.witnessesReached.lostReceiptHeld, true);
    assert.equal(result.witnessesReached.confirmedDeliveryWithoutEmployeeWrite, true);
    for (const [name, reached] of Object.entries(result.witnessesReached)) {
        assert.equal(reached, true, `Expected delivery witness '${name}' to be reachable`);
    }
    const unsafe = checkLeaseSchedulerModel({ companyDelivery: true, retryPendingDelivery: true });
    assert.equal(unsafe.counterexample?.invariant, 'AtMostOneDeliveryPerVisit');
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
    const driftedBudget = budgetSource.replace('type Duration = 1 | 7', 'type Duration = 1 | 7 | 8');
    assert.deepEqual(blueFinchFormalCouplingErrors({ budget: driftedBudget }), [
        'pilot durations drifted from the formal model',
    ]);
    assert.deepEqual(blueFinchFormalCouplingErrors({ windows: { 1: 1, 2: 7, 4: 9 } }), [
        'pilot succession drifted from the formal model',
        'pilot ceilings drifted from the formal model',
        'company schedule drifted from the final pilot stage',
    ]);
    const changedDuration = companySource.replace('companyDays = 9', 'companyDays = 10');
    assert.ok(blueFinchFormalCouplingErrors({ company: changedDuration }).includes('pilot durations drifted from the formal model'));
    const changedPrior = budgetSource.replace('days === companyDays ? 2', 'days === companyDays ? 1');
    assert.deepEqual(blueFinchFormalCouplingErrors({ budget: changedPrior }), ['pilot succession drifted from the formal model']);
    for (const [from, to] of [['=== 2 ? 7', '=== 2 ? 6'], ['=== 3 ? companyDays', '=== 3 ? 8']]) {
        assert.deepEqual(blueFinchFormalCouplingErrors({ budget: budgetSource.replace(from, to) }), [
            'pilot ceilings drifted from the formal model',
        ]);
    }
    const changedScheduler = schedulerSource.replace('run?.id === 3', 'run?.id === 4');
    assert.deepEqual(blueFinchFormalCouplingErrors({ scheduler: changedScheduler }), [
        'company schedule drifted from the final pilot stage',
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
