/**
 * Bounded BFS model of multi-record update, reciprocal relation sync, and
 * conditional rollback in includes/databases.php and includes/records.php.
 *
 * Models Writer A (source update touching reciprocal targets T1 and T2, with
 * early-exit source failures and mid-sync T2 failure) interleaved with:
 * - Writer B: concurrent committed edit on S (unrelated field + optional T3 link)
 * - Writer C: concurrent committed edit on T1 (unrelated field)
 * - Writer D: same-revision concurrent PATCH racing Writer A from rev 1
 *
 * Invariants verified across all reachable states:
 * 1. MonotonicRevisions: no transition ever decreases any record's revision.
 * 2. NoLostCommittedWrite: rollback never discards Writer B's or Writer C's edits.
 * 3. SingleWinnerSameRevisionCAS: at most one writer commits from rev 1.
 * 4. QuiescentReciprocalSymmetry: whenever Writer A finishes (success, 409, or
 *    rollback), S.rel and every target's backlink agree in both directions.
 */

const DEFAULT_OPTIONS = {
    mode: 'add', // 'add' (S adds [T1, T2]) or 'remove' (S removes [T1, T2])
    sourceRepairBeforeTargetRollback: false,
    backwardRevisionRollback: false,
    maxStates: 40000,
};

function cloneState(state) {
    return {
        S: {
            rev: state.S.rev,
            notes: state.S.notes,
            rel: [...state.S.rel],
        },
        T1: { ...state.T1 },
        T2: { ...state.T2 },
        T3: { ...state.T3 },
        a: {
            phase: state.a.phase,
            expectedRev: state.a.expectedRev,
            nextRev: state.a.nextRev,
            oldNotes: state.a.oldNotes,
            oldRel: [...state.a.oldRel],
            t1Applied: state.a.t1Applied,
            t1PrevRev: state.a.t1PrevRev,
            t1BumpedRev: state.a.t1BumpedRev,
            t1SnapshotNotes: state.a.t1SnapshotNotes,
            t1SnapshotLinked: state.a.t1SnapshotLinked,
            sourceReverted: state.a.sourceReverted,
        },
        b: { ...state.b },
        c: { ...state.c },
        d: { ...state.d },
    };
}

function initialState(mode) {
    const startLinked = mode === 'remove';
    return {
        S: {
            rev: 1,
            notes: 'init',
            rel: startLinked ? ['T1', 'T2'] : [],
        },
        T1: { rev: 1, notes: 'init', linkedToS: startLinked },
        T2: { rev: 1, notes: 'init', linkedToS: startLinked },
        T3: { rev: 1, notes: 'init', linkedToS: false },
        a: {
            phase: 'init',
            expectedRev: 1,
            nextRev: 0,
            oldNotes: 'init',
            oldRel: startLinked ? ['T1', 'T2'] : [],
            t1Applied: false,
            t1PrevRev: 0,
            t1BumpedRev: 0,
            t1SnapshotNotes: 'init',
            t1SnapshotLinked: startLinked,
            sourceReverted: false,
        },
        b: { done: false, committedNotes: false, committedT3: false },
        c: { done: false, committedNotes: false },
        d: { done: false, committed: false },
    };
}

function hasRel(rel, targetId) {
    return rel.includes(targetId);
}

function setRel(rel, targetId, linked) {
    const filtered = rel.filter((id) => id !== targetId);
    if (linked) {
        filtered.push(targetId);
    }
    return filtered.sort();
}

function canonicalKey(state) {
    const s = `${state.S.rev}:${state.S.notes}:${state.S.rel.join(',')}`;
    const t1 = `${state.T1.rev}:${state.T1.notes}:${state.T1.linkedToS ? 1 : 0}`;
    const t2 = `${state.T2.rev}:${state.T2.notes}:${state.T2.linkedToS ? 1 : 0}`;
    const t3 = `${state.T3.rev}:${state.T3.notes}:${state.T3.linkedToS ? 1 : 0}`;
    const a = [
        state.a.phase,
        state.a.expectedRev,
        state.a.nextRev,
        state.a.t1Applied ? 1 : 0,
        state.a.t1PrevRev,
        state.a.t1BumpedRev,
        state.a.sourceReverted ? 1 : 0,
    ].join(':');
    const b = `${state.b.done ? 1 : 0}:${state.b.committedNotes ? 1 : 0}:${state.b.committedT3 ? 1 : 0}`;
    const c = `${state.c.done ? 1 : 0}:${state.c.committedNotes ? 1 : 0}`;
    const d = `${state.d.done ? 1 : 0}:${state.d.committed ? 1 : 0}`;
    return `${s}|${t1}|${t2}|${t3}|${a}|${b}|${c}|${d}`;
}

