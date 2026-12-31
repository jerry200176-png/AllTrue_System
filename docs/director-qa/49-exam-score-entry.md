---
question: "段考成績去哪裡登記？"
asks:
  - "段考分數在哪裡填"
  - "月考成績登記"
  - "老師看不到段考登分"
  - "學校考試成績輸入"
  - "國小、國中、高中的段考科目怎麼選？有沒有辦法不要顯示那麼多"
  - "國小段考科目太多，小一小二可以只考國語數學嗎"
audiences: [director]
screen: exam-grades
evidence:
  - "frontend/src/pages/ExamGradesPage.vue:1-77"
  - "frontend/src/pages/ExamGradesPage.vue:118-164"
  - "frontend/src/pages/ExamGradesPage.vue:165-282"
  - "frontend/src/components/exams/ExamSubjectPicker.vue:18-89"
  - "frontend/src/lib/examScoreStudentFilter.js:17-36"
  - "backend/app/Http/Controllers/ExamRoundController.php:18-25"
  - "backend/app/Http/Controllers/ExamRoundController.php:50-90"
  - "backend/app/Http/Controllers/ExamRoundController.php:246-271"
  - "backend/app/Http/Controllers/ExamRoundController.php:310-340"
  - "backend/app/Http/Controllers/ExamRoundController.php:688-727"
verified_at: "2026-12-31"
status: ready
---
到「段考成績」，主任按「開新段考」，填標題、日期和登分截止，勾選適用年級就會帶入常用科目。

小一、二先列國語、數學，小三到六加英文、社會、自然。國中先列國文、英文、數學、社會、自然。高中段考科目先列國文、英文、數學。同場選不同年級會列共同科目。要加物理、歷史等，按「加科目」。不考的可「移除」。既有場次保留原科目和成績，要調整可從「⋯」→「編輯」進入。

按「建立」再「發布」，老師才看得到。按「登分」，每位學生填完按「儲存」。老師只看到自己有教且年級符合的學生。過了截止日或場次關閉後，只有主任能改。
