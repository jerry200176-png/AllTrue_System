"""A closed campus review must never start a scheduled reminder or contact a branch."""
from pathlib import Path
import unittest

import yaml


class RetiredLeaveTrackerTest(unittest.TestCase):
    def test_retirement_has_no_automatic_events_or_delivery_job(self):
        path = Path(__file__).resolve().parents[2] / ".github/workflows/ops-leave-hc-review-tracker.yml"
        if not path.exists():
            return  # Deleting the retired workflow is safe, too.
        workflow = yaml.load(path.read_text(encoding="utf-8"), Loader=yaml.BaseLoader)
        self.assertEqual({"name", "on", "permissions", "jobs"}, set(workflow))
        self.assertEqual({"workflow_dispatch": ""}, workflow["on"])
        self.assertEqual({}, workflow["permissions"])
        self.assertEqual({"retired"}, set(workflow["jobs"]))
        job = workflow["jobs"]["retired"]
        self.assertEqual({"runs-on", "steps"}, set(job))
        self.assertEqual("ubuntu-latest", job["runs-on"])
        self.assertEqual([{"run": "echo 'Campus review retired'"}], job["steps"])
