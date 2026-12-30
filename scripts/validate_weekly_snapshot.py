"""Allow only the v1 statistics and IDs before publishing a weekly artifact."""
import json
import math
from datetime import datetime, timedelta, timezone
from pathlib import Path
import re
import sys

OPEN = ("new", "triaged", "in_progress")
AGE = ("lt7", "d7_30", "gt30")
LEVELS = ("p0", "p1", "p2", "p3")
EVENTS = ("new", "resolved", "closed", "reopened", "sla_overdue")


def require(ok):
    if not ok:
        raise ValueError("invalid weekly snapshot")


def unique_object(items):
    result = dict(items)
    require(len(items) == len(result))
    return result


def keys(obj, *names):
    require(type(obj) is dict and set(obj) == set(names))


def integer(n, minimum=0):
    return type(n) is int and minimum <= n <= 2**63 - 1


def ids(items):
    require(type(items) is list and all(integer(n, 1) for n in items))
    require(len(items) == len(set(items)))
    return set(items)


def validate(data, now):
    keys(data, "schema_version", "generated_at", "timezone", "read_only", "pii_redacted", "source",
         "status_counts", "weekly", "open_backlog", "triage_sla")
    require(data["schema_version"] == "bug-sla-weekly-v1" and data["timezone"] == "Asia/Taipei")
    require(data["read_only"] is True and data["pii_redacted"] is True)
    require(data["source"] == "production:bug_reports+bug_report_status_logs")
    stamp = data["generated_at"]
    require(re.fullmatch(r"[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2}\+08:00", stamp))
    require(timedelta(0) <= now - datetime.fromisoformat(stamp) <= timedelta(hours=1))

    counts = data["status_counts"]
    keys(counts, *OPEN, "resolved", "closed")
    require(all(integer(n) for n in counts.values()))
    backlog = data["open_backlog"]
    keys(backlog, "total", "by_status", "oldest_age_hours", "age_basis", "missing_triaged_at")
    keys(backlog["by_status"], *OPEN)
    require(all(integer(n) and n == counts[k] for k, n in backlog["by_status"].items()))
    require(integer(backlog["total"]) and backlog["total"] == sum(backlog["by_status"].values()))
    require(integer(backlog["missing_triaged_at"]) and
            backlog["missing_triaged_at"] <= counts["triaged"] + counts["in_progress"])
    require(backlog["age_basis"] == dict(new="created_at_until_triaged", triaged="first_status_log_to_triaged",
                                        in_progress="first_status_log_to_triaged"))
    keys(backlog["oldest_age_hours"], *OPEN)
    for hours in backlog["oldest_age_hours"].values():
        require(hours is None or (type(hours) in (int, float) and math.isfinite(hours) and hours >= 0))

    weekly = data["weekly"]
    reminder_key = "closed_course_in_reminders"
    require(type(weekly) is dict)
    keys(weekly, *EVENTS, "open_by_age", "logged_not_done", *([reminder_key] if reminder_key in weekly else []))
    if reminder_key in weekly:
        days = weekly[reminder_key]
        require(type(days) is list and len(days) == 7)
        for day in days:
            if day is None:
                continue
            keys(day, "count", "complete")
            count = day["count"]
            require(type(day["complete"]) is bool)
            if day["complete"]:
                require(integer(count))
            else:
                require(count is None or integer(count, 1))
    for event in EVENTS:
        ids(weekly[event])
    ages = weekly["open_by_age"]
    keys(ages, *AGE)
    for bucket in AGE:
        require(type(ages[bucket]) is list)
    opened = ids([n for bucket in AGE for n in ages[bucket]])
    require(len(opened) == backlog["total"] and set(weekly["sla_overdue"]) <= opened)
    pairs = weekly["logged_not_done"]
    require(type(pairs) is list)
    require(all(type(pair) is list and len(pair) == 2 and integer(pair[1]) for pair in pairs))
    ids([pair[0] for pair in pairs])

    sla = data["triage_sla"]
    keys(sla, "targets_hours", "severity_to_tier", "open_breaches", "open_breach_total")
    require(sla["targets_hours"] == dict(p0=4, p1=24, p2=168))
    require(all(integer(v) for v in sla["targets_hours"].values()))
    require(sla["severity_to_tier"] == dict(critical="p0", high="p1", medium="p2", low="p3"))
    keys(sla["open_breaches"], *LEVELS)
    require(all(integer(n) for n in sla["open_breaches"].values()))
    require(integer(sla["open_breach_total"]) and sla["open_breach_total"] ==
            sum(sla["open_breaches"].values()) == len(weekly["sla_overdue"]) <= counts["new"])


def main():
    # Do not quote remote data or parser diagnostics on a public runner.
    try:
        data = json.load(sys.stdin, object_pairs_hook=unique_object)
        validate(data, datetime.now(timezone.utc))
        encoded = json.dumps(data, allow_nan=False, indent=2)
    except (ValueError, TypeError, RecursionError, OverflowError):
        raise SystemExit("weekly snapshot invalid or stale, upload blocked") from None
    Path("out/bug-sla-weekly.json").write_text(encoded + "\n", encoding="utf-8")


if __name__ == "__main__":
    main()
