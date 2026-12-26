## 2026-12-26 — fix(scheduling): 未上課預覽先核對指定的結案依據（#6627）
<!-- release-notes: silent_ship=silent-2026-12-26-lesson-closure-preview -->
<!-- silent-reason: 僅調整既有管理介面的程式預覽，沒有更改教職員畫面 -->

- 預覽 `POST /api/v1/admin/lessons/mark-not-held` 時，可在 `confirmations` 為指定的 `class_session_id` 帶入 `basis=contract_closed_before_lesson`。缺結案時刻或未早於上課時間，該堂會顯示 `eligible=false` 及 `contract_not_closed_before_lesson`。結案日期、目前已停課都不足以證明。
- 不帶依據仍列候選。有紀錄、結清鎖定或跨分校時維持既有拒絕原因。被拒的堂次要重新預覽，不能在寫入時換依據放行。正式操作仍需個別確認並在交易中重查。
