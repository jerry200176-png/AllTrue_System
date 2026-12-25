"""Allowlist builder and fail-closed validator for bug-legacy-production-probes public artifacts.

Public GitHub Actions artifacts and logs must never expose full deployment manifests,
internal operator IDs, case/student/class/comment database IDs, host paths, or raw
upstream error text. Only validated aggregate counts, fixed enum codes, the deployed
backend git SHA, and the workflow run URL may be emitted.
"""
from __future__ import annotations

import json
import re
from typing import Any

CANDIDATES: tuple[int, ...] = (94, 105, 114, 115, 116, 124, 126, 143, 174)
ALLOWED_HEALTH_STATUS = frozenset({"ok", "healthy", "degraded", "unhealthy"})
ALLOWED_BUG_STATUS = frozenset(
    {"open", "in_progress", "resolved", "closed", "declined", "wontfix", "duplicate", "unknown"}
)
ALLOWED_VERDICT = frozenset({"verified", "inconclusive"})

REASON_CODES: dict[str, str] = {
    "no_safe_repro_target": "No safe case-specific current-production reproduction target was available.",
    "verified_no_occurrence": "Current bounded calendar read returns no occurrence for the targeted legacy case.",
    "ambiguous_historical_target": "Ambiguous historical target; no evidence backfill.",
    "missing_public_resolution": "Public resolution comment was not present; verdict remains inconclusive.",
}

TOP_LEVEL_KEYS = frozenset(
    {
        "schema",
        "kind",
        "read_only",
        "production_backend_sha",
        "health_observed",
        "verified_at",
        "probe_run_url",
        "summary",
        "cases",
    }
)
SUMMARY_KEYS = frozenset({"total_candidates", "verified_count", "inconclusive_count"})
CASE_KEYS = frozenset(
    {"bug_id", "status", "has_public_resolution_comment", "verdict", "reason", "probe_summary"}
)
PROBE_SUMMARY_KEYS = frozenset(
    {"type", "health_only", "target_student_count", "target_class_count", "target_occurrence_count"}
)
FORBIDDEN_KEYS = frozenset(
    {
        "production",
        "verified_by",
        "user_id",
        "operator",
        "student_id",
        "student_ids",
        "target_class_ids",
        "class_ids",
        "public_resolution_comment_id",
        "comment_id",
        "access_token",
        "token",
        "host",
        "hostname",
        "path",
        "deploy_path",
    }
)
FORBIDDEN_SUBSTRINGS = (
    "/var/",
    "/home/",
    "/srv/",
    "/etc/",
    "ssh:",
    "Bearer ",
    "Traceback",
    "SQLSTATE",
)

SHA_RE = re.compile(r"^[0-9a-f]{7,40}$")
RUN_URL_RE = re.compile(
    r"^https://github\.com/[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+/actions/runs/[0-9]+$"
)
ISO_UTC_RE = re.compile(
    r"^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d+)?(?:\+00:00|Z)$"
)


def extract_production_backend_sha(manifest: Any) -> str:
    """Return only the validated git backend_sha from /deployment.json; discard all other fields."""
    if not isinstance(manifest, dict):
        raise ValueError("invalid deployment manifest")
    sha = manifest.get("backend_sha")
    if type(sha) is not str or not SHA_RE.fullmatch(sha):
        raise ValueError("invalid production backend_sha")
    return sha


def extract_health_status(payload: Any) -> str:
    """Return only an allowlisted health status string."""
    if not isinstance(payload, dict):
        raise ValueError("invalid health payload")
    status = payload.get("status")
    if type(status) is not str:
        raise ValueError("invalid health status")
    normalized = status.strip().lower()
    if normalized not in ALLOWED_HEALTH_STATUS:
        raise ValueError("unexpected health status")
    return normalized


def normalize_bug_status(raw_status: Any) -> str:
    if type(raw_status) is not str:
        return "unknown"
    normalized = raw_status.strip().lower()
    return normalized if normalized in ALLOWED_BUG_STATUS else "unknown"


def _require_nonneg_int(value: Any, name: str) -> int:
    if type(value) is not int or value < 0:
        raise ValueError(f"invalid {name}")
    return value


