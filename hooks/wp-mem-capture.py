#!/usr/bin/env python3
"""wp-mem capture hook: send each new transcript line to a wp-mem site.

Claude Code runs it from its Stop, PreCompact and SessionEnd hooks, Codex
from its notify program. It returns at once: the upload runs in a detached
process, one at a time per session, with a 10-second timeout per attempt.
Only lines added since the last line the site acknowledged are sent, gzipped,
in chunks of at most 4 MB; the site answers with the last line it holds and
the hook resends from there, so nothing is lost and nothing is sent twice.
A failed attempt is counted in the session's cursor file and reported to the
site with the next chunk that gets through (D12).

A session can be held: its cursor carries a `skip` reason and nothing is
uploaded until it is released. A cursor may also list `agent_lines`, lines
an agent wrote that look typed (a brief without the agent marker); they go to
the site with the chunk that carries them, and their text never grounds
anything there.

Backfill uploads older sessions through the same path: every Claude Code
transcript under ~/.claude/projects and every Codex session file with lines
since a date (14 days ago by default), plus the copies in any --extra folder
whose original is gone. It skips held sessions, Codex's reviewer sessions
(F2) and agents' throwaway runs in temporary folders. The site holds the
captures a backfill creates until the owner releases them, so nothing is
dreamed before its cost is known. Run it with --dry-run first: it lists each
session, its size and what would be sent.

Usage:
  wp-mem-capture.py claude             Claude Code hook; the payload is on stdin
  wp-mem-capture.py codex <payload>    Codex notify; the payload is the last argument
  wp-mem-capture.py sync --harness <claude-code|codex> --session <id> --transcript <path>
  wp-mem-capture.py backfill [--since YYYY-MM-DD | --days N] [--extra <folder>] [--dry-run]
  wp-mem-capture.py hold --harness <h> --session <id> --reason <text>
  wp-mem-capture.py release --harness <h> --session <id> [--agent-lines 5,7]
  wp-mem-capture.py status             cursors, held lines and failures

Configuration, from $WPMEM_HOOK_CONFIG or ~/.config/wp-mem/hook.json (mode 0600):
  {
    "site": "https://memory.example.com",
    "user": "hook-sol",
    "password_command": "security find-generic-password -s wp-mem-hook -w",
    "codex_chain": ["/path/to/the/previous/notify/program", "its-argument"]
  }
"password" may stand in for "password_command". The user is the machine's
capture_hook user (D17), never an agent. "codex_chain" runs the notify program
Codex had before, with the same payload, so it keeps working (finding F1).
Cursors, locks and the log live in $WPMEM_HOOK_STATE or ~/.local/state/wp-mem,
which must not be a synced folder: each machine keeps its own cursors.

Needs Python 3.9 or later and nothing outside the standard library.
"""

import argparse
import base64
import datetime
import gzip
import hashlib
import json
import os
import re
import shlex
import subprocess
import sys
import time
import urllib.error
import urllib.request
from pathlib import Path

VERSION = "0.3.0"
CHUNK_RAW_BYTES = 4 * 1024 * 1024
MAX_GZIP_BYTES = 8 * 1024 * 1024
MAX_LINE_RAW_BYTES = 32 * 1024 * 1024
TIMEOUT_SECONDS = 10
BACKFILL_TIMEOUT_SECONDS = 60
BACKFILL_DAYS = 14
LOCK_STALE_SECONDS = 300
LOG_MAX_BYTES = 1024 * 1024
REVIEWER_MARKER = "The following is the Codex agent history whose request action you are assessing"
SESSION_PATTERN = re.compile(r"^[A-Za-z0-9][A-Za-z0-9._:-]{0,127}$")
UUID = r"[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}"
CLAUDE_SESSION_FILE = re.compile(r"^(%s)\.jsonl$" % UUID)
CODEX_ROLLOUT = re.compile(r"^rollout-.+-(%s)\.jsonl$" % UUID)
# Text a harness or a program put in a user turn: what the site's input rule never reads as typed.
NOT_TYPED_PREFIXES = ("<", "[Request interrupted", "Caveat: ", "This session is being continued", "# AGENTS.md", "Base directory for this skill", REVIEWER_MARKER)
AGENT_MARKER = re.compile(r"^\[agents?(?![a-z])[^\]\n]*\]", re.IGNORECASE)
TYPED_SOURCES = ("typed", "suggestion_accepted", "queued")
# Claude Code project folders of temporary directories: agents' throwaway runs, never a person's session.
TEMPORARY_PROJECTS = ("-private-tmp-", "-tmp-", "-private-var-folders-", "-var-folders-")


