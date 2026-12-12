import test from 'node:test';
import assert from 'node:assert/strict';
import { CURRICULUM_CATALOG, catalogFor, catalogUnits } from './curriculumCatalog.js';

test('every catalog entry fits what the template API accepts', () => {
  assert.equal(new Set(CURRICULUM_CATALOG.map((c) => c.key)).size, CURRICULUM_CATALOG.length);
  for (const c of CURRICULUM_CATALOG) {
    const units = catalogUnits(c);
    assert.ok(c.label.length <= 120 && c.publisher.length <= 40, c.key);
    assert.ok(units.length > 0 && units.length <= 80, c.key);
    for (const u of units) {
      assert.equal(u.title.trim(), u.title);
      assert.ok(u.title.length > 0 && u.title.length <= 120 && u.note.length <= 255, `${c.key} ${u.title}`);
    }
  }
});

test('social studies keeps the introduction, different part lengths and book order', () => {
  const books = catalogFor('Social', 'J1');
  assert.equal(books[0]?.label, '七年級上學期社會（翰林）');
  const units = catalogUnits(books[0]);
  assert.deepEqual(units[6], { title: '導言 歷史的基礎觀念', note: '第二篇 臺灣的歷史（上）' });
  assert.equal(units[18].title, '第六章 部落與公民參與');
  assert.equal(catalogUnits(books[1]).length, 18);
  const j2 = catalogFor('Social', 'J2');
  assert.deepEqual(j2.map(c => c.semester), [1, 2]);
  assert.deepEqual(j2[0].chapters.map(([, sections]) => sections.length), [4, 2, 6, 6]);
  assert.equal(catalogUnits(j2[1]).length, 18);
  assert.deepEqual(catalogFor('Social', 'J3'), []);
});

test('offers only the chosen subject and grade, in book order', () => {
  const j1 = catalogFor('Math', 'J1');
  assert.equal(j1.length, 6);
  assert.ok(j1.every((c) => c.subject === 'Math' && c.grade === 'J1'));
  assert.deepEqual(catalogFor('Chinese', 'J1').map((c) => `${c.semester}${c.publisher}`), ['1翰林', '2翰林']);
  assert.deepEqual(catalogFor('Chinese', 'J3'), []);
  assert.deepEqual(catalogUnits(catalogFor('Chinese', 'J1')[0])[0], { title: '第1課 夏夜', note: '' });
  const en = catalogFor('English', 'J2');
  assert.deepEqual(en.map((c) => `${c.semester}${c.publisher}`), ['1康軒', '1翰林', '2康軒', '2翰林']);
  assert.equal(en[0].label, '八年級上學期英文（康軒）');
  assert.equal(catalogUnits(en[0]).length, 6);
  assert.deepEqual(catalogUnits(en[0])[1], { title: "Lesson 2 Why Didn't You See a Doctor?", note: '' }); // no chapter level
  assert.deepEqual(catalogFor('English', 'J3'), []);
  const hanlin = j1.find((c) => c.publisher === '翰林' && c.semester === 1);
  assert.equal(hanlin.label, '七年級上學期數學（翰林）');
  assert.deepEqual(catalogUnits(hanlin)[0], { title: '1-1 正數與負數', note: '第一章 數與數線' });
});
