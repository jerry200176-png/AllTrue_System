## 2026-12-27 — 刪除課程或學生前檢查點名、扣堂和核准評量
<!-- release-notes: staff_update=staff-2026-12-27-preserve-course-history -->
- 刪除課程或學生前，同時按課程和堂次查核共用堂數、課程扣堂、點名與已核准且未作廢的評量。保留已沖銷的扣堂流水。
- 整批刪除遇到需保留的紀錄時，整批都會保留。可以改用結束課程或停用學生。
- 不改寫歷史紀錄。未使用且只有評量草稿的課程仍按原本規則處理。
- 同時核准、轉校、調課或更換老師時，先確認最新歸屬。資料有異動請重新整理後核對。已核准評量和家長回饋都會留在原本的課程。
- 不同學生的留言歸屬不一致時暫停刪除。合法清除同一學生的未核准草稿與相關個資，沿用原流程。
- 驗證涵蓋 CourseHistoryApprovalRaceTest、StudentClassDestroyBillingTest、StudentPurgeOrphanPiiTest 和 StudentsListRows。
- 如需回復，先暫停刪除操作，還原本次程式與文案，再核對課務與帳務紀錄。沒有資料庫結構變更。