class UploadFailed(Exception):
    """The site did not answer with a line it holds."""


def state_dir():
    path = Path(os.environ.get("WPMEM_HOOK_STATE", "~/.local/state/wp-mem")).expanduser()
    path.mkdir(parents=True, exist_ok=True, mode=0o700)
    return path


def log(message):
    try:
        path = state_dir() / "hook.log"
        if path.exists() and path.stat().st_size > LOG_MAX_BYTES:
            path.replace(path.with_suffix(".log.1"))
        stamp = datetime.datetime.now(datetime.timezone.utc).strftime("%Y-%m-%dT%H:%M:%SZ")
        with path.open("a", encoding="utf-8") as handle:
            handle.write("%s %s\n" % (stamp, message))
    except OSError:
        pass


def now_iso():
    return datetime.datetime.now(datetime.timezone.utc).strftime("%Y-%m-%dT%H:%M:%SZ")


def config_path():
    return Path(os.environ.get("WPMEM_HOOK_CONFIG", "~/.config/wp-mem/hook.json")).expanduser()


def read_config():
    """The configuration as written, unchecked: Codex's chain must run even before the site is set up."""
    config = {}
    path = config_path()
    if path.is_file():
        try:
            with path.open(encoding="utf-8") as handle:
                config = json.load(handle)
        except (OSError, ValueError) as error:
            log("unreadable configuration %s: %s" % (path, error))
    for key, variable in (("site", "WPMEM_SITE"), ("user", "WPMEM_USER"), ("password", "WPMEM_PASSWORD")):
        if os.environ.get(variable):
            config[key] = os.environ[variable]
    return config


def load_config():
    config = read_config()
    if not config.get("site") or not config.get("user"):
        raise UploadFailed("no site or user configured in %s" % config_path())
    return config


def password(config):
    if config.get("password"):
        return config["password"]
    command = config.get("password_command")
    if not command:
        raise UploadFailed("no password or password_command configured")
    argv = command if isinstance(command, list) else shlex.split(command)
    result = subprocess.run(argv, capture_output=True, text=True, timeout=TIMEOUT_SECONDS, check=False)
    if result.returncode != 0 or not result.stdout.strip():
        raise UploadFailed("password_command failed with exit code %d" % result.returncode)
    return result.stdout.strip()


def session_key(harness, session):
    return "%s-%s" % (harness, session)


def cursor_path(harness, session):
    directory = state_dir() / "cursors" / harness
    directory.mkdir(parents=True, exist_ok=True)
    return directory / ("%s.json" % session)


def load_cursor(harness, session):
    path = cursor_path(harness, session)
    cursor = {"held_through": 0, "offset": 0, "failed_attempts": 0, "first_failure": None}
    if path.is_file():
        try:
            with path.open(encoding="utf-8") as handle:
                cursor.update(json.load(handle))
        except (OSError, ValueError):
            log("unreadable cursor %s, starting over: the site will say what it holds" % path)
    return cursor


def save_cursor(harness, session, cursor):
    cursor["updated"] = now_iso()
    path = cursor_path(harness, session)
    temporary = path.with_suffix(".json.tmp")
    with temporary.open("w", encoding="utf-8") as handle:
        json.dump(cursor, handle, indent=1, sort_keys=True)
    temporary.replace(path)


def lock_paths(harness, session):
    directory = state_dir() / "locks"
    directory.mkdir(parents=True, exist_ok=True)
    key = session_key(harness, session)
    return directory / ("%s.lock" % key), directory / ("%s.dirty" % key)


