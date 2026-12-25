"""Offline synthetic end-to-end and fail-closed tests for scripts/bug_legacy_probe_artifact.py.

Runs with zero host/network access. Verifies:
1. Full aggregate-only probe execution strips deployment manifest, host details, and case/operator IDs.
2. Unauthorized student inputs fail closed before querying case endpoints.
3. Missing calendar keys / missing materialized or projected lists fail closed (never fake 'verified').
4. Broken or non-dict upstream responses fail closed.
5. Artifact validator rejects per-case arrays, bug IDs, forbidden keys, forbidden substrings, and count mismatches.
"""
from __future__ import annotations

import copy
import json
import unittest

import bug_legacy_probe_artifact as mod


SYNTHETIC_MANIFEST = {
    "backend_sha": "085ce4e83a1b2c3d4e5f67890abcdef123456789",
    "frontend_sha": "abcdef1234567890",
    "hostname": "pi-internal.example.local",
    "deploy_path": "/var/www/alltrue/backend",
    "operator": "internal-admin-user",
    "extra_host_metadata": {"php": "8.3", "ip": "10.0.0.5"},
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
            "id": bug_id,
            "status": "resolved",
            "status_logs": [{"to_status": "resolved", "created_at": "2026-10-01T00:00:00Z"}],
            "comments": [
                {
                    "id": 99000 + bug_id,
                    "is_internal_note": False,
                    "created_at": "2026-10-02T00:00:00Z",
                    "body": "synthetic public resolution",
                }
            ],
            "reporter_name": "synthetic-private-name",
        }
    raise AssertionError(f"unexpected path: {path}")


