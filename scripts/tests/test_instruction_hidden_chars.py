#!/usr/bin/env python3
"""Tests for scripts/check-instruction-hidden-chars.py (run: python3 scripts/tests/test_instruction_hidden_chars.py)."""
import importlib.util
import pathlib
import unittest

SRC = pathlib.Path(__file__).resolve().parents[1] / "check-instruction-hidden-chars.py"
spec = importlib.util.spec_from_file_location("guard", SRC)
guard = importlib.util.module_from_spec(spec)
spec.loader.exec_module(guard)


class HiddenChars(unittest.TestCase):
    def test_clean_passes(self):
        self.assertEqual(guard.scan("AGENTS.md", "# Rules\n繁體中文 ok\n"), [])

    def test_zero_width_space_fails(self):
        self.assertEqual(len(guard.scan("AGENTS.md", "a\nb\u200bc\n")), 1)

    def test_tag_character_fails(self):
        self.assertEqual(len(guard.scan("AGENTS.md", "x\U000e0041y")), 1)

    def test_emoji_zwj_sequence_passes(self):
        self.assertEqual(guard.scan("AGENTS.md", "\U0001F468\u200d\U0001F469\u200d\U0001F467 \u2764\ufe0f\u200d\U0001F525"), [])

    def test_bare_zwj_and_mid_file_bom_fail(self):
        self.assertEqual(len(guard.scan("AGENTS.md", "ab\u200dcd")), 1)
        self.assertEqual(len(guard.scan("AGENTS.md", "\ufeffok\nx\ufeffy")), 1)


if __name__ == "__main__":
    unittest.main()
