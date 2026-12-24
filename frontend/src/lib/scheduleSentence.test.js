import { describe, expect, it } from 'vitest';
import { parseScheduleSentence } from './scheduleSentence.js';

const TODAY = '2026-12-24'; // Thursday; the shown week is 12/21–12/27
const lesson = (id, student_id, student_name, date, start_time) => ({ id, student_id, student_name, date, start_time });
const LESSONS = [
  lesson(1, 1, '王小明', '2026-12-23', '16:00'),
  lesson(2, 1, '王小明', '2026-12-26', '10:00:00'),
  lesson(3, 2, '王小', '2026-12-23', '16:00'),
  lesson(4, 3, '李華', '2026-12-24', '16:00'),
  lesson(5, 3, '李華', '2026-12-24', '19:00'),
  lesson(6, 4, '陳安', '2026-12-25', '16:00'),
  lesson(7, 5, '陳安', '2026-12-26', '18:00'),
  lesson(8, 6, 'Amy Lin', '2026-12-25', '18:00'),
  lesson(9, 7, '林一', '2026-12-25', '18:00'),
  lesson(10, 7, '林一', '2026-12-25', '18:00'),
];
const parse = (text, lessons = LESSONS) => parseScheduleSentence(text, lessons, TODAY);

describe('parseScheduleSentence (#6468)', () => {
  it.each([
    ['王小明 週三 改 週五 18:00', 1, '2026-12-25', '18:00'],
    ['王小明週三的課調到12/30 19:00', 1, '2026-12-30', '19:00'],
    ['王 小 明　星期三 改 １２／３０ １９：００', 1, '2026-12-30', '19:00'],
    ['幫我把王小明禮拜三的課移到12月30日下午6點，謝謝', 1, '2026-12-30', '18:00'],
    ['王小明 週三 換到 明天 晚上7點半', 1, '2026-12-25', '19:30'],
    ['王小明 12/26 改 後天 18點半', 2, '2026-12-26', '18:30'],
    ['王小明 週六 改 18點', 2, '2026-12-26', '18:00'], // only a new time: same day
    ['王小明 週六 改 下週一', 2, '2026-12-28', '10:00'], // only a new day: same time
    ['王小明 週六 改 1/2', 2, '2027-01-02', '10:00'], // the nearest 1/2 is next year
    ['李華 今天 19:00 改 週五', 5, '2026-12-25', '19:00'],
    ['王小 週三 改 週五 18:00', 3, '2026-12-25', '18:00'],
  ])('moves a lesson: %s', (text, id, newDate, newStart) => {
    expect(parse(text)).toMatchObject({ ok: true, intent: 'reschedule', lesson: { id }, newDate, newStart });
  });

  it.each([
    ['王小明 週三 請假', 1],
    ['王小明 12/26 請假', 2],
    ['王小明 請假 後天', 2],
    ['李華 週四 19:00 請假', 5],
    ['amy lin 週五 請假', 8],
  ])('takes leave: %s', (text, id) => {
    expect(parse(text)).toMatchObject({ ok: true, intent: 'leave', lesson: { id } });
  });

  it.each([
    ['', '請先打一句話'],
    ['張三 週三 請假', '找不到這位學生'],
    ['王小明明 週三 請假', '看不懂「明」'], // someone else, not 王小明
    ['王小明 李華 週三 請假', '一次只能處理一位學生'],
    ['陳安 週五 請假', '有兩位以上的學生叫陳安'],
    ['王小明 週三', '沒寫要調課還是請假'],
    ['王小明 週三 請假 改 週五', '一次只能做一件'],
    ['王小明 請假', '沒寫是哪一天的課'],
    ['王小明 改 週五 18:00', '沒寫是哪一天的課'],
    ['王小明 週三 改', '沒寫要改到什麼時候'],
    ['王小明 週三 改 週五 週六', '一次只能改一堂課'],
    ['王小明 週三 改 週五 18:00-20:00', '新的時間只要寫幾點開始'],
    ['王小明 週三 週六 請假', '一次只能請一堂課的假'],
    ['王小明 週三 不請假', '看不懂「不」'],
    ['王小明 每週三 改 週五', '看不懂「每」'],
    ['王小明 週三 改 週五 6點', '上午還是下午'],
    ['王小明 週三 改 週五 6:00', '上午還是下午'],
    ['王小明 週三 改 週五 18:15', '整點或半點'],
    ['王小明 週三 改 週五 06:00', '08:00 到 22:30'],
    ['王小明 2/30 請假', '不是正確的日期'],
    ['王小明 週三 改 13/1', '不是正確的日期'],
    ['王小明 12/30 請假', '12/30（週三）不在畫面上這一週'],
    ['王小明 下週三 請假', '不在畫面上這一週'],
    ['王小明 週一 請假', '王小明 12/21（週一）沒有課'],
    ['李華 週四 請假', '有 2 堂課（16:00、19:00），請加上原本的時間'],
    ['李華 週四 17:00 請假', '沒有 17:00 的課'],
    ['林一 週五 請假', '兩堂同時間的課'],
    ['王小明 週六 改 週三', '12/23（週三）已經過了'],
    ['王小明 週六 改 12/20', '12/20（週日）已經過了'],
    ['王小明 週六 改 10:00', '和原本一樣'],
  ])('refuses instead of guessing: %s', (text, reason) => {
    const result = parse(text);
    expect(result.ok).toBe(false);
    expect(result.message).toContain(reason);
    expect(result.message).toMatch(/例如：|請直接點課表上那堂課/);
  });

  it('asks to page when the shown week has no lessons', () => {
    expect(parse('王小明 週三 請假', []).message).toContain('請先翻到要改的那一週');
  });

  it('reads a bare weekday in the shown week, and 下週 from today', () => {
    const next = [lesson(11, 1, '王小明', '2026-12-30', '16:00')];
    expect(parse('王小明 週三 改 週五', next)).toMatchObject({ ok: true, lesson: { id: 11 }, newDate: '2027-01-01' });
    expect(parse('王小明 下週三 請假', next)).toMatchObject({ ok: true, lesson: { id: 11 } });
    expect(parse('王小明 今天 請假', next).message).toContain('12/24（週四）不在畫面上這一週');
  });
});