class BugLegacyProbeArtifactTest(unittest.TestCase):
    def test_end_to_end_synthetic_run_emits_aggregate_only_artifact_and_log(self):
        artifact = mod.run_probes(
            fetch_json=_synthetic_fetch,
            probe_run_url=SYNTHETIC_RUN_URL,
            verified_at=SYNTHETIC_TIME,
            has_student_input=False,
        )
        serialized = json.dumps(artifact, ensure_ascii=False)
        summary_text = mod.public_log_summary(artifact)
        summary_line = json.loads(summary_text)

        self.assertEqual(artifact["schema"], 3)
        self.assertEqual(artifact["production_backend_sha"], SYNTHETIC_MANIFEST["backend_sha"])
        self.assertEqual(artifact["health_observed"], "ok")
        self.assertEqual(
            artifact["summary"],
            {
                "total_candidates": 9,
                "resolved_status_count": 9,
                "with_public_resolution_count": 9,
                "verified_count": 0,
                "inconclusive_count": 9,
            },
        )
        self.assertEqual(
            summary_line,
            {
                "kind": "bug_legacy_targeted_production_probe",
                "production_backend_sha": SYNTHETIC_MANIFEST["backend_sha"],
                "total_candidates": 9,
                "verified_count": 0,
                "inconclusive_count": 9,
                "read_only": True,
            },
        )

        # Neither artifact JSON nor stdout summary may contain host details, manifest fields,
        # per-case arrays, bug_ids, operator IDs, or reporter names.
        combined = serialized + "\n" + summary_text
        for forbidden in (
            "pi-internal",
            "/var/www",
            "internal-admin-user",
            "10.0.0.5",
            "extra_host_metadata",
            "synthetic-private-name",
            "verified_by",
            "target_class_ids",
            "public_resolution_comment_id",
            '"production"',
            '"cases"',
            '"bug_id"',
            "114",
            "126",
            "99114",
        ):
            self.assertNotIn(forbidden, combined)

    def test_unauthorized_student_input_fails_closed_before_fetching(self):
        called = []

        def fail_if_called(path: str, authenticated: bool = True):
            called.append(path)
            return {}

        for bad_flag in (True, "114", 1, None):
            with self.subTest(bad_flag=bad_flag):
                with self.assertRaises(ValueError):
                    mod.run_probes(
                        fetch_json=fail_if_called,
                        probe_run_url=SYNTHETIC_RUN_URL,
                        verified_at=SYNTHETIC_TIME,
                        has_student_input=bad_flag,  # type: ignore[arg-type]
                    )
        self.assertEqual(called, [])

    def test_evaluate_calendar_occurrences_rejects_missing_keys_and_empty_defaults(self):
        # Valid explicit empty lists return 0
        self.assertEqual(
            mod.evaluate_calendar_occurrences(
                {"101": {"materialized": [], "projected": []}},
                [101],
            ),
            0,
        )
        self.assertEqual(
            mod.evaluate_calendar_occurrences(
                {"101": {"materialized": ["2026-07-01"], "projected": ["2026-07-08"]}},
                [101],
            ),
            2,
        )

        # Missing dates/key/lists/non-dict MUST fail closed (never fake 0 / verified)
        bad_cases = [
            (None, [101]),
            ([], [101]),
            ({}, [101]),  # missing class key "101"
            ({"999": {"materialized": [], "projected": []}}, [101]),  # wrong key
            ({"101": {}}, [101]),  # missing materialized & projected
            ({"101": {"materialized": []}}, [101]),  # missing projected
            ({"101": {"projected": []}}, [101]),  # missing materialized
            ({"101": {"materialized": None, "projected": []}}, [101]),  # None list
            ({"101": {"materialized": [], "projected": "none"}}, [101]),  # non-list
            ({"101": {"materialized": [], "projected": []}}, []),  # empty class_ids
            ({"101": {"materialized": [], "projected": []}}, [True]),  # bool class_id
            ({"101": {"materialized": [], "projected": []}}, [0]),  # non-positive class_id
        ]
        for payload, cids in bad_cases:
            with self.subTest(payload=payload, cids=cids):
                with self.assertRaises(ValueError):
                    mod.evaluate_calendar_occurrences(payload, cids)

    def test_run_probes_fails_closed_on_malformed_bug_detail(self):
        def broken_fetch(path: str, authenticated: bool = True):
            if path == "/deployment.json":
                return SYNTHETIC_MANIFEST
            if path == "/api/v1/health":
                return SYNTHETIC_HEALTH
            return "not-a-dict"

        with self.assertRaises(ValueError):
            mod.run_probes(
                fetch_json=broken_fetch,
                probe_run_url=SYNTHETIC_RUN_URL,
                verified_at=SYNTHETIC_TIME,
                has_student_input=False,
            )

    def test_extract_production_backend_sha_and_health_fail_closed(self):
        for bad in (None, [], "abc1234", {}, {"backend_sha": ""}, {"backend_sha": "not-a-sha!"}, {"backend_sha": "12345"}):
            with self.subTest(bad_sha=bad):
                with self.assertRaises(ValueError):
                    mod.extract_production_backend_sha(bad)

        for bad in (None, [], "ok", {}, {"status": ""}, {"status": "SQLSTATE error"}, {"status": 200}):
            with self.subTest(bad_health=bad):
                with self.assertRaises(ValueError):
                    mod.extract_health_status(bad)

    def test_assert_public_artifact_safe_rejects_cases_lists_ids_and_tampering(self):
        base = mod.run_probes(
            fetch_json=_synthetic_fetch,
            probe_run_url=SYNTHETIC_RUN_URL,
            verified_at=SYNTHETIC_TIME,
            has_student_input=False,
        )

        # Adding per-case array fails closed
        with_cases = copy.deepcopy(base)
        with_cases["cases"] = [{"bug_id": 114}]
        with self.assertRaises(ValueError):
            mod.assert_public_artifact_safe(with_cases)

        # Adding verified_by fails closed
        with_operator = copy.deepcopy(base)
        with_operator["verified_by"] = 42
        with self.assertRaises(ValueError):
            mod.assert_public_artifact_safe(with_operator)

        # Adding full production manifest fails closed
        with_manifest = copy.deepcopy(base)
        with_manifest["production"] = SYNTHETIC_MANIFEST
        with self.assertRaises(ValueError):
            mod.assert_public_artifact_safe(with_manifest)

        # Tampering with summary counts fails closed
        bad_summary = copy.deepcopy(base)
        bad_summary["summary"]["verified_count"] = 2
        bad_summary["summary"]["inconclusive_count"] = 8
        with self.assertRaises(ValueError):
            mod.assert_public_artifact_safe(bad_summary)

        # Tampering with run URL fails closed
        bad_url = copy.deepcopy(base)
        bad_url["probe_run_url"] = "https://evil.example/actions/runs/1"
        with self.assertRaises(ValueError):
            mod.assert_public_artifact_safe(bad_url)

        # Float schema fails closed
        bad_schema = copy.deepcopy(base)
        bad_schema["schema"] = 3.0
        with self.assertRaises(ValueError):
            mod.assert_public_artifact_safe(bad_schema)


if __name__ == "__main__":
    unittest.main()
