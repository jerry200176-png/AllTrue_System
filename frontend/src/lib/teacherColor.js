// SmartCalendar 教師配色（#740 Step 3 — 自 SmartCalendar.vue 剝離）。
import { reactive } from 'vue';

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
// Founder 2026-12-04: a director can pick a teacher's colour. The saved choices win over the automatic colour.
export const TEACHER_COLOR_CHOICES = palette;
const chosen = reactive({});
export const setTeacherColorChoices = colors => {
  for (const k in chosen) delete chosen[k];
  Object.assign(chosen, colors || {});
};
export const getTeacherColor = (teacherId) => {
  if (!teacherId) return '#90A4AE';
  if (chosen[teacherId]) return chosen[teacherId];
  if (!teacherColorMap[teacherId]) teacherColorMap[teacherId] = palette[paletteIndex(teacherId)];
  return teacherColorMap[teacherId];
};

// The higher-contrast black or white foreground for a solid colour.
const onColor = background => {
  const [r, g, b] = background.slice(1).match(/../g).map(hex => {
    const channel = parseInt(hex, 16) / 255;
    return channel <= 0.04045 ? channel / 12.92 : ((channel + 0.055) / 1.055) ** 2.4;
  });
  const luminance = 0.2126 * r + 0.7152 * g + 0.0722 * b;
  return (luminance + 0.05) / 0.05 >= 1.05 / (luminance + 0.05) ? '#000' : '#fff';
};

/** Black or white, whichever reads better on the solid teacher colour (the avatar square and the legend dot). */
export const getTeacherOnColor = teacherId => onColor(getTeacherColor(teacherId));

// Founder 2026-12-04: a lesson card is a pale wash of the teacher colour with a solid bar on its left edge, and dark
// text. The solid fill needed black text on the light colours, which read as heavy; the wash reads on all of them.
const CARD_INK = '#0f172a';
const wash = hex => '#' + hex.slice(1).match(/../g)
  .map(h => Math.round(255 - (255 - parseInt(h, 16)) * 0.2).toString(16).padStart(2, '0')).join('');
export const getTeacherCardColors = teacherId => {
  const accent = getTeacherColor(teacherId);
  return { background: wash(accent), color: CARD_INK, borderLeft: `4px solid ${accent}` };
};

/** 僅供單元測試重置 memo 快取，正式程式碼請勿呼叫。 */
export const __resetTeacherColorCache = () => {
  for (const k in teacherColorMap) delete teacherColorMap[k];
};

/** 僅供測試：palette 長度（驗證輪替/耗盡行為）。 */
export const __paletteSize = palette.length;
