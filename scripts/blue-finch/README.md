# Blue Finch on macOS

A macOS LaunchAgent runs the [Blue Finch pilot](../../docs/continuous-dogfooding.md). It starts paused. Once enabled, the scheduler wakes each minute and gives someone a reason to return during their local workday. A timer check costs no model tokens.

| Person | Local time | Model |
| --- | --- | --- |
| Jo, participant support | Tokyo | [GPT-6.2 Sol](https://developers.openai.com/api/docs/models/gpt-6.2-sol) |
| Mina, operations manager | Vienna | [Claude Opus 5.5](https://platform.claude.com/docs/en/models/opus-5-5/overview) |
| Leo, publishing | Los Angeles | GPT-6.2 Sol |
| Sam, visiting instructor | Sydney | Claude Opus 5.5 |
| Alex, general manager | Toronto | GPT-6.2 Sol |
| Noor, programme manager | London | Claude Opus 5.5 |
| Kai, logistics | Singapore | Claude Opus 5.5 |
| Bea, bookings | São Paulo | GPT-6.2 Sol |
| Omar, venues | Dubai | GPT-6.2 Sol |
| Tess, curriculum | Melbourne | Claude Opus 5.5 |
| Inez, accessibility | Mexico City | GPT-6.2 Sol |
| Remy, handbook editor | Paris | Claude Opus 5.5 |
| Observer | After each visit | [GPT-6.3 Astra](https://developers.openai.com/api/docs/models/gpt-6.3-astra) |

[The routing table](models.ts) fixes each identity to one model. Both providers receive the same action schema through [OpenAI Responses](https://developers.openai.com/api/docs/guides/structured-outputs) and [Anthropic Messages](https://platform.claude.com/docs/en/build-with-claude/structured-outputs). A provider failure interrupts the visit.

## Twelve people at 10× speed

The original trial and follow-up week use the first four people and real time. The optional third run adds eight Editors. Mina manages Jo, Kai, Bea and Omar. Noor manages Leo, Sam, Tess, Inez and Remy. Both managers report to Alex. Sam stays a read-only instructor. The observer has no site account.

One company hour takes six real minutes. A company day takes 144 minutes. The campaign covers 90 company days in nine real days. Pausing leaves both clocks running. Restarting never replays missed work.

The [scheduler](scheduler.ts) spends the shared budget across the real day. On weekdays anyone working from 09:00 to 17:00 in their local company time can return. The [rotation](company.ts) also gives two people a one-hour opportunity each company day, including weekends. Only a visit in its original rotation window can deliver the associated fictional customer message. The times under `status.today` show those opportunities. The ledger records which visits actually ran.

Before spending a turn, the service uses an eligible signed-in profile to read shared Tasks and Email. This check uses GET requests, cannot sign in again and makes no model call. After an idle check the scheduler normally waits six real minutes to check again. An eligible rotation with enough budget can prompt an earlier check. If the check fails, only a current rotation window can start automatically.

The [choice](dispatch.ts) uses only the type of work waiting for each person. A direct handoff, a blocker for a manager, a new assignment, unanswered mail and unfinished work all carry weight. Time since the last visit also counts. Every fourth turn gives the longest-waiting eligible teammate priority if they have waited six company days.

An automatic visit requires at least one company hour since the previous start and a new local date for the selected person. A return outside the rotation uses the current workshop and the employee’s role, without creating an extra customer message. The employee starts at Home in their own profile and must discover and respond to work independently. Only the visit supplies evidence for the journal. Manual requests keep their own goals and remain subject to the budget, profile holds and cutoff.

The directory, goals and visit notes give each person a role and some history. They choose their own actions and discover colleagues’ work in wp-mem. For example, a venue might move a class upstairs during a lift outage. Omar can negotiate a change, ask Inez to check access or leave a decision for Mina. Later shifts have to find what happened. WordPress keeps real timestamps. Team members write the company date and time zone on commitments.

### Assignments and handoffs

Provide one shared internal **Tasks** database. Use the record title for the assignment. Create **Owner** (`owner`, person), **Status** (`status`, status with Open, Accepted, Blocked, In review and Done), **Due date** (`due_date`, date), **Outcome** (`outcome`, text) and **Evidence** (`evidence`, text). Give the first assignments to the general manager and the two managers. They decide what to delegate and to whom.

At the start of each company shift the runner reads Tasks and Email as the signed-in employee, independently of saved filters. Open assignments survive shift changes and missed visits. The employee gets counts, their own notes and one objective. The runner prioritizes responding to an assignment, delegating missing work, replying to a waiting correspondent and delivering accepted work, in that order. With empty queues, the person gets a role-specific deliverable such as a materials checklist. The person decides what to write. The runner withholds task details and links so the employee can find them through wp-mem. An incomplete inventory, a changed schema or more than 1,000 rows per table leaves the review unverified.

After five actions, two ineffective attempts at the same gesture or an early attempt to finish, the runner can open a missed task in the reader. It leaves unrelated assignments alone during a reply or after a verified step. It checks ownership and revision again, avoids active edits and counts the shortcut against the existing action limit. Only a matching reader view with visible properties counts as opened. A shortcut and a natural discovery are recorded separately. Opening Email shows that the employee visited the table. The unanswered count matches the thread title and correspondent. The runner counts a reply only after reading back the same revision and message from the sender in a waiting thread. Neither event proves that a person understood the message.

Owners save **Accepted**, explain a blocker in Evidence with **Blocked**, or challenge the request with **In review** and an explanation. When someone changes a task before the owner opens it, the runner checks that it is still open and assigned to that owner. To confirm an existing response, the owner reviews the latest version, opens **Edit properties** and saves without changes. Editing just the deadline or title does not count.

The runner checks each Tasks save by reading the revision and editor again. When another edit supersedes a save, the runner continues checking the remaining tasks. The journal distinguishes verified task saves, other writes the server accepted and attempts without confirmation.

The runner rechecks an assignment when the owner returns to it. If it missed an intervening revision on an open task, editing a deadline or title cannot confirm the revised assignment. The journal still counts earlier verified saves and shows **awaiting response** until the owner answers the latest version.

Once the runner verifies completion, a later save preserves it while the shared task has the same owner, **Done** status and unchanged Evidence. Reopening the task requires a fresh response.

Sam gives a private response in the closing note. This leaves shared status unchanged. The journal separates the actor’s requested outcome from the recorded result. A verified acceptance, challenge, delegation or new Evidence saved by the owner on an accepted assignment counts as **progressed**. Only a verified reply can complete a reply objective. A separate note or reply cannot fulfill an assignment. A confirmed blocker counts as **blocked**. Task completion still needs a verified Done save. For ordinary drafts the journal distinguishes an HTTP acknowledgment from a task readback. On the next visit the runner recalculates the objective from current records. A changed assignment needs a fresh response before delegation.

Alex must pass work to both managers. Each manager chooses one or more direct reports. For each handoff the manager saves a shared **Open** task with an owner, deadline and a concrete outcome beginning with the parent's `BF-` reference and a space. The recipient has to open and respond to that task independently. Completion requires an accepted task, a verified **Done** save with evidence and the required delegation links. The runner verifies these actions. People still need to judge the result.

In the local journal, choose **Assignments and handoffs** or **Task shortcuts**. Search a child task’s reference to follow it from delegation to the recipient’s next visits. The observer keeps references out of public reports. A shortcut alone does not establish a product problem.

### Simulated email

Provide one shared, internal **Email** table. Use the record title for the thread and create four required text fields named **Subject**, **From address**, **To address** and **Body** with IDs `subject`, `from`, `to` and `body`. Everyone on the team can read this table. It has no mail transport or per-recipient privacy.

The scheduler can add up to 45 incoming messages across 15 workshops using wp-mem’s existing record endpoint. The employee must find the message and use **New record** in the UI for each reply. A reply uses the same thread title, the author’s own address and one recipient. Only directory addresses at `bfw.invalid` and the fictional participant, venue and supplier at `guest.invalid` are accepted. The table sends no email. The model providers can see synthetic messages during visits and review.

The local journal distinguishes a delivery from an employee save. An interrupted delivery without a receipt holds that profile for inspection. Check the thread before releasing it. A delivered message alone gives no evidence that anyone read it.

## Operate the installed service

Use `~/bin/blue-finch` in the logged-in macOS user session.

| Command | Effect |
| --- | --- |
| `status` | Read the heartbeat, last completed visit, holds, local schedules, spending reservations, pending reviews and issue placements. |
| `doctor` | Check the current roster, dedicated model keys, repository access, filing mode and the organization's Backlog option. Before the company run, this checks the original four accounts. Reads provider metadata only. |
| `doctor company` | Run the same checks for all twelve accounts before starting the company run. This explicit roster check needs no ledger. |
| `probe` | While paused, reopen each current profile, sign in if necessary and verify its identity, role and viewport. Discard screenshots locally. |
| `probe company` | Check all twelve identities against Tasks and the shared Email database. Show assignment counts without opening tasks, saving responses or using paid models. |
| `pilot` | Start a single 24-hour trial after preflight. The cutoff and cost baseline survive restarts. A nearby in-shift visit may start early and counts as its original slot. |
| `week` | After the first trial stops, start the single authorized 168-hour follow-up. Keep the same people, workspace, evidence and issue index. |
| `company` | After the follow-up week and separate approval, check the twelve profiles and mailbox, then start the one-time nine-day run. |
| `journal` | Refresh the local Git journal from the ledger while idle. This makes no model or GitHub calls. |
| `report` | Show the trial window, estimated charges, unsettled reservations, per-model calls, visits and findings. Timestamps are UTC unless marked as local. |
| `resume` | Run doctor and enable paid visits and automatic issue filing only if every check succeeds. |
| `pause` | Stop new work. An in-flight API call may finish. The next browser action or reporting step checks the pause flag. |
| `once jo < goal.txt` | Queue one private, single-line goal while enabled. Use a first name from the current roster in lowercase. |
| `observe < visit.json` | Queue a redacted [visit record](visit.ts) from an external driver. Reuse an ID only with identical evidence. |
| `retry` | Check queued reviews on the next active tick, including after a credit top-up. This never repeats a browser visit. |
| `release ID` | After checking a possible save or fixing authentication, release the affected person for future work. |

Standalone `doctor` reads the roster without creating a ledger or new SQLite files. While the service runs it reads committed changes in the write-ahead log. After a clean shutdown it reads the database alone. If the log and shared-memory index are incomplete, check the service and retry. Leave the SQLite files together.

**Activation.** Keep both model keys in the login Keychain under service `wp-mem.blue-finch.models`. Use the separate accounts `openai` and `anthropic`. Supply each key through a secure input file descriptor to `~/bin/blue-finch key openai` or `~/bin/blue-finch key anthropic` while paused. The command rejects interactive terminal input. Keep keys out of chat, environment variables, command arguments, logs and source control. The model client ignores any personal API keys in the shell.

For an [organization-wide Anthropic key](https://platform.claude.com/docs/en/manage-claude/api-keys), put the selected workspace ID in `~/Library/Application Support/Blue Finch/anthropic-workspace` with mode 0600. Both Claude model checks and generation use this billing selection. A workspace-scoped key can omit the file.

Run `doctor` and `probe` before the original trials. Use `doctor company` and `probe company` to prepare all twelve profiles. **The pilot, week, company and resume commands permit real work on Blue Finch, paid API calls and GitHub writes.** Pausing or resuming preserves the original deadline. Each window can start only once. Jo starts with a replay-access question. In the follow-up week, the team maintains shared knowledge and prepares an instructor brief. Colleagues discover handoffs in wp-mem. Only that person's last six notes accompany a visit.

## Spending and recovery

The [SQLite ledger](budget.ts) enforces a combined **US$5 per Vienna calendar day** for all actors and the observer. It reserves an upper estimate before each generation in a write transaction. The reservation includes a conservative text estimate, viewport allowance, cache writes and the full output limit. A receipt replaces the reservation with an estimate from reported usage. The ledger ignores cache discounts, so actual spend can be lower. A timeout, crash or unusable receipt leaves the full reservation in place for the day. If the next request cannot fit, paid work pauses until Vienna midnight. No catch-up burst follows.

The first 24-hour trial has a second limit of **US$5 for the entire run**. At midnight the pilot's remaining funds carry over without replenishment. For the period total, use `budget.pilot.spent` and `budget.pilot.held` from `report`. The top-level budget values are for the current Vienna day.

The follow-up week has a **US$35 total cap**. The optional company run has a **US$45 total cap** and the same **US$5 per real Vienna calendar day** limit. Earlier usage on the start date still counts toward the daily ceiling. Neither the accelerated clock nor a restart replenishes funds. The current report counts new issues, findings, visits and costs for the latest period. The journal spans all periods.

Company scheduling counts estimates and open reservations against the fraction of the Vienna day elapsed, including partial pilot days and clock changes. Routine work can start up to $0.15 ahead of that pace. A verified delegation still waiting for its recipient can go up to $0.60 ahead. These allowances only affect timing. Each model call still needs its full reservation. New automatic visits wait while a review is pending or less than $0.60 remains today. They stop when less than $1.40 remains in the campaign or the final 15 real minutes begin, leaving room for review. Actual charges and provider delays can vary.

Astra still reviews every recorded visit, including interruptions. It receives the complete latest evidence and the open and closed issue index. Earlier context has a 10,000-byte limit. Direct handoffs get first choice, then recent visits. Older step descriptions can be shortened while retaining their original positions. Full evidence stays in the private ledger.

## Team journal

From the plugin checkout, open the local `blue-finch/Journal.html` in a browser and reload for the latest visits. Search goal text, notes, controls and issue numbers. Select a person, Vienna date or outcome. The numbered steps correspond to the local evidence references in GitHub. Links to earlier work use matching saved titles and a subsequent reader view. These are clues to handoffs, not proof that the next person understood the work.

The same folder contains a readable `README.md` and one structured record per visit in `visits.jsonl`. Those files and the HTML page are generated. Keep manual notes in separate files. The export excludes screenshots, raw page bodies, credential data, typed action payloads and private finding details. Visible titles, synthetic end-of-visit notes and GitHub issue summaries still make this a private record.

The folder is a linked worktree of the wp-mem repository on the local orphan branch `blue-finch/journal`. Its absolute path is configured in the private application directory's `journal-root` file. The parent checkout excludes the nested worktree in its local Git exclude file. The agent commits its three files after a visit or reporting change, without pushing. See the commit history with `git -C blue-finch log` from the plugin root.

If `journalExport.failed` is set, check the worktree path, branch, Git identity and uncommitted edits to the three generated files. The service preserves the SQLite records and retries. Use `~/bin/blue-finch journal` to rebuild from the full local history once the checkout is ready. A project branch switch or a change to the files under `scripts/blue-finch` does not replace the installed service.

The report separates usage receipts from explicit request rejections. An OpenAI credit rejection defers Sol users and Astra. Opus users can continue, and their evidence waits in SQLite. The service retries queued reviews after 30 minutes. Check `openaiCreditRetry` for the next attempt. An affected actor can still visit within the original shift window after credit returns. A metadata check in `doctor` verifies access to the named models but cannot confirm the account has credit for generation.

This is a local limit on this runtime's estimated standard-tier charges. It cannot enforce an account-wide invoice ceiling. Review [OpenAI pricing](https://developers.openai.com/api/docs/pricing/) and [Anthropic pricing](https://platform.claude.com/docs/en/about-claude/pricing) when models, rates or service tiers change. The estimates assume the fixed 1180 × 840 viewport and no paid tools.

The [scheduler](scheduler.ts) admits at most two visits at once and one per profile. It uses a 15-minute lease, a maximum of 25 actions or eight minutes and a durable marker before workspace writes. After a crash it checks for saved evidence and holds uncertain writes. Verification challenges hold only that account. The service retries failed reporting after 15 minutes. A heartbeat older than three minutes outside an active visit is flagged on status. The service needs a logged-in macOS session and an accessible Keychain. It runs `caffeinate -i` only while enabled. A reboot still requires user login.

## Workspace boundaries

Store the workspace’s HTTPS origin in `~/Library/Application Support/Blue Finch/site-origin` with mode 0600. Use a single line such as `https://workshops.example.org`, without a trailing slash, path or credentials. The [profile helper](profile.ts) uses one persistent Chromium directory per person and looks up passwords in Keychain under `wp-mem.<hostname>`. Missing configuration prevents enrollment. The offline tests use a reserved test domain. Enrollment lives in a user-only `accounts.json` outside the repository. Use one lowercase first name per person and supply their verified numeric site user ID, login and email. The helper checks the workspace origin, ID and editing capability before handing over. Sign-in screens stay outside model input and the evidence log.

During a visit the actor sees the current screen, a short history of actions and results, and the number of actions remaining. Both models can activate a visible button, fill a text field or date, or select a unique option by label. The driver binds each choice to a single screen and rechecks the element and route before acting. The same browser and network restrictions apply to coordinates and named controls.

Two unchanged attempts prompt a different approach. The driver suppresses a third identical gesture, including a click on the same named control with a new screen ID. A changed viewport lets genuine scrolling continue. Waits remain available for slow saves. The driver holds off on shortcuts during a write or its readback. A rejected or superseded save stays in the journal and the employee can resume looking for work. The driver never retries the save automatically. An early deferral before any attempted save gets one reminder to take a smaller step or describe the blocker. These interventions count against the existing action limit.

The history includes the actor's recent typing and is discarded when the visit ends. Separately, the observer receives filtered on-screen text and gesture descriptions. The reader can announce and end the enrolled editor's own viewing session. Editing presence and changes to sharing permissions remain blocked.

The [browser driver](browser.ts) allows workspace reading, personal navigation settings, Quick capture, internal database work and draft or private document creation through the supported workspace endpoints. Quick capture checks for matches as an editor types. The driver treats that lookup as a read and checks the account again before saving. For new databases and records, it accepts [`private` or `workspace` visibility](../../docs/databases.md#who-can-read-a-new-database-or-record) and preserves the workspace default for older clients that omit it.

WordPress can send a record update as a POST with a PATCH override. The driver accepts that form only for versioned updates to records in the verified Tasks database. The usual identity and field checks still apply.

The visiting instructor can read shared entries but cannot write. The pilot blocks public publishing, administration, deletion, invitations and outside navigation. Actors use Quick capture and database records for writing because native editor frames and unsupported write paths can stop a visit. These restrictions are part of the pilot and must be excluded from product findings. Use only synthetic workshop information. Text and screenshot filters cannot identify all private content.

## GitHub reporting

Find pilot reports under [blue-finch](https://github.com/WEELO-Factory/wp-mem/labels/blue-finch). The publisher resolves the repository label before filing and includes its ID in the issue creation request. If the receipt is lost, it verifies the label before project placement.

The [observer](observer.ts) sees redacted evidence from the current visit, up to ten earlier visits and filtered issue titles. The [publisher](runtime.ts) files actionable, distinct findings in [WEELO-Factory/wp-mem](https://github.com/WEELO-Factory/wp-mem/issues), adds each to [organization project 1](https://github.com/orgs/WEELO-Factory/projects/1) and reads back Status after selecting Backlog. It uses the operator’s GitHub CLI login. The service needs both repository and [project access](https://docs.github.com/en/issues/planning-and-tracking-with-projects/automating-your-project/using-the-api-to-manage-projects).

- `unreviewed` contains saved visits awaiting Astra.
- `public-review` holds a reviewed report locally when the target is public and the operator has not approved automatic publication. Visits and reviews continue. Public filing requires the exact GitHub repository node ID in the private application directory's `public-issue-repo` file at service startup. Approval applies to future findings. Held reports stay local for individual review.
- `attention` flags sensitive or unsupported evidence for private inspection and closed matches for regression review.
- `creating` means the issue receipt is uncertain. Retry searches for the embedded marker. If none appears, inspect GitHub before any manual recovery.
- `created` and `placing` have a known issue. Retry resumes project placement. An unexpected status change during recovery requires manual inspection.
- `backlog` records verified placement. The publisher leaves subsequent maintainer changes alone.

## Test or update the installed copy

Use Node.js 24.12 or newer, npm and GitHub CLI. From this directory, run the following.

```sh
npm ci --ignore-scripts
npx playwright install chromium --only-shell
npm run check
npm test
```

Tests use isolated databases, offline Chromium, fake model responses and a fake tracker. To update a local installation, pause the service and wait for any active visits to end, then run `node install.mjs`. The [installer](install.mjs) stages a content-addressed release under `~/Library/Application Support/Blue Finch/releases`, installs locked production dependencies, writes the launcher and loads `~/Library/LaunchAgents/com.p3ob7o.blue-finch.plist`. The private application directory also holds the browser profiles, `observer.sqlite` and `service.log`. Changing branches in the plugin checkout cannot change an installed release. The service starts paused after installation. Run the preflight checks before resuming.
