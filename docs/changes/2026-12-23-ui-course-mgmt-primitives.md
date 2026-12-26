## 2026-12-23 — refactor(ui): 課程管理復原對話框與儲存錯誤提示改用共用元件（#4989）
<!-- release-notes: silent_ship=silent-2026-12-23-ui-course-mgmt-primitives -->
<!-- silent-reason: 只將內部對話框與錯誤提示切換為共用 shadcn-vue 元件並移除過期遺留清單項目，流程、文字與互動行為維持一致，教職員無需改變操作方式 -->
- `RestoreCancelledSessionDialog` 改用共用 `Dialog`、`Input`、`Label`、`Button` 與 `Alert`（Esc 與點外部於送出中鎖定、按鈕高度至少 44px），移除 `AtDialog` 相依。
- `CourseSaveErrorAlert` 改用共用 `Alert` 與 `Button`，移除專屬 scoped CSS 與 `AtInlineAlert` 相依。
- 從 `scripts/ui-legacy-pages.json` 移除上述兩檔及已完成遷移的 `ConfirmDialogHost.vue`。
