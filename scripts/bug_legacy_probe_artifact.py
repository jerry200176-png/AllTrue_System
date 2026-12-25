"""Aggregate-only allowlist probe runner and fail-closed validator for bug-legacy-production-probes.

Public GitHub Actions artifacts and logs must never expose full deployment manifests,
internal operator IDs, per-case bug/student/class/comment identifiers, host paths, or
raw upstream error text. Only validated aggregate counts, deployed backend git SHA,
allowlisted health status, UTC timestamp, and workflow run URL may be emitted.
"""
from __future__ import annotations

import json
import re
from typing import Any, Callable

CANDIDATES: tuple[int, ...] = (94, 105, 114, 115, 116, 124, 126, 143, 174)
ALLOWED_HEALTH_STATUS = frozenset({"ok", "healthy", "degraded", "unhealthy"})
ALLOWED_BUG_STATUS = frozenset(
    {"open", "in_progress", "resolved", "closed", "declined", "wontfix", "duplicate", "unknown"}
)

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
    }
)
SUMMARY_KEYS = frozenset(
    {
        "total_candidates",
        "resolved_status_count",
        "with_public_resolution_count",
        "verified_count",
        "inconclusive_count",
    }
)
FORBIDDEN_KEYS = frozenset(
    {
        "cases",
        "bug_id",
        "bug_ids",
        "verified",
        "inconclusive",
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


def has_public_resolution_comment(detail: Any) -> bool:
    """Return True when a bug detail dict contains a public comment at or after latest resolved log."""
    if not isinstance(detail, dict):
        raise ValueError("invalid bug detail")
    status_logs = detail.get("status_logs")
    comments = detail.get("comments")
    if status_logs is not None and not isinstance(status_logs, list):
        raise ValueError("invalid status_logs")
    if comments is not None and not isinstance(comments, list):
        raise ValueError("invalid comments")

    logs = [
        x for x in (status_logs or [])
        if isinstance(x, dict) and x.get("to_status") == "resolved"
    ]
    latest = max((x.get("created_at") or "" for x in logs if isinstance(x.get("created_at") or "", str)), default="")
    public_comments = [
        x for x in (comments or [])
        if isinstance(x, dict)
        and not x.get("is_internal_note")
        and isinstance(x.get("created_at") or "", str)
        and (x.get("created_at") or "") >= latest
    ]
    return bool(public_comments)


def evaluate_calendar_occurrences(dates_payload: Any, class_ids: list[int]) -> int:
    """Count occurrences strictly; fail closed on missing class key or missing/invalid lists.

    Never defaults missing keys or empty payloads to [] so broken API responses cannot
    produce a false zero-occurrence 'verified' verdict.
    """
    if not isinstance(dates_payload, dict):
        raise ValueError("invalid session dates payload")
    if not isinstance(class_ids, list) or not class_ids:
        raise ValueError("class_ids must be non-empty")

    total = 0
    for cid in class_ids:
        if type(cid) is not int or cid < 1:
            raise ValueError("invalid class_id")
        key = str(cid)
        if key not in dates_payload:
            raise ValueError("missing class_id entry in session dates")
        entry = dates_payload[key]
        if not isinstance(entry, dict):
            raise ValueError("invalid class session dates entry")
        if "materialized" not in entry or "projected" not in entry:
            raise ValueError("missing materialized or projected key")
        materialized = entry["materialized"]
        projected = entry["projected"]
        if not isinstance(materialized, list) or not isinstance(projected, list):
            raise ValueError("invalid materialized or projected list")
        total += len(materialized) + len(projected)
    return total


def _require_nonneg_int(value: Any, name: str) -> int:
    if type(value) is not int or value < 0:
        raise ValueError(f"invalid {name}")
    return value


def build_public_artifact(
    *,
    deployment_manifest: Any,
    health_payload: Any,
    verified_at: str,
    probe_run_url: str,
    resolved_status_count: int,
    with_public_resolution_count: int,
    verified_count: int,
    inconclusive_count: int,
) -> dict[str, Any]:
    if type(verified_at) is not str or not ISO_UTC_RE.fullmatch(verified_at):
        raise ValueError("invalid verified_at")
    if type(probe_run_url) is not str or not RUN_URL_RE.fullmatch(probe_run_url):
        raise ValueError("invalid probe_run_url")

    total = len(CANDIDATES)
    artifact: dict[str, Any] = {
        "schema": 3,
        "kind": "bug_legacy_targeted_production_probe",
        "read_only": True,
        "production_backend_sha": extract_production_backend_sha(deployment_manifest),
        "health_observed": extract_health_status(health_payload),
        "verified_at": verified_at,
        "probe_run_url": probe_run_url,
        "summary": {
            "total_candidates": total,
            "resolved_status_count": _require_nonneg_int(resolved_status_count, "resolved_status_count"),
            "with_public_resolution_count": _require_nonneg_int(
                with_public_resolution_count, "with_public_resolution_count"
            ),
            "verified_count": _require_nonneg_int(verified_count, "verified_count"),
            "inconclusive_count": _require_nonneg_int(inconclusive_count, "inconclusive_count"),
        },
    }
    assert_public_artifact_safe(artifact)
    return artifact


def run_probes(
    *,
    fetch_json: Callable[..., Any],
    probe_run_url: str,
    verified_at: str,
    has_student_input: bool = False,
) -> dict[str, Any]:
    """Execute bounded read-only aggregate probes; reject unauthorized student inputs."""
    if has_student_input is not False:
        raise ValueError("unauthorized student input rejected")

    deployment_manifest = fetch_json("/deployment.json", authenticated=False)
    health_payload = fetch_json("/api/v1/health", authenticated=True)

    resolved_count = 0
    public_comment_count = 0
    verified_count = 0
    inconclusive_count = 0

    for bug_id in CANDIDATES:
        detail = fetch_json(f"/api/v1/bugs/{bug_id}", authenticated=True)
        if not isinstance(detail, dict):
            raise ValueError("invalid bug detail response")
        if normalize_bug_status(detail.get("status")) == "resolved":
            resolved_count += 1
        if has_public_resolution_comment(detail):
            public_comment_count += 1
        # Controlled public verification uses no live student identifiers; all candidates stay inconclusive.
        inconclusive_count += 1

    return build_public_artifact(
        deployment_manifest=deployment_manifest,
        health_payload=health_payload,
        verified_at=verified_at,
        probe_run_url=probe_run_url,
        resolved_status_count=resolved_count,
        with_public_resolution_count=public_comment_count,
        verified_count=verified_count,
        inconclusive_count=inconclusive_count,
    )


def _walk_check(node: Any) -> None:
    if isinstance(node, dict):
        for key, value in node.items():
            if type(key) is not str or key in FORBIDDEN_KEYS:
                raise ValueError("forbidden key in public artifact")
            _walk_check(value)
    elif isinstance(node, list):
        raise ValueError("lists are not allowed in aggregate-only public artifact")
    elif isinstance(node, str):
        for banned in FORBIDDEN_SUBSTRINGS:
            if banned in node:
                raise ValueError("forbidden substring in public artifact")
    elif type(node) in (int, bool):
        return
    else:
        raise ValueError("disallowed value type in public artifact")


def assert_public_artifact_safe(artifact: Any) -> None:
    """Fail closed if anything outside the strict aggregate-only allowlist is present."""
    if not isinstance(artifact, dict):
        raise ValueError("artifact must be dict")
    if set(artifact.keys()) != TOP_LEVEL_KEYS:
        raise ValueError("unexpected top-level keys")
    if type(artifact["schema"]) is not int or artifact["schema"] != 3:
        raise ValueError("unexpected artifact schema")
    if artifact["kind"] != "bug_legacy_targeted_production_probe":
        raise ValueError("unexpected artifact kind")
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
    resolved = _require_nonneg_int(summary["resolved_status_count"], "resolved_status_count")
    with_comment = _require_nonneg_int(
        summary["with_public_resolution_count"], "with_public_resolution_count"
    )
    verified = _require_nonneg_int(summary["verified_count"], "verified_count")
    inconclusive = _require_nonneg_int(summary["inconclusive_count"], "inconclusive_count")

    if total != len(CANDIDATES):
        raise ValueError("unexpected total_candidates")
    if resolved > total or with_comment > total:
        raise ValueError("summary count exceeds total_candidates")
    if verified + inconclusive != total:
        raise ValueError("verified + inconclusive must equal total_candidates")

    _walk_check(artifact)


def public_log_summary(artifact: dict[str, Any]) -> str:
    """Return a single aggregate-only JSON summary line for public workflow stdout."""
    assert_public_artifact_safe(artifact)
    summary = artifact["summary"]
    return json.dumps(
        {
            "kind": artifact["kind"],
            "production_backend_sha": artifact["production_backend_sha"],
            "total_candidates": summary["total_candidates"],
            "verified_count": summary["verified_count"],
            "inconclusive_count": summary["inconclusive_count"],
            "read_only": True,
        },
        ensure_ascii=False,
    )
