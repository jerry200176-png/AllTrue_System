## 2026-12-12 — perf(nav): 小紅點每分鐘只更新一次
<!-- release-notes: silent_ship=silent-2026-12-12-badge-poll-once -->
<!-- silent-reason: 畫面與更新頻率不變，只是不再每分鐘向伺服器重複詢問同樣的數字 -->
- 聊天、意見回報、主任待審、課表差異、家長回饋和待填評量的數字，原本由三個計時器各問一次；`refreshUnreadNotifications` 已經全部包含，刪掉另外兩個計時器與它們的設定。
