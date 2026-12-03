## 2026-12-03 — feat(exam): 段考登分表提示怎麼加科目（in-app #634）
<!-- release-notes: staff_update=staff-2026-12-03-exam-subject-hint -->
- 問題：回報人以為段考只能登五個預設科目（國三社會要分歷史、地理、公民）。其實每場段考可以自訂最多 20 科，但入口只在主任的「更多操作 › 編輯」，登分的人看不到。
- 修正：登分表上方加一行說明。主任看到操作路徑，老師看到「請主任加科目」。沒有改資料或權限。
- 測試：`ExamGradesStudentSearch.test.js`「In-App #634」。
