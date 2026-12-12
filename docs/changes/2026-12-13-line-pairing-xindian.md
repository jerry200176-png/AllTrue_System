## 2026-12-13 — feat(line): 新店先開「產生綁定 QR」（#1441）
<!-- release-notes: silent_ship=silent-2026-12-13-line-pairing-xindian -->
<!-- silent-reason: 只有一個分校看得到，直接通知那位主任；全分校公告會讓其他主任找不到按鈕 -->
- 只有分校 9。學生資料的 LINE 區多一顆「產生綁定 QR」，家長掃碼後按送出即完成綁定，不用打姓名和手機。
- 關掉：正式環境設 `FEATURE_PARENT_BINDING_PAIRING_CAMPUS_9=false` 後重建設定快取，或 revert 這個 PR。
