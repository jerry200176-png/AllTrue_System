import unittest
from datetime import date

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


if __name__ == "__main__":
    unittest.main()
