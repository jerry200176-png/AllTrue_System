---
question: "兼任薪資可以加行政加給、或依學生人數設不同時薪嗎？"
asks:
  - "行政加給在哪裡加"
  - "兼職老師加給"
  - "一對二時薪可以不同嗎"
  - "依人數設定時薪"
audiences: [director]
screen: parttime-payroll
evidence:
  - "frontend/src/components/ParttimeAdminBonusField.vue:44-59"
  - "frontend/src/components/ParttimeAdminBonusAdd.vue:23-35"
  - "frontend/src/pages/ParttimePayrollPage.vue:382-405"
  - "frontend/src/pages/ParttimePayrollPage.vue:458-497"
  - "backend/app/Http/Controllers/ParttimePayrollAdminBonusController.php:1-154"
  - "backend/app/Http/Controllers/FinanceController.php:1964-2070"
verified_at: "2026-12-27"
status: ready
---
行政加給可以；依人數設不同時薪不行。

行政加給：到「報表與薪資」→「兼職薪資」，選月份，點老師姓名，填「行政加給」金額和原因，按「儲存」。一位老師一個月一筆。當月沒上課的老師，用「新增行政加給」選。

時薪：只能依高中、國中、國小、輔導設定。全分校在「薪資計算設定」，單一老師點開後按「個別費率」。

人數：同時段每多一位學生，系統會自動加一筆固定加給，金額在畫面上只能看，不能改，也不能另外設一對二、一對三的時薪。需要的話，請用「意見與建議」提出想要的算法。
