## 2026-12-14 — fix(security): 帳務列印視窗改由主頁觸發列印，移除最後一處行內 script（#6195、#6305）
<!-- release-notes: silent_ship=silent-2026-12-14-csp-print-popup -->
<!-- silent-reason: 列印報表畫面與行為不變，移除行內 script 以滿足 CSP 並加上自動化防呆測試 -->
- `TuitionCollectionPage` 匯出 PDF 列印視窗不再寫入 `<script>` 標籤，改由開窗端直接呼叫 `printWindow.print()`。
- 新增靜態回歸測試，防止日後前端程式碼再引入行內 `<script>` 或 `onerror=` 等行內事件屬性。
