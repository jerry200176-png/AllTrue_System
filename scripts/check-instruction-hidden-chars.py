#!/usr/bin/env python3
"""Fail if a git-tracked agent-instruction file hides invisible characters.

An agent reads zero-width / bidi / Unicode-tag characters as text; a human reviewer sees nothing
(DevFest Taipei 2026: 1,416 hidden characters in a 7-line rules file).
Usage: check-instruction-hidden-chars.py [path ...]   (default: every tracked instruction file)
ponytail: "emoji" = pictographic ranges below, not the full Unicode table; widen if a real ZWJ emoji is flagged.
"""
import os
import re
import subprocess
import sys
import unicodedata

FILES = re.compile(
    r"(^|/)(AGENTS|CLAUDE)\.md$|(^|/)SKILL\.md$|^\.(claude|cursor|codex)/|^\.mcp\.json$"
    r"|^(docs/)?governance/.*\.md$|^\.github/copilot-instructions\.md$"
)
HIDDEN = re.compile("[\u200b-\u200f\u2060-\u2064\ufeff\u00ad\u180e\u202a-\u202e\u2066-\u2069\U000e0000-\U000e007f\u200d]")


def pictographic(c):
    return bool(c) and (ord(c) >= 0x1F000 or 0x2190 <= ord(c) <= 0x2BFF)


def scan(path, text):
    hits = []
    for n, line in enumerate(text.split("\n"), 1):
        for m in HIDDEN.finditer(line):
            c, i = m.group(), m.start()
            if c == "\ufeff" and n == 1 and i == 0:
                continue
            if c == "\u200d":  # joiner: fine between two emoji (a variation selector may sit before it)
                before = line[i - 1] if i else ""
                if before == "\ufe0f":
                    before = line[i - 2] if i > 1 else ""
                if pictographic(before) and pictographic(line[i + 1:i + 2]):
                    continue
            name = unicodedata.name(c, "TAG/UNNAMED")
            hits.append(f"{path}:{n}: U+{ord(c):04X} {name}")
    return hits


def main(paths):
    if not paths:
        tracked = subprocess.check_output(["git", "ls-files", "-z"], text=True).split("\0")
        paths = [p for p in tracked if p and FILES.search(p) and os.path.isfile(p)]
    hits = []
    for p in paths:
        with open(p, encoding="utf-8", errors="replace") as f:
            hits += scan(p, f.read())
    print("\n".join(hits) if hits else f"check-instruction-hidden-chars: OK ({len(paths)} files)")
    return 1 if hits else 0


if __name__ == "__main__":
    sys.exit(main(sys.argv[1:]))
