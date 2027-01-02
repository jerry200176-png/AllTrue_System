## 2027-01-02 — fix(parent-portal): 家長端底部選單改不透明、課表長科目名改可換行，補 Safari 與 360/375/440 驗收
<!-- release-notes: silent_ship=silent-2027-01-02-parent-mobile-nav-wrap -->
<!-- silent-reason: 家長端手機版面微調與自動驗收補強，教職員畫面不變。 -->

- `ParentPortal.vue` 底部選單（`.pp-tab-bar`）由半透明毛玻璃改為不透明 `var(--ds-canvas)`，捲動時下方文字不再透上來與選單字重疊。
- `ParentScheduleTab.vue` 剩餘堂數與近期課程科目名改為可換行（移除單行省略號裁切），344px／360px 窄螢幕不再切字。
- `parent-text-size-playwright.config.js` 新增 WebKit（Safari 核心）專案與 360、375、440px 手機版面檢查。
