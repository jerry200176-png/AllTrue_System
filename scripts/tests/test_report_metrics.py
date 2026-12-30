"""Run the two report steps with synthetic inputs and offline command doubles."""
import json
import os
from pathlib import Path
import subprocess
import tempfile
import textwrap
import unittest

ROOT = Path(__file__).resolve().parents[2]
WF = ROOT / ".github/workflows"
TD = "ops-td059-monitor.yml"
SLOW = "slow-query-report.yml"
CANARY = "SYNTHETIC_PRIVATE_detail_42"
TD_DATA = {
    "ok": True, "monitor": "td059-decision-b",
    "multi_member_packages": 4, "partial_minutes_signal": 0, "partial_minutes_reverse": 1,
    "personal_partial_member_courses": 0, "null_minutes_deduct_blind_spot": 2,
    "package_session_ledger_rows": 3,
}
SLOW_DATA = {"ok": True, "monitor": "slow-query", "enabled": 1, "active_over_3s": 0,
             "slow_since_start": 24, "threshold_ms": 500}


def step(file, name):
    data = (WF / file).read_text().split("      - name: " + name, 1)[1]
    data = data.split("\n      - ", 1)[0].split("        run: |\n", 1)[1]
    return textwrap.dedent(data)


class ReportTests(unittest.TestCase):
    def setUp(self):
        box = tempfile.TemporaryDirectory()
        self.addCleanup(box.cleanup)
        self.dir = Path(box.name)
        self.env = dict(PATH=str(self.dir) + ":/usr/bin:/bin", HOME=str(self.dir),
                        GITHUB_REPOSITORY="example/fixture", GITHUB_RUN_ID="401",
                        GITHUB_OUTPUT=str(self.dir / "result"),
                        GITHUB_STEP_SUMMARY=str(self.dir / "summary"),
                        PI_USER="fixture", PI_HOST="invalid", PI_SSH_USER="fixture", PI_SSH_HOST="invalid",
                        CANARY=CANARY)
        # Run the actual command passed to the remote shell, with a fake PHP
        # executable and fixture backend. The selector and stdin must both arrive.
        (self.dir / "backend").mkdir()
        self.command("ssh", """set -eu
exec bash --noprofile --norc -eu -c "${!#}"
""")
        self.command("php", """set -eu
[[ "$PWD" == "$HOME/backend" ]] || exit 79
[[ "${REPORT_KIND:-}" == "$EXPECTED_REPORT" ]] || exit 80
[[ "$*" == "-d display_errors=stderr" ]] || exit 81
cmp - "$HOME/scripts/read_report_metrics.php"
echo "$CANARY" >&2
cat "$HOME/input"
exit "${SSH_STATUS:-0}"
""")
        self.command("gh", """echo "$CANARY" >&2
case "$*" in
 *--method*POST*labels*) echo "write" >> "$HOME/posts"; [[ "${FAIL_STAGE:-}" != label ]] || exit 6 ;;
 *--method*POST*comments*) echo "write" >> "$HOME/posts"; [[ "${FAIL_STAGE:-}" != comment ]] || exit 7 ;;
 *comments*) [[ "${FAIL_STAGE:-}" != lookup ]] || exit 8; [[ "${PRIOR:-}" != true ]] || echo 123 ;;
 *issues/1343*) printf '%s\\n' "${STATE:-closed}" ;;
 *) exit 92 ;;
esac
exit "${GH_STATUS:-0}"
""")
        (self.dir / "scripts").mkdir()
        for entry in ("report_metrics.py", "read_report_metrics.php"):
            p = ROOT / "scripts" / entry
            (self.dir / "scripts" / entry).write_bytes(p.read_bytes())

    def command(self, name, body):
        f = self.dir / name
        f.write_text("#!/bin/bash\n" + body)
        f.chmod(0o700)

    def execute(self, file, name, data="", **extras):
        env = dict(self.env, **extras)
        (self.dir / "input").write_text(json.dumps(data) if isinstance(data, dict) else data)
        for file_to_clear in ("result", "summary", "posts"):
            (self.dir / file_to_clear).write_text("")
        script = step(file, name)
        p = subprocess.run(["bash", "-e", "-o", "pipefail", "-c", script],
                           env=env, cwd=self.dir, capture_output=True, text=True, timeout=10)
        logs = p.stdout + p.stderr + (self.dir / "summary").read_text()
        output = (self.dir / "result").read_text()
        for public in [logs, output]:
            self.assertNotIn(CANARY, public)
        self.assertFalse((self.dir / "out").exists())
        return p.returncode, output, logs, (self.dir / "posts").read_text().count("write")

    def collect(self, report, data, **flags):
        name = "Run de-identified FN metrics" if report == TD else "Fetch slow query stats from Pi"
        kind = "td059-decision-b" if report == TD else "slow-query"
        return self.execute(report, name, data, EXPECTED_REPORT=kind, **flags)

    def test_clean_is_verified(self):
        rc, output, _, writes = self.collect(TD, TD_DATA)
        self.assertEqual((rc, output.strip(), writes), (0, "status=clear", 0))

    def test_signal_is_not_silently_cleared(self):
        rc, output, _, _ = self.collect(TD, dict(TD_DATA, partial_minutes_signal=2))
        self.assertEqual((rc, output.strip()), (0, "status=review"))

    def test_reject_unknown_or_invalid_counters(self):
        for value in (True, False, None, -1, 0.0, 2**64, CANARY):
            with self.subTest(value=value):
                rc, out, _, _ = self.collect(TD, dict(TD_DATA, partial_minutes_signal=value))
                self.assertNotEqual(rc, 0)
                self.assertEqual(out, "")

    def test_unparseable_and_extra_data_never_become_clean(self):
        base = json.dumps(TD_DATA)
        for data in ["", "[]", "{", "null", CANARY, base + "\n" + base, CANARY + "\n" + base,
                     base[:-1] + ', "ok": true}', " " * 5000 + base, base + " " * 5000, dict(TD_DATA, ok=False),
                     dict(TD_DATA, monitor="other"), dict(TD_DATA, untrusted=CANARY), SLOW_DATA]:
            rc, output, _, posts = self.collect(TD, data)
            self.assertNotEqual(rc, 0)
            self.assertEqual((output, posts), ("", 0))

    def test_slow_output_uses_only_fixed_metrics(self):
        rc, _, log, _ = self.collect(SLOW, SLOW_DATA)
        self.assertEqual(rc, 0)
        self.assertIn("24", log)
        self.assertIn("500", log)
        self.assertIn("累計", log)
        self.assertNotIn("最近一週", log)

    def test_no_report_on_unavailable_or_untrusted_values(self):
        for data in [dict(SLOW_DATA, enabled=0), dict(SLOW_DATA, enabled=True), dict(SLOW_DATA, threshold_ms=-1),
                     dict(SLOW_DATA, query=CANARY), dict(SLOW_DATA, active_over_3s=CANARY), {}, TD_DATA]:
            rc, output, log, _ = self.collect(SLOW, data)
            self.assertNotEqual(rc, 0)
            self.assertEqual(output, "")
            self.assertNotIn("累計", log)

    def test_slow_failure_reasons_reach_the_step_without_a_summary(self):
        for data, reason in [("", "SLOW_QUERY_NO_INPUT"), (CANARY, "SLOW_QUERY_INVALID"),
                             (dict(SLOW_DATA, enabled=0), "SLOW_QUERY_DISABLED")]:
            with self.subTest(reason=reason):
                rc, output, log, posts = self.collect(SLOW, data)
                self.assertNotEqual(rc, 0)
                self.assertEqual((output, posts, (self.dir / "summary").read_text()), ("", 0, ""))
                self.assertIn(reason, log.splitlines())
                raw = json.dumps(data).encode() if isinstance(data, dict) else data.encode()
                self.assert_parser_failure("slow-query", raw, (reason + "\n").encode())

    def test_only_a_complete_valid_slow_report_can_signal_disabled(self):
        disabled = dict(SLOW_DATA, enabled=0)
        valid = json.dumps(disabled).encode()
        for data in [b" ", b"\xff", valid + valid, valid + b" " * 4097,
                     valid[:-1] + b', "enabled": 0}', b"[" * 1200 + b"]" * 1200,
                     dict(disabled, query=CANARY), dict(disabled, monitor=CANARY),
                     dict(disabled, ok=False), dict(disabled, enabled=False), dict(disabled, enabled=2),
                     dict(disabled, threshold_ms=-1), dict(disabled, slow_since_start=2**63),
                     {k: v for k, v in disabled.items() if k != "active_over_3s"}]:
            raw = json.dumps(data).encode() if isinstance(data, dict) else data
            self.assert_parser_failure("slow-query", raw, b"SLOW_QUERY_INVALID\n")

    def test_other_monitor_errors_keep_the_generic_message(self):
        expected = b"Report unavailable. Check collection and configuration privately.\n"
        for monitor in ["td059-decision-b", CANARY]:
            for raw in [b"", CANARY.encode(), json.dumps(dict(SLOW_DATA, enabled=0)).encode()]:
                self.assert_parser_failure(monitor, raw, expected)

    def assert_parser_failure(self, monitor, raw, message):
        result = subprocess.run(["python3", "-I", "scripts/report_metrics.py", monitor], input=raw,
                                env=self.env, cwd=self.dir, capture_output=True, timeout=10)
        self.assertEqual((result.returncode, result.stdout, result.stderr), (1, b"", message))

    def test_remote_exit_wins_even_after_valid_json(self):
        for report, data in [(TD, TD_DATA), (SLOW, SLOW_DATA)]:
            rc, output, log, writes = self.collect(report, data, SSH_STATUS="23")
            self.assertNotEqual(rc, 0)
            self.assertEqual((output, writes), ("", 0))
            self.assertNotIn("累計", log)

    def test_closed_unknown_or_unavailable_tracker_gets_no_write(self):
        for env in [dict(STATE="closed"), dict(STATE=""), dict(STATE="bad"), dict(GH_STATUS="27")]:
            rc, _, _, writes = self.execute(TD, "Escalate #1343 only on first hit", **env)
            self.assertNotEqual(rc, 0)
            self.assertEqual(writes, 0)

    def test_repeated_signal_does_not_post_twice(self):
        for prior, expected in [("false", 2), ("true", 0)]:
            rc, _, _, writes = self.execute(TD, "Escalate #1343 only on first hit", STATE="open", PRIOR=prior)
            self.assertEqual((rc, writes), (0, expected))

    def test_no_raw_logs_or_query_text_export(self):
        for name in (SLOW, TD):
            src = (WF / name).read_text()
            for old in ["tee out/", "path: out/", "mysqldumpslow", "SHOW VARIABLES", "DB_PASSWORD", "SELECT ID, USER"]:
                self.assertNotIn(old, src)
            self.assertIn("scripts/report_metrics.py", src)
            self.assertIn("StrictHostKeyChecking=yes", src)
            self.assertIn("set -euo pipefail", src)
        self.assertIn("steps.measure.outputs.status == 'review'", (WF / TD).read_text())

    def test_collection_stays_on_the_checked_trusted_path(self):
        for name in (TD, SLOW):
            src = (WF / name).read_text()
            self.assertIn("if: github.ref == 'refs/heads/main'", src)
            self.assertIn("environment: production-ssh", src)
            self.assertIn("uses: ./.github/actions/production-ssh-trust", src)
            self.assertIn("persist-credentials: false", src)
            self.assertIn("umask 077", src)
            self.assertIn("BatchMode=yes", src)
            self.assertIn("IdentitiesOnly=yes", src)
            self.assertIn("UserKnownHostsFile=~/.ssh/known_hosts", src)
            self.assertIn("            scripts/report_metrics.py\n", src)
            self.assertIn("            scripts/read_report_metrics.php\n", src)
            self.assertIn("< scripts/read_report_metrics.php 2>/dev/null", src)
            self.assertNotIn("artisan tinker", src)
            self.assertNotIn("continue-on-error", src)
        td = (WF / TD).read_text()
        self.assertIn("cancel-in-progress: false", td)
        self.assertIn("id: measure", td)
        self.assertIn("--paginate", td)
        self.assertIn('.user.login == "github-actions[bot]"', td)
        self.assertNotIn("actions/upload-artifact", td)

    def test_no_second_action_after_api_failure(self):
        for stage, expected in [("lookup", 0), ("label", 1), ("comment", 2)]:
            rc, _, _, writes = self.execute(TD, "Escalate #1343 only on first hit", STATE="open", FAIL_STAGE=stage)
            self.assertNotEqual(rc, 0)
            self.assertEqual(writes, expected)

    def test_absent_measurements_and_false_success_are_not_counts(self):
        for name, example in [(TD, TD_DATA), (SLOW, SLOW_DATA)]:
            for key in example:
                partial = example.copy()
                del partial[key]
                self.assertNotEqual(self.collect(name, partial)[0], 0)
            for invalid in (1, "true", None):
                self.assertNotEqual(self.collect(name, dict(example, ok=invalid))[0], 0)

    def test_failure_for_incomplete_report_configuration(self):
        defaults = {k: "synthetic" for k in ("PI_HOST", "PI_USER", "PI_SSH_KEY", "PI_HOST_KEY")}
        self.assertEqual(self.execute(SLOW, "Check Pi secrets", **defaults)[0], 0)
        for key in defaults:
            self.assertNotEqual(self.execute(SLOW, "Check Pi secrets", **dict(defaults, **{key: ""}))[0], 0)

    def test_collector_uses_one_read_only_connection(self):
        source = (ROOT / "scripts/read_report_metrics.php").read_text()
        self.assertIn("getenv('REPORT_KIND')", source)
        for token in ("SET TRANSACTION READ ONLY", "$db->beginTransaction();", "$db->rollBack();", "echo json_encode"):
            self.assertIn(token, source)
        begin = source.index("$db->beginTransaction();")
        self.assertLess(source.index("SET TRANSACTION READ ONLY"), begin)
        self.assertIn("!$pdo->inTransaction()", source[begin:])
        self.assertIn("$db->getReadPdo() !== $pdo", source[begin:])
        self.assertIn("$db->getPdo() !== $pdo", source[begin:])
        self.assertIn("finally {", source[begin:])
        self.assertLess(source.index("$db->rollBack();"), source.index("echo json_encode"))
        self.assertNotIn("->commit(", source)
        self.assertNotIn("->pluck(", source)
        self.assertNotIn("SELECT *", source.upper())
        self.assertIn("CAST(ROUND(@@global.long_query_time * 1000) AS UNSIGNED)", source)
