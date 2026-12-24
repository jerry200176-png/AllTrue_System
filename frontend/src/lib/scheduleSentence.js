import { addDays } from './calendarDateUtils.js';
import { dayLabel, dayOfWeekFromDate } from './calendarFormat.js';

/**
 * #6468: one typed sentence → which lesson, and what to do with it. Rules only: no model, no request, no guess.
 * Anything it cannot place (a second name, 「每週」, 「不」…) refuses the whole sentence.
 *
 * `lessons` are the lessons of the shown week, each with `date` (YYYY-MM-DD), `student_id`, `student_name`, `start_time`.
 * A bare weekday is the one of the shown week; 這週／下週／今天／明天 count from `today`.
 */

const TOKEN = /(?:(?<week>上|這|本|下下|下)\s*個?\s*)?(?:週|周|星期|禮拜)\s*(?<dow>[一二三四五六日天])|(?<rel>今天|明天|後天)|(?<slash>\d+(?:\/\d+)+)|(?<month>\d{1,2})\s*月\s*(?<day>\d{1,2})\s*[日號]?|(?<part>上午|早上|中午|下午|傍晚|晚上)?\s*(?<hour>\d{1,2})\s*(?::\s*(?<minute>\d{2})|點\s*(?<past>半|\d{1,2}(?![\d/:月])\s*分?)?)|(?<leave>請假)|(?<move>(?:改期|改|調課|調|換|移)\s*[到至成為]?)/g;
const FILLER = /同學|學生|幫我|麻煩|謝謝|上課|時間|[請把將從要想的課那這堂節\s,、。.!]/g;
const WEEKS = { 上: -1, 這: 0, 本: 0, 下: 1, 下下: 2 };
const DAYS = { 一: 1, 二: 2, 三: 3, 四: 4, 五: 5, 六: 6, 日: 7, 天: 7 };
const FIRST_START = 8 * 60; // the start times the reschedule dialog offers: 08:00 to 22:30
const LAST_START = 22 * 60 + 30;

const plain = (value) => String(value ?? '').normalize('NFKC').toLowerCase();
const hm = (value) => String(value || '').slice(0, 5);
const mondayOf = (ymd) => addDays(ymd, 1 - dayOfWeekFromDate(ymd));
const spoken = (ymd) => `${Number(ymd.slice(5, 7))}/${Number(ymd.slice(8, 10))}（${dayLabel(dayOfWeekFromDate(ymd))}）`;

/** Names found in the sentence, longest first, so 王小明 is never read as 王小. */
function takeNames(sentence, lessons) {
  const names = new Map();
  for (const lesson of lessons) {
    const key = plain(lesson.student_name).replace(/\s/g, '');
    if (key && key !== '—') names.set(key, lesson.student_name);
  }
  const found = [];
  let rest = sentence;
  for (const key of [...names.keys()].sort((a, b) => b.length - a.length)) {
    const pattern = [...key].map((c) => c.replace(/[.*+?^${}()|[\]\\]/g, '\\$&')).join('\\s*');
    const without = rest.replace(new RegExp(pattern, 'g'), ' ');
    if (without !== rest) found.push({ key, name: names.get(key) });
    rest = without;
  }
  return { found, rest };
}

function readTime({ part, hour, minute, past }) {
  let h = Number(hour);
  const min = minute !== undefined ? Number(minute) : (past === '半' ? 30 : parseInt(past, 10) || 0);
  if (!part) {
    // 6點 or 6:00 can be either half of the day; 06:00 and 18:00 cannot.
    if (h >= 1 && h <= 11 && hour.length === 1) return { error: 'half' };
    if (h >= 10 && h <= 11 && minute === undefined) return { error: 'half' };
  } else if (part === '上午' || part === '早上') {
    if (h >= 12) return { error: 'time' };
  } else if (part === '中午') {
    if (h >= 1 && h <= 2) h += 12;
    else if (h < 11 || h > 14) return { error: 'time' };
  } else if (h === 0 || (h === 12 && part !== '下午')) {
    return { error: 'time' };
  } else if (h < 12) {
    h += 12;
  }
  const total = h * 60 + min;
  if (min > 59 || total % 30 || total < FIRST_START || total > LAST_START) return { error: 'time' };
  return { value: `${String(h).padStart(2, '0')}:${String(min).padStart(2, '0')}` };
}

/** A month and day without a year means the one nearest to `near`. */
function nearestDate(month, day, near) {
  const year = Number(near.slice(0, 4));
  const away = (ymd) => Math.abs(new Date(`${ymd}T12:00:00`) - new Date(`${near}T12:00:00`));
  return [year - 1, year, year + 1]
    .map((y) => `${y}-${String(month).padStart(2, '0')}-${String(day).padStart(2, '0')}`)
    .filter((ymd) => addDays(ymd, 0) === ymd)
    .sort((a, b) => away(a) - away(b))[0] || null;
}

function readDay({ week, dow, rel, slash, month, day }, { shownMonday, today, near }) {
  if (dow) return addDays(week ? addDays(mondayOf(today), WEEKS[week] * 7) : shownMonday, DAYS[dow] - 1);
  if (rel) return addDays(today, ['今天', '明天', '後天'].indexOf(rel));
  const parts = slash ? slash.split('/') : [month, day];
  return parts.length === 2 ? nearestDate(Number(parts[0]), Number(parts[1]), near) : null;
}

