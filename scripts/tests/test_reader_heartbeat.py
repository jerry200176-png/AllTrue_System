"""#6941: real reader code, simulated network and GPIO. No extra packages required."""
import os
from pathlib import Path
import runpy
import unittest
from unittest.mock import Mock, patch


class ReaderHeartbeatTest(unittest.TestCase):
    def setUp(self):
        self.http = Mock(RequestException=OSError)
        self.stop = Mock()
        self.stop.wait.return_value = True

    def check(self, url="https://reader.example.test/api/v1/swipe-rfid"):
        env = {"SWIPE_RFID_URL": url, "BRANCH_CODE": "sample", "CAMPUS_TOKEN": "fixture"}
        modules = {"pirc522": Mock(), "requests": self.http}
        with patch.dict(os.environ, env, clear=True), patch.dict("sys.modules", modules):
            script = runpy.run_path(str(Path(__file__).parents[1] / "raspberry-pi/GetRFID.py"))
            script["reader_heartbeat"](self.stop)

    @patch("builtins.print")
    def test_timeout_does_not_stop_later_checks_and_never_sends_a_card(self, output):
        ready = Mock(status_code=200)
        ready.json.return_value = {"service": "swipe-rfid", "status": "ready"}
        self.http.get.side_effect = [TimeoutError(), ready]
        self.stop.wait.side_effect = [False, True]
        self.check()
        self.assertEqual(self.http.get.call_count, 2)
        for args, kwargs in self.http.get.call_args_list:
            self.assertEqual(args[0], "https://reader.example.test/api/v1/swipe-rfid/health")
            self.assertEqual(kwargs["params"], {"branch_code": "sample"})
            self.assertEqual(kwargs["headers"]["Authorization"], "Bearer fixture")
            self.assertFalse(kwargs["allow_redirects"])
            self.assertLessEqual(kwargs["timeout"], 5)
        self.http.post.assert_not_called()
        self.stop.wait.assert_called_with(30)
        self.assertIn("失敗", output.call_args_list[0].args[0])
        self.assertIn("成功", output.call_args_list[-1].args[0])
        self.assertNotIn("fixture", str(output.call_args_list))

    def test_does_not_send_diagnostics_to_plain_http_or_a_url_with_query(self):
        for url in ["http://reader.example.test", "https://reader.example.test/api/v1/swipe-rfid?x=y"]:
            self.check(url)
        self.http.get.assert_not_called()
        self.http.post.assert_not_called()

    @patch("builtins.print")
    def test_does_not_report_success_for_an_unrelated_ok_or_unreadable_response(self, output):
        unrelated = Mock(status_code=200)
        unrelated.json.return_value = {"status": "ok"}
        invalid = Mock(status_code=200)
        invalid.json.side_effect = ValueError()
        self.http.get.side_effect = [unrelated, invalid, Mock(status_code=401)]
        self.stop.wait.side_effect = [False, False, True]
        self.check("https://reader.example.test/")
        self.assertEqual(self.http.get.call_count, 3)
        self.assertIn("失敗", str(output.call_args_list))
        self.assertNotIn("成功", str(output.call_args_list))
