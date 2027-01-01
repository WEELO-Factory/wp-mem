# The wp-mem workspace

Signed-in readers open wp-mem at the site’s home URL. A post or page permalink opens that document in the workspace when WordPress grants access. The native dashboard remains at `/wp-admin/`.

Visitors who are signed out see the WordPress login screen at the site root. To give them a public homepage, publish a page publicly and select it as the static homepage under **Settings → Reading**. WordPress renders that page and other public permalinks in the active theme, without the workspace sidebar or controls. A latest-posts homepage still leads to login. Invitations require sign-in even when the homepage is public.

## Before activating or upgrading

**Back up the database first.** Activation and the first upgrade from an earlier version change existing published and scheduled posts and pages to WordPress **Private**. This cancels legacy scheduled publication. A published, password-free static homepage selected in Reading stays public. So do items deliberately made public with wp-mem active. Reactivation also checks content added while the plugin was off and preserves schedules set in wp-mem. Drafts, pending reviews and trash keep their status.

Deactivation restores the theme at the site root. The status changes persist in WordPress. To restore the exact previous publication and scheduling choices, use the backup. See the [workspace backup and restore guide](backup-restore.md) for recoverable snapshots, host prerequisites and operator restore steps.

## Publishing and access

Choose **Visibility** in the Page or Post settings, or **Visibility at publication** in the publish panel. You need permission to edit and publish that document. Use WordPress's usual status and date controls to save a draft, request review, publish now or schedule publication. Choosing an audience on a draft, pending review or scheduled item gives that audience access only when the item is published.

| Visibility | Who can read the published page or post |
| --- | --- |
| **Private** (default) | The author, people with access through sharing, and users with WordPress access to private content, normally Editors and Administrators. |
| **Internal** | All members of this site, including Subscribers. Page-only guests still need access to the specific document. |
| **Public** | Anyone with the WordPress permalink, including signed-out visitors on a public site. Site privacy and password protection still apply. |

