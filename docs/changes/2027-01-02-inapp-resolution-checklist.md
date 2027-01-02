## 2027-01-02 — fix(inapp): 逐項核對承諾和讀回結果後才標示已解決
<!-- release-notes: silent_ship=silent-2027-01-02-inapp-resolution-checklist -->
<!-- silent-reason: 只檢查受管回覆的內部驗收資料，教職員的按鈕、通知內容和操作都不變。 -->

- 部署檢查通過後，仍要逐項核對原承諾與讀回結果。預演和正式寫入前都會檢查，缺項、重複、不相符或過期會擋下整次回覆。
- 啟用前依 [ADR-POP-015](../pop/adr/ADR-POP-015-standing-policy-inapp-lifecycle.md) 更新送件端。原本要標示已解決且沒有清單的待辦需重新草擬、預演及核准。既有建議回覆、進度回覆和權限不變。
