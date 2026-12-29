import crypto from 'node:crypto';
import { reconcileText } from '../../src/admin/sharing-live.mjs';

/**
 * Deterministic formal state-machine model and exhaustive BFS model checker
 * for the wp-mem live collaborative editing protocol:
 *   - Client: src/admin/sharing-live.mjs (openLiveSession + reconcileText)
 *   - Server: includes/sharing-live.php  (wp_mem_live_session + lock + _wp_mem_live_acks)
 *
 * State-space exploration is 100% deterministic (canonical state serialization,
 * fixed transition order, shortest-path counterexample reconstruction).
 */

export function hashBlocks(blocks) {
    const keys = Object.keys(blocks).sort();
    const payload = keys.map((k) => `${k}=${blocks[k]}`).join('\u0000');
    return crypto.createHash('sha256').update(payload).digest('hex').slice(0, 12);
}

function cloneBlocks(blocks) {
    return { ...blocks };
}

function blocksEqual(a, b) {
    const ka = Object.keys(a);
    const kb = Object.keys(b);
    if (ka.length !== kb.length) return false;
    for (const k of ka) {
        if (a[k] !== b[k]) return false;
    }
    return true;
}

function computeClientEdits(client) {
    const changes = {};
    for (const id of Object.keys(client.snapshot.blocks)) {
        if (client.inputs[id] !== client.snapshot.blocks[id]) {
            changes[id] = client.inputs[id];
        }
    }
    return changes;
}

function clientReflect(client, data, sent, protocol) {
    const mustReconcile =
        !client.snapshot ||
        data.version !== client.snapshot.version ||
        (protocol.abaMode === 'accepted-or-version' && Boolean(data.accepted && sent));

    if (mustReconcile) {
        const nextInputs = {};
        for (const id of Object.keys(data.blocks)) {
            nextInputs[id] = data.blocks[id];
        }
        for (const id of Object.keys(client.snapshot.blocks)) {
            const text = client.inputs[id];
            const acknowledged = Boolean(data.accepted && sent && Object.hasOwn(sent.changes, id));
            const base = acknowledged ? sent.changes[id] : client.snapshot.blocks[id];
            if (!Object.hasOwn(data.blocks, id)) {
                if (text !== base) return false;
                continue;
            }
            const value = reconcileText(base, text, data.blocks[id]);
            if (value === null) return false;
            nextInputs[id] = value;
        }
        client.inputs = nextInputs;
    }
    client.snapshot = {
        version: data.version,
        blocks: cloneBlocks(data.blocks),
    };
    return true;
}

function applyClientResponse(client, data, sent, protocol) {
    if (!clientReflect(client, data, sent, protocol)) {
        client.halted = true;
        client.haltReason = 'conflict';
        return;
    }
    client.pending = null;
}

function cloneState(state) {
    return {
        server: {
            blocks: { ...state.server.blocks },
            version: state.server.version,
            revision: state.server.revision,
            acks: [...state.server.acks],
            lock: state.server.lock ? { ...state.server.lock } : null,
            now: state.server.now,
            nextLockSeq: state.server.nextLockSeq,
            handlers: state.server.handlers.map((h) => ({
                ...h,
                changes: h.changes ? { ...h.changes } : null,
                readBlocks: h.readBlocks ? { ...h.readBlocks } : null,
                readAcks: h.readAcks ? [...h.readAcks] : null,
                nextBlocks: h.nextBlocks ? { ...h.nextBlocks } : null,
                response: h.response
                    ? {
                          ...h.response,
                          data: h.response.data
                              ? { ...h.response.data, blocks: { ...h.response.data.blocks } }
                              : null,
                      }
                    : null,
            })),
            committedOps: { ...state.server.committedOps },
            lostWriteDetected: state.server.lostWriteDetected,
            dualLockDetected: state.server.dualLockDetected,
            wrongLockDeleteDetected: state.server.wrongLockDeleteDetected,
        },
        clients: state.clients.map((c) => ({
            id: c.id,
            snapshot: {
                version: c.snapshot.version,
                blocks: { ...c.snapshot.blocks },
            },
            inputs: { ...c.inputs },
            pending: c.pending
                ? { ...c.pending, changes: { ...c.pending.changes } }
                : null,
            composing: c.composing,
            offline: c.offline,
            halted: c.halted,
            haltReason: c.haltReason,
            syncing: c.syncing,
            inFlight: c.inFlight
                ? {
                      ...c.inFlight,
                      sent: c.inFlight.sent
                          ? { ...c.inFlight.sent, changes: { ...c.inFlight.sent.changes } }
                          : null,
                      response: c.inFlight.response
                          ? {
                                ...c.inFlight.response,
                                data: c.inFlight.response.data
                                    ? {
                                          ...c.inFlight.response.data,
                                          blocks: { ...c.inFlight.response.data.blocks },
                                      }
                                    : null,
                            }
                          : null,
                  }
                : null,
            deferredResponse: c.deferredResponse
                ? {
                      data: {
                          ...c.deferredResponse.data,
                          blocks: { ...c.deferredResponse.data.blocks },
                      },
                      sent: c.deferredResponse.sent
                          ? {
                                ...c.deferredResponse.sent,
                                changes: { ...c.deferredResponse.sent.changes },
                            }
                          : null,
                  }
                : null,
            nextOpSeq: c.nextOpSeq,
            editIdx: c.editIdx,
            droppedAckOnCompose: c.droppedAckOnCompose,
            revertedByOther: c.revertedByOther,
        })),
        droppedRepliesUsed: state.droppedRepliesUsed,
        composeStartsUsed: state.composeStartsUsed,
        offlineEventsUsed: state.offlineEventsUsed,
        clockTicksUsed: state.clockTicksUsed,
    };
}

