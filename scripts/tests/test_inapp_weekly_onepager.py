import importlib.util
import unittest
import json
from unittest.mock import patch
from datetime import datetime, timedelta, timezone
from pathlib import Path

SCRIPTS = Path(__file__).parents[1]
spec = importlib.util.spec_from_file_location("onepager", SCRIPTS / "inapp-weekly-onepager.py")
op = importlib.util.module_from_spec(spec)
spec.loader.exec_module(op)

WEEKLY = {
    "new": [401, 402, 403], "resolved": [390], "closed": [380, 381], "reopened": [350],
    "sla_overdue": [402],
    "open_by_age": {"lt7": [401, 402, 403], "d7_30": [360], "gt30": [300]},
}
SNAP = {"generated_at": "2026-10-12T01:00:00+00:00", "weekly": WEEKLY}
ISSUES = [
    {"number": 1, "title": "[in-app #401] x", "body": "", "author": {"login": "owner"}, "labels": [{"name": "area:billing"}], "comments": []},
    {"number": 2, "title": "[in-app #402] y", "body": "", "author": {"login": "app/github-actions"}, "labels": [{"name": "area:billing"}], "comments": []},
    {"number": 3, "title": "", "body": "SourceRef: alltrue:bug_report:390", "author": {"login": "owner"}, "labels": [{"name": "area:ui"}], "comments": []},
]
OWNER = "owner"
MONDAY = datetime(2026, 10, 12, 1, 0, tzinfo=timezone.utc)  # 09:00 Taipei


