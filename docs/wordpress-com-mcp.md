# Use wp-mem through WordPress.com MCP

wp-mem publishes its workspace operations through the [WordPress Abilities API](https://developer.wordpress.org/apis/abilities-api/). A connected client can search the workspace, edit a block, query a view, work with collaborators, and import or export content. The [feature index](#feature-index) maps each of the 73 must-haves to its abilities, implementation issue and tests.

## Connect a site

1. Use a plugin-enabled WordPress.com site or a Jetpack-connected site. wp-mem requires WordPress 6.9 or later, which includes the Abilities API. [Review the privacy migration](wp-admin.md#before-activating-or-upgrading) before activating wp-mem.
2. Connect an MCP client to the [standard WordPress.com server](https://wordpress.com/support/mcp/) at `https://public-api.wordpress.com/wpcom/v2/mcp/v1`. Sign in with an account that belongs to the site. Keep the account read-only until the client needs to make changes.
3. Review the site’s AI tools or Jetpack AI settings under **MCP and Connectors**. Allow only the wp-mem abilities the client needs. Writes require permission at the account, site and individual resource levels. If the bundled WordPress app reports [`not_offered`](#why-the-wordpress-app-reports-not_offered), check the connection first.
4. Ask the client to search for `wp-mem` with `wpcom_site` set to the intended domain or site ID. On the four-tool interface, **search twice**. The default `readonly: false` search returns operations that require approval. Use `readonly: true` to find reads.

The [WordPress.com tools reference](https://wordpress.com/support/mcp/tools-reference/#abilities-published-by-connected-sites) covers both interfaces. In a client with `search`, `describe` and `execute`, use the discovered names such as `remote:wp-mem/get-document`. In a client with individual tools, use `search_remote_abilities`, `describe_remote_abilities`, `execute_remote_read_ability` and `execute_remote_ability`. WordPress.com may ask for approval. The plugin never needs your WordPress.com credential.

On the four-tool interface, run each of these `search` requests with your site in place of `example.com`. Increase `offset` by the number returned while `has_more` is true. The number of results depends on the installed version and the operations enabled on the site.

```json
{"wpcom_site":"example.com","query":"wp-mem","readonly":true,"limit":25,"offset":0}
```

```json
{"wpcom_site":"example.com","query":"wp-mem","readonly":false,"limit":25,"offset":0}
```

Pass up to five exact names at a time to `describe` with the same `wpcom_site` and `include_output_schema: true`. To run an ability, pass its `name`, `wpcom_site` and `input` to `execute`. Approve the specific change and content before any write. The site's result is in `data`.

## Why the WordPress app reports `not_offered`

In the bundled WordPress app in Codex or ChatGPT, `search-remote-abilities` can return zero callable tools and count wp-mem matches under `not_offered`. The site publishes those matches, but the [app’s tool list](https://jetpack.com/support/create-better-content-with-jetpack-ai/mcp/) omits them. Text searches can match related names. Changing roles won’t add tools to the app.

In wp-mem, open **Databases → All databases** and choose **New database** if available. To use an agent, [connect directly to WordPress.com MCP](#connect-a-site) with the same site and account.

Search both read and write tools. Describe `remote:wp-mem/list-databases` and `remote:wp-mem/create-database`. Creation requires a `title`. Inspecting its schema creates nothing. Execute only the list operation with `{}`. An empty `databases` array is a successful read.

- **Missing or incompatible plugin.** Confirm wp-mem is active on the selected site. Check the version in workspace Help against the [database abilities](../includes/abilities/databases.php) in that release.
- **Disabled ability.** Have the site owner check that specific operation under **Site-published abilities** on the Read or Write tab.
- **Access denied.** Check the account’s MCP access and WordPress permissions for the requested action. If `canCreate` is false, the account can’t create a database even when it can discover the schema.

## Try a private document

Start with a test site. These are ability inputs, separate from the server’s site selector. Substitute the returned `id` for `42`.

| Step | Ability | Input |
| --- | --- | --- |
| Review available commands | `wp-mem/get-command-guide` | `{}` |
| Create a draft | `wp-mem/create-document` | `{"title":"Project notes"}` |
| Insert a heading | `wp-mem/insert-block` | `{"pageId":42,"command":"/h3","text":"Decisions"}` |
| Check the rendered result | `wp-mem/get-document` | `{"pageId":42}` |
| Move the test page to trash | `wp-mem/trash-page` | `{"pageId":42}` |

- Discover `visibility` on `wp-mem/create-document` and `wp-mem/update-document`. Publishers can select `private` (default), `internal` (site members including Subscribers, with page-only guests still restricted) or `public` (the web, subject to site privacy). On drafts, pending reviews and scheduled documents the choice takes effect at publication. Ordinary edits preserve the audience.
- To publish for members, call `wp-mem/update-document` with `{"pageId":42,"status":"publish","visibility":"internal"}`. Read back `wp-mem/get-document` with `{"pageId":42}`. Expect `visibility` to be `internal` and the underlying WordPress `status` to be `private`. On a published document, `{"pageId":42,"visibility":"public"}` makes it public immediately. Use either `visibility` or the legacy `public` flag in a request.
- Editors can use `get-document-blocks` for source, block references and a `version` to send with a block edit. Pass the current `revision` to `update-record`, or `schemaVersion` when changing database fields. On a conflict, read the current data before retrying.
- For block editing, `insert-block` accepts multi-paragraph `body`, `citation`, and palette slugs or validated CSS values for callout `backgroundColor`/`textColor`; `format-inline-text` supports highlight `backgroundColor` and text-color-only `textColor`; `insert-markdown-blocks` maps task-list items (`- [ ]`, `- [x]`, `[] `, `[x] `) to `wp-mem/checklist` while keeping `> ` for quotes (use `/toggle` or `/details` for toggles); and `transform-block` preserves quote citations, nested lists and ordered lists across conversions while declining lossy changes.
- `create-page-template`, `update-page-template` and `apply-page-template` accept standard WordPress `core/file` PDF blocks (including core’s inline `<object class="wp-block-file__embed">` preview) when backed by an accessible `application/pdf` attachment whose URL matches, and regenerate fresh block and file IDs on each applied page. Arbitrary embedded markup remains rejected, and callers without `unfiltered_html` receive a safe download-link equivalent.
- Use `query-view` to inspect table, list, board and calendar projections. Change the record’s fields with `update-record` to move a card or reschedule it. Linked views reference the same records.
- Invitations and mentions can send real email. Treat newly issued sharing URLs and redemption tokens as secrets. Scoped grants and invitations apply only to the named workspace object (pages, posts, records, or databases) and confer no site role. `redeem-share-token` and `inspect-page-invite` return `postType`, and redeemed database links and invitations route to `#/database/{id}`.
- Guest review and removal (`list-guest-access`, `revoke-guest-item`, `revoke-guest-access`) cover all supported workspace object types the caller can manage, distinguish scoped guest accounts (`accountScope: "guest"`) from site members, preserve WordPress user accounts, and verify removal rather than confirming completion when open access remains (`remainingCount` / `remainingPages`).
- Comment-level share links, invitations and grants require open WordPress discussion on the page. When comments are closed, `create-share-link`, `create-page-invite`, `grant-page-access` and `update-page-grant` return `409 wp_mem_comments_closed` unless an authorized owner or site administrator explicitly enables comments (`set-discussion-settings` or `enableComments: true`), and effective access reflects read-only rights whenever comments are closed. Each returned link, invitation and grant also includes per-record `actions` matching write-time resharing policy limits.
- Use `preview-import` before `import-content`. Preview uses a POST body to keep file data out of URLs and therefore needs write access. Send a filename and text or base64 content, never a path. For Notion ZIP archives, both `preview-import` and `import-content` emit matching path-specific warnings (`unsupported_parent`, `missing_parent`, `ambiguous_parent`) whenever a page nested under a database record, database, missing folder, or ambiguous folder must be imported at the top level while keeping rewritten links from records working. For CSV files, pass optional `columnTypes` to `preview-import` to inspect all blocking `errors` (`errorCount`) and non-blocking `warnings` (`warningCount`, such as values normalized by a `number` or `boolean` column) before importing. Markdown imports preserve intraword underscores, formatted link labels, nested lists, GFM tables and `- [ ]` / `- [x]` checklists (`wp-mem/checklist`), and return `warnings` when unsupported constructs are preserved as literal text. Host request limits can be lower than the plugin’s limits.
- Use `export-page` (`format: "markdown"` or `"html"`) to download a single readable page using its canonical stored title without WordPress `Private:` prefixes, preserving nested lists, GFM tables, checklists and viewer-permitted attachments while excluding restricted attachments, unrelated pages and discussions. Use `export-database` (with or without `viewId` / filter args) for permission-filtered CSV exports with unique column headers, preserved multiline text and readable labels for people, accessible relations and tags.

## Preview a Notion export

Call `wp-mem/preview-import` with a ZIP `filename` and `contentBase64`. This reads the archive without creating content. Check `totals`, `report.records`, `report.roots`, `report.access` and every `warnings` entry. Each warning includes a code, a count and a path when it applies to a file. A database wrapper, CSV and full CSV can be aliases for one database. Use the canonical CSV path from `databases` for field mappings. A record without a Markdown file uses its CSV path and row number.

To change the selection, pass `notionOptions` as a JSON **string** on the next preview. The example below shows its decoded value. Replace the paths, field names and IDs with values from the export. An omitted `roots` includes all available roots. An empty list selects none.

```json
{
  "roots": ["Hub 11111111111111111111111111111111.md"],
  "audience": "draft",
  "databases": {
    "Hub/Jobs 44444444444444444444444444444444_all.csv": {
      "description": "Work queue",
      "fields": {
        "Status": { "type": "status", "options": ["Ready", "Done"], "default": "Ready",
                    "groups": {"Ready": "Open"}, "colors": {"Done": "green"} },
        "Tags": { "type": "tags", "options": ["A", "B", "C, D"], "values": {"A, B": ["A", "B"]} },
        "Cost": "number",
        "Due": "date"
      },
      "view": {
        "name": "Queue", "layout": "board", "groupBy": "Status",
        "columns": ["Status", "Due"], "sort": {"field": "Due", "direction": "desc"},
        "filters": [{"field": "Cost", "op": "gte", "value": 10}]
      }
    }
  },
  "metadata": {
    "11111111111111111111111111111111": {
      "icon": "📚", "editedAt": "2025-03-08", "toggles": ["Review"],
      "mentions": [{"text": "@Plan", "page": "33333333333333333333333333333333"},
                   {"text": "December 1, 2026", "date": "2026-12-01"}]
    }
  },
  "inventory": {"11111111111111111111111111111111": "expected"}
}
```

- A ZIP only establishes what it contains. The optional inventory uses 32-character lowercase source IDs. Mark known static copies as `directory` or `agent`. Mark missing or unwanted items as `inaccessible`, `deleted` or `excluded`. Review `report.coverage` and unresolved links before continuing. Importing a directory creates no accounts or invitations.
- Keeping all content preserves unassigned attachments. If you exclude a branch or item, the importer keeps unassigned files only when a selected page or record links to them. Without `upload_files`, each skipped file receives an `upload_permission_denied` warning and the attachment total is zero.
- The `standard` audience uses the requested page and record status, defaulting to draft, and private databases for publishers. Select `draft` to create drafts throughout. Site administrators and editors retain their WordPress permissions. Neither setting restores Notion sharing rules. Review the separate media warning.
- Choose `text` to preserve identifiers. Other field types are `boolean`, `date`, `number`, `status` and `tags`. Supply exact tag splits when commas could belong to labels. People and system values remain text. A calendar view needs `dateField`. Incomplete wrapper hints stay available in `sourceSettings` for review.
- Supply metadata only for confirmed pages and record bodies. An optional `path` guards against a stale match. The source edit date and icon are separate from local authorship and timestamps. Confirm only exact mention text and toggle labels that should convert throughout that document. A mention’s `page` value can identify a selected page, database or record by its unique source ID. To follow a record mention, readers need access to both the database and the record. Other links keep their labels.

After approval, call `wp-mem/import-content` with the same bytes, status and settings. Compare the returned totals, rejected rows and warnings with the last preview. Verify the resulting IDs with `get-document`, `get-database`, `get-record-context` and `get-backlinks`. A second import can create another copy.

## Check media privacy

Read the description of `wp-mem/upload-media`, `wp-mem/attach-file`, `wp-mem/import-content` or `wp-mem/restore-workspace-backup` before sending files. WordPress.com uses standard uploads by default. Anyone with the file URL can open it on a public site, even when the page is private. Tell the user about this before uploading or restoring. For a ZIP, check `wp-mem/preview-import` or `wp-mem/validate-workspace-backup` for the `public_media_url` warning before importing or restoring.

Inspect `storage`, `isPrivate`, `publiclyRetrievable` and `uploadWarning` on the returned attachment or through `wp-mem/get-media`. Direct URL access and permission to read attachment metadata are separate. Self-hosted sites require [protected storage](wp-admin.md#protect-private-files) for nonpublic documents. On backup restore, attachments explicitly marked private (`isPrivate: true` or protected `?wp_mem_media=` URLs) always require protected storage and fail closed on WordPress.com too unless `WP_MEM_PRIVATE_MEDIA_DIR` is configured. A storage error must never trigger a retry with a public upload.

## Page ownership

On readable pages `wp-mem/get-document` and `wp-mem/get-wiki-index` report the credited WordPress author in `ownerId` and `ownerName`. On multisite, a credited network super admin keeps that credit even without a local role. A missing author appears as 0 and null.

When `canReassignOwner` is true, use the WordPress editor’s Author control or explicitly approve `wp-mem/update-document` with `{"pageId":42,"authorId":7}`. Choose a site member who can edit pages. Read the page back and check the new owner. Publishing, reviewing and restoring revisions preserve the credit. Use `preview-ownership-transfer` and `transfer-ownership` for member departures.

## Quick capture

Read `wp-mem/get-workspace-help` with `{"topic":"capture"}` and check `wp-mem/list-capture-destinations` before saving. If `canCreate` is false, this account cannot capture notes or tasks.

- Before creating another follow-up, call `wp-mem/find-capture-matches` with your draft `title` and `text`. Use a specific title. Incidental words in the details alone do not qualify a match when a meaningful title is present. Each match reports `canEdit` and a `baseVersion` concurrency token.
- Use `statusLabel` to display the reader’s publication status for pages and posts. WordPress stores an internal publication as `status: private` with `visibility: internal`. Show it as **Published · Internal**. Show **Public** only when `status` is `publish`, `visibility` is `public` and `passwordProtected` is false. Selecting an audience for a draft does not publish it.
- For matching pages and posts, check `isEmptyDraft` for a blank draft, `hasShares` for active grants or links and `visibility` for the publication audience. Treat missing sharing information as unknown. The sidebar `section` can be `shared` because of a WordPress role alone. The `context` field gives a readable parent or database title when available.
- To intentionally update an editable existing follow-up without overwriting its title or prior content, call `wp-mem/quick-capture` with `{"kind":"note","targetId":42,"baseVersion":"...","text":"Add follow-up details"}`. Concurrent changes reject stale updates with HTTP 409 so you can refresh matches before retrying.
- Use `wp-mem/quick-capture` with `{"kind":"note","text":"Review the handoff"}` to save a new draft page under **Personal**. People who can edit the draft can read it. To share it with another account, use **Share** on the saved page or `wp-mem/grant-page-access` with the returned page ID.
- For a database task, pass `{"kind":"task","title":"Review the handoff","databaseId":42,"ownerId":2,"dueDate":"2026-07-10"}` with an editable database ID and optional `ownerId` from `wp-mem/list-capture-destinations`. If `databases` is empty, create a task database with `wp-mem/create-database` (when `canCreateDatabase` is true) or call `wp-mem/request-capture-access` (passing a `databaseId` from `readableDatabases` or omitting it to ask a site administrator for a new task database). Use `wp-mem/save-capture-draft` and `wp-mem/discard-capture-draft` to persist or clear a private per-site, per-account pending task draft (returned as `pendingDraft` in `wp-mem/list-capture-destinations`, never shared with other users, sites, or access-request recipients, and cleared automatically when a task is saved). Access requests finish once edit access is granted so a fresh `wp-mem/request-capture-access` after revocation reaches the manager once instead of deduplicating against a completed request. The workspace form lets you create a database or request access without losing your task draft across reloads. The ability also supports standalone task pages when you omit `databaseId`.

## Repair a linked database view

Run `list-embedded-databases` with the document’s `pageId`. For a block marked `view_unavailable`, use its `databaseId` to find an accessible replacement with `list-views`. Run `embed-database` with the same `pageId` and `databaseId`, the new `viewId`, and the block’s zero-based `embedIndex` as `replaceEmbedIndex`. Omit `position`, `layout` and `perPage` to preserve the existing block and its display settings.

The caller needs permission to edit the document and read the database and replacement view. List the embeds again to check the selected block and its filtered rows. If someone already repaired it, the write returns a conflict and leaves their choice intact.

## Find shared work

Call `wp-mem/get-tree` with `{"section":"shared"}` for shared pages, including pages with active share links. See `sectionNotes.personal` for how WordPress roles affect access.

Call `wp-mem/list-databases` when opening the directory to get a current `recordCount` for each readable database. Compare it with `pagination.total` from `wp-mem/get-database` for the same account and an unfiltered table. A filtered view can have fewer records.

Call `wp-mem/search-workspace` with `{}` for the same initial results as opening Search. Filter with `q`, `type`, `author`, `from` and `to`. Reversed dates return a 400 error. The response includes `results`, `total` and `hasMore`. Use `limit` and `offset` to page beyond the first 25 matches.

Workspace Search covers pages, posts and comments. To find records, choose a readable database with `wp-mem/list-databases` and call `wp-mem/query-view` with its `databaseId` and a `search` phrase. The results respect the selected view and the caller’s access.

If nothing matches, use `recovery.suggestions` to broaden the search, browse accessible material or create a page when allowed. Only follow `browse-wiki` (`wp-mem/get-wiki-index`) or `browse-wiki-home:<id>` (`wp-mem/get-document`) when suggested; `recovery.wikiHomes` lists the exact readable handbook destinations for this viewer and stays empty when no authored or populated wiki is accessible. For direct links, use the current response’s `recovery.suggestedPages` for up to three readable documents. A cached page list can predate an access change.

## Workspace help

Call `wp-mem/get-workspace-help` with `{}` and read `pluginVersion` to check the installed wp-mem version shown in the help footer. The version is also included when a search has no matches.

Use `{"query":"shared"}` for role-aware guidance. Pass `pageId` for a readable page, post, record or database to match that screen’s active controls. `get-workspace-help` also shares the server’s `hasAccessibleWiki` decision and `wikiHomes` destinations with navigation.

## Pages, references, backlinks and Team Wiki

- **Moving pages (`#22`):** Prefer stable page IDs (`wp-mem/get-document`, `wp-mem/move-page`, workspace `#/read/{id}` routes) over path strings. Previous hierarchical paths resolve only when they map unambiguously to one readable page and never follow guessed same-slug targets or denied pages.
- **Duplicating pages (`#23`):** `wp-mem/duplicate-page` copies only allowlisted page settings and content metadata with fresh block IDs, starts an independent draft with no inherited sharing grants, links, invites or editorial discussions, and returns both `workspaceEditUrl` and `embedEditUrl`.
- **Links between pages (`#24`, `#491`):** `wp-mem/search-link-targets` shares the workspace read-permission lookup with the block editor’s `[[` shortcut and link picker (`/wp-mem/v1/link-targets`) without broadening public `/wp/v2/search`. It finds readable Public, Internal, Private, draft and individually granted pages even when many inaccessible matches sort earlier, excludes trashed and password-locked pages, uses ID-based URLs for non-public targets, and protects generated labels, paths and counts on wider-audience sources or after access changes. Use `wp-mem/format-inline-text` to add, retarget or remove inline links while preserving custom text.
- **Standalone page references (`#25`):** `wp-mem/insert-page-reference` stores core entity references (`core/navigation-link` `id` and `core/button` `metadata.wpMemTargetPageId`). `wp-mem/get-document-blocks` and rendered documents refresh default labels on target rename, preserve custom button text, keep arbitrary external URLs untouched, and omit trashed or unreadable targets.
- **Backlinks and related planning pages (`#26`, `#379`):** `wp-mem/get-backlinks` reconciles moved post-name paths, workspace `#/read/{id}` links and page-scoped sharing grants without disclosing restricted titles or counts. `wp-mem/get-document` also returns permission-filtered `relatedPages` (`linked_from`, `links_to`, `sibling`, `also_linked`) and `wiki` review context so agents and readers can move across connected pages without returning to Home.
- **Team Wiki (`#38`, `#492`, `#493`, `#494`, `#495`, `#496`, `#497`, `#498`, `#499`)** — Use `wp-mem/list-wiki-homes` to discover readable homes. Check `wiki.isHome`, `wiki.canManageHome` and `wiki.hasEmbeddedIndex` with `wp-mem/get-document`. An index rendered by a synced pattern also counts as embedded.
  - For navigation, read `wikiHomes` from `wp-mem/get-tree`, `wp-mem/get-wiki-index` or `wp-mem/get-workspace-help`. Empty search results include the same shortcuts in `recovery.wikiHomes`. Only readable handbooks with content appear here. The index's `homes` list also includes blank homes for setup.
  - Follow each shortcut's `route`. Open a handbook with `wp-mem/get-document` using its `id`, or open a curated index with `wp-mem/get-wiki-index`. Use `wp-mem/pin-page` to keep a handbook in Favorites. Unpinning restores its sidebar shortcut.
  - Call `wp-mem/set-wiki-home` with `{"pageId":42,"enabled":true}` to enable a wiki, or pass `false` to undo it. Both require `edit_pages` and edit access to that page. The page keeps its ID, URL, blocks, hierarchy, revisions, ownership, permissions, links and review history.
  - Both actions return the same `wiki` details as `wp-mem/get-document`. If `wiki.hasEmbeddedIndex` is true, the reader can already see an index in the page content. Skip adding a second index.
  - Pass `rootPageId` to `wp-mem/get-wiki-index` to browse one home. New homes include readable uncategorized pages and links to nested homes. Existing curated roots keep their section rules until an editor opts in. Each handbook starts with Guides, Policies and Decisions.
  - For All pages, call `wp-mem/get-wiki-index` with `{"rootPageId":42,"view":"all_pages"}`. For Pages I own that need review, use `{"rootPageId":42,"view":"owned","reviewStatus":"needs_review"}`. The owner is the credited WordPress author (`post_author`), independent of the reviewer. Open a row with `wp-mem/get-document` using its `id`.
  - Use `query`, `ownerId`, `ownedByMe`, `section`, `reviewStatus`, `sortBy`, `sortDirection`, `page` and `perPage` to narrow or sort the list. `items` contains the requested page. `pagination`, `owners` and `availableSections` reflect permitted data. Inventory requires a readable path to the wiki. Home may also show a directly shared page under a private folder while hiding the folder and section.
  - The response separates the displayed `rootPageId` from the saved `configuredRootPageId`, which is zero when unset or inaccessible. Only use `wp-mem/set-wiki-root` to change the site setting. Clearing it with `{"rootPageId":0}` returns the first readable home, or an empty index if none is available.
  - Use `wp-mem/manage-wiki-sections` to add, rename or remove sections in one handbook. Use `wp-mem/set-wiki-page-section` to assign a page or pass `section: ""` to clear its assignment. These actions preserve authorship, publication and review history.
  - On an existing page, WordPress REST saves that include other page edits or metadata ignore `_wp_mem_wiki_category` so an older editor tab cannot undo a new assignment. Use the section ability for changes. Legacy clients can still set the category on creation or in a separate category-only request.
  - Call `wp-mem/review-wiki-page` for a review decision. Omit both `section` and `category` to leave the assignment alone. The ability accepts matching pairs such as `{"section":"guides","category":"guide"}` and rejects conflicting values. An editor who cannot read the handbook can still review an editable page, but cannot see or change its section.
  - If another reviewer is saving the same page, the decision returns `wp_mem_review_busy` (HTTP 409) without changing the review. Read the latest page and review with `wp-mem/get-document` before deciding whether to submit again.
  - **Review after edits (#495)** applies to verified pages inside and outside wikis. After `wp-mem/update-document`, a collaborative save or `wp-mem/restore-revision`, read `wiki.reviewStatus` and `wiki.reviewStatusReason` with `wp-mem/get-document`. A changed title or body normally gives `needs_review` and `content_changed`. The last reviewer, date and note remain visible. A move, a change of author, an unchanged save or an autosave confined to a revision leaves verification alone. Reverting an edit cannot renew it. Review the saved version, then explicitly call `wp-mem/review-wiki-page` with `status: "verified"` to start a new baseline.
  - Administrators can use **Workspace administration → Verification change threshold (%)**, or read `wp-mem/get-workspace-settings` and pass e.g. `{"verificationChangeThreshold":5}` to `wp-mem/update-workspace-settings`. Use a whole number from 0 to 100. The default 0 requests review for any change. With a threshold of 5, adding five bytes to a 100-byte body keeps verification. A sixth byte, even in a later save, requests review.
  - wp-mem compares the saved title and block markup separately against the last explicitly verified WordPress revision. For equal lengths, count differing UTF-8 byte positions. Otherwise remove the common prefix and non-overlapping suffix and count the longer remaining span. This conservatively includes unchanged bytes between separate insertions. Either field triggers review when its count divided by its original byte length strictly exceeds the threshold. This includes links, media IDs and block attributes. Adding to an empty field always counts. If the revision is absent or pruned, the next real edit requests review. This automatic rule is specific to wp-mem.
  - To set a verification deadline, call `wp-mem/review-wiki-page` with `status: "verified"` and a future `expiresAt`. Supply an ISO 8601 timestamp with an offset or Z, or a date or time in the site’s time zone (`YYYY-MM-DD` at midnight or `YYYY-MM-DDTHH:MM`). Omit the deadline or pass `null` or `""` to verify indefinitely.
  - At the deadline, `wp-mem/get-document` and `wp-mem/get-wiki-index` report `reviewStatus: "needs_review"` and `reviewExpired: true` even if WP-Cron runs late. Check `reviewExpiresAt` for UTC, `reviewExpiresAtLocal` and `siteTimezone` for local time, and `reviewedBy` and `reviewedAt` for the last human review.
  - WP-Cron checks the current credited author’s access before sending a reminder. Use `wp-mem/get-inbox` to read it. Check or change `pageOwner` channels with `wp-mem/get-notification-preferences` and `wp-mem/set-notification-preferences`. Re-verifying replaces the deadline and resolves any outstanding reminder.
  - When a page moves between handbooks, the section carries over only if its key and label match. A backup restore with `duplicateHandling: "skip"` keeps local assignments. With `"update"`, the restored assignment uses the archived handbook reference when available.

## Notifications, email delivery and follow-ups

- Call `wp-mem/get-notification-preferences` and `wp-mem/set-notification-preferences` to inspect or update only the connected account’s per-site inbox and email choices for `mentions`, `replies`, and explicit `pageOwner` activity on authored pages ([#351](https://github.com/WEELO-Factory/wp-mem/issues/351)). Unsupported account or site selectors are rejected with HTTP 400 on both Abilities REST/MCP and the direct REST routes.
- **Core schema boolean conversion:** WordPress core’s Abilities REST schema validator (`rest_is_boolean()` / `rest_sanitize_boolean()`) normalizes boolean strings such as `"true"` and `"false"` to booleans before the ability callback runs. Send real JSON booleans in clients; the direct `/wp-mem/v1/notifications/preferences` JSON route validates types strictly and rejects boolean strings with HTTP 400.
- Site-wide email delivery ([#69](https://github.com/WEELO-Factory/wp-mem/issues/69)) respects both the independent workspace switches (`workspaceEmailsEnabled`, `workspaceReplyEmailsEnabled`) and WordPress **Settings → Discussion** switches (`commentsNotify` / `comments_notify` for comments and `notesNotify` / `wp_notes_notify` for editorial notes). Administrators with `manage_options` can read and update them via `wp-mem/get-workspace-settings` and `wp-mem/update-workspace-settings`.
- Call `wp-mem/get-inbox` to review both mention/reply notifications (`items`, `unread`) and paginated, permission-checked unresolved workspace follow-ups (`followUps`, `followUpCount`, `followUpPagination` — open/overdue database tasks and standalone tasks without a database, editor-only open notes, unchecked checklists, and pending review pages) even when notification activity is empty ([#68](https://github.com/WEELO-Factory/wp-mem/issues/68), [#397](https://github.com/WEELO-Factory/wp-mem/issues/397), [#421](https://github.com/WEELO-Factory/wp-mem/issues/421)). Pass `followUpPage` (1-based) and `followUpPerPage` (1–25, default 12) while `followUpPagination.hasMore` is true.

## Second-factor sign-in

Optional second-factor authentication ([#349](https://github.com/WEELO-Factory/wp-mem/issues/349)) integrates with the maintained official [Two Factor](https://wordpress.org/plugins/two-factor/) WordPress plugin (tested against `0.17.0` in the disposable test fixture; never bundled inside wp-mem).

- Call `wp-mem/get-two-factor-status` with `{}` to inspect only the connected account’s protection status, provider availability, remaining recovery code count and whether fresh browser proof is required.
- Call `wp-mem/start-two-factor-flow` with `{"action":"enroll"}`, `{"action":"manage"}`, `{"action":"recovery"}`, `{"action":"revalidate"}` or `{"action":"disable"}` to obtain the safe local WordPress handoff URL and steps for the user to finish in their browser. When enrolling from a password-only session, Two-Factor requires revalidating with a fresh second-factor code before generating recovery codes (follow the returned `recoveryRevalidateUrl` or call `start-two-factor-flow` with `{"action":"recovery"}` after Verify succeeds).
- Agents never receive TOTP secrets, `otpauth://` URIs, verification codes, recovery codes or login nonces, cannot inspect another user, and cannot enroll or disable protection without interactive browser proof.

## Verify the integration

The [test setup](../tests/e2e/README.md#run-locally) uses disposable WordPress and SQLite installs with intercepted mail. The ability suites use Node.js, PHP with DOM, GD, mbstring, PDO SQLite and ZIP, curl and unzip. They need no account, browser or hosted credentials.

```sh
node tests/abilities/run.mjs
node tests/abilities/run.mjs --mcp
node tests/abilities/run.mjs --mcp catalog workflows
```

The first command exercises the authenticated WordPress Abilities REST routes. The second uses the official [WordPress MCP Adapter](https://github.com/WordPress/mcp-adapter) in the fixture, including JSON-RPC discovery, descriptions and tool calls. The adapter is a test dependency. The third runs only discovery and cross-feature scenarios. Full runs fail if a registered ability has no successful call, a feature lacks a matching exercise or this index is stale. After intentional coverage changes, run `node tests/abilities/run.mjs --write-index` and review the diff.

Hosted verification is separate. On an authorized disposable site, compare the live names and schemas against the index, try the private document workflow, and verify that read-only callers cannot save changes. Respect site-level exclusions. A count of published abilities alone cannot establish that the account may execute them.

## Feature index

Feature links point to the original roadmap. The MCP issues record the gaps in wp-mem 0.0.5. Each suite link opens the assertions for that area. The [cross-feature tests](../tests/abilities/workflows.php) also follow command mappings, role changes, live embeds and exports.

**Reading WordPress blocks.** Discover `wp-mem/get-document` and pass `{"pageId":42}`. Use `readerLayout` to check the page’s width, title order and inherited font presets. Match each `readerBlocks` entry to `data-wp-mem-reader` in the same response’s `html` using `slotId`. Slots change between reads. The entries describe image crops, presentation MathML, ordered tab labels and the active index, confirmed YouTube or Vimeo players, and WordPress social icons. Columns, Cover content and captions remain in the HTML.

To check an edit, reopen the page with `get-document` after saving the blocks or assigning a template in WordPress. Editors can also inspect the saved source with `get-document-blocks`. A successful workspace read alone cannot establish that a visitor can open a link. Follow the published link while signed out to verify public access.

**My open assignments ([#749](https://github.com/WEELO-Factory/wp-mem/issues/749)).** Call `wp-mem/list-databases` and look for a person field with ID `owner` and a status field with ID `status` and a `Done` option. Display names can change. For each relevant database, call `wp-mem/query-view` with its ID in place of `42`. Home uses a table and replaces the saved filters so a calendar or a filtered view cannot hide assignments.

```json
{
  "databaseId": 42,
  "layout": "table",
  "replaceFilters": true,
  "filters": [
    { "field": "owner", "op": "is_me" },
    { "field": "status", "op": "neq", "value": "Done" }
  ],
  "page": 1,
  "perPage": 6
}
```

Follow `pagination.totalPages` and open a returned record with `wp-mem/get-record-context`. Report a failed query separately from an empty list.

**Quick filters and search ([#755](https://github.com/WEELO-Factory/wp-mem/issues/755), [#753](https://github.com/WEELO-Factory/wp-mem/issues/753)).** To narrow a saved view, use `wp-mem/list-presets` with `databaseId`. Check the visible rules, then pass the chosen `presetId` to `wp-mem/query-view` alongside the database and view IDs. Omit the preset to clear it. **Search records** uses the same query with `search`. **Search workspace** uses `wp-mem/search-workspace` with `q` for pages, posts and comments.

**Workspace appearance ([#452](https://github.com/WEELO-Factory/wp-mem/issues/452)).** Discover `wp-mem/get-account` and `wp-mem/update-account` in the [account settings](#launch-settings) abilities. Call `get-account` with `{}` to read `appearance`. Send `{"appearance":"dark"}` to `update-account` and check the returned value. Use `light` for a light workspace or `system` to follow the device again. The choice belongs to the signed-in user on the current site. Other account settings remain unchanged. The abilities reject requests to select another user.

**Home and Sidebar section order ([#765](https://github.com/WEELO-Factory/wp-mem/issues/765)).** Call `wp-mem/get-section-order` with `{}` to read your personal `home` and `sidebar` section orders along with `defaults`. Call `wp-mem/set-section-order` with `home` (`assignments`, `recents`, `favorites`, `pages`, `posts`, `databases`) and/or `sidebar` (`wikis`, `create`, `favorites`, `recents`, `personal`, `shared`, `databases`) lists of unique valid IDs. Omitted sections keep their canonical relative order, and passing an empty list resets that surface to default. Choices are isolated per signed-in user and per site.

**Links between readable pages ([#491](https://github.com/WEELO-Factory/wp-mem/issues/491)).** Call `wp-mem/search-link-targets` with `query` to find readable Public, Internal, Private, draft and individually shared pages using the same workspace read checks as Gutenberg’s `[[` shortcut and link picker. Link text with `wp-mem/format-inline-text` (`format: "link"`, `targetPageId`) or insert standalone references with `wp-mem/insert-page-reference`, then verify automatic backlinks with `wp-mem/get-backlinks` and `relatedPages` plus rendered links with `wp-mem/get-document` without configuring a wiki. A link grants no access; restricted targets use ID-based URLs and mask generated labels and paths when viewed without permission or saved in a wider-audience source.

**Find and resume work.** If `wp-mem/get-wiki-index` has no visible entries, call `wp-mem/search-workspace` with `q` to find accessible material without changing the wiki root. Page and post results include `isEmptyDraft`, `hasShares` and `visibility`. A draft containing only media or an embedded block can have a blank snippet and still contain work.

On an empty Home or Inbox, start with `recents` from `wp-mem/get-tree` and `wp-mem/search-workspace`. Recommend browsing only when `wp-mem/list-databases` returns a readable database. For an empty list, offer creation when `canCreate` is true or suggest asking a site administrator for access. Use `isEmptyDraft` to identify blank drafts before choosing a wiki root.

When `wp-mem/get-inbox` returns an empty `items` list, read `recents` from `wp-mem/get-tree`. The tree’s `pages`, `sections` and `recents`, and the `recents` returned by `wp-mem/record-page-visit`, use the same `isEmptyDraft` check as search. It considers only content visible to the caller.

**Database records ([#690](https://github.com/WEELO-Factory/wp-mem/issues/690), [#691](https://github.com/WEELO-Factory/wp-mem/issues/691), [#693](https://github.com/WEELO-Factory/wp-mem/issues/693)).** [Search inside the database](#find-shared-work) with `wp-mem/query-view`. Pass a result’s ID as `recordId` to `wp-mem/get-record-context` and read `record.fields` when `isRecord` is true. The page body is optional. If the context request fails or properties are unavailable, report that limitation instead of describing the record as empty.

**Create a record while consulting another ([#768](https://github.com/WEELO-Factory/wp-mem/issues/768)).** Read the source with `wp-mem/get-record-context` and check `database.canCreateRecord`. Keep the source separate from the draft. With approval, pass `database.id` as `databaseId`, the new `title`, chosen `fields` and intended `visibility` to `wp-mem/create-record`. Verify with `wp-mem/get-record` using the same `databaseId` and the **new** `record.id` as `recordId`.

To record a database visit, pass the record ID as `pageId` to `wp-mem/record-page-visit`. Check `recents` and `lastPageId` in `wp-mem/get-tree`. Unpinning a record leaves its visit in Recent. Losing access to either the record or its database removes the visit on the next read.

Pass a recent item's `id` as `pageId` to `wp-mem/get-document`. Both recent entries and documents expose `hasShares` for active grants or links. WordPress roles can still provide access to an unshared draft. Check `canEdit` on the document before using `wp-mem/update-document`. To inspect your access and who can reshare the page, use `wp-mem/get-page-sharing`.

**Database and record visibility ([#342](https://github.com/WEELO-Factory/wp-mem/issues/342)).** `wp-mem/create-database` and `wp-mem/create-record` default to `"visibility":"private"`, including for records in shared databases. Pass `"visibility":"workspace"` on each item you want to share. For example, `{"databaseId":42,"title":"Team agenda","visibility":"workspace"}` shares a record with readers of database 42. A record never grants access to its parent database.

Read `database.postStatus` or `record.postStatus` to confirm the result. `private` uses WordPress private page permissions. `publish` means shared within the signed-in workspace. Neither exposes these post types on the public website. A creator without permission to publish pages gets `draft` for either choice; when they hold scoped `edit` access to the parent database, they can list, reopen, and edit their own draft records until downgraded or revoked, while narrower private records stay restricted. Authorized readers of a page or record can also inspect associated attachment metadata via WordPress REST (`/wp/v2/media/{id}`) without granting write or `context=edit` access. [The workspace forms and direct REST routes](databases.md#who-can-read-a-new-database-or-record) have their own defaults.

<!-- Generated by node tests/abilities/run.mjs --write-index -->

| Catalog | Feature | MCP issue | Abilities under `wp-mem/` | Passing suites |
| --- | --- | --- | --- | --- |
| 003 | [Create a page inside a collection](https://github.com/WEELO-Factory/wp-mem/issues/4) | [#265](https://github.com/WEELO-Factory/wp-mem/issues/265) | `create-record`, `get-record` | [databases](../tests/abilities/databases.php), [visibility](../tests/abilities/visibility.php) |
| 041 | [Headings, lists, checklists, toggles, quotes, dividers and callouts](https://github.com/WEELO-Factory/wp-mem/issues/5) | [#266](https://github.com/WEELO-Factory/wp-mem/issues/266) | `get-document-blocks`, `insert-block`, `list-block-types`, `set-checklist-item` | [blocks](../tests/abilities/blocks.php) |
| 251 | [Inline text styles, links and code](https://github.com/WEELO-Factory/wp-mem/issues/6) | [#267](https://github.com/WEELO-Factory/wp-mem/issues/267) | `format-inline-text` | [blocks](../tests/abilities/blocks.php) |
| 281 | [Insert blocks with a slash menu](https://github.com/WEELO-Factory/wp-mem/issues/7) | [#268](https://github.com/WEELO-Factory/wp-mem/issues/268) | `insert-block`, `list-block-types` | [blocks](../tests/abilities/blocks.php) |
| 175 | [Type Markdown to format a block](https://github.com/WEELO-Factory/wp-mem/issues/8) | [#269](https://github.com/WEELO-Factory/wp-mem/issues/269) | `insert-markdown-blocks` | [blocks](../tests/abilities/blocks.php) |
| 042 | [Actions on individual blocks](https://github.com/WEELO-Factory/wp-mem/issues/9) | [#270](https://github.com/WEELO-Factory/wp-mem/issues/270) | `delete-blocks`, `duplicate-blocks`, `get-document-blocks`, `move-blocks` | [blocks](../tests/abilities/blocks.php) |
| 305 | [Convert one block type to another](https://github.com/WEELO-Factory/wp-mem/issues/10) | [#271](https://github.com/WEELO-Factory/wp-mem/issues/271) | `transform-block` | [blocks](../tests/abilities/blocks.php) |
| 043 | [Drag blocks into a new order](https://github.com/WEELO-Factory/wp-mem/issues/11) | [#272](https://github.com/WEELO-Factory/wp-mem/issues/272) | `get-document-blocks`, `move-blocks` | [blocks](../tests/abilities/blocks.php) |
| 193 | [Select several blocks together](https://github.com/WEELO-Factory/wp-mem/issues/12) | [#273](https://github.com/WEELO-Factory/wp-mem/issues/273) | `delete-blocks`, `duplicate-blocks`, `get-document-blocks`, `move-blocks` | [blocks](../tests/abilities/blocks.php) |
| 060 | [Formatted code snippets](https://github.com/WEELO-Factory/wp-mem/issues/13) | [#274](https://github.com/WEELO-Factory/wp-mem/issues/274) | `get-document-blocks`, `insert-block` | [blocks](../tests/abilities/blocks.php) |
| 291 | [Simple grids inside documents](https://github.com/WEELO-Factory/wp-mem/issues/14) | [#275](https://github.com/WEELO-Factory/wp-mem/issues/275) | `edit-table-block`, `get-document-blocks` | [blocks](../tests/abilities/blocks.php) |
| 124 | [Attach files to pages](https://github.com/WEELO-Factory/wp-mem/issues/15) | [#276](https://github.com/WEELO-Factory/wp-mem/issues/276) | `attach-file`, `get-media`, `list-page-media`, `upload-media` | [content](../tests/abilities/content.php), [hosted-media](../tests/abilities/hosted-media.php) |
| 178 | [Display images, files, audio and video in the page](https://github.com/WEELO-Factory/wp-mem/issues/16) | [#277](https://github.com/WEELO-Factory/wp-mem/issues/277) | `get-media`, `insert-media`, `list-page-media`, `upload-media` | [content](../tests/abilities/content.php), [hosted-media](../tests/abilities/hosted-media.php) |
| 157 | [Keyboard navigation and editing commands](https://github.com/WEELO-Factory/wp-mem/issues/17) | [#278](https://github.com/WEELO-Factory/wp-mem/issues/278) | `get-command-guide` | [navigation](../tests/abilities/navigation.php) |
| 073 | [High-contrast reading and editing](https://github.com/WEELO-Factory/wp-mem/issues/18) | [#279](https://github.com/WEELO-Factory/wp-mem/issues/279) | `get-contrast`, `set-contrast` | [content](../tests/abilities/content.php) |
| 299 | [Reusable page templates](https://github.com/WEELO-Factory/wp-mem/issues/19) | [#280](https://github.com/WEELO-Factory/wp-mem/issues/280) | `apply-page-template`, `create-page-template`, `get-page-template`, `list-page-templates`, `update-page-template` | [content](../tests/abilities/content.php) |
| 223 | [Create, organize and manage pages](https://github.com/WEELO-Factory/wp-mem/issues/20) | [#281](https://github.com/WEELO-Factory/wp-mem/issues/281) | `create-document`, `get-document`, `update-document` | [pages](../tests/abilities/pages.php) |
| 197 | [Nest pages under one another](https://github.com/WEELO-Factory/wp-mem/issues/21) | [#282](https://github.com/WEELO-Factory/wp-mem/issues/282) | `create-document`, `get-document`, `get-page-hierarchy`, `reorder-pages`, `update-document` | [pages](../tests/abilities/pages.php) |
| 192 | [Move a page to a new parent](https://github.com/WEELO-Factory/wp-mem/issues/22) | [#283](https://github.com/WEELO-Factory/wp-mem/issues/283) | `move-page` | [pages](../tests/abilities/pages.php) |
| 106 | [Make a copy of a page](https://github.com/WEELO-Factory/wp-mem/issues/23) | [#284](https://github.com/WEELO-Factory/wp-mem/issues/284) | `duplicate-page` | [pages](../tests/abilities/pages.php) |
| 222 | [Links between pages](https://github.com/WEELO-Factory/wp-mem/issues/24) | [#285](https://github.com/WEELO-Factory/wp-mem/issues/285) | `format-inline-text`, `search-link-targets` | [blocks](../tests/abilities/blocks.php) |
| 162 | [Standalone page references in a document](https://github.com/WEELO-Factory/wp-mem/issues/25) | [#286](https://github.com/WEELO-Factory/wp-mem/issues/286) | `insert-page-reference`, `search-link-targets` | [blocks](../tests/abilities/blocks.php) |
| 038 | [Backlinks to pages that cite the current page](https://github.com/WEELO-Factory/wp-mem/issues/26) | [#287](https://github.com/WEELO-Factory/wp-mem/issues/287) | `get-backlinks` | [pages](../tests/abilities/pages.php) |
| 074 | [Copy a link to a specific block](https://github.com/WEELO-Factory/wp-mem/issues/27) | [#288](https://github.com/WEELO-Factory/wp-mem/issues/288) | `get-block-link`, `resolve-block-link` | [pages](../tests/abilities/pages.php) |
| 047 | [Show the path to parent pages](https://github.com/WEELO-Factory/wp-mem/issues/28) | [#289](https://github.com/WEELO-Factory/wp-mem/issues/289) | `get-document`, `get-page-hierarchy`, `move-page` | [pages](../tests/abilities/pages.php) |
| 274 | [A sidebar for browsing pages](https://github.com/WEELO-Factory/wp-mem/issues/29) | [#290](https://github.com/WEELO-Factory/wp-mem/issues/290) | `get-section-order`, `get-tree`, `set-section-order`, `set-tree-branch` | [navigation](../tests/abilities/navigation.php), [section-order](../tests/abilities/section-order.php) |
| 276 | [Separate personal and shared areas in the sidebar](https://github.com/WEELO-Factory/wp-mem/issues/30) | [#291](https://github.com/WEELO-Factory/wp-mem/issues/291) | `get-tree` | [navigation](../tests/abilities/navigation.php) |
| 120 | [Pin frequently used pages](https://github.com/WEELO-Factory/wp-mem/issues/31) | [#292](https://github.com/WEELO-Factory/wp-mem/issues/292) | `get-tree`, `pin-page` | [navigation](../tests/abilities/navigation.php) |
| 242 | [Reopen recently visited pages](https://github.com/WEELO-Factory/wp-mem/issues/32) | [#293](https://github.com/WEELO-Factory/wp-mem/issues/293) | `get-tree`, `record-page-visit` | [navigation](../tests/abilities/navigation.php) |
| 238 | [Capture a note or task immediately](https://github.com/WEELO-Factory/wp-mem/issues/33) | [#294](https://github.com/WEELO-Factory/wp-mem/issues/294) | `discard-capture-draft`, `find-capture-matches`, `list-capture-destinations`, `quick-capture`, `request-capture-access`, `save-capture-draft` | [navigation](../tests/abilities/navigation.php) |
| 125 | [Find text in the current document](https://github.com/WEELO-Factory/wp-mem/issues/34) | [#295](https://github.com/WEELO-Factory/wp-mem/issues/295) | `find-in-document` | [pages](../tests/abilities/pages.php) |
| 322 | [Search across the workspace](https://github.com/WEELO-Factory/wp-mem/issues/35) | [#296](https://github.com/WEELO-Factory/wp-mem/issues/296) | `search-workspace` | [navigation](../tests/abilities/navigation.php) |
| 261 | [Narrow search by person, date or content type](https://github.com/WEELO-Factory/wp-mem/issues/36) | [#297](https://github.com/WEELO-Factory/wp-mem/issues/297) | `search-workspace` | [navigation](../tests/abilities/navigation.php) |
| 240 | [Jump to a page from the keyboard](https://github.com/WEELO-Factory/wp-mem/issues/37) | [#298](https://github.com/WEELO-Factory/wp-mem/issues/298) | `jump-to-page` | [navigation](../tests/abilities/navigation.php) |
| 316 | [A shared wiki for team knowledge](https://github.com/WEELO-Factory/wp-mem/issues/38) | [#299](https://github.com/WEELO-Factory/wp-mem/issues/299) | `get-wiki-index`, `list-wiki-homes`, `manage-wiki-sections`, `review-wiki-page`, `set-wiki-home`, `set-wiki-page-section`, `set-wiki-root` | [navigation](../tests/abilities/navigation.php), [wiki-changes](../tests/abilities/wiki-changes.php), [wiki-expiry](../tests/abilities/wiki-expiry.php), [wiki-homes](../tests/abilities/wiki-homes.php) |
| 143 | [In-product help and documentation](https://github.com/WEELO-Factory/wp-mem/issues/39) | [#300](https://github.com/WEELO-Factory/wp-mem/issues/300) | `get-workspace-help` | [navigation](../tests/abilities/navigation.php) |
| 095 | [Store records as pages in a database](https://github.com/WEELO-Factory/wp-mem/issues/40) | [#301](https://github.com/WEELO-Factory/wp-mem/issues/301) | `create-record`, `get-database`, `get-record`, `get-record-context`, `update-record` | [databases](../tests/abilities/databases.php), [visibility](../tests/abilities/visibility.php) |
| 092 | [Typed fields and automatic metadata](https://github.com/WEELO-Factory/wp-mem/issues/41) | [#302](https://github.com/WEELO-Factory/wp-mem/issues/302) | `create-database`, `create-record`, `get-database`, `get-record`, `update-database`, `update-record` | [databases](../tests/abilities/databases.php) |
| 134 | [Open a database as its own page](https://github.com/WEELO-Factory/wp-mem/issues/42) | [#303](https://github.com/WEELO-Factory/wp-mem/issues/303) | `create-database`, `delete-database`, `get-database`, `list-databases`, `update-database` | [databases](../tests/abilities/databases.php), [visibility](../tests/abilities/visibility.php) |
| 151 | [Place a database inside a document](https://github.com/WEELO-Factory/wp-mem/issues/43) | [#304](https://github.com/WEELO-Factory/wp-mem/issues/304) | `embed-database`, `list-embedded-databases`, `remove-embedded-database` | [views](../tests/abilities/views.php) |
| 163 | [Show a linked view of an existing database](https://github.com/WEELO-Factory/wp-mem/issues/44) | [#305](https://github.com/WEELO-Factory/wp-mem/issues/305) | `embed-database`, `list-embedded-databases`, `remove-embedded-database` | [views](../tests/abilities/views.php) |
| 293 | [View records in an editable table](https://github.com/WEELO-Factory/wp-mem/issues/45) | [#306](https://github.com/WEELO-Factory/wp-mem/issues/306) | `create-record`, `query-view`, `update-record` | [views](../tests/abilities/views.php) |
| 164 | [Compact list of records](https://github.com/WEELO-Factory/wp-mem/issues/46) | [#307](https://github.com/WEELO-Factory/wp-mem/issues/307) | `create-record`, `query-view`, `update-record` | [views](../tests/abilities/views.php) |
| 045 | [Kanban board grouped by status](https://github.com/WEELO-Factory/wp-mem/issues/47) | [#308](https://github.com/WEELO-Factory/wp-mem/issues/308) | `create-record`, `query-view`, `update-record` | [views](../tests/abilities/views.php) |
| 056 | [Plot dated records on a calendar](https://github.com/WEELO-Factory/wp-mem/issues/48) | [#309](https://github.com/WEELO-Factory/wp-mem/issues/309) | `create-record`, `query-view`, `update-record` | [views](../tests/abilities/views.php) |
| 312 | [Save view layouts, sorting and grouping](https://github.com/WEELO-Factory/wp-mem/issues/49) | [#310](https://github.com/WEELO-Factory/wp-mem/issues/310) | `create-view`, `delete-view`, `list-views`, `update-view` | [views](../tests/abilities/views.php) |
| 097 | [Filter operators for database fields](https://github.com/WEELO-Factory/wp-mem/issues/50) | [#311](https://github.com/WEELO-Factory/wp-mem/issues/311) | `create-view`, `list-presets`, `list-views`, `query-view`, `update-view` | [views](../tests/abilities/views.php) |
| 239 | [Apply common filters in one click](https://github.com/WEELO-Factory/wp-mem/issues/51) | [#312](https://github.com/WEELO-Factory/wp-mem/issues/312) | `create-preset`, `delete-preset`, `list-presets`, `query-view`, `update-preset` | [views](../tests/abilities/views.php) |
| 234 | [Choose the fields shown in each view](https://github.com/WEELO-Factory/wp-mem/issues/52) | [#313](https://github.com/WEELO-Factory/wp-mem/issues/313) | `create-view`, `list-views`, `query-view`, `update-view` | [views](../tests/abilities/views.php) |
| 093 | [Find a record within one database](https://github.com/WEELO-Factory/wp-mem/issues/53) | [#314](https://github.com/WEELO-Factory/wp-mem/issues/314) | `query-view` | [views](../tests/abilities/views.php) |
| 244 | [Link records across databases](https://github.com/WEELO-Factory/wp-mem/issues/54) | [#315](https://github.com/WEELO-Factory/wp-mem/issues/315) | `create-database`, `create-record`, `get-record`, `list-relation-options`, `update-database`, `update-record` | [databases](../tests/abilities/databases.php) |
| 307 | [Show a relationship from both ends](https://github.com/WEELO-Factory/wp-mem/issues/55) | [#316](https://github.com/WEELO-Factory/wp-mem/issues/316) | `create-database`, `create-record`, `get-record`, `list-relation-options`, `update-database`, `update-record` | [databases](../tests/abilities/databases.php) |
| 096 | [Templates for recurring database entries](https://github.com/WEELO-Factory/wp-mem/issues/56) | [#317](https://github.com/WEELO-Factory/wp-mem/issues/317) | `create-database-template`, `delete-database-template`, `list-database-templates`, `update-database-template` | [databases](../tests/abilities/databases.php) |
| 254 | [Use a template for a new record’s page](https://github.com/WEELO-Factory/wp-mem/issues/57) | [#318](https://github.com/WEELO-Factory/wp-mem/issues/318) | `create-record`, `list-database-templates` | [databases](../tests/abilities/databases.php) |
| 091 | [Optimize loading for large database views](https://github.com/WEELO-Factory/wp-mem/issues/58) | [#319](https://github.com/WEELO-Factory/wp-mem/issues/319) | `query-view` | [views](../tests/abilities/views.php) |
| 270 | [Share a page through a permission-aware link](https://github.com/WEELO-Factory/wp-mem/issues/59) | [#320](https://github.com/WEELO-Factory/wp-mem/issues/320) | `create-share-link`, `get-page-sharing`, `list-shared-pages`, `redeem-share-token`, `revoke-share-link` | [sharing](../tests/abilities/sharing.php) |
| 141 | [Invite an outside collaborator to one page](https://github.com/WEELO-Factory/wp-mem/issues/60) | [#321](https://github.com/WEELO-Factory/wp-mem/issues/321) | `create-page-invite`, `get-page-sharing`, `grant-page-access`, `list-shared-pages`, `redeem-share-token`, `revoke-page-grant`, `revoke-page-invite`, `update-page-grant` | [sharing](../tests/abilities/sharing.php) |
| 165 | [Edit the same page together in real time](https://github.com/WEELO-Factory/wp-mem/issues/61) | [#322](https://github.com/WEELO-Factory/wp-mem/issues/322) | `apply-live-edits`, `get-live-session`, `get-page-sharing`, `get-page-sync`, `save-page-sync` | [sharing](../tests/abilities/sharing.php) |
| 228 | [Show other editors’ presence on the page](https://github.com/WEELO-Factory/wp-mem/issues/62) | [#323](https://github.com/WEELO-Factory/wp-mem/issues/323) | `get-page-presence`, `get-page-sharing`, `heartbeat-page-presence`, `leave-page-presence` | [sharing](../tests/abilities/sharing.php) |
| 064 | [Discuss a page in comments](https://github.com/WEELO-Factory/wp-mem/issues/63) | [#324](https://github.com/WEELO-Factory/wp-mem/issues/324) | `add-comment`, `get-discussions`, `set-discussion-settings` | [discussions](../tests/abilities/discussions.php) |
| 150 | [Attach comments to selected text](https://github.com/WEELO-Factory/wp-mem/issues/64) | [#325](https://github.com/WEELO-Factory/wp-mem/issues/325) | `add-note`, `get-discussions`, `reply-note` | [discussions](../tests/abilities/discussions.php) |
| 063 | [Resolve and reopen discussion threads](https://github.com/WEELO-Factory/wp-mem/issues/65) | [#326](https://github.com/WEELO-Factory/wp-mem/issues/326) | `get-discussions`, `set-note-status` | [discussions](../tests/abilities/discussions.php) |
| 183 | [Mention people, pages and dates in text](https://github.com/WEELO-Factory/wp-mem/issues/66) | [#327](https://github.com/WEELO-Factory/wp-mem/issues/327) | `add-comment`, `add-note`, `get-page-mentions`, `insert-page-mention`, `reply-note`, `suggest-mentions` | [discussions](../tests/abilities/discussions.php) |
| 201 | [Notify people about mentions and replies](https://github.com/WEELO-Factory/wp-mem/issues/67) | [#328](https://github.com/WEELO-Factory/wp-mem/issues/328) | `add-comment`, `add-note`, `get-inbox`, `reply-note` | [discussions](../tests/abilities/discussions.php) |
| 148 | [One inbox for updates](https://github.com/WEELO-Factory/wp-mem/issues/68) | [#329](https://github.com/WEELO-Factory/wp-mem/issues/329) | `get-inbox`, `mark-inbox-read` | [discussions](../tests/abilities/discussions.php) |
| 111 | [Deliver important alerts by email](https://github.com/WEELO-Factory/wp-mem/issues/69) | [#330](https://github.com/WEELO-Factory/wp-mem/issues/330) | `add-comment`, `add-note`, `create-page-invite`, `get-notification-preferences`, `get-workspace-settings`, `reply-note`, `set-notification-preferences`, `update-workspace-settings` | [discussions](../tests/abilities/discussions.php), [sharing](../tests/abilities/sharing.php) |
| 326 | [Bring in a ZIP archive](https://github.com/WEELO-Factory/wp-mem/issues/70) | [#331](https://github.com/WEELO-Factory/wp-mem/issues/331) | `import-content`, `preview-import` | [hosted-media](../tests/abilities/hosted-media.php), [transfer](../tests/abilities/transfer.php) |
| 174 | [Read Markdown and plain-text files](https://github.com/WEELO-Factory/wp-mem/issues/71) | [#332](https://github.com/WEELO-Factory/wp-mem/issues/332) | `import-content`, `preview-import` | [transfer](../tests/abilities/transfer.php) |
| 077 | [Turn CSV files into databases](https://github.com/WEELO-Factory/wp-mem/issues/72) | [#333](https://github.com/WEELO-Factory/wp-mem/issues/333) | `import-content`, `preview-import` | [transfer](../tests/abilities/transfer.php) |
| 218 | [Download individual pages in usable formats](https://github.com/WEELO-Factory/wp-mem/issues/73) | [#334](https://github.com/WEELO-Factory/wp-mem/issues/334) | `export-page` | [transfer](../tests/abilities/transfer.php) |
| 090 | [Download a database or view as CSV](https://github.com/WEELO-Factory/wp-mem/issues/74) | [#335](https://github.com/WEELO-Factory/wp-mem/issues/335) | `export-database` | [transfer](../tests/abilities/transfer.php) |
| 303 | [Recover deleted pages from the trash](https://github.com/WEELO-Factory/wp-mem/issues/75) | [#336](https://github.com/WEELO-Factory/wp-mem/issues/336) | `list-trash`, `restore-trashed-page`, `trash-page` | [transfer](../tests/abilities/transfer.php) |
| 310 | [Inspect and restore earlier page revisions](https://github.com/WEELO-Factory/wp-mem/issues/76) | [#337](https://github.com/WEELO-Factory/wp-mem/issues/337) | `compare-revisions`, `list-revisions`, `restore-revision` | [transfer](../tests/abilities/transfer.php) |

### Launch settings

Each issue covers the feature and its agent workflow. Suite links appear when the implementation has passing coverage.

- **[001 · Personal account controls](https://github.com/WEELO-Factory/wp-mem/issues/347)** · `get-account`, `update-account` · [Tests](../tests/abilities/launch-347.php)

- **[170 · Sign-in options](https://github.com/WEELO-Factory/wp-mem/issues/348)** · `get-sign-in-options`, `request-password-reset` · [Tests](../tests/abilities/launch-348.php)

- **[306 · A second verification step at sign-in](https://github.com/WEELO-Factory/wp-mem/issues/349)** · `get-two-factor-status`, `start-two-factor-flow` · [Tests](../tests/abilities/launch-349.php)

- **[269 · Review devices and end sessions](https://github.com/WEELO-Factory/wp-mem/issues/350)** · `list-sessions`, `revoke-other-sessions`, `revoke-session` · [Tests](../tests/abilities/launch-350.php)

- **[200 · Choose notification channels and events](https://github.com/WEELO-Factory/wp-mem/issues/351)** · `get-notification-preferences`, `set-notification-preferences` · [Tests](../tests/abilities/launch-351.php)

- **[323 · Workspace administration](https://github.com/WEELO-Factory/wp-mem/issues/352)** · `add-workspace-member`, `get-workspace-settings`, `list-workspace-members`, `remove-workspace-member`, `update-workspace-settings` · [Tests](../tests/abilities/launch-352.php)

- **[227 · Access to read, comment, edit or manage content](https://github.com/WEELO-Factory/wp-mem/issues/353)** · `get-page-sharing`, `grant-page-access`, `revoke-page-grant`, `update-page-grant` · [Tests](../tests/abilities/launch-353.php)

- **[224 · Initial access for new pages](https://github.com/WEELO-Factory/wp-mem/issues/354)** · `clear-initial-access-policy`, `create-document`, `get-initial-access-policy`, `preview-initial-access`, `set-initial-access-policy` · [Tests](../tests/abilities/launch-354.php)

- **[272 · Who can share content with others](https://github.com/WEELO-Factory/wp-mem/issues/355)** · `create-page-invite`, `create-share-link`, `get-page-sharing`, `get-resharing-policy`, `grant-page-access`, `revoke-page-grant`, `revoke-page-invite`, `revoke-share-link`, `set-resharing-policy`, `update-page-grant` · [Tests](../tests/abilities/launch-355.php)

- **[252 · Roles and their capabilities](https://github.com/WEELO-Factory/wp-mem/issues/356)** · `change-member-role`, `get-role-capabilities`, `list-member-roles` · [Tests](../tests/abilities/launch-356.php)

- **[140 · Guest accounts scoped to individual pages](https://github.com/WEELO-Factory/wp-mem/issues/357)** · `create-page-invite`, `get-page-sharing`, `inspect-page-invite`, `list-shared-pages`, `redeem-share-token`, `revoke-page-invite` · [Tests](../tests/abilities/launch-357.php)

- **[142 · Review and revoke guest access](https://github.com/WEELO-Factory/wp-mem/issues/358)** · `list-guest-access`, `revoke-guest-access`, `revoke-guest-item` · [Tests](../tests/abilities/launch-358.php)

- **[072 · Transfer ownership when a member leaves](https://github.com/WEELO-Factory/wp-mem/issues/359)** · `list-ownership-transfer-members`, `preview-ownership-transfer`, `transfer-ownership` · [Tests](../tests/abilities/launch-359.php)

- **[039 · Back up the workspace and recover from failure](https://github.com/WEELO-Factory/wp-mem/issues/360)** · `create-workspace-backup`, `delete-workspace-backup`, `get-backup-status`, `restore-workspace-backup`, `validate-workspace-backup` · [Tests](../tests/abilities/launch-360.php)

- **[321 · Export the complete workspace](https://github.com/WEELO-Factory/wp-mem/issues/361)** · `delete-workspace-export`, `export-workspace`, `get-workspace-export` · [Tests](../tests/abilities/launch-361.php)
