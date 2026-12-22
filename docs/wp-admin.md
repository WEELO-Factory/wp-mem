# The wp-mem workspace

Signed-in readers open wp-mem at the site’s home URL. A post or page permalink opens that document in the workspace when WordPress grants access. The native dashboard remains at `/wp-admin/`.

Visitors who are signed out see the WordPress login screen at the site root. To give them a public homepage, publish a page publicly and select it as the static homepage under **Settings → Reading**. WordPress renders that page and other public permalinks in the active theme, without the workspace sidebar or controls. A latest-posts homepage still leads to login. Invitations require sign-in even when the homepage is public.

## Before activating or upgrading

**Back up the database first.** Activation and the first upgrade from an earlier version change existing published and scheduled posts and pages to WordPress **Private**. This cancels scheduled publication. A published, password-free static homepage selected in Reading stays public. So do items deliberately made public with wp-mem active. Reactivation also checks content added while the plugin was off. Drafts, pending reviews and trash keep their status.

Deactivation restores the theme at the site root. The status changes persist in WordPress. To restore the exact previous publication and scheduling choices, use the backup. See the [workspace backup and restore guide](backup-restore.md) for recoverable snapshots, host prerequisites and operator restore steps.

## Publishing and access

- Use **New post** or **New page** when your WordPress account has the corresponding capability. Drafts and pending reviews still work. On first publication, the WordPress visibility control starts at **Private**. Choose **Public** to let visitors read the document. The same choice applies when scheduling.
- If you disable pre-publish checks or use the Classic Editor, use **Make public on first publish** to opt in.
- To make an existing private item public, change its visibility in the WordPress editor. Moving a public item back to draft clears the previous public choice.
- WordPress normally lets authors read their own private work. Editors and Administrators can read other authors’ private posts and pages. Signing in as a Subscriber opens the workspace without granting access to everyone’s private work. Existing document-specific sharing grants still apply in wp-mem.
- Public links use WordPress permalinks. Private post status protects the document. Check storage separately before sharing a file.
- In the WordPress REST API, set `meta._wp_mem_explicit_public` to `true` with the first `publish` or `future` request to opt in. WordPress checks the user’s publishing and editing capabilities.

## Protect private files

### Self-hosted WordPress

Set `WP_MEM_PRIVATE_MEDIA_DIR` in `wp-config.php` to a persistent directory outside the web server’s document root, WordPress installation, content directory and public uploads. For a site served from `/srv/example/public`, a suitable configuration could be

```php
define( 'WP_MEM_PRIVATE_MEDIA_DIR', '/srv/example/wp-mem-private' );
```

Give PHP read and write access (for example, mode `0700` for the PHP account). Include the directory in backups and keep it out of static hosting and CDN rules. The plugin refuses new private uploads if it cannot establish protected storage. Local SQLite sites with a `DB_PATH` outside the web root can use a directory alongside the database.

Uploads to a nonpublic page, post, database or record use a WordPress attachment and a permission-checked URL (`/?wp_mem_media=<id>`). On a change from public to private, wp-mem tries to move exclusive child files, including thumbnails, original images and image-edit backups. If migration fails, the old URL may still work. Files used by other public pages, existing Media Library uploads and previously downloaded copies may remain public.

### WordPress.com

WordPress.com uses standard Media Library storage by default. **On a public site, anyone with the file URL can open it, even when the page is private.** Making a page private or revoking a collaborator’s access does not revoke the file URL. Keep confidential files out of these uploads. The upload form, block editor and ZIP import preview warn about this before uploading media. Site-wide privacy rules may further restrict access.

An explicitly configured protected directory takes precedence. If it is unavailable, the upload fails. Restoring a backup that requires private storage also requires a protected directory.

### Check an existing file

Check `storage` and `publiclyRetrievable` with `wp-mem/get-media` before treating an existing file as confidential.

The workspace reader previews a PDF when the core File block has preview enabled and the reader has access to the matching attachment. A download link remains available when the browser cannot preview the file. The reader strips arbitrary embedded objects and frames.