class OnePagerTest(unittest.TestCase):
    def test_closed_course_reminders_measure_each_taipei_day_without_summing_repeat_nights(self):
        zero = {"count": 0, "complete": True}
        full = {"count": 2, "complete": True}
        days = [zero, None, {"count": None, "complete": False}, {"count": 3, "complete": False}, full, full, zero]
        snapshot = {**SNAP, "weekly": {**WEEKLY, "closed_course_in_reminders": days}}
        _, body = op.render(snapshot, ISSUES, MONDAY + timedelta(days=1), OWNER)
        self.assertIn("完整量測 4/7 晚", body)
        self.assertIn("10/06 0 筆、10/07 無有效紀錄、10/08 未量完、10/09 至少 3 筆（未量完）", body)
        self.assertIn("10/10 2 筆、10/11 2 筆、10/12 0 筆", body)
        self.assertIn("尚無夜間資料", op.render(SNAP, ISSUES, MONDAY, OWNER)[1])
        for bad in [None, [zero] * 6, [{"count": -1, "complete": True}] * 7, [True] * 7,
                    [{"count": 0, "complete": False}] * 7, [{"count": False, "complete": True}] * 7,
                    [{"count": 1, "complete": True, "text": "private"}] * 7]:
            with self.assertRaises(SystemExit):
                op.render({**SNAP, "weekly": {**WEEKLY, "closed_course_in_reminders": bad}}, ISSUES, MONDAY, OWNER)

    def test_logged_reports_whose_issue_is_closed_are_listed(self):
        snap = {**SNAP, "weekly": {**WEEKLY, "logged_not_done": [[405, 7], [416, 8], [421, 0], [430, 9]]}}
        issues = ISSUES + [{"number": 7, "state": "CLOSED"}, {"number": 8, "state": "OPEN"}]  # 9 is not in the list: unknown, not stale
        _, body = op.render(snap, issues, MONDAY, OWNER)
        self.assertIn("已記錄、還沒做共 4 筆，工單已關、站內仍待核對 1 筆（`#405`）", body)
        self.assertNotIn("還沒收到", body)
        self.assertIn("缺少已記錄清單", op.render(SNAP, ISSUES, MONDAY, OWNER)[1])
        self.assertNotIn("已記錄、還沒做共 0 筆", op.render(SNAP, ISSUES, MONDAY, OWNER)[1])
        for bad in ([[405]], [[0, 7]], [["405", 7]], [[405, -1]], "x"):
            with self.assertRaises(SystemExit):
                op.render({**SNAP, "weekly": {**WEEKLY, "logged_not_done": bad}}, ISSUES, MONDAY, OWNER)

    def test_audit_counts_only_completed_pending_links_and_clears_after_notice(self):
        pairs = [[405, 7], [416, 8], [421, 0], [430, 9], [431, 10], [432, 11]]
        issues = [
            {"number": 7, "state": "CLOSED", "stateReason": "COMPLETED"},
            {"number": 8, "state": "CLOSED", "stateReason": "NOT_PLANNED"},
            {"number": 9, "state": "OPEN", "stateReason": "REOPENED"},
            {"number": 10, "state": "CLOSED", "stateReason": None},
        ]
        self.assertEqual(op.notice_groups(pairs, issues), {
            "completed": [405], "not_planned": [416], "unknown": [421, 431, 432], "open": [430],
        })
        self.assertEqual(op.notice_groups(pairs[1:], issues)["completed"], [])
        self.assertEqual(op.logged_stale([(405, 7)], [{"number": 7, "state": None}]), [])

    def test_audit_does_not_turn_missing_data_or_duplicate_reports_into_counts(self):
        safe = {**SNAP, "schema_version": "bug-sla-weekly-v1", "pii_redacted": True, "read_only": True}
        valid = {**safe, "weekly": {**WEEKLY, "logged_not_done": [[405, 7]]}}
        self.assertEqual(op.audit_pairs(valid, MONDAY), [(405, 7)])
        for key in ("schema_version", "pii_redacted", "read_only"):
            with self.assertRaises(SystemExit):
                op.audit_pairs({**valid, key: None}, MONDAY)
        for pairs in (None, [[405, 7], [405, 8]], [[405, 7], [405, 7]]):
            weekly = WEEKLY if pairs is None else {**WEEKLY, "logged_not_done": pairs}
            with self.assertRaises(SystemExit):
                op.audit_pairs({**safe, "weekly": weekly}, MONDAY)
        for timestamp in ("2026-10-10T01:00:00Z", "2026-10-12T02:00:00Z"):
            with self.assertRaises(SystemExit):
                op.audit_pairs({**safe, "weekly": {**WEEKLY, "logged_not_done": []}, "generated_at": timestamp}, MONDAY)

    def test_queries_linked_numbers_once_and_refuses_partial_results(self):
        pairs = [(n, n) for n in range(1, 52)] + [(52, 1), (53, 0)]
        responses = [json.dumps({"data": {"repository": {
            f"i{n}": {"number": n, "state": "OPEN"} for n in batch
        }}}) for batch in (range(1, 51), [51])]
        with patch.object(op.subprocess, "check_output", side_effect=responses) as gh:
            rows = list(op.linked_issues(pairs, "a/b"))
            self.assertEqual([r["number"] for r in rows], list(range(1, 52)))
            self.assertEqual(gh.call_count, 2)
            query = gh.call_args_list[0].args[0][4]
            self.assertEqual(query.count("issue(number:"), 50)
            self.assertNotIn("body", query)
        with patch.object(op.subprocess, "check_output", return_value='{"errors":[{}]}'):
            with self.assertRaises(SystemExit):
                list(op.linked_issues([(1, 2)], "a/b"))

    def test_title_is_taipei_iso_week(self):
        title, _ = op.render(SNAP, ISSUES, MONDAY, OWNER)
        self.assertEqual(title, "in-app 週報 2026-W42")
        # Sunday 23:00 UTC is already Monday in Taipei: next ISO week.
        self.assertEqual(op.iso_week(datetime(2026, 10, 11, 17, 0, tzinfo=timezone.utc)), "2026-W42")

    def test_body_has_every_section_with_ids_only(self):
        _, body = op.render(SNAP, ISSUES, MONDAY, OWNER)
        for needle in ("`#401`、`#402`、`#403`", "`#390`", "`#380`、`#381`", "超過 30 天：1 筆（`#300`）", "`#402`", "重開）：1 筆（`#350`）"):
            self.assertIn(needle, body)
        self.assertIn("帳務／繳費 2 筆", body)
        self.assertLess(body.index("帳務／繳費"), body.index("畫面操作"))

    def test_hostile_public_issues_are_ignored_and_never_echoed(self):
        hostile = [
            {"number": 9, "title": "[in-app #401] @everyone [click](http://evil) $(rm -rf /)", "body": "SourceRef: alltrue:bug_report:390",
             "author": {"login": "mallory"}, "labels": [{"name": "area:ui"}, {"name": "area:<script>x</script>"}], "comments": []},
            {"number": 10, "title": "", "body": "", "author": {"login": "owner"},
             "labels": [{"name": "area:@evil [x](http://evil)"}],
             "comments": [{"author": {"login": "mallory"}, "body": "SourceRef: alltrue:bug_report:402"}]},
        ]
        _, body = op.render(SNAP, ISSUES + hostile, MONDAY, OWNER)
        _, base = op.render(SNAP, ISSUES, MONDAY, OWNER)
        self.assertEqual(body, base)  # forged refs/labels change nothing
        for bad in ("@everyone", "evil", "script", "rm -rf", "mallory"):
            self.assertNotIn(bad, body)

    def test_empty_week_renders(self):
        empty = {"weekly": {k: [] for k in ("new", "resolved", "closed", "reopened", "sla_overdue")}}
        empty["weekly"]["open_by_age"] = {"lt7": [], "d7_30": [], "gt30": []}
        _, body = op.render(empty, [], MONDAY, OWNER)
        self.assertIn("本週新進：0 筆（無）", body)
        self.assertIn("三類問題：無", body)

    def test_malformed_snapshot_fails_closed(self):
        for bad in ({}, {"weekly": {**WEEKLY, "new": ["Alice"]}}, {"weekly": {**WEEKLY, "closed": [True]}},
                    {"weekly": {**WEEKLY, "open_by_age": None}}):
            with self.assertRaises(SystemExit):
                op.render(bad, ISSUES, MONDAY, OWNER)