function isQuiescent(state) {
    return (
        state.a.phase === 'done_ok' ||
        state.a.phase === 'done_failed' ||
        state.a.phase === 'done_409'
    );
}

function checkInvariants(prev, next) {
    if (prev) {
        for (const key of ['S', 'T1', 'T2', 'T3']) {
            if (next[key].rev < prev[key].rev) {
                return {
                    invariant: 'MonotonicRevisions',
                    detail: `${key}.rev decreased from ${prev[key].rev} to ${next[key].rev}.`,
                };
            }
        }
    }

    if (next.a.phase === 'done_ok' && next.d.committed) {
        return {
            invariant: 'SingleWinnerSameRevisionCAS',
            detail: 'Both Writer A and Writer D committed from expected revision 1.',
        };
    }

    if (next.b.committedNotes && next.S.notes !== 'fromB') {
        return {
            invariant: 'NoLostCommittedWrite',
            detail: `Writer B committed S.notes="fromB" but S.notes is "${next.S.notes}".`,
        };
    }

    if (next.b.committedT3 && (!hasRel(next.S.rel, 'T3') || !next.T3.linkedToS)) {
        return {
            invariant: 'NoLostCommittedWrite',
            detail: `Writer B committed S<->T3 link but S.rel=[${next.S.rel.join(',')}] T3.linkedToS=${next.T3.linkedToS}.`,
        };
    }

    if (next.c.committedNotes && next.T1.notes !== 'fromC') {
        return {
            invariant: 'NoLostCommittedWrite',
            detail: `Writer C committed T1.notes="fromC" but T1.notes is "${next.T1.notes}".`,
        };
    }

    if (isQuiescent(next)) {
        for (const tid of ['T1', 'T2', 'T3']) {
            const forward = hasRel(next.S.rel, tid);
            const reverse = next[tid].linkedToS;
            if (forward !== reverse) {
                return {
                    invariant: 'QuiescentReciprocalSymmetry',
                    detail: `Asymmetric link on ${tid}: S.rel=[${next.S.rel.join(',')}], ${tid}.linkedToS=${reverse}.`,
                };
            }
        }
    }

    return null;
}

function applySourceRepair(state) {
    for (const tid of ['T1', 'T2']) {
        const want = state[tid].linkedToS;
        if (hasRel(state.S.rel, tid) !== want) {
            state.S.rev += 1;
            state.S.rel = setRel(state.S.rel, tid, want);
        }
    }
}

function applyTargetRollback(state, mode, options, undoDeltas) {
    if (!state.a.t1Applied) {
        return;
    }
    const wantPreSync = mode === 'remove';
    const matchesPreSync = hasRel(state.S.rel, 'T1') === wantPreSync;
    const canRestoreSnapshot = undoDeltas ? true : matchesPreSync;

    if (canRestoreSnapshot && state.T1.rev === state.a.t1BumpedRev) {
        state.T1.rev = options.backwardRevisionRollback
            ? state.a.t1PrevRev
            : state.a.t1BumpedRev + 1;
        state.T1.notes = state.a.t1SnapshotNotes;
        state.T1.linkedToS = state.a.t1SnapshotLinked;
        return;
    }

    // Surgical monotonic reconciliation preserving concurrent T1 edits.
    const wantLink = undoDeltas ? wantPreSync : hasRel(state.S.rel, 'T1');
    if (state.T1.linkedToS !== wantLink) {
        state.T1.rev += 1;
        state.T1.linkedToS = wantLink;
    }
}

