// SmartCalendar 教師配色（#740 Step 3 — 自 SmartCalendar.vue 剝離）。

// Teacher colors
// in-app #624: the colour is a pure function of the teacher id. It used to follow the order teachers were
// first seen, so loading teachers in a different order recoloured everyone overnight. The memo is only a cache.
// Neighbouring entries are different hues, so adjacent ids never get the two greens side by side.
const teacherColorMap = {};
const palette = [
  '#1E88E5', '#43A047', '#8E24AA', '#FB8C00', '#00ACC1',
  '#6D4C41', '#7CB342', '#5C6BC0', '#9E9D24', '#546E7A',
  '#5E35B1', '#C0CA33', '#039BE5', '#3949AB', '#00897B'
];
const paletteIndex = (teacherId) => {
  const n = Number(teacherId);
  if (Number.isSafeInteger(n)) return Math.abs(n) % palette.length;
  let h = 0;
  for (const ch of String(teacherId)) h = (h * 31 + ch.codePointAt(0)) % palette.length;
  return h;
};
export const getTeacherColor = (teacherId) => {
  if (!teacherId) return '#90A4AE';
  if (!teacherColorMap[teacherId]) teacherColorMap[teacherId] = palette[paletteIndex(teacherId)];
  return teacherColorMap[teacherId];
};

/** 僅供單元測試重置 memo 快取，正式程式碼請勿呼叫。 */
export const __resetTeacherColorCache = () => {
  for (const k in teacherColorMap) delete teacherColorMap[k];
};

/** 僅供測試：palette 長度（驗證輪替/耗盡行為）。 */
export const __paletteSize = palette.length;
