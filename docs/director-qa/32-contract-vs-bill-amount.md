---
question: "一堂設 8800，為什麼顯示應繳 8000？"
asks:
  - "設定的金額跟應繳不一樣"
  - "改了學費帳單沒變"
  - "合約金額和帳單金額不同"
  - "應繳金額怎麼跟我設的不同"
audiences: [director]
screen: tuition-collect
evidence:
  - "frontend/src/components/tuition/ContractCard.vue:42-51"
  - "frontend/src/components/tuition/ContractCard.vue:72-76"
  - "frontend/src/lib/issuedBillRateNote.js:1-29"
  - "frontend/src/components/BillCorrectionDialog.vue:106-149"
  - "backend/app/Http/Controllers/StudentClassController.php:2563-2585"
  - "backend/app/Services/Billing/BillCorrection.php:215-300"
verified_at: "2026-12-27"
status: ready
---
多半是先開了 8000 的帳單，後來才把學費改成 8800。帳單開出後，金額不會跟著課程改。

到「帳務中心」打開學生帳務，展開課程卡比對「合約金額」和「本合約帳單 應收」。如果該收 8800：在「帳單」那列按「更正帳單」，填新的帳單總額，按「看更正後的結果」，寫原因，再按「確認更正」。已收的錢不會變，差額會列為還要再收。

如果 8000 才對，要改的是課程的學費，不是帳單。共用方案或多門課合開的帳單不能在這裡更正，請用「意見與建議」回報課程編號和正確金額。