Changing the audience on a published item takes effect when you save. Existing grants remain in place. Returning an item to draft resets its audience to Private. Check [file storage](#protect-private-files) separately before sharing media.

WordPress has no site-members-only publication status. For **Internal**, wp-mem stores the document as WordPress **Private** and checks site membership for that document on each read. This is why WordPress can show **Private** while the workspace shows **Published · Internal**. The document appears in **Shared**, and membership grants no editing rights. Public items use native WordPress publication. Restricted schedules use the same WordPress date, Scheduled status and WP-Cron timing with a private publication callback. If wp-mem is disabled, they wait for reactivation.

In the WordPress REST API, use `meta._wp_mem_audience` with `private`, `internal` or `public`. The original `meta._wp_mem_explicit_public` opt-in remains available to older clients. See the [MCP examples](wordpress-com-mcp.md) for the corresponding document abilities.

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

After a standalone sign-in, WordPress uses your personal opening preference. If you choose **Site default**, it follows the administrator’s current setting. Saving a new site default keeps everyone’s explicit preferences, including the administrator’s.

- **Change the site default.** Administrators with `manage_options` can set **Open wp-mem after login** under **Settings → wp-mem → After login** and select **Save Changes**. In the workspace, select the profile icon at the bottom of the sidebar, choose **Administration → Site defaults** and select **Save defaults**.
- **Change your own preference.** Choose **Account → After sign-in** from the account menu or open **Users → Profile → wp-mem Workspace** in WordPress. Select **Site default**, **wp-mem workspace** or **WordPress admin**. Select **Save changes** in Account or **Update Profile** in WordPress. The **wp-admin** and **Open wp-mem** switches also save your personal choice for this site.

A valid local return link takes precedence, including an invitation or discussion link. A signed-in reader can visit the site root for the workspace or `/wp-admin/` for WordPress directly.

Through WordPress.com MCP, use `wp-mem/get-workspace-settings` and `wp-mem/update-workspace-settings` for the site’s `defaultMode`. Use `wp-mem/get-account` and `wp-mem/update-account` for your own `openingPreference`. Set it to `default` to follow the site again.

## Choose the workspace appearance

Open **Appearance** in the center of the sidebar footer. **System** follows your device, including changes while you work. Choose **Light** or **Dark** to keep one appearance. WordPress saves the choice for your account on this site.

The setting applies to the workspace and its embedded editor. Changing it keeps your draft open and leaves the published page, media and standalone WordPress dashboard unchanged. **High contrast** in Account, increased system contrast and forced colors take priority. Your chosen appearance returns when you turn those settings off.

Through WordPress.com MCP, read `appearance` with `wp-mem/get-account` and pass `{"appearance":"dark"}`, `{"appearance":"light"}` or `{"appearance":"system"}` to `wp-mem/update-account`.

## Second-factor sign-in

WordPress core has no built-in second-factor authentication. wp-mem integrates with the maintained official [Two Factor](https://wordpress.org/plugins/two-factor/) WordPress feature plugin (tested against `two-factor` 0.17.0, GPL-2.0-or-later) rather than bundling its own cryptography or login override.

- Install and activate **Two Factor** alongside wp-mem to offer Authenticator App (TOTP), single-use Recovery Codes and Email verification codes from **Users → Profile → Two-Factor Options** (linked from **Two-factor sign-in** in the account menu).
- Authenticator App enrollment requires verifying a live 6-digit code before enabling. After enrollment, password-only sign-in cannot create a browser session, original workspace destinations are preserved across the challenge, and disabling or modifying protection requires fresh session revalidation (`wp-login.php?action=revalidate_2fa`).
- Unenrolled accounts continue signing in normally. Non-interactive WordPress integrations keep working with WordPress Application Passwords.
- If a user has enrolled providers stored and their provider or the Two Factor plugin becomes unavailable, wp-mem fails closed rather than silently downgrading the account to password-only sign-in.

## What changes for the user

- The sidebar starts with **Home**, **Quick capture**, **Inbox** and **Search workspace** on desktop and mobile. Only people who can create pages see **Quick capture**.
- Readable handbook shortcuts appear below **Search workspace** only when a wiki with readable content is available to your account, opening each handbook’s home (or **Team Wiki** for a legacy curated index) and grouping multiple unpinned handbooks under **Wikis**. Pin any preferred wiki home to **Favorites** to avoid duplicate shortcuts while keeping it handy. When no wiki is configured or accessible, the sidebar, mobile navigation, command palette and empty-search recovery omit empty wiki destinations while keeping normal pages, search, `[[` links, backlinks and **Related pages** working without setup. Authorized editors can open **Wiki setup** from **Export and history** on any editable page (or reach `#/wiki` directly).
- **Create** groups **New page**, **New post** and **New database**. If your role allows just one action, it appears directly below **Search workspace** or the single handbook shortcut. If you have no creation permissions, this section stays hidden.
- **Favorites**, **Recent**, **Personal** and **Shared** appear when they have content. Recent starts collapsed. Hover over, focus or tap the circled **i** beside **Personal** to see who can access those items. The **Databases** section follows the page lists.
- Pages and posts use the same icons as in wp-admin. Long titles in the sidebar and on **Home** fit on one line. Hover over a shortened title to see it in full. Screen readers always get the full title.
- The site name stays at the top as you scroll. At the bottom, the profile icon and WordPress logo are on the left, **Appearance** is in the center, and **Help** and **Trash** are on the right. Select the WordPress logo to open **wp-admin**.
- Select the profile icon to open the account menu. Your display name and @username appear at the top, followed by account and security settings, import, workspace export, backup, administration, roles, guests, ownership transfer and sign-out. WordPress permissions determine which commands you see. **High contrast** is available inside **Account**.
- Use the sidebar button or Ctrl/⌘ + \ to collapse the sidebar (this also works inside the embedded block editor when no form field, IME composition or menu/dialog is active).
- In the reader, Code blocks provide accessible Copy and Wrap lines controls while preserving literal whitespace, and core Table styles render visible cell borders and padding. In the block editor, `Tab` and `Shift+Tab` move between Table cells and exit cleanly at the first and last cells.
- The top bar shows the path to the current page and contextual actions. The native block editor handles drafts, revisions and publishing.
- In the block editor, type `## ` for headings, `- ` or `1. ` for lists, `[] `, `[ ] ` or `[x] ` for interactive checklists, and `> ` for quotes (WordPress keeps native `> ` for quotes; use `/toggle` or `/details` to insert a collapsible toggle).
- Press Ctrl/⌘ + K to find posts and pages in the WordPress command palette. Use **Search records** within a database. The sidebar’s **Search workspace** action covers pages, posts and comments and supports type, person and date filters. It handles the shortcut on WordPress versions without the command palette.
- On narrow screens the sidebar opens in a WordPress dialog. Escape closes it and returns focus to the opener.

## UI development

Use WordPress core components as shipped. Reach for `@wordpress/components` and `@wordpress/icons` first, and let WordPress supply the theme, sizing, interaction states and accessibility behavior. Use core props and composition before adding CSS or a new control. When a workflow needs a custom layout, document the gap and keep the controls inside it native.

The workspace uses the host’s `wp.element` and `wp.components`. The settings toggle uses `ToggleControl` with a standard checkbox fallback. The dashboard switch uses a signed WordPress form so users can always reach the native dashboard, even if scripts fail.

WordPress 7.2 maps legacy menu icon names to SVGs when it renders wp-admin. The workspace uses the same registry and renders each SVG once for reuse across rows. Earlier versions use the corresponding Dashicons. Home cards let the core `MenuItem` label shrink below its default minimum width so the title leaves room for the icon.

Search uses the core `MenuItem` info slot for excerpts. Its fixed button height lets wrapped text spill into adjacent rows. Only results with excerpts grow to fit their content. The excerpt aligns with the title and can wrap long links inside the button so core hover and focus styles cover the whole result.

The site name and toolbar share a CSS grid row on desktop. Separate WordPress `Flex` containers cannot synchronize their heights when the toolbar wraps. Subgrid keeps the two headers aligned while the divider stays inside the main column.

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

Repeat with `--wp=6.9` for the minimum supported version.

## Verification before deployment

Test as a logged-out visitor, an Editor and a Subscriber. Check login with and without a public static homepage, then open a public post and a private page by permalink. Check each landing route, a direct Plugins URL, the no-script escape and the two-way preference. Create a draft, move between nested pages, edit and publish, then use a phone-sized viewport and the keyboard to reopen it. Verify the reader cannot discover a private title through search, breadcrumbs, recents, counts or a direct request. Revoke a grant and check an already-open session. Test deactivation with the workspace mode selected.

Each linked issue records its own automated checks. The browser and WordPress integration checks above are separate from the unit suite.

## Delivery order

- [#78 · Open the wp-mem workspace from the dashboard](https://github.com/WEELO-Factory/wp-mem/issues/78) · 11 tests
- [#79 · Switch between the workspace and native WordPress](https://github.com/WEELO-Factory/wp-mem/issues/79) · 5 tests
- [#80 · Build a Notion-style workspace frame and sidebar](https://github.com/WEELO-Factory/wp-mem/issues/80) · 3 tests
- [#81 · Connect sidebar navigation to accessible WordPress pages](https://github.com/WEELO-Factory/wp-mem/issues/81) · 4 tests
- [#82 · Read, create and edit pages inside the workspace](https://github.com/WEELO-Factory/wp-mem/issues/82) · 5 tests
- [#83 · Connect search, quick capture and inbox to the sidebar](https://github.com/WEELO-Factory/wp-mem/issues/83) · 5 tests
- [#84 · Support narrow screens, keyboard navigation and high contrast](https://github.com/WEELO-Factory/wp-mem/issues/84) · 4 tests
- [#85 · Open databases and task views from the workspace](https://github.com/WEELO-Factory/wp-mem/issues/85) · 5 tests
- [#86 · Bring sharing, discussions and live presence into the page header](https://github.com/WEELO-Factory/wp-mem/issues/86) · 4 tests
- [#87 · Expose import, export and recovery in workspace menus](https://github.com/WEELO-Factory/wp-mem/issues/87) · 5 tests
