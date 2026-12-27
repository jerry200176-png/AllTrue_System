---
question: "「各期尚有餘額」是還要繳，還是有剩？"
asks:
  - "各期尚有餘額是什麼意思"
  - "餘額是欠錢還是多的"
  - "各期未繳是什麼"
  - "還有餘額要收嗎"
audiences: [director]
screen: tuition-collect
evidence:
  - "frontend/src/components/tuition/MonthlyRosterPanel.vue:20-27"
  - "frontend/src/components/tuition/MonthlyRosterPanel.vue:52-81"
  - "frontend/src/components/tuition/MonthlyRosterPanel.vue:105-112"
  - "backend/app/Http/Controllers/MonthlyRosterController.php:96-140"
verified_at: "2026-12-27"
status: ready
---
是還要繳，不是有剩的錢。這個說法容易看錯，畫面已改成「各期未繳」和「未繳」。

「各期」是把這位學生所有月份還沒收的加在一起，不只這個月。到「帳務中心」的「月對帳表」，每門課的收款欄會分開寫：「本月帳單未收」、「其他月份帳單未收」、「月份待核對的帳單未收」、「未開單合約未繳」。只想看這個月，就看「本月帳單未收」。

要收款，按那門課的「登記收款」。真的多收會寫「多收」，不會寫未繳。
