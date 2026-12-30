// A blank calendar for administrative review. Never include an attendance record or suggest paid hours.
export function missingPunchSheet(month) {
  if (typeof month !== 'string' || !/^[1-9]\d{3}-(0[1-9]|1[0-2])$/.test(month)) return null;
  const [year, number] = month.split('-').map(Number);
  const days = new Date(Date.UTC(year, number, 0)).getUTCDate();
  const rows = ['日期,星期,老師姓名,實際分校,實際上班時間,實際下班時間,缺卡原因,行政核對'];
  for (let day = 1; day <= days; day++) {
    const date = `${month}-${String(day).padStart(2, '0')}`;
    const weekday = '日一二三四五六'[new Date(Date.UTC(year, number - 1, day)).getUTCDay()];
    rows.push(`${date},${weekday},,,,,,`);
  }
  const csv = '\uFEFF' + rows.join('\r\n') + '\r\n';
  return { filename: `缺卡工時核對表-${month}.csv`, href: 'data:text/csv;charset=utf-8,' + encodeURIComponent(csv) };
}
