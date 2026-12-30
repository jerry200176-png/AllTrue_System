"""Exercise the real workflow steps using synthetic data and local CLI stubs."""
import json
import os
from datetime import datetime, timedelta, timezone
from pathlib import Path
import subprocess
import tempfile
import textwrap
import unittest

ROOT = Path(__file__).resolve().parents[2]
WORKFLOW = (ROOT / ".github/workflows/bug-sla-weekly-report.yml").read_text()
PII = "EXAMPLE_ONLY_DO_NOT_PUBLISH"
TAIPEI = timezone(timedelta(hours=8))


def fixture():
    counts = dict(new=1, triaged=0, in_progress=0)
    return dict(schema_version="bug-sla-weekly-v1", timezone="Asia/Taipei",
                generated_at=(datetime.now(TAIPEI) - timedelta(minutes=1)).isoformat(timespec="seconds"),
                read_only=True, pii_redacted=True, source="production:bug_reports+bug_report_status_logs",
                status_counts=dict(counts, resolved=1, closed=1),
                open_backlog=dict(total=1, by_status=counts, missing_triaged_at=0,
                                  oldest_age_hours=dict(new=48.01, triaged=None, in_progress=None),
                                  age_basis=dict(new="created_at_until_triaged", triaged="first_status_log_to_triaged",
                                                 in_progress="first_status_log_to_triaged")),
                triage_sla=dict(targets_hours=dict(p0=4, p1=24, p2=168),
                                severity_to_tier=dict(critical="p0", high="p1", medium="p2", low="p3"),
                                open_breaches=dict(p0=0, p1=1, p2=0, p3=0), open_breach_total=1),
                weekly=dict(new=[10], resolved=[11], closed=[12], reopened=[], sla_overdue=[10],
                            open_by_age=dict(lt7=[10], d7_30=[], gt30=[]), logged_not_done=[[12, 0]]))


