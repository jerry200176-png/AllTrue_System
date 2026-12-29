## 2026-12-29 — refactor(ui): 課程查找「提前結束／調整合約總堂數」與「撤銷調整」視窗改用共用視窗版型
<!-- release-notes: silent_ship=silent-2026-12-29-ui-tpl-contract-amendment-dialogs -->
<!-- silent-reason: 兩個合約調整視窗只換成共用視窗外觀與排版，欄位、文字與流程不變，教職員不需要採取新動作 -->

- `ContractAmendmentModal`、`ContractAmendmentRevertModal` 改用共用 `FormDialog`、`Alert`、`Skeleton` 與表單欄位；影響預覽、警示與伺服器錯誤留在視窗內，手機直向底部按鈕固定在畫面內並至少 44px。
- 已填原因時按 Esc／取消會先詢問是否放棄；送出或預覽進行中不可關閉。
- 移出 `scripts/ui-legacy-pages.json`、刪除兩個元件的 scoped CSS；版面守門新增 `course-contract-amendment-dialog`、`course-contract-revert-dialog`。
- 無 API、權限、帳務或排課邏輯變更。
