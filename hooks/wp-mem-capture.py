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

Usage:
  wp-mem-capture.py claude             Claude Code hook; the payload is on stdin
  wp-mem-capture.py codex <payload>    Codex notify; the payload is the last argument
  wp-mem-capture.py sync --harness <claude-code|codex> --session <id> --transcript <path>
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

VERSION = "0.2.0"
CHUNK_RAW_BYTES = 4 * 1024 * 1024
MAX_GZIP_BYTES = 8 * 1024 * 1024
MAX_LINE_RAW_BYTES = 32 * 1024 * 1024
TIMEOUT_SECONDS = 10
LOCK_STALE_SECONDS = 300
LOG_MAX_BYTES = 1024 * 1024
REVIEWER_MARKER = "The following is the Codex agent history whose request action you are assessing"
SESSION_PATTERN = re.compile(r"^[A-Za-z0-9][A-Za-z0-9._:-]{0,127}$")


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


def post(config, harness, session, first, last, data, cursor, oversize=None):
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
    request = urllib.request.Request(endpoint, data=body, method="POST", headers=headers)
    try:
        with urllib.request.urlopen(request, timeout=TIMEOUT_SECONDS) as response:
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


def sync_once(config, harness, session, transcript):
    cursor = load_cursor(harness, session)
    if cursor.get("skip"):
        return
    path = Path(transcript)
    if not path.is_file():
        return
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
        try:
            server_held = post(config, harness, session, first, last, data, cursor, oversize)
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


def sync(harness, session, transcript):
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
            sync_once(load_config(), harness, session, transcript)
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
        if cursor.get("last_error"):
            line += " error=%s" % cursor["last_error"]
        print(line)
    return 0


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
    commands.add_parser("status", help="print cursors")
    args = parser.parse_args(argv)
    try:
        if args.command == "claude":
            return claude(sys.stdin)
        if args.command == "codex":
            return codex(args.payload)
        if args.command == "sync":
            return sync(args.harness, args.session, args.transcript)
        return status()
    except Exception as error:  # A hook must never break the harness that runs it.
        log("%s: %s: %s" % (args.command, type(error).__name__, error))
        return 0


if __name__ == "__main__":
    sys.exit(main(sys.argv[1:]))
