// New-contract default for the fee field (#5158). Existing contracts keep their own rate.
export const DEFAULT_PRICE_PER_SESSION = 1200;
const PREVIOUS_DEFAULT_PRICE_PER_SESSION = 1000;

const toNumber = (value) => {
  const n = Number(value);
  return Number.isFinite(n) ? n : null;
};

export const normalizeTransactionDiscount = (discount = {}) => {
  const type = ['NONE', 'FIXED_AMOUNT', 'PERCENTAGE'].includes(String(discount?.type || '').toUpperCase())
    ? String(discount.type).toUpperCase()
    : 'NONE';
  const value = typeof discount?.value === 'string' ? discount.value.trim() : '0';
  return { type, value: type === 'NONE' ? '0' : value, reason: String(discount?.reason || '').trim() };
};

export const calculateTransactionDiscountPreview = (originalAmount, discount = {}) => {
  const original = Math.max(0, Math.round(Number(originalAmount) || 0));
  const normalized = normalizeTransactionDiscount(discount);
  let discountAmount = 0;
  if (normalized.type === 'FIXED_AMOUNT' && /^\d+$/.test(normalized.value)) {
    discountAmount = Math.min(original, Number(normalized.value));
  } else if (normalized.type === 'PERCENTAGE' && /^(?:\d+)(?:\.\d{1,2})?$/.test(normalized.value)) {
    const [whole, fraction = ''] = normalized.value.split('.');
    const basisPoints = (Number(whole) * 100) + Number((fraction + '00').slice(0, 2));
    discountAmount = Math.min(original, Math.floor((original * basisPoints + 5000) / 10000));
  }
  return {
    ...normalized,
    originalAmount: original,
    discountAmount,
    finalAmount: original - discountAmount,
    requiresReason: discountAmount > 0,
  };
};

export const calcSessionFeeFromRate = (ratePer30Min, durationHours) => {
  const rate = toNumber(ratePer30Min);
  if (rate == null) return 0;
  return Math.max(0, Math.round(rate));
};

export const calcRatePer30MinFromSessionFee = (sessionFee, durationHours) => {
  const fee = toNumber(sessionFee);
  if (fee == null) return 0;
  return Math.max(0, Math.round(fee));
};

/**
 * Single Source of Truth for per-session fee display across pages.
 * When rate_unit='hour', Rate is per-hour; label should reflect this.
 * Priority:
 * 1) rate_per_30min (treat as per-session fee for session mode, per-hour for hour mode)
 * 2) total amount / purchased sessions (fallback for legacy rows)
 */
export const getPerSessionFee = (course) => {
  if (!course) return 0;

  const fromRate = calcSessionFeeFromRate(course.rate_per_30min ?? course.Rate, null);
  if (fromRate > 0) return fromRate;

  const total = toNumber(
    course.total_price
      ?? course.Charge
      ?? course.charge
      ?? course.Pay
      ?? course.pay
  );
  const purchased = toNumber(course.sessions_purchased ?? course.SessionCount);
  if (total != null && purchased != null && purchased > 0) {
    return Math.max(0, Math.round(total / purchased));
  }

  return 0;
};

export const getRateUnit = (course) => {
  return String(course?.rate_unit || 'session').toLowerCase() === 'hour' ? 'hour' : 'session';
};

/** Initial price for a new standalone renewal billed per lesson. */
export const renewalSessionPrice = (course) => {
  const amended = course?.current_unit_price_source === 'pricing_amendment';
  const baseRate = course?.agreed_renewal_price ?? course?.rate_per_30min ?? course?.Rate;
  // The display resolver rounds the base rate. Use the stored amount for an unamended contract.
  const effectiveRate = course?.current_unit_price_source === 'student_class_rate' ? baseRate : course?.current_unit_price;
  const rate = toNumber(effectiveRate ?? baseRate);
  const unit = course?.current_unit_price_unit ?? course?.rate_unit ?? 'session';
  if (
    rate == null || rate <= 0 || unit !== 'session'
    || Number(course?.PackageID ?? course?.package_id) > 0
    || course?.payment_type === 'monthly' || course?.class_type === 'trial' || course?.class_type === 'tutoring'
  ) return null;
  return !amended && course?.agreed_renewal_price == null && rate === PREVIOUS_DEFAULT_PRICE_PER_SESSION ? DEFAULT_PRICE_PER_SESSION : rate;
};

export const getRateLabel = (course) => {
  return getRateUnit(course) === 'hour' ? '每小時費用' : '單堂費用';
};

