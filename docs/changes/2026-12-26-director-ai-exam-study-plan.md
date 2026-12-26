## 2026-12-26 — feat(mcp): 主任 AI 新增「學生段考讀書規劃」唯讀工具 (#6469 #6223)
<!-- release-notes: staff_update=staff-2026-12-26-director-ai-exam-study-plan -->
- 主任與總部管理員可透過外部 AI 助理的 `exam_study_plan` 唯讀工具，依單一學生的學籍學校與年級查詢已登記的未來段考日期、各在學科目考前實際可上堂數，以及既有學習計畫依實際課堂倒排的各段考進度、複習堂保留與缺堂預警（老師帳號不可見亦不可呼叫）。
- 直接沿用既有 `StudentExamPeriodResolver`、`LearningPlanCalendar` 與 `LearningPlanScheduler::scheduleBySessions()`，不另建第二套排程規則、不寫入資料庫也不自動改課。
- 隱私保護：師生姓名沿用遮罩加編號、絕不回傳聯絡／家長／老師備註等自由文字；學校名稱僅於符合對照表公認校名時才回傳，計畫標題、單元／超額單元名稱改以固定序號與編號呈現，自訂段考標題與非標準科目名亦改用白名單或固定代稱；缺學校、缺段考或無學習計畫時於 `missing_requirements` 明確標示。
- 回滾：還原這個 PR；沒有資料庫變更。