def acquire(lock):
    try:
        lock.mkdir()
        return True
    except FileExistsError:
        try:
            if time.time() - lock.stat().st_mtime > LOCK_STALE_SECONDS:
                lock.rmdir()
                lock.mkdir()
                return True
        except OSError:
            pass
        return False


def release(lock):
    try:
        lock.rmdir()
    except OSError:
        pass


def offset_of_line(path, line):
    """Byte offset just after `line` complete lines, or None when the file has fewer."""
    if line <= 0:
        return 0
    seen = 0
    offset = 0
    with path.open("rb") as handle:
        for raw in handle:
            if not raw.endswith(b"\n"):
                return None
            seen += 1
            offset += len(raw)
            if seen == line:
                return offset
    return None


def read_chunk(path, offset, budget):
    """Complete lines from `offset`, up to `budget` bytes but at least one line."""
    lines = []
    size = 0
    with path.open("rb") as handle:
        handle.seek(offset)
        while True:
            raw = handle.readline()
            if not raw or not raw.endswith(b"\n"):
                break
            if lines and size + len(raw) > budget:
                break
            lines.append(raw)
            size += len(raw)
            if size >= budget:
                break
    return lines


def post(config, harness, session, first, last, data, cursor, oversize=None, agent_lines=(), backfill=False, timeout=TIMEOUT_SECONDS):
    """Sends one chunk; returns the line the site holds, or raises UploadFailed."""
    endpoint = config.get("endpoint") or config["site"].rstrip("/") + "/wp-json/memory/v1/capture"
    credentials = base64.b64encode(("%s:%s" % (config["user"], password(config))).encode()).decode()
    headers = {
        "Authorization": "Basic " + credentials,
        "Content-Type": "application/gzip",
        "User-Agent": "wp-mem-capture/" + VERSION,
        "X-WpMem-Harness": harness,
        "X-WpMem-Session": session,
        "X-WpMem-First-Line": str(first),
        "X-WpMem-Last-Line": str(last),
        "X-WpMem-Sha256": hashlib.sha256(data).hexdigest(),
    }
    body = b""
    if oversize is None:
        body = gzip.compress(data, 6)
    else:
        headers["X-WpMem-Oversize"] = str(oversize)
    if cursor.get("failed_attempts"):
        headers["X-WpMem-Failed-Attempts"] = str(cursor["failed_attempts"])
        headers["X-WpMem-First-Failure"] = cursor.get("first_failure") or ""
    if agent_lines:
        headers["X-WpMem-Agent-Lines"] = ",".join(str(line) for line in agent_lines)
    if backfill:
        # The site holds a capture a backfill creates and dreams none of its days before this one.
        headers["X-WpMem-Backfill"] = backfill if isinstance(backfill, str) else "1"
    request = urllib.request.Request(endpoint, data=body, method="POST", headers=headers)
    try:
        with urllib.request.urlopen(request, timeout=timeout) as response:
            status, payload = response.status, response.read()
    except urllib.error.HTTPError as error:
        status, payload = error.code, error.read()
    except (urllib.error.URLError, OSError) as error:
        raise UploadFailed("network: %s" % error)
    if status not in (200, 409):
        raise UploadFailed("HTTP %d: %s" % (status, payload[:200].decode("utf-8", "replace")))
    try:
        held = int(json.loads(payload.decode("utf-8"))["held_through"])
    except (ValueError, KeyError, TypeError):
        raise UploadFailed("HTTP %d without held_through" % status)
    return held


def fail(harness, session, cursor, reason):
    cursor["failed_attempts"] = int(cursor.get("failed_attempts") or 0) + 1
    cursor["first_failure"] = cursor.get("first_failure") or now_iso()
    cursor["last_error"] = reason
    save_cursor(harness, session, cursor)
    log("%s %s: %s" % (harness, session, reason))


def declared_lines(cursor):
    lines = set()
    for value in cursor.get("agent_lines") or []:
        try:
            lines.add(int(value))
        except (TypeError, ValueError):
            pass
    return sorted(line for line in lines if line > 0)


