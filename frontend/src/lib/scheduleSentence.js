import { addDays } from './calendarDateUtils.js';
import { dayLabel, dayOfWeekFromDate } from './calendarFormat.js';
import { filterEffectiveSessions } from './sessionOccurrenceFilter.js';
import { isLeaveStatus } from './sessionStatus.js';

/**
 * #6468: one typed sentence → which lesson, and what to do with it. Rules only: no model, no request, no guess.
 * Anything it cannot place (a second name, 「每週」, 「不」…) refuses the whole sentence.
 *
 * `lessons` are fetchClassSessionsProjection items (`date`, `startTime`, `studentId`, `studentName`, `studentClassId`,
 * `status`) of sentenceRange(today). A bare weekday is this week's for the lesson, and the lesson's own week for the
 * new time; 這週／下週／今天／明天 count from `today`. A day that is over is never acted on, and is said first.
 * A refusal carries `understood: true` when the words were clear and only the day or the timetable says no.
 */

// 下週的星期五 and 下週五 denote one day. Keep the prefix on that day before whole-week parsing.
const TOKEN = /(?:(?<week>上上|上|這|本|下下|下)\s*個?\s*(?:(?:週|周|星期|禮拜)\s*的?\s*)?)?(?:週|周|星期|禮拜)\s*(?<dow>[一二三四五六日天])|(?<rel>大前天|前天|昨[天日晚]|今天|明天|後天)|(?<slash>\d+(?:\/\d+)+)|(?<month>\d{1,2})\s*月\s*(?<day>\d{1,2})\s*[日號]?|(?<part>上午|早上|中午|下午|傍晚|晚上)?\s*(?<hour>\d{1,2})\s*(?::\s*(?<minute>\d{2})|點\s*(?<past>半|\d{1,2}(?![\d/:月])\s*分?)?)|(?<leave>請假)|(?<move>(?:改期|改|調課|調|換|移)\s*[到至成為]?)/g;
const FILLER = /同學|學生|幫我|麻煩|謝謝|上課|時間|[請把將從要想的課那這堂節\s,、。.!]/g;
const WEEKS = { 上上: -2, 上: -1, 這: 0, 本: 0, 下: 1, 下下: 2 };
const DAYS = { 一: 1, 二: 2, 三: 3, 四: 4, 五: 5, 六: 6, 日: 7, 天: 7 };
const NEAR_DAYS = { 大前天: -3, 前天: -2, 昨天: -1, 昨日: -1, 昨晚: -1, 今天: 0, 明天: 1, 後天: 2 };
const NOT_IN_A_NAME = /[不別沒勿未免取消每都改換調]/;
const FIRST_START = 8 * 60; // the start times the reschedule dialog offers: 08:00 to 22:30
const LAST_START = 22 * 60 + 30;

const DIGITS = { 一: 1, 二: 2, 兩: 2, 三: 3, 四: 4, 五: 5, 六: 6, 七: 7, 八: 8, 九: 9 };
// 週三三點: the first 三 is the day. 早一點, 晚一點 and 點名 are not times.
const SPOKEN_TIME = /(?:週|周|星期|禮拜)\s*[一二三四五六日天]|[早晚快慢有]\s*一\s*點|([一二兩三四五六七八九十]+)\s*點(?!\s*名)(?:\s*([二三四五]?十[一二三四五六七八九]?)\s*分?)?/g;

/** 十二 → 12, 三十 → 30; NaN for anything that is not a number up to 59 said the usual way. */
function spokenNumber(word) {
  const [, tens, ten, ones] = /^([二兩三四五]?)(十?)([一二兩三四五六七八九]?)$/.exec(word) || [];
  if (!ten) return DIGITS[word] ?? NaN;
  return (DIGITS[tens] ?? 1) * 10 + (DIGITS[ones] ?? 0);
}

/** 晚上六點半 → 晚上6點半: a phone keyboard's microphone writes the hour either way. */
const spokenTimes = (text) => text.replace(SPOKEN_TIME, (raw, hour, minutes) => {
  const h = hour ? spokenNumber(hour) : NaN;
  return h <= 23 ? `${h}點${minutes ? `${spokenNumber(minutes)}分` : ''}` : raw;
});

