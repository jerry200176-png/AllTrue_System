## 2026-12-26 — fix(attendance): 同一位學生同一時段不能記第二堂已上課，舊的每天查得到（#6665）
<!-- release-notes: staff_update=staff-2026-12-26-student-slot-already-held -->

- 補登、加課、點名、改狀態、改時間、復原、建立方案時，如果這位學生同一天、時間重疊的時段已經有一堂「已上課／完成／遲到」，就拒絕（422，`student_slot_already_held`）。不論那堂在哪一份合約、合約有沒有停止。訊息寫出日期、時段和老師，並請人用「改到其他合約」移那一堂。
- 檢查放在 `ClassSession` 存檔的共用位置，不是每個入口各寫一份。先鎖學生，再用鎖定讀取核對，兩個人同時送出只會成功一個。
- 不擋：同一堂再改狀態、同一個團班方案同時開始的科目（FR-003，只扣一堂）、時間剛好相接的課、把已上過的課移到同一位學生的其他合約；總部復原「重疊課處理」時，會照原樣放回那一堂（資料檢查會再列出來）。
- 行為改變：不是團班的共用方案，建立時兩科補登同一天同一時段，以前會收下並扣兩堂，現在會拒絕。
- 一般刷卡遇到這種情況，到班紀錄照留（自修）；簽退補登跳過那一堂。跨校刷卡回覆拒絕原因。
- `GET /api/v1/admin/data-checks` 新規則 `student_two_held_lessons_same_slot`（`action`，只有編號和日期），夜間檢查同名計數；兩者和上面的檢查讀同一份 `HeldClassSessionOverlap`。
- 沒有新表、沒有 migration，不改也不刪現有的重複資料。驗證：`HeldClassSessionOverlapTest`、`HeldClassSessionOverlapRaceTest`。
