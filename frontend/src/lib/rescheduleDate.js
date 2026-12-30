import { ymdInTaipei } from './sessionDates.js';

// An existing past lesson can keep its day (e.g. when correcting its teacher).
// Moving it to a different past day would change the teaching history.
export function pastRescheduleError(originalDate, newDate) {
  if (!newDate || newDate === originalDate || newDate >= ymdInTaipei()) return '';
  return '調到別天請選今天或之後的日期。若上課日期登錯，請在「意見與建議」填寫原日期和實際上課日。';
}
