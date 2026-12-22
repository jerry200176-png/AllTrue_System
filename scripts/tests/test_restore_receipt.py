"""Offline, disposable signing identities and generic receipts only."""

import base64
import datetime as dt
import json
import os
from pathlib import Path
import subprocess
import sys
import tempfile
import unittest
from unittest import mock

ROOT = Path(__file__).resolve().parents[2]
sys.path.insert(0, str(ROOT / "scripts"))
SCRIPT = ROOT / "scripts" / "verify_restore_receipt.py"
FLOW = ROOT / ".github/workflows/backup-restore-test.yml"
ZONE = dt.timezone(dt.timedelta(hours=8))
SCOPE = "alltrue-reconciled-restore-v2"


def encode(payload):
    return json.dumps(payload, sort_keys=True, separators=(",", ":")).encode("ascii")


def seconds(date):
    return int(dt.datetime.fromisoformat(date).replace(tzinfo=ZONE).timestamp())


class Workflow(unittest.TestCase):
    def test_must_verify_or_fail_without_remote_access(self):
        text = FLOW.read_text()
        self.assertIn("python3 -I scripts/verify_restore_receipt.py", text)
        self.assertIn("github.ref == 'refs/heads/main'", text)
        self.assertIn("persist-credentials: false", text)
        self.assertIn("contents: read", text)
        self.assertIn("0 2 1 * *", text)
        self.assertIn("secrets.DRILL_VERIFY_KEY", text)
        self.assertIn("secrets.DRILL_RECEIPT", text)
        for token in ("production-ssh", "ssh -", "PI_", "DB_PASS", "mysql", "continue-on-error",
                      "configured=false", "job.status", "upload-artifact", "|| true"):
            with self.subTest(token=token):
                self.assertNotIn(token, text)


class Receipt(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        import verify_restore_receipt
        cls.check = verify_restore_receipt
        scratch = tempfile.TemporaryDirectory()
        cls.addClassCleanup(scratch.cleanup)
        cls.folder = Path(scratch.name)
        for name in ("drill", "other"):
            subprocess.run(["ssh-keygen", "-q", "-t", "ed25519", "-N", "", "-C", "fixture-only",
                            "-f", str(cls.folder / name)], check=True, timeout=10)
        cls.key = (cls.folder / "drill.pub").read_text()

    def setUp(self):
        self.now = seconds("2026-12-01T10:00:00")
        self.done = seconds("2026-11-30T23:59:59")
        self.report = dict(scope=SCOPE, sql_at=self.done - 180, completed=self.done, result="ok")

    def receipt(self, report=None, namespace=SCOPE, signed=None, **extra):
        report = self.report if report is None else report
        signature = subprocess.run(
            ["ssh-keygen", "-q", "-Y", "sign", "-n", namespace, "-f", str(self.folder / "drill"), "-"],
            input=encode(report if signed is None else signed), check=True, capture_output=True, timeout=10,
        ).stdout.decode("ascii")
        return base64.b64encode(encode(dict(report=report, signature=signature, **extra))).decode("ascii")

    def accepts(self, **changes):
        return self.check.verify(self.receipt({**self.report, **changes}), self.key, self.now)

    def test_matching_receipt_and_cutoff_at_six_hours(self):
        self.assertTrue(self.accepts())
        self.assertTrue(self.accepts(sql_at=self.done - 21600))
        self.assertFalse(self.accepts(sql_at=self.done - 21601))
        self.assertFalse(self.accepts(sql_at=self.done + 1))

    def test_one_month_per_drill_in_taipei(self):
        proof = self.receipt()
        for when in ("2026-11-30T23:59:59", "2027-01-01T00:00:00"):
            self.assertFalse(self.check.verify(proof, self.key, seconds(when)))
        fresh_but_wrong = seconds("2026-12-01T00:00:00")
        self.assertFalse(self.accepts(completed=fresh_but_wrong, sql_at=fresh_but_wrong))
        self.now = seconds("2027-01-01T10:00:00")
        self.assertTrue(self.accepts(completed=self.now - 86400, sql_at=self.now - 87000))
        self.assertTrue(self.accepts(completed=self.now - 31 * 86400, sql_at=self.now - 31 * 86400))
        self.assertFalse(self.accepts(completed=self.now - 31 * 86400 - 1, sql_at=self.now - 31 * 86400 - 1))

    def test_signed_wrong_shape_or_status_is_rejected(self):
        for change in ({"result": "skip"}, {"scope": "other"}, {"completed": 1.1}, {"extra": 2},
                       {"sql_at": True}, {"sql_at": "123"}, {"sql_at": None}, {"completed": -1},
                       {"completed": 10**60}, {"completed": self.now + 1}):
            with self.subTest(change=change):
                self.assertFalse(self.accepts(**change))
        self.assertFalse(self.check.verify(self.receipt(detail="hidden"), self.key, self.now))

    def test_authenticity_is_checked(self):
        other = (self.folder / "other.pub").read_text()
        for proof, key in ((self.receipt(), other), (self.receipt(namespace="other"), self.key),
                           (self.receipt(signed={**self.report, "sql_at": self.done - 1}), self.key),
                           (self.receipt(), self.key + other), (self.receipt(), "x" * 2049)):
            with self.subTest():
                self.assertFalse(self.check.verify(proof, key, self.now))

    def test_missing_broken_oversized_duplicate_and_ambiguous_inputs(self):
        proof = self.receipt()
        duplicate = base64.b64decode(proof).replace(b'"result":"ok"', b'"result":"no","result":"ok"')
        for s in ("", "no:receipt", "A" * 8193, proof + "\n", base64.b64encode(duplicate).decode(),
                  base64.b64encode(b'{"report":null}').decode(), base64.b64encode(b"[" * 1500).decode()):
            with self.subTest():
                self.assertFalse(self.check.verify(s, self.key, self.now))

    def test_unavailable_verifier_is_a_failure(self):
        proof = self.receipt()
        for exc in (FileNotFoundError(), subprocess.TimeoutExpired("test", 10)):
            with mock.patch.object(self.check.subprocess, "run", side_effect=exc):
                self.assertFalse(self.check.verify(proof, self.key, self.now))

    def test_command_reports_only_the_verdict(self):
        for settings in ({}, {"DRILL_RECEIPT": "fixture-only"}, {"DRILL_VERIFY_KEY": self.key},
                         {"DRILL_VERIFY_KEY": self.key, "DRILL_RECEIPT": "fixture-only"}):
            run = subprocess.run([sys.executable, "-I", str(SCRIPT)], capture_output=True,
                                 env={"PATH": os.defpath, **settings}, timeout=10)
            self.assertEqual(1, run.returncode)
            self.assertEqual(b"Recovery evidence unavailable or invalid.\n", run.stdout)
            self.assertEqual(b"", run.stderr)
        with mock.patch.object(self.check.time, "time", return_value=self.now), \
                mock.patch.dict(os.environ, {"DRILL_VERIFY_KEY": self.key, "DRILL_RECEIPT": self.receipt()}), \
                mock.patch("builtins.print") as printed:
            self.assertEqual(0, self.check.main())
            printed.assert_called_once_with("Previous month's recovery evidence verified.")


if __name__ == "__main__":
    unittest.main()
