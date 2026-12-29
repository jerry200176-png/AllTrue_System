#!/usr/bin/env python3
"""Validate docs/agents/knowledge-map.json: every referenced repo path exists and no sensitive patterns appear."""
import json
import re
import sys
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
MAP_PATH = Path(__file__).resolve().parent / "knowledge-map.json"
SENSITIVE_RE = re.compile(r"09[0-9]{8}|[A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+\.[A-Za-z]{2,}|ghp_|github_pat_|sk-[A-Za-z0-9]{16,}")


def validate(root: Path, map_path: Path) -> list[str]:
    errors: list[str] = []
    raw = map_path.read_text(encoding="utf8")
    if SENSITIVE_RE.search(raw):
        errors.append("knowledge-map.json contains forbidden email/phone/token pattern")
    data = json.loads(raw)
    if data.get("schema") != "alltrue-knowledge-map.v1":
        errors.append("unexpected schema")
    for section, key in (("start_here", "path"),):
        items = data.get(section)
        if not isinstance(items, list) or not items:
            errors.append(f"{section} must be a non-empty list")
            continue
        for item in items:
            rel = item.get(key)
            if not isinstance(rel, str) or not (root / rel).exists():
                errors.append(f"missing referenced path: {rel}")
    for inv in data.get("preventive_invariants", []):
        for rel in inv.get("tests", []):
            if not isinstance(rel, str) or not (root / rel).exists():
                errors.append(f"missing referenced test: {rel}")
    return errors


def main() -> int:
    errs = validate(ROOT, MAP_PATH)
    if errs:
        for e in errs:
            print(f"ERROR: {e}", file=sys.stderr)
        return 1
    print("knowledge-map: OK")
    return 0


if __name__ == "__main__":
    sys.exit(main())