function generateTransitions(state, options) {
    const nexts = [];
    const wantAdd = options.mode === 'add';

    // Writer A transitions.
    if (state.a.phase === 'init') {
        const next = cloneState(state);
        if (next.S.rev !== next.a.expectedRev) {
            next.a.phase = 'done_409';
            nexts.push({ label: 'A_CAS_Conflict409', state: next });
        } else {
            const nextRev = next.a.expectedRev + 1;
            next.a.nextRev = nextRev;

            // Branch 1: wp_update_post early-exit failure.
            const postFail = cloneState(next);
            postFail.S.rev = options.backwardRevisionRollback ? postFail.a.expectedRev : nextRev;
            postFail.a.phase = 'done_failed';
            nexts.push({ label: 'A_PostWriteFail', state: postFail });

            // Branch 2: _wp_mem_fields early-exit failure after post write.
            const metaFail = cloneState(next);
            metaFail.S.rev = options.backwardRevisionRollback
                ? metaFail.a.expectedRev
                : nextRev + 1;
            metaFail.a.phase = 'done_failed';
            nexts.push({ label: 'A_FieldsWriteFail', state: metaFail });

            // Branch 3: Source post + fields commit cleanly.
            const srcOk = cloneState(next);
            srcOk.S.rev = nextRev;
            srcOk.S.notes = 'fromA';
            srcOk.S.rel = wantAdd ? ['T1', 'T2'] : [];
            srcOk.a.phase = 'sync_t1';
            nexts.push({ label: 'A_CommitSource', state: srcOk });
        }
    } else if (state.a.phase === 'sync_t1') {
        const next = cloneState(state);
        next.a.t1PrevRev = next.T1.rev;
        next.a.t1SnapshotNotes = next.T1.notes;
        next.a.t1SnapshotLinked = next.T1.linkedToS;
        next.T1.rev += 1;
        next.T1.linkedToS = wantAdd;
        next.a.t1Applied = true;
        next.a.t1BumpedRev = next.T1.rev;
        next.a.phase = 'sync_t2';
        nexts.push({ label: 'A_SyncT1', state: next });
    } else if (state.a.phase === 'sync_t2') {
        // Branch 1: T2 succeeds.
        const ok = cloneState(state);
        ok.T2.rev += 1;
        ok.T2.linkedToS = wantAdd;
        ok.a.phase = 'done_ok';
        nexts.push({ label: 'A_SyncT2_OK', state: ok });

        // Branch 2: T2 fails -> start rollback.
        const fail = cloneState(state);
        fail.a.phase = 'rb_source_snapshot';
        nexts.push({ label: 'A_SyncT2_Fail', state: fail });
    } else if (state.a.phase === 'rb_source_snapshot') {
        const next = cloneState(state);
        if (next.S.rev === next.a.nextRev) {
            next.S.rev = options.backwardRevisionRollback
                ? next.a.expectedRev
                : next.a.nextRev + 1;
            next.S.notes = next.a.oldNotes;
            next.S.rel = [...next.a.oldRel];
            next.a.sourceReverted = true;
            next.a.phase = 'rb_targets';
            nexts.push({ label: 'A_RollbackSourceSnapshot', state: next });
        } else if (options.sourceRepairBeforeTargetRollback) {
            // Buggy pre-fix ordering: repairs S while T1 still has A's reverse link, then rolls back T1.
            applySourceRepair(next);
            next.a.sourceReverted = false;
            next.a.phase = 'rb_targets_buggy';
            nexts.push({ label: 'A_BuggyRepairSourceBeforeTarget', state: next });
        } else {
            // Fixed ordering: concurrent edit on S -> undo target deltas FIRST, then repair S.
            next.a.sourceReverted = false;
            next.a.phase = 'rb_targets';
            nexts.push({ label: 'A_SourceSnapshotSkipped', state: next });
        }
    } else if (state.a.phase === 'rb_targets') {
        const next = cloneState(state);
        const undoDeltas = !next.a.sourceReverted;
        applyTargetRollback(next, options.mode, options, undoDeltas);
        next.a.phase = next.a.sourceReverted ? 'done_failed' : 'rb_source_repair';
        nexts.push({
            label: undoDeltas ? 'A_RollbackTargetsUndoDeltas' : 'A_RollbackTargetsMatchSource',
            state: next,
        });
    } else if (state.a.phase === 'rb_targets_buggy') {
        const next = cloneState(state);
        applyTargetRollback(next, options.mode, options, true);
        next.a.phase = 'done_failed';
        nexts.push({ label: 'A_BuggyRollbackTargetsAfterSourceRepair', state: next });
    } else if (state.a.phase === 'rb_source_repair') {
        const next = cloneState(state);
        applySourceRepair(next);
        next.a.phase = 'done_failed';
        nexts.push({ label: 'A_RepairSourceAfterTargetRollback', state: next });
    }

    // Writer B: concurrent committed edit on S (fires at most once after A has committed S
    // so B does not get overwritten by A's subsequent commit of rev 1 -> 2).
    if (!state.b.done && state.a.phase !== 'init' && !isQuiescent(state)) {
        const bNotesOnly = cloneState(state);
        bNotesOnly.S.rev += 1;
        bNotesOnly.S.notes = 'fromB';
        bNotesOnly.b.done = true;
        bNotesOnly.b.committedNotes = true;
        nexts.push({ label: 'B_EditSourceNotes', state: bNotesOnly });

        const bWithT3 = cloneState(state);
        bWithT3.S.rev += 1;
        bWithT3.S.notes = 'fromB';
        bWithT3.S.rel = setRel(bWithT3.S.rel, 'T3', true);
        bWithT3.T3.rev += 1;
        bWithT3.T3.linkedToS = true;
        bWithT3.b.done = true;
        bWithT3.b.committedNotes = true;
        bWithT3.b.committedT3 = true;
        nexts.push({ label: 'B_EditSourceNotesAndLinkT3', state: bWithT3 });
    }

    // Writer C: concurrent committed edit on T1 (unrelated field, at most once).
    if (!state.c.done && !isQuiescent(state)) {
        const cEdit = cloneState(state);
        cEdit.T1.rev += 1;
        cEdit.T1.notes = 'fromC';
        cEdit.c.done = true;
        cEdit.c.committedNotes = true;
        nexts.push({ label: 'C_EditT1Notes', state: cEdit });
    }

    // Writer D: same-revision concurrent PATCH racing Writer A from expectedRev = 1.
    if (!state.d.done && state.a.phase === 'init') {
        const dRace = cloneState(state);
        dRace.d.done = true;
        if (dRace.S.rev === 1) {
            dRace.S.rev = 2;
            dRace.S.notes = 'fromD';
            dRace.d.committed = true;
            nexts.push({ label: 'D_CommitSameRev1', state: dRace });
        }
    }

    return nexts;
}

