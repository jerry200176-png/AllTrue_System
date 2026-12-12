## 2026-12-12 — feat(scheduling): 多科共用方案支援逐堂手動排課與 AB 週月曆草稿（#6065 Slice 1A）
<!-- release-notes: staff_update=staff-2026-12-12-package-manual-occurrence-ab-draft -->
- 建立多科共用堂數方案時，沒有固定每週時段的科目可以直接在月曆點未來日期，或按「排到月曆」排出兩科輪流、隔週或每週的草稿；送出時檢查衝堂、總堂數與老師分校。選過日期的科目記為逐堂手動排課（`manual_occurrence`），調高總堂數時不會自動補每週堂次；沒選日期的科目照舊。