def sync_once(config, harness, session, transcript, backfill=False):
    cursor = load_cursor(harness, session)
    if cursor.get("skip"):
        return
    path = Path(transcript)
    if not path.is_file():
        return
    declared = declared_lines(cursor)
    timeout = BACKFILL_TIMEOUT_SECONDS if backfill else TIMEOUT_SECONDS
    cursor["transcript"] = str(path)
    held = int(cursor.get("held_through") or 0)
    offset = cursor.get("offset")
    if not isinstance(offset, int) or offset > path.stat().st_size:
        offset = offset_of_line(path, held)
        if offset is None:
            held, offset = 0, 0
    stalls = 0
    while True:
        lines = read_chunk(path, offset, CHUNK_RAW_BYTES)
        if not lines:
            break
        data = b"".join(lines)
        first, last = held + 1, held + len(lines)
        oversize = None
        if len(lines) == 1 and (len(data) > MAX_LINE_RAW_BYTES or len(gzip.compress(data, 6)) > MAX_GZIP_BYTES):
            oversize = len(data)
        agent_lines = [line for line in declared if first <= line <= last]
        try:
            server_held = post(config, harness, session, first, last, data, cursor, oversize, agent_lines, backfill, timeout)
        except UploadFailed as error:
            fail(harness, session, cursor, str(error))
            return
        # The site recorded the failure report; the next chunk starts clean.
        cursor["failed_attempts"], cursor["first_failure"] = 0, None
        cursor.pop("last_error", None)
        if server_held == last:
            held, offset = last, offset + len(data)
        elif server_held == held:
            stalls += 1
            if stalls >= 2:
                fail(harness, session, cursor, "the site holds line %d and accepts nothing after it" % held)
                return
        else:
            held = server_held
            offset = offset_of_line(path, held)
            if offset is None:
                # The site holds more lines than this file has: rewritten or truncated.
                fail(harness, session, cursor, "the site holds line %d, the file has fewer lines" % held)
                cursor["held_through"] = held
                cursor["offset"] = None
                save_cursor(harness, session, cursor)
                return
        cursor["held_through"], cursor["offset"] = held, offset
        save_cursor(harness, session, cursor)


def sync(harness, session, transcript, backfill=False):
    """Uploads until caught up; a fire that finds the lock busy leaves a dirty mark for the holder."""
    if not SESSION_PATTERN.match(session):
        log("refusing session id %r" % session)
        return 1
    lock, dirty = lock_paths(harness, session)
    dirty.touch()
    for _ in range(5):
        if not acquire(lock):
            return 0
        try:
            try:
                dirty.unlink()
            except FileNotFoundError:
                pass
            sync_once(load_config(), harness, session, transcript, backfill)
        except UploadFailed as error:
            log("%s %s: %s" % (harness, session, error))
        finally:
            release(lock)
        if not dirty.exists():
            break
    return 0


def spawn_sync(harness, session, transcript):
    if os.environ.get("WPMEM_HOOK_FOREGROUND"):
        return sync(harness, session, transcript)
    subprocess.Popen(
        [sys.executable, os.path.abspath(__file__), "sync", "--harness", harness, "--session", session, "--transcript", transcript],
        stdin=subprocess.DEVNULL,
        stdout=subprocess.DEVNULL,
        stderr=subprocess.DEVNULL,
        start_new_session=True,
        close_fds=True,
    )
    return 0


def claude(stdin):
    payload = json.loads(stdin.read() or "{}")
    session = str(payload.get("session_id") or "")
    transcript = str(payload.get("transcript_path") or "")
    if session and transcript:
        return spawn_sync("claude-code", session, transcript)
    return 0


def codex_rollout(thread, sessions):
    matches = sorted(Path(sessions).expanduser().glob("*/*/*/rollout-*-%s.jsonl" % thread))
    return matches[-1] if matches else None