function reconstructTrace(nodes, index) {
    const trace = [];
    let cursor = index;
    while (cursor >= 0) {
        trace.push(nodes[cursor].action);
        cursor = nodes[cursor].parent;
    }
    return trace.reverse();
}

export function runRecordAtomicityModelCheck(userOptions = {}) {
    const options = { ...DEFAULT_OPTIONS, ...userOptions };
    const start = initialState(options.mode);
    const nodes = [{ state: start, parent: -1, action: 'INIT' }];
    const visited = new Set([canonicalKey(start)]);

    let cursor = 0;
    let sawConcurrentSourceRollback = false;
    let sawConcurrentTargetRollback = false;
    let sawBothConcurrentRollback = false;
    let sawSameRevConflict = false;
    let sawEarlyExitFailure = false;

    while (cursor < nodes.length && nodes.length <= options.maxStates) {
        const current = nodes[cursor].state;
        const transitions = generateTransitions(current, options);

        for (const step of transitions) {
            const violation = checkInvariants(current, step.state);
            if (violation) {
                return {
                    ok: false,
                    statesExplored: nodes.length,
                    violation,
                    trace: [...reconstructTrace(nodes, cursor), step.label],
                };
            }

            if (step.label === 'A_RepairSourceAfterTargetRollback') {
                sawConcurrentSourceRollback = true;
                if (step.state.c.committedNotes) {
                    sawBothConcurrentRollback = true;
                }
            }
            if (step.label === 'A_RollbackTargetsUndoDeltas' && step.state.c.committedNotes) {
                sawConcurrentTargetRollback = true;
            }
            if (step.label === 'A_CAS_Conflict409') {
                sawSameRevConflict = true;
            }
            if (step.label === 'A_PostWriteFail' || step.label === 'A_FieldsWriteFail') {
                sawEarlyExitFailure = true;
            }

            const key = canonicalKey(step.state);
            if (!visited.has(key)) {
                visited.add(key);
                nodes.push({ state: step.state, parent: cursor, action: step.label });
            }
        }
        cursor += 1;
    }

    return {
        ok: true,
        statesExplored: nodes.length,
        sawConcurrentSourceRollback,
        sawConcurrentTargetRollback,
        sawBothConcurrentRollback,
        sawSameRevConflict,
        sawEarlyExitFailure,
        violation: null,
        trace: [],
    };
}
