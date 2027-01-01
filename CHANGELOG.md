# wp-mem release log

Each entry summarizes a published version. Dates use the GitHub publication date in UTC. The comparisons include every commit since the previous release, including tests, documentation and tooling.

**Before you upgrade, back up your database and uploads.** Check the [current requirements](README.md#get-started), [privacy migration](docs/wp-admin.md#before-activating-or-upgrading) and [file access rules](docs/wp-admin.md#protect-private-files) before installing.

## 0.0.25 — Read WordPress layouts and find your open assignments

2027-01-01 · [Release notes and ZIP](https://github.com/WEELO-Factory/wp-mem/releases/tag/0.0.25) · [Changes since 0.0.24](https://github.com/WEELO-Factory/wp-mem/compare/0.0.24...0.0.25)

- The workspace reader now follows the assigned block template’s content width, title order and font settings. It preserves columns, Cover overlays, image crops and captions, and displays equations, tabs, social icons and supported YouTube and Vimeo embeds. Agents can inspect the layout and blocks through `wp-mem/get-document`.
- Signed-out visitors can follow links between public pages. Links to private pages stay hidden.
- Open **My open assignments** on Home to see unfinished records assigned to you, even when a saved view hides them. In a database, select **My open items** to filter the current view and select it again to clear the filter.
- **Search records** searches the current database. **Search workspace** in the sidebar finds pages, posts and comments.
- Blue Finch teammates now resume unfinished work across visits and verify saves before counting a handoff as complete.

## 0.0.24 — Preview Notion imports and find better Quick capture matches

2027-01-01 · [Release notes and ZIP](https://github.com/WEELO-Factory/wp-mem/releases/tag/0.0.24) · [Changes since 0.0.23](https://github.com/WEELO-Factory/wp-mem/compare/0.0.23...0.0.24)

- Expanded the preview for Notion ZIP exports. Choose which page trees to import, review database columns and check warnings about missing links and skipped attachments. Import pages as editable blocks alongside databases, records and backlinks. The same options are available through MCP.
- **Review access before sharing imported content.** The import does not restore Notion permissions. Choose drafts to review the content first. WordPress administrators and editors retain their usual access.
- Quick capture now checks page titles when suggesting where to save a note. It ignores unrelated body text and handles titles that mix Latin words, numbers and Japanese text.
- Added a WordPress Playground link to the README, a release log and paired tests for 23 workflows in WordPress core and wp-mem. Blue Finch now prioritizes handoffs and outstanding work.

## 0.0.23 — WordPress 6.9 required

2026-12-31 · [Release notes and ZIP](https://github.com/WEELO-Factory/wp-mem/releases/tag/0.0.23) · [Changes since 0.0.22](https://github.com/WEELO-Factory/wp-mem/compare/0.0.22...0.0.23)

- **Upgrade WordPress to 6.9 or later before installing this version.** Earlier releases supported WordPress 6.2. The PHP minimum stayed at 8.1.
- The sidebar slid in from the left on narrow screens and stayed beside the workspace when users unfolded an iPhone Duo. Database views and property panels adapted to the available width.
- Quick capture identified shared and empty drafts. Returning to Databases refreshed record counts, including changes made in another session. Links remained available if the refresh failed.
- Records with no body showed their properties as soon as they loaded, with a retry option on failure. Search explained where to look for records inside a database and where to find pages, posts and comments.
- Switched HTML handling to the WordPress tag processor, removed compatibility code for older WordPress versions and tightened PHP checks. The parity dashboard grouped optional features by core support. Blue Finch added assignment discovery, acknowledgement and delegation checks.

## 0.0.22 — The workspace on a phone

2026-12-30 · [Release notes and ZIP](https://github.com/WEELO-Factory/wp-mem/releases/tag/0.0.22) · [Changes since 0.0.21](https://github.com/WEELO-Factory/wp-mem/compare/0.0.21...0.0.22)

- Added an iPhone Home Screen shortcut that opens in its own window, with the site icon, theme color and space for device edges.
- Improved touch targets, breadcrumbs, Find, Page Options and the mobile editor toolbar. Search and Quick capture became scrollable in landscape. Long names and titles wrapped in Inbox, wikis, guest management and administration.
- Made wide tables scroll independently. Boards and calendars supported horizontal swipes, record properties could be edited on a phone, and sharing and transfer dialogs fit narrow screens.
- Draft access followed reassignment. The new author gained access and the former author lost automatic access, while explicit grants still worked. Unified read checks across document views.
- Moved settings, scripts and custom blocks onto WordPress APIs, declared REST argument schemas and extended lint and type checks to hand-written assets and all unit tests.

## 0.0.21 — Sign-in redirects and page owner privacy

2026-12-29 · [Release notes and ZIP](https://github.com/WEELO-Factory/wp-mem/releases/tag/0.0.21) · [Changes since 0.0.20](https://github.com/WEELO-Factory/wp-mem/compare/0.0.20...0.0.21)

- Preserved HTTPS when returning from sign-in through an old HTTP link on the same HTTPS site. Redirects to other sites remained blocked.
- Checked access in the current document or wiki view before showing the page owner.
- Updated the guides for working with agents, submitting prompts or pull requests and running local checks. Separated public contributor guidance from local team procedures.
- Reduced duplicate CI work while retaining full PR coverage. Added PHP 8.6 static analysis alongside 8.4, replaced obsolete comments with types and executable checks, and tightened test assertions and lint rules.

## 0.0.20 — Quick capture moves next to Home

2026-12-29 · [Release notes and ZIP](https://github.com/WEELO-Factory/wp-mem/releases/tag/0.0.20) · [Changes since 0.0.19](https://github.com/WEELO-Factory/wp-mem/compare/0.0.19...0.0.20)

- Moved **Quick capture** below Home and Search below Inbox. Long search excerpts stayed inside their own rows so adjacent results remained readable and selectable.
- Fixed a delay releasing a write lock after a nested operation renewed it.
- Added a workshop example to the getting started guide. Expanded PHP and TypeScript checks and improved detection of duplicate helpers and missing roadmap test prefixes.

## 0.0.19 — Permissions, simultaneous edits and safer transfers

2026-12-28 · [Release notes and ZIP](https://github.com/WEELO-Factory/wp-mem/releases/tag/0.0.19) · [Changes since 0.0.18](https://github.com/WEELO-Factory/wp-mem/compare/0.0.18...0.0.19)

- Applied reader permissions to mentions, excerpts, comments, counts, private notes and links. Shared private post permalinks opened for authorized readers. Limited guest lookups, paginated related pages and narrowed large workspace searches.
- Fixed races between accepting and revoking invitations and between simultaneous changes to the last owner. Changing discussion settings preserved the original page markup.
- Protected record and schema updates against stale writes, rolled back incomplete reciprocal relations and coordinated concurrent changes to views, presets and templates. Fixed filter replacement, empty values, preset errors and relation sorting.
- Tightened checks on checklist links, imported HTML, attachment reuse and restore metadata. CSV exports neutralized spreadsheet formulas. Export archives stayed outside the web root, with cleanup for older files. Snapshot restores checked private storage and confirmation.
- Expanded Blue Finch, the team simulation used for testing, to 12 participants with simulated mail. Added PHPStan, broader JavaScript checks, shared validation and locking helpers, and CI checks for roadmap tests, MCP coverage and repository conventions.

## 0.0.18 — Team handbooks and page verification

2026-12-27 · [Release notes and ZIP](https://github.com/WEELO-Factory/wp-mem/releases/tag/0.0.18) · [Changes since 0.0.17](https://github.com/WEELO-Factory/wp-mem/compare/0.0.17...0.0.18)

- Editors could turn a page into a wiki home and back again without losing its URL, history, permissions or content. Each handbook gained its own sections, **All pages** and **Pages I own**. The sidebar showed only handbooks the reader could open.
- Added a **Needs review** filter, optional verification deadlines and reminders for the current page owner. Title and body changes could trigger another review. The wiki used the credited author for ownership and preserved review decisions across overlapping saves.
- Added readable drafts, private pages and internal pages to the block editor’s `[[` search and link picker. Improved masking of restricted page titles and URLs and preserved pending wiki searches.
- Workspace help and its MCP ability began reporting the installed plugin version. Fixed live editing issues involving text composition, acknowledgements and concurrent saves.
- Moved contributor instructions to a development guide, shared definitions between PHP and JavaScript, and added checks for secret exposure and collaboration state changes. Blue Finch gained internal record saves and task lookups.

## 0.0.17 — A smaller plugin and a readable pattern picker

2026-12-26 · [Release notes and ZIP](https://github.com/WEELO-Factory/wp-mem/releases/tag/0.0.17) · [Changes since 0.0.16](https://github.com/WEELO-Factory/wp-mem/compare/0.0.16...0.0.17)

- Made the starter pattern dialog footer, checkbox and keyboard focus visible in dark mode without changing the pattern previews. Preserved encoded anchors when switching contrast.
- Shipped compiled workspace assets without the development sources. Live editing checked for the installed collaboration code. Centralized version reporting and tightened validation of settings and redirects.
- Added CI checks for stale bundles, PHP syntax and coding standards, JavaScript lint and types, integration tests and Blue Finch. Standardized browser sign-in and focus handling and tested duplicate reports and concurrent writes in the pilot.

## 0.0.16 — Search reflects current access

2026-12-26 · [Release notes and ZIP](https://github.com/WEELO-Factory/wp-mem/releases/tag/0.0.16) · [Changes since 0.0.15](https://github.com/WEELO-Factory/wp-mem/compare/0.0.15...0.0.16)

- Marked empty drafts on Home and showed sharing status alongside search and command palette results. A draft could be both empty and shared.
- Added loading feedback and a retry action that kept earlier search results on screen. Search checked current access after grants and revocations without a page reload.
- Suggested Team Wiki only when the reader could open an entry. Otherwise, Search explained how to request access. Agents could read matching draft and sharing details from the tree, visits and search abilities.

## 0.0.15 — Internal publishing and workspace appearance

2026-12-26 · [Release notes and ZIP](https://github.com/WEELO-Factory/wp-mem/releases/tag/0.0.15) · [Changes since 0.0.14](https://github.com/WEELO-Factory/wp-mem/compare/0.0.14...0.0.15)

- Added **Internal** alongside **Private** and **Public**. Internal pages and posts were available to all site members, including Subscribers. Page-only guests still needed a grant. WordPress stored Internal content as Private.
- Separated the intended audience from the publication date and status. Access started at publication. Reactivation preserved schedules set in wp-mem.
- Added per-account, per-site Light, Dark and System settings. Changing appearance preserved unsaved editor work. Moved Team Wiki below Inbox.
- Agents could set document visibility and account appearance through MCP.

## 0.0.14 — Draft sharing at a glance

2026-12-24 · [Release notes and ZIP](https://github.com/WEELO-Factory/wp-mem/releases/tag/0.0.14) · [Changes since 0.0.13](https://github.com/WEELO-Factory/wp-mem/compare/0.0.13...0.0.14)

- Added sharing indicators to Recent, Home and the reader. **Can edit** described a permission while **Edit** opened the editor. An unshared draft could still be readable through a WordPress role.
- Marked empty drafts in Search and the command palette. Media and embedded blocks counted as content. Existing MCP abilities exposed `hasShares` and `isEmptyDraft`.
- Kept long titles on one line while preserving full names for assistive technology. Aligned the site name, matched wp-admin icons and regrouped Profile, wp-admin, Help and Trash in the footer.
- Added routes from an empty Inbox to recent pages and from an empty Team Wiki to workspace search.

## 0.0.13 — Who can see Personal items?

2026-12-23 · [Release notes and ZIP](https://github.com/WEELO-Factory/wp-mem/releases/tag/0.0.13) · [Changes since 0.0.12](https://github.com/WEELO-Factory/wp-mem/compare/0.0.12...0.0.13)

- Added an information button beside **Personal**. Hover, focus or tap to see who can read drafts and private items, even with the section collapsed. Escape closes the explanation.
- Access rules stayed the same. WordPress roles such as Editor and Administrator could still grant access.

## 0.0.12 — A compact sidebar footer

2026-12-23 · [Release notes and ZIP](https://github.com/WEELO-Factory/wp-mem/releases/tag/0.0.12) · [Changes since 0.0.11](https://github.com/WEELO-Factory/wp-mem/compare/0.0.11...0.0.12)

- Fit Help, wp-admin and the profile menu on one row. The open menu showed the display name and username, wrapping long names on small screens.
- Kept focus on **Save changes** after an account update. Escape returned focus to the profile icon.
- Updated Workspace help and the `wp-mem/get-workspace-help` ability to describe the new controls.

## 0.0.11 — A simpler sidebar

2026-12-22 · [Release notes and ZIP](https://github.com/WEELO-Factory/wp-mem/releases/tag/0.0.11) · [Changes since 0.0.10](https://github.com/WEELO-Factory/wp-mem/compare/0.0.10...0.0.11)

- Grouped new pages, posts, databases and Quick capture under **Create**. A single available action opened directly. Recent started collapsed, and Team Wiki and Trash moved alongside the page and database lists.
- Put account, security, transfer and administration commands under the user’s name. Moving high contrast into Account preserved existing preferences.
- Kept the account menu reachable while scrolling on mobile and returned keyboard focus to the opener after closing a dialog.

## 0.0.10 — Private files, handoffs and data recovery

2026-12-22 · [Release notes and ZIP](https://github.com/WEELO-Factory/wp-mem/releases/tag/0.0.10) · [Changes since 0.0.9](https://github.com/WEELO-Factory/wp-mem/compare/0.0.9...0.0.10)

- **On self-hosted sites, set `WP_MEM_PRIVATE_MEDIA_DIR` to a persistent directory outside the web root.** Include it in backups. New private uploads failed if secure storage was unavailable. Existing URLs needed separate review. On public WordPress.com sites, the uploader, editor and ZIP preview warned that anyone with a direct file URL might have access.
- Restored authorized PDF previews. Improved transfer of files, grants, notes and document structure through imports, exports and recovery. Notion imports reported missing or unsupported record parents.
- Quick capture suggested existing follow-ups, helped set up tasks and kept unfinished task drafts across reloads. Favorites retained pinned records. Search offered a way to recover a missing wiki root.
- Corrected access checks for links, copies, moves, invitations, records and ownership changes. Changing the site’s sign-in default preserved personal choices. Page-owner alerts respected earlier opt-outs. Inbox loaded more follow-ups on demand.
- Preserved structured edits, draft discussions, anchored notes, block formatting and keyboard navigation. Kept embedded views, filters, inline edits, relations, templates and calendar navigation consistent across layouts.
- Expanded the WordPress ability set to 157 and kept Quick capture draft content out of request URLs.

## 0.0.9 — License and QA packaging

2026-12-21 · [Release notes and ZIP](https://github.com/WEELO-Factory/wp-mem/releases/tag/0.0.9) · [Changes since 0.0.8](https://github.com/WEELO-Factory/wp-mem/compare/0.0.8...0.0.9)

- Included the GPLv2 license text in the ZIP and updated the version reported by workspace exports. The license remained GPL-2.0-or-later. Workspace behavior was unchanged from 0.0.8.
- Archived the 0.0.6 QA results and introduced Blue Finch, a simulated team that tests handoffs across time zones. The pilot and QA reports stayed outside the plugin ZIP.

## 0.0.8 — Notion imports and links back to the right place

2026-12-20 · [Release notes and ZIP](https://github.com/WEELO-Factory/wp-mem/releases/tag/0.0.8) · [Changes since 0.0.7](https://github.com/WEELO-Factory/wp-mem/compare/0.0.7...0.0.8)

- Preserved page nesting, links and attachment destinations in Notion ZIPs. Matched Markdown records to CSV rows, removed duplicate headings and combined matching database and `_all.csv` exports. Multipart exports still needed unpacking first.
- Copied block links opened at the block. Closing Find restored the selection and reading position. Anchored notes led back to the quoted text after nearby edits.
- Search and Inbox opened the matching discussion and focused the message when the reader had access.
- Showed who was editing each block and cleared stale presence after disconnects, including delayed updates.
- Preserved the selected database view in shared URLs and on reload. Entering an invalid tag displayed the allowed values.

## 0.0.7 — Accounts, guests and workspace recovery

2026-12-19 · [Release notes and ZIP](https://github.com/WEELO-Factory/wp-mem/releases/tag/0.0.7) · [Changes since 0.0.6](https://github.com/WEELO-Factory/wp-mem/compare/0.0.6...0.0.7)

- Added profile and sign-in preferences, account recovery, device and session management, optional two-factor sign-in via WordPress Two Factor, and separate Inbox and email preferences.
- Distinguished reading, commenting, editing and managing access. Owners could control resharing, preview child page access, invite a guest to one page and review or revoke guest access.
- Added workspace settings, role and capability review, safeguards for the last owner and a preview before transferring a departing member’s content.
- Added two kinds of downloads. A portable export included pages, records and attachments. A separate snapshot supported validation, preview and restore.
- Expanded MCP coverage to 150 abilities across 88 features. Sensitive account changes still needed confirmation in WordPress.

## 0.0.6 — Connect agents through WordPress.com MCP

2026-12-19 · [Release notes and ZIP](https://github.com/WEELO-Factory/wp-mem/releases/tag/0.0.6) · [Changes since 0.0.5](https://github.com/WEELO-Factory/wp-mem/compare/0.0.5...0.0.6)

- Exposed 110 WordPress abilities across 73 features, from editing blocks to querying databases and sharing pages. Agents acted with the connected user’s permissions. MCP required WordPress 6.9+ on WordPress.com or a Jetpack-connected site.
- Made databases and records created through MCP private by default. Setting `visibility` to `workspace` shared a database with members or a record with its database’s readers.
- Protected private titles and slugs in links on public pages and checked access to revisions and related records.
- Clarified where Quick capture saves notes and tasks. Home, Search and Databases helped people find shared work or request access.
- Added a feature-to-ability index and exercised the operations through WordPress REST and the local MCP adapter.

## 0.0.5 — Private mentions and more reliable editing

2026-12-18 · [Release notes and ZIP](https://github.com/WEELO-Factory/wp-mem/releases/tag/0.0.5) · [Changes since 0.0.4](https://github.com/WEELO-Factory/wp-mem/compare/0.0.4...0.0.5)

- Hid private page mentions from readers without access, including older comments, search results and Inbox previews.
- Preserved rich text during block conversions, fixed duplication and undo, and restored embedded audio controls.
- Gave drafts unique slugs, repaired backlinks with plain permalinks and workspace URLs, and kept saved database view changes across reloads.
- Added Chromium coverage for the original 73 features and PR checks for unit and browser tests. Stable releases began advancing the WordPress.com deployment branch.

## 0.0.4 — A private workspace at the site address

2026-12-17 · [Release notes and ZIP](https://github.com/WEELO-Factory/wp-mem/releases/tag/0.0.4) · [Changes since 0.0.3](https://github.com/WEELO-Factory/wp-mem/compare/0.0.3...0.0.4)

- **Activation or migration made existing published and scheduled posts and pages private**, cancelling their schedules. A published, password-free static homepage and deliberate public choices in wp-mem could stay public. Deactivation did not undo the changes.
- Moved the workspace to the site’s home URL for signed-in readers. WordPress admin remained at `/wp-admin/`. The dashboard setting became a preference for where to go after sign-in.
- Signed-out visitors saw a login screen or the public static homepage. Public permalinks used the site theme. New posts and pages defaulted to private on first publication.
- WordPress roles and page grants still governed access. A private page alone did not protect direct media URLs.

## 0.0.3 — Database records move out of public Pages

2026-12-17 · [Release notes and ZIP](https://github.com/WEELO-Factory/wp-mem/releases/tag/0.0.3) · [Changes since 0.0.2](https://github.com/WEELO-Factory/wp-mem/compare/0.0.2...0.0.3)

- **Old public record URLs stopped working.** The first administrator visit migrated database records to a nonpublic post type, preserving IDs, content, properties and revisions. Use workspace links. Rolling back requires the pre-upgrade database backup.
- Added WordPress DataViews for tables, lists and galleries and DataForm for editing properties on WordPress 7.2+. Earlier versions used standard WordPress tables and controls.
- Added a rebuildable index for filtering and sorting. WordPress kept the original values in post metadata and checked permissions before counting and paging.
- Switched workspace controls to core components, integrated with the command palette and made newly saved templates available immediately. Added a Notion parity dashboard for contributors.

## 0.0.2 — A default dashboard for the site

2026-12-16 · [Release notes and ZIP](https://github.com/WEELO-Factory/wp-mem/releases/tag/0.0.2) · [Changes since 0.0.1](https://github.com/WEELO-Factory/wp-mem/compare/0.0.1...0.0.2)

- Added a site default under **Settings → wp-mem**. Saving the setting cleared the administrator’s own previous choice while preserving other users’ preferences. The switch stayed visible in forced colors.
- Fixed revision comparisons and person, page and date mentions in the block editor. Drafts returned to Personal when the last share expired or was revoked.
- Kept draft badges and record counts out of titles on Home.

## 0.0.1 — The first workspace in wp-admin

2026-12-16 · [Release notes and ZIP](https://github.com/WEELO-Factory/wp-mem/releases/tag/0.0.1) · [Initial source](https://github.com/WEELO-Factory/wp-mem/tree/0.0.1)

- Opened a writing workspace in the WordPress dashboard, with a switch back to native admin. The sidebar brought together personal and shared pages, favorites, recent visits, search, Quick capture, Team Wiki and Inbox.
- Added nested pages, templates, checklists, callouts, media, page references, backlinks and links to individual blocks. Readers could find text, follow breadcrumbs, navigate by keyboard and switch to high contrast.
- Introduced databases with editable records, typed fields, relations, templates, filters and saved views. Tables, lists, boards and calendars could open on their own or inside a page.
- Added revocable sharing, guest invitations, discussions, mentions and notifications. Live editing supported plain paragraphs and headings. Rich blocks used the WordPress editor.
- Imported Notion ZIPs, Markdown, plain text and CSV. Pages could be downloaded as Markdown or HTML and database views as CSV. Trash and revision history offered two ways to recover work.
- Required WordPress 6.2 and PHP 8.1 or later. Notion ZIP imports also required PHP’s ZipArchive extension.
