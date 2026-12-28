"""Convert exactly one aggregate result into a bounded public status."""
import json
import sys

FIELDS = {
    "td059-decision-b": {
        "multi_member_packages", "partial_minutes_signal", "partial_minutes_reverse",
        "personal_partial_member_courses", "null_minutes_deduct_blind_spot",
        "package_session_ledger_rows",
    },
    "slow-query": {"enabled", "active_over_3s", "slow_since_start", "threshold_ms"},
}


class SlowQueryDisabled(ValueError):
    """Only a fully validated aggregate can report that logging is disabled."""


def unique(pairs):
    obj = dict(pairs)
    if len(obj) != len(pairs):
        raise ValueError
    return obj


def report(monitor, raw):
    if len(raw) > 4096:
        raise ValueError
    values = json.loads(raw.decode("utf-8"), object_pairs_hook=unique)
    counters = FIELDS[monitor]
    if type(values) is not dict or set(values) != counters | {"ok", "monitor"}:
        raise ValueError
    if values["ok"] is not True or values["monitor"] != monitor:
        raise ValueError
    for key in counters:
        value = values[key]
        if type(value) is not int or not 0 <= value < 2**63:
            raise ValueError
    if monitor == "td059-decision-b":
        return "review" if values["partial_minutes_signal"] else "clear"
    if values["enabled"] == 0:
        raise SlowQueryDisabled
    if values["enabled"] != 1:
        raise ValueError
    return (
        f"慢查詢門檻 {values['threshold_ms']} 毫秒。"
        f"資料庫啟動或統計重設後累計 {values['slow_since_start']} 次。"
        f"目前執行超過 3 秒的查詢有 {values['active_over_3s']} 筆。"
    )


def cli_report(monitor, raw):
    if monitor != "slow-query":
        return report(monitor, raw)
    # Report only what the parser observed, never the input or exception text.
    if not raw:
        raise SystemExit("SLOW_QUERY_NO_INPUT")
    try:
        return report(monitor, raw)
    except SlowQueryDisabled:
        raise SystemExit("SLOW_QUERY_DISABLED") from None
    except (ValueError, RecursionError):
        raise SystemExit("SLOW_QUERY_INVALID") from None


if __name__ == "__main__":
    try:
        print(cli_report(sys.argv[1], sys.stdin.buffer.read(4097)))
    except (IndexError, KeyError, ValueError, RecursionError, OSError):
        # The host's stdout and stderr may contain private data.
        raise SystemExit("Report unavailable. Check collection and configuration privately.")
