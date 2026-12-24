import json
import subprocess
import sys
import unittest
from pathlib import Path

SCRIPT = Path(__file__).with_name("probe_session.py")
FAKE = {"access_token": "fake-token-0123456789", "user_id": 7, "role": "super_admin"}  # not a real credential


def run(text):
    done = subprocess.run([sys.executable, str(SCRIPT)], input=text, capture_output=True, text=True)
    return done.returncode, done.stdout, done.stderr


class ProbeSessionTest(unittest.TestCase):
    def test_a_valid_session_prints_only_its_token(self):
        self.assertEqual(run(json.dumps(FAKE)), (0, "fake-token-0123456789\n", ""))

    def test_anything_else_fails_closed_with_one_fixed_line(self):
        bad = ["", "PHP Warning: SECRET-PATH /srv/x", "[]", json.dumps(dict(FAKE, role="director")),
               json.dumps(dict(FAKE, access_token="")), json.dumps(dict(FAKE, access_token="short")),
               json.dumps(dict(FAKE, access_token="has space 0123456789")), json.dumps(dict(FAKE, access_token=12345678901234567)),
               json.dumps(dict(FAKE, user_id="7")), json.dumps(dict(FAKE, user_id=0)), json.dumps(dict(FAKE, user_id=True)),
               json.dumps({k: v for k, v in FAKE.items() if k != "user_id"})]
        for text in bad:
            with self.subTest(text=text):
                self.assertEqual(run(text), (1, "", "probe session was not usable\n"))


if __name__ == "__main__":
    unittest.main()
