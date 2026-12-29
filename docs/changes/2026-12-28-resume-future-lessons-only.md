## 2026-12-28 — fix(scheduling): 恢復課程只排回今天以後的課（#6779）
<!-- release-notes: staff_update=staff-2026-12-28-resume-future-lessons -->
- 問題：暫停幾週後恢復，暫停期間已過去的課會變回「已排」，成了沒人點名的逾期課，接著退費、轉給手足、跨科轉用都被「請先點名」擋住。
- 修正：恢復時只排回今天以後的課；暫停當下已經開始、還沒點名的課照舊排回，讓主任補點名。已過去又沒開始的課維持取消。
- 沒有 migration、不改既有資料、不改金額。
- 測試：`MonthlyPauseVsEndTest`。
