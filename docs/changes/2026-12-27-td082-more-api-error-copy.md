## 2026-12-27 — fix(ui): 刷卡綁定、補課取消等英文錯誤提示改成中文（TD-082，#6541）
<!-- release-notes: silent_ship=silent-2026-12-27-td082-more-api-error-copy -->
<!-- silent-reason: 只是少數錯誤提示的文字從英文換成中文，沒有任何流程或規則改變 -->

- 刷卡已對應過、卡片已綁定、學生不在學、補課不能取消、輪次已關閉等情況，提示改為中文，不再顯示英文原文。
- 只改提示文字，沒有 migration。驗證：`humanizeApiErrorMessage.test.js`。
