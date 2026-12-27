---
question: "加購或續報時說已有同科目課程，怎麼辦？"
asks:
  - "說學生已有進行中的課程"
  - "新增課程跳出已有相同科目"
  - "續報被擋說重複"
  - "同一科想開第二門課"
audiences: [director]
screen: students
evidence:
  - "frontend/src/components/EnrollmentConflictDecisionModal.vue:13-133"
  - "frontend/src/lib/enrollmentConflictDecision.js:1-36"
  - "backend/app/Services/EnrollmentService.php:610-716"
  - "backend/app/Services/Billing/ContractRenewal.php:930-947"
verified_at: "2026-12-27"
status: ready
---
這是在提醒同一科還有進行中的課，避免重複開課。要接著上，請在跳出的視窗按那門課旁邊的「續課」，不要另外新增。

真的要分開，例如同科不同老師，就在下面填原因，按「建立獨立課程」。視窗若有「建立下一期續報」，會用你剛填的內容另開一期，但不會和舊課連在一起。舊課其實不上了，請先到「課程查找」把它結束再新增。續課時說「偵測到相同」的批次，代表可能已經續過，先查一下那一期。
