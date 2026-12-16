import { describe, expect, it } from 'vitest';
import fc from 'fast-check';
import { courseLessonCountLabel, monthlyReviewCount } from './courseLessonCountLabel.js';

describe('courseLessonCountLabel', () => {
  it('count mode shows what is left, even at zero; unknown stays a dash', () => {
    expect(courseLessonCountLabel({ isSession: true, remaining: 5, completed: 3 })).toBe('剩 5 堂');
    expect(courseLessonCountLabel({ isSession: true, remaining: 0, completed: 8 })).toBe('剩 0 堂');
    expect(courseLessonCountLabel({ isSession: true, remaining: null, completed: 3 })).toBe('—');
  });
  it('monthly shows lessons taught, never a remaining figure', () => {
    expect(courseLessonCountLabel({ isSession: false, remaining: 99, completed: 7 })).toBe('已上 7 堂');
    expect(courseLessonCountLabel({ isSession: false, completed: 0 })).toBe('已上 0 堂');
    for (const completed of [undefined, null, -1, 2.5, NaN, '', false, '1']) {
      expect(courseLessonCountLabel({ isSession: false, completed })).toBe('出席待確認');
    }
  });
});

describe('monthlyReviewCount', () => {
  const review = (n, month, base) => ({
    calendar_month: month, completed_sessions: n, estimated_charge: 123456,
    sessions: Array.from({ length: n }, (_, i) => ({ session_id: base + i, date: month + '-01' })),
  });
  it('counts individual lessons across months regardless of price or order, never partially', () => {
    fc.assert(fc.property(fc.array(fc.integer({ min: 0, max: 12 }), { maxLength: 12 }), lengths => {
      const rows = lengths.map((n, index) => review(n, '2026-' + String(index + 1).padStart(2, '0'), 1 + 20 * index));
      const count = lengths.reduce((a, b) => a + b, 0);
      expect(monthlyReviewCount(rows)).toBe(count);
      expect(monthlyReviewCount([...rows].reverse())).toBe(count);
      if (rows.length) {
        expect(monthlyReviewCount([...rows, rows[0]])).toBeNull();
        expect(monthlyReviewCount([...rows.slice(1), { ...rows[0], completed_sessions: lengths[0] + 1 }])).toBeNull();
      }
    }), { numRuns: 75, seed: 6388 });
  });
  it('refuses malformed, cross-month or duplicated evidence without discarding a verified empty month', () => {
    const row = review(1, '2026-09', 7);
    expect(monthlyReviewCount([])).toBe(0);
    expect(monthlyReviewCount([review(0, '2026-09', 7)])).toBe(0);
    for (const bad of [undefined, {}, [null], [row, review(1, '2026-10', 7)],
      [{ ...row, calendar_month: '2026-10' }], [{ ...row, completed_sessions: '1' }],
      [{ ...row, sessions: undefined }], [{ ...row, sessions: [null] }],
      [{ ...row, calendar_month: '2026-02', sessions: [{ session_id: 7, date: '2026-02-29' }] }],
      [review(1, '2026-13', 8)], [review(1, '2026-10', 0)]]) {
      expect(monthlyReviewCount(bad)).toBeNull();
    }
  });
});
