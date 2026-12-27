---
question: "段考成績去哪裡登記？"
asks:
  - "段考分數在哪裡填"
  - "月考成績登記"
  - "老師看不到段考登分"
  - "學校考試成績輸入"
audiences: [director]
screen: exam-grades
evidence:
  - "frontend/src/pages/ExamGradesPage.vue:1-77"
  - "frontend/src/pages/ExamGradesPage.vue:118-163"
  - "frontend/src/pages/ExamGradesPage.vue:165-282"
  - "frontend/src/lib/examScoreStudentFilter.js:17-36"
  - "backend/app/Http/Controllers/ExamRoundController.php:299-345"
  - "backend/app/Http/Controllers/ExamRoundController.php:678-727"
verified_at: "2026-12-27"
status: ready
---
在左邊選單的「段考成績」。

1. 主任先按「開新段考」，填標題、考試日、登分截止、適用年級和科目，按「建立」。
2. 在那一場按「發布」。沒發布，老師看不到，也不能登分。
3. 主任或老師按「登分」，輸入分數後，每位學生各按一次「儲存」。

老師只看得到自己有教、年級符合的學生；過了截止日或段考關閉後，老師就不能改，主任還可以改。

少了科目，主任在那場的「⋯」選「編輯」，按「加科目」。找不到學生，先看年級有沒有設對、課程是不是還在進行中。
