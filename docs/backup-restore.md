# Workspace backup and operator restore

wp-mem provides a versioned, integrity-checked **recoverable workspace snapshot** workflow for site administrators ([WordPress core backup guidance](https://developer.wordpress.org/advanced-administration/security/backup/)). It is intentionally separate from offline portable exports ([#361](https://github.com/WEELO-Factory/wp-mem/issues/361)): portable exports optimize for reading Markdown, HTML and CSV outside WordPress, whereas snapshots preserve structured WordPress content, metadata, access rules and original media bytes for disaster recovery.

## Host-level prerequisites

A workspace snapshot captures wp-mem workspace data inside WordPress. It does **not** replace host-level infrastructure backups. Before a disaster-recovery restore, ensure at the host level:

1. WordPress core, the `wp-mem` plugin, `wp-config.php`, database engine and web server / TLS configuration are provisioned and healthy.
2. WordPress user accounts that should retain authorship, page sharing grants or database `person` fields exist on the target site with matching `user_login` (or unique `user_email`).
3. If restoring onto a populated site rather than a clean target, take a host-level SQL dump and `wp-content/uploads` backup first so you can roll back the entire site if needed.
4. Keep downloaded snapshot ZIP files in private, access-controlled off-site storage.

## Snapshot scope and privacy

| Included in snapshot (`schemaVersion: 1`) | Explicitly excluded |
| --- | --- |
| Workspace pages and posts (`page`, `post`), statuses, `post_parent` hierarchy and non-secret metadata | User passwords (`user_pass`), activation keys, session tokens and application passwords |
| Databases (`wp_mem_db`), typed schemas, relation targets, custom first-column label (`_wp_mem_title_column`), safe metadata, saved views, default view, presets and templates | WordPress salts/keys (`wp-config.php`), nonces and auth cookies |
| Database records (`wp_mem_record`), typed field values, cross-database relation links and safe metadata | Post passwords (`post_password`); password-protected published items are downgraded to `private` |
| Media attachments (`attachment`) and original verified binary bytes | Opaque share link tokens (`_wp_mem_sharing_links`) and pending invitations (`_wp_mem_sharing_invites`) |
| Threaded comments, private comment flags, mentions and editor-only WordPress Notes with replies, quote anchors and resolution history | WordPress user accounts, roles table, themes, plugins and core binaries |
| Named object access grants (`_wp_mem_sharing_grants`), visibility restrictions, resharing policies and initial-access policies across pages, posts, databases and records | Transient edit locks (`_edit_lock`, `_edit_last`) |
| Supported workspace settings (`wp_mem_default_admin_mode`, wiki root page, static front page when restored, resolved user pins) | Unrelated third-party secrets matching credential key patterns |

Private server-side snapshots are stored **outside `ABSPATH`** with `0700`/`0600` filesystem permissions and served only through authenticated `manage_options` REST routes with `Cache-Control: no-store, private`. No downloadable backup archive is written to `wp-content/uploads/` or any public web directory.

## Integrity and pre-write validation

Every snapshot archive (`wp-mem-workspace-snapshot`, schema version `1`) contains:

- `manifest.json` declaring the format, schema version, timestamp, counts, scope, per-entry byte lengths and SHA-256 checksums, plus a canonical `integrity.entriesDigest`.
- `data/*.json` payloads (`users`, `documents`, `databases`, `records`, `attachments`, `comments`, `access`, `settings`).
- `media/<id>-<filename>` raw attachment bytes.

Before **any** database or upload write occurs, validation rejects:

- Unauthenticated callers (`401`) and non-administrators (`403`).
- Oversized compressed archives, oversized entries, excessive entry counts or zip-bomb uncompressed totals.
- Corrupt ZIP files, path traversal (`..`, absolute paths, backslashes, NUL bytes), symbolic links, disallowed paths or unlisted entries.
- Unsupported archive formats (such as Notion ZIPs or portable exports) and unsupported `schemaVersion` values.
- Missing entries, byte-length mismatches, SHA-256 mismatches or tampered `entriesDigest`.
- Unsafe or mismatched media payloads (executable/script types are rejected).
- Serialized PHP strings in snapshot metadata (`wp_mem_unsafe_meta_value`).
- Restore confirmation tokens that do not match the caller, archive digest and `duplicateHandling` strategy (`wp_mem_confirmation_mismatch`).

On self-hosted sites (and whenever `WP_MEM_PRIVATE_MEDIA_DIR` is configured), attachments belonging to non-public workspace documents, databases or records are always restored into protected private media storage (failing closed if private storage is unavailable), regardless of the snapshot's `isPrivate` flag. On WordPress.com without an explicit `WP_MEM_PRIVATE_MEDIA_DIR`, WordPress.com uses standard uploads by default: attachments explicitly marked private in the snapshot (`isPrivate: true` or protected `?wp_mem_media=` URLs) still fail closed rather than falling back to public uploads, whereas non-private-marked attachments on non-public parents restore to standard WordPress uploads and emit the `public_media_url` warning because direct upload URLs may be accessible to anyone who has the URL.

## Operator restore procedure

### In the workspace UI

1. Sign in as a WordPress **Administrator** (`manage_options`), select the profile icon at the bottom of the sidebar and choose **Backup & restore**.
2. **Create a snapshot:** optionally enter a label and choose **Create & download snapshot**. Store the downloaded `.zip` archive in private off-site storage.
3. **Prepare the target site:** provision a clean (or disposable) WordPress installation with `wp-mem` active and create any matching user accounts you want linked.
4. **Validate and preview:** upload the `.zip` archive (or select a stored private snapshot) and choose a duplicate strategy (`skip`, `update` or `duplicate`). Review the verified digest, item counts, unresolved identities and warnings. No writes occur during validation.
5. **Confirm and restore:** check the acknowledgement box, enter the shown confirmation phrase (`RESTORE <8-char-digest>`) and choose **Restore workspace**.
6. **Verify recovery:** inspect the restore report (counts, media SHA-256 verification count, partial failures and unresolved identities), reopen nested pages and database records, check downloaded media bytes, and confirm restricted users remain denied on private content. Re-issue any needed share links or pending invitations.

### Through WordPress.com MCP

Administrators can run the equivalent workflow through the WordPress Abilities API / WordPress.com MCP:

1. `wp-mem/get-backup-status` — inspect scope, limits, counts, stored private snapshots and last restore report.
2. `wp-mem/create-workspace-backup` — create a snapshot (pass `{"includeArchiveBase64":true}` to retrieve archive bytes for clean-target transfer).
3. `wp-mem/validate-workspace-backup` — validate `snapshotId` or `archiveBase64` with `duplicateHandling`, review impact and obtain `confirmationToken`.
4. `wp-mem/restore-workspace-backup` — pass `snapshotId` or `archiveBase64`, `confirm: true`, `confirmationToken` and `duplicateHandling` to execute the restore.
5. `wp-mem/delete-workspace-backup` — delete a privately stored snapshot archive.

## Unresolved identities, retry and rollback

- **Cross-site link remapping:** recognized internal links pointing to the source site (permalinks, `?page_id=`/`?p=`, `#/read/`, `#/edit/`, `#/database/` and attachment URLs) are remapped to the target site's origin and new IDs; external URLs are left untouched.
- **Unresolved users (fail-closed):** if a snapshot references a user account absent on the target site, sharing grants across pages, databases and records, `_wp_mem_allowed_user_ids`, resharing delegates, initial-access policy grants and private saved views for that user are omitted, database `person` values for that user are cleared, and post authorship falls back to the restoring administrator. Every omission is previewed in `omittedState`, `unresolvedIdentities` and `warnings` before confirmation.
- **Interrupted or partial restore (safe retry):** every restored object records `_wp_mem_restore_source` keyed by the archive's `entriesDigest` and original ID. If a restore stops partway or reports `partialFailures`, fix the underlying condition, re-validate the same snapshot and run restore again with `duplicateHandling: "skip"`. Already-restored items are reused in the ID map without creating duplicates, and parent hierarchy, relations, references and record indexes are re-linked across all mapped items.
- **Rollback:** because WordPress posts, metadata and uploaded files span multiple tables and filesystem writes, full site rollback uses your pre-restore host database and uploads backup. For targeted cleanup on a shared site, the restore response returns `idMap` (`pages`, `databases`, `records`, `attachments`, `comments`) identifying every restored object.
