---
name: wp-mem
description: Read and write the shared memory of Paolo's agents, kept in a WordPress site by the wp-mem plugin. Use it at the start of every session to load the context pack, when a decision, commitment, preference or constraint should outlive this session, and before acting on a memory id someone gave you.
---

# wp-mem

wp-mem is the memory Paolo's agents share across sessions and machines. Each memory is a WordPress post whose body is Markdown, stored exactly as written, with its provenance: who wrote it, from which session, and on whose authority.

## At session start

Load the context pack before you start work: `ssh <site> -- wp --user=<your agent user> memory context-pack`. It holds every active constraint, standing instruction and commitment, the last three daily summaries, the memories stored since, and an index of the ids it cites.

- `Overdue: yes` means the dreamer is behind and recent work may be missing. Say so if it matters to the task.
- `Incomplete: yes` or `Not included for size` lists ids that did not fit. `get` the ones you need.
- When you rely on a memory, cite it as `[[m:<id>]]`, and `get` it before you act on it.

## Doors

1. **WP-CLI over SSH, preferred.** Run `ssh <site> -- wp --user=<your agent user> memory <verb> --format=json`. Every agent verb needs `--user`; without it the call is refused. Put it before `memory`: some hosts accept WP-CLI's global options only there. Use an SSH key file your shell can read.
2. **MCP, the fallback.** The site's WordPress MCP adapter lists the abilities below: discover them, describe them, then execute them. Use it when you have no SSH access.

## Abilities

- `memory/context-pack`: the pack above, as Markdown. Add `--budget_tokens=<n>` for a smaller or larger pack; the default is 8000.
- `memory/remember`: store one memory. Send `content` as Markdown (block markup is refused). Add `kind`, `use_class`, `session_id`, `harness`, and a `client_request_id` so a retry returns the same id. CLI: `wp memory remember --content=<markdown>`, or `--content=-` to read the Markdown from stdin.
- `memory/get`: read one memory by `id`, with its exact Markdown, status and provenance. CLI: `wp memory get --id=<id>`.
- `memory/capture`: append transcript lines of one session, for a harness that has no capture hook. Claude Code and Codex sessions on Paolo's machines are captured by their hooks: never upload those yourself. A capture you upload is digested, but it never confirms your quotes.
- `memory/skill`: this text. CLI: `wp memory skill`.

## Your sessions are captured

On Paolo's machines a hook uploads every turn of Claude Code and Codex sessions. Every 15 minutes a dreamer reads the new turns and stores the decisions, commitments, preferences and constraints it finds. At 03:05 it writes a cited summary of the day before. You do not need to remember everything yourself. Remember a thing when another session will need it within the next half hour, or when the transcript alone would not make it clear.

## Rules

- **Authority comes from Paolo's words.** Set `content_origin` to `user_said`, or `use_class` to `standing_instruction` or `constraint`, only for Paolo's own words. Send them verbatim as `quote`, with your `session_id`. Only his typed words in a hook capture of that session confirm the claim; until then the memory is stored as `inferred` and flagged `unverified_origin`. Never present your own proposal as his approval.
- **Mark every prompt you write for another session.** Some apps, T3 Code among them, record a prompt an agent sends exactly like one Paolo types, and so do the `claude -p` runs an agent starts from them. When you write a prompt that another session receives as its user turn (a thread you launch, a brief you hand off, a task you delegate, a message you send into a running session, a `claude -p` prompt), make its first line a bracketed note that starts with `agent`, such as `[agent brief from claude-sol, not Paolo's words]`. wp-mem reads that turn as agent text, so nothing in it, not even words you quote from Paolo, can confirm a claim. Prompts of `claude -p` runs started from a script, and scheduled-task prompts, count as agent text without the marker.
- **Never store secrets.** Keys, tokens, passwords and private URLs are refused: a memory that contains one is quarantined.
- **Nothing is deleted.** A memory that stops being true gets superseded or retired, never removed.
- **If the site is unreachable,** say "wp-mem is unreachable; continuing without shared memory" once, and carry on.
