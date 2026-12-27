## 2026-12-27 — fix(course): 轉給手足只留一顆主按鈕，先看金額再確認（#6738）
<!-- release-notes: silent_ship=silent-2026-12-27-sibling-transfer-one-button -->
<!-- silent-reason: 只把「試算」和「確認」併成一顆按鈕，轉讓規則與金額算法不變，教職員照畫面按即可 -->

- 原本「確認轉給手足」在按過「試算」前是停用的，但看起來能按，主任按了沒反應。
- 現在第一次按是「下一步：看金額」，看到金額後同一顆按鈕變成「確認轉給手足」。
- 伺服器端不變。驗證：`SiblingTransferModal.test.js` 9 項通過。
