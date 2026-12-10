## 2026-12-03 — fix(telegram): 「Telegram 綁定確認」解除失敗後表格不再消失 (#5029)
<!-- release-notes: silent_ship=silent-2026-12-03-telegram-review-table-after-error -->
<!-- silent-reason: 只在解除失敗（伺服器錯誤）時才看得到的小修正，操作方式不變。 -->
- 問題：解除綁定失敗時，錯誤訊息會取代整張表格，主任要重新整理頁面才能再試。（409 過期確認已在先前改為重新載入＋提示，不受影響。）
- 修正：錯誤訊息顯示在表格上方，表格保留。
- 測試：`TelegramBindingReview.test.js`「#5029: a failed 解除 shows the error and keeps the table」。
