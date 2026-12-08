## 2026-12-08 — feat(students): 整間分校月結課一次續報（in-app #462）
<!-- release-notes: staff_update=staff-2026-12-08-campus-monthly-renew -->

- 需求（in-app #462，#4809）：每個月底主任要逐一學生續報月結課，人工成本高。
- 學生管理頁上方新增「整間月結續報」：沿用原本單一學生的「月結續報」視窗與同一組 `renewal-preview`／`renew-monthly` API，課程改為全分校所有進行中的月結課（排除課輔、試聽），每列加學生姓名；已續好的課只顯示件數；預覽一次最多 4 筆。逐筆送出、失敗留在該列，權限與金額規則不變。
