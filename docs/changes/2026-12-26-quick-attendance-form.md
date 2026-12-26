## 2026-12-26 — fix(attendance): 老師和主任補建堂次時帶入學生與上課時間
<!-- release-notes: staff_update=staff-2026-12-26-quick-attendance-form -->

- 老師及主任從「補建並點名」選擇學生的課程，使用相同的學生、課程和時分格式送出。收到相符的點名結果後再更新今日清單。
- 沿用現有授課權限、到班核課和重複點名保護。沒有自動補登或回填舊資料。
- 驗證包含瀏覽器操作和既有 AttendanceAdHocSessionTest。回滾時還原這次前端修改，已完成的點名保留。
