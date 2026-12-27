export const statusOptions = [
  { value: 'present', label: '到班', short: '到' },
  { value: 'late', label: '遲到', short: '遲' },
  { value: 'leave', label: '請假', short: '假' },
];

// issue 765 完整出缺席狀態（鏡像後端 AttendanceStatus registry）。快捷按鈕只列常用狀態，缺席保留在「更多點名狀態」；
// 補登/詳細選單提供全部，含試聽 / 輔導 / 值班 / 補課 / 停課。
export const allStatusOptions = [
  ...statusOptions,
  { value: 'absent', label: '缺席', short: '缺' },
  { value: 'trial', label: '試聽有到' },
  { value: 'trial_absent', label: '試聽未到' },
  { value: 'tutoring', label: '輔導有到' },
  { value: 'tutoring_absent', label: '輔導未到' },
  { value: 'duty', label: '值班' },
  { value: 'makeup', label: '補課' },
  { value: 'suspended', label: '停課' },
];
export const statusLabelMap = {
  ...Object.fromEntries(allStatusOptions.map(({ value, label }) => [value, label])),
  excused: '請假',
};
