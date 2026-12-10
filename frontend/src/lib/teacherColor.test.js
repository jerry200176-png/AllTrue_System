// 純 Node 單元測試（#740 Step 3）— 無 Vue test-utils / jsdom。
// getTeacherColor 由老師 id 決定顏色（in-app #624），memo 只是快取。
import assert from 'node:assert/strict';
import { wcagContrast } from 'culori';
import {
  getTeacherColor,
  getTeacherCardColors,
  getTeacherOnColor,
  setTeacherColorChoices,
  __resetTeacherColorCache,
  __paletteSize,
} from './teacherColor.js';

let passed = 0;
function test(name, fn) {
  __resetTeacherColorCache(); // 每個測項從乾淨快取開始，避免跨測項污染
  fn();
  passed++;
  console.log(`  ✓ ${name}`);
}

console.log('teacherColor — 依老師 id 固定配色');

test('falsy teacherId → 灰色 #90A4AE，且不寫入快取', () => {
  assert.equal(getTeacherColor(0), '#90A4AE');
  assert.equal(getTeacherColor(null), '#90A4AE');
  assert.equal(getTeacherColor(''), '#90A4AE');
  assert.equal(getTeacherColor(105), '#1E88E5'); // 105 % 15 = 0 → palette[0]
});

test('顏色只看老師 id：id 1、2、3 拿 palette[1]、[2]、[3]', () => {
  assert.equal(getTeacherColor(1), '#43A047');
  assert.equal(getTeacherColor(2), '#8E24AA');
  assert.equal(getTeacherColor(3), '#FB8C00');
  assert.equal(getTeacherColor('3'), '#FB8C00', '字串 id 與數字 id 同色');
});

test('in-app #624：載入順序改變，每位老師的顏色不變', () => {
  const ids = [168, 81, 205, 12, 47, 300];
  const first = Object.fromEntries(ids.map((id) => [id, getTeacherColor(id)]));
  __resetTeacherColorCache();
  getTeacherColor(999); // 多載入一位新老師也不能推動其他人的顏色
  for (const id of [...ids].reverse()) assert.equal(getTeacherColor(id), first[id], `teacher ${id}`);
});

test('所有固定老師底色和預設灰色配上至少 4.5:1 的文字', () => {
  for (let id = 0; id <= __paletteSize; id++) {
    const { background, color, borderLeft } = getTeacherCardColors(id);
    assert.equal(borderLeft, `4px solid ${getTeacherColor(id)}`);
    assert.ok(wcagContrast(background, color) >= 7);
    assert.ok(wcagContrast(getTeacherColor(id), getTeacherOnColor(id)) >= 4.5);
  }
});

test('主任選的顏色優先，清掉後回到自動顏色', () => {
  const auto = getTeacherColor(7);
  setTeacherColorChoices({ 7: '#111111' });
  assert.equal(getTeacherColor(7), '#111111');
  assert.equal(getTeacherOnColor(7), '#fff');
  setTeacherColorChoices({});
  assert.equal(getTeacherColor(7), auto);
});

test('Cache Hit：同一 teacherId 第二次回傳相同顏色', () => {
  const first = getTeacherColor(7);
  getTeacherColor(8);
  assert.equal(getTeacherColor(7), first);
});

test('相鄰 id 顏色不同，且兩個相近的綠色不相鄰；超過 palette 長度輪替回頭', () => {
  const greens = new Set(['#43A047', '#7CB342']);
  for (let id = 1; id <= __paletteSize * 2; id++) {
    const a = getTeacherColor(id);
    const b = getTeacherColor(id + 1);
    assert.ok(/^#[0-9A-F]{6}$/.test(a), `id=${id} 顏色應為合法 hex`);
    assert.notEqual(a, b, `id ${id} / ${id + 1}`);
    assert.ok(!(greens.has(a) && greens.has(b)), `id ${id} / ${id + 1} 都是綠色`);
  }
  assert.equal(getTeacherColor(__paletteSize), '#1E88E5', 'id = palette 長度 → 回到 palette[0]');
});

test('字串型別 teacherId 也能穩定快取', () => {
  const a = getTeacherColor('teacher-42');
  assert.equal(getTeacherColor('teacher-42'), a);
});

console.log(`\nteacherColor.test.js — ${passed} passed ✅`);
