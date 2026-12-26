## 2026-12-26 — feat(line): 家長傳來的 LINE 文字先存下來（#6440 第 1 步）
<!-- release-notes: silent_ship=silent-2026-12-26-line-parent-message-log -->
<!-- silent-reason: 各分校開關預設關閉，也還沒有畫面；教職員和家長看不到任何改變 -->

- 分校 LINE 官方帳號收到一對一文字時，存一筆：分校、當時綁定的本分校學生、文字、傳送時間。LINE 重送同一則只存一次。
- 不回覆、不推播。沒綁定的人只存遮過的文字，不存 LINE 識別碼，本分校學生的姓名也遮掉；一樣只有原本的綁定說明。
- 存之前先遮：電話、驗證碼、6 位以上數字、16 碼代碼、信箱。認不出來會留著的列在 `docs/REF_PRIVACY_DATA_INVENTORY.md`。
- 不存：以「綁定」開頭的訊息、群組、貼圖、圖片。寫入失敗時記錄只留錯誤類別，不含文字。
- 保存 90 天，`privacy:prune-logs` 每天清除；超過 90 天才重送的不再存。這項清除沒排程時，開關打開也不會存。資料表還沒建立時，webhook 和清除都照常運作。
- 家長在 LINE 收回訊息：立即清空文字、寄件人和學生，只留訊息 ID，重送或先後顛倒都不會存回來。開關關掉時收到收回也一樣處理，之後再開啟也不會存回來。
- 刪除學生時，寄件人名下有這位學生的訊息一起清空，同樣只留訊息 ID，重送也不會存回來；訊息和刪除同時發生也一樣。
- 開關：`FEATURE_LINE_PARENT_MESSAGES_CAMPUS_{分校}`，預設全關。開任何分校前，要先告知家長，並確認每日清除有在跑。
- 新增資料表 `line_parent_messages`（只新增，不動既有資料）。回復：關掉開關或還原 PR；新表保留，但還原 PR 後每日清除也會停，要另外刪掉已存的訊息。
- 驗證：`LineParentMessageLogTest`、`PruneSystemLogsTest`、`SchedulerEvidenceTest`（每晚清除結果多了 `line=` 這一欄，健康檢查要讀得懂）、`StudentPurgeOrphanPiiTest`。