/**
 * #4991 step 4a: the unit price a course list shows. The server's price in force today (pricing amendments included,
 * the resolver every bill is priced with) when the payload carries it; an older payload falls back to the course rate.
 */
export const courseUnitPrice = (course) => {
  const server = toNumber(course?.current_unit_price);
  if (server != null && server > 0) {
    return { price: Math.round(server), unit: course.current_unit_price_unit === 'hour' ? 'hour' : 'session' };
  }
  return { price: getPerSessionFee(course), unit: getRateUnit(course) };
};

export const getRateUnitDisplayLabel = (course) => (
  courseUnitPrice(course).unit === 'hour' ? '每小時' : '每堂'
);

const getCourseTotalHours = (course, purchased) => {
  const persistedTotalHours = toNumber(course?.total_hours ?? course?.TotalHours);
  if (persistedTotalHours != null && persistedTotalHours > 0) return persistedTotalHours;

  const slots = Array.isArray(course?.day_time_slots) ? course.day_time_slots : [];
  const globalDur = Number(course?.duration_hours) || 2;
  if (slots.length > 0) {
    const hoursPerOccurrence = slots.reduce(
      (total, slot) => total + (Number(slot?.duration_hours) || globalDur),
      0,
    ) / slots.length;
    return hoursPerOccurrence * purchased;
  }
  return globalDur * purchased;
};

/**
 * 建課費用試算（鏡像後端 `EnrollmentService::store` 計價契約）。
 * 用於建課表單即時顯示「每堂／每小時 + 預估總額」，防止 rate_unit 單位混淆造成金額 ×2 錯帳
 * （見 docs/PRICING_CONTRACT.md、RateUnitChargeCalculationTest）。
 * - session 模式：Charge = round(price × sessions)（精確）
 * - hour 模式：Charge = round(price × 總時數)，總時數 = sessions × 平均每堂分鐘 / 60
 *   （uniform 時長為精確值；混合時長為預估，故 UI 標示「預估」）
 *
 * @param {object} p
 * @param {number} p.pricePerSession 單價（每堂或每小時，視 rateUnit）
 * @param {'session'|'hour'} p.rateUnit
 * @param {number} p.sessions 計費堂數
 * @param {number} [p.avgSessionMinutes] hour 模式用的平均每堂分鐘
 * @returns {{ charge:number, totalHours:number }}
 */
export const estimateCreateCharge = ({ pricePerSession, rateUnit, sessions, avgSessionMinutes } = {}) => {
  const price = Math.max(0, toNumber(pricePerSession) ?? 0);
  const n = Math.max(0, Math.round(toNumber(sessions) ?? 0));
  if (price <= 0 || n <= 0) return { charge: 0, totalHours: 0 };
  if (rateUnit === 'hour') {
    const mins = Math.max(0, toNumber(avgSessionMinutes) ?? 0);
    const totalHoursExact = (n * mins) / 60;
    return { charge: Math.round(price * totalHoursExact), totalHours: Math.round(totalHoursExact) };
  }
  return { charge: Math.round(price * n), totalHours: 0 };
};

const courseSessionMinutes = (course) => {
  const fallback = Number(course?.SessionDuration ?? course?.duration_minutes)
    || (Number(course?.duration_hours) > 0 ? Number(course.duration_hours) * 60 : 120);
  const slots = Array.isArray(course?.day_time_slots) ? course.day_time_slots : [];
  if (!slots.length) return Math.max(0, fallback);
  const total = slots.reduce((sum, slot) => {
    const minutes = Number(slot?.duration_minutes)
      || (Number(slot?.duration_hours) > 0 ? Number(slot.duration_hours) * 60 : fallback);
    return sum + Math.max(0, minutes);
  }, 0);
  return total / slots.length;
};

/** Mirror StudentClassController::purchaseBatch's canonical charge calculation. */
export const estimatePurchaseBatchCharge = (course, sessions) => {
  const rate = Math.max(0, toNumber(course?.rate_per_30min ?? course?.Rate ?? course?.rate) ?? 0);
  const count = Math.max(0, Math.round(toNumber(sessions) ?? 0));
  if (rate <= 0 || count <= 0) return 0;
  if (getRateUnit(course) === 'hour') {
    // StudentClassController rounds total hours before multiplying the hourly rate.
    const totalHours = Math.round((count * courseSessionMinutes(course)) / 60);
    return Math.round(rate * totalHours);
  }
  return Math.round(rate * count);
};

