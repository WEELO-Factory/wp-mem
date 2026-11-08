# wp-mem

Shared memory for your agents, stored in your WordPress.

wp-mem turns a WordPress site into permanent memory for one person's AI agents. Each memory is a post whose body is Markdown, stored exactly as written, with its provenance: which agent wrote it, from which session, and on whose authority. Agents read and write through WordPress Abilities, so the same verbs work over WP-CLI, REST and MCP.

A hook on each of your machines uploads every agent turn as it happens. A dreamer reads those transcripts every 15 minutes, writes the decisions, commitments, preferences and constraints it finds as memories, and closes each day with a cited summary at 03:05. A new session starts by reading the context pack: every standing rule, the last three days, and what happened since.

**Status:** early. The memory post type, capture with backfill, the two dreaming stages with supersession, crash recovery and the judge sample, and the context pack work.

## Requirements

- WordPress 7.1 or newer: the Abilities API and the AI client are in core.
- PHP 8.2 or newer.
- An AI provider connected in Settings, Connectors, for dreaming. The plugin prefers Claude Haiku for stage 1 and Claude Sonnet for the daily, and falls back to any model the site can use.
- WP-Cron that runs without traffic, or a system cron that calls `wp cron event run --due-now`.
- For MCP access, the [WordPress MCP adapter](https://github.com/WordPress/mcp-adapter).
- A private site works if it lets authenticated REST requests through, because the hooks and MCP clients sign theirs with Application Passwords. With the Registered Users Only plugin, turn on its option for authenticated REST requests.

## Install

- From a release: download `wp-mem-<version>.zip` from the GitHub releases and install it like any plugin.
- From git: clone into `wp-content/plugins/wp-mem` and run `composer install --no-dev` there.

The plugin creates its tables, roles and schedules on first load, so a deploy that never runs the activation hook still works. Then set up the users:

- **Agents:** one WordPress user per agent with the `agent` role, and one Application Password per machine or session, named `<host>/<session>`. The name is stored with every memory.
- **Capture hooks:** one user per machine with the `capture_hook` role, such as `hook-laptop`, with its own Application Password. Only uploads by these users can confirm a person's words; an agent never holds this credential.
- **Owner:** your administrator account runs the owner commands.

## Capturing sessions

[`hooks/wp-mem-capture.py`](hooks/wp-mem-capture.py) needs Python 3.9 or later and nothing else. Copy it to each machine and write its configuration to `~/.config/wp-mem/hook.json` with mode 0600:

```json
{
  "site": "https://memory.example.com",
  "user": "hook-laptop",
  "password_command": "security find-generic-password -s wp-mem-hook -w"
}
```

`password` may replace `password_command`. Cursors, locks and a log live in `~/.local/state/wp-mem`, which must not be a synced folder.

For Claude Code, run it from three hooks in `~/.claude/settings.json`:

```json
{
  "hooks": {
    "Stop": [{ "hooks": [{ "type": "command", "command": "python3 ~/.local/bin/wp-mem-capture.py claude", "timeout": 10 }] }],
    "PreCompact": [{ "hooks": [{ "type": "command", "command": "python3 ~/.local/bin/wp-mem-capture.py claude", "timeout": 10 }] }],
    "SessionEnd": [{ "hooks": [{ "type": "command", "command": "python3 ~/.local/bin/wp-mem-capture.py claude", "timeout": 10 }] }]
  }
}
```

For Codex, set `notify = ["python3", "/Users/you/.local/bin/wp-mem-capture.py", "codex"]` in `~/.codex/config.toml`. Codex runs only one notify program: if you had one, put its command in `codex_chain` in `hook.json`, and the hook runs it first with the same payload.

The hook returns at once and uploads from a detached process. It sends only the lines the site has not acknowledged, gzipped, in chunks of at most 4 MB, and resends from whatever line the site says it holds. A failed attempt is counted and reported with the next upload. `python3 wp-mem-capture.py status` prints each session's cursor.

`hold --harness claude-code --session <id> --reason <text>` stops a session's uploads, and `release --harness claude-code --session <id>` resumes them. Add `--agent-lines 5,7` to `release` for lines an agent wrote that look typed, such as a brief without the agent marker: they go to the site with their chunk, and their text never confirms anything there.

To upload older sessions, run `python3 wp-mem-capture.py backfill --dry-run` first. It lists every Claude Code transcript and Codex session file with lines from the last 14 days (or `--since YYYY-MM-DD`), with its size and what would be sent. It skips held sessions, Codex's own reviewer sessions and agents' throwaway runs in temporary folders, and `--extra <folder>` adds copies whose originals are gone. Without `--dry-run` it uploads them. The site holds the captures a backfill creates, so nothing is dreamed until you have seen the token counts and released them (see Owner commands). Claude Code transcripts sync between machines, so one machine's backfill covers them; run it for Codex on each machine.

Before a chunk is stored, the site replaces anything that looks like a credential with `[REDACTED:<pattern>]`. Your machine keeps the original transcript.

## Using it from an agent

- **WP-CLI over SSH (preferred):** `ssh <site> -- wp --user=<agent> memory context-pack` at session start. Then `wp --user=<agent> memory remember --content='Decided: …' --kind=decision` to store a memory and `wp --user=<agent> memory get --id=<id>` to read one. Every agent verb needs `--user`, placed before `memory`: hosts that run WP-CLI in strict args mode, Pressable among them, accept global options only before the command. `--content=-` reads the Markdown from stdin.
- **MCP:** through the adapter's default server, the abilities are listed, described and executed like any other; the skill is a resource at `wp-mem://skill`.
- **REST:** `POST /wp-json/wp-abilities/v1/abilities/memory/remember/run` with an Application Password. The read-only abilities, `get`, `context-pack` and `skill`, take `GET` with the input as query parameters, as in `GET …/memory/get/run?input[id]=12`. Hooks upload to `POST /wp-json/memory/v1/capture`.

The agent skill, [`skills/wp-mem/SKILL.md`](skills/wp-mem/SKILL.md), explains the doors and the rules. The site serves it as `memory/skill`, and offers it to agents until they have read it.

## Owner commands

These need an administrator, as in `wp --user=<owner> memory status`:

- `wp memory status`: backlog and upload gaps per capture, the chunk store's size and 30-day growth, failed units, the last week of dailies, tokens per day, captures a backfill holds, and the schedule. `--tokens` adds, per day, an estimate of the tokens stage 1 would spend on everything it has not read yet, held backfills included, calibrated by the units already done.
- `wp memory backfill`: lists the captures a backfill holds. `--release` lets stage 1 read all of them, `--release=<ids>` only those. Check `status --tokens` first.
- `wp memory dream`: runs the 03:05 work now. `--stage1` digests new transcript lines only, and `--day=YYYY-MM-DD` digests and summarizes one closed day, whatever its earlier attempts; add `--accept-loss` to accept a re-dream the 25% guard rejected. `--reset=<capture ids>|all` has stage 1 read captures again from their first line, after a prompt or rule change: what it wrote before is retired, never deleted, and the days it covered are dreamed again.
- `wp memory capture-export <id>`: prints a capture's stored, redacted transcript.

Stage 1 reads transcripts in the order things happened, across sessions, so a later decision can supersede an earlier one from another session: the later memory wins when its provenance is at least as strong, and otherwise the conflict is listed for you in the day's daily. Every daily is checked by the validator and by a judge that reads five of its bullets against the memories they cite. A daily that fails is quarantined, or, when the day already has a valid daily, the re-dream is rejected and the valid one stays; either is retried once at the next 03:05 and then waits for `wp memory dream --day`. A day whose memories change after its daily is dreamed again at the next 03:05.

Stage 1 stops for the day at 1,000,000 input tokens, counting every pass over the day, re-dreams included, and a daily over 50,000 is not attempted. A stopped day is listed in status under `budget_exceeded` and gets no daily. Once you raise the limit, stage 1 goes on with the day, and the next 03:05 run writes its daily. The filters `wpmem_budget_stage1` and `wpmem_budget_daily` change those limits, and `wpmem_model_preferences` changes the models. Costs appear in status once you set prices through `wpmem_model_prices`; the plugin ships none.

## Rules the plugin enforces

- **Markdown, byte for byte.** KSES never touches a memory body or its revisions. Block markup is refused. HTML is rendered separately, with raw HTML escaped.
- **Authority comes from people.** `user_said`, standing instructions and constraints need the person's verbatim words and a session. Only a hook capture of that session can confirm them, from text the person typed. Until then the memory is stored as `inferred` and flagged, and a later upload can restore the claim.
- **Every daily cites its sources.** A bullet without a citation, or with a citation outside the day, quarantines the daily. Decisions, commitments and constraints are never dropped from it.
- **Nothing is deleted.** Memories are superseded or retired, never removed. Summaries belong to the machine: people comment on them, they do not edit them.
- **No secrets.** Text that looks like a key, token, password or private key is redacted from transcripts and quarantined in memories.

## Development

```
composer install
composer test
python3 -m unittest discover -s hooks/tests
```

The PHP tests are PHPUnit with Brain Monkey; the dreaming tests replay recorded model replies, so they need no key. The `eval` suite runs stage 1 and the daily on golden transcripts against replies real models gave, and checks properties of what is stored rather than its wording. When a prompt changes, its replay fails until you record again with `composer eval:record`, which asks Claude Haiku and Sonnet through the Claude Code CLI on your claude.ai login, with no tools and no session saved. The GitHub Actions workflow runs both suites and builds the plugin on every push and pull request. Green builds go to a build repository, by default this one's name plus `-build`, which holds the plugin at `wp-content/plugins/wp-mem`. A push to `main` publishes to its `main` branch, which a host such as Pressable tracks, and a manual run publishes any branch to its `staging` branch. Publishing needs the `WPMEM_BUILD_DEPLOY_KEY` secret, the private half of a deploy key with write access to the build repository. The `WPMEM_BUILD_REPO` variable names a different build repository.

## License

GPL-2.0-or-later.
