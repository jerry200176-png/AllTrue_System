## 2026-12-12 — fix(courses): 自動結案的判斷收緊，仍在試跑（#6187）
<!-- release-notes: silent_ship=silent-2026-12-12-auto-close-rule-tighter -->
<!-- silent-reason: 排程仍是試跑，不寫入任何資料，畫面不變 -->

- 「已完課」改用課程清單同一個判斷（`StudentClassActivity`）：依帳單算是否收齊、堂數重新計算，不看存的計數。
- 另外不結案：有待確認入帳的回報、有沒點名的課、曾被人工恢復過的課。
- 排程維持 `--dry-run`；看過新的試跑筆數再決定是否開啟。
