## 2026-12-28 — fix(scheduling): 共用堂數排滿時，臨時加課會自動換掉最遠的一堂週課（in-app #693）
<!-- release-notes: staff_update=staff-2026-12-28-shared-pool-make-room -->
- 問題：固定每週上課的科目會把共用方案剩下的堂數排到最後一堂，另一科要臨時加一堂只看到「請先續課」；取消週課也騰不出位子（會自動補回）。
- 修正：排滿時手動加課，系統會讓出自己排的、最遠的一堂週課，預約視窗先寫明換掉哪一堂。
- 手動排的課不會被換掉；整個方案都是手動排的課時，仍然要先續課。
- 不動帳單、扣堂與剩餘堂數。沒有 migration、不改既有資料。
- 測試：`ManualSessionBookingTest::test_full_shared_pool_gives_up_its_farthest_weekly_lesson_for_a_hand_booked_one`。
