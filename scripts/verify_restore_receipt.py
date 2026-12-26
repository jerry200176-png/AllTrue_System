"""Validate only the aggregate signed by the independent recovery custodian.

No data path, host access, signing key or restored counts belong in this job.
A scheduled check covers the previous completed month in Asia/Taipei.
"""

import base64
import datetime as dt
import json
import os
from pathlib import Path
import re
import subprocess
import tempfile
import time
from zoneinfo import ZoneInfo

SCOPE = "alltrue-reconciled-restore-v2"
SUBJECT = "recovery-custodian"
ZONE = ZoneInfo("Asia/Taipei")


def canonical(obj):
    return json.dumps(obj, allow_nan=False, sort_keys=True, separators=(",", ":")).encode("ascii")


def in_window(point, completed, current):
    if type(point) is not int or type(completed) is not int:
        return False
    if not (0 < point <= completed <= current and completed - point <= 21600):
        return False
    now = dt.datetime.fromtimestamp(current, ZONE)
    last_day = now.date().replace(day=1) - dt.timedelta(days=1)
    day = dt.datetime.fromtimestamp(completed, ZONE).date()
    return day.replace(day=1) == last_day.replace(day=1) and current - completed <= 31 * 86400


def verify(text, public_key, current):
    try:
        if not text or len(text) > 8192 or len(public_key) > 2048:
            return False
        key = re.fullmatch(r"ssh-ed25519 ([A-Za-z0-9+/]+={0,2})(?: [^\r\n]*)?\r?\n?", public_key)
        if not key:
            return False
        raw = base64.b64decode(text, validate=True)
        envelope = json.loads(raw)
        # Require the exact compact envelope the custodian produces, including unique keys.
        if type(envelope) is not dict or set(envelope) != {"report", "signature"} or raw != canonical(envelope):
            return False
        report = envelope["report"]
        if type(report) is not dict or set(report) != {"scope", "result", "completed", "sql_at"}:
            return False
        if report["scope"] != SCOPE or report["result"] != "ok":
            return False
        if not in_window(report["sql_at"], report["completed"], current):
            return False

        with tempfile.TemporaryDirectory() as directory:
            allowed = Path(directory) / "allowed"
            signature = Path(directory) / "signature"
            allowed.write_text(f"{SUBJECT} ssh-ed25519 {key.group(1)}\n", encoding="ascii")
            signature.write_text(envelope["signature"], encoding="ascii")
            result = subprocess.run(
                ["ssh-keygen", "-Y", "verify", "-f", str(allowed), "-I", SUBJECT,
                 "-n", SCOPE, "-s", str(signature)],
                input=canonical(report), stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL,
                timeout=10, env={"PATH": os.defpath},
            )
        return result.returncode == 0
    except (OSError, ValueError, TypeError, RecursionError, OverflowError, subprocess.SubprocessError):
        return False


def main():
    os.umask(0o077)
    if verify(os.environ.get("DRILL_RECEIPT", ""), os.environ.get("DRILL_VERIFY_KEY", ""), int(time.time())):
        print("Previous month's recovery evidence verified.")
        return 0
    print("Recovery evidence unavailable or invalid.")
    return 1


if __name__ == "__main__":
    raise SystemExit(main())
