## 2026-12-16 — 夜間整理遇到無法搬移的舊附件時保留原檔並繼續處理其他項目（#6387）

<!-- release-notes: silent_ship=silent-2026-12-16-legacy-attachment-storage -->
<!-- silent-reason: Internal nightly maintenance and operational counts only. No staff action, user-facing message or upload change. -->

- 搬移前比對內容，同一位置已有不同檔案時保留兩份。單筆搬移或目錄列舉失敗時，其餘附件與頭像仍能繼續整理，排程回報失敗並保留待重試的來源。
- 排程摘要分列已處理的資料列、附件與頭像，搬移失敗僅紀錄類別與件數。主機寫入狀態須另由實際排程結果確認。
