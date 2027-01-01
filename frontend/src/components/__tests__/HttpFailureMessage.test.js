import { describe, it, expect } from 'vitest';
import { httpFailureMessage, humanizeApiErrorMessage } from '../../lib/humanizeApiErrorMessage.js';

// in-app #375 family: a rejected request must name the reason or the HTTP status,
// never "網路錯誤" / "未知錯誤".
describe('httpFailureMessage', () => {
  it('prefers the first field error', () => {
    expect(httpFailureMessage(422, { errors: { x: ['日期不可早於合約開始日'] }, message: 'The given data was invalid.' }))
      .toBe('日期不可早於合約開始日');
  });
  it('falls back to the server message', () => {
    expect(httpFailureMessage(409, { message: '帳單已作廢' })).toBe('帳單已作廢');
  });
  it('names the HTTP status when the body has no reason (HTML 502, empty body)', () => {
    expect(httpFailureMessage(502, {})).toContain('HTTP 502');
    expect(httpFailureMessage(500, null)).toContain('HTTP 500');
  });
  it('turns known attendance / learning-record English messages into Chinese (TD-082)', () => {
    expect(httpFailureMessage(409, { message: 'Attendance already recorded' })).toBe('這堂課已經有出缺勤紀錄');
    expect(httpFailureMessage(422, { message: 'Session does not match class' })).toBe('這堂課不屬於所選的課程');
    expect(httpFailureMessage(409, { message: 'Record already approved' })).toBe('這筆紀錄已經核准過了');
  });
  it('maps the next wave of common backend English messages (TD-082)', () => {
    expect(httpFailureMessage(422, { message: 'Invalid request' })).toBe('資料有誤，請檢查後再試');
    expect(httpFailureMessage(404, { message: 'Package not found' })).toBe('找不到課程包');
  });
});

// TD-082: backend English messages that reach staff screens must read as plain Chinese.
describe('humanizeApiErrorMessage (TD-082 wave 3)', () => {
  it.each([
    'Entry deadline has passed',
    'Candidate expired. Please regenerate candidates.',
  ])('translates %s', (msg) => {
    expect(humanizeApiErrorMessage(msg)).toMatch(/[\u4e00-\u9fff]/);
  });
});