function canonicalKey(state) {
    // Alpha-rename dynamic lock/handler tokens so identical 503 retry cycles collapse cleanly.
    const tokenMap = new Map();
    const normToken = (tok) => {
        if (!tok) return null;
        if (tok === 'stale-crashed-req') return tok;
        let mapped = tokenMap.get(tok);
        if (!mapped) {
            mapped = `T${tokenMap.size}`;
            tokenMap.set(tok, mapped);
        }
        return mapped;
    };

    const canonical = {
        server: {
            blocks: state.server.blocks,
            version: state.server.version,
            revision: state.server.revision,
            acks: state.server.acks,
            lock: state.server.lock
                ? { token: normToken(state.server.lock.token), acquiredAt: state.server.lock.acquiredAt }
                : null,
            now: state.server.now,
            handlers: state.server.handlers.map((h) => ({
                clientId: h.clientId,
                kind: h.kind,
                opId: h.opId,
                version: h.version,
                changes: h.changes,
                phase: h.phase,
                lockToken: normToken(h.lockToken),
                sawExpired: h.sawExpired,
                readBlocks: h.readBlocks,
                readVersion: h.readVersion,
                readRevision: h.readRevision,
                readAcks: h.readAcks,
                nextBlocks: h.nextBlocks,
                response: h.response,
            })),
            committedOps: state.server.committedOps,
            lostWriteDetected: state.server.lostWriteDetected,
            dualLockDetected: state.server.dualLockDetected,
            wrongLockDeleteDetected: state.server.wrongLockDeleteDetected,
        },
        clients: state.clients.map((c) => ({
            id: c.id,
            snapshot: c.snapshot,
            inputs: c.inputs,
            pending: c.pending,
            composing: c.composing,
            offline: c.offline,
            halted: c.halted,
            haltReason: c.haltReason,
            syncing: c.syncing,
            inFlight: c.inFlight
                ? {
                      kind: c.inFlight.kind,
                      sent: c.inFlight.sent,
                      response: c.inFlight.response,
                  }
                : null,
            deferredResponse: c.deferredResponse,
            nextOpSeq: c.nextOpSeq,
            editIdx: c.editIdx,
            droppedAckOnCompose: c.droppedAckOnCompose,
        })),
        droppedRepliesUsed: state.droppedRepliesUsed,
        composeStartsUsed: state.composeStartsUsed,
        offlineEventsUsed: state.offlineEventsUsed,
        clockTicksUsed: state.clockTicksUsed,
    };
    return JSON.stringify(canonical);
}

/**
 * Protocol modes:
 * - composingMode: 'return-early' (original `sync()` discarded the POST while composing) | 'defer' (fixed)
 * - lockMode:      'non-atomic'   (original live-edit POST handler lock acquire) | 'atomic-cas' (fixed)
 * - abaMode:       'version-only' (original `reflect()` skipped on a matching version) | 'accepted-or-version' (fixed)
 */
export const ORIGINAL_PROTOCOL = Object.freeze({
    composingMode: 'return-early',
    lockMode: 'non-atomic',
    abaMode: 'version-only',
});

export const FIXED_PROTOCOL = Object.freeze({
    composingMode: 'defer',
    lockMode: 'atomic-cas',
    abaMode: 'accepted-or-version',
});

function buildInitialState(scenario) {
    const initBlocks = cloneBlocks(scenario.initialBlocks);
    const initVersion = hashBlocks(initBlocks);
    const clients = scenario.clients.map((_spec, idx) => ({
        id: idx,
        snapshot: { version: initVersion, blocks: cloneBlocks(initBlocks) },
        inputs: cloneBlocks(initBlocks),
        pending: null,
        composing: false,
        offline: false,
        halted: false,
        haltReason: null,
        syncing: false,
        inFlight: null,
        deferredResponse: null,
        nextOpSeq: 0,
        editIdx: 0,
        droppedAckOnCompose: false,
        revertedByOther: false,
    }));

    return {
        server: {
            blocks: cloneBlocks(initBlocks),
            version: initVersion,
            revision: 0,
            acks: [],
            lock: scenario.initialLock ? { ...scenario.initialLock } : null,
            now: scenario.initialNow ?? 0,
            nextLockSeq: 1,
            handlers: [],
            committedOps: {},
            lostWriteDetected: false,
            dualLockDetected: false,
            wrongLockDeleteDetected: false,
        },
        clients,
        droppedRepliesUsed: 0,
        composeStartsUsed: 0,
        offlineEventsUsed: 0,
        clockTicksUsed: 0,
    };
}

