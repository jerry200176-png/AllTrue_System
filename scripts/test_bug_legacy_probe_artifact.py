"""Offline synthetic fail-closed tests for scripts/bug_legacy_probe_artifact.py (no host/network access)."""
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


def _build_synthetic_cases() -> list[dict]:
    cases = []
    for bug_id in mod.CANDIDATES:
        if bug_id == 114:
            cases.append(
                mod.build_case_record(
                    bug_id=bug_id,
                    raw_status="resolved",
                    has_public_resolution_comment=True,
                    verdict="verified",
                    reason_code="verified_no_occurrence",
                    probe_summary={
                        "type": "targeted_current_production",
                        "health_only": False,
                        "target_student_count": 1,
                        "target_class_count": 2,
                        "target_occurrence_count": 0,
                    },
                )
            )
        elif bug_id == 126:
            cases.append(
                mod.build_case_record(
                    bug_id=bug_id,
                    raw_status="resolved",
                    has_public_resolution_comment=True,
                    verdict="inconclusive",
                    reason_code="ambiguous_historical_target",
                    probe_summary={
                        "type": "targeted_current_production",
                        "health_only": False,
                        "target_student_count": 0,
                    },
                )
            )
        else:
            cases.append(
                mod.build_case_record(
                    bug_id=bug_id,
                    raw_status="resolved",
                    has_public_resolution_comment=False,
                    verdict="inconclusive",
                    reason_code="no_safe_repro_target",
                )
            )
    return cases


class BugLegacyProbeArtifactTest(unittest.TestCase):
    def test_synthetic_artifact_strips_full_manifest_host_details_and_ids(self):
        artifact = mod.build_public_artifact(
            deployment_manifest=SYNTHETIC_MANIFEST,
            health_payload=SYNTHETIC_HEALTH,
            verified_at=SYNTHETIC_TIME,
            probe_run_url=SYNTHETIC_RUN_URL,
            cases=_build_synthetic_cases(),
        )
        serialized = json.dumps(artifact, ensure_ascii=False)

        self.assertEqual(artifact["schema"], 2)
        self.assertEqual(artifact["production_backend_sha"], SYNTHETIC_MANIFEST["backend_sha"])
        self.assertEqual(artifact["health_observed"], "ok")
        self.assertEqual(
            artifact["summary"],
            {"total_candidates": 9, "verified_count": 1, "inconclusive_count": 8},
        )
        for forbidden in (
            "pi-internal",
            "/var/www",
            "internal-admin-user",
            "10.0.0.5",
            "extra_host_metadata",
            "verified_by",
            "target_class_ids",
            "public_resolution_comment_id",
            "\"production\"",
        ):
            self.assertNotIn(forbidden, serialized)

        summary_line = json.loads(mod.public_log_summary(artifact))
        self.assertEqual(summary_line["verified"], [114])
        self.assertEqual(len(summary_line["inconclusive"]), 8)
        self.assertTrue(summary_line["read_only"])

    def test_extract_production_backend_sha_fails_closed(self):
        for bad in (None, [], "abc1234", {}, {"backend_sha": ""}, {"backend_sha": "not-a-sha!"}, {"backend_sha": "12345"}):
            with self.subTest(bad=bad):
                with self.assertRaises(ValueError):
                    mod.extract_production_backend_sha(bad)

    def test_extract_health_status_fails_closed(self):
        for bad in (None, [], "ok", {}, {"status": ""}, {"status": "SQLSTATE error"}, {"status": 200}):
            with self.subTest(bad=bad):
                with self.assertRaises(ValueError):
                    mod.extract_health_status(bad)

    def test_disallowed_case_or_probe_keys_fail_closed(self):
        with self.assertRaises(ValueError):
            mod.build_case_record(
                bug_id=114,
                raw_status="resolved",
                has_public_resolution_comment=True,
                verdict="verified",
                reason_code="verified_no_occurrence",
                probe_summary={
                    "type": "targeted_current_production",
                    "health_only": False,
                    "target_student_count": 1,
                    "target_class_ids": [9001],
                },
            )

        with self.assertRaises(ValueError):
            mod.build_case_record(
                bug_id=114,
                raw_status="resolved",
                has_public_resolution_comment=True,
                verdict="verified",
                reason_code="raw_unlisted_reason",
            )

    def test_assert_public_artifact_safe_rejects_leaked_fields_and_paths(self):
        base = mod.build_public_artifact(
            deployment_manifest=SYNTHETIC_MANIFEST,
            health_payload=SYNTHETIC_HEALTH,
            verified_at=SYNTHETIC_TIME,
            probe_run_url=SYNTHETIC_RUN_URL,
            cases=_build_synthetic_cases(),
        )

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

        # Adding public_resolution_comment_id inside a case fails closed
        with_comment_id = copy.deepcopy(base)
        with_comment_id["cases"][0]["public_resolution_comment_id"] = 777
        with self.assertRaises(ValueError):
            mod.assert_public_artifact_safe(with_comment_id)

        # Tampering with reason to leak a host path fails closed
        with_path = copy.deepcopy(base)
        with_path["cases"][0]["reason"] = "error in /var/www/backend"
        with self.assertRaises(ValueError):
            mod.assert_public_artifact_safe(with_path)

        # Tampering with run URL fails closed
        bad_url = copy.deepcopy(base)
        bad_url["probe_run_url"] = "https://evil.example/actions/runs/1"
        with self.assertRaises(ValueError):
            mod.assert_public_artifact_safe(bad_url)

        # Tampering with summary counts vs cases fails closed
        bad_summary = copy.deepcopy(base)
        bad_summary["summary"]["verified_count"] = 2
        bad_summary["summary"]["inconclusive_count"] = 7
        with self.assertRaises(ValueError):
            mod.assert_public_artifact_safe(bad_summary)

        # Non-int schema fails closed (e.g. float 2.0)
        bad_schema = copy.deepcopy(base)
        bad_schema["schema"] = 2.0
        with self.assertRaises(ValueError):
            mod.assert_public_artifact_safe(bad_schema)

    def test_unknown_bug_status_normalizes_safely(self):
        rec = mod.build_case_record(
            bug_id=94,
            raw_status="arbitrary raw text /var/www",
            has_public_resolution_comment=False,
            verdict="inconclusive",
            reason_code="no_safe_repro_target",
        )
        self.assertEqual(rec["status"], "unknown")


if __name__ == "__main__":
    unittest.main()
