---
question: "老師看得到家長留言嗎？"
asks:
  - "家長留言老師會收到嗎"
  - "老師可以回家長嗎"
  - "家長回覆老師看得到嗎"
  - "家長留言只有主任看得到嗎"
audiences: [director]
screen: learning
evidence:
  - "frontend/src/pages/LearningRecordsPage.vue:33-50"
  - "frontend/src/pages/LearningRecordsPage.vue:234-238"
  - "frontend/src/pages/LearningRecordsPage.vue:668-697"
  - "backend/app/Http/Controllers/LearningRecordFeedbackController.php:88-122"
  - "backend/app/Http/Controllers/LearningRecordFeedbackController.php:238-283"
  - "backend/app/Http/Controllers/LearningRecordFeedbackController.php:622-637"
verified_at: "2026-12-27"
status: ready
---
看得到，但只限自己那堂評量下面的留言。老師在「課表與評量」的「家長回覆」分頁看，也可以直接回覆。

主任在「學習評量」的「家長留言」分頁，看得到分校所有老師的留言，也能回覆；可以用「尚未回覆」「新留言」篩選。老師和主任的回覆家長都看得到，內部的事請不要寫在這裡。
