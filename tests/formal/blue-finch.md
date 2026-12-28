# Blue Finch Formal Model Specification

The model checker uses breadth-first search to explore bounded Blue Finch safety scenarios.

- `scripts/blue-finch/budget.ts` covers reservations, the $5 Vienna daily cap, the $5, $35 and $45 pilot ceilings, crash recovery and USD rounding.
- `scripts/blue-finch/scheduler.ts` covers concurrent visits, leases, uncertain writes and simulated mail delivery.
- `scripts/blue-finch/runtime.ts` covers GitHub issue filing, receipt reconciliation and recovery after a crash.

## Run the model checker

The standalone checker and its contract tests need only Node.js 22.18 or later. The full runtime suite also needs the dependencies and Chromium described in the [Blue Finch setup](../../scripts/blue-finch/README.md).

```sh
node tests/formal/blue-finch.mts
node --test tests/blue-finch-formal.test.mjs
npm --prefix scripts/blue-finch run formal
npm --prefix scripts/blue-finch test
```

## Rule for future changes

Keep the model and the contract checks in `tests/blue-finch-formal.test.mjs` aligned with changes to the pilot windows, scheduler and GitHub filing stages. Preserve all four guarantees.

1. **Never double-file a GitHub issue** (by symptom key or normalized title).
2. **Admit reservations only within both the $5 Vienna daily cap and the current pilot ceiling.**
3. **Never leak or lose a budget reservation** across crashes, restarts, or Vienna midnight rollovers (nor drop an `attempted=1` uncertain-write hold).
4. **Send at most one simulated message per scheduled visit.** Hold the profile for review if delivery was started and the receipt is missing when the visit is interrupted.

## Modeled State Machines & Verified Invariants

### 1. Budget Ledger (`BudgetLedger`)

The ledger tracks daily spending and holds, pauses, expiry, exhaustion and the last cost ID before each pilot. An explicit start after expiry advances the sequence by one stage. No stage can follow the company campaign. The accelerated workshop clock has no effect on these windows.

| Pilot | Real duration | Total cap |
| --- | --- | --- |
| 1 · Trial | 24 hours | $5 |
| 2 · Week | 168 hours | $35 |
| 3 · Company | 216 hours | $45 |

When a new pilot starts, earlier charges and holds from that Vienna day still count toward its daily cap. The checker explores reservations, settlements, rejections, lost responses, overages, crashes and midnight rollovers. The weekly and company ceiling checks start with five and seven fully spent days respectively, then explore the final $10 over three Vienna dates.

A separate SQLite test exercises the full nine-day window, which can span ten Vienna dates. Runtime tests cover the cutoff, schedule generation and read-only preflight.

The ledger checks five invariants.

- `DailyCapNeverExceeded`
- `PilotCapNeverExceeded`
- `NeverLoseReservation`
- `FloatRoundTripExact` covers all 5,000,001 daily microdollar values and boundary samples for all three ceilings.
- `OverageFailsClosed`

### 2. Lease Scheduler (`LeaseScheduler`)

- **State**: logical clock `now`, `enabled` flag, shifts `(id, actor, state, attempted, lease, savedOutcome, workerPhase)`.
- **Transitions**: `claim` (max 2 active, max 1 active/uncertain/login per actor; lossless actor-symmetry reduction across 3 actors), `beforeWrite`, `completeVisit`, `interruptWithEvidence`, `profileError` (`login` hold), `crashWorker`, `tickReclaim` (`lease <= now`), `release`, `pauseScheduler`/`resumeScheduler`, `advanceClock`.
- **Invariants verified exhaustively** (95,428 states, 456,535 transitions):
  - `MaxTwoConcurrentLeases`
  - `AtMostOneActiveOrHeldPerActor`
  - `UncertainWriteAlwaysHeld`
  - `NoConcurrentFollowUpAfterUncertainWrite`

In `LeaseScheduler(company-delivery)`, the first of two visits receives simulated mail. The checker separates the durable delivery claim, the WordPress record creation and the receipt. An interruption can happen between any two steps. A missing receipt holds the profile even when the employee made no writes. A late receipt preserves the hold. After review, the same person can take a new shift without replaying the old message.

The model checks `AtMostOneDeliveryPerVisit` and `UnconfirmedDeliveryAlwaysHeld`. A negative test enables an unsafe retry and expects a duplicate delivery. The SQLite scheduler tests also exercise repeated ticks, duplicate claims, conflicting receipts and restart after release.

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
