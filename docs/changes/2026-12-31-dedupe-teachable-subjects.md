## 2026-12-31 — fix(subjects): 老師註冊頁只顯示共用科目，並區分跨校同名自建科目（#6938）
<!-- release-notes: silent_ship=silent-2026-12-31-dedupe-teachable-subjects -->
<!-- silent-reason: 修正公開註冊科目重複與跨校同名辨識的介面缺陷，無新增操作步驟 -->
- 為什麼：公開端點 `GET /api/v1/subjects-public` 誤呼叫 `buildList(null)`，將各分校自建科目全部回傳給老師註冊頁，導致畫面上出現重複的「地科」「自然」並混入他校私有科目；跨校老師與總部畫面也缺少同名科目分校標示。
- 做了什麼：
  - `SubjectController::indexPublic()` 改傳 `buildList([])`，嚴格只回傳共用科目（`CampusID IS NULL`），並在 `buildList()` 內對同範圍正規化同名資料列去重（保留最小 `id`）。
  - 補齊 `SubjectApiTest` 負向回歸測試（排除分校私有科目與同義名稱去重）。
  - 新增 `frontend/src/lib/subjectLabels.js` 共用函式，在 `Register.vue`、`ProfileCenterPage.vue`、`TeachersList.vue` 僅於可見清單內存在跨校同名科目時附加 `（分校名）`，避免勾選錯誤 `subject_id`。
