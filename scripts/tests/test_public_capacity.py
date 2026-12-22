"""Exercise the shipped collector and its publication filter with generated fixtures."""
import copy
import json
import os
import subprocess
import sys
import tempfile
import unittest
from pathlib import Path
from unittest.mock import patch

from scripts.infra.capacity_log_aggregate import build_report, parse_args

ROOT = Path(__file__).resolve().parents[2]
SCRIPT = ROOT / "scripts/infra/public_capacity.py"
WORKFLOW = ROOT / ".github/workflows/pi-health.yml"
CANARY = "SYNTHETIC_PRIVATE_FIELD"
ENV = dict(RUNTIME_SHA_OBSERVED="a"*40, RUNTIME_OBSERVED_AT="2026-10-10T00:00:00+00:00",
           CAPACITY_WINDOW_END="2026-10-10T00:00:00+08:00")


class PublicCapacity(unittest.TestCase):
    def setUp(self):
        tmp = tempfile.TemporaryDirectory()
        self.addCleanup(tmp.cleanup)
        self.root = Path(tmp.name)
        output = self.root/"out"
        runner = self.root/"runner-temp"
        output.mkdir()
        runner.mkdir()
        self.target = output/"capacity-baseline.json"
        self.raw = runner/"source.tmp"
        self.args = parse_args(["--perf-dir",tmp.name,"--access-dir",tmp.name,
                                "--window-end",ENV["CAPACITY_WINDOW_END"]])

    def collect(self):
        with patch.dict(os.environ,ENV):
            return build_report(self.args)

    def real_shape(self):
        (self.root/("perf-2026-10-05-"+CANARY+".log")).write_text(
            '[2026-10-05T10:00:00Z] production.INFO: perf_metric '
            '{"trace_id":"'+CANARY+'","method":"GET","status":200,"duration_ms":150,'
            '"path":"api/v1/student-classes/99?note='+CANARY+'"}'+'\n')
        (self.root/("alltrue_access-2026-10-05-"+CANARY+".log")).write_text(
            '192.0.2.5 - - [05/Oct/2026:14:00:00 +0000] '
            '"GET /api/v1/students/9?note='+CANARY+' HTTP/1.1" 200 10 "-" "-"\n')
        return self.collect()

    def publish(self,data,ok=True,env=ENV):
        self.raw.write_text(data if isinstance(data,str) else json.dumps(data))
        result = subprocess.run([sys.executable,"-B",SCRIPT,self.raw,self.target],cwd=self.root,
                                env=env,capture_output=True,text=True,timeout=6)
        self.assertEqual(result.returncode == 0, ok, result.stdout+result.stderr)
        self.assertNotIn(CANARY, result.stdout+result.stderr)
        self.assertNotIn("Traceback", result.stderr)
        self.assertFalse((self.raw.parent / self.target.name).exists())
        self.assertEqual(self.target.exists(),ok)
        if ok:
            published = self.target.read_text()
            self.assertNotIn(CANARY,published)
            self.assertNotIn("192.0.2.",published)
            self.assertNotIn("students/9",published)
            self.assertNotIn("classes/99",published)
            self.assertLessEqual(len(published.encode()),65536)
            return json.loads(published)

    def test_allowlisted_metrics_from_real_collector_only(self):
        report = self.real_shape()
        self.assertIn(CANARY,json.dumps(report))
        report["extra"] = CANARY
        report["perf"]["routes"][0]["debug"] = CANARY
        report["apache_access"]["logs"] = [CANARY]
        result = self.publish(report)
        self.assertEqual(result["collection_status"],"complete")
        self.assertEqual(result["perf"]["request_count"],1)
        self.assertEqual(result["perf"]["routes"][0]["p95_ms"],150)
        self.assertEqual(result["perf"]["routes"][0]["route"],"/api/v1/student-classes/{id}")
        self.assertEqual(result["apache_access"]["routes"][0]["route"],"/api/v1/students/{id}")
        self.assertEqual(result["perf"]["family_reconciliation"][0]["difference"],0)
        self.assertEqual(result["runtime"]["runtime_sha_observed"],ENV["RUNTIME_SHA_OBSERVED"])

    def test_unavailable_must_remain_unavailable(self):
        result = self.publish(self.collect())
        self.assertEqual(result["collection_status"],"unavailable")
        self.assertIsNone(result["perf"]["rps"])

    def test_malformed_or_ambiguous_report_never_promoted(self):
        report = self.real_shape()
        for fields, value in (
            (["schema"],CANARY), (["runtime","runtime_sha_observed"],"0"*40),
            (["safety","raw_logs_emitted"],0), (["read","truncated"],True),
            (["perf","routes",0,"route"],CANARY), (["perf","routes",0,"method"],CANARY),
            (["apache_access","hourly_count"],{CANARY:1}), (["window","start"],CANARY),
            (["perf","routes",0,"p95_ms"],float("inf")), (["perf","status"],{CANARY:1}),
            (["perf","request_count"],True), (["perf","daily",0,"date"],CANARY),
        ):
            data = copy.deepcopy(report)
            section = data
            for key in fields[:-1]:
                section = section[key]
            section[fields[-1]] = value
            with self.subTest(fields=fields):
                self.publish(data,False)
        for text in (CANARY,"",CANARY*4096,'{"safety":{},'+json.dumps(report)[1:]):
            self.publish(text,False)

    def test_workflow_writes_only_new_artifact_and_bounds_remote_output(self):
        text = WORKFLOW.read_text()
        self.assertIn('head -c 65537 > "$tmp"',text)
        self.assertIn('python3 -B scripts/infra/public_capacity.py "$tmp" out/capacity-baseline.json\n',text)
        self.assertIn("path: out/capacity-baseline.json\n",text)
        self.assertNotIn('path.replace(',text)
        self.assertIn('mktemp "$RUNNER_TEMP/',text)
        self.assertIn("trap 'rm -f -- \"$tmp\"' EXIT",text)


if __name__ == "__main__":
    unittest.main()
