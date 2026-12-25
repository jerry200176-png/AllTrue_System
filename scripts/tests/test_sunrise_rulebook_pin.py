"""Successor pin integrity, using the actual verifier with an offline fetcher."""
import hashlib
import importlib.util
import io
from pathlib import Path
import unittest
from urllib.error import HTTPError, URLError

PATH = Path(__file__).resolve().parents[1] / "governance/validate-sunrise-rulebook-pin.py"
SPEC = importlib.util.spec_from_file_location("sunrise_pin", PATH)
PIN = importlib.util.module_from_spec(SPEC)
SPEC.loader.exec_module(PIN)
CONTENT = b"# Rulebook fixture\n"
REF = "a" * 40
LOCK = (f"source_repo={PIN.SOURCE_REPO}\nsource_ref={REF}\n"
        f"sha256={hashlib.sha256(CONTENT).hexdigest()}\n").encode()


class SunrisePinTest(unittest.TestCase):
    def verify(self, lock=LOCK, vendor=CONTENT, source=CONTENT):
        fixtures = {
            PIN.SUNRISE + "RULEBOOK.lock": lock,
            PIN.SUNRISE + "RULEBOOK.md": vendor,
            f"https://raw.githubusercontent.com/{PIN.SOURCE_REPO}/{REF}/governance/RULEBOOK.md": source,
        }
        return PIN.verify(fixtures.__getitem__)

    def test_matching_vendor_lock_and_immutable_source_pass(self):
        self.assertEqual(self.verify(), REF)

    def test_vendored_drift_fails(self):
        with self.assertRaisesRegex(ValueError, "vendored rulebook sha256 mismatch"):
            self.verify(vendor=CONTENT + b"changed")

    def test_pinned_source_drift_fails(self):
        with self.assertRaisesRegex(ValueError, "pinned source rulebook sha256 mismatch"):
            self.verify(source=CONTENT + b"changed")

    def test_rejects_wrong_source_mutable_ref_and_bad_hash(self):
        for old, new in [(PIN.SOURCE_REPO.encode(), b"other/repo"),
                         (REF.encode(), b"main"),
                         (hashlib.sha256(CONTENT).hexdigest().encode(), b"not-a-hash")]:
            with self.subTest(new=new), self.assertRaises(ValueError):
                self.verify(lock=LOCK.replace(old, new))

    def test_missing_duplicate_and_malformed_fields_fail(self):
        for lock in [b"", LOCK + b"source_ref=" + REF.encode(), LOCK + b"invalid line"]:
            with self.subTest(lock=lock), self.assertRaises(ValueError):
                self.verify(lock=lock)

    def test_network_failure_propagates_without_cached_pin(self):
        def unavailable(_url):
            raise OSError("offline fixture")
        with self.assertRaises(OSError):
            PIN.verify(unavailable)

    def test_read_url_retries_transient_5xx_then_succeeds(self):
        calls = []
        sleeps = []

        class _Reply:
            def __enter__(self):
                return self
            def __exit__(self, *_):
                return False
            def read(self, _n):
                return CONTENT

        def flaky_opener(url, timeout=20):
            calls.append((url, timeout))
            if len(calls) < 3:
                raise HTTPError(url, 503, "Service Unavailable", {}, io.BytesIO(b""))
            return _Reply()

        payload = PIN.read_url("https://example.invalid/lock", opener=flaky_opener, sleep=sleeps.append)
        self.assertEqual(payload, CONTENT)
        self.assertEqual(len(calls), 3)
        self.assertEqual(sleeps, [1, 2])

    def test_read_url_does_not_retry_non_transient_404(self):
        calls = []
        sleeps = []

        def missing_opener(url, timeout=20):
            calls.append(url)
            raise HTTPError(url, 404, "Not Found", {}, io.BytesIO(b""))

        with self.assertRaises(HTTPError):
            PIN.read_url("https://example.invalid/missing", opener=missing_opener, sleep=sleeps.append)
        self.assertEqual(len(calls), 1)
        self.assertEqual(sleeps, [])

    def test_read_url_fails_closed_after_exhausting_retries(self):
        calls = []
        sleeps = []

        def down_opener(url, timeout=20):
            calls.append(url)
            raise URLError("temporary network blip")

        with self.assertRaises(URLError):
            PIN.read_url("https://example.invalid/down", opener=down_opener, sleep=sleeps.append)
        self.assertEqual(len(calls), 3)
        self.assertEqual(sleeps, [1, 2])


if __name__ == "__main__":
    unittest.main()
