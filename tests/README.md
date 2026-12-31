# wp-mem roadmap tests

The [frontend end-to-end suite](e2e/README.md) runs the 73 user-facing features in Chromium against a fresh WordPress install. Its index links each feature to the browser tests and their GitHub issue.

These are test-first examples for the [wp-mem roadmap](https://github.com/orgs/WEELO-Factory/projects/1). Each test name starts with its GitHub issue number. The same examples appear under **Unit tests** in that issue.

## Run the tests

From the repository root, use Node.js 22 or newer and PHP CLI 8.1 or newer. The unit suite uses the built-in test runner. The comment ratchet and the assert-arity check read JavaScript and TypeScript with the `typescript` package from `scripts/dataviews`, so install that package first with `npm --prefix scripts/dataviews ci --ignore-scripts`. The same ratchet reads XML comments with PHP `DOMDocument`. Type-check the test files that currently pass `checkJs` with `npm --prefix scripts/dataviews run typecheck`.

```sh
# All roadmap tests
node --test tests/*.test.mjs

# Only the tests for issue 4
node --test --test-name-pattern='^#4 ' tests/editing.test.mjs
```

Individual PRs implement a subset of the roadmap. Use the issue number to run focused checks on a branch. Run the entire suite once the feature branches are combined. Each missing module or export produces a failure under its own issue number.

The [database integration checks](../docs/databases.md#build-and-verify) run the migration and record queries on a fresh WordPress Playground site.

## Find an issue

| Issues | Area | File |
| --- | --- | --- |
| 4–11 | Collection pages and block editing | [editing.test.mjs](editing.test.mjs) |
| 12–19 | Selection, media, accessibility and templates | [content.test.mjs](content.test.mjs) |
| 20–28 | Page lifecycle, hierarchy and links | [pages.test.mjs](pages.test.mjs) |
| 29–39 | Navigation, search, wiki and help | [navigation.test.mjs](navigation.test.mjs) |
| 40–48 | Records, fields and database layouts | [database.test.mjs](database.test.mjs), [dataviews.test.mjs](dataviews.test.mjs) |
| 49–58 | Views, relations, templates and pagination | [views.test.mjs](views.test.mjs), [dataviews.test.mjs](dataviews.test.mjs) |
| 59–69 | Permissions, live editing, discussions and alerts | [collaboration.test.mjs](collaboration.test.mjs) |
| 70–76 | Import, export and recovery | [portability.test.mjs](portability.test.mjs) |
| 78–87 | Dashboard, native switch, sidebar, documents and workspace tools | One file per issue named `wp-admin-<area>.test.mjs` |
| 723–745 | WordPress core workflows | [core-workflows.test.mjs](core-workflows.test.mjs) uses the [disposable WordPress install](e2e/README.md#compare-wordpress-core-with-the-workspace) to check rendering, persistence and access. |

See the [workspace plan](../docs/wp-admin.md) for the plugin boundaries and the manual verification checklist.

## Connect an implementation

Each `check(issue, operation, description, input, expected)` call registers one test. For a case in `tests/pages.test.mjs`, the [helper](support/unit.mjs) imports the named operation from `src/pages.mjs`, calls it with an isolated copy of the input, awaits the result and compares it with `expected` using strict deep equality. A focused adapter can connect these examples to existing WordPress functionality. The module names and data shapes describe a proposed test interface. Storage and public API decisions remain open.

For **Verify** issues, test the corresponding WordPress behavior before deciding to add code. For **Extend** and **Add** issues, use the cases to drive the smallest change that satisfies the acceptance criteria. Keep the issue examples and assertions in sync when a requirement changes.

The tests cover individual decisions and transformations. Use the original issue checklists to verify end-to-end behavior in WordPress, including rendering, keyboard focus, mail delivery and multiple live sessions.

## Test secret scanning

The [secret scanning workflow](../.github/workflows/secret-scan.yml) runs [these tests](ci/secret-scan.test.mjs) separately with its pinned Gitleaks CLI. To run them locally, use Git, Bash, jq, Node.js 24 and Gitleaks 8.30.1.

```sh
scan_dir=$(mktemp -d)
ln -s "$(command -v gitleaks)" "$scan_dir/gitleaks"
RUNNER_TEMP="$scan_dir" node --test tests/ci/secret-scan.test.mjs
```

The tests create disposable repositories under `scan_dir` and use synthetic findings. They verify detection, clean scans, failed history reads and invalid reports without changing the working tree.
