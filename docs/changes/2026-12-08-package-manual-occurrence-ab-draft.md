## 2026-12-08 — feat(scheduling): 多科共用方案支援逐堂手動排課與 AB 週月曆草稿（#6065 Slice 1A）
<!-- release-notes: staff_update=staff-2026-12-08-package-manual-occurrence-ab-draft -->
- 多科堂數共用方案（`CoursePackage`）建立時，未勾選固定每週排課的科目改以 `manual_occurrence`（逐堂手動排課）建立，並開放直接在開課月曆連點未來日期，或使用「AB 交替／隔週鋪稿」一鍵鋪出交替草稿，一次驗證衝堂與共用堂數上限後送出，且照舊合開一張繳費單。
- 調整方案總堂數（`PUT /api/v1/course-packages/{id}`）時，不對 `manual_occurrence` 成員自動補生固定每週堂次；方案列表與詳情同步回傳成員 `scheduling_policy` 與預設上課時間。
