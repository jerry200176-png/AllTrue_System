## 2026-12-13 — test(ci): 三個會隨機紅的測試修好，漏登記的寫入路由在推送前就擋下
<!-- release-notes: silent_ship=silent-2026-12-13-flaky-tests-and-route-check -->
<!-- silent-reason: 只改測試與推送前檢查，沒有產品變更 -->
- 測試學生的編號改成依序遞增，不再隨機抽號撞號；家長進度摘要測試固定在中午，晚上 11 點後跑也會過。
- `agent-prepush.sh`：新增或移除寫入路由卻沒改 `write_route_inverses.txt` 就擋下。倒帶 12 月的 8 次真實變更全部抓到，近 40 次路由變更沒有誤報。