def is_reviewer(path):
    """Codex's auto-approval reviewer sessions are not human sessions (F2)."""
    with path.open(encoding="utf-8", errors="replace") as handle:
        for count, line in enumerate(handle):
            if count > 200:
                break
            try:
                entry = json.loads(line)
            except ValueError:
                continue
            payload = entry.get("payload") or {}
            if entry.get("type") == "response_item" and payload.get("type") == "message" and payload.get("role") == "user":
                for item in payload.get("content") or []:
                    if str(item.get("text", "")).lstrip().startswith(REVIEWER_MARKER):
                        return True
    return False


def codex(argument):
    config = read_config()
    chain = config.get("codex_chain")
    if chain:
        subprocess.Popen(
            list(chain) + [argument],
            stdin=subprocess.DEVNULL,
            stdout=subprocess.DEVNULL,
            stderr=subprocess.DEVNULL,
            start_new_session=True,
            close_fds=True,
        )
    payload = json.loads(argument)
    if payload.get("type") not in (None, "agent-turn-complete"):
        return 0
    thread = str(payload.get("thread-id") or "")
    if not thread or not SESSION_PATTERN.match(thread):
        return 0
    cursor = load_cursor("codex", thread)
    if cursor.get("skip"):
        return 0
    path = Path(cursor["transcript"]) if cursor.get("transcript") else None
    if path is None or not path.is_file():
        path = codex_rollout(thread, config.get("codex_sessions", "~/.codex/sessions"))
    if path is None:
        log("codex %s: no rollout file found" % thread)
        return 0
    if not cursor.get("checked"):
        cursor["checked"] = True
        if is_reviewer(path):
            cursor["skip"] = "reviewer"
        cursor["transcript"] = str(path)
        save_cursor("codex", thread, cursor)
        if cursor.get("skip"):
            return 0
    return spawn_sync("codex", thread, str(path))


def status():
    root = state_dir() / "cursors"
    for path in sorted(root.glob("*/*.json")):
        with path.open(encoding="utf-8") as handle:
            cursor = json.load(handle)
        line = "%s %s held=%s failed=%s" % (path.parent.name, path.stem, cursor.get("held_through"), cursor.get("failed_attempts"))
        if cursor.get("skip"):
            line += " skip=%s" % cursor["skip"]
        if cursor.get("agent_lines"):
            line += " agent_lines=%s" % ",".join(str(number) for number in declared_lines(cursor))
        if cursor.get("last_error"):
            line += " error=%s" % cursor["last_error"]
        print(line)
    return 0


def hold_session(harness, session, reason):
    """Stops uploads of a session until it is released."""
    if not SESSION_PATTERN.match(session):
        print("not a session id: %r" % session)
        return 1
    cursor = load_cursor(harness, session)
    cursor["skip"] = reason
    save_cursor(harness, session, cursor)
    print("%s %s held: %s" % (harness, session, reason))
    return 0


def release_session(harness, session, agent_lines):
    """Lets a held session upload again, optionally declaring lines an agent wrote first."""
    if not SESSION_PATTERN.match(session):
        print("not a session id: %r" % session)
        return 1
    cursor = load_cursor(harness, session)
    cursor.pop("skip", None)
    if agent_lines:
        cursor["agent_lines"] = sorted(set(declared_lines(cursor)) | set(agent_lines))
    save_cursor(harness, session, cursor)
    print("%s %s released, held=%s agent_lines=%s" % (harness, session, cursor.get("held_through"), ",".join(str(n) for n in declared_lines(cursor)) or "none"))
    return 0


def local_day(stamp):
    """The local date of an ISO 8601 timestamp, or None."""
    if not isinstance(stamp, str) or len(stamp) < 19:
        return None
    try:
        moment = datetime.datetime.fromisoformat(stamp.replace("Z", "+00:00"))
    except ValueError:
        return None
    if moment.tzinfo is None:
        moment = moment.replace(tzinfo=datetime.timezone.utc)
    return moment.astimezone().date().isoformat()


