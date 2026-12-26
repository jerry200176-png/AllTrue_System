## 2026-12-26 — feat(line): 家長綁定一次，同手機的兄弟姊妹一起綁好（#6695）
<!-- release-notes: staff_update=staff-2026-12-26-line-siblings-bound-together -->

- 家長在分校 LINE 傳「綁定 學生姓名 家長手機」（或學生代號＋手機）成功後，同分校、在學、聯絡手機是同一支的其他孩子一起綁定，回覆列出這次綁了哪幾位。重打一次已綁過的孩子，也會補齊還沒綁的兄弟姊妹。
- 不會一起綁：別的分校、停用的學生、手機不同或沒有登記手機的學生、掃 QR 綁定的（掃碼沒有核對手機）。姓名或手機不符時，一位都不綁，回覆和以前一樣。
- 主任解除過綁定的孩子不會被自動綁回來，家長要自己再打那個孩子的名字才會重新綁定（和以前一樣）。新指令也守同一條。
- 「產生綁定 QR」從分校 9 擴大到 9、15、16、17 試用。關掉某一校：正式環境設 `FEATURE_PARENT_BINDING_PAIRING_CAMPUS_<分校>=false` 後重建設定快取。
- 新指令 `line:bind-siblings` 補現有的家庭：預設只預覽，只印各分校的 LINE 使用者數與綁定數；`--apply` 才寫入（正式環境另需 `--force` 和 `ALLOW_PROD_REPAIR=1`）。沒有排程，也還沒有在任何地方執行過。它只看用手機驗證過的綁定，而且兩個孩子的聯絡手機要完全相同。
- 綁定的寫入集中到 `LineBindingWriter`，網頁回呼和指令共用；每筆照舊寫稽核。沒有 migration。驗證：`LineSiblingBindingTest`、`FeatureFlagCacheTest`。
