"""Tests for the capture hook against a stub site that speaks the upload protocol.

Run: python3 -m unittest discover -s hooks/tests -v
"""

import gzip
import hashlib
import http.server
import importlib.util
import io
import json
import os
import shutil
import sys
import tempfile
import threading
import time
import unittest
from pathlib import Path

HOOK = Path(__file__).resolve().parents[1] / "wp-mem-capture.py"
SESSION = "0f5c2a9e-7b1d-4c3e-9a8f-1d2e3f4a5b6c"


def load_hook():
    spec = importlib.util.spec_from_file_location("wp_mem_capture", str(HOOK))
    module = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(module)
    return module


class Site:
    """The site's side of the protocol, in memory."""

    def __init__(self):
        self.held = {}
        self.requests = []
        self.fail_next = 0
        self.force_held = None
        self.lock = threading.Lock()


class Handler(http.server.BaseHTTPRequestHandler):
    def log_message(self, *args):
        pass

    def do_POST(self):
        site = self.server.site
        body = self.rfile.read(int(self.headers.get("Content-Length") or 0))
        headers = {key.lower(): value for key, value in self.headers.items()}
        key = (headers.get("x-wpmem-harness"), headers.get("x-wpmem-session"))
        first, last = int(headers["x-wpmem-first-line"]), int(headers["x-wpmem-last-line"])
        with site.lock:
            site.requests.append((headers, body))
            if site.fail_next:
                site.fail_next -= 1
                return self.reply(500, {"code": "unavailable"})
            held = site.held.get(key, 0)
            if site.force_held is not None:
                held, site.force_held = site.force_held, None
                site.held[key] = held
                return self.reply(409, {"status": "gap", "held_through": held})
            if first != held + 1:
                return self.reply(409, {"status": "gap" if first > held + 1 else "overlap", "held_through": held})
            if "x-wpmem-oversize" not in headers:
                text = gzip.decompress(body)
                assert hashlib.sha256(text).hexdigest() == headers["x-wpmem-sha256"]
                assert text.count(b"\n") == last - first + 1
            site.held[key] = last
            return self.reply(200, {"status": "stored", "held_through": last})

    def reply(self, code, payload):
        data = json.dumps(payload).encode()
        self.send_response(code)
        self.send_header("Content-Type", "application/json")
        self.send_header("Content-Length", str(len(data)))
        self.end_headers()
        self.wfile.write(data)


