/**
 * Map common English API error payloads to director/teacher Chinese.
 * Keep matching exact known strings; unknown messages pass through.
 */
const EXACT = {
  Forbidden: '沒有權限執行此操作',
  Unauthorized: '請重新登入',
  'User not found': '找不到使用者',
  'Account disabled': '此帳號已停用，請聯絡主任',
  'Student not found': '找不到學生',
  'Student class not found': '找不到課程',
  'Course not found': '找不到課程',
  'Payment report not found': '找不到收據',
  'Binding not found': '找不到綁定資料',
  'Campus not found': '找不到分校',
  'Not found': '找不到資料',
  'Invalid payment_method': '繳費方式無效',
  'Invalid JSON': '資料格式不正確',
  'Invalid LINE authentication': 'LINE 驗證失敗，請重新登入',
  'LINE authentication unavailable': '目前無法用 LINE 登入，請稍後再試',
  'teacher_id required': '請指定老師',
  'The teacher effective date field must be a date before or equal to today.': '新老師的生效日只能選今天或更早。若要更換未來某一堂的老師，請到該堂選「調課或換老師」。',
  'The teacher effective date field must match the format Y-m-d.': '請選擇有效的新老師生效日。',
  'branch_id required': '請指定分校',
  'branch_id is required': '請指定分校',
  'Campus required': '請指定分校',
  'Teacher not linked': '尚未綁定老師帳號',
  'Learning record context missing': '學習紀錄資料不完整',
  'Forbidden: no campus assignment': '尚未分配分校，無法操作',
  'Forbidden: branch not accessible': '無法存取此分校',
  'Director confirmation is required first': '請先由主任確認',
  'Only headquarters can approve deductions': '僅總部可核准扣款',
  'Only headquarters can approve admin allowances': '僅總部可核准行政加給',
  'Only headquarters can approve cash adjustments': '僅總部可核准現金加扣款',
  'Only headquarters can approve salary profiles': '僅總部可核准',
  'leave event requires hours': '請假請填時數',
  'ends_on must be on or after starts_on': '結束日不可早於開始日',
  'student is outside the selected branch': '學生不屬於所選分校',
  'Teacher scheduling conflict detected': '老師此時段已有課',
  'Course deleted successfully': '課程已刪除',
  'Session does not match class': '這堂課不屬於所選的課程',
  'Student does not match class': '學生不在所選的課程裡',
  'Student campus not found': '找不到學生所屬的分校',
  'Record is not editable': '這筆紀錄目前不能修改',
  'Already approved': '已經核准過了',
  'Record already approved': '這筆紀錄已經核准過了',
  'Record cannot be approved': '這筆紀錄目前不能核准',
  'Only approved records can be rolled back': '只有已核准的紀錄可以退回',
  'Attendance already recorded': '這堂課已經有出缺勤紀錄',
  'Attendance already recorded for this time slot': '這個時段已經有出缺勤紀錄',
  'Makeup class cancelled': '補課已取消',
  'Branch not found': '找不到分校',
  'Binding not found for this student': '找不到這位學生的綁定資料',
  'Teacher is not assigned to the target campus.': '這位老師未分配到目標分校',
  'Server error': '系統忙碌，請稍後再試',
  'Invalid request': '資料有誤，請檢查後再試',
  'Invalid branch_id': '分校資料不正確',
  'Multi-guardian is not enabled': '尚未開放多位家長綁定',
  'Package not found': '找不到課程包',
  'Notification not found': '找不到這則通知',
  'Guardian link not found': '找不到家長綁定資料',
  'Round is not open for entry': '這一輪目前不能輸入成績',
  'Publish the round before entering scores': '請先發布這一輪，再輸入成績',
  'Only published rounds can be closed': '只有已發布的輪次可以關閉',
  'Student is not active': '這位學生目前不是在學狀態',
  'Schedule is not in scheduled status': '這堂課目前的狀態不能取消',
  'Only extra (makeup) schedules can be cancelled via this endpoint': '只有補課可以在這裡取消',
  'Session cannot be altered.': '這堂課目前不能修改',
  'Swipe already matched': '這筆刷卡已經對應過了',
  'Swipe already linked': '這筆刷卡已經綁定過了',
  'Student not found for this swipe': '找不到這筆刷卡對應的學生',
  'RFID already bound': '這張卡已經綁定過了',
  'Student already bound to different RFID': '這位學生已經綁定另一張卡',
  'Closed round cannot be published': '已關閉的輪次不能發布',
  'Round has no subjects': '這一輪還沒有科目',
  'Message body is required': '請輸入訊息內容',
  'Too many active codes': '有效的授權碼太多，請先停用不用的',
  'Only approved records can receive feedback': '只有已核准的紀錄可以回饋',
  'Only super_admin can reopen': '只有總部可以重新開啟',
  'Entry deadline has passed': '已超過輸入截止時間',
  'Class does not match student': '這位學生不在所選的課程裡',
  'Class is not taught at this campus': '這門課不在這間分校開課',
  'Teacher must be part_time employment type': '只有兼職老師可以使用這項功能',
  'Cannot chat with yourself': '不能傳訊息給自己',
  'Candidate expired. Please regenerate candidates.': '候選名單已過期，請重新產生',
  'Candidate is no longer available. Please regenerate candidates.': '這個候選項目已無法使用，請重新產生名單',
  'Only directors and administrators may book manual occurrences': '只有主任和行政人員可以手動新增這一堂',
  Deleted: '已刪除',
  ok: '完成',
};

const PATTERNS = [
  [/^Forbidden\b/i, '沒有權限執行此操作'],
  [/^Unauthorized\b/i, '請重新登入'],
  [/\bSQLSTATE\b|QueryException|Integrity constraint/i, '系統忙碌，請稍後再試或聯絡總部'],
  [/^Request failed \(\d+\)$/i, '操作失敗，請稍後再試'],
];

export function humanizeApiErrorMessage(message, fallback = '操作失敗，請稍後再試') {
  const raw = String(message ?? '').trim();
  if (!raw) return fallback;
  if (Object.prototype.hasOwnProperty.call(EXACT, raw)) return EXACT[raw];
  for (const [re, label] of PATTERNS) {
    if (re.test(raw)) return label;
  }
  // Bare snake_case / camel English field errors → generic
  if (/^[A-Za-z][A-Za-z0-9_ .:-]{0,80}$/.test(raw) && /[A-Za-z]{3,}/.test(raw) && !/[\u4e00-\u9fff]/.test(raw)) {
    if (/not found/i.test(raw)) return '找不到資料';
    if (/required/i.test(raw)) return '請確認必填資料後再試';
    if (/invalid/i.test(raw)) return '資料格式不正確';
  }
  return raw;
}

/**
 * A rejected request (non-2xx) must never read as "網路錯誤" or "未知錯誤" (in-app #375 family).
 * Prefer the server's first field error, then its message; otherwise name the HTTP status.
 */
export function httpFailureMessage(status, body) {
  const first = Object.values(body?.errors || {}).flat()[0];
  const text = String(first || body?.message || '').trim();
  if (text) return humanizeApiErrorMessage(text);
  return `伺服器沒有成功處理（HTTP ${status || '?'}），請稍後再試；持續發生請回報`;
}
