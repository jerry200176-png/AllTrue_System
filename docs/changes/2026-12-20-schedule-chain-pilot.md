## 2026-12-20 — feat(scheduling): 新店、大安、木柵、興隆先試「幫我看怎麼挪」（#6468）
<!-- release-notes: silent_ship=silent-2026-12-20-schedule-chain-pilot -->
<!-- silent-reason: 只有四個分校看得到，直接通知那四位主任；全分校公告會讓其他主任找不到按鈕 -->
- 行事曆「調課」：新時間被佔住時多一顆「幫我看怎麼挪」，提出最多 3 種挪法，主任按「就這樣排」才會改。其他分校不變。
- 關掉一個分校：正式環境設 `FEATURE_SCHEDULE_CHAIN_CAMPUS_<分校編號>=false` 後重建設定快取，或 revert 這個 PR。
