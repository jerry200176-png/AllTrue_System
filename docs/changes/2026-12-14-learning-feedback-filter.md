## 2026-12-14 — 評量頁點選家長留言篩選自動切至全部狀態（Refs #6346）
<!-- release-notes: staff_update=staff-2026-12-14-learning-feedback-filter -->

### 變更摘要
- `frontend/src/lib/learningRecordTarget.js`：新增 `feedbackFilterTransition`，在點選「新留言／有留言／尚未回覆」時自動將狀態切到「全部」、解除 90 天視窗並清除「未填」篩選，避免在「待審核」分頁下交集恆為 0。
- `frontend/src/pages/LearningRecordsPage.vue`：於 `watch(feedbackFilter)` 套用上述轉換，並在老師檢視家長留言篩選時收起「課表」區塊，讓留言立即呈現於首屏。
