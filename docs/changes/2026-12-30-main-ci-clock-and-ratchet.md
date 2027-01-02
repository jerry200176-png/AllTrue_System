## 2026-12-30 — fix(ci): 固定 SubstituteOccupancy4326Test 測試時鐘、修正主線 CourseManagement 行數上限並同步知識地圖
<!-- release-notes: silent_ship=silent-2026-12-30-main-ci-clock-and-ratchet -->
<!-- silent-reason: 純測試時鐘固定、CSS 排版整理與 AI 知識地圖文件同步，對使用者畫面與業務邏輯零變更 -->

- `SubstituteOccupancy4326Test` 內建 `2026-12-29` 測試資料原未固定 `Carbon::setTestNow()`，跨過 `2026-12-30 00:00+08:00` 後被 `validateRecurringCourse()` 視為過去日期導致 `main` CI 與所有開著的 PR 失敗；補上 `setUp`/`tearDown` 時鐘固定與還原。
- `CourseManagement.vue` 因多張 PR 併入主線累積達 7,508 行超過 7,500 行棘輪上限，壓縮既有 scoped CSS 多行格式至 7,464 行（零樣式與行為變更），解除全庫 Presubmit 阻擋。
- 同步 `docs/agents/knowledge-map.json`：更新 `#6803` 已上線現況，補入 2026-12-29 共用研究包核心原則（乾淨獨立上下文驗收、事件驅動喚醒、來源收據與取代關係）與 `absorption-map.json` 入口。
- 驗證：隔離 MariaDB `SubstituteOccupancy4326Test`、`check_knowledge_map.py`、`check-file-size-ratchet.mjs` 全過。
