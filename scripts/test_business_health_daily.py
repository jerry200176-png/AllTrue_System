import json
import subprocess
import sys
import tempfile
import unittest
from datetime import date
from pathlib import Path

from business_health_daily import report, teaching_date


class BusinessHealthDailyTest(unittest.TestCase):
    def test_friday_run_delivered_after_midnight_still_probes_friday(self):
        friday = date(2026, 11, 27)
        self.assertEqual(teaching_date("2026-11-27T14:00:00Z"), friday)
        self.assertEqual(teaching_date("2026-11-27T22:45:00Z"), friday)
        self.assertEqual(teaching_date("2026-11-28T14:00:00Z"), date(2026, 11, 28))

    def test_alert_uses_the_sampled_day_and_publishes_only_presence(self):
        sample = {"date": "2026-11-27", "lessons_written": 0, "bills_created": 73, "sign_ins": 0}
        self.assertEqual(report(date(2026, 11, 27), {"business_day": sample}),
                         "1|2026-11-27 Asia/Taipei: no nonempty lesson records last updated on this weekday (lessons=no, bills=yes, sign_ins=no)")
        sample["date"] = "2026-11-28"
        self.assertTrue(report(date(2026, 11, 28), {"business_day": sample}).startswith("0|"))

    def test_missing_mismatched_or_invalid_observations_cannot_count_as_zero(self):
        expected = date(2026, 11, 27)
        for data in [{}, {"date": "2026-11-28"}, {"date": str(expected)},
                     {"date": str(expected), "lessons_written": False, "bills_created": 0, "sign_ins": 0}]:
            with self.subTest(data=data), self.assertRaises(ValueError):
                report(expected, {"business_day": data})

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
            file.write_text(json.dumps({"business_day": good}))
            run = subprocess.run([sys.executable, str(script), "summary", "2026-11-27", str(file)], capture_output=True, text=True)
            self.assertEqual((run.returncode, run.stderr), (0, ""))
            self.assertTrue(run.stdout.startswith("0|2026-11-27"))
        bad_date = subprocess.run([sys.executable, str(script), "date", "2026-11-27T14:00:00"], capture_output=True, text=True)
        self.assertEqual((bad_date.returncode, bad_date.stdout, bad_date.stderr), (1, "", "business health input was not usable\n"))


if __name__ == "__main__":
    unittest.main()