function generateTransitions(state, scenario, protocol) {
    const transitions = [];
    const {
        ackWindow = 2,
        lockTtl = 1,
        maxDroppedReplies = 0,
        maxComposeStarts = 0,
        maxOfflineEvents = 0,
        maxClockTicks = 0,
        allowClockExpiry = false,
        fineGrainedLock = false,
    } = scenario;

    // 1. User edits (environment step)
    for (let ci = 0; ci < state.clients.length; ci += 1) {
        const client = state.clients[ci];
        const plan = scenario.clients[ci].edits || [];
        if (client.halted || client.editIdx >= plan.length) continue;
        const step = plan[client.editIdx];
        if (step.when && !step.when(state, client)) continue;
        const nextText = step.apply(client.inputs[step.blockId], state, client);
        if (nextText === null || nextText === client.inputs[step.blockId]) continue;

        const next = cloneState(state);
        next.clients[ci].inputs[step.blockId] = nextText;
        next.clients[ci].editIdx += 1;
        transitions.push({
            label: `ClientEdit(c${ci}, ${step.blockId}: "${client.inputs[step.blockId]}" -> "${nextText}")`,
            kind: 'env',
            state: next,
        });
    }

    // 2. IME composition start/end
    for (let ci = 0; ci < state.clients.length; ci += 1) {
        const client = state.clients[ci];
        if (client.halted) continue;
        const canCompose = scenario.clients[ci].allowCompose !== false && maxComposeStarts > 0;
        if (
            canCompose &&
            !client.composing &&
            state.composeStartsUsed < maxComposeStarts &&
            (!scenario.composeOnlyInFlight || (client.syncing && client.inFlight !== null))
        ) {
            const next = cloneState(state);
            next.clients[ci].composing = true;
            next.composeStartsUsed += 1;
            transitions.push({
                label: `ComposeStart(c${ci})`,
                kind: 'env',
                state: next,
            });
        }
        if (client.composing) {
            const next = cloneState(state);
            next.clients[ci].composing = false;
            if (protocol.composingMode === 'defer' && next.clients[ci].deferredResponse) {
                const { data, sent } = next.clients[ci].deferredResponse;
                next.clients[ci].deferredResponse = null;
                applyClientResponse(next.clients[ci], data, sent, protocol);
            }
            transitions.push({
                label: `ComposeEnd(c${ci})`,
                kind: 'progress',
                state: next,
            });
        }
    }

    // 3. Offline / Online transitions
    for (let ci = 0; ci < state.clients.length; ci += 1) {
        const client = state.clients[ci];
        if (client.halted) continue;
        if (
            maxOfflineEvents > 0 &&
            !client.offline &&
            state.offlineEventsUsed < maxOfflineEvents &&
            scenario.clients[ci].allowOffline !== false
        ) {
            const next = cloneState(state);
            next.clients[ci].offline = true;
            next.offlineEventsUsed += 1;
            transitions.push({
                label: `GoOffline(c${ci})`,
                kind: 'env',
                state: next,
            });
        }
        if (client.offline) {
            const next = cloneState(state);
            next.clients[ci].offline = false;
            transitions.push({
                label: `ComeOnline(c${ci})`,
                kind: 'progress',
                state: next,
            });
        }
    }

    // 4. Client StartSync (timer tick or online reconnect)
    for (let ci = 0; ci < state.clients.length; ci += 1) {
        const client = state.clients[ci];
        if (client.halted || client.syncing || client.composing || client.offline) continue;

        const edits = computeClientEdits(client);
        const hasEdits = Object.keys(edits).length > 0;
        const needsPost = Boolean(client.pending || hasEdits);
        const needsGet =
            !needsPost &&
            (client.snapshot.version !== state.server.version ||
                (scenario.allowIdleGet && state.server.revision > 0 && client.snapshot.version !== state.server.version));

        if (!needsPost && !needsGet) continue;

        const next = cloneState(state);
        const nc = next.clients[ci];
        // Defensively flush deferredResponse if ever present (cannot happen under normal compose).
        if (protocol.composingMode === 'defer' && nc.deferredResponse) {
            const { data, sent } = nc.deferredResponse;
            nc.deferredResponse = null;
            applyClientResponse(nc, data, sent, protocol);
            if (nc.halted) {
                transitions.push({
                    label: `StartSyncFlushConflict(c${ci})`,
                    kind: 'progress',
                    state: next,
                });
                continue;
            }
        }

        const freshEdits = computeClientEdits(nc);
        if (!nc.pending && Object.keys(freshEdits).length > 0) {
            const opId = `u${ci}:op${nc.nextOpSeq}`;
            nc.nextOpSeq += 1;
            nc.pending = {
                opId,
                version: nc.snapshot.version,
                changes: freshEdits,
            };
        }

        nc.syncing = true;
        if (nc.pending) {
            const handlerId = next.server.nextLockSeq;
            next.server.nextLockSeq += 1;
            nc.inFlight = {
                kind: 'POST',
                sent: { ...nc.pending, changes: { ...nc.pending.changes } },
                handlerId,
                response: null,
            };
            next.server.handlers.push({
                id: handlerId,
                clientId: ci,
                kind: 'POST',
                opId: nc.pending.opId,
                version: nc.pending.version,
                changes: { ...nc.pending.changes },
                phase: fineGrainedLock ? 'arrived' : 'atomic_execute',
                lockToken: null,
                sawExpired: false,
                readBlocks: null,
                readVersion: null,
                readRevision: null,
                readAcks: null,
                nextBlocks: null,
                response: null,
            });
            transitions.push({
                label: `StartSyncPOST(c${ci}, ${nc.pending.opId}, ver=${nc.pending.version.slice(0, 6)}, changes=${JSON.stringify(nc.pending.changes)})`,
                kind: 'progress',
                state: next,
            });
        } else {
            // GET snapshot
            nc.inFlight = {
                kind: 'GET',
                sent: null,
                handlerId: null,
                response: {
                    status: 200,
                    data: {
                        version: next.server.version,
                        blocks: cloneBlocks(next.server.blocks),
                        accepted: false,
                    },
                },
            };
            transitions.push({
                label: `StartSyncGET(c${ci}, ver=${next.server.version.slice(0, 6)})`,
                kind: 'progress',
                state: next,
            });
        }
    }

    // 5. Server handler execution steps
    for (let hi = 0; hi < state.server.handlers.length; hi += 1) {
        const h = state.server.handlers[hi];

        if (h.phase === 'atomic_execute') {
            // Coarse-grained server step when lock internals are not under test
            const next = cloneState(state);
            const nh = next.server.handlers[hi];
            const client = next.clients[nh.clientId];
            if (next.server.acks.includes(nh.opId)) {
                client.inFlight.response = {
                    status: 200,
                    data: {
                        version: next.server.version,
                        blocks: cloneBlocks(next.server.blocks),
                        accepted: true,
                    },
                };
            } else if (next.server.version !== nh.version) {
                client.inFlight.response = {
                    status: 200,
                    data: {
                        version: next.server.version,
                        blocks: cloneBlocks(next.server.blocks),
                        accepted: false,
                    },
                };
            } else {
                const updated = { ...next.server.blocks, ...nh.changes };
                next.server.blocks = updated;
                next.server.version = hashBlocks(updated);
                next.server.revision += 1;
                next.server.acks = [...next.server.acks, nh.opId].slice(-ackWindow);
                next.server.committedOps[nh.opId] = {
                    clientId: nh.clientId,
                    changes: { ...nh.changes },
                    rev: next.server.revision,
                };
                client.inFlight.response = {
                    status: 200,
                    data: {
                        version: next.server.version,
                        blocks: cloneBlocks(next.server.blocks),
                        accepted: true,
                    },
                };
            }
            next.server.handlers.splice(hi, 1);
            transitions.push({
                label: `ServerHandlePOST(c${nh.clientId}, ${nh.opId}, accepted=${client.inFlight.response.data.accepted}, rev=${next.server.revision})`,
                kind: 'progress',
                state: next,
            });
            continue;
        }

        // Fine-grained server execution modeling the live-edit POST handler
        if (h.phase === 'arrived') {
            if (protocol.lockMode === 'non-atomic') {
                // Step 1: if ((int) get_option($lock, $now) < $now - 60)
                const next = cloneState(state);
                const nh = next.server.handlers[hi];
                const existing = next.server.lock;
                if (existing && existing.acquiredAt < next.server.now - lockTtl) {
                    nh.sawExpired = true;
                    nh.phase = 'delete_expired';
                    transitions.push({
                        label: `ServerCheckExpired(h${nh.id}/c${nh.clientId}, expired=true)`,
                        kind: 'progress',
                        state: next,
                    });
                } else {
                    nh.sawExpired = false;
                    nh.phase = 'add_lock';
                    transitions.push({
                        label: `ServerCheckExpired(h${nh.id}/c${nh.clientId}, expired=false)`,
                        kind: 'progress',
                        state: next,
                    });
                }
            } else {
                // Fixed atomic lock acquisition (add_option OR SQL CAS on expired token)
                const next = cloneState(state);
                const nh = next.server.handlers[hi];
                const existing = next.server.lock;
                if (!existing || existing.acquiredAt < next.server.now - lockTtl) {
                    const token = `tok-${nh.id}`;
                    next.server.lock = { token, acquiredAt: next.server.now };
                    nh.lockToken = token;
                    nh.phase = 'critical_read';
                    transitions.push({
                        label: `ServerAcquireLockCAS(h${nh.id}/c${nh.clientId}, ${token}, stolen=${Boolean(existing)})`,
                        kind: 'progress',
                        state: next,
                    });
                } else {
                    next.clients[nh.clientId].inFlight.response = { status: 503 };
                    next.server.handlers.splice(hi, 1);
                    transitions.push({
                        label: `ServerBusy503(h${nh.id}/c${nh.clientId})`,
                        kind: 'progress',
                        state: next,
                    });
                }
            }
            continue;
        }

        if (h.phase === 'delete_expired') {
            const next = cloneState(state);
            const nh = next.server.handlers[hi];
            // Non-atomic delete_option($lock): unconditionally clears whatever lock is currently there!
            if (next.server.lock && next.server.lock.acquiredAt >= next.server.now - lockTtl) {
                next.server.wrongLockDeleteDetected = true;
            }
            next.server.lock = null;
            nh.phase = 'add_lock';
            transitions.push({
                label: `ServerDeleteExpired(h${nh.id}/c${nh.clientId})`,
                kind: 'progress',
                state: next,
            });
            continue;
        }

        if (h.phase === 'add_lock') {
            const next = cloneState(state);
            const nh = next.server.handlers[hi];
            if (next.server.lock === null) {
                const token = `tok-${nh.id}`;
                next.server.lock = { token, acquiredAt: next.server.now };
                nh.lockToken = token;
                // Check if another handler is ALREADY inside critical_read/critical_write!
                const otherInCritical = next.server.handlers.some(
                    (o) => o.id !== nh.id && (o.phase === 'critical_read' || o.phase === 'critical_write')
                );
                if (otherInCritical) {
                    next.server.dualLockDetected = true;
                }
                nh.phase = 'critical_read';
                transitions.push({
                    label: `ServerAddLock(h${nh.id}/c${nh.clientId}, ${token})`,
                    kind: 'progress',
                    state: next,
                });
            } else {
                next.clients[nh.clientId].inFlight.response = { status: 503 };
                next.server.handlers.splice(hi, 1);
                transitions.push({
                    label: `ServerBusy503(h${nh.id}/c${nh.clientId})`,
                    kind: 'progress',
                    state: next,
                });
            }
            continue;
        }

        if (h.phase === 'critical_read') {
            const next = cloneState(state);
            const nh = next.server.handlers[hi];
            nh.readBlocks = cloneBlocks(next.server.blocks);
            nh.readVersion = next.server.version;
            nh.readRevision = next.server.revision;
            nh.readAcks = [...next.server.acks];

            if (nh.readAcks.includes(nh.opId)) {
                nh.response = {
                    status: 200,
                    data: {
                        version: nh.readVersion,
                        blocks: cloneBlocks(nh.readBlocks),
                        accepted: true,
                    },
                };
                nh.phase = 'release_lock';
                transitions.push({
                    label: `ServerCriticalReadAckHit(h${nh.id}/c${nh.clientId}, ${nh.opId})`,
                    kind: 'progress',
                    state: next,
                });
            } else if (nh.readVersion !== nh.version) {
                nh.response = {
                    status: 200,
                    data: {
                        version: nh.readVersion,
                        blocks: cloneBlocks(nh.readBlocks),
                        accepted: false,
                    },
                };
                nh.phase = 'release_lock';
                transitions.push({
                    label: `ServerCriticalReadStale(h${nh.id}/c${nh.clientId}, ${nh.opId})`,
                    kind: 'progress',
                    state: next,
                });
            } else {
                nh.nextBlocks = { ...nh.readBlocks, ...nh.changes };
                nh.phase = 'critical_write';
                transitions.push({
                    label: `ServerCriticalReadMatch(h${nh.id}/c${nh.clientId}, ${nh.opId}, rev=${nh.readRevision})`,
                    kind: 'progress',
                    state: next,
                });
            }
            continue;
        }

        if (h.phase === 'critical_write') {
            const next = cloneState(state);
            const nh = next.server.handlers[hi];
            if (protocol.lockMode === 'atomic-cas') {
                // Re-verify lock ownership right before wp_update_post!
                if (!next.server.lock || next.server.lock.token !== nh.lockToken) {
                    nh.response = { status: 503 };
                    nh.phase = 'release_lock';
                    transitions.push({
                        label: `ServerWriteAbortedLostLock(h${nh.id}/c${nh.clientId}, ${nh.opId})`,
                        kind: 'progress',
                        state: next,
                    });
                    continue;
                }
            }
            // Detect silent lost update: writing from a stale revision!
            if (nh.readRevision < next.server.revision) {
                next.server.lostWriteDetected = true;
            }
            next.server.blocks = cloneBlocks(nh.nextBlocks);
            next.server.version = hashBlocks(next.server.blocks);
            next.server.revision += 1;
            next.server.acks = [...nh.readAcks, nh.opId].slice(-ackWindow);
            next.server.committedOps[nh.opId] = {
                clientId: nh.clientId,
                changes: { ...nh.changes },
                rev: next.server.revision,
            };
            nh.response = {
                status: 200,
                data: {
                    version: next.server.version,
                    blocks: cloneBlocks(next.server.blocks),
                    accepted: true,
                },
            };
            nh.phase = 'release_lock';
            transitions.push({
                label: `ServerCriticalWrite(h${nh.id}/c${nh.clientId}, ${nh.opId}, rev=${next.server.revision})`,
                kind: 'progress',
                state: next,
            });
            continue;
        }

        if (h.phase === 'release_lock') {
            const next = cloneState(state);
            const nh = next.server.handlers[hi];
            if (protocol.lockMode === 'non-atomic') {
                if (next.server.lock && next.server.lock.token !== nh.lockToken) {
                    next.server.wrongLockDeleteDetected = true;
                }
                next.server.lock = null;
            } else if (next.server.lock && next.server.lock.token === nh.lockToken) {
                next.server.lock = null;
            }
            next.clients[nh.clientId].inFlight.response = nh.response;
            next.server.handlers.splice(hi, 1);
            transitions.push({
                label: `ServerReleaseLock(h${nh.id}/c${nh.clientId}, status=${nh.response.status})`,
                kind: 'progress',
                state: next,
            });
        }
    }

    // 6. Clock advancement (models >60s elapsed while lock is held)
    if (allowClockExpiry && state.clockTicksUsed < maxClockTicks && state.server.lock !== null) {
        const next = cloneState(state);
        next.server.now += lockTtl + 1;
        next.clockTicksUsed += 1;
        transitions.push({
            label: `AdvanceClock(now=${next.server.now}, lockExpired=true)`,
            kind: 'progress',
            state: next,
        });
    }

    // 7. Network drop of a ready 200 reply (environment fault)
    if (state.droppedRepliesUsed < maxDroppedReplies) {
        for (let ci = 0; ci < state.clients.length; ci += 1) {
            const client = state.clients[ci];
            if (
                client.inFlight &&
                client.inFlight.kind === 'POST' &&
                client.inFlight.response &&
                client.inFlight.response.status === 200 &&
                client.inFlight.response.data.accepted
            ) {
                const next = cloneState(state);
                next.clients[ci].inFlight.response = { status: 'net_err' };
                next.droppedRepliesUsed += 1;
                transitions.push({
                    label: `NetworkDropReply(c${ci}, ${client.inFlight.sent.opId})`,
                    kind: 'env',
                    state: next,
                });
            }
        }
    }

    // 8. ClientReceiveResponse
    for (let ci = 0; ci < state.clients.length; ci += 1) {
        const client = state.clients[ci];
        if (!client.inFlight || !client.inFlight.response) continue;

        const next = cloneState(state);
        const nc = next.clients[ci];
        const { sent, response } = nc.inFlight;
        nc.inFlight = null;
        nc.syncing = false;

        if (response.status === 503 || response.status === 'net_err') {
            // Keep pending for retry
            transitions.push({
                label: `ClientReceiveError(c${ci}, status=${response.status})`,
                kind: 'progress',
                state: next,
            });
            continue;
        }

        if (nc.composing) {
            if (protocol.composingMode === 'return-early') {
                // Exact behavior of original `sync()` while composing:
                // if (!open || composing) return;
                if (sent && response.data.accepted) {
                    nc.droppedAckOnCompose = true;
                }
                transitions.push({
                    label: `ClientReceiveDroppedWhileComposing(c${ci}, accepted=${response.data.accepted})`,
                    kind: 'progress',
                    state: next,
                });
            } else {
                // Fixed behavior: buffer response without disrupting active IME textarea
                nc.deferredResponse = {
                    data: response.data,
                    sent,
                };
                transitions.push({
                    label: `ClientDeferResponseWhileComposing(c${ci}, accepted=${response.data.accepted})`,
                    kind: 'progress',
                    state: next,
                });
            }
            continue;
        }

        applyClientResponse(nc, response.data, sent, protocol);
        transitions.push({
            label: `ClientReceive200(c${ci}, accepted=${response.data.accepted}, halted=${nc.halted})`,
            kind: 'progress',
            state: next,
        });
    }

    return transitions;
}