## Discussions and page comments

- Signed-in workspace collaborators can discuss published, private and draft pages from the **Discuss** panel in the page header. WordPress creates new pages with comments closed by default; editors can turn comments on with **Enable comments** (or **Allow comments**) or switch to **Private notes** for editor-only feedback.
- On the public theme front end (for logged-out visitors), WordPress renders comments on a Page only when the active page template or page content includes the standard **Comments** block (`core/comments`). Some block themes, including the bundled WordPress 7.2 **Ipsum** theme, include the Comments block on the Posts (`single`) template but omit it from the default Pages (`page`) template. Add the standard Comments block to a compatible page template (or directly in the page) when you want public visitors to read or submit page comments while preserving the active theme’s rendering.
- WordPress comment moderation settings (such as manual approval, moderation keys and disallowed keys) remain in force for public comments. Private editorial Notes (WordPress core Notes and wp-mem’s Private notes tab) stay strictly separate from public comments and remain hidden from non-editors.

## Choose the default dashboard

The site default and each user’s personal opening preference are separate per-site settings for standalone sign-ins (sign-ins at `/wp-login.php` with no explicit return link, including signing in after a password reset when no return target was carried).

- **Change the site default (administrators with `manage_options`):** Use **Open wp-mem after login** in either of two screens:
  - In wp-admin: **Settings → wp-mem**, under **After login**, then **Save Changes**.
  - In the workspace: open **Administration** in the sidebar (**Workspace administration**), go to the **Site defaults** card, then **Save defaults**.
  - Through WordPress.com MCP: read and update `defaultMode` (`"workspace"` or `"native"`) with `wp-mem/get-workspace-settings` and `wp-mem/update-workspace-settings`. Ordinary members without `manage_options` cannot view or change site defaults in either screen or through these abilities.
  - Saving the site default from either screen or via MCP updates only the current site’s default for accounts set to follow it. It never clears or overwrites your own explicit personal preference or any other member’s preference.
- **Set a personal preference or opt back into the site default (per account, per site):**
  - Clicking **WordPress admin** in the workspace sidebar saves an explicit **WordPress admin** preference for your account on this site and opens `/wp-admin/index.php`. Clicking **Open wp-mem** in the WordPress admin bar on native single-site `/wp-admin/` screens saves an explicit **wp-mem workspace** preference and opens the workspace.
  - To choose an explicit preference or opt back into the site default, open **Account** in the workspace sidebar (then **Save changes**) or **Users → Profile → wp-mem Workspace** (linked as **Profile** on **Settings → wp-mem** and **Open WordPress Profile** in the **Account** dialog, then **Update Profile**). Under **After sign-in**, choose **Site default (wp-mem workspace)** or **Site default (WordPress admin)**, **wp-mem workspace**, or **WordPress admin**.
  - Selecting the **Site default** option clears only your own per-site personal override so future standalone sign-ins follow the current site default again. Other accounts and other sites keep their own preferences. Through WordPress.com MCP, a signed-in user can inspect or update their own choice with `wp-mem/get-account` and `wp-mem/update-account` (`openingPreference`: `"default"`, `"workspace"`, or `"native"`).
- **Direct visits and scoped return links:** A direct visit to the site root (`/`) opens the workspace for a signed-in reader, and a direct visit to `/wp-admin/` opens WordPress. Sign-ins with a valid local return link on the current site (within its install path on subdirectory installs) override both the site default and any personal preference — including `/wp-admin/` URLs, local document links, and scoped workspace invitation/share (`wp_mem_invite` or `wp_mem_share`, with optional `wp_mem_page`) or discussion (`wp_mem_page`, `wp_mem_scope`, `wp_mem_thread`, and optional `wp_mem_message`) links, dropping unknown query parameters on scoped workspace root links. Off-site, malformed, credential-bearing, login-loop, or outside-install-path return URLs are rejected and fall back to the account’s resolved local destination (accounts without `read` remain in WordPress admin).

