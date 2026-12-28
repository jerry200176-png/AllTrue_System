---
question: "暫停的學生為什麼還在收款名單？"
asks:
  - "暫停了還要收錢嗎"
  - "暫停的課還在未繳"
  - "停課學生怎麼從收款名單拿掉"
  - "學生停課了還在催繳"
  - "學生暫停後還顯示欠費"
  - "結案後的欠款能改成不收嗎"
  - "欠費怎麼改成不收"
audiences: [director]
screen: tuition-collect
evidence:
  - "frontend/src/components/tuition/BillList.vue:349-355"
  - "frontend/src/pages/TuitionCollectionPage.vue:1803-1813"
  - "frontend/src/components/tuition/WaiveCourseDialog.vue:1-27"
  - "backend/app/Http/Controllers/AlertController.php:118-151"
  - "backend/app/Models/StudentClass.php:560-619"
  - "backend/app/Services/Billing/WaiveGate.php:24-100"
  - "frontend/src/lib/billRows.js:162-166"
verified_at: "2026-12-28"
status: ready
---
因為暫停只是先不上課，之前沒繳的錢還在。把學生或課程改成暫停，都不會把帳款消掉。

・從來沒上過課、沒排課、沒開帳單、也沒收款就暫停的課：不會列進名單，恢復上課後才會再列。
・已經上過課或開過帳單的：會留著，直到收齊或確定不收。

還會回來上課就不要結案。確定不續課才在「課程查找」按「⋯」選「結束課程（不再續課）」，會放棄剩堂。

已結案的欠款若確定不收，在「帳務中心」該列按「⋯」選「改成不收」並填原因。不能按時請先看提示。已有收款紀錄不能改成不收，部分收款也一樣。月結課要等月底結算。若有疑問，請用「意見與建議」回報課程編號。
