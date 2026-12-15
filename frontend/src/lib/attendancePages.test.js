import assert from 'node:assert/strict';
import test from 'node:test';
import { nextMakeupPage, readMakeupPage, recordPageComplete } from './attendancePages.js';

const day = '2026-06-20';
const ids = list => list.map(row => row.class_session_id);
function lesson(id) {
  return {
    class_session_id: id, student_id: id + 5, student_class_id: id + 2, teacher_id: 7,
    session_date: day, start_time: '08:20', end_time: '09:00', session_status: 'completed',
    student_name: '學生' + id, teacher_name: '老師', subject_name: '數學',
  };
}
function answer(queue, size, page) {
  return {
    data: queue.slice((page - 1) * size, page * size), current_page: page, total: queue.length,
    last_page: Math.max(1, Math.ceil(queue.length / size)), per_page: size,
  };
}

test('a mark at any position preserves the order and row identity of all remaining choices', () => {
  for (const size of [1, 2, 7, 50]) {
    for (const pages of [1, 2, 3]) {
      const loaded = size * pages;
      const source = Array.from({ length: loaded + size + 1 }, (_, i) => lesson(loaded + size + 1 - i));
      for (let pos = 0; pos < loaded; ++pos) {
        const queue = source.filter((_, i) => i !== pos);
        const kept = queue.slice(0, loaded - 1);
        let state = { rows: kept, stride: size, total: queue.length };
        let reads = 0;
        do {
          const next = nextMakeupPage(state);
          state = readMakeupPage(answer(queue, size, next), state, day, day);
          assert.ok(state);
          assert.ok(++reads <= 2);
        } while (state.refilled && state.hasMore);
        // With one row per page the whole page was removed and no partial page remains.
        const expected = size === 1 ? kept.length + 1 : loaded + size;
        assert.deepEqual(ids(state.rows), ids(queue.slice(0, expected)));
        assert.equal(state.hasMore, expected < queue.length);
        kept.forEach((row, i) => assert.equal(state.rows[i], row));
      }
    }
  }
});

test('empty pages, partial pages and multiple confirmed removals never skip a still-pending lesson', () => {
  assert.equal(nextMakeupPage(null), 1);
  assert.deepEqual(readMakeupPage(answer([], 50, 1), null, day, day).rows, []);
  for (const size of [1, 2, 7, 50]) {
    const source = Array.from({ length: 3 * size + 1 }, (_, i) => lesson(i + 1));
    for (let removed = 0; removed <= 2 * size; ++removed) {
      const queue = source.slice(removed);
      const kept = source.slice(removed, 2 * size);
      let state = { rows: kept, stride: size, total: queue.length };
      let reads = 0;
      do {
        state = readMakeupPage(answer(queue, size, nextMakeupPage(state)), state, day, day);
        assert.ok(state);
        assert.ok(++reads <= 3);
      } while (state.hasMore);
      assert.deepEqual(ids(state.rows), ids(queue));
    }
  }
});

test('changing a marked page cannot silently replace a choice or claim a completed list', () => {
  const queue = [lesson(3), lesson(2), lesson(1)];
  const previous = { rows: queue.slice(0, 1), stride: 2, total: 3 };
  const sample = answer(queue, 2, 1);
  for (const bad of [
    { per_page: 3 }, { current_page: 2 }, { last_page: 1 }, { total: 4 }, { data: [] },
    { data: [lesson(3)] }, { data: [lesson(3), lesson(3)] }, { data: [lesson(2), lesson(3)] },
    { data: [{ ...lesson(3), teacher_id: 8 }, lesson(2)] },
    { data: [{ ...lesson(3), session_status: 'scheduled' }, lesson(2)] },
  ]) assert.equal(readMakeupPage({ ...sample, ...bad }, previous, day, day), null);
  assert.deepEqual(ids(previous.rows), [3]);
});

test('sign-in ids are unique even across numeric and string representations', () => {
  const mark = { id: 51, ClassSessionID: 11, Status: 'present', SignInDT: day + ' 09:00:00' };
  assert.ok(recordPageComplete(answer([mark], 200, 1), day));
  for (const id of ['51', '051', [51], true, null, 0, -1, Number.MAX_SAFE_INTEGER + 1]) {
    assert.equal(recordPageComplete(answer([mark, { ...mark, id }], 200, 1), day), false);
  }
});
