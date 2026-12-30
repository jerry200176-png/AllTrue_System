---
question: "兼任老師同一天上兩科，薪資只算一科，怎麼查？"
asks:
  - "兼職薪資少算一堂"
  - "老師上兩堂只算一堂錢"
  - "兼任鐘點少一科"
  - "薪資有一堂是 0 元"
  - "老師薪水少一堂"
audiences: [director]
screen: parttime-payroll
evidence:
  - "frontend/src/pages/ParttimePayrollPage.vue:79-110"
  - "frontend/src/pages/ParttimePayrollPage.vue:232-305"
  - "backend/app/Http/Controllers/FinanceController.php:1375-1410"
  - "backend/app/Http/Controllers/FinanceController.php:1592-1655"
  - "backend/app/Http/Controllers/FinanceController.php:1964-2085"
verified_at: "2026-12-27"
status: ready
---
先看是「沒算到」還是「同時段合併」。到「報表與薪資」→「兼職薪資」，選月份，點老師姓名看每一堂。

・少一堂：多半是沒點名。上方會列出已結束但沒有點名的課，到「出缺勤」補點名就會算。
・有列出來但是 0 元：兩堂時間重疊。同時段只算一份時薪（取較高的），每多一位學生加一筆固定加給，錢記在其中一堂。
・兩堂時間其實沒重疊：看上課時間有沒有排錯，先改課表。

也要確認那堂的老師是不是他、是不是在別的分校上課。「已鎖帳」的月份不會再變，需要更正請回報總部。
