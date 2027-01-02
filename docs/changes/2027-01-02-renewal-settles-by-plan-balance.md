## 2027-01-02 — fix(billing): 續課自動結案舊課時，共用方案看整個方案剩幾堂（#6612）
<!-- release-notes: silent_ship=silent-2027-01-02-renewal-settles-by-plan-balance -->
<!-- silent-reason: server-side guard; both renewal screens already send shared-plan courses to the plan's own flow, so staff see no difference -->

- 新增購買批次時，已繳且剩 0 堂的舊課會自動結案，並取消未來堂次。共用方案的課原本看那一科自己的欄位，可能是 0 或空的，但方案還有堂數。現在改讀 `LessonBalance`（方案帳本），方案用完才結案。
- 續課預覽的開課日和實際建立用同一個判斷（`ContractRenewal::purchaseSettlesSource()`），原本是兩份一樣的條件。
- 課程管理和學生管理的續課都把共用方案導去調整方案堂數，所以目前畫面走不到這裡；這次是把伺服器端補齊。
- 單科合約、連到別人方案或月結方案的課都不變。金額、扣堂帳都沒有動；沒有 migration，不改既有資料。
- 驗證：`PurchaseBatchSourceSelfOverlapTest`（欄位是 0、空白、過期，以及連到別人方案；預覽和建立要一致）；FIT-23 基準 290 → 289。
