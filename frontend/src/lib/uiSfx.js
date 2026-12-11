/**
 * 「介面操作音效」短音（Web Audio 合成，非取樣音檔），所有角色可用（in-app #667）。
 * 與 TeacherHomePage 待辦提醒音（teacher_pending_sound_enabled）分開設定。
 * 預設關閉：localStorage 未設或 '0'。沿用舊鍵名，原本只有老師能開時已開啟的人不必重設。
 */

const STORAGE_KEY = 'teacher_ui_sfx_enabled';

let audioCtx = null;
let lastPlayedAt = -Infinity;

function getAudioContext() {
  if (typeof window === 'undefined') return null;
  if (!audioCtx) {
    const Ctx = window.AudioContext || window.webkitAudioContext;
    if (!Ctx) return null;
    audioCtx = new Ctx();
  }
  return audioCtx;
}

function now() {
  return typeof performance !== 'undefined' ? performance.now() : Date.now();
}

export function isUiSfxEnabled() {
  try {
    return localStorage.getItem(STORAGE_KEY) === '1';
  } catch {
    return false;
  }
}

export function setUiSfxEnabled(on) {
  try {
    localStorage.setItem(STORAGE_KEY, on ? '1' : '0');
  } catch {
    /* ignore */
  }
}

function scheduleTone(ctx, freq, startTime, durationSec, peakGain) {
  const osc = ctx.createOscillator();
  const g = ctx.createGain();
  osc.type = 'sine';
  osc.frequency.setValueAtTime(freq, startTime);
  const eps = 0.0001;
  g.gain.setValueAtTime(eps, startTime);
  g.gain.exponentialRampToValueAtTime(Math.max(peakGain, eps), startTime + 0.012);
  g.gain.exponentialRampToValueAtTime(eps, startTime + durationSec);
  osc.connect(g);
  g.connect(ctx.destination);
  osc.start(startTime);
  osc.stop(startTime + durationSec + 0.03);
}

/**
 * @param {'nav'|'tap'|'action'} kind
 * @returns {boolean} 是否真的播放
 */
export function playUiSfx(kind) {
  if (!isUiSfxEnabled()) return false;
  const ctx = getAudioContext();
  if (!ctx) return false;
  try {
    const t0 = ctx.currentTime;
    if (ctx.state === 'suspended') {
      ctx.resume().catch(() => {});
    }
    lastPlayedAt = now();
    const vol = 0.055;
    if (kind === 'tap') {
      scheduleTone(ctx, 880, t0, 0.045, vol * 0.85);
      return true;
    }
    if (kind === 'action') {
      scheduleTone(ctx, 523.25, t0, 0.09, vol * 1.1);
      scheduleTone(ctx, 659.25, t0 + 0.04, 0.1, vol);
      return true;
    }
    // nav — 輕快兩音（選單／換頁）
    scheduleTone(ctx, 620, t0, 0.07, vol);
    scheduleTone(ctx, 740, t0 + 0.065, 0.08, vol * 0.95);
    return true;
  } catch {
    return false;
  }
}

const CLICKABLE = 'button, [role="button"], a[href], summary, input[type="checkbox"], input[type="radio"]';

/** 點擊目標是不是「可以按的東西」（停用的不算）。 */
export function isSfxClickTarget(target) {
  const el = target && typeof target.closest === 'function' ? target.closest(CLICKABLE) : null;
  if (!el) return false;
  if (el.disabled || el.getAttribute('aria-disabled') === 'true') return false;
  return true;
}

/**
 * 全站按鈕點擊音。capture 階段只排程，等按鈕自己的處理跑完再決定：
 * 若處理過程已播了換頁／動作音，就不再疊一個按鈕音。
 * @returns {() => void} 移除監聽
 */
export function installUiSfxClickListener(doc = typeof document !== 'undefined' ? document : null) {
  if (!doc) return () => {};
  const onClick = (event) => {
    if (!isUiSfxEnabled() || !isSfxClickTarget(event.target)) return;
    const clickedAt = now();
    // iOS Safari 只在使用者手勢當下允許解除靜音；延後播放前先在這裡喚醒。
    const ctx = getAudioContext();
    if (ctx && ctx.state === 'suspended') ctx.resume().catch(() => {});
    setTimeout(() => {
      if (lastPlayedAt >= clickedAt) return;
      playUiSfx('tap');
    }, 0);
  };
  doc.addEventListener('click', onClick, true);
  return () => doc.removeEventListener('click', onClick, true);
}
