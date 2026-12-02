## 2026-12-02 — feat(schedule): 新莊與新莊中平共用教室，不必再選「上課分校」（#5855 第二步）
<!-- release-notes: staff_update=staff-2026-12-02-one-site-rooms -->
- 排課表單的教室清單（`GET /rooms?branch_id=&shared=1`；教室管理頁不帶這個參數，維持只列本校、名稱不加註）：同一上課地點的分校會一起列出，另一校的教室名稱後面加上分校名；存檔時的教室檢查（新增課程、編輯課程、報名、方案）同樣接受同地點另一校的教室。其他分校不變。
- 課程歸屬：沒有設定上課分校的課，原本「教室在哪一校就算哪一校」；現在教室若在同地點的另一校，課程仍留在學生所屬分校的行事曆、課程管理與堂次清單（`TeachingCampus::listCampusSql`，五處清單共用）。同地點以外的教室仍依教室分校。
- 「上課分校」欄位：同地點的分校之間不再提供這個選項（`/campuses` 的 `partner_campuses` 不列出；後端收到也存成空值）。正式環境這兩校目前沒有任何課程使用這個欄位。
- 未變更：學費、帳單與老師薪資的歸屬；老師仍需綁定學生所屬分校才能選（兩校多數老師已兩邊都綁）。
- 測試：`TeachingCampusCalendarAndAuditTest::test_a_course_in_a_same_site_room_stays_on_the_students_campus`、`RoomControllerTest::test_index_lists_rooms_of_the_same_site`、`TeachingCampusPartnerTest`（同地點不列出合作分校）。Refs #5855
