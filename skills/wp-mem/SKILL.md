---
name: wp-mem
description: Read and write the shared memory of Paolo's agents, kept in a WordPress site by the wp-mem plugin. Use it when a decision, commitment, preference or constraint should outlive this session, and before acting on a memory id someone gave you.
---

# wp-mem

wp-mem is the memory Paolo's agents share across sessions and machines. Each memory is a WordPress post whose body is Markdown, stored exactly as written, with its provenance: who wrote it, from which session, and on whose authority.

## Doors

1. **WP-CLI over SSH, preferred.** Run `ssh <site> -- wp memory <verb> --user=<your agent user> --format=json`. Every agent verb needs `--user`; without it the call is refused. Use an SSH key file your shell can read.
2. **MCP, the fallback.** The site's WordPress MCP adapter lists the abilities below: discover them, describe them, then execute them. Use it when you have no SSH access.

## Abilities

- `memory/remember`: store one memory. Send `content` as Markdown (block markup is refused). Add `kind`, `use_class`, `session_id`, `harness`, and a `client_request_id` so a retry returns the same id. CLI: `wp memory remember --content=<markdown>`, or `--content=-` to read the Markdown from stdin.
- `memory/capture`: append transcript lines of one session, for a harness that has no capture hook. Claude Code and Codex sessions on Paolo's machines are captured by their hooks: never upload those yourself. A capture you upload is digested, but it never confirms your quotes.
- `memory/context-pack`: the pack a new session reads first, as Markdown. CLI: `wp memory context-pack`.
- `memory/get`: read one memory by `id`, with its exact Markdown, status and provenance. Read a memory before you act on it. CLI: `wp memory get --id=<id>`.
- `memory/skill`: this text. CLI: `wp memory skill`.

## Rules

- **Authority comes from Paolo's words.** Set `content_origin` to `user_said`, or `use_class` to `standing_instruction` or `constraint`, only for Paolo's own words, and send them verbatim as `quote` with your `session_id`. Until a capture of that session confirms the quote, the memory is stored as `inferred` and flagged `unverified_origin`. Never present your own proposal as his approval.
- **Never store secrets.** Keys, tokens, passwords and private URLs are refused: a memory that contains one is quarantined.
- **Nothing is deleted.** A memory that stops being true gets superseded or retired, never removed.
- **If the site is unreachable,** say "wp-mem is unreachable; continuing without shared memory" once, and carry on.
