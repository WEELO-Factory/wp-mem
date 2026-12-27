# Blue Finch Formal Model Specification

Runnable exhaustive BFS model checker for the Blue Finch paid-run safety state machines:

- `scripts/blue-finch/budget.ts` — reservation ledger, Vienna daily cap ($5), 24-hour pilot ($5) and 168-hour week ($35) caps, crash persistence, and USD float round-tripping (`budget.ts:96,99`).
- `scripts/blue-finch/scheduler.ts` — 2-concurrent-visit lease scheduler, per-profile exclusion, lease expiry/reclaim, and `attempted=1 -> uncertain` write holds.
- `scripts/blue-finch/runtime.ts` — crash-resumable GitHub issue filing (`ready -> creating -> created -> placing -> backlog`) and external-receipt reconciliation (`runtime.ts:89-121`).

## Run the model checker

No external binaries or packages are required beyond Node.js (>= 22.18 / 24):

```sh
node tests/formal/blue-finch.mts
node --test tests/blue-finch-formal.test.mjs
npm --prefix scripts/blue-finch run formal
npm --prefix scripts/blue-finch test
```

## Rule for future changes

Any change to budget reservation/settlement (`budget.ts`), lease claim/expiry/write-fencing (`scheduler.ts`), or GitHub issue filing/placement (`runtime.ts`) must keep `node tests/formal/blue-finch.mts` passing against the three core safety properties:

1. **Never double-file a GitHub issue** (by symptom key or normalized title).
2. **Never exceed the daily ($5 Vienna day) or pilot/weekly ($5 / $35) spending cap**.
3. **Never leak or lose a budget reservation** across crashes, restarts, or Vienna midnight rollovers (nor drop an `attempted=1` uncertain-write hold).

## Modeled State Machines & Verified Invariants

### 1. Budget Ledger (`BudgetLedger`)

- **State**: current Vienna day `day`, active pilot window (`none`, Pilot 1 `$5`, or Pilot 2 `$35` with `baseline`, `expired`, `exhausted`), `costs` table rows `(id, day, reserved, actual | null)`, `pauses` set, and ghost liveness/overage flags.
- **Transitions**: `reserve(amount)` (using the exact `Math.round(remainingUsd * 1e6)` and `Math.round((pilot.limit - pilot.spent - pilot.held) * 1e6)` float round-trips from `budget.ts:96,99`), `settle(id, partial | full)`, `reject(id, 429)`, `httpError(id, 503)` (retains full reservation), duplicate `settle`/`reject` idempotency, `settleOverage(id, actual > reserved)`, `crashAndRestart` (drops all in-memory handles while SQLite rows persist), `viennaMidnight`, `expirePilot`, and `startWeekPilot(baseline = max(id))`.
- **Invariants verified exhaustively** across both `BudgetLedger(daily-and-pilot)` (61,717 states, 184,428 transitions) and `BudgetLedger(weekly-ceiling)` (18,254 states, 50,469 transitions):
  - `DailyCapNeverExceeded`
  - `PilotAndWeeklyCapNeverExceeded`
  - `NeverLoseReservation`
  - `FloatRoundTripExact` (plus exhaustive check of all 5,000,001 integers in `[0, 5_000_000]` for `budget.ts:96` and 920 boundary combinations up to `$35` for `budget.ts:99`: 0 mismatches)
  - `OverageFailsClosed`

### 2. Lease Scheduler (`LeaseScheduler`)

- **State**: logical clock `now`, `enabled` flag, shifts `(id, actor, state, attempted, lease, savedOutcome, workerPhase)`.
- **Transitions**: `claim` (max 2 active, max 1 active/uncertain/login per actor; lossless actor-symmetry reduction across 3 actors), `beforeWrite`, `completeVisit`, `interruptWithEvidence`, `profileError` (`login` hold), `crashWorker`, `tickReclaim` (`lease <= now`), `release`, `pauseScheduler`/`resumeScheduler`, `advanceClock`.
- **Invariants verified exhaustively** (95,428 states, 456,535 transitions):
  - `MaxTwoConcurrentLeases`
  - `AtMostOneActiveOrHeldPerActor`
  - `UncertainWriteAlwaysHeld`
  - `NoConcurrentFollowUpAfterUncertainWrite`

### 3. Crash-Resumable GitHub Issue Filing (`IssueFiling`)

- **State**: `canFile`, SQLite `jobs` `(key, rawTitle, normalizedTitle, stage, issueNumber, itemAdded, initialStatus, pc)`, external GitHub `issues` `(number, markerKey, normalizedTitle, state, visibleInList, titleEditedByHuman, itemAdded, boardStatus)`.
- **Transitions**: `record()`, `holdPublicReview`, `reconcileByMarker`, `markDuplicate`, `claimCreating`, crashes before/after `githubCreate` (with immediate or delayed list visibility), `recordCreateReceipt`, `trackerAdd`, crashes after `trackerAdd` / before `setBacklog` / after `setBacklog`, `markPlacing`, `trackerSetBacklog`, `commitBacklog`, plus external maintainer title edits, issue closes, and project triage moves to `in-progress`.
- **Invariants verified exhaustively** across `IssueFiling(single)` (179 states, 434 transitions) and `IssueFiling(multi)` (27 states, 49 transitions):
  - `NeverDoubleFileByKey`
  - `NeverDoubleFileByNormalizedTitle`
  - `NeverOverwriteHumanTriageAfterPlacing`
  - `NeverFileWhenPublicFilingDisabled`
  - `BacklogStageHasConfirmedIssueAndItem`

