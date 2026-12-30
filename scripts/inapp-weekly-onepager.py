#!/usr/bin/env python3
"""Monday one-pager for the founder: plain-Chinese weekly in-app report (IDs only).

Inputs: the redacted bug-sla-weekly snapshot (production, IDs only) and
`gh issue list --state all --json number,title,body,comments,state,labels,createdAt,author`
(used to map reports to families and compare issue state and backlog labels).
The repository is public, so only integers and label names ever reach the output.

Usage: inapp-weekly-onepager.py --snapshot S.json --issues I.json --out-dir DIR [--now ISO]
Nightly: inapp-weekly-onepager.py --snapshot S.json --audit OWNER/REPO (read-only, IDs only).
Writes DIR/title.txt and DIR/body.md. Exits non-zero on any malformed input (fail closed).
"""
import argparse
import importlib.util
import json
import subprocess
from collections import Counter
from datetime import datetime, timedelta, timezone
from pathlib import Path

TAIPEI = timezone(timedelta(hours=8))
FAMILY_ZH = {
    "area:billing": "帳務／繳費", "area:attendance": "出缺勤", "area:calendar": "行事曆／排課",
    "area:ui": "畫面操作", "area:parent-portal": "家長端", "area:learning-records": "學習紀錄",
    "area:finance": "財務報表", "area:engagement": "互動通知",
}
# Root-cause family slugs (#4991 programme item 1); must equal the rootfam:* names in .github/labels.yml.
ROOTFAM = (
    "rootfam:screens-disagree", "rootfam:ux-affordance", "rootfam:money", "rootfam:feature-request",
    "rootfam:write-guard", "rootfam:ownership-identity", "rootfam:no-undo", "rootfam:ux-layout",
    "rootfam:isolated-defect", "rootfam:noise-ops", "rootfam:permission-scope", "rootfam:performance",
    "rootfam:automation-side-effect", "rootfam:date-boundary",
)
REPEAT_MIN, REPEAT_DAYS, MAX_MONTHS = 3, 30, 8
SECTIONS = ("new", "resolved", "closed", "reopened")


def _load_reconcile():
    path = Path(__file__).with_name("inapp-issue-reconcile.py")
    spec = importlib.util.spec_from_file_location("inapp_issue_reconcile", path)
    module = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(module)
    return module


def int_list(value, name):
    if not isinstance(value, list) or any(type(x) is not int or x <= 0 for x in value):
        raise SystemExit(f"snapshot field {name} must be a list of positive integers")
    return sorted(set(value))


def parse_snapshot(snapshot):
    weekly = snapshot.get("weekly")
    if not isinstance(weekly, dict):
        raise SystemExit("snapshot has no weekly section")
    out = {k: int_list(weekly.get(k), k) for k in SECTIONS}
    out["sla_overdue"] = int_list(weekly.get("sla_overdue"), "sla_overdue")
    age = weekly.get("open_by_age")
    if not isinstance(age, dict):
        raise SystemExit("snapshot has no open_by_age")
    out["open_by_age"] = {k: int_list(age.get(k), k) for k in ("lt7", "d7_30", "gt30")}
    # #6154: [in-app id, linked issue number or 0]; absent in snapshots older than this field.
    pairs = weekly.get("logged_not_done", [])
    if not isinstance(pairs, list) or any(
            not isinstance(p, list) or len(p) != 2 or any(type(x) is not int or x < 0 for x in p) or p[0] == 0 for p in pairs):
        raise SystemExit("snapshot field logged_not_done must be a list of [id, issue] integer pairs")
    if len({bug for bug, _ in pairs}) != len(pairs):
        raise SystemExit("duplicate logged report")
    out["logged_not_done"] = sorted(map(tuple, pairs))
    return out


def logged_stale(pairs, issues):
    """Only an explicit CLOSED counts. Missing or malformed states are not decisions."""
    closed = {i["number"] for i in issues if str(i.get("state")).upper() == "CLOSED"}
    return [bug for bug, issue in pairs if issue and issue in closed]


def fresh_inventory(snapshot, now):
    if (snapshot.get("schema_version") != "bug-sla-weekly-v1" or snapshot.get("read_only") is not True
            or snapshot.get("pii_redacted") is not True or "logged_not_done" not in snapshot["weekly"]):
        return False
    generated = datetime.fromisoformat(snapshot["generated_at"].replace("Z", "+00:00"))
    return timedelta(0) <= now - generated <= timedelta(hours=1)


def audit_pairs(snapshot, now):
    pairs = parse_snapshot(snapshot)["logged_not_done"]
    if not fresh_inventory(snapshot, now):
        raise SystemExit("expected a fresh redacted, read-only snapshot with a logged inventory")
    return pairs