def _issue(num, created, labels=(), inapp=None, author="owner"):
    return {"number": num, "title": f"[in-app #{inapp or num + 1000}] t", "body": "", "author": {"login": author},
            "createdAt": created, "labels": [{"name": n} for n in labels], "comments": []}


class LoggedReviewTest(unittest.TestCase):
    def setUp(self):
        self.snap = {**SNAP, "schema_version": "bug-sla-weekly-v1", "read_only": True, "pii_redacted": True,
                     "weekly": {**WEEKLY, "logged_not_done": []}}
        self.closed = {**_issue(701, SNAP["generated_at"], ["in-app:logged"], inapp=405), "state": "CLOSED"}

    def body(self, issues, pairs=(), cap=None):
        snap = {**self.snap, "weekly": {**WEEKLY, "logged_not_done": list(pairs)}}
        return op.render(snap, issues, MONDAY, OWNER, cap)[1]

    def test_answered_but_still_listed_and_shared_issues_remain_pending(self):
        shared = {**self.closed, "comments": [{"author": {"login": OWNER}, "body": "SourceRef: alltrue:bug_report:416"}]}
        for pairs in ([[405, 701], [416, 701]], [[416, 701]], [[462, 701]], [[416, 0]]):
            with self.subTest(pairs=pairs):
                report = self.body([shared], pairs)
                self.assertNotIn("還沒收到", report)
                self.assertNotIn("`#701`", report)
        done = self.body([shared])
        self.assertIn("已記錄、還沒做共 0 筆", done)
        self.assertIn("待複查的已關工單 1 張（`#701`）", done)

    def test_open_shared_backlog_is_review_only_after_every_owner_leaves_the_inventory(self):
        shared = {**self.closed, "state": "OPEN", "comments": [
            {"author": {"login": OWNER}, "body": "SourceRef: alltrue:bug_report:416"}]}
        observed = self.body([shared])
        self.assertIn("待複查的未結共用工單 1 張（`#701`）", observed)
        self.assertNotIn("待複查的已關工單", observed)
        self.assertNotIn("SourceRef", observed)
        for pairs in ([[416, 701]], [[405, 0]], [[416, 700]], [[777, 701]]):
            with self.subTest(pairs=pairs):
                self.assertNotIn("`#701`", self.body([shared], pairs))
        for change in ({"comments": []}, {"author": {"login": "other"}}, {"labels": []},
                       {"comments": [{"author": {"login": "other"}, "body": "SourceRef: alltrue:bug_report:416"}]},
                       {"comments": [{"author": {"login": OWNER}, "body": "Related SourceRef: alltrue:bug_report:416"}]},
                       {"labels": [*shared["labels"], {"name": "lifecycle:frozen"}]},
                       {"labels": [*shared["labels"], {"name": "type:epic"}]}):
            with self.subTest(change=change):
                self.assertNotIn("`#701`", self.body([{**shared, **change}]))
        self.assertNotIn("`#701`", self.body([shared], cap=1))
        self.assertNotIn("`#701`", op.render({**self.snap, "read_only": False}, [shared], MONDAY, OWNER)[1])

    def test_ambiguous_or_capped_issues_cannot_become_review_candidates(self):
        owner_note = {"author": {"login": OWNER}, "body": "SourceRef: alltrue:bug_report:416"}
        other_note = {"author": {"login": "other"}, "body": "SourceRef: alltrue:bug_report:417"}
        shared = {**self.closed, "state": "OPEN", "comments": [owner_note, other_note]}
        self.assertNotIn("`#701`", self.body([shared], [[417, 0]]))
        self.assertIn("`#701`", self.body([shared]))
        for change in ({"comments": [owner_note] + [other_note] * 99},
                       {"labels": shared["labels"] + [{"name": "x"}] * 99}):
            with self.subTest(change=change):
                partial = self.body([{**shared, **change}])
                self.assertNotIn("`#701`", partial)
                self.assertIn("有 1 張工單的留言或標籤可能不完整", partial)
        self.assertIn("`#701`", self.body([{**shared, "comments": [owner_note] + [other_note] * 98}]))

    def test_review_only_trusted_closed_tagged_issues_with_owned_reports(self):
        good = {**self.closed, "number": 702, "title": "",
                "comments": [{"author": {"login": "app/github-actions"}, "body": "SourceRef: alltrue:bug_report:409"}]}
        rows = [good, self.closed, {**good, "number": 703, "state": "OPEN"},
                {**good, "number": 704, "author": {"login": "mallory"}}, {**good, "number": 705, "labels": []},
                {**good, "number": 706, "comments": [{"author": {"login": "mallory"}, "body": "SourceRef: alltrue:bug_report:407"}]},
                {**good, "number": 707, "comments": [], "body": "Related SourceRef: alltrue:bug_report:408"},
                {**good, "number": 708, "state": None}]
        report = self.body(rows)
        self.assertIn("待複查的已關工單 2 張（`#701`、`#702`）", report)
        self.assertNotIn("mallory", report)
        self.assertNotIn("SourceRef", report)

    def test_no_label_inference_on_old_partial_or_untrusted_inventory(self):
        for patch_ in ({"generated_at": "2026-10-11T01:00:00Z"}, {"schema_version": "old"},
                       {"read_only": False}, {"pii_redacted": False}):
            report = op.render({**self.snap, **patch_}, [self.closed], MONDAY, OWNER)[1]
            self.assertNotIn("`#701`", report)
            self.assertIn("未比對待辦標籤", report)
        clipped = self.body([self.closed], [[416, 702]], cap=1)
        self.assertIn("未比對待辦標籤", clipped)
        self.assertNotIn("站內仍待核對 0 筆", clipped)
        with self.assertRaises(SystemExit):
            self.body([self.closed], [[405, 0], [405, 701]])

    def test_fresh_labels_from_a_different_ticket_cannot_reveal_free_text(self):
        other = {**self.closed, "number": 703, "title": "[in-app #416] @staff"}
        body = self.body([other, self.closed], [[405, 702]])
        self.assertIn("待複查的已關工單 1 張（`#703`）", body)
        self.assertNotIn("`#701`", body)
        self.assertNotIn("@staff", body)


