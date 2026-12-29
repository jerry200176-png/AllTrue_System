---
question: "怎麼確認某個月的學費都收完了？"
asks:
  - "這個月學費收齊了沒"
  - "怎麼看某月還有誰沒繳"
  - "月底怎麼對帳"
  - "上個月收完了嗎"
audiences: [director]
screen: tuition-collect
evidence:
  - "frontend/src/components/tuition/MonthlyRosterPanel.vue:7-27"
  - "frontend/src/components/tuition/MonthlyRosterPanel.vue:105-161"
  - "frontend/src/pages/TuitionCollectionPage.vue:362-366"
  - "backend/app/Http/Controllers/MonthlyRosterController.php:38-140"
  - "backend/app/Http/Controllers/AccountingController.php:46-96"
verified_at: "2026-12-27"
status: ready
---
到「帳務中心」的「月對帳表」，用左右箭頭選月份，看這幾個地方：
1. 「本月帳單未收」是 0。
2. 「待確認入帳」是 0 筆。
3. 清單裡沒有「還沒有帳單」和「需核對」的課。有的話，錢可能還沒算進未收，要先開帳單或核對。

按「未繳」可以只看還沒繳的學生，那裡也包含其他月份的欠款。月結下一期要開的帳單在「月結」分頁。

「這個月收到」是這個月進來的錢，包含補繳前期和預繳下期，不能直接拿來和「學收合計」比。要留底，按「匯出 Excel」。