const plain = (value) => spokenTimes(String(value ?? '').normalize('NFKC').toLowerCase());
const hm = (value) => String(value || '').slice(0, 5);
const mondayOf = (ymd) => addDays(ymd, 1 - dayOfWeekFromDate(ymd));
export const spokenDate = (ymd) => `${Number(ymd.slice(5, 7))}/${Number(ymd.slice(8, 10))}（${dayLabel(dayOfWeekFromDate(ymd))}）`;

/** The lessons a sentence can reach: five weeks from this Monday. */
export const sentenceRange = (today) => ({ start: mondayOf(today), end: addDays(mondayOf(today), 34) });

/** Does the sentence name a day, a leave or a move? Then it is about one lesson. */
export function mentionsLesson(text) {
  const kinds = [...plain(text).matchAll(TOKEN)].map(({ groups }) => (groups.leave ? 'leave' : groups.move ? 'move' : groups.hour ? 'time' : 'day'));
  return { leave: kinds.includes('leave'), move: kinds.includes('move'), day: kinds.includes('day') };
}

/** Names found in the sentence, longest first, so 王小明 is never read as 王小. */
function takeNames(sentence, lessons, gap = ' ') {
  const names = new Map();
  for (const lesson of lessons) {
    const key = plain(lesson.studentName).replace(/\s/g, '');
    if (key) names.set(key, lesson.studentName);
  }
  const found = [];
  let rest = sentence;
  for (const key of [...names.keys()].sort((a, b) => b.length - a.length)) {
    const pattern = [...key].map((c) => c.replace(/[.*+?^${}()|[\]\\]/g, '\\$&')).join('\\s*');
    const without = rest.replace(new RegExp(pattern, 'g'), gap);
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
  } else {
    if (h < 12) h += 12;
    // 晚上4點 and 傍晚21:00 say two different times.
    if ((part === '晚上' && h < 17) || (part === '傍晚' && (h < 16 || h > 19))) return { error: 'time' };
  }
  const total = h * 60 + min;
  if (min > 59 || total % 30 || total < FIRST_START || total > LAST_START) return { error: 'time' };
  return { value: `${String(h).padStart(2, '0')}:${String(min).padStart(2, '0')}` };
}

/** A month and day without a year means the nearest one. */
function nearestDate(month, day, near) {
  const year = Number(near.slice(0, 4));
  const away = (ymd) => Math.abs(new Date(`${ymd}T12:00:00`) - new Date(`${near}T12:00:00`));
  return [year - 1, year, year + 1]
    .map((y) => `${y}-${String(month).padStart(2, '0')}-${String(day).padStart(2, '0')}`)
    .filter((ymd) => addDays(ymd, 0) === ymd)
    .sort((a, b) => away(a) - away(b))[0] || null;
}

function readDay({ week, dow, rel, slash, month, day }, { monday, today }) {
  if (dow) return addDays(week ? addDays(mondayOf(today), WEEKS[week] * 7) : monday, DAYS[dow] - 1);
  if (rel) return addDays(today, NEAR_DAYS[rel]);
  const parts = slash ? slash.split('/') : [month, day];
  return parts.length === 2 ? nearestDate(Number(parts[0]), Number(parts[1]), today) : null;
}

/** The first day in the sentence that is over. A bare weekday is left out: which week it means depends on its place. */
function passedDay(sentence, today) {
  return [...sentence.matchAll(TOKEN)]
    .filter(({ groups }) => groups.rel || groups.slash || groups.month || groups.week)
    .map(({ groups }) => readDay(groups, { monday: mondayOf(today), today }))
    .find((ymd) => ymd && ymd < today);
}

const letters = (value) => plain(value).replace(/\s/g, '');

/** How many letters to change, add or drop to turn one name into the other. */
function distance(a, b) {
  let row = Array.from({ length: b.length + 1 }, (_, i) => i);
  for (let i = 1; i <= a.length; i += 1) {
    const next = [i];
    for (let j = 1; j <= b.length; j += 1) next[j] = Math.min(row[j] + 1, next[j - 1] + 1, row[j - 1] + (a[i - 1] === b[j - 1] ? 0 : 1));
    row = next;
  }
  return row[b.length];
}

