"""Rebuild the optional public artifact from known, bounded aggregate fields only."""
import json
import math
import os
import re
import sys
from datetime import datetime, timedelta
from pathlib import Path

from capacity_log_aggregate import (
    DEFAULT_MAX_OUTPUT_BYTES, DEFAULT_MAX_RECORDS, LOCAL_TZ, METHODS,
    SAFE_EXACT_ROUTES, SAFE_ID_ROUTES, SAFE_STUDENT_CLASS_ACTIONS, parse_window,
)

ROUTES = set(SAFE_EXACT_ROUTES.values()) | set(SAFE_ID_ROUTES.values())
ROUTES.update(SAFE_STUDENT_CLASS_ACTIONS.values())
ROUTES.add("OTHER")
SAFETY = dict(raw_logs_emitted=False, query_strings_emitted=False, identifiers_emitted=False,
              safe_route_templates_only=True, source_file_contents_emitted=False)
LATENCIES = ("total_duration_ms", "mean_duration_ms", "p50_ms", "p95_ms", "p99_ms")
THRESHOLDS = ("over_2s", "over_5s", "over_10s", "over_20s")


def require(ok):
    if not ok:
        raise ValueError("invalid aggregate")


def unique(pairs):
    result = {}
    for key, value in pairs:
        require(key not in result)
        result[key] = value
    return result


def count(value):
    require(type(value) is int and 0 <= value <= DEFAULT_MAX_RECORDS)
    return value


def number(value):
    if value is not None:
        require(type(value) in (int, float) and math.isfinite(value) and 0 <= value < 1e15)
    return value


def statuses(row):
    result = {}
    for code, n in row["status"].items():
        require(re.fullmatch("[1-5][0-9]{2}", code))
        result[code] = count(n)
    require(sum(result.values()) == count(row["request_count"]))
    return result


def latency(row):
    return {name: number(row[name]) for name in LATENCIES}


def daily(rows, days):
    result = []
    seen = set()
    for row in rows:
        day = row["date"]
        require(day in days and day not in seen)
        seen.add(day)
        result.append({"date": day, "p95_ms": number(row["p95_ms"]),
                       **{k: count(row[k]) for k in ("count", "success_count", "failed_count", *THRESHOLDS)}})
    return result


def route(row, perf, days):
    method, template = row["method"], row["route"]
    require(method in METHODS and template in ROUTES)
    result = dict(method=method, route=template, request_count=count(row["request_count"]),
                  rps=number(row["rps"]))
    if perf:
        result.update(latency(row), status=statuses(row), daily=daily(row["daily"], days),
                      failure_ratio=number(row["failure_ratio"]),
                      sample_note="low_sample_n<20" if result["request_count"] < 20 else "descriptive_only")
        for outcome in ("success", "failed"):
            part = row[outcome]
            result[outcome] = dict(latency(part), count=count(part["count"]))
        require(result["success"]["count"] + result["failed"]["count"] == result["request_count"])
        result["thresholds"] = {
            k: dict(count=count(row["thresholds"][k]["count"]), ratio=number(row["thresholds"][k]["ratio"]))
            for k in THRESHOLDS
        }
    return result


def section(raw, perf, days):
    seen = set(raw["observed_record_days"])
    require(seen <= days)
    hours = raw["hourly_count"]
    require(all(key[:10] in days and re.fullmatch("T(?:[01][0-9]|2[0-3]):00:00[+]0800", key[10:])
                for key in hours))
    result = dict(request_count=count(raw["request_count"]), status=statuses(raw), rps=number(raw["rps"]),
                  routes=[route(row, perf, days) for row in raw["routes"]],
                  hourly_count={key: count(n) for key, n in hours.items()}, observed_record_days=sorted(seen),
                  coverage=dict(window_days=sorted(days), observed_record_days=sorted(seen),
                                days_without_observed_records=sorted(days - seen)),
                  source_count=len(raw["files"]), unreadable_count=len(raw["unreadable_files"]),
                  access_denied_count=len(raw["permission_denied_files"]),
                  records_out_of_window=count(raw["records_out_of_window"]))
    if perf:
        result.update(daily=daily(raw["daily"], days), duplicate_events_removed=count(raw["duplicate_events_removed"]),
                      records_without_trace_id=count(raw["records_without_trace_id"]),
                      rps_denominator_seconds=number(raw["rps_denominator_seconds"]), family_reconciliation=[])
        for row in raw["family_reconciliation"]:
            require(row["family"] in {method + " /api/v1/student-classes" for method in METHODS})
            result["family_reconciliation"].append({
                "family": row["family"],
                **{k: count(row[k]) for k in ("family_count", "known_template_count", "family_other_count",
                                            "reconciled_count", "difference")},
            })
    else:
        result.update(five_xx=count(raw["five_xx"]), timeout_like_status=count(raw["timeout_like_status"]),
                      parse_errors=count(raw["parse_errors"]), end_to_end_latency_available=False)
    return result