def notice_groups(pairs, issues):
    by_number = {i["number"]: i for i in issues}
    groups = {"completed": [], "not_planned": [], "unknown": [], "open": []}
    for bug, number in pairs:
        issue = by_number.get(number) or {}
        state, reason = issue.get("state"), issue.get("stateReason")
        group = "unknown"
        if state == "CLOSED" and reason in ("COMPLETED", "NOT_PLANNED"):
            group = reason.lower()
        elif state == "OPEN":
            group = "open"
        groups[group].append(bug)
    return groups


def linked_issues(pairs, repository):
    """Only query the exact issue numbers supplied by the validated snapshot, never titles or comments."""
    owner, name = repository.split("/")
    numbers = sorted({number for _, number in pairs if number})
    for start in range(0, len(numbers), 50):
        batch = numbers[start:start + 50]
        fields = " ".join("i%d:issue(number:%d){number state stateReason}" % (n, n) for n in batch)
        query = "query($o:String!,$r:String!){repository(owner:$o,name:$r){" + fields + "}}"
        raw = subprocess.check_output(["gh", "api", "graphql", "-f", "query=" + query,
                                       "-f", "o=" + owner, "-f", "r=" + name])
        result = json.loads(raw)
        if result.get("errors"):
            raise SystemExit("incomplete GitHub response")
        rows = result["data"]["repository"]
        for n in batch:
            row = rows[f"i{n}"]
            if row is not None:
                if row["number"] != n:
                    raise SystemExit("unexpected issue number")
                yield row


def audit(snapshot, repository):
    pairs = audit_pairs(snapshot, datetime.now(timezone.utc))
    groups = notice_groups(pairs, linked_issues(pairs, repository))
    print("### 已記錄、還沒做（依對應工單核對，編號為回報 ID）")
    for group, label in [("completed", "工單已完成，待核對上線與通知"), ("not_planned", "工單標為不做，待核對決策"),
                         ("unknown", "缺連結或結論不明"), ("open", "工單仍開啟")]:
        ids = groups[group]
        print(f"- {label}：{len(ids)} 筆（{fmt(ids)}）")


def trusted_issues(issues, owner):
    """Public repo: anyone can open an issue quoting a SourceRef or title. Keep only issues the
    owner or this workflow's bot authored, and drop comments from anyone else."""
    ok = {owner, "app/github-actions", "github-actions"}
    out = []
    for issue in issues:
        if (issue.get("author") or {}).get("login") not in ok:
            continue
        comments = [c for c in issue.get("comments") or [] if (c.get("author") or {}).get("login") in ok]
        out.append({**issue, "comments": comments})
    return out


def families(issues, ids, owner):
    """in-app id -> whitelisted area label of the (first) trusted issue tracking it."""
    recon = _load_reconcile()
    wanted, found = set(ids), {}
    for issue in sorted(trusted_issues(issues, owner), key=lambda i: i["number"]):
        area = sorted(l["name"] for l in issue.get("labels", []) if l["name"] in FAMILY_ZH)
        for bug_id in recon.inapp_ids(issue):
            if bug_id in wanted and bug_id not in found and area:
                found[bug_id] = area[0]
    return found


def family_table(issues, now, owner):
    """Trusted in-app issues -> counts per rootfam label and Taipei month (counts only, no text)."""
    recon = _load_reconcile()
    rows, unlabelled, conflict, window = {}, Counter(), Counter(), Counter()
    since = now - timedelta(days=REPEAT_DAYS)
    for issue in trusted_issues(issues, owner):
        if not recon.inapp_ids(issue) or not issue.get("createdAt"):
            continue
        created = datetime.fromisoformat(issue["createdAt"].replace("Z", "+00:00"))
        month = created.astimezone(TAIPEI).strftime("%Y-%m")
        fams = sorted({l["name"] for l in issue.get("labels", [])} & set(ROOTFAM))
        if not fams:
            unlabelled[month] += 1
        elif len(fams) > 1:
            conflict[month] += 1
        else:
            rows.setdefault(fams[0], Counter())[month] += 1
            if since <= created <= now:
                window[fams[0]] += 1
    months = sorted({m for c in [*rows.values(), unlabelled, conflict] for m in c})[-MAX_MONTHS:]
    return {"months": months, "rows": {k: dict(v) for k, v in rows.items()}, "unlabelled": dict(unlabelled),
            "conflict": dict(conflict), "repeat": sorted(k for k, n in window.items() if n >= REPEAT_MIN)}


