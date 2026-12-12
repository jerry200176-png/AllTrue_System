"""Offline synthetic regression tests. Run python3 -m unittest discover -s scripts/exams."""
import unittest
from unittest.mock import patch

import build_social_catalog as catalog


def example():
    parts = []
    for term in "一二":
        parts.append(f"115學年度第{term}學期七年級社會 教材版本 翰林版")
        for part in "一二三":
            def lesson(chapter):
                parts.append(f"第{part}篇 地圖（上） {chapter} 認識新地圖 1 社1a-IV")

            if term == "一" and part == "二":
                lesson("導言：")
            for index in "一二三四五六":
                lesson(f"第{index}章")
    return "\n".join(parts)


class CatalogTest(unittest.TestCase):
    def setUp(self):
        self.plans = dict.fromkeys(range(5), example())

    def test_book_order_and_unequal_part_lengths(self):
        first, second = catalog.outlines(7, self.plans)
        self.assertEqual(first[:4], ["Social", "J1", 1, "翰林"])
        self.assertEqual([len(units) for _, units in first[-1]], [6, 7, 6])
        self.assertEqual(first[-1][1][1][0], "導言 認識新地圖")
        self.assertEqual([len(units) for _, units in second[-1]], [6, 6, 6])

    def test_repeated_weeks_do_not_outvote_four_schools(self):
        self.plans[0] = example().replace("認識新地圖", "不同版本") * 25
        first, _ = catalog.outlines(7, self.plans)
        self.assertEqual(first[-1][0][1][0], "第一章 認識新地圖")

    def test_conflict_or_blank_plan_cannot_reduce_the_denominator(self):
        for variant in [example().replace("第一章", ""), example().replace("認識新地圖", "版本不同")]:
            with self.subTest(variant=variant[:12]), self.assertRaisesRegex(ValueError, "agreement"):
                catalog.outlines(7, {**self.plans, 0: variant, 1: variant})

    def test_no_cross_grade_year_or_publisher_fallback(self):
        for source, replacement in [("七年級", "八年級"), ("115", "114"), ("翰林", "其他")]:
            with self.subTest(source=source), self.assertRaises(ValueError):
                catalog.extract(example().replace(source, replacement), 7)

    def test_missing_intro_or_new_chapter_requires_review(self):
        for variant in [example().replace("導言：", ""), example() + "第一篇地圖（上）第七章新增單元社1a"]:
            with self.assertRaises(ValueError):
                catalog.outlines(7, dict.fromkeys(range(5), variant))

    def test_duplicate_source_and_small_sample_are_rejected(self):
        with self.assertRaises(ValueError):
            catalog.outlines(7, dict.fromkeys(range(4), example()))
        for sources in [[(1, 2), (1, 3)], [(1, 3), (2, 3)]]:
            with patch.object(catalog, "SOURCES", {7: sources}), patch.object(catalog, "download") as fetch:
                with self.assertRaisesRegex(ValueError, "duplicate"):
                    catalog.build()
                fetch.assert_not_called()

    def test_non_pdf_response_never_reaches_extractor(self):
        with patch.object(catalog.time, "sleep"), patch.object(catalog.subprocess, "check_output", return_value=b"unavailable") as run:
            with self.assertRaisesRegex(ValueError, "PDF"):
                catalog.download(1)
            run.assert_called_once()
