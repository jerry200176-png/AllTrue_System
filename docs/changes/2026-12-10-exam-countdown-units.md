## 2026-12-10 — feat(learning): 學習檔案的下一次校考顯示倒數與考前還沒教完的單元 (#6165)
<!-- release-notes: staff_update=staff-2026-12-10-exam-countdown-units -->
- `StudentLearningTimeline.vue`：「下一次校考」卡片加上還有幾天，以及這次段考範圍內、學習計畫裡還沒勾完成的單元。只讀現有資料（校考日期、學習計畫單元），沒有新欄位、新 API。
- 單元沒有指定段考時，跟著前一個單元算（與排程日期的規則相同）；封存的計畫不列。