FAM_ISSUES = [
    _issue(11, "2026-09-03T01:00:00Z", ["rootfam:money"]),
    _issue(12, "2026-09-20T01:00:00Z", ["rootfam:money", "area:billing"]),
    _issue(13, "2026-10-02T01:00:00Z", ["rootfam:money"]),
    _issue(14, "2026-10-05T01:00:00Z", ["rootfam:ux-affordance"]),
    _issue(15, "2026-10-06T01:00:00Z", []),  # unlabelled
    _issue(16, "2026-10-07T01:00:00Z", ["rootfam:money", "rootfam:write-guard"]),  # conflict
    _issue(17, "2026-10-08T01:00:00Z", ["rootfam:bogus"]),  # unknown slug counts as unlabelled
    _issue(18, "2026-10-09T01:00:00Z", ["rootfam:money"], author="mallory"),  # untrusted: ignored
    {"number": 19, "title": "no in-app ref", "body": "", "author": {"login": "owner"},
     "createdAt": "2026-10-09T01:00:00Z", "labels": [{"name": "rootfam:money"}], "comments": []},
]


class FamilyTableTest(unittest.TestCase):
    def test_counts_by_family_and_month(self):
        t = op.family_table(FAM_ISSUES, MONDAY, OWNER)
        self.assertEqual(t["rows"]["rootfam:money"], {"2026-09": 2, "2026-10": 1})
        self.assertEqual(t["rows"]["rootfam:ux-affordance"], {"2026-10": 1})
        self.assertEqual(t["unlabelled"], {"2026-10": 2})
        self.assertEqual(t["conflict"], {"2026-10": 1})
        self.assertNotIn("rootfam:bogus", t["rows"])

    def test_repeat_family_last_30_days(self):
        t = op.family_table(FAM_ISSUES, MONDAY, OWNER)
        # money has #12 and #13 inside the 30-day window (#16 is a conflict, not counted): 2, so not yet a repeat.
        self.assertEqual(t["repeat"], [])
        more = FAM_ISSUES + [_issue(20, "2026-10-10T01:00:00Z", ["rootfam:money"]), _issue(21, "2026-10-11T01:00:00Z", ["rootfam:money"])]
        self.assertEqual(op.family_table(more, MONDAY, OWNER)["repeat"], ["rootfam:money"])

    def test_body_has_table_with_unlabelled_row_and_no_free_text(self):
        _, body = op.render(SNAP, ISSUES + FAM_ISSUES, MONDAY, OWNER)
        self.assertIn("根因家族 × 月份", body)
        self.assertIn("| rootfam:money | 2 | 1 |", body)
        self.assertIn("| 未標家族 | 0 | 2 |", body)
        self.assertIn("重複出現的家族（近 30 天 ≥ 3 筆）：0 類", body)
        self.assertNotIn("mallory", body)

    def test_slugs_match_labels_yml(self):
        text = (SCRIPTS.parent / ".github" / "labels.yml").read_text(encoding="utf-8")
        import re
        self.assertEqual(set(re.findall(r'name: "(rootfam:[a-z0-9-]+)"', text)), set(op.ROOTFAM))

    def test_month_uses_taipei_time(self):
        edge = [_issue(30, "2026-09-30T17:00:00Z", ["rootfam:money"]), _issue(31, "2026-09-30T15:59:00Z", ["rootfam:money"])]
        self.assertEqual(op.family_table(edge, MONDAY, OWNER)["rows"]["rootfam:money"], {"2026-09": 1, "2026-10": 1})

    def test_truncation_is_reported_when_list_hit_the_cap(self):
        issues = ISSUES + FAM_ISSUES
        _, capped = op.render(SNAP, issues, MONDAY, OWNER, cap=len(issues))
        self.assertIn(f"truncated at {len(issues)}", capped)
        _, roomy = op.render(SNAP, issues, MONDAY, OWNER, cap=len(issues) + 1)
        self.assertNotIn("truncated", roomy)
        _, nocap = op.render(SNAP, issues, MONDAY, OWNER)
        self.assertNotIn("truncated", nocap)

    def test_no_in_app_issues_still_renders_unlabelled_row(self):
        _, body = op.render(SNAP, [], MONDAY, OWNER)
        self.assertIn("| 未標家族 |", body)


if __name__ == "__main__":
    unittest.main()