def build_case_record(
    *,
    bug_id: int,
    raw_status: Any,
    has_public_resolution_comment: bool,
    verdict: str,
    reason_code: str,
    probe_summary: dict[str, Any] | None = None,
) -> dict[str, Any]:
    if type(bug_id) is not int or bug_id not in CANDIDATES:
        raise ValueError("invalid bug_id")
    if type(has_public_resolution_comment) is not bool:
        raise ValueError("invalid has_public_resolution_comment")
    if type(verdict) is not str or verdict not in ALLOWED_VERDICT:
        raise ValueError("invalid verdict")
    if type(reason_code) is not str or reason_code not in REASON_CODES:
        raise ValueError("invalid reason_code")

    record: dict[str, Any] = {
        "bug_id": bug_id,
        "status": normalize_bug_status(raw_status),
        "has_public_resolution_comment": has_public_resolution_comment,
        "verdict": verdict,
        "reason": REASON_CODES[reason_code],
    }

    if probe_summary is not None:
        if not isinstance(probe_summary, dict):
            raise ValueError("invalid probe_summary")
        unknown_keys = set(probe_summary.keys()) - PROBE_SUMMARY_KEYS
        if unknown_keys:
            raise ValueError("disallowed probe_summary keys")
        ptype = probe_summary.get("type")
        health_only = probe_summary.get("health_only")
        if ptype != "targeted_current_production" or type(health_only) is not bool:
            raise ValueError("invalid probe_summary metadata")
        clean_probe: dict[str, Any] = {
            "type": ptype,
            "health_only": health_only,
            "target_student_count": _require_nonneg_int(
                probe_summary.get("target_student_count"), "target_student_count"
            ),
        }
        if "target_class_count" in probe_summary:
            clean_probe["target_class_count"] = _require_nonneg_int(
                probe_summary["target_class_count"], "target_class_count"
            )
        if "target_occurrence_count" in probe_summary:
            clean_probe["target_occurrence_count"] = _require_nonneg_int(
                probe_summary["target_occurrence_count"], "target_occurrence_count"
            )
        record["probe_summary"] = clean_probe

    return record


def build_public_artifact(
    *,
    deployment_manifest: Any,
    health_payload: Any,
    verified_at: str,
    probe_run_url: str,
    cases: list[dict[str, Any]],
) -> dict[str, Any]:
    if type(verified_at) is not str or not ISO_UTC_RE.fullmatch(verified_at):
        raise ValueError("invalid verified_at")
    if type(probe_run_url) is not str or not RUN_URL_RE.fullmatch(probe_run_url):
        raise ValueError("invalid probe_run_url")
    if not isinstance(cases, list) or len(cases) != len(CANDIDATES):
        raise ValueError("invalid cases length")

    seen_ids = tuple(c.get("bug_id") if isinstance(c, dict) else None for c in cases)
    if seen_ids != CANDIDATES:
        raise ValueError("cases must match exact CANDIDATES order")

    verified_count = sum(1 for c in cases if c.get("verdict") == "verified")
    inconclusive_count = len(cases) - verified_count

    artifact: dict[str, Any] = {
        "schema": 2,
        "kind": "bug_legacy_targeted_production_probe",
        "read_only": True,
        "production_backend_sha": extract_production_backend_sha(deployment_manifest),
        "health_observed": extract_health_status(health_payload),
        "verified_at": verified_at,
        "probe_run_url": probe_run_url,
        "summary": {
            "total_candidates": len(cases),
            "verified_count": verified_count,
            "inconclusive_count": inconclusive_count,
        },
        "cases": cases,
    }
    assert_public_artifact_safe(artifact)
    return artifact


def _walk_check(node: Any) -> None:
    if isinstance(node, dict):
        for key, value in node.items():
            if type(key) is not str or key in FORBIDDEN_KEYS:
                raise ValueError("forbidden key in public artifact")
            _walk_check(value)
    elif isinstance(node, list):
        for item in node:
            _walk_check(item)
    elif isinstance(node, str):
        for banned in FORBIDDEN_SUBSTRINGS:
            if banned in node:
                raise ValueError("forbidden substring in public artifact")
    elif node is None or type(node) in (int, bool):
        return
    else:
        raise ValueError("disallowed value type in public artifact")


