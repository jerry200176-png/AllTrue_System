## 2026-12-12 — chore(deps): 移除沒人用的 Repomix 工具，清掉 23 則 tar 警示（#6061）
<!-- release-notes: silent_ship=silent-2026-12-12-drop-agent-context -->
<!-- silent-reason: 只刪開發用工具，不影響系統 -->

- 刪除 `tools/agent-context`（Repomix、ast-grep）。一個月內只用過 3 次，實測壓縮沒有省到 token。
- 需要時可用 `npx` 直接執行，不必留在 repo。