/** Up to three students whose name shares a letter with what was typed, closest first. */
function closestNames(typed, lessons) {
  return [...new Set(lessons.map((lesson) => lesson.studentName).filter(Boolean))]
    .filter((name) => [...letters(name)].some((letter) => typed.includes(letter)))
    .map((name) => ({ name, away: distance(typed, letters(name)) }))
    .sort((a, b) => a.away - b.away)
    .slice(0, 3)
    .map(({ name }) => name);
}

/** The student's name when the sentence is a name and nothing else, or ''. */
export function onlyName(text, sessions) {
  const { found, rest } = takeNames(plain(text), filterEffectiveSessions(sessions));
  return found.length === 1 && !rest.replace(FILLER, '') ? found[0].name : '';
}

const TEACHER = /老師|教師/;
const SUBJECT = /數學|英文|英語|國文|國語|作文|理化|物理|化學|生物|地科|自然|社會|歷史|地理|公民/;

/**
 * What kind of sentence this is, for the record: closed values and booleans only, so no word of it can leave the screen.
 * `sessions` is null when nobody read the timetable. The day is the first one named. Values: App\Models\AssistantSentence.
 */
export function sentenceShape(text, sessions = null) {
  const { found, rest } = takeNames(plain(text), filterEffectiveSessions(sessions ?? []));
  const tokens = [...rest.matchAll(TOKEN)].map(({ groups }) => groups);
  const has = (key) => tokens.some((token) => token[key]);
  const day = tokens.find((token) => token.dow || token.rel || token.slash || token.month);
  let intent = found.length === 1 && !rest.replace(FILLER, '') ? 'student-only' : 'not_understood';
  if (has('leave')) intent = has('move') ? 'several' : 'leave';
  else if (has('move')) intent = 'reschedule';
  let dateKind = 'none';
  if (day?.dow) dateKind = day.week ? 'week' : 'weekday';
  else if (day) dateKind = day.rel ? 'near' : 'date';
  return {
    intent, has_student: sessions ? found.length > 0 : null, date_kind: dateKind, has_time: has('hour'),
    has_teacher: TEACHER.test(rest), has_subject: SUBJECT.test(rest),
  };
}

