---
question: "暫停的學生為什麼還在收款名單？"
asks:
  - "暫停了還要收錢嗎"
  - "暫停的課還在未繳"
  - "停課學生怎麼從收款名單拿掉"
  - "學生停課了還在催繳"
  - "學生暫停後還顯示欠費"
audiences: [director]
screen: tuition-collect
evidence:
  - "frontend/src/components/tuition/BillList.vue:349-355"
  - "frontend/src/pages/TuitionCollectionPage.vue:1803-1813"
  - "frontend/src/components/tuition/WaiveCourseDialog.vue:1-27"
  - "backend/app/Http/Controllers/AlertController.php:118-151"
  - "backend/app/Models/StudentClass.php:560-619"
verified_at: "2026-12-27"
status: ready
---
因為暫停只是先不上課，之前沒繳的錢還在。把學生或課程改成暫停，都不會把帳款消掉。

・從來沒上過課、沒排課、沒開帳單、也沒收款就暫停的課：不會列進名單，恢復上課後才會再列。
・已經上過課或開過帳單的：會留著，直到收齊或確定不收。

確定不收：先到「課程查找」那門課按「⋯」，選「結束課程（不再續課）」，剩下的堂數會放棄。如果還列在「帳務中心」，那列按「⋯」選「改成不收」並寫原因。

之後還會回來上，就不要結束課程。已收過部分款項的不能改成不收，請用「意見與建議」回報課程編號。