def project(raw):
    require(raw["schema"] == "alltrue.capacity-baseline.v1")
    require(all(raw["safety"][key] is value for key, value in SAFETY.items()))
    state = raw["collection_status"]
    require(state in ("complete", "partial", "unavailable"))
    generated = datetime.fromisoformat(raw["generated_at"])
    require(generated.utcoffset() == timedelta(hours=8))
    window = parse_window(os.getenv("CAPACITY_WINDOW_END") or generated.isoformat(), 7)
    for key, value in (("start", window.start), ("end", window.end)):
        require(raw["window"][key] == value.isoformat())
    sha, stamp = os.environ["RUNTIME_SHA_OBSERVED"], os.environ["RUNTIME_OBSERVED_AT"]
    require(re.fullmatch("UNKNOWN|[0-9a-f]{40}", sha))
    require(raw["runtime"]["runtime_sha_observed"] == sha and raw["runtime"]["runtime_observed_at"] == stamp)
    runtime = dict(runtime_sha_observed=sha, runtime_observed_at=datetime.fromisoformat(stamp).isoformat(),
                   historical_version_attribution="UNKNOWN")
    limits = dict(max_seconds=55, max_decompressed_bytes_total=134217728, max_line_bytes=65536,
                  max_records_total=DEFAULT_MAX_RECORDS, max_output_bytes=DEFAULT_MAX_OUTPUT_BYTES)
    require(all(raw["limits"][key] == value for key, value in limits.items()))
    read = raw["read"]
    stats = {}
    for key in ("truncated", "timeout", "memory_limit_hit"):
        require(type(read[key]) is bool)
        stats[key] = read[key]
    for key in ("decompressed_bytes", "compressed_file_bytes_metadata_total",
                "records_seen", "parse_errors", "line_too_long"):
        require(type(read[key]) is int and 0 <= read[key] < 2**53)
        stats[key] = read[key]
    require(read["records_seen"] <= DEFAULT_MAX_RECORDS and read["decompressed_bytes"] <= 134217728)
    trimmed = raw.get("output_truncated", False)
    require(type(trimmed) is bool)
    if state == "complete":
        require(not (stats["truncated"] or stats["timeout"] or stats["memory_limit_hit"]))
    days = window.expected_days
    return dict(schema="alltrue.capacity-baseline.v1", collection_status=state, safety=SAFETY,
                generated_at=generated.astimezone(LOCAL_TZ).isoformat(), runtime=runtime, limits=limits, read=stats,
                output_truncated=trimmed, window=dict(timezone="Asia/Taipei", complete_days=sorted(days),
                start=window.start.isoformat(), end=window.end.isoformat()),
                perf=section(raw["perf"], True, days), apache_access=section(raw["apache_access"], False, days))


def publish(path):
    with path.open("rb") as source:
        data = source.read(DEFAULT_MAX_OUTPUT_BYTES + 1)
    require(0 < len(data) <= DEFAULT_MAX_OUTPUT_BYTES)
    result = project(json.loads(data, object_pairs_hook=unique, parse_constant=lambda _: require(False)))
    encoded = json.dumps(result, allow_nan=False, separators=(",", ":")).encode()
    require(len(encoded) <= DEFAULT_MAX_OUTPUT_BYTES)
    # Never rename, log, or upload the remote JSON, even if every check passes.
    with path.with_name("capacity-baseline.json").open("xb") as target:
        target.write(encoded)
    if result["collection_status"] != "complete" or result["output_truncated"]:
        print("::warning::Capacity evidence is incomplete")
    print("Capacity aggregate validated")


if __name__ == "__main__":
    try:
        publish(Path(sys.argv[1]))
    except Exception:
        sys.exit("::error::Capacity evidence unavailable or invalid")
