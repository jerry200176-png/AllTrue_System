import assert from 'node:assert/strict';
import { formatSubjectOptions } from './subjectLabels.js';

// Unique subject names stay unchanged (no UI clutter).
{
  const result = formatSubjectOptions(
    [
      { id: 64, name: '國文', campus_id: null },
      { id: 66, name: '數學', campus_id: null },
      { id: 73, name: '地理', campus_id: 11 },
    ],
    [{ id: 11, name: '大安' }],
  );
  assert.deepEqual(
    result.map((s) => s.displayName),
    ['國文', '數學', '地理'],
  );
}

// Duplicate names across campuses append the campus name (or fallback #id).
{
  const result = formatSubjectOptions(
    [
      { id: 66, name: '數學', campus_id: null },
      { id: 75, name: '自然', campus_id: 2 },
      { id: 78, name: '自然', campus_id: 11 },
      { id: 74, name: '地科', campus_id: 13 },
      { id: 76, name: '地科', campus_id: 2 },
    ],
    [
      { id: 2, name: '板橋' },
      { id: 11, name: '新莊' },
    ],
  );
  assert.deepEqual(
    result.map((s) => [s.id, s.displayName]),
    [
      [66, '數學'],
      [75, '自然（板橋）'],
      [78, '自然（新莊）'],
      [74, '地科（分校 #13）'],
      [76, '地科（板橋）'],
    ],
  );
}

// Shared + campus-scoped collision labels shared explicitly.
{
  const result = formatSubjectOptions(
    [
      { id: 69, name: '理化', campus_id: null },
      { id: 90, name: '理化', campus_id: 3 },
    ],
    [{ id: 3, name: '大直' }],
  );
  assert.deepEqual(
    result.map((s) => s.displayName),
    ['理化（共用）', '理化（大直）'],
  );
}
