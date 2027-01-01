# wp-mem development

## Contributing

We welcome contributions from humans, humans working with AI agents, and AI agents working on their own. We’re excited to see AI-generated code.

Send us a **pull request or a prompt**. Keep it small, solve one problem well, and tell us how to check the result. We’ll reject slop and contributions with an overly broad or unclear scope.

Before you start, check the [issues](https://github.com/WEELO-Factory/wp-mem/issues) and [pull requests](https://github.com/WEELO-Factory/wp-mem/pulls) to see if someone is already working on it.

### Send a prompt

[Open an issue](https://github.com/WEELO-Factory/wp-mem/issues/new) or add your prompt to an existing one. Describe the problem, what you expect to happen and how we can check the result. For a bug, include the steps to reproduce it and what happens today.

### Open a pull request

Work on a branch based on `main`. If you don't have write access, you can use a fork. [Build and test the change](#build-and-test-locally), then open your pull request against `main`.

Link the issue and explain how to try the change. Tell us which checks passed, which failed and what you couldn't verify.

## What every change needs

### Build on WordPress core

Start with posts, metadata, revisions, capabilities and the block editor. For the UI, use WordPress components, icons, DataViews and DataForm with their existing props and styles.

If you need to extend core, explain in the issue or pull request which option you tried, where it falls short and why your addition is the smallest change that works. See the [workspace UI guidance](docs/wp-admin.md#ui-development) and [database index rationale](docs/databases.md#why-one-sql-table) for examples.

### Make every feature accessible through WordPress.com MCP

Describe how an agent can discover and complete the same task through WordPress.com's Model Context Protocol (MCP) server. Reuse an existing WordPress ability when it covers the task. Otherwise, add the missing operations in [includes/abilities/](includes/abilities/) and register them with [`wp_mem_mcp_register()`](includes/abilities.php).

Use the same WordPress operations and permission checks as the UI. Check access to each object, including in search results and exports. Update the [MCP feature index](docs/wordpress-com-mcp.md#feature-index).

### Test every change in behavior

Every feature and bug fix needs both unit and end-to-end tests. Cover the expected result, failure cases and permission boundaries. For a bug, reproduce the failure in a test before fixing it.

- Add [unit tests](tests/README.md) for the underlying behavior. Start roadmap test names with the original issue number and a space, such as `#4 `.
- Exercise the user workflow in [Chromium against WordPress](tests/e2e/README.md#run-locally).
- Test discovery, execution, the resulting state and denied access through [WordPress Abilities REST and MCP](docs/wordpress-com-mcp.md#verify-the-integration). Report local adapter results separately from any live WordPress.com checks.

## Build and test locally

CI uses Node.js 24 and PHP 8.4. For local development, you'll need Node.js 22.13 or later, npm, PHP CLI 8.1 or later with DOM, GD, mbstring, PDO SQLite and ZIP, Composer, curl and unzip.

### Install the dependencies

Run the commands below from the repository root.

```sh
npm --prefix scripts/dataviews ci --ignore-scripts
npm --prefix tests/integration ci --ignore-scripts
npm --prefix tests/e2e ci --ignore-scripts
(cd tests/e2e && npx playwright install --only-shell chromium)
composer install
```

### Build and lint

[Rebuild the assets](docs/databases.md#build-and-verify) after editing workspace sources and before running the browser tests. Commit any changed bundles under `assets/admin/`. CI rebuilds them and checks for differences.

```sh
npm --prefix scripts/dataviews run build
npm --prefix scripts/dataviews run lint
npm --prefix scripts/dataviews run typecheck
composer lint
```

[JavaScript checks](.github/workflows/js-lint.yml) run Biome on `src/`, `scripts/` and `tests/`, and TypeScript `checkJs` on `src/**/*.mjs`, `src/admin/*.jsx`, and the test files listed in `tsconfig.tests.json`. [PHP checks](.github/workflows/php-lint.yml) cover syntax, reasons for `phpcs:ignore` comments, PHPCS and PHPStan level 5.

### Run the tests

```sh
node --test tests/*.test.mjs scripts/parity/*.test.mjs
npm --prefix tests/integration test
node tests/integration/live.mjs
node tests/integration/php.mjs
npm --prefix tests/e2e run coverage
node tests/abilities/run.mjs
node tests/abilities/run.mjs --mcp
npm --prefix tests/e2e test
```

The [CI workflow](.github/workflows/e2e.yml) runs these tests and the Blue Finch checks on pull requests.

## Update the release log

For each release, compare the new tag with the previous one and check the published notes. Add the newest entry at the top of the [release log](CHANGELOG.md) with the version, GitHub publication date in UTC, release link and full comparison. Lead with any upgrade steps or compatibility changes. Summarize what changed for users and contributors, leaving later work on `main` for the next release.

## Notion parity

The [dashboard](https://github.com/WEELO-Factory/wp-mem/blob/parity/README.md) links each feature in the [catalog](FEATURES.md) to its issues and test results. The **WP core** column describes what WordPress could already do. **Status** tells you whether someone has verified the feature in wp-mem or found a gap.

The nice-to-haves are split into [Already in WordPress core](FEATURES.md#nice-to-have---already-in-wordpress-core) and [Needs to be built](FEATURES.md#nice-to-have---needs-to-be-built). If core covers only part of a task, keep it in the second list and describe the missing part. You can also [download a searchable copy](https://github.com/WEELO-Factory/wp-mem/raw/refs/heads/parity/index.html) to use offline.

## Update parity

1. Open the feature's issue from the dashboard. If it's untracked, use **Create issue** and keep the Notion link in the issue body. That's how the dashboard identifies the feature.
2. Try the same task in WordPress and Notion. Use the issue's acceptance criteria or verification checklist to compare the results.
3. Comment on the issue with the steps you took, what matched and any differences you found. Link your tests or pull request if you have one.
