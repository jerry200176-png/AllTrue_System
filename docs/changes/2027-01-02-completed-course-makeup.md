## 2027-01-02 — fix(scheduling): 已完課堂數制合約尚有未用已購堂數時，允許於歷史課程直接補課／補登（#6996）
<!-- release-notes: silent_ship=silent-2027-01-02-completed-course-makeup -->
<!-- silent-reason: 補齊已完課堂數制合約取消單堂後的歷史課程直接補課入口與結案鎖定防線，不影響既有續課與結清規則。 -->

- `StudentClassController::detectAddSessionConflict`：明確阻擋已退費（`refunded`）、確認不收（`waived`）、提前結清／調整結案（`settled`、`settled_pending`、`usage_settled`、`contract_amended`、`settlement_locked_at`）與試聽已轉正式（`converted_trial`）課程補課（回 `409 COURSE_CLOSED_NO_ADD_SESSION`）；已完課（`completed`）堂數制合約尚有未用已購堂數時允許直接補課，堂數與金額不變。
- `courseMoneyState.js` 與 `CourseManagement.vue`：新增 `canMakeupClosedCourse`，於歷史課程卡片與「更多」選單顯示「補課／補登」入口，不必先恢復整門課。
