import { ref } from 'vue';

/** 全站只允許同時一筆剪貼簿寫入（跨頁面、跨元件實例），避免舊的寫入最後完成蓋掉新的。 */
export const clipboardBusy = ref(false);

/** 回傳 true＝已複製、false＝失敗、null＝已有另一筆寫入進行中（沒有動剪貼簿）。 */
export async function copyTextExclusive(text) {
  if (clipboardBusy.value) return null;
  clipboardBusy.value = true;
  try {
    if (navigator?.clipboard?.writeText) { await navigator.clipboard.writeText(text); return true; }
    const ta = document.createElement('textarea');
    try {
      ta.value = text; ta.style.position = 'fixed'; ta.style.opacity = '0';
      document.body.appendChild(ta); ta.select();
      return document.execCommand('copy') === true;
    } finally { ta.remove(); }
  } catch { return false; }
  finally { clipboardBusy.value = false; }
}