/** Estimate a new monthly period from its contract rate, never the old source Charge. */
export const estimateMonthlyRenewalCharge = (course) => {
  const sessions = Number(course?.monthly_sessions ?? course?.MonthlySessions ?? 0);
  return estimatePurchaseBatchCharge(course, sessions);
};

/** Read the server's date-specific renewal-preview total; never substitute source Charge. */
export const getRenewalPreviewAmount = (preview, fallback = null) => {
  const amount = Number(preview?.billing?.amount_due ?? preview?.proposed_course?.charge);
  return Number.isFinite(amount) && amount >= 0 ? Math.round(amount) : fallback;
};

export const canApplyRenewalPreview = ({
  requestId,
  currentRequestId,
  courseId,
  currentCourseId,
  requestedEndDate,
  currentEndDate,
}) => String(requestId) === String(currentRequestId)
  && String(courseId) === String(currentCourseId)
  && String(requestedEndDate || '') === String(currentEndDate || '');

export const getCourseTotalFee = (course) => {
  if (!course) return 0;
  const paymentType = String(course?.payment_type || '').toLowerCase();
  const purchased = Math.max(0, Number(course?.sessions_purchased ?? course?.SessionCount ?? 0) || 0);

  const rateUnit = getRateUnit(course);

  // Payment cadence and price unit are separate dimensions. A session-paid
  // course may explicitly be priced by the hour.
  if (paymentType === 'session') {
    // Existing-course totals come from the server: Charge retains agreed discounts
    // and session-charge adjustments. Rate x quantity is only a missing-data estimate.
    const serverCharge = course.effective_charge ?? course.charge ?? course.Charge;
    const amount = serverCharge == null || serverCharge === '' ? null : toNumber(serverCharge);
    if (amount != null && amount >= 0) return Math.round(amount);
    if (rateUnit === 'hour') {
      const rate = toNumber(course.rate_per_30min ?? course.Rate) ?? 0;
      return rate > 0 ? Math.round(rate * getCourseTotalHours(course, purchased)) : 0;
    }
    const perSession = getPerSessionFee(course);
    return perSession * purchased;
  }

  const rate = toNumber(course.rate_per_30min ?? course.Rate) ?? 0;

  if (rateUnit === 'hour' && rate > 0) {
    const slots = Array.isArray(course.day_time_slots) ? course.day_time_slots : [];
    const globalDur = Number(course.duration_hours ?? 2);
    if (slots.length > 0) {
      let totalHours = 0;
      const slotCount = slots.length;
      for (const slot of slots) {
        totalHours += Number(slot.duration_hours ?? globalDur);
      }
      const avgHoursPerSession = totalHours / slotCount;
      return Math.round(rate * avgHoursPerSession * purchased);
    }
    return Math.round(rate * globalDur * purchased);
  }

  const perSession = getPerSessionFee(course);
  return perSession * purchased;
};

const ntd = (n) => `NT$${Math.round(n).toLocaleString('en-US')}`;

/** Stored figures only (Charge, TotalHours, Rate from the server); no new formula. '' when there is no stored charge. */
export const courseStoredBreakdown = (course) => {
  const charge = toNumber(course?.Charge ?? course?.charge);
  if (charge == null || charge <= 0) return '';
  const hours = toNumber(course?.TotalHours ?? course?.total_hours);
  const rate = toNumber(course?.Rate);
  if (course?.rate_unit === 'hour' && hours > 0 && Number.isInteger(rate) && rate > 0
      && Math.round(hours * rate) === Math.round(charge)) {
    return `目前金額 ${ntd(charge)}（${hours} 小時 × ${ntd(rate)}）`;
  }
  return `目前金額 ${ntd(charge)}`;
};

/** Save result from the server response: only the amount the server returned is shown. */
/** #5930 (b): the server says the fee edit left the issued bill at another amount; show its sentence as a warning toast. */
export const billBehindFeeToast = (payload) => (payload?.bill_behind_fee?.message
  ? { title: '帳單沒有跟著改', description: payload.bill_behind_fee.message, variant: 'warning', durationMs: 10000 }
  : null);

export const courseSaveResultTitle = (oldCharge, payload) => {
  if (oldCharge == null || oldCharge === '') return '已儲存';
  const before = toNumber(oldCharge);
  const after = toNumber(payload?.Charge ?? payload?.charge);
  if (before == null || after == null || Math.round(before) === Math.round(after)) return '已儲存';
  return `已儲存：金額 ${ntd(before)} → ${ntd(after)}`;
};