### 4. Coupled End-to-End Model (`CoupledBlueFinch`)

- Jointly explores concurrent visit leases, budget reservations/settlements/rejections/crashes, Vienna midnight rollovers, `attempted=1 -> uncertain` holds, observer reviews, and GitHub issue filing with delayed receipts (219,168 states, 814,120 transitions).
- Simultaneously verifies `NeverDoubleFileIssue`, `NeverExceedDailyOrPilotCap`, `NeverLoseReservationAcrossCrashOrMidnight`, and `MaxTwoLeasesAndUncertainWriteHeld`.

## Counterexamples Discovered

### 1. Double-filing across punctuation-variant titles during a delayed `creating` receipt (Fixed in `runtime.ts`)

- **Pre-fix invariant violated**: `NeverDoubleFileByNormalizedTitle` (4-step trace, 37 states explored).
- **Root cause**: `runtime.ts:55` and `runtime.ts:95` matched GitHub titles with `normalize(title)`, but `runtime.ts:58` checked pending SQLite `jobs` only with `title=? COLLATE NOCASE`. Two findings with distinct symptom keys and punctuation-variant titles (`"Search: hides project"` vs `"Search hides project"`) both entered `jobs` as `'ready'`. If Job 1 crashed after `tracker.create()` with a delayed receipt in `tracker.list()`, recovery threw on Job 1 (`'creating'`) and proceeded to file Job 2, creating two GitHub issues.
- **Minimal trace**:
  1. `INIT` (both `k1` and `k2` queued as `ready`)
  2. `claimCreating(k1)`
  3. `githubCreate(k1->#1,visible=false)` (lost response + delayed list visibility)
  4. `claimCreating(k2)`
  5. `githubCreate(k2->#2,visible=true)` -> **2 GitHub issues created for normalized title `'search hides project'`**
- **Fix**: `record()` now deduplicates pending `jobs` using `normalize(title)`, and `file()` also guards against sibling normalized-title jobs already in `'creating'` or already assigned an issue number. Covered by regression tests in `scripts/blue-finch/formal.test.ts`.

### 2. Non-atomic `beforeWrite()` under concurrent lease expiry (Fixed in `scheduler.ts`)

- **Pre-fix invariant violated**: `UncertainWriteAlwaysHeld` (5-step trace, 464 states explored).
- **Root cause**: `scheduler.ts:103-106` checked `state='active' AND lease>?` and ran `UPDATE shifts SET attempted=1 WHERE id=?` as two separate statements without checking `.changes`. If a concurrent `tick()` reclaimed the expired lease between those two statements while `attempted=0`, the shift closed as `'interrupted'` (not `'uncertain'`), and the unguarded `UPDATE` still succeeded and dispatched the write without holding the profile.
- **Minimal trace**:
  1. `claim(actor=0)->shift#1`
  2. `beforeWriteCheck(shift#1)`
  3. `advanceClock(t0->t1)`
  4. `tickReclaim(t=1)` (closes `shift#1` as `interrupted` while `attempted=0`)
  5. `beforeWriteUpdateAndDispatch(shift#1)` -> **write dispatched while `shift#1` is `interrupted` and unheld**
- **Fix**: `beforeWrite` now executes a single conditional SQLite `UPDATE shifts SET attempted=1 WHERE id=? AND state='active' AND lease>? AND EXISTS(SELECT 1 FROM control WHERE id=1 AND enabled=1)` and throws `'Paused or expired visit'` if `changes === 0`. Covered by a regression test in `scripts/blue-finch/formal.test.ts`.

### 3. Documented crash window between `tracker.add()` and `UPDATE stage='placing'` (`runtime.ts:113-119`)

- **Trace** (9 steps, 104 states explored): if the process crashes *after* `tracker.add(board, issue)` adds the issue to GitHub Project 1 and *before* `UPDATE jobs SET stage='placing', item=?, initial=?` commits, `job.stage` remains `'created'`. If a maintainer triages the item to `In Progress` before recovery runs, recovery observes `stage === 'created'` (not `'placing'`), records `initial = 'in-progress'`, and sets the status back to `Backlog`.
- **Why not changed**: GitHub Projects V2 items can receive a board-configured default status (such as `Todo`, as tested in `runtime.test.ts`) immediately on `addProjectV2ItemById`, so before `initial` is persisted, recovery cannot distinguish a board default from an early human triage without external project audit history. Once `stage='placing'` commits, `NeverOverwriteHumanTriageAfterPlacing` holds exhaustively across all subsequent crashes and retries.
