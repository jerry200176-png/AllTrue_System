"""Offline synthetic end-to-end and fail-closed tests for scripts/bug_legacy_probe_artifact.py."""
from __future__ import annotations

import copy
import json
import unittest

import bug_legacy_probe_artifact as mod

SYNTHETIC_MANIFEST = {
    "backend_sha": "085ce4e83a1b2c3d4e5f67890abcdef123456789", "frontend_sha": "abcdef1234567890",
    "hostname": "pi-internal.example.local", "deploy_path": "/var/www/alltrue/backend",
    "operator": "internal-admin-user", "extra_host_metadata": {"php": "8.3", "ip": "10.0.0.5"},
}
SYNTHETIC_HEALTH = {"status": "ok", "db": "connected", "host": "/var/www/secret"}
SYNTHETIC_TIME = "2026-12-25T14:00:00+00:00"
SYNTHETIC_RUN_URL = "https://github.com/jerry200176-png/AllTrue_System/actions/runs/51799999999"


def _synthetic_fetch(path: str, authenticated: bool = True):
    if path == "/deployment.json":
        return copy.deepcopy(SYNTHETIC_MANIFEST)
    if path == "/api/v1/health":
        return copy.deepcopy(SYNTHETIC_HEALTH)
    if path.startswith("/api/v1/bugs/"):
        bug_id = int(path.rsplit("/", 1)[1])
        return {
            "id": bug_id, "status": "resolved", "reporter_name": "synthetic-private-name",
            "status_logs": [{"to_status": "resolved", "created_at": "2026-10-01T00:00:00Z"}],
            "comments": [{"id": 99000 + bug_id, "is_internal_note": False, "created_at": "2026-10-02T00:00:00Z"}],
        }
    raise AssertionError(f"unexpected path: {path}")


