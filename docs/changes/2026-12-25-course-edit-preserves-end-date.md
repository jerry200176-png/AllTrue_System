## 2026-12-25 — 堂數制課程設定頁存檔不再清空既有結束日 (#6627)
<!-- release-notes: staff_update=staff-2026-12-25-course-edit-preserves-end-date -->

- 根因：`CourseEditForm.vue` 僅對月結課程顯示結束日欄位，但 `CourseManagement.vue` 送出儲存時對堂數制課程固定帶入 `end_date: null`，導致只改開課日或其他設定時後端把既有 `EndDate` 清空。合成範例：一門結束日為 2030-03-31 的堂數制課程，只改開課日後存檔，結束日會變成空白。
- 修正：改與 `StudentsList.vue` 一致，僅月結課程帶入 `end_date`，堂數制課程省略該欄位以保留原 `EndDate`；補回歸測試（實際掛載編輯流程並檢查送出的請求）。
- 回滾：還原此 PR 即可。