class PrivacyTest(unittest.TestCase):
    def setUp(self):
        directory = tempfile.TemporaryDirectory()
        self.addCleanup(directory.cleanup)
        self.root = Path(directory.name)
        (self.root / "scripts").symlink_to(ROOT / "scripts", target_is_directory=True)
        self.artifact = self.root / "out/bug-sla-weekly.json"
        self.env = dict(PATH=str(self.root) + os.pathsep + os.environ["PATH"], PI_SSH_USER="fake",
                        PI_SSH_HOST="example.invalid", GITHUB_REF="refs/heads/main")

    def stub(self, name, commands):
        path = self.root / name
        path.write_text("#!/bin/bash\nset -eu\n" + commands)
        path.chmod(0o700)

    def query(self, raw, code=0):
        self.stub("ssh", f'cat >/dev/null\necho "{PII}" >&2\ncat sample\nexit {code}\n')
        (self.root / "sample").write_text(raw + "\n")
        block = WORKFLOW.split("      - name: Query production", 1)[1].split("        run: |\n", 1)[1].split("\n      - name:", 1)[0]
        return subprocess.run(["bash", "-c", textwrap.dedent(block)], cwd=self.root, env=self.env,
                              capture_output=True, text=True, timeout=5)

    def reject(self, raw, code=0):
        result = self.query(raw, code)
        self.assertNotEqual(result.returncode, 0)
        self.assertNotIn(PII, result.stdout + result.stderr)
        self.assertFalse(self.artifact.exists())

    def test_valid(self):
        sample = fixture()
        result = self.query(json.dumps(sample))
        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertEqual(json.loads(self.artifact.read_text()), sample)
        self.assertNotIn(PII, result.stderr + result.stdout)

    def test_snapshot_counts_allow_an_empty_database(self):
        data = fixture()
        for table in [data["status_counts"], data["open_backlog"]["by_status"], data["triage_sla"]["open_breaches"]]:
            table.update(dict.fromkeys(table, 0))
        data["open_backlog"]["total"] = data["triage_sla"]["open_breach_total"] = 0
        data["open_backlog"]["oldest_age_hours"]["new"] = None
        for k, v in data["weekly"].items():
            if isinstance(v, list):
                data["weekly"][k] = []
            else:
                v.update({key: [] for key in v})
        result = self.query(json.dumps(data))
        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertEqual(json.loads(self.artifact.read_text()), data)

    def test_weekly_reminders_allow_only_seven_bounded_count_observations(self):
        data = fixture()
        key = "closed_course_in_reminders"
        zero = {"count": 0, "complete": True}
        days = [zero] * 3 + [None, {"count": 3, "complete": False}, {"count": None, "complete": False}, zero]
        data["weekly"][key] = days
        result = self.query(json.dumps(data))
        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertEqual(json.loads(self.artifact.read_text()), data)
        self.artifact.unlink()
        malformed = [None, days[:-1], days + [zero], [PII] * 7, [{"count": 0}] * 7]
        for change in [{"detail": PII}, {"count": True}, {"count": 2**63}, {"count": -1},
                       {"count": None}, {"complete": False}, {"complete": 1}, {"count": PII}]:
            malformed.append([{**zero, **change}] * 7)
        for bad in malformed:
            data["weekly"][key] = bad
            self.reject(json.dumps(data))

    def test_never_write_unexpected_fields(self):
        data = fixture()
        data["weekly"]["extra"] = PII
        self.reject(json.dumps(data))

    def test_duplicate_and_malformed_responses(self):
        raw = json.dumps(fixture())
        for bad in ["", PII, raw + "\n" + raw, raw + "\n" + PII,
                    '{"extra":"' + PII + '", "extra": 1, ' + raw[1:],
                    '{"read_only":false,' + raw[1:], raw.replace('48.01', 'NaN')]:
            with self.subTest(size=len(bad)):
                self.reject(bad)
        self.reject(raw, 9)

    def test_nested_validation_and_consistency(self):
        for path, value in [
            ("read_only", 1), ("pii_redacted", False), ("timezone", PII), ("source", PII),
            ("generated_at", (datetime.now(TAIPEI) - timedelta(hours=2)).isoformat(timespec="seconds")),
            ("generated_at", (datetime.now(TAIPEI) + timedelta(hours=2)).isoformat(timespec="seconds")),
            ("generated_at", PII), ("weekly.new", [True]), ("weekly.resolved", [0]),
            ("weekly.closed", [1, 1]), ("weekly.open_by_age.lt7", [PII]),
            ("weekly.open_by_age.gt30", [10]), ("weekly.sla_overdue", [15]),
            ("weekly.logged_not_done", [[15, PII]]), ("weekly.logged_not_done", [[15, 1], [15, 2]]),
            ("open_backlog.by_status.new", 0), ("status_counts.closed", -1),
            ("open_backlog.oldest_age_hours.new", PII), ("open_backlog.total", 2),
            ("triage_sla.open_breach_total", 2), ("triage_sla.targets_hours.p0", True),
            ("triage_sla.open_breaches.p0", 1), ("triage_sla.severity_to_tier.low", PII),
        ]:
            with self.subTest(path=path):
                data = fixture()
                node = data
                *keys, last = path.split(".")
                for k in keys:
                    node = node[k]
                node[last] = value
                self.reject(json.dumps(data))

    def publish(self, listed, indexed, error=False):
        out = self.root / "out"
        out.mkdir(exist_ok=True)
        (out / "title.txt").write_text("in-app 週報 2026-W02")
        (out / "issues.json").write_text(json.dumps(listed))
        (self.root / "index-fixture.json").write_text(json.dumps(indexed))
        self.stub("gh", """
case "$2" in
  list)
    [[ "$FAIL" == no ]] || exit 1
    if [[ " $* " == *" -q "* ]]; then
      # Support the previous inline query when checking the regression.
      q="${!#}"
      jq -r "$q" index-fixture.json
    else
      cat index-fixture.json
    fi ;;
  create|edit|close) printf '%s %s\\n' "$2" "$3" >> writes ;;
  *) exit 1 ;;
esac
""")
        block = WORKFLOW.split('          title="$(cat out/title.txt)"', 1)[1]
        process = subprocess.run(["bash", "-c", 'set -euo pipefail\ntitle="$(cat out/title.txt)"\n' + textwrap.dedent(block)],
                                 cwd=self.root, env=dict(self.env, FAIL="yes" if error else "no"),
                                 capture_output=True, text=True, timeout=5)
        path = self.root / "writes"
        return process.returncode, path.read_text().splitlines() if path.exists() else []

    @staticmethod
    def issue(n, week="2026-W02", bot=True):
        return dict(number=n, title="in-app 週報 " + week, state="OPEN",
                    author=dict(login="app/github-actions" if bot else "another-account", is_bot=bot))

    def test_title_index_lag_reuses_only_trusted_weekly_issue(self):
        rc, writes = self.publish([self.issue(4, bot=False), self.issue(10)], [])
        self.assertEqual((rc, writes), (0, ["edit 10"]))

    def test_close_only_older_bot_reports(self):
        items = [self.issue(10), self.issue(7, "2025-W52"), self.issue(11, "2026-W03"),
                 self.issue(8, "2025-W51", bot=False), dict(self.issue(6, "2025-W50"), state="CLOSED")]
        rc, writes = self.publish(items, [self.issue(10)])
        self.assertEqual((rc, writes), (0, ["edit 10", "close 7"]))

    def test_duplicate_or_incomplete_inventory_never_writes(self):
        for listed, indexed, err in [([self.issue(10), self.issue(11)], [], False),
                                     ([dict(self.issue(10), author={"login": "app/github-actions"})], [], False),
                                     ([], [], False), ([], [self.issue(1)], False),
                                     ([self.issue(1)], {}, False),
                                     ([self.issue(10)], [self.issue(11)], False),
                                     ([self.issue(2, bot=False)], [self.issue(10)], False),
                                     ([self.issue(2, bot=False)], [], True)]:
            rc, writes = self.publish(listed, indexed, err)
            self.assertNotEqual(rc, 0)
            self.assertEqual(writes, [])

    def test_lookalike_does_not_suppress_new_week(self):
        rc, writes = self.publish([self.issue(10, bot=False)], [])
        self.assertEqual((rc, writes), (0, ["create --title"]))


if __name__ == "__main__":
    unittest.main()