export function parseScheduleSentence(text, sessions, today, passedFirst = true) {
  const lessons = filterEffectiveSessions(sessions);
  const refuse = (problem, example = '王小明 下週三 請假') => ({ ok: false, message: `${problem}例如：${example}` });
  const cannot = (problem, example) => ({ ...refuse(problem, example), understood: true });
  const sentence = plain(text).trim();
  if (!sentence) return refuse('請先打一句話。');

  const { found, rest } = takeNames(sentence, lessons);
  const passed = passedFirst && passedDay(rest, today);
  if (passed) {
    const who = found.length === 1 ? found[0].name : '王小明';
    const read = parseScheduleSentence(text, sessions, today, false); // were the other words clear too?
    return (read.ok || read.understood ? cannot : refuse)(`${spokenDate(passed)}已經過了，請寫今天以後的日期。`,
      mentionsLesson(rest).move ? `${who} 下週三 改 週五 18:00` : `${who} 下${dayLabel(dayOfWeekFromDate(passed))} 請假`);
  }
  if (!found.length) {
    const parts = sentence.replace(TOKEN, ' ').split(FILLER).filter(Boolean);
    const typed = letters(parts.join(''));
    if (!typed) return refuse('沒寫是哪位學生。');
    const names = closestNames(typed, lessons);
    if (!names.length) return refuse('本分校這五週的課表找不到這位學生，請寫全名。');
    // One tap may only swap the misspelled name: every other word stays, so 「不」 is never lost.
    const swappable = (name) => parts.length === 1 && !NOT_IN_A_NAME.test(typed) && typed.length <= letters(name).length + 1 && sentence.includes(parts[0]);
    const choices = names.filter(swappable).map((name) => ({ name, sentence: sentence.replace(parts[0], name) }));
    if (!choices.length) return refuse(`本分校找不到「${typed}」，請寫全名。`);
    return { ok: false, message: `本分校找不到「${typed}」，請點正確的學生。`, choices };
  }
  if (found.length > 1) return refuse('一次只能處理一位學生。');
  const { key, name } = found[0];
  const mine = lessons.filter((lesson) => plain(lesson.studentName).replace(/\s/g, '') === key);

  const tokens = [];
  const unread = rest.replace(TOKEN, (raw, ...args) => {
    const groups = args[args.length - 1];
    const type = groups.leave ? 'leave' : groups.move ? 'move' : groups.hour ? 'time' : 'day';
    tokens.push({ type, raw: raw.trim(), ...groups });
    return ' ';
  }).replace(FILLER, '');
  const only = (type, list = tokens) => list.filter((token) => token.type === type);

  const moveAt = tokens.map((token) => token.type).lastIndexOf('move');
  const leaving = only('leave').length > 0;
  const moveExample = `${name} 下週三 改 週五 18:00`;
  const example = leaving ? `${name} 下週三 請假` : moveExample;
  if (!leaving && moveAt < 0) return refuse('沒寫要調課還是請假。', moveExample);
  if (leaving && moveAt >= 0) return refuse('調課和請假一次只能做一件。', example);
  if (only('move').length > 1 || only('leave').length > 1) return refuse('「改」或「請假」只要寫一次。', example);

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

  const range = sentenceRange(today);
  const oldDate = readDay(oldDay, { monday: range.start, today });
  if (!oldDate) return refuse(`「${oldDay.raw}」不是正確的日期。`, `${name} 12/30 請假`);
  const newDate = newDay ? readDay(newDay, { monday: mondayOf(oldDate), today }) : oldDate;
  if (!newDate) return refuse(`「${newDay.raw}」不是正確的日期。`, `${name} 下週三 改 12/30 18:00`);
  // The words are all clear from here on: only the day or the timetable can still say no.
  if (new Set(mine.map((lesson) => String(lesson.studentId))).size > 1) {
    return { ok: false, understood: true, message: `有兩位以上的學生叫${name}。請打「課表」，直接點那堂課。` };
  }
  if (oldDay.dow && !oldDay.week && oldDate < today) {
    const day = dayLabel(dayOfWeekFromDate(oldDate));
    return cannot(`這${day}已經過了，請寫下${day}或日期。`, leaving ? `${name} 下${day} 請假` : `${name} 下${day} 改 週五 18:00`);
  }
  if (oldDate < range.start || oldDate > range.end) return cannot(`${spokenDate(oldDate)}太遠了，只能改這五週內的課。`, example);

  const thatDay = mine.filter((lesson) => lesson.date === oldDate);
  if (!thatDay.length) return cannot(`${name} ${spokenDate(oldDate)}找不到課。請換一天，或打「課表」直接點那堂課。`, example);
  const matches = oldTime ? thatDay.filter((lesson) => hm(lesson.startTime) === oldTime.value) : thatDay;
  const starts = [...new Set(thatDay.map((lesson) => hm(lesson.startTime)))].sort();
  if (!matches.length) return cannot(`${name} ${spokenDate(oldDate)}沒有 ${oldTime.value} 的課，那天是 ${starts.join('、')}。`, example);
  if (matches.length > 1 && (oldTime || starts.length === 1)) {
    return { ok: false, understood: true, message: `${name} ${spokenDate(oldDate)}有兩堂同時間的課。請打「課表」，直接點那堂課。` };
  }
  if (matches.length > 1) {
    return cannot(`${name} ${spokenDate(oldDate)}有 ${matches.length} 堂課（${starts.join('、')}），請加上原本的時間。`,
      `${name} ${Number(oldDate.slice(5, 7))}/${Number(oldDate.slice(8, 10))} ${starts[0]} ${leaving ? '請假' : '改 週五 18:00'}`);
  }
  const [lesson] = matches;
  if (isLeaveStatus(lesson.status)) return { ok: false, understood: true, message: `${name} ${spokenDate(oldDate)}已經請假了。` };
  if (leaving) return { ok: true, intent: 'leave', lesson };

  if (newDate < today) return cannot(`${spokenDate(newDate)}已經過了，請寫今天以後的日期。`, `${name} 下週三 改 下週五 18:00`);
  const newStart = newTime ? newTime.value : hm(lesson.startTime);
  if (newDate === oldDate && newStart === hm(lesson.startTime)) return cannot('新的時間和原本一樣。', example);
  return { ok: true, intent: 'reschedule', lesson, newDate, newStart };
}

export { FILLER, NOT_IN_A_NAME, SUBJECT, TOKEN, closestNames, hm, letters, mondayOf, plain, readDay, readTime, takeNames }; // assistantRequests.js reads the same words
