# wp-mem

Shared memory for your agents, stored in your WordPress.

wp-mem turns a WordPress site into permanent memory for one person's AI agents. Each memory is a post whose body is Markdown, stored exactly as written, with its provenance: which agent wrote it, from which session, and on whose authority. Agents read and write through WordPress Abilities, so the same verbs work over WP-CLI, REST and MCP.

**Status:** early. This first part ships the memory post type and three abilities: `memory/remember`, `memory/get` and `memory/skill`. Capture of agent conversations, nightly summaries and the session-start context pack come next.

## Requirements

- WordPress 7.1 or newer (the Abilities API is in core since 6.9).
- PHP 8.2 or newer.
- For MCP access, the [WordPress MCP adapter](https://github.com/WordPress/mcp-adapter).

## Install

- From a release: download `wp-mem-<version>.zip` from the GitHub releases and install it like any plugin.
- From git: clone into `wp-content/plugins/wp-mem` and run `composer install --no-dev` there.

Activation creates two roles: `agent` for your agents and `capture_hook` for the transcript hooks that arrive in a later part. Give each agent its own WordPress user with the `agent` role, and each machine or session its own Application Password, named `<host>/<session>`; the name is stored with every memory.

## Using it from an agent

- **WP-CLI over SSH (preferred):** `ssh <site> -- wp memory remember --content='Decided: …' --kind=decision --user=<agent>`. Every agent verb needs `--user`. `--content=-` reads the Markdown from stdin. `wp memory get --id=<id> --user=<agent>` reads one memory.
- **MCP:** through the adapter's default server, the abilities are listed, described and executed like any other; the skill is a resource at `wp-mem://skill`.
- **REST:** `POST /wp-json/wp-abilities/v1/abilities/memory/remember/run` with an Application Password.

The agent skill, [`skills/wp-mem/SKILL.md`](skills/wp-mem/SKILL.md), explains the doors and the rules; the site serves it as `memory/skill`, and agents are offered it until they have read it.

## Rules the plugin enforces

- **Markdown, byte for byte.** KSES never touches a memory body or its revisions; block markup is refused; HTML is rendered separately, with raw HTML escaped.
- **Authority comes from people.** `user_said`, standing instructions and constraints need the person's verbatim words and a session; until a captured transcript confirms them, they are stored as `inferred` and flagged.
- **Nothing is deleted.** Memories are superseded or retired, never removed, and summaries belong to the machine: people comment, they do not edit them.
- **No secrets.** Text that looks like a key, token, password or private key is quarantined.

## Development

```
composer install
composer test
```

The tests are PHPUnit with Brain Monkey. The GitHub Actions workflow runs them and builds the plugin on every push and pull request. Green builds go to a build repository, by default this one's name plus `-build`, which holds the plugin at `wp-content/plugins/wp-mem`. A push to `main` publishes to its `main` branch, which a host such as Pressable tracks, and a manual run publishes any branch to its `staging` branch. Publishing needs the `WPMEM_BUILD_DEPLOY_KEY` secret, the private half of a deploy key with write access to the build repository. The `WPMEM_BUILD_REPO` variable names a different build repository.

## License

GPL-2.0-or-later.
