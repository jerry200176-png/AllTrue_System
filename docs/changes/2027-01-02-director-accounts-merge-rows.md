## 2027-01-02 — fix(directors): 主任管理已合併帳號改為一人一列，移除「由老師帳號授權」
<!-- release-notes: silent_ship=silent-2027-01-02-director-accounts-merge-rows -->
<!-- silent-reason: 總部 super_admin「主任管理」列表顯示整理（站內 #709／AT#6998），僅合併顯示列與簡化文案，不刪帳號、不改權限，亦不影響一般分校主任與老師流程。 -->

- `DirectorAccountController::index` 將已透過 `DirectorTeacherLinkController` 合併於同一主任的老師帳號收摺至對應主任列的 `linked_accounts`，未對應主任帳號的老師授權列維持獨立一列。
- `DirectorAccountsPage.vue` 同一個人只顯示一列，操作按鈕保留於主任帳號、帳號欄並排呈現主任與老師登入帳號，移除「由老師帳號授權」並將獨立老師兼任列改為「僅有老師帳號（可切換主任身分），請至「老師管理」維護」。
