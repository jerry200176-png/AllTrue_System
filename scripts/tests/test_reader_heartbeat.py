"""#6941: no GPIO or real HTTP calls."""
import os
from pathlib import Path
import runpy
import unittest
from unittest.mock import Mock, patch


class ReaderHeartbeatTest(unittest.TestCase):
    def load(self, url="https://reader.example.test/api/v1/swipe-rfid"):
        env = {"SWIPE_RFID_URL": url, "BRANCH_CODE": "sample", "CAMPUS_TOKEN": "fixture"}
        with patch.dict(os.environ, env, clear=True), patch.dict("sys.modules", {"pirc522": Mock()}):
            return runpy.run_path(str(Path(__file__).parents[1] / "raspberry-pi/GetRFID.py"))

    @patch("requests.post")
    def test_timeout_does_not_stop_later_reports_and_never_sends_a_card(self, post):
        import requests
        post.side_effect = [requests.Timeout(), Mock(status_code=204)]
        stop = Mock()
        stop.wait.side_effect = [False, True]
        self.load()["reader_heartbeat"](stop)
        self.assertEqual(post.call_count, 2)
        for args, kwargs in post.call_args_list:
            self.assertEqual(args[0], "https://reader.example.test/api/v1/swipe-rfid/heartbeat")
            self.assertEqual(kwargs["json"], {"branch_code": "sample"})
            self.assertEqual(kwargs["headers"]["Authorization"], "Bearer fixture")
            self.assertFalse(kwargs["allow_redirects"])
            self.assertLessEqual(kwargs["timeout"], 5)
        stop.wait.assert_called_with(30)

    @patch("requests.post")
    def test_does_not_send_diagnostics_to_plain_http_or_a_url_with_query(self, post):
        for url in ["http://reader.example.test", "https://reader.example.test/api/v1/swipe-rfid?x=y"]:
            self.load(url)["reader_heartbeat"](Mock())
        post.assert_not_called()