function isQuiescent(state) {
    if (state.server.handlers.length > 0) return false;
    if (state.server.lock !== null && state.server.lock.token !== 'stale-crashed-req') return false;
    for (const c of state.clients) {
        if (c.composing || c.offline || c.syncing || c.inFlight !== null || c.deferredResponse !== null) {
            return false;
        }
    }
    return true;
}

function isConvergedQuiescent(state, scenario) {
    if (!isQuiescent(state)) return false;
    for (const c of state.clients) {
        if (c.halted) {
            if (!scenario.expectConflictAllowed) return false;
            continue;
        }
        if (c.pending !== null) return false;
        if (!blocksEqual(c.snapshot.blocks, state.server.blocks)) return false;
        if (!blocksEqual(c.inputs, state.server.blocks)) return false;
    }
    if (typeof scenario.checkFinalServerBlocks === 'function') {
        if (!scenario.checkFinalServerBlocks(state)) return false;
    }
    return true;
}

function checkSafetyInvariants(state, scenario) {
    // 1. No silent server write loss (concurrent writers overwriting newer revision)
    if (state.server.lostWriteDetected) {
        return {
            invariant: 'NoSilentServerWriteLoss',
            detail: 'A server writer overwrote a newer committed revision using stale pre-write blocks/acks.',
        };
    }

    // 2. No dual lock ownership or deleting another handler's fresh lock
    if (scenario.checkLockOwnership !== false) {
        if (state.server.dualLockDetected) {
            return {
                invariant: 'NoDualLockOwnership',
                detail: 'Two server handlers entered the critical section concurrently.',
            };
        }
        if (state.server.wrongLockDeleteDetected) {
            return {
                invariant: 'NoWrongLockRelease',
                detail: 'A server handler deleted a fresh lock owned by another writer.',
            };
        }
    }

    // 3. No dropped acknowledgement / orphaned pending on composing mid-request
    if (scenario.checkDroppedAckOnCompose !== false) {
        for (const c of state.clients) {
            if (c.droppedAckOnCompose) {
                return {
                    invariant: 'NoOrphanedPendingOnComposingAck',
                    detail: `Client c${c.id} discarded a 200 accepted=true response while composing, leaving pending=${c.pending?.opId ?? 'null'} orphaned.`,
                };
            }
        }
    }

    // 4. No false conflict halts when scenario edits are disjoint / conflict-free
    if (!scenario.expectConflictAllowed) {
        for (const c of state.clients) {
            if (c.halted) {
                return {
                    invariant: 'NoFalseConflictHalt',
                    detail: `Client c${c.id} halted (${c.haltReason}) in a conflict-free scenario. inputs=${JSON.stringify(c.inputs)}, server=${JSON.stringify(state.server.blocks)}`,
                };
            }
        }
    }

    // 5. Scenario-specific data integrity / no text duplication / ABA invariant
    if (typeof scenario.checkSafety === 'function') {
        const failure = scenario.checkSafety(state);
        if (failure) return failure;
    }

    return null;
}