def render_family_table(table):
    months = table["months"]
    head = "| 根因家族 | " + " | ".join(months) + " |" if months else "| 根因家族 |"
    lines = ["", "根因家族 × 月份（以 GitHub issue 的 rootfam 標籤計算，只列筆數；一個 issue 算一筆）：", "", head,
             "|" + "---|" * (len(months) + 1)]
    for name in ROOTFAM:
        if name in table["rows"]:
            lines.append(f"| {name} | " + " | ".join(str(table["rows"][name].get(m, 0)) for m in months) + " |")
    for label, key in (("未標家族", "unlabelled"), ("多個家族標籤（需修正）", "conflict")):
        lines.append(f"| {label} | " + " | ".join(str(table[key].get(m, 0)) for m in months) + " |")
    rep = table["repeat"]
    lines.append("")
    lines.append(f"重複出現的家族（近 {REPEAT_DAYS} 天 ≥ {REPEAT_MIN} 筆）：{len(rep)} 類" + (f"（{'、'.join(rep)}）" if rep else ""))
    return lines


def fmt(ids):
    # A bare #N on GitHub links to an unrelated issue when N is an in-app ID.
    return "、".join(f"`#{i}`" for i in ids) if ids else "無"


def label_review(pairs, issues, owner):
    """IDs for human review only. Any pending link protects the entire issue."""
    recon = _load_reconcile()
    pending = {bug for bug, _ in pairs}
    linked = {number for _, number in pairs}
    closed, shared = set(), set()
    partial = 0
    for original in issues:
        trusted = trusted_issues([original], owner)
        if not trusted:
            continue
        issue = trusted[0]
        number = issue.get("number")
        if type(number) is not int or number <= 0 or number in linked:
            continue
        labels = {label.get("name") for label in issue.get("labels", [])}
        if recon.LOGGED_LABEL not in labels:
            continue
        # gh issue list returns at most 100 of each without page info. Count before
        # filtering authors. https://github.com/cli/cli/blob/v2.91.0/api/query_builder.go
        if any(not isinstance(original.get(key), list) or len(original[key]) >= 100
               for key in ("comments", "labels")):
            partial += 1
            continue
        ids = recon.inapp_ids(issue)
        # A visitor can raise doubt about a pending link, never establish ownership.
        if not ids or not pending.isdisjoint(recon.inapp_ids(original)):
            continue
        if issue.get("state") == "CLOSED":
            closed.add(number)
        elif (issue.get("state") == "OPEN" and len(ids) > 1
              and not labels.intersection({recon.FROZEN_LABEL, "type:epic"})):
            shared.add(number)
    return sorted(closed), sorted(shared), partial


def logged_summary(snapshot, pairs, issues, now, owner, truncated):
    if "logged_not_done" not in snapshot["weekly"]:
        return ["- 缺少已記錄清單，未比對工單及待辦標籤。"]
    if truncated:
        return [f"- 已記錄、還沒做共 {len(pairs)} 筆，工單清單已達上限，未比對待辦標籤與結案狀態。"]
    stale = logged_stale(pairs, issues)
    lines = [f"- 已記錄、還沒做共 {len(pairs)} 筆，工單已關、站內仍待核對 {len(stale)} 筆（{fmt(stale)}）"]
    if not fresh_inventory(snapshot, now):
        lines.append("- 清單不完整或時效未確認，未比對待辦標籤。")
    else:
        review, shared, partial = label_review(pairs, issues, owner)
        if partial:
            lines.append(f"- 有 {partial} 張工單的留言或標籤可能不完整，未判定是否仍待處理。")
        if review:
            lines.append(f"- 有待辦標籤但未對上站內清單，待複查的已關工單 {len(review)} 張（{fmt(review)}）。"
                         "請先核對原回報與同單其他案件。")
        if shared:
            lines.append(f"- 有待辦標籤但未對上站內清單，待複查的未結共用工單 {len(shared)} 張（{fmt(shared)}）。"
                         "請逐筆核對同單回報，保留標籤直到確認。")
    return lines


def iso_week(now):
    year, week, _ = now.astimezone(TAIPEI).isocalendar()
    return f"{year}-W{week:02d}"


