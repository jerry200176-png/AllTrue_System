## 2026-12-27 — 家長回饋統計依課程核對已核准評量
<!-- release-notes: staff_update=staff-2026-12-27-feedback-course-owner -->
- 統計已核准評量與待回覆清單時，依課程核對學生。未另外填寫學生的評量也能列入。
- 已作廢的評量不計入。學生和課程對不上時，停止該筆回饋操作，保留原紀錄供核對。
- 既有留言與學生、課程、堂次、老師或校區衝突時，保留原串，停止顯示與回覆。家長和員工的清單、未讀及待回覆筆數一起排除。
- 讀取、回覆和標記時重新核對評量歸屬。回覆與已讀狀態一起儲存。通知前再次核對，學生轉校或評量更換老師時會略過舊通知。
- 週報依同一週上課的評量計算回覆率。補回上週的留言仍會顯示未讀。
- 驗證涵蓋 ParentLearningRecordFeedbackTest、LearningRecordFeedbackFilterTest 和 ParentFeedbackAwaitingReplyTest。
- 如需回復，還原這次程式與文案，暫停使用該統計直到重新核對。不變更歷史資料。