def assert_public_artifact_safe(artifact: Any) -> None:
    """Fail closed if anything outside the strict public allowlist is present."""
    if not isinstance(artifact, dict):
        raise ValueError("artifact must be dict")
    if set(artifact.keys()) != TOP_LEVEL_KEYS:
        raise ValueError("unexpected top-level keys")
    if type(artifact["schema"]) is not int or artifact["schema"] != 2 or artifact["kind"] != "bug_legacy_targeted_production_probe":
        raise ValueError("unexpected artifact header")
    if artifact["read_only"] is not True:
        raise ValueError("read_only must be True")
    if type(artifact["production_backend_sha"]) is not str or not SHA_RE.fullmatch(
        artifact["production_backend_sha"]
    ):
        raise ValueError("invalid production_backend_sha")
    if artifact["health_observed"] not in ALLOWED_HEALTH_STATUS:
        raise ValueError("invalid health_observed")
    if type(artifact["verified_at"]) is not str or not ISO_UTC_RE.fullmatch(artifact["verified_at"]):
        raise ValueError("invalid verified_at")
    if type(artifact["probe_run_url"]) is not str or not RUN_URL_RE.fullmatch(artifact["probe_run_url"]):
        raise ValueError("invalid probe_run_url")

    summary = artifact["summary"]
    if not isinstance(summary, dict) or set(summary.keys()) != SUMMARY_KEYS:
        raise ValueError("invalid summary")
    total = _require_nonneg_int(summary["total_candidates"], "total_candidates")
    verified = _require_nonneg_int(summary["verified_count"], "verified_count")
    inconclusive = _require_nonneg_int(summary["inconclusive_count"], "inconclusive_count")
    if total != len(CANDIDATES) or verified + inconclusive != total:
        raise ValueError("inconsistent summary counts")

    cases = artifact["cases"]
    if not isinstance(cases, list) or len(cases) != len(CANDIDATES):
        raise ValueError("invalid cases")
    for idx, case in enumerate(cases):
        if not isinstance(case, dict):
            raise ValueError("invalid case entry")
        keys = set(case.keys())
        if not keys.issubset(CASE_KEYS):
            raise ValueError("disallowed case keys")
        if case.get("bug_id") != CANDIDATES[idx]:
            raise ValueError("unexpected case bug_id")
        if case.get("status") not in ALLOWED_BUG_STATUS:
            raise ValueError("unexpected case status")
        if type(case.get("has_public_resolution_comment")) is not bool:
            raise ValueError("unexpected has_public_resolution_comment")
        if case.get("verdict") not in ALLOWED_VERDICT:
            raise ValueError("unexpected case verdict")
        if case.get("reason") not in REASON_CODES.values():
            raise ValueError("unexpected case reason")
        if "probe_summary" in case:
            probe = case["probe_summary"]
            if not isinstance(probe, dict) or not set(probe.keys()).issubset(PROBE_SUMMARY_KEYS):
                raise ValueError("disallowed probe_summary keys")
            if probe.get("type") != "targeted_current_production" or type(probe.get("health_only")) is not bool:
                raise ValueError("invalid probe_summary metadata")
            for count_key in ("target_student_count", "target_class_count", "target_occurrence_count"):
                if count_key in probe:
                    _require_nonneg_int(probe[count_key], count_key)

    actual_verified = sum(1 for c in cases if c["verdict"] == "verified")
    if verified != actual_verified or inconclusive != total - actual_verified:
        raise ValueError("summary counts do not match cases")

    _walk_check(artifact)


def public_log_summary(artifact: dict[str, Any]) -> str:
    """Return a single allowlisted JSON summary line for public workflow stdout."""
    assert_public_artifact_safe(artifact)
    return json.dumps(
        {
            "kind": artifact["kind"],
            "production_backend_sha": artifact["production_backend_sha"],
            "verified": [c["bug_id"] for c in artifact["cases"] if c["verdict"] == "verified"],
            "inconclusive": [c["bug_id"] for c in artifact["cases"] if c["verdict"] != "verified"],
            "read_only": True,
        },
        ensure_ascii=False,
    )