function reconstructTrace(nodes, idx) {
    const steps = [];
    let cur = idx;
    while (cur !== 0 && cur !== -1) {
        const node = nodes[cur];
        steps.push({
            action: node.action,
            serverBlocks: node.state.server.blocks,
            serverRev: node.state.server.revision,
            serverAcks: node.state.server.acks,
            serverLock: node.state.server.lock,
            clients: node.state.clients.map((c) => ({
                id: c.id,
                inputs: c.inputs,
                snapshot: c.snapshot.blocks,
                pending: c.pending ? c.pending.opId : null,
                composing: c.composing,
                offline: c.offline,
                halted: c.halted,
                deferred: Boolean(c.deferredResponse),
            })),
        });
        cur = node.parent;
    }
    steps.reverse();
    return steps;
}

/**
 * Exhaustively explore the finite state space of `scenario` under `protocol` using BFS.
 */
export function runModelCheck(scenario, protocol, { maxStates = 50000, stopOnFirstViolation = true } = {}) {
    const initial = buildInitialState(scenario);
    const initialKey = canonicalKey(initial);
    const visited = new Map([[initialKey, 0]]);
    const nodes = [{ state: initial, parent: -1, action: 'Init' }];
    const reverseProgressEdges = [[]];
    let transitionsExplored = 0;

    let safetyViolation = checkSafetyInvariants(initial, scenario);
    if (safetyViolation && stopOnFirstViolation) {
        return {
            ok: false,
            scenario: scenario.name,
            protocol,
            statesExplored: 1,
            transitionsExplored: 0,
            truncated: false,
            violation: { ...safetyViolation, trace: [] },
        };
    }

    let head = 0;
    let truncated = false;
    while (head < nodes.length) {
        const current = nodes[head];
        const nexts = generateTransitions(current.state, scenario, protocol);
        for (const tr of nexts) {
            transitionsExplored += 1;
            const key = canonicalKey(tr.state);
            let targetIdx = visited.get(key);
            if (targetIdx === undefined) {
                if (nodes.length >= maxStates) {
                    truncated = true;
                    break;
                }
                targetIdx = nodes.length;
                visited.set(key, targetIdx);
                nodes.push({ state: tr.state, parent: head, action: tr.label });
                reverseProgressEdges.push([]);

                const violation = checkSafetyInvariants(tr.state, scenario);
                if (violation && !safetyViolation) {
                    safetyViolation = { ...violation, stateIdx: targetIdx };
                    if (stopOnFirstViolation) {
                        return {
                            ok: false,
                            scenario: scenario.name,
                            protocol,
                            statesExplored: nodes.length,
                            transitionsExplored,
                            truncated: false,
                            violation: {
                                invariant: violation.invariant,
                                detail: violation.detail,
                                trace: reconstructTrace(nodes, targetIdx),
                            },
                        };
                    }
                }
            }
            if (tr.kind === 'progress') {
                reverseProgressEdges[targetIdx].push(head);
            }
        }
        if (truncated) break;
        head += 1;
    }

    if (safetyViolation) {
        return {
            ok: false,
            scenario: scenario.name,
            protocol,
            statesExplored: nodes.length,
            transitionsExplored,
            truncated,
            violation: {
                invariant: safetyViolation.invariant,
                detail: safetyViolation.detail,
                trace: reconstructTrace(nodes, safetyViolation.stateIdx),
            },
        };
    }

    // Liveness check (eventual convergence via reverse BFS over progress transitions):
    // Skip only if state space was truncated.
    if (!truncated && scenario.checkLiveness !== false) {
        const canConverge = new Uint8Array(nodes.length);
        const queue = [];
        for (let i = 0; i < nodes.length; i += 1) {
            if (isConvergedQuiescent(nodes[i].state, scenario)) {
                canConverge[i] = 1;
                queue.push(i);
            }
        }
        let qHead = 0;
        while (qHead < queue.length) {
            const cur = queue[qHead++];
            for (const prev of reverseProgressEdges[cur]) {
                if (!canConverge[prev]) {
                    canConverge[prev] = 1;
                    queue.push(prev);
                }
            }
        }
        for (let i = 0; i < nodes.length; i += 1) {
            if (!canConverge[i]) {
                return {
                    ok: false,
                    scenario: scenario.name,
                    protocol,
                    statesExplored: nodes.length,
                    transitionsExplored,
                    truncated: false,
                    violation: {
                        invariant: 'EventualConvergence',
                        detail: `State #${i} cannot reach a converged quiescent state via progress transitions. server=${JSON.stringify(nodes[i].state.server.blocks)}, clients=${JSON.stringify(nodes[i].state.clients.map((c) => ({ id: c.id, inputs: c.inputs, pending: c.pending?.opId ?? null, halted: c.halted })))}`,
                        trace: reconstructTrace(nodes, i),
                    },
                };
            }
        }
    }

    return {
        ok: !truncated,
        scenario: scenario.name,
        protocol,
        statesExplored: nodes.length,
        transitionsExplored,
        truncated,
        violation: truncated
            ? {
                  invariant: 'StateSpaceBound',
                  detail: `Exceeded maxStates=${maxStates} before exhausting the state space.`,
                  trace: [],
              }
            : null,
    };
}

