// ABOUTME: Tells system-written lesson note parts from human-written ones (a lesson note is parts joined by '; ').
// ABOUTME: Screens for teachers and directors use this so internal markers are never printed as a remark.

// 系統自動產生的 Note 片段 pattern，符合的不算使用者備註
export const SYSTEM_NOTE_PATTERNS = [
  /^系統/,                        // 系統重建堂次、系統判定補登、系統調整堂次…
  /^auto-extended-after-leave/,
  /^leave-policy-shift$/,
  /^leave$/,
  /^retro-leave$/,
  /^cancelled-after-attended$/,
  /^revert-to-scheduled$/,
  /^請假自動順延$/,
];
export const isSystemNotePart = (part) => SYSTEM_NOTE_PATTERNS.some((p) => p.test(part.trim()));
// 備註被 '; ' 分隔後，只要有任一片段不是系統備註，就視為使用者備註
export const isUserNote = (note) => {
  if (!note || !note.trim()) return false;
  return note.trim().split(/;\s*/).some((part) => part.trim() && !isSystemNotePart(part));
};
// 只留人寫的片段（系統片段濾掉，其餘原樣以 '; ' 接回）；沒有人寫的片段回傳空字串
export const userNoteText = (note) => {
  if (!note || !String(note).trim()) return '';
  return String(note).trim().split(/;\s*/)
    .map((part) => part.trim())
    .filter((part) => part && !isSystemNotePart(part))
    .join('; ');
};
