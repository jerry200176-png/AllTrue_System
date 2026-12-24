"""Choose the Taipei observation date and format an aggregate-only Actions result."""

import argparse
import json
from datetime import date, datetime, time, timedelta
from pathlib import Path
from zoneinfo import ZoneInfo


def teaching_date(created_at: str) -> date:
    created = datetime.fromisoformat(created_at.replace("Z", "+00:00"))
    if created.tzinfo is None:
        raise ValueError("Run creation time must include a timezone")
    local = created.astimezone(ZoneInfo("Asia/Taipei"))
    # The daily trigger is 22:00 Taipei. Anchor retries to the original run.
    return local.date() if local.time() >= time(22) else local.date() - timedelta(days=1)


def report(expected: date, response: dict) -> str:
    day = response.get("business_day")
    if not isinstance(day, dict) or day.get("date") != expected.isoformat():
        raise ValueError("No business observations for the requested date")
    fields = {"lessons": "lessons_written", "bills": "bills_created", "sign_ins": "sign_ins"}
    if any(type(day.get(key)) is not int or day[key] < 0 for key in fields.values()):
        raise ValueError("Incomplete business observations")
    red = expected.weekday() < 5 and day["lessons_written"] == 0
    status = "no nonempty lesson records last updated on this weekday" if red else "ok"
    flags = ", ".join(f"{label}={'yes' if day[key] else 'no'}" for label, key in fields.items())
    return f"{int(red)}|{expected} Asia/Taipei: {status} ({flags})"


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
        print(teaching_date(args.created_at) if args.command == "date" else report(args.day, json.loads(args.file.read_text())))
    except Exception:
        raise SystemExit("business health input was not usable") from None
