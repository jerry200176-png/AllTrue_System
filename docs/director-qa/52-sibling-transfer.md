---
question: "剩下的堂數怎麼轉給手足？"
asks:
  - "轉給手足的功能現在如何使用"
  - "合約調整找不到轉給手足的按鈕"
  - "轉給手足在哪裡"
  - "手足轉讓怎麼操作"
  - "手足之間怎麼轉堂數"
  - "哥哥剩下的課可以轉給弟弟嗎"
  - "剩下的堂數可以給妹妹嗎"
  - "沒上完的課可以給兄弟姊妹用嗎"
  - "轉給手足可以只轉幾堂嗎"
  - "手足轉課剩下的錢怎麼算"
  - "為什麼不能轉給手足"
  - "能跨分校轉給手足嗎"
  - "暫停中的課能轉給手足嗎"
  - "課程怎麼轉給家裡另一個孩子"
audiences: [director]
screen: course-mgmt
evidence:
  - "frontend/src/lib/navigationRegistry.js:63-66"
  - "frontend/src/lib/courseActions.js:41-77"
  - "frontend/src/pages/CourseManagement.vue:2510-2525"
  - "frontend/src/components/course-management/ContractAdjustmentChoiceModal.vue:59-67"
  - "frontend/src/components/course-management/SiblingTransferModal.vue:4-49"
  - "backend/app/Services/Billing/SiblingContractTransferService.php:106-149"
  - "backend/app/Services/Billing/SiblingContractTransferService.php:189-199"
  - "backend/app/Services/Billing/SiblingContractTransferService.php:245-290"
  - "backend/app/Services/Billing/SiblingContractTransferService.php:302-348"
verified_at: "2026-12-31"
status: ready
---
到「課程查找」找到原學生的課，按「⋯」→「帳務」→「轉給手足」。也能從「合約／堂次調整」選「轉給手足」。

限已繳清、未結案的按堂計費合約。共用方案、有折扣或多張帳單不能直接轉。暫停中的課也能轉。若暫停時有已開始卻沒點名的課，請先恢復課程，核對後點名或取消。

選同分校的手足，填堂數和原因。每份合約只能轉一次，堂數留空會轉出全部剩餘堂數。科目和老師可以沿用。按「下一步：看金額」核對對象、堂數和金額。沒有共同家長紀錄時，先查明關係再勾選。確認無誤才按「確認轉給手足」。

已繳金額按堂數比例轉入新合約，原收據不變。請為手足另排課。
