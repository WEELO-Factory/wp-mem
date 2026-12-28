# Formal Model of the Live Collaborative Editing Protocol (#472)

This directory contains a deterministic, zero-dependency formal state-machine model and exhaustive breadth-first search (BFS) model checker for the wp-mem live collaborative editing protocol:

- **Client**: `src/admin/sharing-live.mjs` (`openLiveSession`, `reconcileText`)
- **Server**: `includes/sharing-live.php` (`wp_mem_live_session`, `_wp_mem_live_acks`) using the canonical lease lock in `includes/locks.php`

The model imports the production `reconcileText()` implementation directly so operational transformation (OT) merges and conflict detection match runtime behavior.

## Run the model checker

```sh
# Check the fixed protocol (plus bounded ack-window boundary check)
node tests/formal/run.mjs

# Replay counterexamples on the pre-fix protocol AND verify the fixed protocol
node tests/formal/run.mjs --both

# Run via the CI unit test suite
node --test tests/formal-live-editing.test.mjs
```

## Modeled state & transitions

- **Client state (per editor)**: `snapshot` (`{ version, blocks }`), `inputs`, `pending` (`{ opId, version, changes }`), `composing` (IME composition), `offline`, `halted`, `syncing`, `inFlight`, `deferredResponse`.
- **Server state**: `blocks`, `version` (SHA-256 content hash), `revision`, `_wp_mem_live_acks` (bounded FIFO window of size `ackWindow`), writer lock (`{ token, acquiredAt }`), logical clock `now` with `lockTtl`, and fine-grained PHP handler phases (`arrived`, expired-lock check/delete/add or CAS acquire, `critical_read`, `critical_write`, `release_lock`).
- **Transitions**: local edits (`ClientEdit`), IME `ComposeStart`/`ComposeEnd`, `GoOffline`/`ComeOnline`, `StartSyncGET`/`StartSyncPOST`, server execution steps (including `503 wp_mem_busy` retries), logical clock advancement past lock expiry (`AdvanceClock`), `NetworkDropReply`, and `ClientReceiveResponse`.

## Invariants checked

1. **`NoSilentServerWriteLoss` (safety)**: a server handler must never write `post_content` / `_wp_mem_live_acks` from a stale revision after another writer already committed a newer revision.
2. **`NoDualLockOwnership` & `NoWrongLockRelease` (safety)**: at most one server handler may hold the writer lock at a time (before expiry), and no handler may delete a lock owned by a different token.
3. **`NoOrphanedPendingOnComposingAck` (safety)**: a `200 { accepted: true }` response delivered while `composing === true` must not be discarded leaving `pending` orphaned and unreflected.
4. **`NoFalseConflictHalt` (safety)**: disjoint / conflict-free edits must never halt an editor with a conflict error.
5. **`NoTextDuplicationOrCorruption` (safety)**: client `inputs` and server `blocks` must never duplicate an already-committed edit or corrupt text.
6. **`HaltedDraftPreserved` (safety)**: when genuine overlapping edits conflict, the halted editor preserves its local draft without corrupting the server's committed text.
7. **`EventualConvergence` (liveness)**: from every reachable state, a finite sequence of progress transitions (ending composition, reconnecting, syncing, releasing locks) reaches a quiescent converged state where all non-halted editors match the server and no committed edits or intentional reverts are lost.

## Counterexamples found on the original protocol

1. **Composing mid-request early return (`src/admin/sharing-live.mjs:194`)**: returning early when `composing === true` discarded the delivered `accepted: true` response and left `pending` orphaned. Under `_wp_mem_live_acks` rollover, retrying the orphaned op returned `accepted: false` and re-merged against the pre-op base, duplicating text (`"Plan"` -> `"Team Team Plan!"`).
   - *Fix*: buffer responses received while `composing === true` in `deferredResponse` without mutating the active IME textarea, and flush synchronously on `compose(false)`.
2. **60-second non-atomic lock expiry (`includes/sharing-live.php:1439-1444`, `1490`)**: non-atomic `get_option` -> `delete_option` -> `add_option` allowed two concurrent writers breaking an expired lock to delete each other's fresh lock and enter the critical section together; an expired slow writer also overwrote newer committed content/acks and unconditionally deleted the active owner's lock in `finally`.
   - *Fix*: token-tagged lock values (`"<timestamp>:<token>"`), conditional SQL CAS (`UPDATE ... WHERE option_value = %s`) when replacing expired locks, pre-write ownership verification, and conditional lock release (`DELETE ... WHERE option_value = %s`). The live writer now uses `wp_mem_lock_acquire()` / `wp_mem_lock_renew()` / `wp_mem_lock_release()` from `includes/locks.php`.
3. **Content-hash ABA skip in `reflect()` (`src/admin/sharing-live.mjs:138`)**: because `version` is `sha256(post_content)`, if Client A's edit (`"Draft"` -> `"Edited"`) committed with a dropped reply and Client B reverted `"Edited"` back to `"Draft"`, Client A's retry received `{ version: v0, accepted: true }`. Because `data.version === snapshot.version`, `reflect()` skipped reconciliation and Client A silently clobbered Client B's revert back to `"Edited"` on the next sync.
   - *Fix*: reconcile in `reflect()` whenever `!snapshot || data.version !== snapshot.version || (data.accepted && sent)`.
4. **Bounded `_wp_mem_live_acks` window (`includes/sharing-live.php:1485`)**: the model explicitly verifies that retries after a genuine network-dropped reply are idempotent and converge cleanly whenever fewer than `ackWindow` (100 in production) commits intervene before retry, and reproduces the expected eviction boundary when `>= ackWindow` intervening commits evict an unacknowledged op.

## Scope & limitations

This model checker exhaustively checks the stated safety and reachability-of-convergence invariants across the modeled finite state space and bounds (2 editors, bounded edit plans, small `ackWindow`, discrete lock TTL). On the server, `wp_mem_lock_renew()` atomically verifies ownership and grants a fresh 60-second lease immediately before `wp_update_post()`, and `_wp_mem_live_acks` is re-read and merged after the save; the model assumes `wp_update_post()` itself completes within that freshly renewed 60-second lease because WordPress core's `wp_update_post()` does not issue a conditional `WHERE post_content = %s` SQL update. Passing verification proves the stated invariants hold within the modeled protocol and bounds; it does not prove product intent, browser-specific IME DOM quirks, or unmodeled infrastructure failures outside the state machine.

## Canonical lease lock model (#600)

`tests/formal/lock-model.mjs` is a bounded BFS checker for `includes/locks.php`. It models 2–3 actors, clock ticks / TTL expiry, crashes, malformed option rows, and reentrant acquisition. CI runs it through `node --test tests/formal-lock.test.mjs`.
