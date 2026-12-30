---
question: "評量表是我寫的，授課老師卻顯示別人，怎麼辦？"
asks:
  - "評量的老師不對"
  - "評量顯示別的老師"
  - "換老師按了不能改"
  - "評量授課老師怎麼改"
audiences: [director]
screen: learning
evidence:
  - "frontend/src/pages/LearningRecordsPage.vue:872-883"
  - "frontend/src/pages/LearningRecordsPage.vue:953-1018"
  - "backend/app/Http/Controllers/LearningRecordController.php:51-88"
  - "backend/app/Http/Controllers/LearningRecordController.php:1555-1625"
  - "backend/app/Support/LearningRecordMutableOwnership.php:89-139"
verified_at: "2026-12-27"
status: ready
---
「授課老師」顯示的是那堂課登記的上課老師，不是誰打字。先到「班級行事曆」看那堂的老師，有沒有設代課。

真的登記錯：
・評量還沒寫內容：到「學習評量」那筆按「換老師」，選新老師，按「確認更換老師」。
・評量已經有老師寫的內容：系統會鎖住，不能直接換。要先把內容複製下來，已核准的按「退回待審」，再按「刪除」，改好老師後重寫。

不想刪掉重寫，請用「意見與建議」回報學生、上課日期、現在顯示誰、正確是誰，由總部更正。老師改了可能影響薪資，請先確認那堂實際是誰上的。
