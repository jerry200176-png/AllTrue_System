## 2026-12-28 — fix(billing): 暫停中的課可以跨科轉用，恢復時不會多排（#6778）
<!-- release-notes: staff_update=staff-2026-12-28-transfer-paused-course -->
- 問題：上課中的課因未來排課佔住堂數不能轉；暫停後又因「已停課」不能轉，兩邊都走不通。
- 修正：單純暫停的課可以跨科轉用；已結案的課仍拒絕，既有課程配置的規則不變。
- 暫停當天已經開始或下課、但還沒點名的堂次，不會因為暫停就被當成沒上；會先請主任恢復、點名或取消，再轉用。
- 恢復課程時，如果有堂數已轉到別科，最多只排回剩下的堂數，先排回最近的；還原轉用後再恢復，可以全部排回。
- 堂數不夠或已結案時，訊息會寫出堂數和下一步。金額換算、退費、舊欠款與其他拒絕條件不變。沒有 migration、不改既有資料。
- 測試：`SubjectCreditPreviewTest`、`SubjectCreditTransferTest`、`ExistingCourseCreditPreviewTest`。
