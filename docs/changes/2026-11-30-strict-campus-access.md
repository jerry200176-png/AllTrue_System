## 2026-11-30 — fix(authz): 銀行對帳與科目管理共用嚴格分校存取檢查
<!-- release-notes: silent_ship=silent-2026-11-30-strict-campus-access -->
<!-- silent-reason: 內部權限檢查抽離至共用 ChecksCampusAccess trait，僅收緊非法 campus_id=0，正常使用者介面無異動。 -->
- 銀行對帳與科目管理改用共用分校存取檢查，移除重複實作並拒絕無效的 0 號分校。
