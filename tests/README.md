# wp-mem roadmap tests

These are test-first examples for the [wp-mem roadmap](https://github.com/users/p3ob7o/projects/3). Each test name starts with its GitHub issue number. The same examples appear under **Unit tests** in that issue.

## Run the tests

From the repository root, use Node.js 22 or newer. The suite uses the built-in test runner and has no package dependencies.

```sh
# All roadmap tests
node --test tests/*.test.mjs

# Only the tests for issue 4
node --test --test-name-pattern='^#4 ' tests/editing.test.mjs
```

The initial suite is expected to fail. The project currently has no implementation. Each missing module or export produces a failure under its own issue number. As operations become available the same tests compare their actual results against the expected values.

## Find an issue

| Issues | Area | File |
| --- | --- | --- |
| 4–11 | Collection pages and block editing | [editing.test.mjs](editing.test.mjs) |
| 12–19 | Selection, media, accessibility and templates | [content.test.mjs](content.test.mjs) |
| 20–28 | Page lifecycle, hierarchy and links | [pages.test.mjs](pages.test.mjs) |
| 29–39 | Navigation, search, wiki and help | [navigation.test.mjs](navigation.test.mjs) |
| 40–48 | Records, fields and database layouts | [database.test.mjs](database.test.mjs) |
| 49–58 | Views, relations, templates and pagination | [views.test.mjs](views.test.mjs) |
| 59–69 | Permissions, live editing, discussions and alerts | [collaboration.test.mjs](collaboration.test.mjs) |
| 70–76 | Import, export and recovery | [portability.test.mjs](portability.test.mjs) |

## Connect an implementation

Each `check(issue, operation, description, input, expected)` call registers one test. For a case in `tests/pages.test.mjs`, the [helper](support/unit.mjs) imports the named operation from `src/pages.mjs`, calls it with an isolated copy of the input, awaits the result and compares it with `expected` using strict deep equality. A focused adapter can connect these examples to existing WordPress functionality. The module names and data shapes describe a proposed test interface. Storage and public API decisions remain open.

For **Verify** issues, test the corresponding WordPress behavior before deciding to add code. For **Extend** and **Add** issues, use the cases to drive the smallest change that satisfies the acceptance criteria. Keep the issue examples and assertions in sync when a requirement changes.

The tests cover individual decisions and transformations. Use the original issue checklists to verify end-to-end behavior in WordPress, including rendering, keyboard focus, mail delivery and multiple live sessions.