def describe(path, held):
    """Lines, bytes and per-day bytes of a transcript, and of the part after line `held`."""
    info = {"lines": 0, "bytes": 0, "first_day": None, "last_day": None, "send_lines": 0, "send_bytes": 0, "send_days": {}}
    day = None
    with path.open("rb") as handle:
        for raw in handle:
            if not raw.endswith(b"\n"):
                break
            info["lines"] += 1
            info["bytes"] += len(raw)
            try:
                entry = json.loads(raw)
            except ValueError:
                entry = None
            stamp = local_day(entry.get("timestamp")) if isinstance(entry, dict) else None
            if stamp:
                day = stamp
                info["first_day"] = info["first_day"] or stamp
                info["last_day"] = stamp
            if info["lines"] > held:
                info["send_lines"] += 1
                info["send_bytes"] += len(raw)
                key = day or "undated"
                info["send_days"][key] = info["send_days"].get(key, 0) + len(raw)
    return info


def has_person(path, harness):
    """Whether a person took part in the session, by roughly the site's input rule: a message
    they sent, or an answer they gave to an agent's question. False for an automated run."""
    with path.open(encoding="utf-8", errors="replace") as handle:
        for line in handle:
            try:
                entry = json.loads(line)
            except ValueError:
                continue
            if not isinstance(entry, dict):
                continue
            payload = entry.get("payload") if isinstance(entry.get("payload"), dict) else {}
            if harness == "codex":
                if entry.get("type") == "session_meta" and (payload.get("source") == "exec" or isinstance(payload.get("source"), dict)):
                    return False
                if entry.get("type") == "response_item" and payload.get("type") == "message" and payload.get("role") == "user":
                    for item in payload.get("content") or []:
                        text = str(item.get("text", "") if isinstance(item, dict) else "").lstrip()
                        if text and not text.startswith(NOT_TYPED_PREFIXES) and not AGENT_MARKER.match(text):
                            return True
                continue
            if entry.get("type") != "user" or entry.get("isMeta") or entry.get("isCompactSummary") or entry.get("isSidechain"):
                continue
            origin = entry.get("origin") if isinstance(entry.get("origin"), dict) else {}
            if entry.get("promptSource") == "system" or origin.get("kind") not in (None, "human") or entry.get("entrypoint") == "sdk-cli":
                continue
            answer = entry.get("toolUseResult")
            if entry.get("promptSource") in TYPED_SOURCES or (isinstance(answer, dict) and "answers" in answer):
                return True
            content = (entry.get("message") or {}).get("content")
            texts = [content] if isinstance(content, str) else [block.get("text", "") for block in content or [] if isinstance(block, dict) and block.get("type") == "text"]
            for text in texts:
                text = str(text).lstrip()
                if entry.get("promptSource") == "sdk" and text and not text.startswith(NOT_TYPED_PREFIXES) and not AGENT_MARKER.match(text):
                    return True
    return False


def backfill_candidates(since, claude_projects, codex_sessions, extras):
    """Every session with lines on or after `since` (a timestamp), once: its live file, else its copy in an extra folder.
    Syncthing's conflict copies of a transcript are listed, never sent: their lines are the session's own."""
    found = {}
    projects = Path(claude_projects).expanduser()
    sessions = Path(codex_sessions).expanduser()
    for path in sorted(projects.glob("*/*.jsonl")):
        if path.stat().st_mtime < since:
            continue
        match = CLAUDE_SESSION_FILE.match(path.name)
        if match:
            found[("claude-code", match.group(1))] = {"path": path, "project": path.parent.name}
        elif ".sync-conflict-" in path.name:
            found[("claude-code", path.stem)] = {"path": path, "project": path.parent.name, "conflict": True}
    for path in sorted(sessions.glob("*/*/*/rollout-*.jsonl")):
        match = CODEX_ROLLOUT.match(path.name)
        if match and path.stat().st_mtime >= since:
            found[("codex", match.group(1))] = {"path": path, "project": ""}
    for extra in extras:
        base = Path(extra).expanduser()
        for path in sorted((base / "claude-code").glob("*__*.jsonl")):
            project, _, session = path.stem.rpartition("__")
            live = projects / project / (session + ".jsonl")
            if SESSION_PATTERN.match(session) and ("claude-code", session) not in found:
                found[("claude-code", session)] = {"path": live if live.is_file() else path, "project": project, "copy": not live.is_file()}
        for path in sorted((base / "codex").glob("rollout-*.jsonl")):
            match = CODEX_ROLLOUT.match(path.name)
            if match and ("codex", match.group(1)) not in found:
                live = sorted(sessions.glob("*/*/*/" + path.name))
                found[("codex", match.group(1))] = {"path": live[-1] if live else path, "project": "", "copy": not live}
    return found


