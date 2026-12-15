## 2026-12-14 — 開放興隆、木柵、新店、大安老師使用 TrueFit 工作台並串接既有學習脈絡（#6223）
<!-- release-notes: staff_update=staff-2026-12-14-truefit-four-branch-pilot -->

- 興隆（17）、木柵（16）、新店（9）、大安（15）四分校老師登入教務系統後，側邊欄即顯示 **TrueFit** 入口（`/#/truefit`）；其他分校老師與主任帳號不受影響。
- 補齊 TrueFit 後端分校權限 fail-closed 檢查（無分校或非試點分校一律拒絕，跨校老師僅見試點分校課次）。
- 新增唯讀 `GET /api/v1/truefit/student-context`，彙整該堂學生既有的評量與學習進度（`LearningRecord`）、同分校段考成績（`ExamScore`）、學習計畫／本週讀書任務（`#4970`、`#5269`）及前次 TrueFit 診斷／補強／精熟紀錄，不重複建資料表、不寫入正式帳務或評量。
- 停用方式：設定 `TRUEFIT_V1=false`（全部關閉）或 `TRUEFIT_CAMPUS_IDS=""`（關閉分校範圍），或還原本 PR。