class BugLegacyProbeArtifactTest(unittest.TestCase):
    def test_end_to_end_synthetic_run_emits_aggregate_only_artifact_and_log(self):
        artifact = mod.run_probes(fetch_json=_synthetic_fetch, probe_run_url=SYNTHETIC_RUN_URL, verified_at=SYNTHETIC_TIME)
        summary_text = mod.public_log_summary(artifact)
        self.assertEqual(artifact["schema"], 3)
        self.assertEqual(artifact["summary"], {"total_candidates": 9, "resolved_status_count": 9, "with_public_resolution_count": 9, "verified_count": 0, "inconclusive_count": 9})
        self.assertEqual(json.loads(summary_text), {"kind": "bug_legacy_targeted_production_probe", "production_backend_sha": SYNTHETIC_MANIFEST["backend_sha"], "total_candidates": 9, "verified_count": 0, "inconclusive_count": 9, "read_only": True})
        combined = json.dumps(artifact, ensure_ascii=False) + "\n" + summary_text
        for forbidden in ("pi-internal", "/var/www", "internal-admin-user", "10.0.0.5", "synthetic-private-name", "verified_by", "target_class_ids", "public_resolution_comment_id", '"production"', '"cases"', '"bug_id"', "114", "126", "99114"):
            self.assertNotIn(forbidden, combined)

    def test_unauthorized_student_input_fails_closed_before_fetching(self):
        called = []
        for bad_flag in (True, "114", 1, None):
            with self.subTest(bad_flag=bad_flag), self.assertRaises(ValueError):
                mod.run_probes(fetch_json=lambda p, **_: called.append(p), probe_run_url=SYNTHETIC_RUN_URL, verified_at=SYNTHETIC_TIME, has_student_input=bad_flag)  # type: ignore[arg-type]
        self.assertEqual(called, [])

    def test_evaluate_calendar_occurrences_rejects_missing_keys_and_empty_defaults(self):
        self.assertEqual(mod.evaluate_calendar_occurrences({"101": {"materialized": [], "projected": []}}, [101]), 0)
        self.assertEqual(mod.evaluate_calendar_occurrences({"101": {"materialized": ["2026-07-01"], "projected": ["2026-07-08"]}}, [101]), 2)
        bad_cases = [
            (None, [101]), ([], [101]), ({}, [101]), ({"999": {"materialized": [], "projected": []}}, [101]),
            ({"101": {}}, [101]), ({"101": {"materialized": []}}, [101]), ({"101": {"projected": []}}, [101]),
            ({"101": {"materialized": None, "projected": []}}, [101]), ({"101": {"materialized": [], "projected": "x"}}, [101]),
            ({"101": {"materialized": [], "projected": []}}, []), ({"101": {"materialized": [], "projected": []}}, [True]),
            ({"101": {"materialized": [], "projected": []}}, [0]),
        ]
        for payload, cids in bad_cases:
            with self.subTest(payload=payload, cids=cids), self.assertRaises(ValueError):
                mod.evaluate_calendar_occurrences(payload, cids)

    def test_run_probes_and_extractors_fail_closed(self):
        def broken_fetch(path: str, authenticated: bool = True):
            return SYNTHETIC_MANIFEST if path == "/deployment.json" else (SYNTHETIC_HEALTH if path == "/api/v1/health" else "bad")
        with self.assertRaises(ValueError):
            mod.run_probes(fetch_json=broken_fetch, probe_run_url=SYNTHETIC_RUN_URL, verified_at=SYNTHETIC_TIME)
        for bad in (None, [], "abc1234", {}, {"backend_sha": ""}, {"backend_sha": "not-a-sha!"}, {"backend_sha": "12345"}):
            with self.subTest(bad_sha=bad), self.assertRaises(ValueError):
                mod.extract_production_backend_sha(bad)
        for bad in (None, [], "ok", {}, {"status": ""}, {"status": "SQLSTATE error"}, {"status": 200}):
            with self.subTest(bad_health=bad), self.assertRaises(ValueError):
                mod.extract_health_status(bad)

    def test_assert_public_artifact_safe_locks_zero_verified_and_rejects_tampering(self):
        base = mod.run_probes(fetch_json=_synthetic_fetch, probe_run_url=SYNTHETIC_RUN_URL, verified_at=SYNTHETIC_TIME)
        for mutation in (
            lambda a: a.__setitem__("cases", [{"bug_id": 114}]),
            lambda a: a.__setitem__("verified_by", 42),
            lambda a: a.__setitem__("production", SYNTHETIC_MANIFEST),
            lambda a: a.__setitem__("probe_run_url", "https://evil.example/actions/runs/1"),
            lambda a: a.__setitem__("schema", 3.0),
            lambda a: a["summary"].update({"verified_count": 2, "inconclusive_count": 7}),
            lambda a: a["summary"].update({"verified_count": 1, "inconclusive_count": 8}),
            lambda a: a["summary"].update({"verified_count": 0, "inconclusive_count": 8}),
        ):
            copy_a = copy.deepcopy(base)
            mutation(copy_a)
            with self.assertRaises(ValueError):
                mod.assert_public_artifact_safe(copy_a)

    def test_has_public_resolution_comment_requires_valid_log_explicit_flag_and_timestamps(self):
        negatives = [
            {"status": "open", "comments": [{}]},
            {"status": "resolved", "status_logs": [], "comments": [{"is_internal_note": False, "created_at": "2026-10-02T00:00:00Z"}]},
            {"status": "resolved", "status_logs": [{"to_status": "resolved", "created_at": ""}], "comments": [{"is_internal_note": False, "created_at": "2026-10-02T00:00:00Z"}]},
            {"status": "resolved", "status_logs": [{"to_status": "resolved", "created_at": "2026-10-02T00:00:00Z"}], "comments": [{"created_at": "2026-10-03T00:00:00Z"}]},
            {"status": "resolved", "status_logs": [{"to_status": "resolved", "created_at": "2026-10-02T00:00:00Z"}], "comments": [{"is_internal_note": None, "created_at": "2026-10-03T00:00:00Z"}]},
            {"status": "resolved", "status_logs": [{"to_status": "resolved", "created_at": "2026-10-02T00:00:00Z"}], "comments": [{"is_internal_note": True, "created_at": "2026-10-03T00:00:00Z"}]},
            {"status": "resolved", "status_logs": [{"to_status": "resolved", "created_at": "2026-10-02T00:00:00Z"}], "comments": [{"is_internal_note": False, "created_at": "2026-10-01T23:59:59Z"}]},
            {"status": "resolved", "status_logs": [{"to_status": "resolved", "created_at": "2026-10-02T00:00:00Z"}], "comments": [{"is_internal_note": False, "created_at": "not-a-date"}]},
            {"status": "resolved", "status_logs": [{"to_status": "resolved", "created_at": "2026-10-02T00:00:00"}], "comments": [{"is_internal_note": False, "created_at": "2026-10-03T00:00:00Z"}]},
        ]
        for detail in negatives:
            with self.subTest(detail=detail):
                self.assertFalse(mod.has_public_resolution_comment(detail))
        self.assertTrue(mod.has_public_resolution_comment({
            "status": "resolved",
            "status_logs": [{"to_status": "resolved", "created_at": "2026-10-02T00:00:00+00:00"}],
            "comments": [{"is_internal_note": False, "created_at": "2026-10-02T08:00:00+08:00"}],
        }))


if __name__ == "__main__":
    unittest.main()
