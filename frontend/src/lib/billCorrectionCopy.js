// Every refusal code of BillCorrectionController (+ client-side ones): one plain sentence, then what to do next (回報總部 only where the app has no action).
export const REFUSAL_COPY = {
  invoice_not_found: '找不到這張帳單。請關閉後重新整理學生帳務。',
  bill_correction_off: '這個分校還沒有開放「更正帳單」。請回報總部。',
  unavailable: '更正功能暫時不能用。請稍後再試，還是不行請回報總部。',
  unsupported_bill: '這張帳單有多個明細、多門課，或金額是 0，這裡不能更正。請回報總部。',
  new_total_required: '請填新的帳單總額（1 到 999999）。',
  unchanged_total: '新的總額跟現在一樣，不需要更正。請改成正確的金額，或直接關閉。',
  state_changed: '帳單資料剛剛有變動。請按「重新預覽」看最新結果，再決定要不要更正。',
  invoice_void: '這張帳單已經作廢。請關閉，到學生帳務看目前有效的帳單。',
  pending_report: '這門課還有待確認的繳費回報。請先到收款紀錄按「確認入帳」或「退回」，再回來更正。',
  unsupported_course: '套餐、輔導、已退費或確認不收的課程，不能在這裡更正。請回報總部。',
  money_moved: '這張帳單的錢已經被退費或轉用。請先處理那一筆；沒辦法處理請回報總部。',
  ambiguous_invoice: '這門課有多張有效帳單。請先到學生帳務作廢多開的那張，再回來更正。',
  idempotency_conflict: '這張帳單已經用另一組內容更正過。請關閉後重新整理學生帳務。',
  already_corrected: '這張帳單已經更正過。請關閉後重新整理學生帳務。',
  paid_state_unverified: '這張帳單的已收金額跟收款紀錄對不上，請先不要自行更正，請回報總部。',
  estimate_bill: '這是月結預估帳單，月底會自動照實際上課結算成正式繳費單，不需要更正，請直接關閉。',
  repriceable: '這張月結帳單還沒收款，金額會自己照上課堂數重算，不需要更正，請直接關閉。',
  missing_rate: '漏收的課沒有設定每堂單價（或是按小時計價），這裡算不出來。請回報總部。',
  no_gap: '沒有找到這張帳單漏收的課，不需要更正，請直接關閉。',
  gap_covered_elsewhere: '漏收的日期已經有另一張有效帳單算進去。請先到學生帳務核對那張帳單。',
  range_price_mismatch: '這張帳單有折扣或固定價，這裡算不出要補多少。請回報總部處理。',
  forbidden: '只有主任或總部可以更正帳單。',
  network: '連線中斷，不確定有沒有更正成功。請先看學生帳務（畫面會自動更新）；帳單還沒變的話，再按一次「確認更正」，不會重複更正。',
  preview_failed: '預覽沒有完成，帳單沒有任何改變。請按「重新預覽」再試一次。',
  bad_request: '送出的資料有問題，帳單沒有任何改變。請按「重新預覽」再試一次。',
  reason_short: '請寫下更正原因（至少 2 個字）。',
  fallback: '這次不確定有沒有更正成功。請先看學生帳務（畫面會自動更新）；帳單還沒變的話，再按一次「確認更正」，還是不行請回報總部。',
};

// Refusals that end with 「請回報總部」: the dialog offers a 回報給總部 button for each (an HQ step is a button, never only text).
export const HQ_CODES = new Set(['bill_correction_off', 'unavailable', 'unsupported_bill', 'unsupported_course', 'money_moved', 'paid_state_unverified', 'missing_rate', 'range_price_mismatch', 'fallback']);