/**
 * Built-in verification scenarios covering every mechanism in issue #472.
 */
export function buildScenarios() {
    return {
        /**
         * Scenario 1: Composing becomes true while POST is in flight (`sync()`).
         * Client 0 edits b1 ('Plan' -> 'Team Plan'), starts IME composition mid-request,
         * and appends '!' during/after composition. Client 1 edits b2 so _wp_mem_live_acks
         * can roll over (ackWindow = 1).
         */
        composingMidRequest: {
            name: 'composing-mid-request',
            initialBlocks: { b1: 'Plan', b2: 'Notes' },
            ackWindow: 1,
            maxComposeStarts: 1,
            composeOnlyInFlight: true,
            maxDroppedReplies: 0,
            maxOfflineEvents: 0,
            fineGrainedLock: false,
            expectConflictAllowed: false,
            clients: [
                {
                    allowCompose: true,
                    allowOffline: false,
                    edits: [
                        { blockId: 'b1', apply: (t) => (t.startsWith('Team ') ? null : `Team ${t}`) },
                        {
                            blockId: 'b1',
                            // Second edit happens after first edit (including during IME composition)
                            apply: (t) => (t.endsWith('!') ? null : `${t}!`),
                        },
                    ],
                },
                {
                    allowCompose: false,
                    allowOffline: false,
                    edits: [
                        {
                            blockId: 'b2',
                            apply: () => 'Notes updated',
                        },
                    ],
                },
            ],
            checkSafety(state) {
                const validB1 = new Set(['Plan', 'Team Plan', 'Team Plan!']);
                if (!validB1.has(state.server.blocks.b1)) {
                    return {
                        invariant: 'NoTextDuplicationOrCorruption',
                        detail: `Server b1 corrupted to "${state.server.blocks.b1}".`,
                    };
                }
                for (const c of state.clients) {
                    if (!validB1.has(c.inputs.b1)) {
                        return {
                            invariant: 'NoTextDuplicationOrCorruption',
                            detail: `Client c${c.id} b1 corrupted to "${c.inputs.b1}".`,
                        };
                    }
                }
                return null;
            },
            checkFinalServerBlocks(state) {
                const c0Done = state.clients[0].editIdx;
                const c1Done = state.clients[1].editIdx;
                const expectedB1 = c0Done === 0 ? 'Plan' : c0Done === 1 ? 'Team Plan' : 'Team Plan!';
                const expectedB2 = c1Done === 0 ? 'Notes' : 'Notes updated';
                return state.server.blocks.b1 === expectedB1 && state.server.blocks.b2 === expectedB2;
            },
        },

        /**
         * Scenario 1b: Same as Scenario 1, but suppressing the immediate dropped-ack check
         * to prove that the early return in `sync()` leads all the way to
         * concrete user-visible text duplication ("Team Team Plan!") under ack-window rollover.
         */
        composingMidRequestEndToEndCorruption: {
            name: 'composing-mid-request-corruption',
            initialBlocks: { b1: 'Plan', b2: 'Notes' },
            ackWindow: 1,
            maxComposeStarts: 1,
            composeOnlyInFlight: true,
            maxDroppedReplies: 0,
            maxOfflineEvents: 0,
            fineGrainedLock: false,
            expectConflictAllowed: false,
            checkDroppedAckOnCompose: false,
            clients: [
                {
                    allowCompose: true,
                    allowOffline: false,
                    edits: [
                        { blockId: 'b1', apply: (t) => (t.startsWith('Team ') ? null : `Team ${t}`) },
                        { blockId: 'b1', apply: (t) => (t.endsWith('!') ? null : `${t}!`) },
                    ],
                },
                {
                    allowCompose: false,
                    allowOffline: false,
                    edits: [{ blockId: 'b2', apply: () => 'Notes updated' }],
                },
            ],
            checkSafety(state) {
                const validB1 = new Set(['Plan', 'Team Plan', 'Team Plan!']);
                if (!validB1.has(state.server.blocks.b1)) {
                    return {
                        invariant: 'NoTextDuplicationOrCorruption',
                        detail: `Server b1 corrupted to "${state.server.blocks.b1}".`,
                    };
                }
                for (const c of state.clients) {
                    if (!validB1.has(c.inputs.b1)) {
                        return {
                            invariant: 'NoTextDuplicationOrCorruption',
                            detail: `Client c${c.id} b1 corrupted to "${c.inputs.b1}".`,
                        };
                    }
                }
                return null;
            },
            checkFinalServerBlocks(state) {
                const c0Done = state.clients[0].editIdx;
                const c1Done = state.clients[1].editIdx;
                const expectedB1 = c0Done === 0 ? 'Plan' : c0Done === 1 ? 'Team Plan' : 'Team Plan!';
                const expectedB2 = c1Done === 0 ? 'Notes' : 'Notes updated';
                return state.server.blocks.b1 === expectedB1 && state.server.blocks.b2 === expectedB2;
            },
        },

        /**
         * Scenario 2a: 60s non-atomic lock expiry TOCTOU with pre-existing stale lock
         * (non-atomic get_option -> delete_option -> add_option in the live-edit POST handler).
         */
        lockExpiryStaleToctou: {
            name: 'lock-expiry-stale-toctou',
            initialBlocks: { b1: 'Alpha', b2: 'Beta' },
            initialLock: { token: 'stale-crashed-req', acquiredAt: 0 },
            initialNow: 2,
            lockTtl: 1,
            ackWindow: 4,
            fineGrainedLock: true,
            allowClockExpiry: false,
            maxClockTicks: 0,
            maxComposeStarts: 0,
            maxDroppedReplies: 0,
            maxOfflineEvents: 0,
            expectConflictAllowed: false,
            clients: [
                {
                    allowCompose: false,
                    allowOffline: false,
                    edits: [{ blockId: 'b1', apply: () => 'Alpha 1' }],
                },
                {
                    allowCompose: false,
                    allowOffline: false,
                    edits: [{ blockId: 'b2', apply: () => 'Beta 2' }],
                },
            ],
            checkFinalServerBlocks(state) {
                const expectedB1 = state.clients[0].editIdx === 1 ? 'Alpha 1' : 'Alpha';
                const expectedB2 = state.clients[1].editIdx === 1 ? 'Beta 2' : 'Beta';
                return state.server.blocks.b1 === expectedB1 && state.server.blocks.b2 === expectedB2;
            },
        },

        /**
         * Scenario 2b: Slow writer stalls past the 60s lock TTL while a second writer arrives,
         * steals the expired lock, commits, and then the slow writer resumes and releases.
         */
        lockExpirySlowWriter: {
            name: 'lock-expiry-slow-writer',
            initialBlocks: { b1: 'Alpha', b2: 'Beta' },
            initialLock: null,
            initialNow: 0,
            lockTtl: 1,
            ackWindow: 4,
            fineGrainedLock: true,
            allowClockExpiry: true,
            maxClockTicks: 1,
            maxComposeStarts: 0,
            maxDroppedReplies: 0,
            maxOfflineEvents: 0,
            expectConflictAllowed: false,
            clients: [
                {
                    allowCompose: false,
                    allowOffline: false,
                    edits: [{ blockId: 'b1', apply: () => 'Alpha 1' }],
                },
                {
                    allowCompose: false,
                    allowOffline: false,
                    edits: [{ blockId: 'b2', apply: () => 'Beta 2' }],
                },
            ],
            checkFinalServerBlocks(state) {
                const expectedB1 = state.clients[0].editIdx === 1 ? 'Alpha 1' : 'Alpha';
                const expectedB2 = state.clients[1].editIdx === 1 ? 'Beta 2' : 'Beta';
                return state.server.blocks.b1 === expectedB1 && state.server.blocks.b2 === expectedB2;
            },
        },

        /**
         * Scenario 2c: Same stale-lock TOCTOU with lock-ownership warnings suppressed,
         * proving it reaches concrete silent server write loss (overwriting a committed edit).
         */
        lockExpirySilentWriteLoss: {
            name: 'lock-expiry-silent-write-loss',
            initialBlocks: { b1: 'Alpha', b2: 'Beta' },
            initialLock: { token: 'stale-crashed-req', acquiredAt: 0 },
            initialNow: 2,
            lockTtl: 1,
            ackWindow: 4,
            fineGrainedLock: true,
            allowClockExpiry: false,
            maxClockTicks: 0,
            maxComposeStarts: 0,
            maxDroppedReplies: 0,
            maxOfflineEvents: 0,
            expectConflictAllowed: false,
            checkLockOwnership: false,
            clients: [
                {
                    allowCompose: false,
                    allowOffline: false,
                    edits: [{ blockId: 'b1', apply: () => 'Alpha 1' }],
                },
                {
                    allowCompose: false,
                    allowOffline: false,
                    edits: [{ blockId: 'b2', apply: () => 'Beta 2' }],
                },
            ],
            checkFinalServerBlocks(state) {
                const expectedB1 = state.clients[0].editIdx === 1 ? 'Alpha 1' : 'Alpha';
                const expectedB2 = state.clients[1].editIdx === 1 ? 'Beta 2' : 'Beta';
                return state.server.blocks.b1 === expectedB1 && state.server.blocks.b2 === expectedB2;
            },
        },

        /**
         * Scenario 3: Content-hash ABA hazard (`reflect()`).
         * Client 0 changes 'Draft' -> 'Edited', reply drops on the wire.
         * Client 1 syncs 'Edited' and reverts it back to 'Draft' (sha256 returns to v0!).
         * Client 0 retries its already-committed op and gets { version: v0, blocks: 'Draft', accepted: true }.
         */
        contentHashAba: {
            name: 'content-hash-aba',
            initialBlocks: { b1: 'Draft' },
            ackWindow: 4,
            fineGrainedLock: false,
            maxDroppedReplies: 1,
            maxComposeStarts: 0,
            maxOfflineEvents: 0,
            expectConflictAllowed: false,
            clients: [
                {
                    allowCompose: false,
                    allowOffline: false,
                    edits: [{ blockId: 'b1', apply: () => 'Edited' }],
                },
                {
                    allowCompose: false,
                    allowOffline: false,
                    edits: [
                        {
                            blockId: 'b1',
                            when: (_state, client) => client.snapshot.blocks.b1 === 'Edited',
                            apply: () => 'Draft',
                        },
                    ],
                },
            ],
            checkFinalServerBlocks(state) {
                if (state.clients[1].editIdx === 1) {
                    // Client 1 intentionally reverted Client 0's edit back to 'Draft'.
                    return state.server.blocks.b1 === 'Draft';
                }
                if (state.clients[0].editIdx === 1) {
                    return state.server.blocks.b1 === 'Edited';
                }
                return state.server.blocks.b1 === 'Draft';
            },
        },

        /**
         * Scenario 4: Combined multi-client OT merge + composing mid-request +
         * dropped reply + offline/online reconnect (within ackWindow).
         */
        combinedDisjointOtAndReconnect: {
            name: 'combined-disjoint-ot-and-reconnect',
            initialBlocks: { b1: 'Plan' },
            ackWindow: 4,
            fineGrainedLock: false,
            maxDroppedReplies: 1,
            maxComposeStarts: 1,
            composeOnlyInFlight: true,
            maxOfflineEvents: 1,
            expectConflictAllowed: false,
            clients: [
                {
                    allowCompose: true,
                    allowOffline: true,
                    edits: [{ blockId: 'b1', apply: (t) => (t.startsWith('Team ') ? null : `Team ${t}`) }],
                },
                {
                    allowCompose: false,
                    allowOffline: false,
                    edits: [{ blockId: 'b1', apply: (t) => (t.endsWith(' 2027') ? null : `${t} 2027`) }],
                },
            ],
            checkSafety(state) {
                const valid = new Set(['Plan', 'Team Plan', 'Plan 2027', 'Team Plan 2027']);
                if (!valid.has(state.server.blocks.b1)) {
                    return {
                        invariant: 'NoTextDuplicationOrCorruption',
                        detail: `Server b1 corrupted to "${state.server.blocks.b1}".`,
                    };
                }
                for (const c of state.clients) {
                    if (!valid.has(c.inputs.b1)) {
                        return {
                            invariant: 'NoTextDuplicationOrCorruption',
                            detail: `Client c${c.id} b1 corrupted to "${c.inputs.b1}".`,
                        };
                    }
                }
                return null;
            },
            checkFinalServerBlocks(state) {
                const e0 = state.clients[0].editIdx === 1;
                const e1 = state.clients[1].editIdx === 1;
                const expected = `${e0 ? 'Team ' : ''}Plan${e1 ? ' 2027' : ''}`;
                return state.server.blocks.b1 === expected;
            },
        },

        /**
         * Scenario 5: Genuine conflicting overlapping replacements ('Draft' -> 'Blue' vs 'Red')
         * with composing mid-request and dropped reply. Conflicting client must halt cleanly
         * while preserving its unsaved local draft and leaving the committed server edit intact.
         */
        conflictingOverlappingEdits: {
            name: 'conflicting-overlapping-edits',
            initialBlocks: { b1: 'Draft' },
            ackWindow: 4,
            fineGrainedLock: false,
            maxDroppedReplies: 1,
            maxComposeStarts: 1,
            composeOnlyInFlight: true,
            maxOfflineEvents: 0,
            expectConflictAllowed: true,
            clients: [
                {
                    allowCompose: true,
                    allowOffline: false,
                    edits: [
                        {
                            blockId: 'b1',
                            when: (_s, c) => c.inputs.b1 === 'Draft',
                            apply: () => 'Blue',
                        },
                    ],
                },
                {
                    allowCompose: false,
                    allowOffline: false,
                    edits: [
                        {
                            blockId: 'b1',
                            when: (_s, c) => c.inputs.b1 === 'Draft',
                            apply: () => 'Red',
                        },
                    ],
                },
            ],
            checkSafety(state) {
                const valid = new Set(['Draft', 'Blue', 'Red']);
                if (!valid.has(state.server.blocks.b1)) {
                    return {
                        invariant: 'NoTextDuplicationOrCorruption',
                        detail: `Server b1 corrupted to "${state.server.blocks.b1}".`,
                    };
                }
                for (const c of state.clients) {
                    if (!valid.has(c.inputs.b1)) {
                        return {
                            invariant: 'NoTextDuplicationOrCorruption',
                            detail: `Client c${c.id} b1 corrupted to "${c.inputs.b1}".`,
                        };
                    }
                    // A halted client must keep its own unsaved draft intact for the user to copy.
                    if (c.halted && c.inputs.b1 === 'Draft') {
                        return {
                            invariant: 'HaltedDraftPreserved',
                            detail: `Halted client c${c.id} lost its local draft.`,
                        };
                    }
                }
                return null;
            },
            checkFinalServerBlocks(state) {
                const e0 = state.clients[0].editIdx === 1;
                const e1 = state.clients[1].editIdx === 1;
                if (!e0 && !e1) return state.server.blocks.b1 === 'Draft';
                if (e0 && !e1) return state.server.blocks.b1 === 'Blue';
                if (!e0 && e1) return state.server.blocks.b1 === 'Red';
                // Both edited concurrently from 'Draft': winner committed 'Blue' or 'Red'.
                return state.server.blocks.b1 === 'Blue' || state.server.blocks.b1 === 'Red';
            },
        },

        /**
         * Scenario 6: Bounded _wp_mem_live_acks window eviction boundary.
         * Client 0's reply is dropped on the wire; Client 1 makes 1 commit on b2 while
         * ackWindow = 1 (evicting Client 0's ack) vs ackWindow = 2 (preserving it).
         */
        ackWindowEvictionBoundary(ackWindow) {
            return {
                name: `ack-window-eviction-bound(window=${ackWindow})`,
                initialBlocks: { b1: 'Plan', b2: 'Notes' },
                ackWindow,
                fineGrainedLock: false,
                maxDroppedReplies: 1,
                maxComposeStarts: 0,
                maxOfflineEvents: 0,
                expectConflictAllowed: false,
                clients: [
                    {
                        allowCompose: false,
                        allowOffline: false,
                        edits: [
                            { blockId: 'b1', apply: (t) => (t.startsWith('Team ') ? null : `Team ${t}`) },
                            { blockId: 'b1', apply: (t) => (t.endsWith('!') ? null : `${t}!`) },
                        ],
                    },
                    {
                        allowCompose: false,
                        allowOffline: false,
                        edits: [{ blockId: 'b2', apply: () => 'Notes updated' }],
                    },
                ],
                checkSafety(state) {
                    const validB1 = new Set(['Plan', 'Team Plan', 'Team Plan!']);
                    if (!validB1.has(state.server.blocks.b1)) {
                        return {
                            invariant: 'NoTextDuplicationOrCorruption',
                            detail: `Server b1 corrupted to "${state.server.blocks.b1}" after ack-window eviction.`,
                        };
                    }
                    for (const c of state.clients) {
                        if (!validB1.has(c.inputs.b1)) {
                            return {
                                invariant: 'NoTextDuplicationOrCorruption',
                                detail: `Client c${c.id} b1 corrupted to "${c.inputs.b1}" after ack-window eviction.`,
                            };
                        }
                    }
                    return null;
                },
                checkFinalServerBlocks(state) {
                    const c0Done = state.clients[0].editIdx;
                    const c1Done = state.clients[1].editIdx;
                    const expectedB1 = c0Done === 0 ? 'Plan' : c0Done === 1 ? 'Team Plan' : 'Team Plan!';
                    const expectedB2 = c1Done === 0 ? 'Notes' : 'Notes updated';
                    return state.server.blocks.b1 === expectedB1 && state.server.blocks.b2 === expectedB2;
                },
            };
        },
    };
}

export function formatTrace(trace) {
    return trace
        .map(
            (step, i) =>
                `  ${i + 1}. ${step.action}\n` +
                `     server(rev=${step.serverRev}, blocks=${JSON.stringify(step.serverBlocks)}, acks=${JSON.stringify(step.serverAcks)}, lock=${step.serverLock ? `${step.serverLock.token}@${step.serverLock.acquiredAt}` : 'null'})\n` +
                step.clients
                    .map(
                        (c) =>
                            `     c${c.id}(inputs=${JSON.stringify(c.inputs)}, snap=${JSON.stringify(c.snapshot)}, pending=${c.pending}, composing=${c.composing}, offline=${c.offline}, halted=${c.halted}, deferred=${c.deferred})`
                    )
                    .join('\n')
        )
        .join('\n');
}
