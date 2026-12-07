## 2026-12-07 — fix(notifications): 逾期帳單通知在收到部分款項或升級急件時重新變未讀
<!-- release-notes: silent_ship=silent-2026-12-07-3963-invoice-notice-unread-on-payment -->
<!-- silent-reason: the same notice the director already has turns unread again only when the money or urgency changes; no new screen or wording -->

- 問題（#3963 第 2 點）：主任讀過一則逾期帳單通知後，家長付了一部分、或逾期天數從「催繳」進到「急件」，通知仍維持已讀，主任看不出有變化。
- 改法：`NotificationSyncService::reopenIfOwedChanged` 對帳單逾期通知多比對嚴重度與 `status`／`paid_amount`／`total_amount`；每天變動的逾期天數仍不會讓通知變未讀。
- 第 1 點（排程指令觸發員工 LINE 推播）已由 #5542 刪除員工 LINE 推播程式而不再存在。
- 測試：`TuitionReminderDirectorNotificationTest::test_invoice_notice_read_state_follows_payment_and_tier_not_day_counter`。
