import json
import subprocess
import sys
import tempfile
import unittest
from datetime import date, datetime, timedelta, timezone
from pathlib import Path

from business_health_daily import nightly_checks, report, teaching_date

NOW = datetime(2026, 11, 27, 14, tzinfo=timezone.utc)


def nightly(count=0, now=NOW, age=timedelta(hours=18), **extra):
    rows = [{"key": "fixed_bug", "count": count, "enforced": True}, {"key": "open_bug", "count": 5, "enforced": False}]
    return {"status": "available", "produced_at": (now - age).isoformat(), "conditions": rows, **extra}


class BusinessHealthDailyTest(unittest.TestCase):
    def test_friday_run_delivered_after_midnight_still_probes_friday(self):
        friday = date(2026, 11, 27)
        self.assertEqual(teaching_date("2026-11-27T14:00:00Z"), friday)
        self.assertEqual(teaching_date("2026-11-27T22:45:00Z"), friday)
        self.assertEqual(teaching_date("2026-11-28T14:00:00Z"), date(2026, 11, 28))

    def test_alert_uses_the_sampled_day_and_publishes_only_presence(self):
        sample = {"date": "2026-11-27", "lessons_written": 0, "bills_created": 73, "sign_ins": 0}
        self.assertEqual(report(date(2026, 11, 27), {"business_day": sample, "nightly_checks": nightly()}, NOW),
                         "1|2026-11-27 Asia/Taipei: no nonempty lesson records last updated on this weekday (lessons=no, bills=yes, sign_ins=no); nightly checks: ok (1 enforced at zero)")
        sample["date"] = "2026-11-28"
        self.assertTrue(report(date(2026, 11, 28), {"business_day": sample, "nightly_checks": nightly()}, NOW).startswith("0|"))

    def test_missing_mismatched_or_invalid_observations_cannot_count_as_zero(self):
        expected = date(2026, 11, 27)
        for data in [{}, {"date": "2026-11-28"}, {"date": str(expected)},
                     {"date": str(expected), "lessons_written": False, "bills_created": 0, "sign_ins": 0}]:
            with self.subTest(data=data), self.assertRaises(ValueError):
                report(expected, {"business_day": data, "nightly_checks": nightly()}, NOW)

    def test_a_bad_reply_fails_with_one_fixed_line_and_no_traceback_or_reply_text(self):
        script = Path(__file__).with_name("business_health_daily.py")
        good = {"date": "2026-11-27", "lessons_written": 1, "bills_created": 0, "sign_ins": 0}
        replies = ["<html>SECRET-PATH /srv/x</html>", "[1, 2]", json.dumps({"business_day": dict(good, date="2026-11-28")}),
                   json.dumps({"business_day": {"date": "2026-11-27", "note": "SECRET-PATH"}})]
        with tempfile.TemporaryDirectory() as tmp:
            for reply in replies + [None]:
                file = Path(tmp) / "health.json"
                file.unlink(missing_ok=True)
                if reply is not None:
                    file.write_text(reply)
                run = subprocess.run([sys.executable, str(script), "summary", "2026-11-27", str(file)], capture_output=True, text=True)
                with self.subTest(reply=reply):
                    self.assertEqual((run.returncode, run.stdout, run.stderr), (1, "", "business health input was not usable\n"))
            file.write_text(json.dumps({"business_day": good, "nightly_checks": nightly(now=datetime.now(timezone.utc))}))
            run = subprocess.run([sys.executable, str(script), "summary", "2026-11-27", str(file)], capture_output=True, text=True)
            self.assertEqual((run.returncode, run.stderr), (0, ""))
            self.assertTrue(run.stdout.startswith("0|2026-11-27"))
            # An unusable block is red on one fixed line and keeps the lesson check readable.
            file.write_text(json.dumps({"business_day": good, "nightly_checks": {"note": "SECRET-PATH"}}))
            run = subprocess.run([sys.executable, str(script), "summary", "2026-11-27", str(file)], capture_output=True, text=True)
            self.assertEqual((run.returncode, run.stderr), (0, ""))
            self.assertEqual(run.stdout, "1|2026-11-27 Asia/Taipei: ok (lessons=yes, bills=no, sign_ins=no); nightly checks: result unavailable\n")
        bad_date = subprocess.run([sys.executable, str(script), "date", "2026-11-27T14:00:00"], capture_output=True, text=True)
        self.assertEqual((bad_date.returncode, bad_date.stdout, bad_date.stderr), (1, "", "business health input was not usable\n"))

    def test_nightly_fresh_zero_is_green_and_open_conditions_do_not_alert(self):
        self.assertEqual(nightly_checks(nightly(), NOW), (False, "nightly checks: ok (1 enforced at zero)"))

    def test_nightly_enforced_above_zero_or_unmeasured_is_red_with_key_and_number_only(self):
        for count, shown in [(3, "3"), (None, "unmeasured")]:
            self.assertEqual(nightly_checks(nightly(count), NOW),
                             (True, f"nightly checks: enforced above zero or unmeasured (fixed_bug={shown})"))
        day = {"date": "2026-11-27", "lessons_written": 1, "bills_created": 1, "sign_ins": 1}
        self.assertTrue(report(date(2026, 11, 27), {"business_day": day, "nightly_checks": nightly(3)}, NOW).startswith("1|2026-11-27 Asia/Taipei: ok ("))

    def test_nightly_result_is_stale_only_after_26_hours(self):
        self.assertFalse(nightly_checks(nightly(age=timedelta(hours=26)), NOW)[0])
        stale = nightly(age=timedelta(hours=26, seconds=1))
        self.assertEqual(nightly_checks(stale, NOW), (True, "nightly checks: result older than 26 hours"))

    def test_nightly_unavailable_is_red(self):
        for block in [None, [], "x", {}, {"status": "unavailable"}, nightly(status="SECRET")]:
            with self.subTest(block=block):
                self.assertEqual(nightly_checks(block, NOW), (True, "nightly checks: result unavailable"))

    def test_nightly_malformed_is_red_with_a_fixed_sentence(self):
        row = {"key": "fixed_bug", "count": 0, "enforced": True}
        rows = [None, {}, [], [None], [row, row], [dict(row, enforced=False)], [dict(row, enforced=1)], [dict(row, count=True)],
                [dict(row, count=-1)], [dict(row, count="0")], [{"key": "fixed_bug", "enforced": True}],
                [dict(row, key="SECRET NAME")], [dict(row, key="ok\n::error::x")], [dict(row, key=7)]]
        times = [None, 5, "", "yesterday", "2026-11-27T04:00:00", (NOW + timedelta(hours=1)).isoformat()]
        for extra in [{"conditions": r} for r in rows] + [{"produced_at": t} for t in times]:
            with self.subTest(extra=extra):
                self.assertEqual(nightly_checks(nightly(**extra), NOW), (True, "nightly checks: result malformed"))


if __name__ == "__main__":
    unittest.main()
