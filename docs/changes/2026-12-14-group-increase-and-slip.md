## 2026-12-14 — 一對二／一對三加堂自動建立實體課堂與繳費單待排提示（Refs #6345）
<!-- release-notes: staff_update=staff-2026-12-14-group-increase-and-slip -->

### 變更摘要
- `backend/app/Services/Billing/BillingCountIncreasePlan.php`：放寬未付款加堂自動排課支援 `one_on_two`、`one_on_three`，沿用 `ContractSlotGuard` → `ScheduleGuardService` 既有班型人數上限與衝堂鎖定檢查；滿員或衝堂仍安全退回手動。
- `frontend/src/lib/billingDocumentView.js` 與 `frontend/src/components/BillingDocument.vue`：堂數制繳費單在「已排實體堂數 < 已購堂數」時明確顯示「已排 X 堂／共購 Y 堂（尚有 Z 堂待排課）」，不將未落庫的虛擬預排印成已確認上課日。
