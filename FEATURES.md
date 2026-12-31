# wp-mem feature priorities

**Proposed scope for an open source alternative to Notion** · 15 December 2026

Start with individuals and small teams who want to move their existing work, write together, maintain a wiki and track projects. They should be able to do all of that in a browser without paying for an AI service.

| Group | Entries | Decision rule |
| --- | ---: | --- |
| [1. User-facing must-haves](#1-user-facing-must-haves) | 73 | Essential to complete those everyday tasks or to keep control of the work. |
| [2. User-facing nice-to-haves](#2-user-facing-nice-to-haves) | 185 | A useful shortcut, a specialized workflow or a separate product that can wait. |
| [3. Settings and administration](#3-settings-and-administration) | 68 | Personal preferences, access rules, workspace operations and service configuration. **15** marked **Launch** are needed for the initial release. |
| **Total** | **326** | **Every source entry appears in exactly one group.** |

**A test for the first release.** Import a real project from a [Notion Markdown and CSV export](https://www.notion.com/help/export-your-content). Open the brief and follow its internal links. Invite a reviewer to comment on one paragraph without exposing private notes. Assign a dated task and move it on the board. The same record should update in the table and calendar. Restore a previous edit, then export the project with its files.

**Migration is a product requirement.** The catalog has a generic ZIP importer. For wp-mem, that entry should cover Notion’s folder structure, Markdown, CSV, linked assets and page references. Report anything that cannot be reconstructed from the archive. This test uses the existing import entries.

**How to read the inventory.** The numbers link to the individual cards in [Notion’s feature catalog](https://www.notion.com/product/all-features) in the alphabetical order captured on 15 December 2026. The feature wording, groups and reasons are specific to wp-mem. Overlapping cards stay separate for traceability. One implementation may cover several entries.

## WordPress core coverage

**Reviewed 16 December 2026 against [WordPress 7.2](https://wordpress.org/documentation/wordpress-version/version-7-2/).** The baseline is a self-hosted single site with its bundled block theme, Ipsum. Normal settings and the appropriate built-in user role count. Plugins (including Gutenberg), WordPress.com services, optional Multisite, experiments and custom development are outside this baseline.

| Catalog group | Yes | Partial | No | Total |
| --- | ---: | ---: | ---: | ---: |
| User-facing must-haves | 27 | 26 | 20 | 73 |
| User-facing nice-to-haves | 23 | 32 | 130 | 185 |
| Settings and administration | 8 | 16 | 44 | 68 |
| **All entries** | **58** | **74** | **194** | **326** |

**Yes** means a user can do the stated job in core. **Partial** means core covers a useful part of the task and the row identifies the missing part. **No** means the requested capability needs something extra. A developer API alone counts only when the feature itself is a developer tool. The ratings assess the wp-mem wording in each row.

**The proposed launch scope** combines 73 user-facing must-haves and the 15 admin controls already marked **Launch**. Of these 88 entries, 31 are available in full, 33 in part and 24 are missing. Several entries can draw on the same core feature.

**Where the distinction matters**

- **Editing and access.** [Notes](https://wordpress.org/documentation/article/notes/) already supports feedback on selected text, mentions and resolved threads. Participants need editing rights. A guest who can comment on just one page needs a narrower permission model. Core uses [post locks][wp-lock] and keeps [simultaneous editing behind a flag][wp-enable].
- **Databases.** [Page management][wp-data] includes table, grid and list layouts. [Query Loop][wp-query] can reuse content on several pages. The gap is letting people define collections, edit fields in place and link records. The [Calendar block][wp-dateblock] shows publication dates.
- **Migration.** The editor [converts pasted Markdown][wp-paste]. [Tools → Import][wp-import] offers plugins. [Tools → Export][wp-export] writes WordPress eXtended RSS (WXR) with references to media. Importing a Notion archive or recovering a complete site requires additional tools.

**Evidence.** Each rating links to documentation or versioned source. For missing features the link identifies the closest core facility checked. The review covers the [stable release][wp-corearchive], including all 115 [bundled block manifests][wp-registry], editor registration and admin screens. The editor [filters experimental blocks][wp-headers], and some shipped actions [require the Gutenberg plugin][wp-duplicate].

## 1. User-facing must-haves

The goal is a workspace people can move into, use every day and take their data out of. The scope below describes the smallest useful version of each capability.

### Writing and editing (16)

| Source | Feature for wp-mem | Core | What WordPress provides or lacks | Why it matters |
| --- | --- | --- | --- | --- |
| [003](https://www.notion.com/product/all-features#feature-1cWivCe8yw2h9dtDMz5dju) | Create a page inside a collection | [Partial][wp-pages] | Add a Page and choose its parent. There is no user-defined collection or database to add it to. | A new note or task should start in the right place. Automatic creation can follow. |
| [041](https://www.notion.com/product/all-features#feature-70vWIKK86BS41uXw7MzyPC) | Headings, lists, checklists, toggles, quotes, dividers and callouts | [Partial][wp-registry] | Heading, List, Details, Accordion, Quote and Separator ship. A styled Group can serve as a callout. Lists lack task checkboxes. | These building blocks cover meeting notes, outlines, procedures and checklists. |
| [251](https://www.notion.com/product/all-features#feature-3gvcaeFxRkq0Rxt3r1HDf8) | Inline text styles, links and code | [Yes][wp-editor] | The rich text toolbar supports emphasis, links, highlights and inline code. | A paragraph needs emphasis and references without splitting it into more blocks. |
| [281](https://www.notion.com/product/all-features#feature-4XVBRIYjxuD2TqYBnaRZbl) | Insert blocks with a slash menu | [Yes][wp-blockadd] | Type a slash in an empty paragraph to search for and insert blocks. | A new user can discover available blocks without leaving the keyboard. |
| [175](https://www.notion.com/product/all-features#feature-2Gr4SzDhf9dE4lvmwcKrWZ) | Type Markdown to format a block | [Yes][wp-markdown] | Typing prefixes such as # or a list marker followed by a space transforms the block. | Familiar shortcuts keep writing fast when moving between prose and lists. |
| [042](https://www.notion.com/product/all-features#feature-5ZLWe2TEnkDhKJY0Xn3M7x) | Actions on individual blocks | [Yes][wp-blockoptions] | The block menu offers copy, duplicate, move and delete. | Copying, duplicating and deleting a paragraph should work the same way for every block type. |
| [305](https://www.notion.com/product/all-features#feature-3eC9E7VjaMF6hhsmdLVYAr) | Convert one block type to another | [Yes][wp-editor] | Transform switches between compatible block types. Available conversions depend on the block. | A list can become a checklist without losing text or links. |
| [043](https://www.notion.com/product/all-features#feature-347kM8DMFXq7qqUiwueq8M) | Drag blocks into a new order | [Yes][wp-editor] | Drag blocks on the canvas or reorder them in List View. | Authors can reorganize a draft without cutting and pasting. |
| [193](https://www.notion.com/product/all-features#feature-4Tzivxz7q39l3lY3kJq8MX) | Select several blocks together | [Yes][wp-shortcut] | Select a range of blocks and move, duplicate or delete them together. | Moving a section one paragraph at a time makes long documents painful. |
| [060](https://www.notion.com/product/all-features#feature-4Xzh3dovzb1TbTJyJOLiOM) | Formatted code snippets | [Yes][wp-codeblock] | The Code block displays literal code and preserves indentation. Syntax highlighting would be extra. | A technical wiki must preserve indentation and let readers copy code intact. |
| [291](https://www.notion.com/product/all-features#feature-1XrtH0LUMB1SRqfgiTacR5) | Simple grids inside documents | [Yes][wp-table] | Table supplies rows, columns, headers and footers for simple grids. | A small comparison table should take seconds to create without defining a database. |
| [124](https://www.notion.com/product/all-features#feature-26wR4pMCqoPdhXmZMKyFdy) | Attach files to pages | [Yes][wp-fileblock] | Upload through the File block or Media Library and insert a download link. | Project documents need to keep their supporting files alongside the text. |
| [178](https://www.notion.com/product/all-features#feature-dwSyV7DzJSAFjCYZLoewl) | Display images, files, audio and video in the page | [Yes][wp-blocks] | Image, Audio, Video, Gallery and File blocks display media. File can also display PDFs inline. | Screenshots and reference material should be understandable in context. |
| [157](https://www.notion.com/product/all-features#feature-5SMagZZwiKlA1X9664oM89) | Keyboard navigation and editing commands | [Yes][wp-shortcut] | The editor includes shortcuts for selection, formatting, insertion and moving between interface regions. | Everyday editing and navigation must work without a mouse. |
| [073](https://www.notion.com/product/all-features#feature-21xJ1krZncDc1SUo5jD3QR) | High-contrast reading and editing | [Partial][wp-editorcontrast] | Some editor controls adapt to system forced colors. There is no single high-contrast mode across editing and reading. | Readers must be able to distinguish text, selections and focus indicators. |
| [299](https://www.notion.com/product/all-features#feature-292gTpWLpfMaIB4C8HxnpR) | Reusable page templates | [Yes][wp-pattern] | Save an unsynced pattern for a reusable starting document. Page templates control the surrounding layout. | Meeting agendas and briefs should start with the team’s own structure. |

### Pages, navigation and search (20)

| Source | Feature for wp-mem | Core | What WordPress provides or lacks | Why it matters |
| --- | --- | --- | --- | --- |
| [223](https://www.notion.com/product/all-features#feature-3owtsRuQ5df7v5hWADBJR) | Create, organize and manage pages | [Yes][wp-list] | Pages supports creation, editing, search, hierarchy, status changes and trash. | The basic lifecycle of a document has to be predictable from the first session. |
| [197](https://www.notion.com/product/all-features#feature-6fFE9q4ZeN2qgvb7ELqgMC) | Nest pages under one another | [Yes][wp-pages] | Pages have a Parent setting and can be nested several levels deep. | A project can contain its brief, decisions and meeting notes. |
| [192](https://www.notion.com/product/all-features#feature-6xUmMljPduYQZYViZg73E7) | Move a page to a new parent | [Yes][wp-pages] | Change Parent in page settings or Quick Edit. Moving a page can change its public URL. | Teams reorganize their work. Existing references should survive the move. |
| [106](https://www.notion.com/product/all-features#feature-3MAjJw3t37ihx3FFkPHgul) | Make a copy of a page | [Partial][wp-duplicate] | Copy all blocks into a new draft. The one-step duplicate action requires the Gutenberg plugin, and copying blocks omits page settings. | People can reuse a previous brief before they invest in a template. |
| [222](https://www.notion.com/product/all-features#feature-2DaGth31ra9BWJ5D8i1qkh) | Links between pages | [Yes][wp-linkoptions] | The link picker searches existing pages and inserts internal links. | Internal references turn loose notes into a navigable knowledge base. |
| [162](https://www.notion.com/product/all-features#feature-2im1E7m6TtMXhTbC0CHxeq) | Standalone page references in a document | [Yes][wp-blocks] | Use a linked Button or the Navigation block’s Page Link for a standalone page reference. | Authors can build a project index out of links to its child pages. |
| [038](https://www.notion.com/product/all-features#feature-5MAZyEiZkmGpvccXfEyF5Z) | Backlinks to pages that cite the current page | [No][wp-linksback] | Pingbacks are optional link notifications. Pages have no complete, automatically maintained list of incoming internal links. | A decision should lead back to the briefs and discussions that reference it. |
| [074](https://www.notion.com/product/all-features#feature-1AUy4KjtMCJfwBfYgW0RPv) | Copy a link to a specific block | [Partial][wp-jump] | Assign an HTML anchor to a supported block and append it to the page URL. Arbitrary blocks lack a one-click permanent deep link. | A teammate can cite the exact paragraph that needs attention. |
| [047](https://www.notion.com/product/all-features#feature-2AESpSFm2z8vdwSX6SMJrX) | Show the path to parent pages | [Yes][wp-crumb] | The Breadcrumbs block shows a linked trail through parent pages. | Someone arriving through a link should immediately know where the page lives. |
| [274](https://www.notion.com/product/all-features#feature-7M74DoGkNYfa8BuK7jdj2t) | A sidebar for browsing pages | [Partial][wp-views] | The Site Editor has a Pages panel. A theme can display Page List in a sidebar. A persistent personal workspace tree is missing. | Readers need a stable way to move around the workspace. |
| [276](https://www.notion.com/product/all-features#feature-5wA3RHJh2J6wttzPbYVaDp) | Separate personal and shared areas in the sidebar | [No][wp-views] | There is no personal versus shared section in the editor’s page navigation. | People need to see where a private draft ends and shared work begins. |
| [120](https://www.notion.com/product/all-features#feature-3ftPibBro5hufG1A3PcJRZ) | Pin frequently used pages | [No][wp-views] | Users cannot pin favorite pages to their own sidebar. A site navigation menu is shared. | The team handbook and current project should be one click away. |
| [242](https://www.notion.com/product/all-features#feature-1yhVjEw88dSFSc6kywdFuv) | Reopen recently visited pages | [No][wp-palette] | Recent commands do not track the pages each person has visited. | Returning to yesterday’s work should not depend on recalling a title. |
| [238](https://www.notion.com/product/all-features#feature-1qHom5aYYK3wk9TvhKrWID) | Capture a note or task immediately | [Partial][wp-dashboard] | Dashboard Quick Draft captures a post title and note. It cannot create a task in a chosen project. | An idea can be saved before deciding where to file it. |
| [125](https://www.notion.com/product/all-features#feature-4BS91KP87E0vR32tDned5U) | Find text in the current document | [No][wp-editor] | Browser Find may help with visible text. The block editor has no dedicated document-wide find command. | Readers need a quick route to a phrase in a long page. |
| [322](https://www.notion.com/product/all-features#feature-5m127cCsf2FLiLAy7sOjxB) | Search across the workspace | [Partial][wp-search] | Site search and the command palette find content. Admin comments and page notes are searched separately. | Find pages, comments and records by content while respecting access rules. |
| [261](https://www.notion.com/product/all-features#feature-6Oq7rZYadocf6DP9q58op5) | Narrow search by person, date or content type | [Partial][wp-listposts] | Admin lists filter by date, author, type or status in separate contexts. No unified search combines these facets. | Common terms become hard to find as a workspace grows. |
| [240](https://www.notion.com/product/all-features#feature-jD24fZQecgSdhj6FcAOiM) | Jump to a page from the keyboard | [Yes][wp-palette] | The Command Palette searches posts and pages and opens the selected result from the keyboard. | Known destinations should be faster to open than browsing a tree. |
| [316](https://www.notion.com/product/all-features#feature-7J4tUQdChQRCG1baJNM2Mt) | A shared wiki for team knowledge | [Partial][wp-pages] | Hierarchical pages, links, revisions and search support a handbook. A wiki index with verification and review status is missing. | A team needs one place to find its maintained guides, policies and decisions. |
| [143](https://www.notion.com/product/all-features#feature-4ZRlyqZkohewCJtWkxE3E8) | In-product help and documentation | [Yes][wp-dashboard] | Admin Help tabs, editor guidance and links to documentation are included. | A new team should be able to learn editing, sharing and imports on its own. |

### Databases and project tracking (19)

| Source | Feature for wp-mem | Core | What WordPress provides or lacks | Why it matters |
| --- | --- | --- | --- | --- |
| [095](https://www.notion.com/product/all-features#feature-6b1hjzRDdk1pJnPyvc4o86) | Store records as pages in a database | [No][wp-data] | Pages are individual documents in a fixed collection. Users cannot define new databases whose records open as pages. | A task needs both structured fields and room for a full brief. |
| [092](https://www.notion.com/product/all-features#feature-6vNIsxPKNI8R4NSizSNEeP) | Typed fields and automatic metadata | [Partial][wp-custom] | Author, dates, status and text-based custom fields exist. Users cannot design typed columns with validation. | Dates, owners, status, tags, numbers and timestamps make records useful beyond prose. |
| [134](https://www.notion.com/product/all-features#feature-4pROzSHB7S4Dt6Ojcfncf) | Open a database as its own page | [No][wp-data] | A standalone page can list posts but cannot become a configurable full-page database. | A project tracker needs a stable home and a link of its own. |
| [151](https://www.notion.com/product/all-features#feature-3AlBZ5WaDsArCI3LCFaguq) | Place a database inside a document | [Partial][wp-query] | Query Loop embeds filtered content in a page. Readers cannot edit the records in place. | When the tasks sit beside the plan, the project brief doubles as a working checklist. |
| [163](https://www.notion.com/product/all-features#feature-1pg82mH8kfyyvoOvxGFAvf) | Show a linked view of an existing database | [Partial][wp-query] | Multiple Query Loops can show the same posts with different criteria. They cannot reference a saved database view. | Several project pages can show different slices of the same tasks without copying them. |
| [293](https://www.notion.com/product/all-features#feature-2Cby2QuB3vDokxHd3IHQW0) | View records in an editable table | [Partial][wp-data] | Page tables, Quick Edit and Bulk Edit cover selected fields. There is no editable cell grid. | A grid is the fastest way to scan fields and fix several records. |
| [164](https://www.notion.com/product/all-features#feature-4e3oX9QoMsf4lrgxFlRrll) | Compact list of records | [Partial][wp-data] | The Site Editor lists pages and Query Loop lists posts. Authors are limited to registered content types. | A list works for reading queues and narrow screens where a grid is unwieldy. |
| [045](https://www.notion.com/product/all-features#feature-017hIBOxTFwqatcDOYMcc3) | Kanban board grouped by status | [No][wp-data] | Page layouts include list, grid and table. No status lanes or drag-to-update board ships. | A small team can move tasks through stages and see what is stuck. |
| [056](https://www.notion.com/product/all-features#feature-183OdrCvuL5bqbd1km9B6d) | Plot dated records on a calendar | [No][wp-dateblock] | Calendar links to post archives by publication date. It cannot plot arbitrary due dates. | Deadlines should be visible without maintaining a second calendar. |
| [312](https://www.notion.com/product/all-features#feature-11A6t8jv7Eaiu9szzij3WX) | Save view layouts, sorting and grouping | [Partial][wp-data] | Page views expose layouts, fields, sorting and filters. Users cannot save and share named, grouped database views. | People need different ways to organize the same data without disrupting teammates. |
| [097](https://www.notion.com/product/all-features#feature-4XNLlNjfcwtQPS9pRMlJjq) | Filter operators for database fields | [Partial][wp-data] | Page filters operate on built-in fields such as status. They do not extend to user-defined column types. | Rules such as “due before Friday” and “owner is me” make useful saved views possible. |
| [239](https://www.notion.com/product/all-features#feature-1xCb9CoS8zllTaDl2hLXco) | Apply common filters in one click | [Partial][wp-data] | Built-in filters such as Published and Drafts are quick to apply. Custom filter presets are missing. | A teammate can narrow a shared list without rebuilding its filter rules. |
| [234](https://www.notion.com/product/all-features#feature-mLLimXQJ57cNz4oH66Ttt) | Choose the fields shown in each view | [Partial][wp-viewspec] | Page view options expose available page fields. They do not configure columns for arbitrary datasets. | A planning board and a detailed table need different amounts of information. |
| [093](https://www.notion.com/product/all-features#feature-6NIci3yU4Pj52I668UwBJG) | Find a record within one database | [Partial][wp-list] | Search within Pages or Posts works. It cannot target a custom collection created by a user. | Looking up a task should not require searching every document. |
| [244](https://www.notion.com/product/all-features#feature-6MoXJ1U9BzE5yyQrR8aHDq) | Link records across databases | [No][wp-custom] | Page parents and links do not provide a relation field between arbitrary databases. | A project can reference many tasks without anyone copying project names. |
| [307](https://www.notion.com/product/all-features#feature-3lmWAHYr6EwFPUhLlbDSuL) | Show a relationship from both ends | [No][wp-custom] | No reciprocal field is maintained across two sets of records. | A task linked to a project should appear on the project automatically. |
| [096](https://www.notion.com/product/all-features#feature-2pkyiwGir7BPJJtvbfuSPS) | Templates for recurring database entries | [No][wp-pattern] | Page patterns reuse content. They cannot supply a schema and defaults for new database entries. | Teams can define a consistent structure for bugs, requests and briefs. |
| [254](https://www.notion.com/product/all-features#feature-5CeJfzDtZmZx2PuUo8g6Xd) | Use a template for a new record’s page | [No][wp-pattern] | There is no database row creation screen where a row-specific template can be applied. | Contributors can start a row with the right checklist or brief already in place. |
| [091](https://www.notion.com/product/all-features#feature-3RJsO27J7JisjDjFDL26Jr) | Optimize loading for large database views | [Partial][wp-data] | Page lists paginate records and allow page-size changes. There are no controls for loading user-defined database views. | A shared tracker should remain responsive after a real import. Start with sensible loading defaults. |

### Collaboration and sharing (11)

| Source | Feature for wp-mem | Core | What WordPress provides or lacks | Why it matters |
| --- | --- | --- | --- | --- |
| [270](https://www.notion.com/product/all-features#feature-1IyTN4DIr4IW92sMunwWT1) | Share a page through a permission-aware link | [Partial][wp-pageprivate] | Permalinks respect page visibility. A link cannot itself grant or revoke specific reader, commenter or editor rights. | Readers need a reliable way to open the right page with the access intended for them. |
| [141](https://www.notion.com/product/all-features#feature-2DRdxXVSe0kGt61xW9Hrkc) | Invite an outside collaborator to one page | [No][wp-access] | Site accounts get a role. No built-in invitation grants an outside reviewer access to just one page. | A client or reviewer needs access to a specific document without joining the whole team. |
| [165](https://www.notion.com/product/all-features#feature-1c2yEA3CEhHfOYmLyk1aaV) | Edit the same page together in real time | [No][wp-enable] | Core locks the post for one editor. The simultaneous editing code is disabled on a standard installation. | Two people taking notes in a meeting must not overwrite one another. |
| [228](https://www.notion.com/product/all-features#feature-7CLySdZfPFqFDgmv4ZRNcg) | Show other editors’ presence on the page | [Partial][wp-lock] | A lock warning identifies the current editor. There is no live roster or cursor presence. | Editors need to know when a colleague is working alongside them. |
| [064](https://www.notion.com/product/all-features#feature-83um99e5JZpZDPpxyqmWv) | Discuss a page in comments | [Yes][wp-comments] | Enable discussion on a page for threaded comments. Editors can also discuss blocks privately in Notes. | Questions and feedback should stay with the document. |
| [150](https://www.notion.com/product/all-features#feature-13BleDBSnHSwrBtN9QEFlB) | Attach comments to selected text | [Yes][wp-notes] | Editors can select a text range and attach a note. This requires edit access to the page. | A reviewer can point to the exact claim that needs a change. |
| [063](https://www.notion.com/product/all-features#feature-6gos27LV5Y2BOn6Nk04fFz) | Resolve and reopen discussion threads | [Yes][wp-notes] | Editors can resolve and reopen note threads. Public comments use separate moderation states. | Reviewers need to see which questions are still open. |
| [183](https://www.notion.com/product/all-features#feature-61HS2yDhqHIKWewlCmvRWu) | Mention people, pages and dates in text | [Partial][wp-notes] | Notes support @mentions of users. Body text supports page links but lacks a unified person, page and date picker. | Connect a decision with its owner, source and deadline while writing. |
| [201](https://www.notion.com/product/all-features#feature-6Ej7FDSGgb5m3Y3aVA9jBy) | Notify people about mentions and replies | [Partial][wp-notes] | Authors and mentioned editors receive email. There is no general alert for every participant in a reply thread. | A question can reach its recipient without a separate chat message. |
| [148](https://www.notion.com/product/all-features#feature-VqvTzxMkdapithe9V8Nri) | One inbox for updates | [No][wp-notes] | All Notes is scoped to one document. There is no personal inbox spanning documents and other events. | People need a place to catch up on discussions they missed. |
| [111](https://www.notion.com/product/all-features#feature-1x5CqblPO69w2C2RTIb4Kl) | Deliver important alerts by email | [Yes][wp-notes] | Core sends email for new notes to authors and for mentions to eligible users, subject to discussion settings and mail delivery. | An invited reviewer should hear about a reply even with the workspace closed. |

### Portability and recovery (7)

| Source | Feature for wp-mem | Core | What WordPress provides or lacks | Why it matters |
| --- | --- | --- | --- | --- |
| [326](https://www.notion.com/product/all-features#feature-1VETkqm7VIj88P7oVcc0fp) | Bring in a ZIP archive | [No][wp-import] | Tools → Import lists importer plugins. No built-in reader reconstructs a Notion ZIP, folders, links and assets. | Start with a Notion export so a whole project can move with its folders and attachments. |
| [174](https://www.notion.com/product/all-features#feature-4euiq7xQtLHRDEJzd0il6y) | Read Markdown and plain-text files | [Partial][wp-paste] | Pasting Markdown or plain text creates editable content. Core lacks a Markdown or text file importer. | Notes should arrive as editable documents with headings and links intact. |
| [077](https://www.notion.com/product/all-features#feature-5bHzqhze97H9pbTXnt5HuJ) | Turn CSV files into databases | [No][wp-import] | Uploading a CSV does not turn its rows into records or map its columns to typed fields. | Migrating a tracker should preserve rows and give users control over field types. |
| [218](https://www.notion.com/product/all-features#feature-7LHRIeZkRmagos1tIBkFwY) | Download individual pages in usable formats | [No][wp-export] | Tools → Export produces filtered WXR files. It does not offer a single-page Markdown, HTML or PDF download. | Authors should be able to take a document elsewhere. Start with Markdown and HTML. |
| [090](https://www.notion.com/product/all-features#feature-fz4DbsjcMg7zdjmnbAI5d) | Download a database or view as CSV | [No][wp-export] | There is no CSV download for a database or its filtered view. | The user’s records must remain useful in another tool. |
| [303](https://www.notion.com/product/all-features#feature-5UK2CIYovMuSZ1Pf5M2qKl) | Recover deleted pages from the trash | [Yes][wp-list] | Trash retains deleted pages for restoration until they are purged. | An accidental delete should be reversible without administrator intervention. |
| [310](https://www.notion.com/product/all-features#feature-63naTkSV4e2MxGJoooUmxj) | Inspect and restore earlier page revisions | [Yes][wp-revisions] | Revisions provides comparison and restoration for saved versions of supported page content. | Authors need a safe way to undo a bad edit even after other people have saved changes. |

## 2. User-facing nice-to-haves

These recommendations assume a browser-first product. They include features an author, developer or integrator uses directly. A deferral can be revisited when a real workflow depends on it.

Of the 185 nice-to-haves, [23 already work in WordPress core](#nice-to-have---already-in-wordpress-core) and [162 need work](#nice-to-have---needs-to-be-built). Check the [parity dashboard](https://github.com/WEELO-Factory/wp-mem/blob/parity/README.md) to see which features we’ve verified in wp-mem.

On 31 December 2026, we reviewed these entries against WordPress 7.2 and checked the core components on a local site running Ipsum. We tested page width and typography on two pages to confirm that changing one leaves the other alone.

### Nice to have - Already in WordPress core

Each task works with the bundled theme and the appropriate permissions. For page-specific layouts, [assign a custom template][wp-pagetemplate] to just that page.

#### Document layout and reuse (13)

| Source | Feature for wp-mem | Core | What WordPress provides or lacks | Why it can wait |
| --- | --- | --- | --- | --- |
| [044](https://www.notion.com/product/all-features#feature-26lyDLNF4KcSyySRoIGaNc) | Text color and block backgrounds | [Yes][wp-roster] | Many blocks expose text, background and link colors. Palette choices depend on the theme. | Basic emphasis and headings already give a document hierarchy. |
| [061](https://www.notion.com/product/all-features#feature-7uS8sTg9LiBiRAPKBqv6kz) | Side-by-side columns | [Yes][wp-blocks] | Columns and Column arrange independently editable blocks side by side. | A single column covers routine writing. Side-by-side layouts help with dashboards. |
| [135](https://www.notion.com/product/all-features#feature-19PU66gTW18ZE8Np6vVPpJ) | Expand a page to the available width | [Yes][wp-contentblock] | Assign a template to just this page. Set its Content block to full width and turn off the width constraint on inner blocks. | Wide layouts help with dense embedded tables. |
| [219](https://www.notion.com/product/all-features#feature-5k3SFcpWm83RbYyWkNUQK2) | Select a typeface for a page | [Yes][wp-contentblock] | Use a template assigned only to this page. Choose a font family on its Content block. Text with its own font keeps that setting. | More typography choices help with presentation. |
| [282](https://www.notion.com/product/all-features#feature-1xE6VYPFoVKQ4RpMmWr427) | Use smaller text on one page | [Yes][wp-contentblock] | Set a smaller font size on the Content block in a template used only by this page. Blocks with an explicit size keep it. | A compact reading layout is a matter of preference. |
| [221](https://www.notion.com/product/all-features#feature-12JyBj33xCgc6qy4XQFZhO) | Configure an individual page’s layout | [Yes][wp-pagetemplate] | Assign a template to a page or customize its layout in the template editor. | Advanced display options matter most once teams design custom pages. |
| [217](https://www.notion.com/product/all-features#feature-6nKE0G6HfqEdCmd7WBvT3q) | Add a banner image to a page | [Yes][wp-cover] | Cover places text over a banner image. A featured image can also appear through a template. | Covers give projects visual identity. |
| [147](https://www.notion.com/product/all-features#feature-3J2LUMGESiQO7bGYzbRoUm) | Crop, align and caption images | [Yes][wp-media] | Image has cropping, alignment and caption controls. | Authors can start with prepared images and captions in adjacent text. |
| [116](https://www.notion.com/product/all-features#feature-3peshu6lb6v5gCF2CfjoNd) | Typeset mathematical expressions | [Yes][wp-math] | Math renders LaTeX expressions in a dedicated block. | Especially useful for academic and technical teams. |
| [081](https://www.notion.com/product/all-features#feature-2wG7WljdDvevvCoTkku13F) | Insert custom HTML into a document | [Yes][wp-html] | Custom HTML is built in. Script, style and iframe support depends on the author’s permissions. | Interactive content needs isolation and a clear trust model. |
| [294](https://www.notion.com/product/all-features#feature-656cPNMHYViAR00P873DJO) | Organize parts of a page into tabs | [Yes][wp-tabs] | Tabs, Tab List and Tab Panel group sections inside one document. | Nested pages and headings already separate related material. |
| [289](https://www.notion.com/product/all-features#feature-1oC6uXooPptCWhoYpuleYk) | Reuse a block across multiple documents | [Yes][wp-pattern] | Insert the same synced pattern in several posts or pages. | Teams can begin by linking to a canonical passage. |
| [288](https://www.notion.com/product/all-features#feature-45scWH0VDJkE6hFLTSUbp0) | Keep every copy of a synced block up to date | [Yes][wp-pattern] | Editing a synced pattern updates its connected instances. Detached copies remain independent. | People must be able to trust that each reused snippet is current once shared blocks are available. |

#### Embeds and web capture (1)

| Source | Feature for wp-mem | Core | What WordPress provides or lacks | Why it can wait |
| --- | --- | --- | --- | --- |
| [112](https://www.notion.com/product/all-features#feature-6uE8Qqvx2mVnxt9st7wZ2c) | Rich embeds from a catalog of providers | [Yes][wp-embed] | The Embed block has service variations and oEmbed discovery for compatible sites. | Broad provider support can expand with demand. |

#### Coordination and publishing (4)

| Source | Feature for wp-mem | Core | What WordPress provides or lacks | Why it can wait |
| --- | --- | --- | --- | --- |
| [236](https://www.notion.com/product/all-features#feature-47IO9oYL2mldecvw9LZ46M) | Publish one page for anyone on the web | [Yes][wp-visibility] | Publish a page with public visibility to give it a web address. | Private collaboration and guest links can come first. Anonymous public access deserves its own controls. |
| [206](https://www.notion.com/product/all-features#feature-1V36EAL2og3cwOsIH36u26) | Build a website from workspace pages | [Yes][wp-bltheme] | Pages, the Site Editor, templates and navigation support a complete public site. | Running a site adds routing, navigation and publication controls to simple page sharing. |
| [196](https://www.notion.com/product/all-features#feature-6gttv410tCkNKocxhtVNlI) | Add top-level navigation to a public site | [Yes][wp-navigation] | Navigation supports top-level pages, custom links and submenus in a site header. | Only needed once multiple pages form a site. |
| [297](https://www.notion.com/product/all-features#feature-7D2K2VxFGJdCrQBFyd2gMO) | Browse a gallery of installable templates | [Yes][wp-pattern] | Browse and insert layouts from the pattern library, including full-page designs where available. | People can create reusable templates before a curated catalog exists. |

#### Buttons and automation (1)

| Source | Feature for wp-mem | Core | What WordPress provides or lacks | Why it can wait |
| --- | --- | --- | --- | --- |
| [212](https://www.notion.com/product/all-features#feature-7CgJGp20d3BTL3BBnb6p5s) | Open a page, form or website from a button | [Yes][wp-button] | A Button can navigate to a page, a hosted form URL or another website. | A normal link handles straightforward navigation. |

#### Developer tools and integrations (4)

| Source | Feature for wp-mem | Core | What WordPress provides or lacks | Why it can wait |
| --- | --- | --- | --- | --- |
| [030](https://www.notion.com/product/all-features#feature-7FH06V7Ys8mqyqb397MMIK) | Read and write workspace content through an API | [Yes][wp-apiwp] | The REST API reads and writes pages, posts and other supported resources under the caller’s permissions. | Useful for extensions and integration. Open file formats cover the first migration path. |
| [259](https://www.notion.com/product/all-features#feature-4n5cqI1pD7hqGZ2YRRJ5wV) | Official client libraries for developers | [Yes][wp-wpclient] | Core bundles a JavaScript REST client. This covers browser integration, without a multi-language SDK suite. | Publish once the underlying API is stable. |
| [069](https://www.notion.com/product/all-features#feature-5grBwmC9M9WAxMj8uuX7iC) | Browse supported service connections | [Yes][wp-connectors] | Settings → Connectors lists registered services. Actually connecting a provider may require a plugin and credentials. | A catalog is useful after the first connectors exist. |
| [153](https://www.notion.com/product/all-features#feature-2wgfOEurPUCT9iuui6iDzs) | Discover and install integration packages | [Yes][wp-plugins] | Plugins → Add Plugin provides directory search and installation. This covers discovery and installation only. | An installation workflow can follow a small set of documented integrations. |

### Nice to have - Needs to be built

WordPress covers part of 32 tasks (**Partial**) and lacks the other 130 (**No**). For example, the Icon block puts an icon in a document. We’d still need a way to assign an icon to a page in the sidebar.

#### Document layout and reuse (8)

| Source | Feature for wp-mem | Core | What WordPress provides or lacks | Why it can wait |
| --- | --- | --- | --- | --- |
| [146](https://www.notion.com/product/all-features#feature-11nHdF0F4AFaXUxyDX4maf) | Pick an icon for a page or block | [Partial][wp-icon] | Icon offers an SVG picker in content. It does not assign an identifying icon to each page in navigation. | Visual cues make a large sidebar easier to scan. |
| [220](https://www.notion.com/product/all-features#feature-3oiHk9odULdKKlyyU17WVE) | Personalize page icons and covers with uploaded art | [Partial][wp-cover] | Uploaded covers and featured images work. A separate custom page icon in the page tree is missing. | Custom branding can follow a basic icon and cover system. |
| [184](https://www.notion.com/product/all-features#feature-5a42asrjyy3KsvauDZT3LD) | Render Mermaid diagrams from text | [No][wp-codeblock] | Code displays Mermaid source as text. Core has no diagram renderer. | A specialist extension to formatted code snippets. |
| [292](https://www.notion.com/product/all-features#feature-u5nrF3ChukWi9iVS5Zhfm) | Generate an outline from page headings | [Partial][wp-toc] | Document Overview lists headings for editors. The published Table of Contents block remains experimental and excluded from normal registration. | Useful for long handbooks. Headings and direct links work for shorter documents. |
| [229](https://www.notion.com/product/all-features#feature-4nQkUA6zWVTlhH6IQSNZtG) | Present a document as slides | [No][wp-editor] | The editor’s distraction-free mode has no slide sequence or presenter controls. | A separate presentation experience can follow the editor. |
| [296](https://www.notion.com/product/all-features#feature-1y5bzBFPGn58eMhO9GX1B2) | Insert a set of blocks with a template button | [Partial][wp-pattern] | The inserter places a saved block pattern. A button in the document cannot insert a fresh set of blocks. | Page templates cover repeatable documents before reusable fragments are added. |
| [033](https://www.notion.com/product/all-features#feature-7vUAgZ1liH9y3CpD9i9P08) | Archive a page without deleting it | [No][wp-status] | Core offers Draft, Private and Trash. The Archives block lists older posts by date and provides no archive status. | Teams can put older pages under an archive heading until a separate archive state is useful. |
| [169](https://www.notion.com/product/all-features#feature-3IgUgjIQpolQBDRAoqAxYb) | Lock a page or database against accidental edits | [Partial][wp-blockoptions] | Block locks prevent moving or removing blocks. They do not freeze document text or database views. | Helpful for finalized references once revisions and access controls are available. |

#### Embeds and web capture (10)

| Source | Feature for wp-mem | Core | What WordPress provides or lacks | Why it can wait |
| --- | --- | --- | --- | --- |
| [137](https://www.notion.com/product/all-features#feature-6LL74PbKocdS8vfF4twNee) | Turn a URL into an embedded block | [Partial][wp-embed] | Embed accepts URLs from compatible providers. An arbitrary URL can still fall back to a normal link. | A plain link keeps the resource reachable while embedded content support develops. |
| [161](https://www.notion.com/product/all-features#feature-3Joki4X6koCrso1yTyfsvR) | Preview live content behind an external link | [Partial][wp-embed] | Supported providers return embedded content. Core cannot produce a live preview for every external link. | A descriptive link is a workable first version. |
| [313](https://www.notion.com/product/all-features#feature-4fenP7LBGE4v1ipkaym6VM) | Show a saved website as a bookmark card | [Partial][wp-embedcard] | Supported WordPress posts can appear as cards. A generic thumbnail and title card for any website is missing. | Title and thumbnail improve scanning in resource lists. |
| [122](https://www.notion.com/product/all-features#feature-4yJv2D6lTDoOhWuYwnt57o) | Show Figma designs inside a page | [Partial][wp-wpoembed] | No bundled Figma provider. Authors with unfiltered HTML permission can use a supplied iframe where allowed. | Design teams can link to the original file initially. |
| [139](https://www.notion.com/product/all-features#feature-6XDV1D8CSY0CxMZE0sDiBn) | Display Google Drive documents inline | [Partial][wp-wpoembed] | A document published for embedding can use Custom HTML. Core has no Drive picker or private file integration. | A provider-specific improvement for teams using Google Workspace. |
| [171](https://www.notion.com/product/all-features#feature-2cizaT7s60yPQjgXamhZgB) | Play Loom recordings in a document | [Partial][wp-wpoembed] | No dedicated Loom block. A permitted iframe can display a recording that allows embedding. | A link to the recording works before inline playback. |
| [172](https://www.notion.com/product/all-features#feature-7enJxcGcq0afWcRhW8Zpc5) | Place an interactive map in a page | [Partial][wp-html] | A provider’s iframe can display a map for permitted authors. No address picker or interactive map block ships. | A specialist use case for locations and travel guides. |
| [186](https://www.notion.com/product/all-features#feature-6DUC6jdtgA9k9Tu4zMkjHz) | Display a Miro board in a document | [Partial][wp-wpoembed] | A shareable board may work through its iframe. There is no native Miro provider. | Teams can open a linked board in its original tool. |
| [308](https://www.notion.com/product/all-features#feature-RxPhz96TynZLRZEUhUmHe) | Let readers complete an embedded Typeform | [Partial][wp-wpoembed] | An embed snippet can work with sufficient permissions. Core supplies no Typeform integration. | An external form link supports the same submission path. |
| [314](https://www.notion.com/product/all-features#feature-6Gce9bApoSem01GLXctGfw) | Clip web content from the browser | [No][wp-dashboard] | Quick Draft works inside the dashboard. No browser clipper ships with core. | A browser extension improves research workflows beyond quick notes and links. |

#### Working with larger databases (24)

| Source | Feature for wp-mem | Core | What WordPress provides or lacks | Why it can wait |
| --- | --- | --- | --- | --- |
| [004](https://www.notion.com/product/all-features#feature-3W2GdfYpnpOxKsVgJqa8CQ) | Combine nested AND and OR filters | [No][wp-data] | Stock Pages filters cannot express user-nested AND and OR groups. | Simple filters cover common project views. Complex segments can follow. |
| [048](https://www.notion.com/product/all-features#feature-r5kZOllskY4RAJjYwWBTU) | Change many rows in one operation | [Partial][wp-list] | Bulk Edit changes supported page or post fields across a selection. Arbitrary columns are outside that tool. | Saves time during large cleanups and migrations. |
| [053](https://www.notion.com/product/all-features#feature-5krzaJcR9BWt26vPZb0lxg) | Summarize a column with totals, counts or averages | [No][wp-table] | A Table footer contains ordinary cells. It does not aggregate a column. | Useful for reporting once teams have accumulated data. |
| [065](https://www.notion.com/product/all-features#feature-5VB7pEo6beL7ul9WOzEoQs) | Apply color rules to records | [No][wp-table] | Cells can be styled manually. There are no rules driven by other field values. | A status field already communicates the underlying value. |
| [131](https://www.notion.com/product/all-features#feature-2Fippf9FNKxWiZEyaYOStW) | Compute values with formulas | [No][wp-custom] | Custom fields store values but cannot compute formulas defined by editors. | A calculated field is powerful for custom models. Basic trackers work with entered values. |
| [132](https://www.notion.com/product/all-features#feature-7rsbYgq9Vkmk2BQXJbGEYU) | Help authors write formulas with suggestions and reference hints | [No][wp-custom] | No formula syntax, editor, completion or formula reference ships. | Depends on supporting calculated fields. |
| [253](https://www.notion.com/product/all-features#feature-4KKL4Ouidn5JgffLtb7kbA) | Roll up values from related records | [No][wp-query] | Query results can be counted. Users cannot aggregate a field across linked database records. | Project totals and completion percentages can follow basic relationships. |
| [232](https://www.notion.com/product/all-features#feature-69qJKczKISZeKesJhgSdtf) | Prepopulate fields on new records | [Partial][wp-settings] | Core has fixed defaults for some post settings and page templates. Users cannot set defaults for their own typed fields. | Reduces repetitive entry once stable team conventions emerge. |
| [208](https://www.notion.com/product/all-features#feature-QL6wI11XHxLnkerQA8n7x) | Format currencies, percentages and progress values | [No][wp-custom] | Core has no user-configurable numeric column formats, currencies or progress displays. | Specialized displays can build on standard numeric fields. |
| [133](https://www.notion.com/product/all-features#feature-1WOvOy5pKWSrcLR27z5bht) | Keep selected columns fixed while scrolling | [No][wp-table] | Table has no control to pin columns while scrolling. | Becomes valuable in wide tables. |
| [325](https://www.notion.com/product/all-features#feature-UW4g4f78Gv6iGkonxv2vs) | Wrap long values inside table cells | [Partial][wp-stylestable] | Plain Table cells wrap text, including long words in fixed layouts. Database column wrapping is not configurable. | Full record pages can show longer content initially. |
| [108](https://www.notion.com/product/all-features#feature-5dljxXaBJsAic82EJBNTzl) | Copy a saved database view | [No][wp-data] | Core has no action to clone a named, user-created database view with its settings. | A shortcut for teams that maintain many similar views. |
| [168](https://www.notion.com/product/all-features#feature-5L7oN6w3U7LNfmwQ5ZJF1B) | Protect a saved view from accidental changes | [No][wp-data] | Some built-in filters are fixed. Editors cannot lock their own shared views. | Especially helpful when many people maintain the same filters. |
| [213](https://www.notion.com/product/all-features#feature-6ishXSnINKuIdpBFWeirXa) | Preview a record in a side panel or overlay | [Partial][wp-views] | Site Editor Pages offers list and preview panes. There is no arbitrary database row preview. | Opening the full record is sufficient to start. |
| [290](https://www.notion.com/product/all-features#feature-6MX1FsASMikRgzxHT8epZx) | Switch between database views with tabs | [No][wp-tabs] | The Tabs block switches page sections. It does not manage multiple saved views of a dataset. | A basic view menu can expose the same choices. |
| [285](https://www.notion.com/product/all-features#feature-4BBpLzUleYzf6tOyTTPqXL) | Group records at multiple levels | [No][wp-data] | A page hierarchy is available. There is no nested grouping of records by different properties. | A second grouping level helps complex planning boards. |
| [194](https://www.notion.com/product/all-features#feature-3qr0R9kIPKIuztsK4JHmeW) | Combine several data sources in one database | [No][wp-query] | Separate Query Loops can coexist on a page. Users cannot merge multiple sources into one database. | Linked views already let people show existing records in several places. |
| [136](https://www.notion.com/product/all-features#feature-4OxxRCHH8rbnmuq7lt1cfh) | Browse records as a gallery of cards | [Partial][wp-data] | Pages offers a grid layout and Query Loop can render cards for posts. No user-defined record gallery. | Particularly valuable for image libraries and portfolios. |
| [121](https://www.notion.com/product/all-features#feature-4zTsAZErDWSgPFdQ512mqW) | Browse database or workspace updates as a feed | [Partial][wp-feed] | Posts have chronological archives and feeds. No activity stream spans record changes and workspace events. | An activity stream adds a separate catch-up experience. |
| [173](https://www.notion.com/product/all-features#feature-1tOIBdstATz96ENLfM3KAz) | Plot records on a map | [No][wp-data] | No geographic layout for records with location fields. | Location tracking serves a narrower audience than dates and status. |
| [301](https://www.notion.com/product/all-features#feature-4ybLvWdfvblXM7sCOnKTP1) | Display work on a timeline | [No][wp-data] | No timeline layout for date ranges or project phases. | Useful for plans with durations and overlapping phases. |
| [100](https://www.notion.com/product/all-features#feature-5XcTmx1iSiQytgCUzbexY4) | Mark tasks that block one another | [No][wp-custom] | Core has no task dependency field or blocked-state logic. | Teams can link related tasks before introducing dependency rules. |
| [286](https://www.notion.com/product/all-features#feature-3CGIxLV84kL2gUZn77LUH4) | Nest sub-items under parent records | [Partial][wp-pages] | Parent and child pages provide nesting. General database records lack a sub-item model. | Checklists and record links are adequate for straightforward projects. |
| [283](https://www.notion.com/product/all-features#feature-6y4g4QezKggLVkqQ02VIeU) | Organize work into sprints | [No][wp-data] | No sprint planning, backlog or iteration controls ship. | A specialized planning workflow for teams using time-boxed iterations. |

#### Reporting (10)

| Source | Feature for wp-mem | Core | What WordPress provides or lacks | Why it can wait |
| --- | --- | --- | --- | --- |
| [058](https://www.notion.com/product/all-features#feature-4GAmAeKRumoUiW6zrN59Uj) | Visualize records in a chart view | [No][wp-registry] | No data-bound chart block or chart view ships. | Start with tables and CSV export for external analysis. |
| [040](https://www.notion.com/product/all-features#feature-795oFuGLQkppJbl9gKgbP4) | Compare categories with bars | [No][wp-registry] | There is no bar chart bound to records. | A first option when charting becomes a priority. |
| [160](https://www.notion.com/product/all-features#feature-63jyVi7gMruOgQyFSFAhYV) | Plot trends as lines | [No][wp-registry] | There is no time-series or line chart block. | Useful for tracking change over time. |
| [105](https://www.notion.com/product/all-features#feature-AaBd2mBpLnvWJKq8ZxGpN) | Show proportions in a ring chart | [No][wp-registry] | There is no ring or doughnut chart block. | Adds a way to show composition once charting exists. |
| [207](https://www.notion.com/product/all-features#feature-7BGfMWSobSiocVMDVTuHKb) | Highlight a single metric | [Partial][wp-registry] | Query Total and Term Count display counts. They cannot calculate a chosen metric over an arbitrary property. | A compact reporting element for summary pages. |
| [284](https://www.notion.com/product/all-features#feature-4ZxylrfcrRdRtZdalVqPOa) | Compare multiple series in grouped or stacked charts | [No][wp-registry] | There is no chart series or stacking control. | Extends basic charts for more complex comparisons. |
| [057](https://www.notion.com/product/all-features#feature-7o1KKcYWCYHLXOHKaja1Eq) | Configure chart axes, labels and palettes | [No][wp-roster] | Block color controls do not configure chart axes, labels or series palettes. | Presentation controls depend on a working chart system. |
| [166](https://www.notion.com/product/all-features#feature-5r0qhdJFaTIjRRS0iSGK8e) | Refresh charts as source records change | [No][wp-query] | Query Loop reflects changes to matching posts when rendered. No chart is connected to that data. | Keep charts trustworthy when live reporting is introduced. |
| [083](https://www.notion.com/product/all-features#feature-2BeGgms0OohFP9TqSNny0Z) | Combine database views and charts into a dashboard | [Partial][wp-query] | A page can combine several live Query Loops. Chart panels and coordinated database reporting are missing. | A page with linked tables and boards already gives a project overview. |
| [084](https://www.notion.com/product/all-features#feature-2OxZCbd6u8JM8ilPFvWGKr) | Arrange reporting widgets on a dashboard | [Partial][wp-dashboard] | Users can rearrange the built-in admin dashboard widgets. They cannot compose custom reporting widgets. | Custom reporting layouts can follow the underlying views. |

#### Coordination and publishing (13)

| Source | Feature for wp-mem | Core | What WordPress provides or lacks | Why it can wait |
| --- | --- | --- | --- | --- |
| [113](https://www.notion.com/product/all-features#feature-6HHaMGbj6cib2YOg4UaAX3) | React to comments and blocks with emoji | [Partial][wp-notes] | Editors can react to notes with emoji. Reactions are unavailable on arbitrary blocks and public comments. | A lightweight alternative to a written acknowledgment. |
| [287](https://www.notion.com/product/all-features#feature-4pef8lIGHPpgEDerK1qmyJ) | Suggest edits for someone else to accept | [No][wp-revisions] | Revisions compare saved states. There is no tracked suggestion with an accept or reject action. | Comments and revision history support early review workflows. |
| [231](https://www.notion.com/product/all-features#feature-2Ygyhack0gEbj45EmqzFJH) | View a collaborator’s profile and activity | [Partial][wp-profile] | User profiles and author archives exist. They do not show a combined history of editing and collaboration. | A name and identity are sufficient for basic mentions and sharing. |
| [245](https://www.notion.com/product/all-features#feature-1XFhzaScbvFxjJxizSyFzD) | Set a reminder on a date or mention | [No][wp-settings] | Scheduled publication is available. A date or mention cannot remind an individual user. | Adds timed follow-up beyond due dates and calendar views. |
| [247](https://www.notion.com/product/all-features#feature-2T142Ws2r3iU09qaKbZ2JR) | Ask for permission from a restricted page | [No][wp-pageprivate] | A protected page has no built-in access request and approval flow. | Owners can invite specific collaborators before an approval workflow exists. |
| [216](https://www.notion.com/product/all-features#feature-2XOHRrVnrBevmkruh3evuN) | Inspect readership for an individual page | [No][wp-dashboard] | Core shows publication and comment information without page readership statistics. | Useful to authors evaluating reach after publication. |
| [225](https://www.notion.com/product/all-features#feature-Qo1nyXPvaz6XvGivJAKwZ) | Mark a wiki page as reviewed and current | [No][wp-status] | Published and Pending describe publication status. There is no verified flag or review expiry. | An editorial workflow for teams maintaining an established handbook. |
| [295](https://www.notion.com/product/all-features#feature-42AsCgEBk9RNdmsAaiaJz4) | Organize departments into team spaces | [No][wp-multisite] | Single-site WordPress has no separate team areas with membership, owners and navigation. | Small groups can start with one shared workspace and nested pages. |
| [159](https://www.notion.com/product/all-features#feature-1vDzQCYclNEUuK9Ld028WO) | Browse a dedicated personal page library | [Partial][wp-list] | The Mine filter lists authored content and private pages have a visibility state. There is no private personal library. | The private sidebar area already gives personal pages a home. |
| [324](https://www.notion.com/product/all-features#feature-5uzaFbo7Ab0Y2xSwGmMvTU) | Move between multiple workspaces | [No][wp-multisite] | My Sites is available on an optional Multisite network, outside the single-site baseline. | A switcher becomes valuable for people who belong to several installations or teams. |
| [107](https://www.notion.com/product/all-features#feature-4w43DdX9rDpByI7BtRxZ4X) | Copy a published page into another workspace | [No][wp-import] | Core cannot clone a public page and its assets into a different installation by URL. | A convenience when a public template ecosystem exists. |
| [298](https://www.notion.com/product/all-features#feature-yE3TZ5N9wy55yyws5G4h8) | Discover community templates, integrations and specialists | [Partial][wp-plugins] | Separate theme, plugin and pattern directories cover discovery. There is no combined marketplace for solutions and experts. | A marketplace depends on an active contributor community. |
| [071](https://www.notion.com/product/all-features#feature-6sw1oJXN7yUyWJ4puCFHyK) | Find consultants who can help with setup | [No][wp-plugins] | The built-in directories do not include a consultant marketplace. | A directory of experts serves a mature ecosystem. |

#### Forms (10)

| Source | Feature for wp-mem | Core | What WordPress provides or lacks | Why it can wait |
| --- | --- | --- | --- | --- |
| [126](https://www.notion.com/product/all-features#feature-tcn7zeyzUSQDtofXKmenY) | Create an intake form from a database | [No][wp-registry] | No intake form builder tied to a collection ships. The Comments Form is purpose-specific. | Useful when people outside the team need to contribute structured information. |
| [129](https://www.notion.com/product/all-features#feature-6lJDi83vdKsuc3Vik0tPpQ) | Choose question types and input formats | [No][wp-registry] | Core has no question designer for general-purpose forms. | Text, dates, choices and uploads belong with a form builder. |
| [248](https://www.notion.com/product/all-features#feature-6x2Tt9ChSXZoC5exvtJ8lK) | Mark questions as mandatory | [No][wp-discussion] | Site-wide comment identity requirements do not let an author mark arbitrary questions required. | Validation is needed when forms become an intake channel. |
| [066](https://www.notion.com/product/all-features#feature-4MlocAOTzlwp1L1q5vCugJ) | Branch questions based on earlier answers | [No][wp-registry] | No conditional question flow is available. | Complex questionnaires can follow straightforward forms. |
| [029](https://www.notion.com/product/all-features#feature-6yt6sFYSE7vjPnk9egR1Y9) | Collect responses with or without names | [No][wp-discussion] | Comment settings control identity on comments. They do not configure anonymity per intake form. | Form authors need to decide whether submissions identify the respondent. |
| [127](https://www.notion.com/product/all-features#feature-659aUK02Yb3SDgE6JyB3AS) | Personalize the form and completion message | [No][wp-registry] | No form-level header, confirmation or completion screen designer. | Polish for public-facing intake flows. |
| [271](https://www.notion.com/product/all-features#feature-1b5tQ0nwuLukGXfpdxoOIt) | Distribute a form by link | [No][wp-registry] | No standalone intake form or form-specific sharing link. | Lets a wider group submit information without workspace membership. |
| [249](https://www.notion.com/product/all-features#feature-3HUwzp1IW7AhZQ9MkEbL2b) | Save each submission as a database record | [No][wp-registry] | Comments go into discussion threads. Core cannot map form answers into a record collection. | Connects intake to a workflow once forms exist. |
| [128](https://www.notion.com/product/all-features#feature-7JpboNRFynH4r5A9c2Aae2) | Notify the team when someone submits a form | [No][wp-discussion] | Email settings cover comments and notes. There are no general form submissions to track. | Automates follow-up for active intake queues. |
| [130](https://www.notion.com/product/all-features#feature-2rOsGOxQLI3Sq5ZZ63Yywx) | Place a form on a published site | [Partial][wp-embed] | The Embed block supports compatible services such as Crowdsignal. An external service must host and process the form. | Depends on both a form builder and public publishing. |

#### Buttons and automation (19)

| Source | Feature for wp-mem | Core | What WordPress provides or lacks | Why it can wait |
| --- | --- | --- | --- | --- |
| [049](https://www.notion.com/product/all-features#feature-3C2vPiC0yfRZ54kFy9xTjj) | Define actions for a reusable button | [No][wp-button] | A Button can navigate to a URL. It has no reusable collection of custom actions. | Saves repetitive work once teams have established routines. |
| [050](https://www.notion.com/product/all-features#feature-2SbKSuZWpGP9GJCw8dzncA) | Place an action button in a document | [Partial][wp-button] | Buttons inserts clickable links in a page. Arbitrary workflow steps cannot be attached. | Requires a way to define and run actions. |
| [051](https://www.notion.com/product/all-features#feature-204VG0jFpelInfbuBMwO48) | Give each database row an action button | [No][wp-button] | There is no per-record button property or row action designer. | Useful for repeatable operations on individual records. |
| [052](https://www.notion.com/product/all-features#feature-6EAhwcGJ4Styfgt3VStntn) | Start a workflow with a button press | [No][wp-button] | The editor cannot bind the click to a user-defined automation. | Extends one-off actions into multistep workflows. |
| [088](https://www.notion.com/product/all-features#feature-hgKpjjc8oK6EidekcglFm) | Run workflows when database content changes | [No][wp-pluginhooks] | Content hooks are for code. No user-configurable database automation engine ships. | Teams can begin with manual updates and ordinary collaboration alerts. |
| [215](https://www.notion.com/product/all-features#feature-4ONCdskCpOccsgTcvucvHQ) | Trigger a workflow when a page is created | [No][wp-addaction] | Developers can react to post saves. Editors cannot define a page-created trigger. | An event for automated onboarding and intake. |
| [233](https://www.notion.com/product/all-features#feature-2TW9TQEQggSbeudaqkDpy1) | Trigger a workflow when a field changes | [No][wp-pluginhooks] | Metadata hooks exist in PHP. Authors cannot use a field change as a trigger without code. | Supports routing records as their status changes. |
| [256](https://www.notion.com/product/all-features#feature-75pLvySBQifUUnAmEKxidY) | Run workflows on a schedule | [No][wp-wpcron] | WP-Cron schedules code callbacks and scheduled publishing. There is no general workflow scheduler for users. | Adds recurring background work after manual workflows are useful. |
| [036](https://www.notion.com/product/all-features#feature-1hsehBPfY79ZoxEXB76hCx) | Run a workflow only when conditions match | [No][wp-pluginhooks] | Core lacks a user-facing rules engine for conditional actions. | Lets authors limit which records an automation acts on. |
| [099](https://www.notion.com/product/all-features#feature-1XeloOYkA2Gq4cBFFDO59N) | Pass variables between workflow steps | [No][wp-pluginhooks] | No workflow variables or step-to-step data mapping. | A building block for more complex automations. |
| [109](https://www.notion.com/product/all-features#feature-618PKzVTvdhXUFaWEupLjd) | Edit a filtered set of pages automatically | [No][wp-list] | Bulk Edit is a manual operation on selected items. It does not automate changes to a saved filter. | Batch changes can follow ordinary editing, which is essential from the start. |
| [110](https://www.notion.com/product/all-features#feature-38LeKFyCHu1yHBEwIxcPBU) | Update a field from a workflow | [No][wp-custom] | An editor can change a custom field by hand. There is no workflow action to update it. | Automates a change that a person can initially make in a table. |
| [152](https://www.notion.com/product/all-features#feature-6OF0Ri0oD99L5H8bAy7Ydx) | Insert predefined blocks from an action | [No][wp-pattern] | Authors can insert patterns manually. An automation cannot insert them without code. | Extends reusable page templates to automated content insertion. |
| [273](https://www.notion.com/product/all-features#feature-6f3fXFhOoPzDhbnFAMUp4H) | Ask for confirmation before an action runs | [No][wp-button] | Some built-in operations ask for confirmation. Authors cannot add confirmation steps to their own workflows. | Include this before offering consequential automated actions. |
| [265](https://www.notion.com/product/all-features#feature-1zLSCMICJ3kP5KgL8TSjxa) | Send mail through a connected account | [No][wp-naturalemail] | WordPress sends system email. No automation action sends through a user-connected mailbox. | A workflow action distinct from receiving collaboration alerts. |
| [266](https://www.notion.com/product/all-features#feature-9na069p68FlDo7vmtXh95) | Send a custom alert from a workflow | [No][wp-notes] | Note alerts are built in. There is no custom workflow notification composer. | Useful for routing work beyond ordinary replies and mentions. |
| [267](https://www.notion.com/product/all-features#feature-3WZ1rayFWARy7ziO8GvbZN) | Post a workflow message to Slack | [No][wp-connectors] | No built-in Slack message action. | A service-specific delivery channel. |
| [315](https://www.notion.com/product/all-features#feature-2y2IMcpQktawiJ044RsIcn) | Call a webhook from a workflow | [No][wp-pluginhooks] | Core does not expose a configurable HTTP request step for workflows. | Enables outbound requests to other systems after actions exist. |
| [243](https://www.notion.com/product/all-features#feature-1qsJc2UbYyF8smaFZiFEts) | Create pages from templates on a schedule | [No][wp-wpcron] | A post can be published once at a future time. Core cannot recur a template into new pages. | A convenience for recurring agendas and checklists. |

#### Developer tools and integrations (7)

| Source | Feature for wp-mem | Core | What WordPress provides or lacks | Why it can wait |
| --- | --- | --- | --- | --- |
| [032](https://www.notion.com/product/all-features#feature-6dzvFFm833cSMtJbe5rcWt) | Subscribe to workspace events through webhooks | [No][wp-api] | The REST API does not include webhook subscription management or event delivery. | Event delivery helps integrations stay current without polling. |
| [205](https://www.notion.com/product/all-features#feature-1Nlvpu9AqJxKAhomTq2kb8) | Manage the workspace from a command line | [No][wp-cli] | WP-CLI is a separately installed tool. | A faster path for power users and scripted tasks. |
| [318](https://www.notion.com/product/all-features#feature-2fVfrNP6L6wy3qa5A1eao0) | Run custom background workers | [No][wp-wpcron] | WP-Cron invokes registered PHP callbacks. Users cannot define or run background workers from the dashboard. | Useful for long-running extensions and synchronization jobs. |
| [235](https://www.notion.com/product/all-features#feature-5b2SKYeeheoVkvpBSs4MF1) | Distribute integrations to other workspaces | [Partial][wp-plugindirectory] | WordPress plugins can be distributed across sites. There is no equivalent hosted public integration registration flow. | Requires a stable interface and an authorization model. |
| [094](https://www.notion.com/product/all-features#feature-5Gjitbx08Xyau2XOwf59wd) | Synchronize records from external tools | [No][wp-api] | The REST API exposes content but provides no live synchronization with project trackers or CRMs. | Live synchronization needs conflict handling beyond a one-time import. |
| [115](https://www.notion.com/product/all-features#feature-6Yng97bYrfZAyXenaM7mii) | Search across third-party services | [No][wp-search] | Core search is local. It does not search documents across external accounts. | Searching the local workspace is the first priority. |
| [176](https://www.notion.com/product/all-features#feature-1oZctg6DJFPng4cFEW8twU) | Give external AI clients access through MCP | [No][wp-mcp] | The Abilities API ships in core. Exposing it as an MCP server requires a separate adapter. | An optional route for connecting AI tools to pages, subject to the same permissions as the editor. |

#### Import from other tools (9)

| Source | Feature for wp-mem | Core | What WordPress provides or lacks | Why it can wait |
| --- | --- | --- | --- | --- |
| [145](https://www.notion.com/product/all-features#feature-3wmEbyMN6AUlNUuSPRc7rm) | Convert standalone HTML documents into pages | [Partial][wp-paste] | The editor converts supported pasted HTML into blocks. Tools → Import has no standalone HTML file reader. | General HTML conversion can follow support for the specific markup in a Notion export. |
| [317](https://www.notion.com/product/all-features#feature-4ni8M6fGjjGs3GRwByLTxn) | Bring in Word documents | [No][wp-import] | Pasting Word content is possible. Core does not open DOCX files as editable pages. | Add direct DOCX conversion when document-heavy teams need it. |
| [138](https://www.notion.com/product/all-features#feature-2xSp3hhSUYwiag4hksHwup) | Import from Google Docs | [No][wp-import] | No connected Google Docs import or document picker. | A convenience beyond downloadable text-based formats. |
| [067](https://www.notion.com/product/all-features#feature-vKyiSFofqn9pNQmEiYLb5) | Migrate a Confluence knowledge base | [No][wp-import] | No Confluence space or page importer. | An organization-specific migration path after the Notion path works. |
| [118](https://www.notion.com/product/all-features#feature-7rVscVye5VsmrN4EnuJzKM) | Migrate notebooks from Evernote | [No][wp-import] | No ENEX notebook importer. | A source-specific adapter for personal archives. |
| [241](https://www.notion.com/product/all-features#feature-54sc8IrrBqHveDgYapgZuI) | Convert Quip documents | [No][wp-import] | No Quip document converter. | Add if teams consolidating from Quip need dedicated support. |
| [034](https://www.notion.com/product/all-features#feature-7lSup9YtwJX0KMhEzt7oTr) | Migrate Asana tasks and projects | [No][wp-import] | No Asana project and task importer. | CSV offers a starting point for importing structured tasks. |
| [191](https://www.notion.com/product/all-features#feature-CMnJIbQ2jjNsRmtMpurGU) | Bring in Monday.com boards | [No][wp-import] | No Monday.com board importer. | A dedicated converter can preserve source-specific board details later. |
| [304](https://www.notion.com/product/all-features#feature-Rg9yjHvVOIzMnuwg7Zubm) | Migrate Trello boards and cards | [No][wp-import] | No Trello board or card importer. | A useful shortcut for teams changing task managers. |

#### Apps, offline work and calendars (18)

| Source | Feature for wp-mem | Core | What WordPress provides or lacks | Why it can wait |
| --- | --- | --- | --- | --- |
| [101](https://www.notion.com/product/all-features#feature-2vqROV7o0LkNcZbo28ORui) | Native desktop clients | [No][wp-app] | WordPress desktop software is distributed separately from the server package. | A browser workspace can serve desktop users first. |
| [102](https://www.notion.com/product/all-features#feature-1dGmukwqySBmvaNwAZcuZJ) | Tabs inside the desktop client | [No][wp-app] | Browser tabs are available through the browser. Core ships no desktop tab interface. | Browser tabs already support parallel documents. |
| [187](https://www.notion.com/product/all-features#feature-4f8ilLPHsfqwsQkbcHbSdA) | Native mobile clients | [No][wp-app] | Mobile web access works. The native apps are separate downloads. | A usable mobile web editor comes first. Native apps add device integration. |
| [188](https://www.notion.com/product/all-features#feature-3Swk1CSoHlsT2QIGm4ezns) | Push alerts on mobile devices | [No][wp-app] | Core sends email but provides no built-in mobile push service. | Email and the workspace inbox provide the first notification channels. |
| [189](https://www.notion.com/product/all-features#feature-6hrkUFkJeZqIRhyE8JtKI3) | Capture from another app’s mobile share sheet | [No][wp-app] | The server package cannot add an operating-system share extension. | A device-specific extension to quick capture. |
| [190](https://www.notion.com/product/all-features#feature-2HX2kFhfmfPbGYHIJjkwH5) | Phone home-screen widgets | [No][wp-app] | Phone widgets require a separate native app. | Convenient once a mobile client exists. |
| [210](https://www.notion.com/product/all-features#feature-4WxJA2b3Z01DbAHJLP28jM) | Download and edit pages offline | [No][wp-offline] | Session backups can preserve unsaved edits. Core has no downloadable offline workspace with later synchronization. | Valuable for travel. Reliable reconciliation of concurrent edits needs separate design. |
| [204](https://www.notion.com/product/all-features#feature-1Vxew1L4Oiz7RZUnO5xWkU) | A standalone calendar application | [No][wp-dateblock] | Calendar displays post archives and cannot manage appointments. | Scheduling a day is a broader job than showing database deadlines. |
| [055](https://www.notion.com/product/all-features#feature-7jWNEUbxNxPCXDZIzrJxiR) | Dedicated mobile calendar clients | [No][wp-dateblock] | No companion scheduling app ships. | Depend on a separate calendar product. |
| [054](https://www.notion.com/product/all-features#feature-6I5sd8kf3gTdum2XBxvzWF) | A keyboard command palette for the calendar | [No][wp-palette] | The Command Palette navigates WordPress content. There is no scheduling application to control. | An efficiency improvement for frequent schedulers. |
| [195](https://www.notion.com/product/all-features#feature-1NEyLNBAmwT6lBmw46zcaK) | View several calendars together | [No][wp-dateblock] | No external calendar accounts or combined schedule. | Combines personal and work schedules beyond database dates. |
| [089](https://www.notion.com/product/all-features#feature-4MplxmlHyLUdQAPFLBEObl) | Turn dated records into calendar events | [No][wp-dateblock] | Calendar can show publication dates. It cannot turn a record into a meeting with a duration and attendees. | An optional bridge between project tracking and personal scheduling. |
| [117](https://www.notion.com/product/all-features#feature-7vFihpc57agAWt1FAyoDcv) | Alert attendees before an event | [No][wp-settings] | Core has no event reminder service. | Specific to event management and calendar integration. |
| [300](https://www.notion.com/product/all-features#feature-2wZ7Jd6LOm2EC2ioiYdihf) | Display and arrange meetings across time zones | [No][wp-settings] | A site has a timezone setting. Scheduling meetings across attendee time zones is absent. | Advanced scheduling support can follow basic date and time handling. |
| [037](https://www.notion.com/product/all-features#feature-GpcsbhUEU4HBMhDADyToL) | Share calendar availability | [No][wp-dateblock] | No personal free/busy calendar or availability sharing. | Part of coordinating appointments across calendars. |
| [046](https://www.notion.com/product/all-features#feature-3hVqD0rG9Z2kGut9GRxP5z) | Accept bookings through a personal link | [No][wp-dateblock] | No appointment slots or booking URLs. | A self-service scheduling workflow. |
| [257](https://www.notion.com/product/all-features#feature-1WUYCnEo46IpT1TRSJRPZn) | Find and book meeting times | [No][wp-dateblock] | No meeting availability comparison or reservation system. | A separate scheduling capability beyond a list of deadlines. |
| [311](https://www.notion.com/product/all-features#feature-2xUijW46l7CfZ7KbvnmT1Z) | Join a video call from an event | [No][wp-button] | A normal URL can point to a call. No meeting-aware join control exists. | Provider-specific convenience for meeting attendees. |

#### AI assistance (14)

| Source | Feature for wp-mem | Core | What WordPress provides or lacks | Why it can wait |
| --- | --- | --- | --- | --- |
| [202](https://www.notion.com/product/all-features#feature-7vu44niIY8uiPsuBy3sxpg) | A personal assistant across the workspace | [No][wp-ai] | The AI Client is a developer interface. Core includes no ready-to-use personal assistant. | The core workspace should be useful without an AI service. |
| [028](https://www.notion.com/product/all-features#feature-6f59dIyC44J5X5jhSnAsA) | Generate draft text | [No][wp-ai] | No built-in prompt-to-draft interface or bundled generation model. | Optional help for starting a document. |
| [019](https://www.notion.com/product/all-features#feature-7DodCsFl3GG2RpVndXQblg) | Rewrite or refine existing prose with AI | [No][wp-ai] | The editor lacks an AI rewriting tool. | Adds assistance to an editor that must work independently. |
| [026](https://www.notion.com/product/all-features#feature-6kKMXZyEbFGyReYd4Wu2LY) | Translate content with AI | [No][wp-ai] | Interface translations do not translate the author’s content. | Optional support for multilingual teams. |
| [020](https://www.notion.com/product/all-features#feature-5ZNM4MMNvRZmThva9PVt3n) | Create or modify images with AI | [No][wp-ai] | Crop and resize tools exist. Generative image editing requires an additional implementation. | A creative tool beyond storing and displaying images. |
| [025](https://www.notion.com/product/all-features#feature-5ISFT13Mfj0CBHRQ8IN4b6) | Ask questions about workspace content | [No][wp-ai] | Search finds results but does not generate answers grounded in workspace content. | A conversational layer can follow reliable permission-aware search. |
| [017](https://www.notion.com/product/all-features#feature-2yrFX1pYFJrV7BJOh0zGky) | Ground AI answers in connected applications | [No][wp-connectorcode] | The connector registry can store connection settings. AI still needs a service that indexes and retrieves external documents. | Requires source connectors and permission checks across services. |
| [027](https://www.notion.com/product/all-features#feature-2Hsy5ZQNfXvlOXH7I6Ot5R) | Let an assistant search the web | [No][wp-ai] | No assistant with web search is included. | Extends research beyond information a team has chosen to store. |
| [123](https://www.notion.com/product/all-features#feature-FNc0Bh0irXA53x6AsKnP6) | Ask questions about uploads and images | [No][wp-ai] | The Media Library stores attachments. It cannot answer questions about them. | Adds analysis to ordinary file storage. |
| [016](https://www.notion.com/product/all-features#feature-7oX12xXmm3Msewi0mfD4kY) | Browse and resume AI conversations | [No][wp-ai] | Core ships no assistant conversations or history. | Useful once a chat assistant is available. |
| [022](https://www.notion.com/product/all-features#feature-6plirFtihnVOQz1whGTg6z) | Let AI remember context and adapt to the user | [No][wp-ai] | Core provides no AI context store or assistant personalization. | Personalization is optional and needs user control over retained information. |
| [015](https://www.notion.com/product/all-features#feature-1FuJ4xYNaRbGUMKm5RIvQb) | Have AI suggest field values for records | [No][wp-ai] | No AI-powered classification or property suggestions in the editor. | Automates summaries and tagging after manual fields work. |
| [024](https://www.notion.com/product/all-features#feature-704wvxQNSL4IzzQmqaTPZK) | Define database fields maintained by AI | [No][wp-ai] | Custom fields have no built-in AI computation or refresh policy. | A field definition can specify how AI should maintain its value over time. |
| [149](https://www.notion.com/product/all-features#feature-68wUFIalujuQcR93AtFMY4) | Use an agent to triage the inbox | [No][wp-ai] | No agent or cross-document inbox is provided. | A convenience after people can manage notifications directly. |

#### Agents and reusable skills (12)

| Source | Feature for wp-mem | Core | What WordPress provides or lacks | Why it can wait |
| --- | --- | --- | --- | --- |
| [078](https://www.notion.com/product/all-features#feature-doNCaHiLbajKgDOwHmXUO) | Build specialized agents for a team | [No][wp-abilities] | The Abilities API exposes operations to software. It does not create agents. | An extensible assistant system can follow established human workflows. |
| [006](https://www.notion.com/product/all-features#feature-2tchg3bo5ckIW3NCAYdQqg) | Write an agent’s operating instructions | [No][wp-abilities] | There is no agent authoring interface for instructions. | Part of authoring a specific assistant, separate from personal AI preferences. |
| [007](https://www.notion.com/product/all-features#feature-4pJXxQatBL5FurZGkvh3WV) | Choose an agent’s knowledge sources | [No][wp-abilities] | No tool for assigning documents or collections to an agent. | An agent builder needs to select relevant pages and databases. |
| [008](https://www.notion.com/product/all-features#feature-5tF6qFlJoPmg0LBcWQZuDi) | Let an agent call MCP tools | [No][wp-mcp] | No bundled agent with an MCP client for tool calls. | Adds external capabilities after the agent has an enforceable permission model. |
| [005](https://www.notion.com/product/all-features#feature-1ACJhFEGzvqZ2mmeWn9RQr) | Let an agent take actions in other apps | [No][wp-connectors] | Connecting a service does not provide an agent to operate it. | Cross-service actions require explicit authorization and traceability. |
| [009](https://www.notion.com/product/all-features#feature-6OLYJBrrddjBrW9fvQNby3) | Coordinate external agents from the workspace | [No][wp-abilities] | Core cannot dispatch work to outside agents or coordinate runs. | An advanced workflow for teams using several assistants. |
| [014](https://www.notion.com/product/all-features#feature-J2PcqOtXcYiEaInWsvFgE) | Start agent runs from events | [No][wp-pluginhooks] | Content hooks require implementation. There is no agent trigger UI. | Depends on agents and automated triggers. |
| [012](https://www.notion.com/product/all-features#feature-5kqjHPYBNHsyOKU8YxNyix) | Share and reuse agent configurations | [No][wp-abilities] | No agent definitions to publish, share or copy. | Useful once a team has built successful agents. |
| [013](https://www.notion.com/product/all-features#feature-4T887BNuSDi42pwFdofoI9) | Start an agent from a template catalog | [No][wp-abilities] | No catalog of executable agent templates. | A discovery feature for people adopting agents. |
| [280](https://www.notion.com/product/all-features#feature-rTDx9XzyDo1PWQAiIlLaN) | Save repeatable instructions as agent skills | [No][wp-abilities] | Registered developer abilities are distinct from user-authored agent playbooks. | Power users can package established agent workflows. |
| [279](https://www.notion.com/product/all-features#feature-30BASYv3deKqwIPCVS9u4R) | Browse ready-made skill templates | [No][wp-abilities] | No library of agent skill templates is bundled. | A catalog can follow reusable skills. |
| [203](https://www.notion.com/product/all-features#feature-4S7uIHg5cS9FskGl6vH2pQ) | Run agents from a dedicated mobile app | [No][wp-app] | No standalone native agent app is part of WordPress core. | Depends on AI workflows and a native mobile experience. |

#### Meeting assistance (8)

| Source | Feature for wp-mem | Core | What WordPress provides or lacks | Why it can wait |
| --- | --- | --- | --- | --- |
| [179](https://www.notion.com/product/all-features#feature-3dwiZ3zZ1X50B2BMkOZAzC) | Record audio during a meeting | [No][wp-blocks] | Audio embeds an existing recording. It cannot record a meeting. | A distinct capture workflow that needs clear participant controls. |
| [180](https://www.notion.com/product/all-features#feature-6zF6Icvj5wEgUnl3wzlI9q) | Prompt users to start transcription when a meeting begins | [No][wp-dateblock] | No meeting detection or transcription prompt. | Requires meeting detection and a transcription feature. |
| [181](https://www.notion.com/product/all-features#feature-11Gl5xyerPkGsuX3bUPE4h) | Transcribe speech into searchable text | [No][wp-ai] | Audio and video playback do not generate transcripts. | An optional alternative to writing meeting notes. |
| [226](https://www.notion.com/product/all-features#feature-17xUueNsIttSlMwE1uphP9) | Identify meeting participants in the notes | [No][wp-ai] | No meeting roster extraction or speaker identification. | Depends on meeting capture and reliable identification. |
| [021](https://www.notion.com/product/all-features#feature-1n5GxhU3VTnBLytHBrMtih) | Summarize meeting material with AI | [No][wp-ai] | No automatic meeting summary or action digest. | A time saver after teams can record decisions manually. |
| [302](https://www.notion.com/product/all-features#feature-2i4kUHLuye2DryRns25jCN) | Condense a transcript into a short recap | [No][wp-ai] | No transcript summarizer. | A specific output for recorded meetings. |
| [002](https://www.notion.com/product/all-features#feature-7yNjZxW5NGyU3HikXaZFGN) | Extract follow-up tasks from a meeting | [No][wp-ai] | No automatic extraction of tasks from a meeting. | A checklist can capture actions directly before automatic extraction. |
| [262](https://www.notion.com/product/all-features#feature-5ZJP3T9B00XDcck4NdCzjD) | Use AI to find information in meeting records | [No][wp-search] | Manually entered notes can be searchable content. There is no AI meeting archive or transcript search. | A specialized search experience on top of transcripts and notes. |

## 3. Settings and administration

The **Launch** marker identifies the 15 controls the first release needs. The rest depend on the audience or an optional feature. Introduce controls alongside the capability they govern. For example, an AI agent needs access limits before it can act.

### Accounts and personal preferences (8)

| Source | Feature for wp-mem | Core | What WordPress provides or lacks | When it matters |
| --- | --- | --- | --- | --- |
| [001](https://www.notion.com/product/all-features#feature-Y7gn95MR3MmG6mBWaRzdS) | Personal account controls | [Yes][wp-profile] | Users can edit their details, display name, email and password in Profile. | **Launch** · Let people maintain their identity, access and account preferences. |
| [170](https://www.notion.com/product/all-features#feature-gdbdgNqlwutcBzlJKNDG3) | Sign-in options | [Partial][wp-loginfilters] | Username or email with a password and password recovery are built in. Social sign-in, passkeys and SSO are absent. | **Launch** · Provide a dependable way to sign in and recover access. Additional providers can follow. |
| [306](https://www.notion.com/product/all-features#feature-4QfFIv2EVfXEFs28gUr49H) | A second verification step at sign-in | [No][wp-security] | Core has no built-in second-factor enrollment or challenge. | **Launch** · Let users protect their own accounts, particularly accounts with broad access. |
| [269](https://www.notion.com/product/all-features#feature-5xS10mpnSrCk6G8uUfBLgM) | Review devices and end sessions | [Partial][wp-session] | Profile offers Log Out Everywhere Else. Users cannot inspect and end individual browser sessions by device. | **Launch** · A user who loses a device needs a way to revoke that session. |
| [200](https://www.notion.com/product/all-features#feature-nLvouLepKVbfGkO6VDan5) | Choose notification channels and events | [Partial][wp-discussion] | Administrators toggle comment and note email site-wide. Individuals cannot choose which events reach each channel. | **Launch** · Give people control over which alerts reach their inbox and email. |
| [082](https://www.notion.com/product/all-features#feature-14mGXBvTHLAHVOhlXIHQM2) | Light, dark and system appearance | [Partial][wp-profile] | Admin color schemes are personal. They do not switch the entire workspace between light, dark and system modes. | A personal display preference independent of the content. |
| [167](https://www.notion.com/product/all-features#feature-1G6AaKExPjmWmm3UmHtZvi) | Interface languages and locale | [Yes][wp-profile] | Administrators choose a site language and users can select an installed language for their dashboard. | Let people choose their interface language as translations become available. |
| [103](https://www.notion.com/product/all-features#feature-2qM6laG4yWnr67k2teoQnr) | Enable developer tools | [Partial][wp-devmode] | Core recognizes development and debug constants in configuration. There is no per-user developer-tools switch in the interface. | Expose debugging options to people working on extensions. |

### Workspace members and access (14)

| Source | Feature for wp-mem | Core | What WordPress provides or lacks | When it matters |
| --- | --- | --- | --- | --- |
| [323](https://www.notion.com/product/all-features#feature-5z8PIDGX3A4U14xhiWNXS7) | Workspace administration | [Yes][wp-settings] | Settings and Users cover site preferences, registration, membership and default roles for one site. | **Launch** · Owners need a place to manage members and defaults from the first shared workspace. |
| [227](https://www.notion.com/product/all-features#feature-2e4fuAqnlwGMc9i5pLq2p8) | Access to read, comment, edit or manage content | [Partial][wp-access] | Roles and visibility govern reading, editing and publishing. Core lacks per-page grants for named viewers, commenters and editors. | **Launch** · Enforce the chosen rights consistently across pages, files, views and search. |
| [224](https://www.notion.com/product/all-features#feature-kBzKevMHfaCITEUWQZBX6) | Initial access for new pages | [Partial][wp-visibility] | New pages start as drafts. Published visibility is set per page and does not inherit a configurable parent sharing policy. | **Launch** · New documents need predictable visibility based on their location. |
| [272](https://www.notion.com/product/all-features#feature-hN0HRo3x6I8ReZmsRhWeB) | Who can share content with others | [Partial][wp-access] | Publishing and private-content capabilities limit distribution. There is no separate per-document right to reshare. | **Launch** · Reading a private page should not automatically confer the right to redistribute it. |
| [252](https://www.notion.com/product/all-features#feature-32I9zLeRGRZ1tlUFINE46W) | Roles and their capabilities | [Yes][wp-access] | Built-in roles carry different capabilities and administrators can assign them to users. | **Launch** · Distinguish workspace owners from members and limit administrative actions. |
| [140](https://www.notion.com/product/all-features#feature-4RKZFV5YoL1pz7gAPrmuHt) | Guest accounts scoped to individual pages | [No][wp-users] | Site roles are broader than a guest account restricted to a selected document. | **Launch** · An outside reviewer should see only the material shared with them. |
| [142](https://www.notion.com/product/all-features#feature-67Ip09LeNBKovh3V8tK1ab) | Review and revoke guest access | [No][wp-users] | Removing users is supported. There is no inventory of page guests or revocation of individual guest grants. | **Launch** · An owner must be able to remove a guest when a collaboration ends. |
| [072](https://www.notion.com/product/all-features#feature-5cVP6PJ1UevzcfZF3hOB3t) | Transfer ownership when a member leaves | [Yes][wp-author] | When removing a user, an administrator can reassign their authored content to another account. | **Launch** · Shared work must remain manageable after its creator departs. |
| [309](https://www.notion.com/product/all-features#feature-5BaEfeuNQXCYF3jCEmCe6i) | Manage groups for mentions and access | [No][wp-access] | Roles control capabilities. Custom groups for sharing and group mentions are absent. | Useful once assigning rights person by person becomes impractical. |
| [250](https://www.notion.com/product/all-features#feature-42Af11xvZwHiGzemd3O6NX) | Members with access only by explicit grant | [No][wp-access] | Subscriber is a site role. Users cannot be restricted to a list of individually granted pages. | Add a distinct restricted role if ordinary guest and member roles prove insufficient. |
| [119](https://www.notion.com/product/all-features#feature-20A9Y5Lo785UsoJdsVLkOt) | Rules for who may export content | [Partial][wp-access] | The export capability limits Tools → Export to authorized roles. A configurable per-workspace or per-page export policy is missing. | Add organizational restrictions for workspaces with formal data policies. |
| [237](https://www.notion.com/product/all-features#feature-7cLkroDbh3meu3gp9Gcr9v) | Limits on publishing to the web | [Partial][wp-access] | Publishing requires role capabilities. There is no single setting to forbid all public sharing while keeping internal publishing. | Require an owner policy before enabling publication to an unrestricted audience. |
| [062](https://www.notion.com/product/all-features#feature-1pAMgssm9tpQnbYMKxpJyy) | Access rules for individual database columns | [No][wp-custom] | Custom fields have no administrator-facing per-column read and edit permissions. | Needed when departments share records but must hide selected fields. |
| [080](https://www.notion.com/product/all-features#feature-CtMDIr1Dvy6uVlZN4nRyz) | Manage the workspace’s custom emoji | [No][wp-editor] | Unicode emoji are supported. Users cannot install a shared custom emoji set. | A shared personalization option for established communities. |

### Team spaces (10)

| Source | Feature for wp-mem | Core | What WordPress provides or lacks | When it matters |
| --- | --- | --- | --- | --- |
| [320](https://www.notion.com/product/all-features#feature-Po1aGtxuWdNcqI6WbgE56) | Directory of team spaces | [No][wp-multisite] | Single-site core has no directory of independently managed team spaces. | Give larger organizations an overview of membership, ownership and usage. |
| [182](https://www.notion.com/product/all-features#feature-dljIZjVfVnS4xRQlHbG46) | Membership roster for a team space | [No][wp-users] | Users lists accounts for the site, without separate team membership rosters. | Show who belongs to a department or working group. |
| [214](https://www.notion.com/product/all-features#feature-GIUcQ3D7ipEllGXGs1PNf) | Owner roster for a team space | [No][wp-users] | There is no owner role scoped to one team space. | Make the administrators responsible for a space identifiable. |
| [075](https://www.notion.com/product/all-features#feature-2P17C1wv2ycUte2BWDihhx) | Who can create team spaces | [No][wp-multisite] | There are no team spaces to create or restrict in a standard single-site installation. | Control the proliferation of spaces as an organization grows. |
| [155](https://www.notion.com/product/all-features#feature-1RC2ooEtW8zlZu0WcyQLzk) | Who can invite people into a space | [No][wp-access] | Account creation permissions apply across the site. They cannot be delegated by team space. | Delegate membership decisions to the appropriate team. |
| [098](https://www.notion.com/product/all-features#feature-5GOQ69kSMEGSKZOqPEuuap) | Automatic enrollment into selected spaces | [No][wp-settings] | A default role for new site users does not enroll people in specific teams. | Place current and incoming members in common spaces during onboarding. |
| [211](https://www.notion.com/product/all-features#feature-72JH5yQmNILodqIoyKRIIi) | Spaces anyone in the workspace can join | [No][wp-settings] | Site registration cannot provide self-service entry into selected spaces. | Support discoverable groups with self-service membership. |
| [059](https://www.notion.com/product/all-features#feature-2u2hjwiNUmSg8K9wn0Xgjh) | Discoverable spaces that require an invitation | [No][wp-access] | Core lacks a discoverable team area with invitation-only membership. | Let members find a team while restricting entry to approved participants. |
| [230](https://www.notion.com/product/all-features#feature-1iH4iYqRTKHGnUuxdmq8XG) | Spaces hidden from nonmembers | [No][wp-pageprivate] | Private pages use role-based visibility. There are no separate hidden teams with member lists. | Keep sensitive team areas out of navigation and discovery. |
| [275](https://www.notion.com/product/all-features#feature-2fN0evpHM2VObpOCFdDxG9) | Who can change a shared sidebar | [No][wp-navigation] | Navigation editing is tied to site and theme permissions. No per-team sidebar editor role. | Protect the navigation maintained for a whole team. |

### Data stewardship, security and operations (18)

| Source | Feature for wp-mem | Core | What WordPress provides or lacks | When it matters |
| --- | --- | --- | --- | --- |
| [039](https://www.notion.com/product/all-features#feature-4jjwgBvAQ298tlyaNOV2Pu) | Back up the workspace and recover from failure | [No][wp-backup] | Core has no complete backup and restore workflow for the database, uploads and configuration. An export alone cannot recover a site. | **Launch** · Operators need a tested restore process for content, metadata and attachments. |
| [321](https://www.notion.com/product/all-features#feature-4ZbMPxgAhtv19IPcLsglG3) | Export the complete workspace | [Partial][wp-export] | WXR exports content, comments, terms and metadata with attachment references. Media binaries and full site settings are absent. | **Launch** · Owners must be able to leave with their content, records and attachments. |
| [035](https://www.notion.com/product/all-features#feature-2jI5gO1uh6ygCftHMMzhO1) | Administrative audit trail | [No][wp-revisions] | Post revisions and recent activity do not provide a site-wide log of access and administrative changes. | Make sensitive changes traceable when oversight requirements grow. |
| [185](https://www.notion.com/product/all-features#feature-29BDxrl59Vme8YEqs6apoB) | Require multifactor authentication across an organization | [No][wp-security] | There is no core policy requiring a second sign-in factor. | Add central enforcement for organizations with a sign-in policy. |
| [255](https://www.notion.com/product/all-features#feature-7q0feiv5BVSxMexWwoRaeH) | Single sign-on through SAML | [No][wp-auth] | The standard login system does not include a SAML service provider. | Support organizations that rely on a central identity provider. |
| [258](https://www.notion.com/product/all-features#feature-4yGb0wC5oqOfAlTi3iSvg6) | Provision and remove accounts through SCIM | [No][wp-api] | The REST Users endpoint does not implement SCIM provisioning or deprovisioning. | Automate onboarding and departures for larger deployments. |
| [104](https://www.notion.com/product/all-features#feature-1rM67aAMTlF7UANWcz440y) | Verify and administer organization domains | [No][wp-settings] | A site URL does not verify a company domain or govern who can join by email domain. | Connect membership and access decisions to verified domains. |
| [156](https://www.notion.com/product/all-features#feature-1u6XCYRLdAZGemtzkVL5sp) | Allowed IP ranges | [No][wp-security] | No site access allowlist by IP range. Comment moderation rules are a separate feature. | Limit access by source address where a deployment requires it. |
| [198](https://www.notion.com/product/all-features#feature-5kY5y2qeJ0uipGNS3qAJnW) | Access rules on managed networks | [No][wp-security] | Core has no policy that restricts managed networks to approved workspaces. | Let an organization govern which workspaces its network can reach. |
| [085](https://www.notion.com/product/all-features#feature-1Koqueyqk38MIJLFaaOoz8) | Connect data loss prevention tools | [No][wp-privacytools] | Privacy export and erasure tools do not provide a data loss prevention connector. | Support organizations that monitor how sensitive content moves. |
| [086](https://www.notion.com/product/all-features#feature-7hDsrZQErpIOXku8LOaOVR) | Choice of storage region | [No][wp-settings] | The operator chooses the hosting location. Core offers no storage-region picker. | Relevant to managed hosting or deployments offering multiple locations. |
| [087](https://www.notion.com/product/all-features#feature-755HvbuKI6bUIiQzIACAVT) | Retention rules for workspace data | [Partial][wp-dm] | The trash purge interval defaults to 30 days and can be changed in configuration. Broader retention policies are absent. | Give administrators control over when different kinds of data expire. |
| [158](https://www.notion.com/product/all-features#feature-6QhK8CYCSdB9BuXPcQK5l5) | Preserve records under legal hold | [No][wp-privacytools] | There is no hold that suspends deletion or expiry for selected records. | Support organizations that need to suspend ordinary deletion. |
| [114](https://www.notion.com/product/all-features#feature-01KAFvP7ZIuitpcrf3zxNP) | Encryption keys controlled by the customer | [No][wp-security] | Core does not manage customer-controlled keys for encrypting stored workspace content. | An advanced deployment option for organizations managing their own keys. |
| [144](https://www.notion.com/product/all-features#feature-C8Ghd1d5mPsoFmRmiejUD) | HIPAA-related workspace configuration | [No][wp-privacytools] | There is no HIPAA-specific administration mode or bundled compliance workflow. | A specialized deployment requirement that would need independent assessment. |
| [264](https://www.notion.com/product/all-features#feature-6ZT5vvBsKKfEtO1lxWf5Mj) | Organizational security and compliance programs | [No][wp-privacytools] | Privacy tools exist, but formal organizational assurance programs are outside the core package. | Only pursue formal certifications for deployments that need them. Baseline security applies to every release. |
| [319](https://www.notion.com/product/all-features#feature-4cVvnI7jUC7iDULVcNb4OB) | Workspace-wide activity reports | [No][wp-dashboard] | Dashboard shows counts and recent activity. It has no workspace engagement reports. | Help administrators understand adoption across the organization. |
| [263](https://www.notion.com/product/all-features#feature-5V3IdHIT9jT5pC0qVPE9D8) | Seat counts, subscriptions and invoices | [No][wp-settings] | Self-hosted core has no seat subscriptions, invoices or billing console. | Relevant only if an operator offers a paid service. |

### Integrations and AI controls (12)

| Source | Feature for wp-mem | Core | What WordPress provides or lacks | When it matters |
| --- | --- | --- | --- | --- |
| [068](https://www.notion.com/product/all-features#feature-1bt1IcvA5DGcyodD0StlYL) | List of permitted integrations | [No][wp-connectors] | There is no per-workspace list of permitted external integrations. | Restrict which outside services a workspace may connect. |
| [070](https://www.notion.com/product/all-features#feature-2D5DNZaQi5xUYDWSGsepbb) | Manage linked apps and revoke connections | [Partial][wp-connectors] | Administrators can manage registered connectors and users can revoke application passwords. No unified per-user linked-app policy. | Give users and owners control over active authorizations. |
| [154](https://www.notion.com/product/all-features#feature-2IEWJTj5IRKAduGhEbjWve) | Credentials for private workspace integrations | [Partial][wp-password] | Application Passwords provide revocable API credentials tied to users. Core lacks independent workspace-owned tokens. | Issue and revoke credentials when a programmatic interface is available. |
| [209](https://www.notion.com/product/all-features#feature-5Lggn5LXMTvqezBkGX1isY) | OAuth authorization for third-party integrations | [No][wp-auth] | Application Passwords are available. An OAuth authorization server for delegated third-party access is absent. | Let users choose what an external application can access and revoke that access. |
| [031](https://www.notion.com/product/all-features#feature-1ocxO1HhEVN2JyOA7JT9pu) | API request quotas and throttling | [No][wp-limit] | Core has no general REST request quota, metering or throttling policy for integrations. | Set resource limits when exposing a developer API. |
| [177](https://www.notion.com/product/all-features#feature-3xRSwADrHhzUFyceQGEIAl) | Configure external MCP connections | [No][wp-mcp] | The Connectors screen does not manage external MCP servers in a standard install. | Manage connected tool servers if MCP support is offered. |
| [010](https://www.notion.com/product/all-features#feature-7an3HSiddniZ2PwyGUNVOT) | Limits on what agents may read or do | [No][wp-abilities] | Individual abilities check permissions. No agent identity, access policy or agent-specific scope editor ships. | Require scoped access before enabling agents to take action. |
| [011](https://www.notion.com/product/all-features#feature-6j8Xo5kioq60TlsxxEqE0o) | Review the execution history of agents | [No][wp-abilities] | There is no agent execution log or run inspector. | Make automated changes attributable and inspectable. |
| [018](https://www.notion.com/product/all-features#feature-7KE411Hf0QZtrfq23o0sqa) | Persistent personal instructions for AI | [No][wp-ai] | There is no user setting for persistent assistant instructions. | A user preference that applies across AI sessions. |
| [023](https://www.notion.com/product/all-features#feature-26DW85YzZLmFV6KybsLnmM) | Choose the AI model | [No][wp-connectorcode] | Provider registration and credentials are available. Core has no end-user model picker. | Relevant if a deployment offers multiple models or providers. |
| [199](https://www.notion.com/product/all-features#feature-6pzfd1N4SBN4yXihW1Lr3O) | Exclude workspace content from model training | [No][wp-aiswitch] | Site operators can disable core AI support. Any added provider governs its own training policy. There is no universal training opt-out. | Set this as the default before offering any AI service. |
| [076](https://www.notion.com/product/all-features#feature-3qrYD8iNG6KvTChcMzi8EL) | Control consumption of paid credits | [No][wp-connectors] | There is no credit balance or spending-control system in the core connector UI. | Only applies to integrations or hosted services with metered usage. |

### Publishing and site administration (6)

| Source | Feature for wp-mem | Core | What WordPress provides or lacks | When it matters |
| --- | --- | --- | --- | --- |
| [079](https://www.notion.com/product/all-features#feature-38E73fsXUJvP6X4ozyvu0c) | Map a custom domain to a published site | [Partial][wp-settings] | Site Address accepts an existing domain. DNS, certificate setup and per-site domain mapping are outside this screen. | A site owner controls its public address. |
| [246](https://www.notion.com/product/all-features#feature-mZIDdD0ygfOoy1cynuRgJ) | Control platform branding on public pages | [Yes][wp-brand] | Edit the footer template part in a block theme to remove or replace visible platform credits. | Let site owners choose visible attribution if public publishing is added. |
| [260](https://www.notion.com/product/all-features#feature-16nq0qj4LHdIavse7rBDQL) | Allow or prevent search engine indexing | [Yes][wp-reading] | Reading settings can request site-wide noindex. Search engines decide whether to honor it, and the pages stay accessible. | Site owners need an explicit policy for whether search engines can list a published site. |
| [268](https://www.notion.com/product/all-features#feature-7KzhfMab6APAet9vdjdrUd) | Search titles and metadata for sites | [Partial][wp-settings] | Site title, tagline, page titles, slugs and a site-wide indexing option exist. Per-page SEO title and description controls are missing. | Manage how published pages appear in search results. |
| [277](https://www.notion.com/product/all-features#feature-7JzFXspK9YZaN7oYp9aIA2) | Traffic reports for public sites | [No][wp-dashboard] | No built-in visitor, referral or traffic reporting. | Give publishers aggregate readership information if site hosting is offered. |
| [278](https://www.notion.com/product/all-features#feature-2bDKevrTKX1vjXhWrinKU3) | Site-wide theme and visual identity | [Yes][wp-styles] | Global Styles in a block theme controls typography, color, layout and default block styling. | Apply common styling to a collection of public pages. |

[wp-abilities]: https://developer.wordpress.org/apis/abilities-api/
[wp-access]: https://wordpress.org/documentation/article/roles-and-capabilities/
[wp-addaction]: https://developer.wordpress.org/reference/hooks/save_post/
[wp-ai]: https://make.wordpress.org/core/2026/03/24/introducing-the-ai-client-in-wordpress-7-0/
[wp-aiswitch]: https://github.com/WordPress/WordPress/blob/7.2/wp-includes/ai-client.php#L22-L36
[wp-api]: https://developer.wordpress.org/rest-api/
[wp-apiwp]: https://developer.wordpress.org/rest-api/reference/pages/
[wp-app]: https://apps.wordpress.com/
[wp-auth]: https://developer.wordpress.org/rest-api/using-the-rest-api/authentication/
[wp-author]: https://developer.wordpress.org/reference/functions/wp_delete_user/
[wp-backup]: https://developer.wordpress.org/advanced-administration/security/backup/
[wp-blockadd]: https://wordpress.org/documentation/article/adding-a-new-block/
[wp-blockoptions]: https://wordpress.org/documentation/article/more-options/
[wp-blocks]: https://developer.wordpress.org/block-editor/reference-guides/core-blocks/
[wp-bltheme]: https://wordpress.org/documentation/article/site-editor/
[wp-brand]: https://wordpress.org/documentation/article/template-part-block/
[wp-button]: https://wordpress.org/documentation/article/buttons-block/
[wp-cli]: https://make.wordpress.org/cli/handbook/guides/installing/
[wp-codeblock]: https://wordpress.org/documentation/article/code-block/
[wp-comments]: https://wordpress.org/documentation/article/comments-in-wordpress/
[wp-connectorcode]: https://github.com/WordPress/WordPress/blob/7.2/wp-includes/connectors.php#L216-L326
[wp-connectors]: https://make.wordpress.org/core/2026/03/18/introducing-the-connectors-api-in-wordpress-7-0/
[wp-contentblock]: https://wordpress.org/documentation/article/post-content-block/
[wp-corearchive]: https://wordpress.org/download/releases/
[wp-cover]: https://wordpress.org/documentation/article/cover-block/
[wp-crumb]: https://wordpress.org/documentation/article/breadcrumbs-block/
[wp-custom]: https://wordpress.org/documentation/article/assign-custom-fields/
[wp-dashboard]: https://wordpress.org/documentation/article/dashboard-screen/
[wp-data]: https://github.com/WordPress/WordPress/blob/7.2/wp-includes/view-config.php#L213-L344
[wp-dateblock]: https://wordpress.org/documentation/article/calendar-block/
[wp-devmode]: https://developer.wordpress.org/reference/functions/wp_is_development_mode/
[wp-discussion]: https://wordpress.org/documentation/article/settings-discussion-screen/
[wp-dm]: https://github.com/WordPress/WordPress/blob/7.2/wp-includes/default-constants.php#L387-L389
[wp-duplicate]: https://github.com/WordPress/WordPress/blob/7.2/wp-includes/build/scripts/core-actions/index.php#L22-L75
[wp-editor]: https://wordpress.org/documentation/article/wordpress-block-editor/
[wp-editorcontrast]: https://github.com/WordPress/WordPress/blob/7.2/wp-includes/css/dist/block-editor/style.css#L1288-L1301
[wp-embed]: https://wordpress.org/documentation/article/embeds/
[wp-embedcard]: https://wordpress.org/documentation/article/wordpress-embed/
[wp-enable]: https://github.com/WordPress/WordPress/blob/7.2/wp-includes/js/dist/editor.js#L7249-L7267
[wp-export]: https://wordpress.org/documentation/article/tools-export-screen/
[wp-feed]: https://developer.wordpress.org/advanced-administration/wordpress/feeds/
[wp-fileblock]: https://wordpress.org/documentation/article/file-block/
[wp-headers]: https://github.com/WordPress/WordPress/blob/7.2/wp-includes/js/dist/block-library.js#L102751-L102762
[wp-html]: https://wordpress.org/documentation/article/custom-html/
[wp-icon]: https://wordpress.org/documentation/article/icon-block/
[wp-import]: https://wordpress.org/documentation/article/tools-import-screen/
[wp-jump]: https://wordpress.org/documentation/article/page-jumps/
[wp-limit]: https://github.com/WordPress/WordPress/blob/7.2/wp-includes/rest-api/class-wp-rest-server.php
[wp-linkoptions]: https://wordpress.org/documentation/article/link-editing/
[wp-linksback]: https://wordpress.org/documentation/article/trackbacks-and-pingbacks/
[wp-list]: https://wordpress.org/documentation/article/pages-screen/
[wp-listposts]: https://wordpress.org/documentation/article/posts-screen/
[wp-lock]: https://developer.wordpress.org/reference/functions/wp_check_post_lock/
[wp-loginfilters]: https://github.com/WordPress/WordPress/blob/7.2/wp-includes/default-filters.php#L530-L532
[wp-markdown]: https://github.com/WordPress/WordPress/blob/7.2/wp-includes/js/dist/block-library.js#L52969-L52989
[wp-math]: https://wordpress.org/documentation/article/math-block/
[wp-mcp]: https://github.com/WordPress/mcp-adapter/
[wp-media]: https://wordpress.org/documentation/article/image-block/
[wp-multisite]: https://developer.wordpress.org/advanced-administration/multisite/create-network/
[wp-naturalemail]: https://developer.wordpress.org/reference/functions/wp_mail/
[wp-navigation]: https://wordpress.org/documentation/article/navigation-block/
[wp-notes]: https://wordpress.org/documentation/article/notes/
[wp-offline]: https://github.com/WordPress/WordPress/blob/7.2/wp-includes/js/dist/editor.js#L6528-L6565
[wp-pagetemplate]: https://wordpress.org/documentation/article/template-editor/
[wp-pageprivate]: https://wordpress.org/documentation/article/content-visibility-block-editor/
[wp-pages]: https://wordpress.org/documentation/article/create-pages/
[wp-palette]: https://wordpress.org/documentation/article/site-editor-command-palette/
[wp-password]: https://developer.wordpress.org/advanced-administration/security/application-passwords/
[wp-paste]: https://github.com/WordPress/WordPress/blob/7.2/wp-includes/js/dist/blocks.js#L8140-L8168
[wp-pattern]: https://wordpress.org/documentation/article/block-pattern/
[wp-plugindirectory]: https://developer.wordpress.org/plugins/wordpress-org/
[wp-pluginhooks]: https://developer.wordpress.org/plugins/hooks/
[wp-plugins]: https://wordpress.org/documentation/article/plugins-add-new-screen/
[wp-privacytools]: https://wordpress.org/documentation/article/wordpress-privacy/
[wp-profile]: https://wordpress.org/documentation/article/users-your-profile-screen/
[wp-query]: https://wordpress.org/documentation/article/query-loop-block/
[wp-reading]: https://wordpress.org/documentation/article/settings-reading-screen/
[wp-registry]: https://github.com/WordPress/WordPress/blob/7.2/wp-includes/blocks/blocks-json.php
[wp-revisions]: https://wordpress.org/documentation/article/revisions/
[wp-roster]: https://make.wordpress.org/core/2026/12/07/roster-of-design-tools-per-block-wordpress-7-2/
[wp-search]: https://developer.wordpress.org/rest-api/reference/search-results/
[wp-security]: https://developer.wordpress.org/advanced-administration/security/hardening/
[wp-session]: https://github.com/WordPress/WordPress/blob/7.2/wp-admin/user-edit.php#L784-L823
[wp-settings]: https://wordpress.org/documentation/article/settings-general-screen/
[wp-shortcut]: https://wordpress.org/documentation/article/keyboard-shortcuts-block-editor/
[wp-status]: https://github.com/WordPress/WordPress/blob/7.2/wp-includes/post.php
[wp-styles]: https://wordpress.org/documentation/article/styles-overview/
[wp-stylestable]: https://github.com/WordPress/WordPress/blob/7.2/wp-includes/blocks/table/style.css#L67-L85
[wp-table]: https://wordpress.org/documentation/article/table-block/
[wp-tabs]: https://wordpress.org/documentation/article/tabs-block/
[wp-toc]: https://github.com/WordPress/WordPress/blob/7.2/wp-includes/js/dist/block-library.js#L96161-L96169
[wp-users]: https://wordpress.org/documentation/article/users-screen/
[wp-views]: https://wordpress.org/documentation/article/site-editor-pages/
[wp-viewspec]: https://developer.wordpress.org/block-editor/reference-guides/view-config-reference/
[wp-visibility]: https://wordpress.org/documentation/article/page-post-settings-sidebar/
[wp-wpclient]: https://developer.wordpress.org/rest-api/using-the-rest-api/backbone-javascript-client/
[wp-wpcron]: https://developer.wordpress.org/plugins/cron/
[wp-wpoembed]: https://github.com/WordPress/WordPress/blob/7.2/wp-includes/class-wp-oembed.php#L58-L119