def reminder_summary(snapshot):
    """Seven Taipei dates, never a total of possibly repeated reminders."""
    label = "- 已結案卻仍出現在提醒裡"
    key = "closed_course_in_reminders"
    if key not in snapshot["weekly"]:
        return label + "（尚無夜間資料）"
    days = snapshot["weekly"][key]
    if type(days) is not list or len(days) != 7:
        raise SystemExit("invalid reminder coverage")
    try:
        stamp = datetime.fromisoformat(snapshot["generated_at"])
        if stamp.tzinfo is None:
            raise ValueError
        first = stamp.astimezone(TAIPEI).date() - timedelta(days=6)
    except (KeyError, TypeError, ValueError, OverflowError):
        raise SystemExit("invalid reminder date") from None

    rows, complete = [], 0
    for offset, day in enumerate(days):
        date = (first + timedelta(days=offset)).strftime("%m/%d")
        if day is None:
            rows.append(f"{date} 無有效紀錄")
            continue
        if type(day) is not dict or set(day) != {"count", "complete"} or type(day["complete"]) is not bool:
            raise SystemExit("invalid reminder fields")
        count = day["count"]
        if count is not None and not (type(count) is int and 0 <= count <= 2**63 - 1):
            raise SystemExit("invalid reminder count")
        if day["complete"] and count is not None:
            complete += 1
            rows.append(f"{date} {count} 筆")
        elif not day["complete"] and count is None:
            rows.append(f"{date} 未量完")
        elif not day["complete"] and count:
            rows.append(f"{date} 至少 {count} 筆（未量完）")
        else:
            raise SystemExit("inconsistent reminder count")
    return f"{label}（完整量測 {complete}/7 晚）\n  " + "、".join(rows)


def render(snapshot, issues, now, owner, cap=None):
    data = parse_snapshot(snapshot)
    title = f"in-app 週報 {iso_week(now)}"
    week_ids = sorted(set(data["new"]) | set(data["resolved"]) | set(data["closed"]) | set(data["reopened"]))
    fam = families(issues, week_ids, owner)
    counts = Counter(fam.get(i, "未分類") for i in week_ids)
    top = counts.most_common(3)
    age = data["open_by_age"]
    open_total = sum(len(v) for v in age.values())
    truncated = cap and len(issues) >= cap
    lines = [
        "本週重點（只列編號，除標明工單外均為站內回報編號）。",
        "",
        f"- 本週新進：{len(data['new'])} 筆（{fmt(data['new'])}）",
        f"- 本週已修好（等回報者確認）：{len(data['resolved'])} 筆（{fmt(data['resolved'])}）",
        f"- 本週已結案：{len(data['closed'])} 筆（{fmt(data['closed'])}）",
        f"- 還開著：共 {open_total} 筆",
        f"  - 7 天內：{len(age['lt7'])} 筆（{fmt(age['lt7'])}）",
        f"  - 7 到 30 天：{len(age['d7_30'])} 筆（{fmt(age['d7_30'])}）",
        f"  - 超過 30 天：{len(age['gt30'])} 筆（{fmt(age['gt30'])}）",
        f"- 超過處理時限、還沒人接手：{len(data['sla_overdue'])} 筆（{fmt(data['sla_overdue'])}）",
        "- 本週最常出現的三類問題：" + ("；".join(f"{FAMILY_ZH.get(k, k)} {n} 筆" for k, n in top) if top else "無"),
        f"- 之前修過、又被回報的（重開）：{len(data['reopened'])} 筆（{fmt(data['reopened'])}）",
        *logged_summary(snapshot, data["logged_not_done"], issues, now, owner, truncated),
        reminder_summary(snapshot),
        "",
        *render_family_table(family_table(issues, now, owner)),
        *([f"注意：issue 清單已達上限 {cap} 筆（truncated at {cap}），上表的過去月份可能不完整。"] if truncated else []),
        "",
        f"資料產生時間：{snapshot.get('generated_at', '未知')}。來源：bug-sla-weekly-report 工作流程。",
    ]
    return title, "\n".join(lines) + "\n"


def main():
    ap = argparse.ArgumentParser()
    ap.add_argument("--snapshot", required=True)
    ap.add_argument("--audit", metavar="OWNER/REPO", help="read-only nightly summary for the same-run snapshot")
    ap.add_argument("--issues")
    ap.add_argument("--out-dir")
    ap.add_argument("--now", default=None)
    ap.add_argument("--owner", help="repository owner login (trusted issue author)")
    ap.add_argument("--cap", type=int, default=None, help="the --limit the issue list was fetched with; report truncation when reached")
    args = ap.parse_args()
    now = datetime.fromisoformat(args.now) if args.now else datetime.now(timezone.utc)
    snapshot = json.loads(Path(args.snapshot).read_text(encoding="utf-8"))
    if args.audit:
        audit(snapshot, args.audit)
        return
    if not (args.issues and args.owner and args.out_dir):
        ap.error("weekly rendering requires --issues, --owner and --out-dir")
    issues = json.loads(Path(args.issues).read_text(encoding="utf-8"))
    title, body = render(snapshot, issues, now, args.owner, args.cap)
    out = Path(args.out_dir)
    out.mkdir(parents=True, exist_ok=True)
    (out / "title.txt").write_text(title, encoding="utf-8")
    (out / "body.md").write_text(body, encoding="utf-8")
    print(title)


if __name__ == "__main__":
    main()
