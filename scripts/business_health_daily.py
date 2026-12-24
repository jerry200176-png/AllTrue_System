"""Choose the Taipei observation date and format an aggregate-only Actions result."""

import argparse
import json
from datetime import date, datetime, time, timedelta, timezone
from pathlib import Path
from zoneinfo import ZoneInfo

MAX_AGE = timedelta(hours=26)
CLOCK_SKEW = timedelta(minutes=10)
# Known condition keys -> enforced. Only these keys can ever be printed.
REGISTRY = json.loads(Path(__file__).with_name("nightly_bug_conditions.json").read_text())["conditions"]


def teaching_date(created_at: str) -> date:
    created = datetime.fromisoformat(created_at.replace("Z", "+00:00"))
    if created.tzinfo is None:
        raise ValueError("Run creation time must include a timezone")
    local = created.astimezone(ZoneInfo("Asia/Taipei"))
    # The daily trigger is 22:00 Taipei. Anchor retries to the original run.
    return local.date() if local.time() >= time(22) else local.date() - timedelta(days=1)


def nightly_checks(block: object, now: datetime) -> tuple[bool, str]:
    """#6591: (red, fixed sentence). Only condition keys and numbers reach the public log; anything unusable is red."""
    if not isinstance(block, dict) or block.get("status") != "available":
        return True, "nightly checks: result unavailable"
    malformed = True, "nightly checks: result malformed"
    rows = block.get("conditions")
    try:
        produced = datetime.fromisoformat(block["produced_at"].replace("Z", "+00:00"))
        age = now - produced  # a time without a timezone raises here
    except (KeyError, AttributeError, TypeError, ValueError):
        return malformed
    if age < -CLOCK_SKEW or not isinstance(rows, list):
        return malformed
    counts = {}
    for row in rows:
        if not isinstance(row, dict) or "count" not in row:
            return malformed
        key, count = row.get("key"), row["count"]
        if not isinstance(key, str) or key not in REGISTRY or key in counts or row.get("enforced") is not REGISTRY[key]:
            return malformed
        if count is not None and (type(count) is not int or count < 0):
            return malformed
        counts[key] = count
    if not counts:
        return malformed
    if age > MAX_AGE:
        return True, "nightly checks: result older than 26 hours"
    # A key the reply lacks counts as unmeasured: red when enforced. An open one only happens while main is ahead of the release.
    enforced = [key for key, on in REGISTRY.items() if on]
    bad = [f"{key}={'unmeasured' if counts.get(key) is None else counts[key]}" for key in enforced if counts.get(key) != 0]
    if bad:
        return True, f"nightly checks: enforced above zero or unmeasured ({', '.join(bad)})"
    unmeasured = sum(counts.get(key) is None for key in REGISTRY)
    return False, f"nightly checks: ok ({len(enforced)} enforced at zero, {unmeasured} open unmeasured)"


def report(expected: date, response: dict, now: datetime) -> str:
    day = response.get("business_day")
    if not isinstance(day, dict) or day.get("date") != expected.isoformat():
        raise ValueError("No business observations for the requested date")
    fields = {"lessons": "lessons_written", "bills": "bills_created", "sign_ins": "sign_ins"}
    if any(type(day.get(key)) is not int or day[key] < 0 for key in fields.values()):
        raise ValueError("Incomplete business observations")
    red = expected.weekday() < 5 and day["lessons_written"] == 0
    status = "no nonempty lesson records last updated on this weekday" if red else "ok"
    flags = ", ".join(f"{label}={'yes' if day[key] else 'no'}" for label, key in fields.items())
    nightly_red, nightly = nightly_checks(response.get("nightly_checks"), now)
    return f"{int(red or nightly_red)}|{expected} Asia/Taipei: {status} ({flags}); {nightly}"


if __name__ == "__main__":
    parser = argparse.ArgumentParser(description=__doc__)
    commands = parser.add_subparsers(dest="command", required=True)
    commands.add_parser("date").add_argument("created_at")
    summary = commands.add_parser("summary")
    summary.add_argument("day", type=date.fromisoformat)
    summary.add_argument("file", type=Path)
    args = parser.parse_args()
    # Public Actions log: a bad reply must fail with one fixed line, never a traceback or the reply itself.
    try:
        print(teaching_date(args.created_at) if args.command == "date" else report(args.day, json.loads(args.file.read_text()), datetime.now(timezone.utc)))
    except Exception:
        raise SystemExit("business health input was not usable") from None