class CaptureHookTest(unittest.TestCase):

    def setUp(self):
        self.tmp = Path(tempfile.mkdtemp(prefix="wpmem-hook-"))
        self.server = http.server.ThreadingHTTPServer(("127.0.0.1", 0), Handler)
        self.server.site = Site()
        self.site = self.server.site
        threading.Thread(target=self.server.serve_forever, daemon=True).start()
        self.config = {
            "site": "http://127.0.0.1:%d" % self.server.server_address[1],
            "user": "hook-test",
            "password": "abcd EFGH 1234 ijkl MNOP 5678",
            "codex_sessions": str(self.tmp / "codex"),
        }
        self.write_config()
        self.environ = dict(os.environ)
        os.environ.update(
            {
                "WPMEM_HOOK_STATE": str(self.tmp / "state"),
                "WPMEM_HOOK_CONFIG": str(self.tmp / "hook.json"),
                "WPMEM_HOOK_FOREGROUND": "1",
            }
        )
        self.hook = load_hook()
        self.transcript = self.tmp / "session.jsonl"

    def tearDown(self):
        self.server.shutdown()
        self.server.server_close()
        os.environ.clear()
        os.environ.update(self.environ)
        shutil.rmtree(str(self.tmp), ignore_errors=True)

    def write_config(self):
        (self.tmp / "hook.json").write_text(json.dumps(self.config))

    def append(self, count, start=1, pad=20):
        with self.transcript.open("a") as handle:
            for number in range(start, start + count):
                handle.write(json.dumps({"n": number, "pad": "x" * pad}) + "\n")

    def ranges(self):
        return ["%s-%s" % (headers["x-wpmem-first-line"], headers["x-wpmem-last-line"]) for headers, _ in self.site.requests]

    def cursor(self, harness="claude-code", session=SESSION):
        return json.loads((self.tmp / "state" / "cursors" / harness / ("%s.json" % session)).read_text())

    def sync(self):
        return self.hook.sync("claude-code", SESSION, str(self.transcript))

    def test_the_first_fire_sends_every_line_in_contiguous_chunks(self):
        self.append(10)
        self.hook.CHUNK_RAW_BYTES = 3 * len(self.transcript.read_bytes().splitlines(True)[0])

        self.sync()

        self.assertEqual(["1-3", "4-6", "7-9", "10-10"], self.ranges())
        self.assertEqual(10, self.cursor()["held_through"])
        self.assertEqual(10, self.site.held[("claude-code", SESSION)])
        headers = self.site.requests[0][0]
        self.assertEqual("application/gzip", headers["content-type"])
        self.assertTrue(headers["authorization"].startswith("Basic "))

    def test_the_next_fire_sends_only_the_new_lines(self):
        self.append(4)
        self.sync()
        self.append(2, start=5)

        self.sync()

        self.assertEqual(["1-4", "5-6"], self.ranges())
        self.assertEqual(6, self.cursor()["held_through"])

    def test_a_line_still_being_written_waits_for_its_newline(self):
        self.append(2)
        with self.transcript.open("a") as handle:
            handle.write('{"n": 3, "partial": tr')

        self.sync()

        self.assertEqual(["1-2"], self.ranges())

    def test_failures_are_counted_and_reported_with_the_next_chunk_that_gets_through(self):
        self.append(3)
        self.site.fail_next = 2

        self.sync()
        self.sync()
        failed = self.cursor()
        self.sync()

        self.assertEqual(2, failed["failed_attempts"])
        self.assertTrue(failed["first_failure"])
        self.assertIn("HTTP 500", failed["last_error"])
        report = self.site.requests[-1][0]
        self.assertEqual("2", report["x-wpmem-failed-attempts"])
        self.assertEqual(failed["first_failure"], report["x-wpmem-first-failure"])
        self.assertEqual(0, self.cursor()["failed_attempts"])
        self.assertEqual(3, self.cursor()["held_through"])

    def test_the_hook_resends_from_the_line_the_site_holds(self):
        self.append(10)
        self.sync()
        self.site.force_held = 4
        self.append(1, start=11)

        self.sync()

        self.assertEqual(["1-10", "11-11", "5-11"], self.ranges())
        self.assertEqual(11, self.site.held[("claude-code", SESSION)])

    def test_a_line_too_large_to_send_is_declared_and_skipped(self):
        self.append(1)
        self.append(1, start=2, pad=400)
        self.append(1, start=3)
        self.hook.MAX_LINE_RAW_BYTES = 200
        self.hook.CHUNK_RAW_BYTES = 100

        self.sync()

        self.assertEqual(["1-1", "2-2", "3-3"], self.ranges())
        headers, body = self.site.requests[1]
        self.assertEqual(b"", body)
        self.assertGreater(int(headers["x-wpmem-oversize"]), 400)
        self.assertEqual(3, self.cursor()["held_through"])

    def test_a_busy_lock_leaves_a_dirty_mark_for_its_holder(self):
        self.append(2)
        lock, dirty = self.hook.lock_paths("claude-code", SESSION)
        lock.mkdir()

        self.sync()

        self.assertEqual([], self.site.requests)
        self.assertTrue(dirty.exists())

    def test_a_stale_lock_is_broken(self):
        self.append(2)
        lock, _ = self.hook.lock_paths("claude-code", SESSION)
        lock.mkdir()
        old = time.time() - self.hook.LOCK_STALE_SECONDS - 10
        os.utime(str(lock), (old, old))

        self.sync()

        self.assertEqual(["1-2"], self.ranges())

    def test_claude_mode_reads_the_hook_payload_from_stdin(self):
        self.append(2)
        payload = {"session_id": SESSION, "transcript_path": str(self.transcript), "hook_event_name": "Stop", "last_assistant_message": '"session_id":"wrong"'}
        stdin, sys.stdin = sys.stdin, io.StringIO(json.dumps(payload))
        try:
            self.assertEqual(0, self.hook.main(["claude"]))
        finally:
            sys.stdin = stdin

        self.assertEqual(["1-2"], self.ranges())
        self.assertEqual(SESSION, self.site.requests[0][0]["x-wpmem-session"])

    def test_a_session_id_that_is_not_an_id_is_refused(self):
        self.append(1)

        self.assertEqual(1, self.hook.sync("claude-code", "../../etc", str(self.transcript)))
        self.assertEqual([], self.site.requests)

    def write_rollout(self, thread, first_user_text):
        folder = self.tmp / "codex" / "2026" / "11" / "04"
        folder.mkdir(parents=True, exist_ok=True)
        path = folder / ("rollout-2026-11-04T10-00-00-%s.jsonl" % thread)
        entries = [
            {"timestamp": "2026-11-04T10:00:00.000Z", "type": "session_meta", "payload": {"id": thread}},
            {"timestamp": "2026-11-04T10:00:01.000Z", "type": "response_item", "payload": {"type": "message", "role": "user", "content": [{"type": "input_text", "text": first_user_text}]}},
        ]
        path.write_text("".join(json.dumps(entry) + "\n" for entry in entries))
        return path

    def test_codex_mode_chains_the_previous_notify_then_uploads_the_rollout(self):
        thread = "019a0000-1111-7222-8333-444455556666"
        self.write_rollout(thread, "Use the staging site for every test.")
        chained = self.tmp / "chained.txt"
        script = "import pathlib, sys; pathlib.Path(sys.argv[1]).write_text(sys.argv[2])"
        self.config["codex_chain"] = [sys.executable, "-c", script, str(chained)]
        self.write_config()
        payload = json.dumps({"type": "agent-turn-complete", "thread-id": thread, "turn-id": "t1"})

        self.assertEqual(0, self.hook.main(["codex", payload]))

        self.assertEqual(["1-2"], self.ranges())
        self.assertEqual("codex", self.site.requests[0][0]["x-wpmem-harness"])
        for _ in range(50):
            if chained.exists():
                break
            time.sleep(0.1)
        self.assertEqual(payload, chained.read_text(), "the previous notify program gets the same payload (F1)")

    def test_codex_reviewer_sessions_are_never_uploaded(self):
        thread = "019a0000-9999-7222-8333-444455556666"
        self.write_rollout(thread, self.hook.REVIEWER_MARKER + ". Approve the command?")
        payload = json.dumps({"type": "agent-turn-complete", "thread-id": thread})

        self.hook.main(["codex", payload])
        self.hook.main(["codex", payload])

        self.assertEqual([], self.site.requests)
        self.assertEqual("reviewer", self.cursor("codex", thread)["skip"])

    def test_declared_agent_lines_go_with_the_chunk_that_carries_them(self):
        self.append(6)
        self.hook.CHUNK_RAW_BYTES = 3 * len(self.transcript.read_bytes().splitlines(True)[0])
        with io.StringIO() as out, redirect(out):
            self.hook.hold_session("claude-code", SESSION, "agent-briefed")

        self.sync()
        self.assertEqual([], self.site.requests, "a held session uploads nothing")

        with io.StringIO() as out, redirect(out):
            self.hook.release_session("claude-code", SESSION, [5, 2])
        self.sync()

        self.assertEqual(["1-3", "4-6"], self.ranges())
        self.assertEqual("2", self.site.requests[0][0]["x-wpmem-agent-lines"])
        self.assertEqual("5", self.site.requests[1][0]["x-wpmem-agent-lines"])
        self.assertNotIn("skip", self.cursor())
        self.assertEqual([2, 5], self.cursor()["agent_lines"])

    def claude_session(self, project, session, entries, mtime=None):
        folder = self.tmp / "projects" / project
        folder.mkdir(parents=True, exist_ok=True)
        path = folder / ("%s.jsonl" % session)
        path.write_text("".join(json.dumps(entry) + "\n" for entry in entries))
        if mtime is not None:
            os.utime(str(path), (mtime, mtime))
        return path

    def backfill(self, *extra):
        args = ["backfill", "--since", "2026-10-21", "--claude-projects", str(self.tmp / "projects"), "--codex-sessions", str(self.tmp / "codex")] + list(extra)
        with io.StringIO() as out, redirect(out):
            code = self.hook.main(args)
            return code, out.getvalue()

    def test_backfill_sends_what_the_site_lacks_and_skips_held_reviewer_and_throwaway_sessions(self):
        turn = {"type": "user", "promptSource": "typed", "timestamp": "2026-10-22T19:00:00.000Z", "message": {"role": "user", "content": "I am low on disk space."}}
        later = dict(turn, timestamp="2026-10-23T09:00:00.000Z")
        old = dict(turn, timestamp="2026-10-02T09:00:00.000Z")
        scheduled = dict(turn, promptSource="sdk", entrypoint="sdk-cli", message={"role": "user", "content": "# P2 triage agent. Read the inbox."})
        answer = {"type": "user", "timestamp": "2026-10-22T19:00:00.000Z", "toolUseResult": {"answers": {"Which?": "B"}}, "message": {"role": "user", "content": [{"type": "tool_result", "content": "B"}]}}
        self.claude_session("-Users-paolo", "bfcff31c-6363-48ae-b6c2-1de80b788c69", [turn, later])
        self.claude_session("-Users-paolo", "11111111-2222-3333-4444-555555555555", [turn], mtime=time.mktime((2026, 10, 1, 12, 0, 0, 0, 0, -1)))
        self.claude_session("-Users-paolo", "44444444-2222-3333-4444-555555555555", [old], mtime=time.time())
        self.claude_session("-Users-paolo", "55555555-2222-3333-4444-555555555555", [scheduled])
        self.claude_session("-Users-paolo", "66666666-2222-3333-4444-555555555555", [dict(scheduled, entrypoint="sdk-ts", promptSource=None), answer])
        self.claude_session("-Users-paolo", "bfcff31c-6363-48ae-b6c2-1de80b788c69.sync-conflict-20261101-142035-U6XPYIV", [turn, later])
        self.claude_session("-private-tmp-claude-501-scratchpad", "22222222-2222-3333-4444-555555555555", [turn])
        self.claude_session("-Users-paolo", "33333333-2222-3333-4444-555555555555", [turn])
        with io.StringIO() as out, redirect(out):
            self.hook.hold_session("claude-code", "33333333-2222-3333-4444-555555555555", "agent-briefed")
        self.write_rollout("019a0000-9999-7222-8333-444455556666", self.hook.REVIEWER_MARKER + ". Approve?")
        self.write_rollout("019a0000-1111-7222-8333-444455556666", "Use the staging site for every test.")

        code, dry = self.backfill("--dry-run")
        self.assertEqual(0, code)
        self.assertEqual([], self.site.requests, "a dry run sends nothing")
        self.assertIn("3 to send", dry)
        self.assertIn("skip: held (agent-briefed)", dry)
        self.assertIn("skip: temporary folder", dry)
        self.assertIn("skip: Codex reviewer session (F2)", dry)
        self.assertIn("skip: Syncthing conflict copy", dry)
        self.assertIn("55555555-2222 -Users-paolo", dry)
        self.assertIn("nobody typed or answered", dry, "a scheduled claude -p run is skipped")
        self.assertNotIn("11111111", dry, "a file untouched since before the window is not a candidate")
        self.assertNotIn("44444444", dry, "nor one touched since whose lines are all older")
        self.assertIn("2026-10-22", dry)

        code, out = self.backfill()
        self.assertEqual(0, code, out)
        self.assertEqual(
            {
                ("claude-code", "bfcff31c-6363-48ae-b6c2-1de80b788c69"): 2,
                ("claude-code", "66666666-2222-3333-4444-555555555555"): 2,
                ("codex", "019a0000-1111-7222-8333-444455556666"): 2,
            },
            self.site.held,
            "an answer to an agent's question shows a person took part",
        )
        self.assertTrue(all(headers.get("x-wpmem-backfill") == "2026-10-21" for headers, _ in self.site.requests), "the site holds what a backfill creates and dreams nothing before the window")
        self.assertEqual("reviewer", self.cursor("codex", "019a0000-9999-7222-8333-444455556666")["skip"])

        requests = len(self.site.requests)
        code, again = self.backfill()
        self.assertEqual(requests, len(self.site.requests), "a second run finds everything up to date")
        self.assertIn("0 to send", again)

    def test_backfill_reads_a_copy_only_when_the_original_is_gone(self):
        turn = {"type": "user", "timestamp": "2026-10-22T19:00:00.000Z", "message": {"role": "user", "content": [{"type": "tool_result", "content": "only tool output"}]}}
        copies = self.tmp / "copies" / "claude-code"
        copies.mkdir(parents=True)
        (copies / "-Users-paolo__bfcff31c-6363-48ae-b6c2-1de80b788c69.jsonl").write_text(json.dumps(turn) + "\n")
        live = self.claude_session("-Users-paolo", "5b9306a8-44f3-4672-9d82-d0a58dbeaaaa", [turn, turn], mtime=time.mktime((2026, 10, 1, 12, 0, 0, 0, 0, -1)))
        (copies / "-Users-paolo__5b9306a8-44f3-4672-9d82-d0a58dbeaaaa.jsonl").write_text(json.dumps(turn) + "\n")

        code, out = self.backfill("--extra", str(self.tmp / "copies"))

        self.assertEqual(0, code, out)
        self.assertEqual(1, self.site.held[("claude-code", "bfcff31c-6363-48ae-b6c2-1de80b788c69")], "the copy stands in for a deleted original")
        self.assertEqual(2, self.site.held[("claude-code", "5b9306a8-44f3-4672-9d82-d0a58dbeaaaa")], "the original, which may have grown, wins over its copy")
        self.assertIn("(copy)", out)
        self.assertNotIn("nobody typed", out, "the copies are the gate's sources: they always go")
        self.assertEqual(str(live), self.cursor("claude-code", "5b9306a8-44f3-4672-9d82-d0a58dbeaaaa")["transcript"])


class redirect:
    """Sends print() to a buffer for the length of a with block."""

    def __init__(self, buffer):
        self.buffer = buffer

    def __enter__(self):
        self.saved, sys.stdout = sys.stdout, self.buffer

    def __exit__(self, *exc):
        sys.stdout = self.saved


if __name__ == "__main__":
    unittest.main()
