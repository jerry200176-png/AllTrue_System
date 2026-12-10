## 2026-12-02 — fix(line): LINE 綁定輸入含罕用字的姓名時回「查無」而不是系統錯誤（#5846）
<!-- release-notes: silent_ship=silent-2026-12-02-line-binding-4byte-name -->
<!-- silent-reason: 極少數在 LINE 綁定時輸入罕用字（4 位元組字元）姓名的家長，原本會遇到系統錯誤，改為一般的查無提示；其他綁定行為不變 -->
- `LineWebhookController::handleBindingByName` 的姓名查詢補上和家長登入（#5572）相同的檢查：含 4 位元組字元的姓名不可能存在舊的 3 位元組姓名欄，直接視為查無（不去掉該字，避免對到另一位學生）。Refs #5846
