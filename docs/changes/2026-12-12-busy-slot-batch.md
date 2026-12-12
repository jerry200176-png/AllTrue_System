## 2026-12-12 — perf(scheduling): 查老師空堂時，代課查詢一次查完（#6185）
<!-- release-notes: silent_ship=silent-2026-12-12-busy-slot-batch -->
<!-- silent-reason: 空堂結果不變，只減少查詢次數 -->

- 「這堂是否已由別人代課」原本每堂課各查一次，改成同一天的課一次查完，與老師月曆用同一個函式。