def plan_backfill(since, claude_projects, codex_sessions, extras, record, automated=False):
    """What a backfill would do with each session; with `record`, Codex reviewer sessions are held for good.
    A session whose last line is older than `since` is left out, whatever its file's modification time."""
    plan = []
    since_day = datetime.date.fromtimestamp(since).isoformat()
    for (harness, session), found in sorted(backfill_candidates(since, claude_projects, codex_sessions, extras).items()):
        path = found["path"]
        cursor = {} if found.get("conflict") else load_cursor(harness, session)
        entry = {"harness": harness, "session": session, "path": str(path), "project": found["project"], "copy": bool(found.get("copy"))}
        held = int(cursor.get("held_through") or 0)
        entry.update(describe(path, held))
        entry["held"] = held
        if entry["last_day"] and entry["last_day"] < since_day and "copy" not in found:
            continue  # Touched since, but every line is older: extra folders are kept whatever their age.
        if found.get("conflict"):
            entry["action"] = "skip: Syncthing conflict copy of another session"
        elif cursor.get("skip"):
            entry["action"] = "skip: held (%s)" % cursor["skip"]
        elif harness == "claude-code" and found["project"].startswith(TEMPORARY_PROJECTS):
            entry["action"] = "skip: temporary folder, an agent's throwaway run"
        elif harness == "codex" and is_reviewer(path):
            entry["action"] = "skip: Codex reviewer session (F2)"
            if record:
                cursor.update({"checked": True, "skip": "reviewer", "transcript": str(path)})
                save_cursor(harness, session, cursor)
        elif not automated and "copy" not in found and entry["send_lines"] and not has_person(path, harness):
            entry["action"] = "skip: nobody typed or answered, an automated run (--automated sends it)"
        else:
            entry["action"] = "send" if entry["send_lines"] else "up to date"
        plan.append(entry)
    plan.sort(key=lambda item: (item["first_day"] or "9999", item["session"]))
    return plan


def print_plan(plan):
    megabyte = 1024.0 * 1024.0
    print("%-11s %-13s %-36s %-23s %7s %7s %7s %8s  %s" % ("harness", "session", "project", "days", "lines", "MB", "held", "send MB", "action"))
    days = {}
    for entry in plan:
        span = "%s..%s" % (entry["first_day"] or "?", entry["last_day"] or "?")
        project = (entry["project"] or "-")[:36] + (" (copy)" if entry["copy"] else "")
        print("%-11s %-13s %-36s %-23s %7d %7.1f %7d %8.1f  %s" % (entry["harness"], entry["session"][:13], project, span, entry["lines"], entry["bytes"] / megabyte, entry["held"], entry["send_bytes"] / megabyte, entry["action"]))
        if entry["action"] == "send":
            for day, size in entry["send_days"].items():
                days[day] = days.get(day, 0) + size
    sending = [entry for entry in plan if entry["action"] == "send"]
    print()
    print("%d sessions, %d to send, %.1f MB of transcript to send" % (len(plan), len(sending), sum(entry["send_bytes"] for entry in sending) / megabyte))
    for day in sorted(days):
        print("  %s  %7.1f MB" % (day, days[day] / megabyte))


