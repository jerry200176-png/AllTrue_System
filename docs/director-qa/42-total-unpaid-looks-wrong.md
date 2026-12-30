---
question: "未繳總額看起來不對，怎麼查？"
asks:
  - "未收總額不對"
  - "未繳金額怎麼跟我算的不同"
  - "兩個頁面未收金額不一樣"
  - "欠款總數怪怪的"
audiences: [director]
screen: tuition-collect
evidence:
  - "frontend/src/components/tuition/BillList.vue:22-32"
  - "frontend/src/components/tuition/BillList.vue:165-171"
  - "frontend/src/components/tuition/BillList.vue:363-366"
  - "frontend/src/lib/studentBillingRows.js:14-51"
  - "frontend/src/components/tuition/MonthlyRosterPanel.vue:105-142"
  - "backend/app/Http/Controllers/AlertController.php:113-151"
  - "backend/app/Http/Controllers/MonthlyRosterController.php:96-120"
verified_at: "2026-12-27"
status: ready
---
先確認看的是哪個數字，兩頁算的範圍不同：
・「帳單與收款」的「到今天未收」：只算今天以前到期的。還沒到期、「需核對」、還沒開帳單的都不算。
・「月對帳表」：「本月帳單未收」只算那個月，其他月份和未開單的分開列在下面。

暫停或已結束的課，沒收齊的也會算進去。

查法：在「帳單與收款」按「未繳」，按「匯出 Excel」，逐筆和自己的紀錄比；再看「需核對」和「待確認入帳」有沒有漏處理的。

找到不對的那筆，請用「意見與建議」回報課程編號、現在顯示多少、正確應該是多少，由總部更正。
