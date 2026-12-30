import { describe, expect, it } from 'vitest';
import { missingPunchSheet } from './missingPunchSheet.js';

describe('blank whole-day punch reconciliation sheet', () => {
  it.each([['2028-02', 29], ['2027-02', 28], ['2026-04', 30], ['2026-12', 31]])('covers only %s', (month, days) => {
    const sheet = missingPunchSheet(month);
    expect(sheet.filename).toBe(`缺卡工時核對表-${month}.csv`);
    const csv = decodeURIComponent(sheet.href.split(',')[1]);
    const rows = csv.split('\r\n');
    expect(rows.shift()).toBe('\uFEFF日期,星期,老師姓名,實際分校,實際上班時間,實際下班時間,缺卡原因,行政核對');
    expect(rows.pop()).toBe('');
    expect(rows).toHaveLength(days);
    rows.forEach((row, index) => {
      const date = `${month}-${String(index + 1).padStart(2, '0')}`;
      expect(row.split(',')).toEqual([date, '日一二三四五六'[new Date(date).getUTCDay()], '', '', '', '', '', '']);
    });
  });
  it.each([null, undefined, '', '0000-01', '2026-00', '2026-13', '2026-2', '2026-12\n', '=1+1', '2026-01,姓名', ['2027-01']])('rejects %j', value => {
    expect(missingPunchSheet(value)).toBeNull();
  });
});