## Second-factor sign-in

WordPress core has no built-in second-factor authentication. wp-mem integrates with the maintained official [Two Factor](https://wordpress.org/plugins/two-factor/) WordPress feature plugin (tested against `two-factor` 0.17.0, GPL-2.0-or-later) rather than bundling its own cryptography or login override.

- Install and activate **Two Factor** alongside wp-mem to offer Authenticator App (TOTP), single-use Recovery Codes and Email verification codes from **Users → Profile → Two-Factor Options** (linked directly from **Two-factor sign-in** in the workspace sidebar).
- Authenticator App enrollment requires verifying a live 6-digit code before enabling. After enrollment, password-only sign-in cannot create a browser session, original workspace destinations are preserved across the challenge, and disabling or modifying protection requires fresh session revalidation (`wp-login.php?action=revalidate_2fa`).
- Unenrolled accounts continue signing in normally. Non-interactive WordPress integrations keep working with WordPress Application Passwords.
- If a user has enrolled providers stored and their provider or the Two Factor plugin becomes unavailable, wp-mem fails closed rather than silently downgrading the account to password-only sign-in.

## What changes for the user

- The sidebar puts Search, Home, Inbox and creation above collapsible sections for posts, pages and databases. Use the sidebar button or Ctrl/⌘ + \ to collapse it (this also works inside the embedded block editor when no form field, IME composition or menu/dialog is active).
- In the reader, Code blocks provide accessible Copy and Wrap lines controls while preserving literal whitespace, and core Table styles render visible cell borders and padding. In the block editor, `Tab` and `Shift+Tab` move between Table cells and exit cleanly at the first and last cells.
- The top bar shows the path to the current page and contextual actions. The native block editor handles drafts, revisions and publishing.
- In the block editor, type `## ` for headings, `- ` or `1. ` for lists, `[] `, `[ ] ` or `[x] ` for interactive checklists, and `> ` for quotes (WordPress keeps native `> ` for quotes; use `/toggle` or `/details` to insert a collapsible toggle).
- Press Ctrl/⌘ + K to find posts and pages in the WordPress command palette. The sidebar’s **Search** action also supports type, person and date filters. It handles the shortcut on WordPress versions without the command palette.
- On narrow screens the sidebar opens in a WordPress dialog. Escape closes it and returns focus to the opener.

## UI development

Use WordPress core components as shipped. Reach for `@wordpress/components` and `@wordpress/icons` first, and let WordPress supply the theme, sizing, interaction states and accessibility behavior. Use core props and composition before adding CSS or a new control. When a workflow needs a custom layout, document the gap and keep the controls inside it native.

The workspace uses the host’s `wp.element` and `wp.components`. The settings toggle uses `ToggleControl` with a standard checkbox fallback. The dashboard switch uses a signed WordPress form so users can always reach the native dashboard, even if scripts fail.

The page hierarchy, embedded editor, board lanes and calendar grid need their own layout. Keep those rules in `assets/admin/frame.css` and use WordPress design tokens where available. See [Databases](databases.md) for DataViews, DataForm and support for earlier WordPress releases.

## Integration boundaries

1. Choose the authenticated workspace after WordPress resolves the main query, using [template_redirect](https://developer.wordpress.org/reference/hooks/template_redirect/) and [template_include](https://developer.wordpress.org/reference/hooks/template_include/). The existing wp-admin menu entry forwards old bookmarks and invitation links to the site root.
2. Load workspace dependencies only inside the authenticated template and the embedded editor. Preserve the active theme for public visitors and native routing for previews, feeds, REST, cron and administration.
3. Post signed mode changes through WordPress. Store [per-site user options](https://developer.wordpress.org/reference/functions/update_user_option/) and derive safe destinations locally. Hiding navigation is a presentation choice. Enforce object permissions again on every read, search result and write.
4. Keep presentation and state transitions separate. WordPress owns content, identity, capabilities and persistence. Individual JavaScript modules calculate view state from supplied records and user actions. Integration tests must also exercise real hooks and persistence.
5. Build each feature in a separate PR. The existing roadmap tests form the shared baseline. Keep changes to administration, page navigation, commands, databases, collaboration and transfer independently reviewable.

## Automated checks

Run `node --test tests/*.test.mjs` with Node.js 22+ and PHP CLI 8.1+. Each issue lists the command to run its own cases. Run `php tests/integration/settings.php /path/to/wordpress` to check the WordPress hooks, dashboard switches, permissions and site defaults. Pass an unpacked copy of WordPress. The harness uses the real hook dispatcher with in-memory settings and redirect capture. It never loads site configuration or connects to a database.

The plugin ships compiled scripts. After editing the workspace, rebuild both bundles and run the integration checks from the repository root with Node.js 22.13 or newer.

```sh
npm --prefix scripts/dataviews ci --ignore-scripts
npm --prefix scripts/dataviews run build
npm --prefix tests/integration ci --ignore-scripts
npm --prefix tests/integration test
node tests/integration/live.mjs
```

The DOM check mounts the compiled workspace with WordPress components and simulated REST responses. It covers navigation, dialogs, keyboard focus, the editor handoff, unsaved changes and the dashboard toggle. The live editing check covers concurrent typing, retries, conflicts and revoked access.

Run the WordPress integration tests on disposable Playground sites. The activation fixtures deliberately change published content.

```sh
for fixture in activation privacy posts public-render records; do
    npx @wp-playground/cli@latest run-blueprint --wp=7.2 \
        --mount="$PWD:/wordpress/wp-content/plugins/wp-mem" \
        --blueprint="tests/integration/$fixture.json" || exit 1
done
npx @wp-playground/cli@latest run-blueprint --wp=7.2 --site-url=http://example.test \
    --mount="$PWD:/wordpress/wp-content/plugins/wp-mem" \
    --blueprint=tests/integration/activation-multisite.json
```

Repeat with `--wp=6.2` for the minimum supported version.

## Verification before deployment

Test as a logged-out visitor, an Editor and a Subscriber. Check login with and without a public static homepage, then open a public post and a private page by permalink. Check each landing route, a direct Plugins URL, the no-script escape and the two-way preference. Create a draft, move between nested pages, edit and publish, then use a phone-sized viewport and the keyboard to reopen it. Verify the reader cannot discover a private title through search, breadcrumbs, recents, counts or a direct request. Revoke a grant and check an already-open session. Test deactivation with the workspace mode selected.

Each linked issue records its own automated checks. The browser and WordPress integration checks above are separate from the unit suite.

## Delivery order

- [#78 · Open the wp-mem workspace from the dashboard](https://github.com/p3ob7o/wp-mem/issues/78) · 11 tests
- [#79 · Switch between the workspace and native WordPress](https://github.com/p3ob7o/wp-mem/issues/79) · 5 tests
- [#80 · Build a Notion-style workspace frame and sidebar](https://github.com/p3ob7o/wp-mem/issues/80) · 3 tests
- [#81 · Connect sidebar navigation to accessible WordPress pages](https://github.com/p3ob7o/wp-mem/issues/81) · 4 tests
- [#82 · Read, create and edit pages inside the workspace](https://github.com/p3ob7o/wp-mem/issues/82) · 5 tests
- [#83 · Connect search, quick capture and inbox to the sidebar](https://github.com/p3ob7o/wp-mem/issues/83) · 5 tests
- [#84 · Support narrow screens, keyboard navigation and high contrast](https://github.com/p3ob7o/wp-mem/issues/84) · 4 tests
- [#85 · Open databases and task views from the workspace](https://github.com/p3ob7o/wp-mem/issues/85) · 5 tests
- [#86 · Bring sharing, discussions and live presence into the page header](https://github.com/p3ob7o/wp-mem/issues/86) · 4 tests
- [#87 · Expose import, export and recovery in workspace menus](https://github.com/p3ob7o/wp-mem/issues/87) · 5 tests
