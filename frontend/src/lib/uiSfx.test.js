/**
 * Node regression：介面操作音效（in-app #667）——所有角色可開、按鈕點擊播一聲、同一次點擊不疊兩聲。
 */
import assert from 'node:assert/strict';
import test from 'node:test';

const store = new Map();
globalThis.localStorage = {
  getItem: (k) => (store.has(k) ? store.get(k) : null),
  setItem: (k, v) => store.set(k, String(v)),
};
let tones = 0;
globalThis.window = {
  AudioContext: class {
    constructor() { this.currentTime = 0; this.state = 'running'; this.destination = {}; }
    createOscillator() { return { frequency: { setValueAtTime() {} }, connect() {}, start() { tones += 1; }, stop() {} }; }
    createGain() { return { gain: { setValueAtTime() {}, exponentialRampToValueAtTime() {} }, connect() {} }; }
  },
};

const { isUiSfxEnabled, setUiSfxEnabled, playUiSfx, isSfxClickTarget, installUiSfxClickListener } = await import('./uiSfx.js');

function fakeDoc() {
  const listeners = [];
  return {
    addEventListener: (type, fn, capture) => listeners.push({ type, fn, capture }),
    removeEventListener: (type, fn) => listeners.splice(listeners.findIndex((l) => l.fn === fn), 1),
    click(target) { listeners.filter((l) => l.type === 'click').forEach((l) => l.fn({ target })); },
    listeners,
  };
}
const button = (attrs = {}) => ({ disabled: false, ...attrs, getAttribute: (k) => attrs[k] ?? null, closest() { return this; } });
const nothing = { closest: () => null };
const tick = () => new Promise((r) => setTimeout(r, 5));

test('預設關閉；沿用舊的老師設定鍵，已開的人不必重設', () => {
  assert.equal(isUiSfxEnabled(), false);
  assert.equal(playUiSfx('tap'), false);
  store.set('teacher_ui_sfx_enabled', '1');
  assert.equal(isUiSfxEnabled(), true);
  setUiSfxEnabled(false);
  assert.equal(store.get('teacher_ui_sfx_enabled'), '0');
});

test('可以按的才算；停用的按鈕不算', () => {
  assert.equal(isSfxClickTarget(button()), true);
  assert.equal(isSfxClickTarget(button({ disabled: true })), false);
  assert.equal(isSfxClickTarget(button({ 'aria-disabled': 'true' })), false);
  assert.equal(isSfxClickTarget(nothing), false);
  assert.equal(isSfxClickTarget(null), false);
});

test('開啟後點按鈕播一聲；關閉時不播；移除監聽後不播', async () => {
  const doc = fakeDoc();
  const remove = installUiSfxClickListener(doc);
  assert.equal(doc.listeners[0].capture, true);

  setUiSfxEnabled(false);
  tones = 0; doc.click(button()); await tick();
  assert.equal(tones, 0);

  setUiSfxEnabled(true);
  tones = 0; doc.click(button()); await tick();
  assert.equal(tones, 1, 'tap = 一個音');

  tones = 0; doc.click(nothing); await tick();
  assert.equal(tones, 0, '點空白處不播');

  remove();
  tones = 0; doc.click(button()); await tick();
  assert.equal(tones, 0);
});

test('同一次點擊已經播了換頁音，就不再疊按鈕音', async () => {
  const doc = fakeDoc();
  const remove = installUiSfxClickListener(doc);
  setUiSfxEnabled(true);
  tones = 0;
  doc.click(button());
  playUiSfx('nav'); // 按鈕自己的處理換了頁
  await tick();
  assert.equal(tones, 2, '只有換頁的兩個音，沒有多一個 tap');
  remove();
});
