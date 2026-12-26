## 2026-12-26 — feat(line): 家長傳來的 LINE 文字先存下來（#6440 第 1 步）
<!-- release-notes: silent_ship=silent-2026-12-26-line-parent-message-log -->
<!-- silent-reason: 各分校開關預設關閉，也還沒有畫面；教職員和家長看不到任何改變 -->

- 分校 LINE 官方帳號收到一對一文字時，存一筆：分校、當時綁定的本分校學生、原文、傳送時間。LINE 重送同一則只存一次。
- 不回覆、不推播。沒綁定的人也存（學生欄是空的），一樣只有原本的綁定說明。
- 不存：以「綁定」開頭的訊息（含手機或綁定碼）、群組、貼圖、圖片。寫入失敗時記錄只留錯誤類別，不含原文。
- 刪除學生時，寄件人名下有這位學生的訊息一起刪。
- 開關：`FEATURE_LINE_PARENT_MESSAGES_CAMPUS_{分校}`，預設全關。開任何分校前，要先由負責人定保存期限。
- 新增資料表 `line_parent_messages`（只新增，不動既有資料）。回復：關掉開關或還原 PR；新表保留。
- 驗證：`LineParentMessageLogTest`、`StudentPurgeOrphanPiiTest`。
