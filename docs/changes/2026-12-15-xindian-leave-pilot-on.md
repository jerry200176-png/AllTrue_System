## 2026-12-15 — 四間試點分校（興隆、木柵、新店、大安）啟用 `#6224` 老師請假確認與系統篩選無衝堂補課時段

<!-- release-notes: staff_update=staff-2026-12-15-xindian-leave-pilot-on -->

- **四校一起啟用（`#6224`）**：`config/leave_teacher.php` 將 `LEAVE_TEACHER_STAGE_CAMPUS_IDS` 預設值設為 `9,15,16,17`（新店、大安、木柵、興隆，與 TrueFit／主任 AI 試點分校一致），其餘分校維持原主任流程，且仍可透過環境變數即時停用。
- **系統自動篩選無衝堂補課時段供老師勾選**：`ExceptionWorkflowCandidateGenerator::preview()` 與 `LeaveTeacherStageService::suggestSlots()` 於唯讀查詢時自動比對老師課表、名額容量、跨分校行程與學生自身所有合約課表，預先篩選出最多 5 個不撞堂、不衝堂的可補課時段；老師在教學工作台直接勾選送出（或選「僅確認請假交分校安排」），送出時後端仍於交易鎖內再次防撞檢查。
