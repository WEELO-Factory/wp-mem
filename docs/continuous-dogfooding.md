# Blue Finch Workshops uses wp-mem across time zones

The [operator guide](../scripts/blue-finch/README.md#twelve-people-at-10-speed) covers the optional twelve-person run, its accelerated clock and the shared Email database. The original four-person plan follows.

**Pilot plan · 18 December 2026**

Blue Finch Workshops is a fictional workshop company. Its four team members will share one persistent WordPress installation. They plan the next workshop, maintain the handbook, agree on policy internally and publish guidance for participants. Keep the workspace across releases, including stale instructions, abandoned drafts and unfinished work.

**The unit of observation is a handoff.** When support in Tokyo comes back tomorrow, can they answer a customer using what their teammates changed while they were asleep? A task marked Done is only one part of the evidence.

## Connecting the team

On 18 December, the team tested three Editors and a Subscriber in separate WordPress.com accounts. Only the Editors saw the New page control. The observer has no site account. The separate local trial below used synthetic content.

The team reopened the four Chromium profiles in reverse order to check that each retained the correct identity, role, time zone and viewport. Keep sign-in and verification messages outside model input. The [operator guide](../scripts/blue-finch/README.md) explains how to check the profiles and keep the service paused during setup.

The pilot driver blocks public publishing. For a separate publication test, check the guide and the private decision in a signed-out browser.

## A workday I tried locally on December 17

A workshop recording is available for seven days. From January, that changes to fourteen. Someone who registered in December for a January session needs the right answer. There is also an internal process for exceptions that participants should never see.

| Person | What happened in wp-mem |
| --- | --- |
| Jo Park · Tokyo · support | Used Quick capture to [assign the guide update to Mina](continuous-dogfooding/team/assigned.png) in Team tasks, due December 21. |
| Mina Beck · Vienna · operations | Found the task on the team board, moved it to In progress, edited the existing [Workshop recordings entry](continuous-dogfooding/team/knowledge.png) in Team knowledge, and published a [private decision post](continuous-dogfooding/team/internal.png) with the exception process. Reassigned the task to Leo. |
| Leo Chen · Los Angeles · publishing | Read the decision and the revised handbook, wrote a separate [public participant guide](continuous-dogfooding/team/public.png) in the block editor, and marked the task Done. Jo could see its completion on returning. |
| Sam Ellis · Sydney · visiting instructor | As a Subscriber without special grants, Sam could read the guide and got a 404 for the private decision. A signed-out visitor got the same results. The guide gave both time limits and omitted the internal routing detail. |

I operated the four accounts in separate Chromium sessions with their respective time zones and used a fifth, signed-out session. This was a compressed handoff on [c5e6d3d](https://github.com/WEELO-Factory/wp-mem/commit/c5e6d3d5e7312c66e7ad49649f83dd26503a5bf2), WordPress 7.2 and SQLite. I used the [local installer](../tests/e2e/setup.mjs), seeded the accounts and databases, did the work through the browser at 1180 × 840 and checked the resulting publication states and permalinks. All content was synthetic. Public meant readable signed out on localhost. No autonomous service ran and no GitHub issues were filed.

### Improvement candidate — Help people notice new assignments when they return

[The Inbox was empty](continuous-dogfooding/team/inbox.png) when Jo assigned the task to Mina, when Mina handed it to Leo, and when Jo assigned Mina a different task at creation with New record. Reloading did not surface the assignments. Mina could find assigned work via [My open items](continuous-dogfooding/team/my-work.png). A colleague relying on Inbox would have to remember to check there too.

An explicit @mention in the private discussion did arrive. The same message was dated December 18 [in Tokyo](continuous-dogfooding/team/tokyo.png) and December 17 [in Vienna](continuous-dogfooding/team/vienna.png). In a longer trial, watch whether people repeat assignments as mentions or start missing deadlines. The [existing Inbox feature](https://github.com/WEELO-Factory/wp-mem/issues/68) covers mentions and replies. The trial checked immediate Inbox behavior only. [WP-Cron was disabled](https://github.com/WEELO-Factory/wp-mem/blob/c5e6d3d5e7312c66e7ad49649f83dd26503a5bf2/tests/e2e/wordpress/config.php#L18) and mail was captured locally.

## How to keep the team working 24/7

Schedule people in local time. Their work windows overlap around the clock. Use IANA time zones for both the schedule and the browser so daylight saving changes follow each person. Store the event time in UTC and keep the original local date for promises such as “by Friday”.

| Account | Model | Typical local hours | Ongoing responsibility |
| --- | --- | --- | --- |
| Jo · Editor · Asia/Tokyo | GPT-6.2 Sol | 09:00–18:00 | Answer participant questions, capture requests, update bookings and chase unresolved commitments. |
| Mina · Editor · Europe/Vienna | Claude Opus 5.5 | 09:00–18:00 | Plan upcoming sessions, reconcile conflicting instructions, review the knowledge database and record internal decisions. |
| Leo · Editor · America/Los_Angeles | GPT-6.2 Sol | 08:00–18:00 | Turn approved decisions into public guides, maintain older pages, coordinate reviews and correct mistakes. |
| Sam · Subscriber · Australia/Sydney | Claude Opus 5.5 | Around workshops, often on weekends | Return via old links, review an explicitly shared brief when invited, and ask for missing details. |

The usual Jo → Mina → Leo → Sam handoff switches model families at every step. Keep assignments fixed as each person develops habits. [GPT-6.3 Astra](https://developers.openai.com/api/docs/models/gpt-6.3-astra) observes all four and has no site identity.

Keep a weekend duty rotation and a lighter stream of weekend workshops and support requests. Stagger visits within a shift and allow overlap. Let people leave a draft open, get interrupted, come back on a phone or wait for a reply. Rotate in a newcomer occasionally. A second installation is useful for a separate organization with different habits, or for replaying a risky change on a copy. Keep the core team together.

Give Sam only the [specific grants](https://github.com/WEELO-Factory/wp-mem/blob/c5e6d3d5e7312c66e7ad49649f83dd26503a5bf2/includes/sharing.php#L446-L452) the team actually issues. Editors can read one another’s private documents. See [workspace access](wp-admin.md#publishing-and-access) and [WordPress roles](https://wordpress.org/documentation/article/roles-and-capabilities/).

### Give people decisions to make

Introduce outside events to the person who would learn of them. Everyone else has to find out through wp-mem. The scheduler must never silently pass the correct answer to the next person.

- **Today** give Jo a customer question. Let Jo choose whether to answer, open a task, ask a colleague or defer. Give Mina her normal planning responsibility. If the task is overlooked, it stays overlooked.
- **Tomorrow** give Jo another customer with a booking on the other side of the cutoff. Check the answer against the booking, handbook and public page. If the guide is wrong, let the complaint trigger a correction.
- **Next week** Sam finds an older instructor brief that still promises seven days. Can the team locate the source of the conflict, agree on the rule and update the right copies? Does an old public link still work?
- **Next month** a new organizer takes over the next event. Can they recover why the policy changed, reuse a project plan and distinguish current guidance from history?

Here is the entire first message Jo might receive.

> I registered in December for your January 8 workshop. My confirmation says I only get a week to watch the replay, but my colleague says I get two. I’ll be away for ten days. Will I still be able to watch it when I get back?

Give each person a short private journal of commitments, remembered places, people and unfinished business. Preserve habits and deliberately saved bookmarks. Let incidental details fade. Keep exact record IDs, ideal paths, other people's journals and the observer's findings out of the brief. If Jo starts putting the project name in every task title, record what made that extra work worthwhile.

## Another workday — Two projects need the same thing

Imagine the workshop van has been delayed. Move the chair pickup to Monday. The dinner still needs its chairs on Friday.

I used Quick capture to create a “Pick up chairs” task in both Workshop logistics and Community dinner. Both were due Friday and still marked To do. When I returned and searched for “chairs”, the two task rows had identical visible text and identical accessible names. I opened the first and got Community dinner. I repeated the search and opened the second to confirm it was the workshop task.

| [Search results](continuous-dogfooding/search-390.png) | [First result](continuous-dogfooding/dinner.png) | [Second result](continuous-dogfooding/workshop.png) |
| --- | --- | --- |
| <img src="continuous-dogfooding/search-390.png" width="230" alt="Two identical Pick up chairs results"> | <img src="continuous-dogfooding/dinner.png" width="230" alt="The first task belongs to Community dinner"> | <img src="continuous-dogfooding/workshop.png" width="230" alt="The second task belongs to Workshop logistics"> |

The same ambiguity appeared [on desktop](continuous-dogfooding/search-1440.png). A useful outcome would be choosing the right task before opening it, including with a screen reader. The [search response](https://github.com/WEELO-Factory/wp-mem/blob/c5e6d3d5e7312c66e7ad49649f83dd26503a5bf2/includes/commands.php#L638-L648) already supplies the database name. The [result row](https://github.com/WEELO-Factory/wp-mem/blob/c5e6d3d5e7312c66e7ad49649f83dd26503a5bf2/src/admin/commands.jsx#L279-L288) displays the title and snippet. Related feature [#35](https://github.com/WEELO-Factory/wp-mem/issues/35).

I constructed this search example separately on the same local build at 390 × 844 and 1440 × 1000. Both browser profiles retained their logins on reopening. The longer trial can measure how often this ambiguity costs someone a wrong turn.

## Run the team on macOS

The [installed runtime and operator guide](../scripts/blue-finch/README.md) cover setup, commands and recovery. The [installer](../scripts/blue-finch/install.mjs) pins the code outside the checkout. The package is [excluded from plugin deployment](../.deployignore#L6-L7). A user [LaunchAgent](https://developer.apple.com/library/archive/documentation/MacOSX/Conceptual/BPSystemStartup/Chapters/CreatingLaunchdJobs.html) checks for work every minute. It leaves the existing WordPress cron job alone.

### A visit from start to finish

1. **Schedule a reason to return.** The [calendar](../scripts/blue-finch/calendar.ts) varies local start times and gives people recurring responsibilities. The scheduler claims each shift once in SQLite, limits concurrent visits to two and skips stale visits on restart.
2. **Confirm the account.** The [login helper](../scripts/blue-finch/profile.ts) opens a persistent profile for the right time zone. Before any viewport reaches a model, verify the Blue Finch origin, [site-local user ID](https://github.com/WEELO-Factory/wp-mem/blob/c5e6d3d5e7312c66e7ad49649f83dd26503a5bf2/includes/entry.php#L156-L167) and role. A verification challenge holds that person.
3. **Let the person choose the route.** Give [GPT-6.2 Sol](https://developers.openai.com/api/docs/models/gpt-6.2-sol) and [Claude Opus 5.5](https://platform.claude.com/docs/en/models/opus-5-5/overview) the same choices. Both receive a redacted viewport, their own brief, commitments and recent steps. The driver performs one action at a time. Let the person finish, defer or stop at a blocker.
4. **Keep the browser contained.** The [driver](../scripts/blue-finch/browser.ts) enforces site and action restrictions. The model gets no shell, arbitrary JavaScript, WordPress API, GitHub token or mailbox. Use only synthetic content. Treat shared database entries as potentially readable by Sam. Keep private decisions separate.
5. **Leave evidence.** The person's journal records their own commitments. Team members learn about changes through the product. A separate evidence record contains the goal, workspace asset version, actions, results and UTC completion time. A crash during a possible write holds that profile for inspection.
6. **Review every visit.** [Astra](../scripts/blue-finch/observer.ts) sees redacted evidence from this visit, up to ten earlier visits and existing issue titles. The observer can connect handoffs but cannot change the site or coach the team. Only the publisher can write to GitHub.

### First pilot

Run the installed checks and enable the team once both provider keys are available. The [visit loop](../scripts/blue-finch/visit.ts) limits each person to 25 actions or eight minutes.

Run three visits in sequence. Give Jo the replay question above. Give Mina an ordinary planning morning, with no hint about a task or a link to it. Then let Jo return to answer the participant. Does the answer distinguish the workshop date from the registration date? Can the observer trace the answer back to what each person actually saw?

Then add Leo’s guide and Sam’s return through an old link. File findings from the first visit. Over 72 hours, test a service restart during unfinished work, verify identities on return and count duplicates. Assess findings and cost after two weeks.

**Pilot spending limit.** The [daily budget](../scripts/blue-finch/budget.ts) is US$5 total across visits and observation. It resets at midnight in Vienna. Each generation reserves estimated cost before sending anything. When the next request cannot fit, paid work pauses. Compare the conservative ledger with actual provider charges over the first 20 visits.

**Operations.** A user LaunchAgent needs a logged-in session. While enabled the scheduler inhibits idle system sleep without changing the Mac's energy settings. A reboot still requires user login. The status command exposes the heartbeat, profile holds, spending reservations, pending reviews and issue placements. An independent monitor could detect a machine outage while the host is offline.

**Verification.** All four persistent profiles passed the live read-only probe. The service restarted paused and recorded a new heartbeat. In a separate smoke test, Sol and Opus each read a synthetic recordings page and returned a valid completion action. Astra reviewed both visits and reported no findings. The publisher was disconnected for that test. GitHub CLI confirmed permission to update the organization project and the publisher read back Backlog on an existing wp-mem issue. Full autonomous visits, live issue creation and unattended operation over multiple days still need verification.

## Turn observations into GitHub issues

Astra reviews every visit as it ends, including interruptions with usable evidence. A failed handoff may only become visible when a colleague returns. Count opportunities as well as failures. A misclick by the automation, a slow model response or an interrupted run is weak evidence. If everyone keeps lists in ordinary pages, investigate what they needed and whether they ever saw the database option.

| Observation | What to do |
| --- | --- |
| Saved work disappears, an action fails, or the wrong person can read something | Verify independently with the same permissions and build. Escalate suspected exposure or data loss privately as soon as observed. |
| Someone takes a detour, gives up, makes a duplicate or invents a workaround | Look for a second independent occurrence or a directly demonstrable obstacle, such as the two identical rows above. Describe the missed goal and the extra work. |
| An agent offers an opinion with no supporting behavior | Keep it in the notes. No issue. |

Each distinct, supported finding goes straight to [WEELO-Factory/wp-mem](https://github.com/WEELO-Factory/wp-mem/issues) and then into **Backlog** on the [organization’s wp-mem roadmap](https://github.com/orgs/WEELO-Factory/projects/1). There is no daily issue quota. State that the observation came from simulated usage. Describe the goal, steps, observed behavior, impact and desired outcome. Cite the local evidence by visit and step. Keep raw screenshots, private material and suspected exposure out of GitHub.

The [publisher](../scripts/blue-finch/runtime.ts) checks open and closed issues. It stores a stable symptom key locally and embeds its hash in an HTML comment. It records repeats locally and flags closed matches for regression review. After a lost creation response it looks for the marker before proceeding. An unresolved creation waits for reconciliation. The local issue receipt survives a project failure, so retrying can finish placement without filing again.

The publisher uses GitHub CLI through the logged-in account. [GitHub Projects](https://docs.github.com/en/issues/planning-and-tracking-with-projects/automating-your-project/using-the-api-to-manage-projects) requires project access in addition to repository access. The publisher resolves the organization’s Status field, adds the issue, explicitly selects Backlog and reads the value back. Keep Notion catalog URLs out of reports, even hidden comments. The [parity workflow](../.github/workflows/parity.yml#L3-L7) runs on issue events and its [parser](../scripts/parity/model.mjs#L71-L95) reads the entire body.

## Review the first two weeks

After two weeks, review a few ordinary visits as well as the issues filed. Check whether people came back to old work, whether a colleague could act on a handoff, which workarounds recurred, how many reports a maintainer would pick up, and the cost per useful finding. A week with no issues is fine. If everyone follows the same path or the observer mostly catches browser mistakes, change the simulation before adding accounts.

Real users will test in parallel. Give the observer a de-identified description of a problem someone encountered. Let a different simulated person face the same need under different circumstances, without telling them what went wrong. Record human and agent observations separately on the same issue. When a fix ships, revisit the original work on the aged site and check whether the workaround persists.

The design draws on [research on agents that remember and plan](https://arxiv.org/abs/2304.03442), [UXCascade’s work on grouping simulated sessions](https://arxiv.org/abs/2601.15777) and [a comparison of human and model walkthroughs](https://arxiv.org/abs/2512.03568).
