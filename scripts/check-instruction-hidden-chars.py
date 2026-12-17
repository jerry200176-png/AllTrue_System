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
    r"(^|/)(AGENTS|CLAUDE|SKILL|GEMINI)\.md$|(^|/)\.(claude|cursor|codex|agents)/|\.md$|(^|/)\.mcp\.json$|(^|/)\.cursorrules$"
    r"|^(docs/)?governance/.*\.md$|^docs/agents/.*\.md$|^\.github/(copilot-instructions\.md$|instructions/)",
    re.I,
)
FILLERS = "\u115f\u1160\u3164\uffa0\u034f"  # Hangul fillers and the grapheme joiner render as nothing


def hidden(c):
    """Format (Cf: zero-width, bidi, tags, soft hyphen) and private-use characters, variation selectors, fillers."""
    o = ord(c)
    return (unicodedata.category(c) in ("Cf", "Co") or 0xFE00 <= o <= 0xFE0F or 0xE0100 <= o <= 0xE01EF or c in FILLERS)


def pictographic(c):
    return bool(c) and (ord(c) >= 0x1F000 or 0x2190 <= ord(c) <= 0x2BFF)


def scan(path, text):
    hits = []
    for n, line in enumerate(text.split("\n"), 1):
        for i, c in enumerate(line):
            if not hidden(c):
                continue
            if c == "\ufeff" and n == 1 and i == 0:
                continue
            if c == "\ufe0f" and i and (pictographic(line[i - 1]) or line[i - 1] in "0123456789#*\u00a9\u00ae\u2122\u2139\u203c\u2049"):
                continue  # emoji presentation selector right after a symbol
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
        with open(p, "rb") as f:
            raw = f.read()
        try:  # not valid UTF-8 (or UTF-16/32, NUL bytes): a reader could see different text than this scan
            hits += [f"{p}:1: NUL byte"] if b"\0" in raw else scan(p, raw.decode("utf-8"))
        except UnicodeDecodeError:
            hits.append(f"{p}:1: not valid UTF-8")
    print("\n".join(hits) if hits else f"check-instruction-hidden-chars: OK ({len(paths)} files)")
    return 1 if hits else 0


if __name__ == "__main__":
    sys.exit(main(sys.argv[1:]))
