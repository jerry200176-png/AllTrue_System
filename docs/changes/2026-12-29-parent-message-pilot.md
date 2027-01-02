## 2026-12-29 — feat(line): 新店、大安、木柵、興隆試用「家長訊息」（#6440 第 6 步）
<!-- release-notes: staff_update=staff-2026-12-29-parent-message-pilot -->

- 這四個分校的開關打開：家長在分校 LINE 一對一傳來的文字會保存 90 天，主任首頁出現「家長訊息」，主任按「送出」才會回家長。其他分校不變。
- 加好友的歡迎訊息會多一句「保存 90 天」。**現有的家長要在上線前先收到分校的公告**，公告由分校在 LINE 官方帳號發，系統不會自己發。
- 總部的「分校健康」開始看得到每週統計；「看不懂的在說什麼」標題寫明是兩週合計。
- 關掉一個分校：正式環境設 `FEATURE_LINE_PARENT_MESSAGES_CAMPUS_<分校編號>=false` 後重建設定快取，或還原這個 PR。關掉後不再存新訊息、首頁的清單消失；已存的照樣在 90 天時刪除。
- 沒有資料庫變更。驗證：`FeatureFlagCacheTest`、`ParentMessageWeeksCard.test.js`。
