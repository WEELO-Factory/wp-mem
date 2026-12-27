import {
    FIXED_PROTOCOL,
    ORIGINAL_PROTOCOL,
    buildScenarios,
    formatTrace,
    runModelCheck,
} from './live-editing-model.mjs';

const args = new Set(process.argv.slice(2));
const mode = args.has('--original') ? 'original' : args.has('--both') ? 'both' : 'fixed';

const scenarios = buildScenarios();

function printResult(label, result) {
    const status = result.ok ? 'PASS' : 'COUNTEREXAMPLE';
    console.log(
        `[${status}] ${label} | ${result.scenario} | states=${result.statesExplored} transitions=${result.transitionsExplored}`
    );
    if (!result.ok && result.violation) {
        console.log(`  Invariant: ${result.violation.invariant}`);
        console.log(`  Detail:    ${result.violation.detail}`);
        if (result.violation.trace?.length) {
            console.log('  Shortest counterexample trace:');
            console.log(formatTrace(result.violation.trace));
        }
    }
}

let exitCode = 0;

if (mode === 'original' || mode === 'both') {
    console.log('=== Checking ORIGINAL protocol (expect counterexamples) ===');
    for (const s of [
        scenarios.composingMidRequest,
        scenarios.composingMidRequestEndToEndCorruption,
        scenarios.lockExpiryStaleToctou,
        scenarios.lockExpirySilentWriteLoss,
        scenarios.lockExpirySlowWriter,
        scenarios.contentHashAba,
    ]) {
        const res = runModelCheck(s, ORIGINAL_PROTOCOL);
        printResult('ORIGINAL', res);
    }
}

if (mode === 'fixed' || mode === 'both') {
    console.log('=== Checking FIXED protocol (expect 0 violations within ackWindow) ===');
    for (const s of [
        scenarios.composingMidRequest,
        scenarios.composingMidRequestEndToEndCorruption,
        scenarios.lockExpiryStaleToctou,
        scenarios.lockExpirySlowWriter,
        scenarios.contentHashAba,
        scenarios.combinedDisjointOtAndReconnect,
        scenarios.conflictingOverlappingEdits,
        scenarios.ackWindowEvictionBoundary(2),
    ]) {
        const res = runModelCheck(s, FIXED_PROTOCOL);
        printResult('FIXED', res);
        if (!res.ok) exitCode = 1;
    }

    console.log('=== Checking bounded _wp_mem_live_acks eviction boundary (window=1, dropped reply) ===');
    const boundRes = runModelCheck(scenarios.ackWindowEvictionBoundary(1), FIXED_PROTOCOL);
    printResult('ACK-BOUND(1)', boundRes);
}

process.exit(exitCode);