def backfill(since_day, days, extras, dry_run, claude_projects, codex_sessions, automated=False):
    if since_day:
        start = datetime.datetime.strptime(since_day, "%Y-%m-%d")
    else:
        start = datetime.datetime.combine(datetime.date.today() - datetime.timedelta(days=days), datetime.time())
    since = time.mktime(start.timetuple())
    plan = plan_backfill(since, claude_projects, codex_sessions, extras, record=not dry_run, automated=automated)
    print("Backfill since %s%s" % (start.date().isoformat(), ", dry run: nothing is sent" if dry_run else ""))
    print_plan(plan)
    if dry_run:
        return 0
    load_config()
    failures = 0
    for entry in plan:
        if entry["action"] != "send":
            continue
        sync(entry["harness"], entry["session"], entry["path"], backfill=start.date().isoformat())
        cursor = load_cursor(entry["harness"], entry["session"])
        done = int(cursor.get("held_through") or 0) >= entry["lines"]
        failures += 0 if done else 1
        print("%s %s: held %s of %d lines%s" % (entry["harness"], entry["session"][:13], cursor.get("held_through"), entry["lines"], "" if done else ", " + str(cursor.get("last_error") or "incomplete")))
    print("Backfill finished: %d sessions incomplete" % failures)
    return 1 if failures else 0


def main(argv):
    parser = argparse.ArgumentParser(prog="wp-mem-capture", description="Send new transcript lines to wp-mem.")
    commands = parser.add_subparsers(dest="command", required=True)
    commands.add_parser("claude", help="Claude Code hook: payload on stdin")
    codex_parser = commands.add_parser("codex", help="Codex notify: payload as the last argument")
    codex_parser.add_argument("payload")
    sync_parser = commands.add_parser("sync", help="upload a transcript now")
    sync_parser.add_argument("--harness", required=True, choices=("claude-code", "codex"))
    sync_parser.add_argument("--session", required=True)
    sync_parser.add_argument("--transcript", required=True)
    backfill_parser = commands.add_parser("backfill", help="upload older sessions; run with --dry-run first")
    window = backfill_parser.add_mutually_exclusive_group()
    window.add_argument("--since", help="first day, YYYY-MM-DD")
    window.add_argument("--days", type=int, default=BACKFILL_DAYS, help="days back from today (default 14)")
    backfill_parser.add_argument("--extra", action="append", default=[], help="a folder of copies, with claude-code/<project>__<session>.jsonl and codex/rollout-*.jsonl")
    backfill_parser.add_argument("--dry-run", action="store_true", help="list sessions and sizes, send nothing")
    backfill_parser.add_argument("--automated", action="store_true", help="also send runs nobody typed in, such as scheduled claude -p jobs")
    backfill_parser.add_argument("--claude-projects", default="~/.claude/projects")
    backfill_parser.add_argument("--codex-sessions", default="~/.codex/sessions")
    for name, text in (("hold", "stop uploading a session until it is released"), ("release", "let a held session upload again")):
        command = commands.add_parser(name, help=text)
        command.add_argument("--harness", required=True, choices=("claude-code", "codex"))
        command.add_argument("--session", required=True)
        if name == "hold":
            command.add_argument("--reason", required=True)
        else:
            command.add_argument("--agent-lines", default="", help="comma-separated lines an agent wrote that look typed")
    commands.add_parser("status", help="print cursors")
    args = parser.parse_args(argv)
    if args.command == "backfill":
        try:
            return backfill(args.since, args.days, args.extra, args.dry_run, args.claude_projects, args.codex_sessions, args.automated)
        except UploadFailed as error:
            print("backfill: %s" % error)
            return 1
    if args.command == "hold":
        return hold_session(args.harness, args.session, args.reason)
    if args.command == "release":
        return release_session(args.harness, args.session, [int(value) for value in args.agent_lines.split(",") if value.strip().isdigit()])
    if args.command == "status":
        return status()
    try:
        if args.command == "claude":
            return claude(sys.stdin)
        if args.command == "codex":
            return codex(args.payload)
        return sync(args.harness, args.session, args.transcript)
    except Exception as error:  # A hook must never break the harness that runs it.
        log("%s: %s: %s" % (args.command, type(error).__name__, error))
        return 0


if __name__ == "__main__":
    sys.exit(main(sys.argv[1:]))
