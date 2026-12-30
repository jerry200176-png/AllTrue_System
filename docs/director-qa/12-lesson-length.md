---
question: "一堂不是兩小時（1 或 1.5 小時）怎麼建？堂數、科目數怎麼算？"
asks:
  - "一堂一小時怎麼設定"
  - "1.5小時的課怎麼建"
  - "一個半小時算幾堂"
  - "上課時間不是兩小時堂數怎麼扣"
audiences: [director]
screen: students
evidence:
  - "frontend/src/components/UniversalClassScheduler.vue:462-503"
  - "frontend/src/components/UniversalClassScheduler.vue:540-550"
  - "frontend/src/components/CourseEditForm.vue:148-160"
  - "frontend/src/pages/SubjectUnitsTimelinePage.vue:311-319"
  - "backend/app/Http/Controllers/FinanceController.php:236-245"
  - "backend/app/Http/Controllers/FinanceController.php:318-392"
verified_at: "2026-12-27"
status: ready
---
新增課程時，在「預設上課時長（小時）」填 1 或 1.5 就可以。

堂數：一般是上一次扣一堂，不管一堂多長。如果「更多設定」裡看得到「扣堂方式」，可以改選「依實際上課時長換算」，再填這門課的標準一堂幾分鐘；這個選項不是每間分校都開放。

老師的科目數看時數，不看堂數：時數乘上班型倍數，一對一 1.5、一對二 0.75、一對三 0.5、輔導和試聽 0.5，月底核薪再把總和除以 8。
