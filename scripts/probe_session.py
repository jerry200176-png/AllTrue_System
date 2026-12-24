"""Check the short-lived probe session read from the host before anything is masked or passed on.

stdin: the JSON the host printed. stdout: the access token, only when every field is valid.
Public Actions log: any problem is one fixed line and exit 1; the input is never echoed.
"""
import json
import sys


def token(text: str) -> str:
    session = json.loads(text)
    if not isinstance(session, dict) or session.get("role") != "super_admin":
        raise ValueError
    value, user = session.get("access_token"), session.get("user_id")
    if type(value) is not str or len(value) < 16 or any(c.isspace() for c in value) or type(user) is not int or user < 1:
        raise ValueError
    return value


if __name__ == "__main__":
    try:
        print(token(sys.stdin.read()))
    except Exception:
        raise SystemExit("probe session was not usable") from None
