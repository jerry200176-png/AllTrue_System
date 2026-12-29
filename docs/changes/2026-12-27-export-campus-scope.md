## 2026-12-27 — fix(export): 匯出只含自己分校的資料
<!-- release-notes: staff_update=staff-2026-12-27-export-campus-scope -->

- 帳單匯出與學生課程匯出改為依呼叫者可管的分校範圍；總管理者不變。
- 沒有新公式、沒有 migration、不改資料。
- 驗證：`ExportCampusScopeTest`。
