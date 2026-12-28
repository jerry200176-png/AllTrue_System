## 2026-12-28 — fix(package): 共用方案可以在畫面上整個結束（#6779 第 5 項）
<!-- release-notes: staff_update=staff-2026-12-28-end-whole-plan -->
- 問題：共用方案不能只結束其中一科，後端早就有「整包結束」，但沒有任何畫面呼叫，主任只能回報總部。
- 修正：學生管理的「結案」遇到共用方案，和學生帳務原本「回報給總部」的位置，都改成結束整個方案。先由系統預覽，再確認一次，結束後可以馬上復原。
- 系統不讓結束時，會列出全部原因和數字，仍可回報總部。月結的共用方案維持回報總部。
- 後端一行都沒改：堂數須為 0、沒有未來排課、沒有過期未點名、分校與主任權限、預覽憑證等檢查全部保留。沒有 migration、不改既有資料。
- 測試：`CloseCoursePackage.test.js`、`TuitionCollectionPackageClose.test.js`、`ContractCardRowActions.test.js`。
