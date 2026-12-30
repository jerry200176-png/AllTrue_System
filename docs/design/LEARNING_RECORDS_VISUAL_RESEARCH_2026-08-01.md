---
owner: jerry (CEO)
review_cycle: quarterly
last_reviewed: 2026-12-30
---

# 學習評量表視覺與 UX 研究

## 2026-12-30 主線核對

本次對照主線 `dbab6bf9` 的 [學習評量頁](../../frontend/src/pages/LearningRecordsPage.vue)。下方保留 8 月的問題與提案。新畫面採用 [設計系統 §0、§7](../RULE_DESIGN_SYSTEM.md)、[共用介面](./ALLTRUE_UI_FOUNDATION.md)及[文案指南](../GUIDE_UI_COPY.md)。8 月建議的底線文字分頁與四個審核狀態都不宜直接當成驗收條件。

| 使用者任務 | 目前介面 | 重新驗收時核對 |
|---|---|---|
| 主任審核 | 「學習評量表」有「待主任核准、老師需修改、已核准、已退回、全部」五個分頁。「未填／已填」另篩評量內容。 | 前兩頁可開「批次操作」，全選限本頁，切審核分頁應退出選取。區分「已退回」紀錄與已核准評量的「退回待審」動作。 |
| 老師填寫 | 「評量待辦」在評量模式且未套用留言篩選時顯示「今日／本週」課表。草稿和匯出評量圖在頁首。 | 從兩種課表開同一堂，核對日期與課程。切分校後，前次請求晚到也不應覆蓋目前課表。 |
| 處理家長留言 | 主任看「家長留言」，老師看「家長回覆」。可選「尚未回覆、新留言、全部留言」，評量紀錄內也可預覽。 | 分別檢查未讀、待回覆與預覽，不將查看留言當成已回覆。 |

[檢視偏好](../../frontend/src/lib/learningRecordViewPreferences.js)在寬度 ≤640px 時固定卡片，641px 起可選列表或卡片。沒有已存偏好時，760px 起預設列表。完整評量預覽預設收合。邊界可在儲存庫根目錄執行 `node frontend/src/lib/learningRecordViewPreferences.test.js` 核對。

[操作測試](../../frontend/e2e/learning-records-polish.spec.js)包含課表、分校切換、匯出與退回待審，[預覽測試](../../frontend/e2e/learning-records-preview.spec.js)包含同名學生與清單還原。這次只核對原始碼與檢視偏好測試。首屏、長姓名、批次送出與正式站各角色的結果仍需對應版本的畫面和操作紀錄。

## 2026-08-01 改版前觀察

當時主任角色的正式站驗收記下五點問題。

1. 頁首、角色／留言 tab、狀態 tab、快捷 filter、篩選條件、顯示模式連續堆疊，第一眼無法回答「我現在要審哪一筆」。
2. 大量 pill tabs 與 card wrapper 讓所有控制看起來同等重要；`待審佇列`、`需修改追蹤`、`已核准`、`已退回`、`全部` 缺少清楚的任務優先級。
3. 篩選區與結果區之間有過多垂直空白，實際學生資料被推到第一視窗以下。
4. 目前列表同時承擔學生群組、科目、狀態、留言、填寫狀態與多個操作，資料層級需要重新編排，而不是單純縮字或加顏色。
5. teacher entry、director review、parent feedback 是不同工作；目前共享太多表面結構，造成角色 UX 混在一起。

## 2026-08-01 研究依據

| Reference | Source checked | Decision for AllTrue |
|---|---|---|
| `GibbonEdu/core` (starred) | `42b1d2b`; `modules/Markbook/markbook_view.php`, `modules/Markbook/css/module.css` | Assessment data needs explicit class/student grouping and a dense, scan-friendly table; role-specific entry/review views should not be collapsed into one generic card feed. |
| `filamentphp/filament` (starred) | `38eb676`; page and table templates | Separate page header, state tabs, filters, table toolbar, records, and row actions. Each level gets one job. |
| `chatwoot/chatwoot` (starred) | `bc7ae88`; Tabs and tab-item components | Use one text-tab navigation with an active underline and compact count badges; no stacked pill navigation for primary state. |
| `vbenjs/vue-vben-admin` (starred) | `9f5b1cd`; dashboard workspace composition | Keep a deliberate main work area and small utility rail; do not turn every number into a tile. |
| IBM Carbon / GitLab Pajamas | Existing AllTrue foundation evidence | Preserve keyboard focus, loading/empty/error states, predictable table anatomy, and quiet elevation. |

## 2026-08-01 提案（歷史）

### Director

- Page header: `學習評量表` + scope + one export action.
- One primary state navigation: `待審核 / 需修改 / 已核准 / 全部`, with counts.
- One compact filter toolbar: search student, date, teacher/subject, and one `更多篩選` disclosure.
- Result header states exactly what is shown: `27 筆待審核評量` plus batch mode as an explicit action.
- Records are grouped by student, but the first row exposes date, subject, teacher, completion state, parent feedback, and one dominant review action.
- Review actions become a clear right-side action cluster on desktop and a bottom action row on mobile.

### Teacher

- Default entry is the schedule: today/week switch and a clear `填寫評量` action per lesson.
- Drafts remain an explicit utility, not a second navigation system.
- Record history is secondary and uses the same status language as the director view.

### Parent feedback

- Remains a separate top-level mode, not a filter mixed into assessment status.
- Unread and awaiting-reply are state shortcuts within that mode.

## 2026-08-01 原驗收清單（歷史）

- No more than one primary status tab row above the results for director view.
- The first viewport exposes the active queue and first student record at 390, 412, 768, 1280, and 1440px.
- No unexpected horizontal overflow; table/list actions remain reachable on mobile.
- Verify director batch approve, request changes, reject, row review, parent feedback preview, filters, reset, export, and teacher schedule entry.
- Capture normal, loading, empty, error, long-name, dense-data, and active-filter screenshots from the real Vue page.
- Deploy only after CI and authenticated desktop/mobile acceptance on the production commit.