export function parseScheduleSentence(text, lessons, today) {
  const refuse = (problem, example = '王小明 週三 改 週五 18:00') => ({ ok: false, message: `${problem}例如：${example}` });
  const sentence = plain(text).trim();
  if (!sentence) return refuse('請先打一句話。');
  if (!lessons?.length) return refuse('畫面上這一週沒有課，請先翻到要改的那一週。');

  const { found, rest } = takeNames(sentence, lessons);
  if (!found.length) return refuse('這一週的課表找不到這位學生，請寫全名。');
  if (found.length > 1) return refuse('一次只能處理一位學生。');
  const { key, name } = found[0];
  const mine = lessons.filter((lesson) => plain(lesson.student_name).replace(/\s/g, '') === key);
  if (new Set(mine.map((lesson) => String(lesson.student_id))).size > 1) {
    return { ok: false, message: `這一週有兩位以上的學生叫${name}，請直接點課表上那堂課。` };
  }

  const tokens = [];
  const unread = rest.replace(TOKEN, (raw, ...args) => {
    const groups = args.at(-1);
    const type = groups.leave ? 'leave' : groups.move ? 'move' : groups.hour ? 'time' : 'day';
    tokens.push({ type, raw: raw.trim(), ...groups });
    return ' ';
  }).replace(FILLER, '');
  const only = (type, list = tokens) => list.filter((token) => token.type === type);

  const moveAt = tokens.map((token) => token.type).lastIndexOf('move');
  const leaving = only('leave').length > 0;
  const moveExample = `${name} 週三 改 週五 18:00`;
  const example = leaving ? `${name} 週三 請假` : moveExample;
  if (!leaving && moveAt < 0) return refuse('沒寫要調課還是請假。', moveExample);
  if (leaving && moveAt >= 0) return refuse('調課和請假一次只能做一件。', example);

  const before = leaving ? tokens : tokens.slice(0, moveAt);
  const after = leaving ? [] : tokens.slice(moveAt + 1);
  if ([before, after].some((side) => only('day', side).length > 1 || only('time', side).length > 1)) {
    return refuse(leaving ? '一次只能請一堂課的假。' : '一次只能改一堂課，新的時間只要寫幾點開始。', example);
  }
  if (unread) return refuse(`看不懂「${unread}」，請拿掉或換個寫法。`, example);
  const [oldDay] = only('day', before);
  const [oldTime] = only('time', before);
  const [newDay] = only('day', after);
  const [newTime] = only('time', after);
  if (!oldDay) return refuse('沒寫是哪一天的課。', example);
  if (!leaving && !newDay && !newTime) return refuse('沒寫要改到什麼時候。', example);

  for (const token of [oldTime, newTime].filter(Boolean)) {
    Object.assign(token, readTime(token));
    if (token.error === 'half') return refuse(`「${token.raw}」請寫清楚是上午還是下午。`, '下午6點，或 18:00');
    if (token.error) return refuse(`「${token.raw}」不能排課，只能選 08:00 到 22:30 的整點或半點。`, example);
  }

  const shownMonday = mondayOf(lessons[0].date);
  const oldDate = readDay(oldDay, { shownMonday, today, near: shownMonday });
  if (!oldDate) return refuse(`「${oldDay.raw}」不是正確的日期。`, `${name} 12/30 請假`);
  if (mondayOf(oldDate) !== shownMonday) return refuse(`${spoken(oldDate)}不在畫面上這一週，請先翻到那一週再打。`, example);

  const thatDay = mine.filter((lesson) => lesson.date === oldDate);
  if (!thatDay.length) return refuse(`${name} ${spoken(oldDate)}沒有課，請看一下課表上是哪一天。`, example);
  const matches = oldTime ? thatDay.filter((lesson) => hm(lesson.start_time) === oldTime.value) : thatDay;
  const starts = [...new Set(thatDay.map((lesson) => hm(lesson.start_time)))].sort();
  if (!matches.length) return refuse(`${name} ${spoken(oldDate)}沒有 ${oldTime.value} 的課，那天是 ${starts.join('、')}。`, example);
  if (matches.length > 1 && (oldTime || starts.length === 1)) {
    return { ok: false, message: `${name} ${spoken(oldDate)}有兩堂同時間的課，請直接點課表上那堂課。` };
  }
  if (matches.length > 1) {
    return refuse(`${name} ${spoken(oldDate)}有 ${matches.length} 堂課（${starts.join('、')}），請加上原本的時間。`,
      `${name} ${dayLabel(dayOfWeekFromDate(oldDate))} ${starts[0]} ${leaving ? '請假' : '改 週五 18:00'}`);
  }
  const [lesson] = matches;
  if (leaving) return { ok: true, intent: 'leave', lesson };

  const newDate = newDay ? readDay(newDay, { shownMonday, today, near: today }) : oldDate;
  if (!newDate) return refuse(`「${newDay.raw}」不是正確的日期。`, `${name} 週三 改 12/30 18:00`);
  if (newDate < today) return refuse(`${spoken(newDate)}已經過了，請寫今天以後的日期。`, `${name} 週三 改 下週五 18:00`);
  const newStart = newTime ? newTime.value : hm(lesson.start_time);
  if (newDate === oldDate && newStart === hm(lesson.start_time)) return refuse('新的時間和原本一樣。', example);
  return { ok: true, intent: 'reschedule', lesson, newDate, newStart };
}
