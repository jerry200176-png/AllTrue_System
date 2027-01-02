import { addDays } from './calendarDateUtils.js';
import { dayOfWeekFromDate } from './calendarFormat.js';
import { statusLabelMap } from './attendanceStatusChoices.js';
import { SUBJECTS, getSubjectLabel } from './constants.js';
import { buildScheduleCandidates } from './scheduleCandidateSlots.js';
import { FILLER, NOT_IN_A_NAME, TOKEN, closestNames, hm, letters, mondayOf, plain, readDay, readTime, sentenceRange, spokenDate, takeNames } from './scheduleSentence.js';
import { attendanceSessionStatusLabel } from './sessionConsistency.js';
import { filterEffectiveSessions } from './sessionOccurrenceFilter.js';
import { isLeaveStatus } from './sessionStatus.js';

/**
 * #6468: 「換老師」, 「找時段」 and 「某某老師 請假」. Rules only, like scheduleSentence.js: no model, no request, nothing is saved.
 * Whatever is missing or fits more than one person or lesson comes back as `choices`, each a whole sentence, never a guess.
 */
export const isTeacherChange = (text) => /老師.{0,3}換(?!到)|[換改].{0,10}老師|代課|代.{0,6}的課|換人|[換改][成給由](?!\s*[上這本下\d週周星禮今明後早中晚傍])/.test(text);
export const isTeacherLeave = (text) => /請假/.test(text) && /老師/.test(text);
export const isSlotSearch = (text) => /空|時段|(能|可以?)排|排得/.test(text);

const WEEK = /(上上|上|這|本|下下|下)\s*個?\s*(?:週|周|星期|禮拜)末?|(?:週|周)末/g;
const WEEKS = { 上上: -2, 上: -1, 下: 1, 下下: 2 };
const PART = /上午|早上|中午|下午|傍晚|晚上/g;
const PARTS = { 上午: ['09:00', '12:00'], 早上: ['09:00', '12:00'], 中午: ['11:00', '14:00'], 下午: ['12:00', '18:00'], 傍晚: ['16:00', '19:00'], 晚上: ['18:00', '21:30'] };
const NOISE = /別的|同學|小朋友|老師|代課|有沒有|空檔|空堂|時段|可以|什麼|時候|哪裡|幾點|一下|一堂|安排|補課|加課|試聽|以後|之後|我們|[或和跟到代換改調成由給找替讓人有空能可得排哪些天還嗎呢吧誰看查幫我你個位在上來教?~]/g;
const ANY_TEACHER = /其他|另外|代課|正班|有空|[哪一個位別新幾]/g;
const UNSAFE = /[每都不沒別勿未免取消]/;

/** Moving a lesson is another request: a changed day or time, not a changed teacher. `<…>` is one day or time as typed. */
const WHEN = new RegExp([TOKEN, WEEK, PART].map(({ source }) => source).join('|'), 'g');
const MOVES = [
  /改期|調課|加課/, /[改換調移]\s*(?:上課)?(?:時間|日期|時段)/, /[改換調移]\s*課?\s*[到至成為]\s*</, />.*[改換調移]\s*</,
  /[改換調移]\s*<[^>]*>(?![\s<]*(?:[^>]*>)?\s*的).*[改換調移]/, /[改換調移].*[改換調移]\s*<(?!.*>\s*的)/, // 「換下週三的老師」 only names the lesson
];
const MOVE_TO = /[改換調移]\s*(?:課|(?:上課)?(?:時間|日期|時段))?\s*[到至成為]?\s*((?:<[^>]*>[\s的]*)+)/;

const subjectOf = (lesson) => getSubjectLabel(lesson.subjectName || lesson.subject);
const minutesOf = (time) => Number(time.slice(0, 2)) * 60 + Number(time.slice(3, 5));
const clock = (minutes) => `${String(Math.floor(minutes / 60)).padStart(2, '0')}:${String(minutes % 60).padStart(2, '0')}`;
const lengthOf = ({ startTime, endTime }) => minutesOf(hm(endTime)) - minutesOf(hm(startTime));
const unique = (list) => [...new Set(list)];
const said = (r) => r.when.map(({ raw }) => raw);
/** 「王」 is a surname, 「小明」 any part of the name. */
const called = (word, name) => (word.length === 1 ? letters(name).startsWith(word) : letters(name).includes(word));
const no = (message, choices = [], understood = false) => ({ ok: false, message, choices, understood });

/** What the words name. `unread` is what no rule knows. */
function read(text, { sessions, teachers, today }) {
  const known = filterEffectiveSessions(sessions);
  const all = known.filter((lesson) => !isLeaveStatus(lesson.status));
  const students = takeNames(plain(text).trim(), known);
  let { rest } = students;
  const subject = unique([...SUBJECTS.map(({ label }) => label), ...all.map(subjectOf)]).filter(Boolean)
    .sort((a, b) => b.length - a.length).find((label) => rest.includes(plain(label))) || '';
  const staff = teachers.map(({ name }) => ({ studentName: name }));
  const named = takeNames(subject ? rest.replace(plain(subject), ' ') : rest, staff);
  rest = named.rest;
  const when = [];
  const timeGaps = [];
  let previousTimeEnd;
  const take = (pattern, type) => {
    rest = rest.replace(pattern, (raw, ...args) => {
      const groups = type ? { week: args[0] } : args[args.length - 1];
      if (groups.move) return raw;
      if (groups.hour) {
        // TOKEN has named groups. The third argument from the end is the offset before replacement.
        const start = args[args.length - 3];
        if (previousTimeEnd !== undefined) timeGaps.push(rest.slice(previousTimeEnd, start));
        previousTimeEnd = start + raw.length;
      }
      when.push({ ...groups, raw: raw.trim(), type: type || (groups.leave ? 'leave' : groups.hour ? 'time' : 'day') });
      return ' ';
    });
  };
  take(TOKEN);
  take(WEEK, 'week');
  take(PART, 'part');
  let names = students.found.map(({ name }) => name);
  const nick = names.length ? null : /([^\s幫請把將給從要想找替讓的有查看換]{1,3})\s*(?:同學|小朋友)/.exec(rest);
  if (nick) names = unique(known.map(({ studentName }) => studentName)).filter((name) => name && called(nick[1], name));
  if (nick && names.length) rest = rest.replace(nick[1], ' ');
  const typed = named.found.length ? null : /([^\s幫換改由給找請成的把將讓替查看]{1,4})老師/.exec(rest);
  const wanted = (typed?.[1] || '').replace(ANY_TEACHER, '');
  if (typed && !UNSAFE.test(wanted)) rest = rest.replace(typed[1], ' ');
  const matches = named.found.length ? teachers.filter(({ name }) => named.found.some(({ key }) => key === letters(name)))
    : wanted ? teachers.filter(({ name }) => called(wanted, name)) : [];
  // `name` and `teacher` are set only when one fits. `typed` is what the next sentence repeats: the one that fits, else the words as they were typed.
  const name = names.length === 1 ? names[0] : '';
  const teacher = matches.length === 1 ? matches[0] : null;
  const words = {
    name: name || (nick && names.length ? `${nick[1]}同學` : names.join(' ')),
    teacher: teacher?.name || (named.found.length ? named.found.map((one) => one.name).join(' ') : wanted.replace(UNSAFE, '') === wanted ? wanted : ''),
  };
  const marked = takeNames(takeNames(plain(text), known, '人').rest, staff, '人').rest
    .replace(WHEN, (raw, ...args) => (args[args.length - 1].move || args[args.length - 1].leave ? raw : `<${raw.trim()}>`));
  return { known, marked, timeGaps, later: /以後|之後/.test(text), all, today, names, subject, when, matches, wanted, name, teacher, typed: words, rest, unread: letters(rest.replace(NOISE, ' ').replace(FILLER, '')) };
}

/** What sentenceShape cannot see of these two requests: 「王同學」, 「下週」, 「晚上」. Closed values and booleans only, like there. */
export function requestShape(text, ctx) {
  const { names, subject, when, matches } = read(text, ctx);
  const day = when.find(({ type }) => type === 'day' || type === 'week');
  let dateKind = 'none';
  if (day?.type === 'week' || (day?.dow && day.week)) dateKind = 'week';
  else if (day) dateKind = day.dow ? 'weekday' : (day.rel ? 'near' : 'date');
  return {
    has_student: names.length > 0, date_kind: dateKind, has_time: when.some(({ type }) => type === 'time' || type === 'part'),
    has_teacher: matches.length > 0 || /老師/.test(text), has_subject: Boolean(subject),
  };
}

/** The same request as one clean sentence, with one part settled. Every button's sentence is made here; a part that is still open stays as typed, so it is asked next. */
function sentenceFor(r, ending, { name = r.typed.name, when = said(r).join(' '), subject = r.subject, teacher = r.typed.teacher } = {}) {
  const who = teacher && `${teacher}${teacher.endsWith('老師') ? '' : '老師'}`;
  return [name, when, r.later && when && ending === '找時段' ? '以後' : '', subject, ...(ending === '換老師' ? [who ? `換成${who}` : ending] : [who, ending])].filter(Boolean).join(' ');
}

/** The other half of a sentence that also moves the lesson is never dropped: each half becomes its own button. */
function askOneThing(r, ending, message) {
  if (r.unread.replace(/[移也日期]/g, '')) return no(message); // 「不」, a name nobody knows: no button may leave it out
  const inside = (part) => [...part.matchAll(/<([^>]*)>/g)].map(([, raw]) => raw).join(' ');
  const [run = '', to = ''] = MOVE_TO.exec(r.marked) || [];
  const [before, after] = [inside(run ? r.marked.replace(run, ' ') : r.marked), inside(to)];
  return no(message, [
    { name: ending === '換老師' ? '只換老師' : '加一堂新的', sentence: sentenceFor(r, ending, { when: ending === '找時段' && after ? after : before }) },
    ...(r.name && !r.subject && before && after ? [{ name: '只改時間', sentence: `${r.name} ${before} 改 ${after}` }] : []),
  ]);
}

/** Asks about a person who is not settled: several, misspelt, or a word nobody knows. */
function askWho(r, ending) {
  const pick = (names, part = 'name') => names.slice(0, 6).map((name) => ({ name, sentence: sentenceFor(r, ending, { [part]: name }) }));
  if (r.when.some(({ type }) => type === 'leave')) return no('請假要自己一句，一次只能做一件事。');
  if (r.unread) {
    const close = r.names.length || UNSAFE.test(r.unread) || NOT_IN_A_NAME.test(r.unread) ? []
      : closestNames(r.unread, r.all).filter((name) => r.unread.length <= letters(name).length + 1);
    return close.length ? no(`本分校找不到「${r.unread}」，請點正確的學生。`, pick(close)) : no(`看不懂「${r.unread}」，請拿掉或換個寫法。學生要寫全名。`);
  }
  if (r.names.length > 1) return no('一次一位學生，是哪一位？', pick(r.names), true);
  if (r.name && new Set(r.all.filter(({ studentName }) => studentName === r.name).map(({ studentId }) => studentId)).size > 1) {
    return no(`有兩位以上的學生叫${r.name}。請打「課表」，直接點那堂課。`, [], true);
  }
  const anyone = [{ name: '看誰有空', sentence: sentenceFor(r, ending, { teacher: '' }) }];
  const teacherNames = unique(r.matches.map(({ name }) => name));
  if (teacherNames.length > 1) return no('是哪一位老師？', pick(teacherNames, 'teacher'), true);
  if (r.matches.length > 1) return no(`有兩位以上的老師叫${teacherNames[0]}，要在課表上選。`, anyone, true);
  if (r.wanted && !r.matches.length) return no(`本分校找不到「${r.wanted}老師」。`, anyone, true);
  return null;
}

/** Days and hours. `dates` is null when no day was said. */
function readWhen(r, ending) {
  const swap = (raw, words) => words.map((word) => ({ name: word, sentence: sentenceFor(r, ending, { when: said(r).map((x) => (x === raw ? word : x)).join(' ') }) }));
  const { start, end } = sentenceRange(r.today);
  let dates = null;
  let monday = start;
  for (const token of r.when.filter(({ type }) => type === 'day' || type === 'week')) {
    const day = token.type === 'day' && readDay(token, { monday, today: r.today });
    if (token.type === 'day' && !day) return no(`「${token.raw}」不是正確的日期。`, swap(token.raw, ['今天', '明天', '下週']));
    monday = day ? mondayOf(day) : addDays(start, (WEEKS[token.week] || 0) * 7); // 下週三或週四: both next week
    const days = day ? [day] : (token.raw.endsWith('末') ? [5, 6] : [0, 1, 2, 3, 4, 5, 6]).map((n) => addDays(monday, n));
    const open = days.filter((ymd) => ymd >= r.today);
    if (!open.length) return no(`${day ? spokenDate(day) : token.raw}已經過了，要換成哪一天？`, swap(token.raw, token.dow ? [`下週${token.dow}`] : ['今天', '明天', '下週']), true);
    if (open[0] > end) return no(`${spokenDate(open[0])}太遠了，只能看這五週內。`, swap(token.raw, ['下週', '下下週']), true);
    dates = unique([...(dates || []), ...open]);
  }
  // A date between two times binds them to separate days. Never apply both times to every day.
  if (r.timeGaps.some((gap) => gap.search(WHEN) !== -1)) return no('請一次說一組日期和時間，例如「下週三 16:00」。', [], true);
  const times = r.when.filter(({ type }) => type === 'time').map((token) => ({ raw: token.raw, ...readTime(token) }));
  for (const { raw, error } of times) {
    if (error === 'half') return no(`「${raw}」是上午還是下午？`, swap(raw, [`上午${raw}`, `下午${raw}`]));
    if (error) return no(`「${raw}」不能排課，只能選 08:00 到 22:30 的整點或半點。`);
  }
  const parts = unique(r.when.filter(({ type }) => type === 'part').map(({ raw }) => raw));
  const only = (kind, raws) => raws.map((raw) => ({ name: raw, sentence: sentenceFor(r, ending, { when: unique(r.when.filter((x) => x.type !== kind || x.raw === raw).map((x) => x.raw)).join(' ') }) }));
  // 「週三或週四 16:00 到 18:00」 has a shared range. Only an 或 between times asks for a choice.
  if (times.length > 2 || r.timeGaps.some((gap) => gap.includes('或'))) return no('一次只能找一個時間，是哪一個？', only('time', unique(times.map(({ raw }) => raw))), true);
  if (!times.length && parts.length > 1) return no('是哪個時段？', only('part', parts), true);
  const part = PARTS[parts[0]] || [];
  return { dates, from: times[0]?.value || part[0], to: times.length ? times[1]?.value : part[1] };
}

/** `ctx` is { sessions, teachers: [{ id, name }], today, courseId: the contract that was tapped, if any }. Success names one lesson, and the new teacher if one was said. */
export function parseTeacherChange(text, ctx) {
  const ending = '換老師';
  const r = read(text, ctx);
  const moves = MOVES.some((pattern) => pattern.test(r.marked));
  if (/[每都]|以後|之後|固定|長期/.test(text)) {
    const unread = r.unread.replace(/[每都次]|固定|長期|週|周|星期|禮拜/g, '');
    if (unread) return no(`看不懂「${unread}」，請拿掉或換個寫法。`); // 「以後不要換」: no button may leave the 「不」 out
    const ids = unique(r.all.filter(({ studentName }) => studentName === r.name).map(({ studentId }) => studentId));
    return no('這裡一次只換一堂課的老師。以後都要換，請到課程管理改。', [
      { name: '打開課程管理', open: { target: 'course-mgmt', studentId: ids.length === 1 ? ids[0] : undefined, studentName: r.name } },
      ...(r.name && !moves ? [{ name: '只換一堂', sentence: sentenceFor(r, ending, { when: '' }) }] : []),
    ], true);
  }
  if (moves && !r.when.some(({ type }) => type === 'leave')) return askOneThing(r, ending, '換老師要自己一句，一次只能做一件事。');
  const ask = askWho(r, ending) || readWhen(r, ending);
  if (ask.ok === false) return ask;
  const pool = r.all.filter((lesson) => lesson.id && lesson.date >= r.today && (!r.name || lesson.studentName === r.name) && (!r.subject || subjectOf(lesson) === r.subject))
    .sort((a, b) => `${a.date}${a.startTime}`.localeCompare(`${b.date}${b.startTime}`));
  const hits = pool.filter(({ date, startTime }) => (!ask.dates || ask.dates.includes(date))
    && (!ask.from || (ask.to ? hm(startTime) >= ask.from && hm(startTime) < ask.to : hm(startTime) === ask.from)));
  const pick = (lessons) => lessons.slice(0, 6).map((lesson) => ({
    name: `${lesson.studentName} ${spokenDate(lesson.date)}${hm(lesson.startTime)} ${subjectOf(lesson)}`.trim(),
    sentence: sentenceFor(r, ending, { name: lesson.studentName, when: `${spokenDate(lesson.date).split('（')[0]} ${hm(lesson.startTime)}` }),
  }));
  const heard = [r.name, ...said(r), r.subject].filter(Boolean).join(' ');
  if (!hits.length) return no(pool.length ? `${heard}找不到課，要換的是下面哪一堂？` : `${heard}這五週沒有可以換老師的課。`, pick(pool), true);
  // Two days, or a second time that is not when the lesson ends: one of them may be meant for something else.
  const spare = r.when.filter(({ type }) => type === 'day').length > 1 || (r.when.filter(({ type }) => type === 'time').length > 1 && hits.some(({ endTime }) => hm(endTime) !== ask.to));
  if (hits.length > 1 || !heard || spare) {
    const same = hits.length > 1 && new Set(pick(hits).map(({ sentence }) => sentence)).size === 1;
    return same ? no(`${heard}有兩堂同時間的課。請打「課表」，直接點那堂課。`, [], true) : no(`${heard || '沒寫是哪位學生，'}要換哪一堂？`, pick(hits), true);
  }
  const [lesson] = hits;
  const { teacher } = r;
  if (teacher && Number(teacher.id) === Number(lesson.teacherId)) {
    return no(`${lesson.studentName} ${spokenDate(lesson.date)}本來就是${teacher.name}上課。`, [{ name: '換別的老師', sentence: sentenceFor(r, ending, { teacher: '' }) }], true);
  }
  return { ok: true, intent: 'substitute', lesson, newTeacherId: teacher?.id ?? null };
}

const LEAVE_WORDS = /老師|幫|臨時|身體|不舒服|生病|感冒|發燒|有事|整天|全天/g;
const DAY_RANGE = />\s*[到至~-]\s*</;
const RANGE_WORD = /[到至~-]/;
/** 「下週一到三」 is 「下週一到週三」. 「到三點」, 「到三號」 and 「到三天」 are left as typed. */
const fullRange = (text) => plain(text).replace(/((?:週|周|星期|禮拜)\s*[一二三四五六日天]\s*[到至~-]\s*)([一二三四五六日天])(?![一二三四五六七八九十日天點號月年個\d])/g, '$1週$2');

/** The days as one 「…到…」, then any time that was typed: picking a name must not widen 「下午」 to whole days. */
const spanWithTimes = (span, when) => [span, ...when.filter(({ type }) => type === 'time' || type === 'part').map(({ raw }) => raw)].join(' ');

/** When one end of 「…到…」 cannot be used, every button still has to keep the 「到」. 「下週」 is a week, not an end. */
function keepRange(ask, days) {
  const [from, to] = days.map(({ raw }) => raw);
  const joined = (sentence) => (sentence.includes(` ${to} `) ? sentence.replace(` ${to} `, `到${to} `) : sentence.replace(`${from} `, `${from}到`));
  return { ...ask, choices: ask.choices.filter(({ name }) => !/週$/.test(name)).map((one) => ({ ...one, sentence: joined(one.sentence) })) };
}

/**
 * A teacher is away for a day, a week or 「下週一到下週三」. null means the sentence is about a student: the lesson rules read it.
 * The leave window lists the lessons of the teacher's own contracts. Lessons they cover for someone else, or that are not on
 * the books yet, are not in it, so the answer says how many there are.
 */
export function parseTeacherLeave(text, ctx) {
  const ending = '請假';
  const words = read(fullRange(text), ctx);
  if (words.names.length || /學生|同學|小朋友|家長/.test(text) || (!/老師/.test(text) && !words.matches.length)) return null;
  const r = { ...words, when: words.when.filter(({ type }) => type !== 'leave') };
  const days = r.when.filter(({ type }) => type === 'day' || type === 'week');
  const range = days.length === 2 && days.every(({ type }) => type === 'day') && DAY_RANGE.test(r.marked);
  const span = range ? days.map(({ raw }) => raw).join('到') : undefined; // every button keeps the 「到」
  // Stricter than the other two: a question (「請假嗎」) or a second request must not open the window.
  const unread = letters((range ? r.rest.replace(RANGE_WORD, ' ') : r.rest).replace(LEAVE_WORDS, ' ').replace(FILLER, ''));
  if (unread) return no(`看不懂「${unread}」，請拿掉或換個寫法。代課老師在視窗裡選。`);
  const spoken = (name) => (name.endsWith('老師') ? name : `${name}老師`);
  const pick = (names) => names.slice(0, 6).map((name) => ({ name, sentence: sentenceFor(r, ending, { teacher: name, when: span && spanWithTimes(span, r.when) }) }));
  const names = unique(r.matches.map(({ name }) => name));
  if (names.length > 1) return no('一次一位老師，是哪一位要請假？', pick(names), true);
  if (r.matches.length > 1) return no(`有兩位以上的老師叫${names[0]}。請打「課表」，按「老師請假」自己選。`, [], true);
  if (r.wanted && !names.length) {
    return no(`本分校找不到「${r.wanted}老師」，請寫全名。`, pick(closestNames(r.wanted, ctx.teachers.map(({ name }) => ({ studentName: name })))), true);
  }
  if (r.subject || days.length < r.when.length) {
    return no('老師請假是整天一起處理。只請其中幾堂，請打「課表」，點那堂課換老師。', [
      ...(r.teacher && (range || days.length === 1) ? [{ name: '整天都請假', sentence: sentenceFor(r, ending, { when: span || days[0].raw, subject: '' }) }] : []),
      { name: '課表', sentence: '課表' },
    ], true);
  }
  const ask = readWhen(r, ending);
  if (ask.ok === false && range) return keepRange(ask, days);
  if (ask.ok === false) return ask;
  const { dates } = ask;
  const [start, end] = dates ? [dates[0], dates[dates.length - 1]] : [];
  const teaching = r.all.filter(({ date }) => date >= r.today && (!dates || (date >= start && date <= end)))
    .sort((a, b) => `${a.date}${a.startTime}`.localeCompare(`${b.date}${b.startTime}`));
  if (!r.teacher) {
    const nameOf = (id) => ctx.teachers.find((one) => Number(one.id) === id)?.name;
    return no('是哪一位老師請假？請寫姓名。', pick(unique(teaching.map(({ teacherId }) => nameOf(Number(teacherId))).filter(Boolean))), true);
  }
  const id = Number(r.teacher.id);
  const who = spoken(r.teacher.name);
  const mine = teaching.filter(({ teacherId }) => Number(teacherId) === id);
  const onDay = (date) => ({ name: spokenDate(date), sentence: sentenceFor(r, ending, { when: spokenDate(date).split('（')[0] }) });
  if (!dates) {
    return mine.length ? no(`${who}哪一天請假？`, unique(mine.map(({ date }) => date)).slice(0, 6).map(onDay), true)
      : no(`本分校查到${who}這五週沒有要上的課。其他分校請切換分校再查。`, [], true);
  }
  if (days.length > 1 && !(range && start < end)) return no('一次請一天，或連續幾天。是哪一天？', dates.slice(0, 6).map(onDay), true);
  const spoke = start === end ? spokenDate(start) : `${spokenDate(start)}到${spokenDate(end)}`;
  if (!mine.length) return no(`本分校查到${who} ${spoke}沒有要上的課。其他分校請切換分校再查。`, [], true);
  const listed = mine.filter((lesson) => lesson.id && Number(lesson.contractTeacherId || lesson.teacherId) === id).length;
  const left = mine.length - listed;
  if (!listed) return no(`${who} ${spoke}的 ${left} 堂課要一堂一堂換。請打「課表」，點那堂課換老師。`, [], true);
  const answer = `帶你去處理${who} ${spoke}的 ${listed} 堂課（本分校），選好代課老師、按確認才會存。${left ? `另外 ${left} 堂不在那個視窗，要在課表上換老師。` : ''}視窗按老師自己的合約列課，含你管理的其他分校，堂數可能不同。`;
  return { ok: true, intent: 'teacher-leave', teacherId: id, start, end, answer };
}

const LEAVE_REASONS = /幫|臨時|身體|不舒服|生病|感冒|發燒|有事|整[個天週周]|全天|都/g;

/**
 * One student is away for several days in a row: 「下週一到三 請假」 or 「下週 請假」. null means it is not that: the one-lesson rules read it.
 * Success is one `lesson`, or `lessons` in order: each opens its own leave window, so nothing is ever saved for all of them at once.
 */
export function parseLeaveRun(text, ctx) {
  const ending = '請假';
  const words = read(fullRange(text), ctx);
  const days = words.when.filter(({ type }) => type === 'day' || type === 'week');
  const range = days.length === 2 && days.every(({ type }) => type === 'day') && DAY_RANGE.test(words.marked);
  if (words.matches.length || words.when.filter(({ type }) => type === 'leave').length !== 1 || !(range || (days.length === 1 && days[0].type === 'week'))) return null;
  const span = days.map(({ raw }) => raw).join('到');
  // As strict as a teacher's leave: 「不」, 「嗎」 or a second request must not list anything.
  const unread = letters((range ? words.rest.replace(RANGE_WORD, ' ') : words.rest).replace(LEAVE_REASONS, ' ').replace(FILLER, ''));
  const r = { ...words, unread, when: words.when.filter(({ type }) => type !== 'leave') };
  const who = askWho({ ...r, when: [{ raw: spanWithTimes(span, r.when), type: 'day' }] }, ending);
  if (who) return who;
  if (!r.name) return no('沒寫是哪位學生，請寫全名。');
  if (days.length < r.when.length) {
    return no('連續幾天請假是整天一起看。只請其中一堂，請寫那一天和時間。', [{ name: '這幾天都請假', sentence: sentenceFor(r, ending, { when: span }) }], true);
  }
  const ask = readWhen(r, ending);
  if (ask.ok === false) return range ? keepRange(ask, days) : ask;
  const [start, end] = [ask.dates[0], ask.dates[ask.dates.length - 1]];
  if (start > end) return no(`${spokenDate(start)}比${spokenDate(end)}晚，請先寫開始那一天。`, [], true);
  const spoke = start === end ? spokenDate(start) : `${spokenDate(start)}到${spokenDate(end)}`;
  const those = r.known.filter(({ studentName, date }) => studentName === r.name && date >= start && date <= end).filter((lesson) => !r.subject || subjectOf(lesson) === r.subject);
  const lessons = those.filter(({ status }) => !isLeaveStatus(status)).sort((a, b) => `${a.date}${a.startTime}`.localeCompare(`${b.date}${b.startTime}`));
  if (!lessons.length) return no(those.length ? `${r.name} ${spoke}的課都已經請假了。` : `${r.name} ${spoke}找不到${r.subject}課。`, [], true);
  if (lessons.length === 1) return { ok: true, intent: 'leave', lesson: lessons[0] };
  return { ok: true, intent: 'leave', lessons: lessons.map((lesson) => ({ lesson, name: `${spokenDate(lesson.date)}${hm(lesson.startTime)} ${subjectOf(lesson)}`.trim() })), who: `${r.name} ${spoke}` };
}

// What a mark is called, each with the word its buttons repeat. In this order: 「沒到了」 and 「遲到了」 both hold 「到了」.
const MARKS = [
  { ending: '沒到', pattern: /沒有?[到來](?:上課|班)?了?/g },
  { status: 'late', ending: '遲到', pattern: /有?遲到了?/g },
  { status: 'absent', ending: '缺席', pattern: /有?缺[席課]了?/g },
  { status: 'present', ending: '到了', pattern: /(?:已經?)?(?:有?(?:到班|出席)了?|來上課了|[到來]了|有[到來])/g },
];
export const isAttendance = (text) => MARKS.some(({ pattern }) => text.search(pattern) >= 0);
const MARK_FILLER = /同學|學生|小朋友|點名|麻煩|謝謝|[幫請的課那這堂節啦喔囉\s,、。.!]/g; // not 要 or 將: 「要到了」 is not here yet
const NOT_SAID = /[嗎呢吧?快要將想會還]/; // a question, or not yet: no button may leave it out

/**
 * 「王小明 今天 到了」: one student's lesson of today, and the status to choose on the 點名 page. No day means today.
 * 「沒到」 opens nothing: absent and leave are counted differently, so the director picks.
 */
export function parseAttendance(text, ctx) {
  const words = read(text, ctx);
  let { rest } = words;
  const marks = MARKS.filter(({ pattern }) => {
    const before = rest;
    rest = rest.replace(pattern, ' ');
    return rest !== before;
  });
  const r = { ...words, unread: letters(rest.replace(MARK_FILLER, ' ')) };
  if (/老師/.test(text)) return no('這裡只點學生的名，請拿掉老師。');
  if (marks.length !== 1) return no('一次只能點一種：到了、遲到或缺席。');
  const [{ status, ending }] = marks;
  if (NOT_SAID.test(r.unread)) return no(`看不懂「${r.unread}」，請拿掉或換個寫法。`);
  const ask = askWho(r, ending);
  if (ask) return ask;
  const rollCall = { name: '點名', sentence: '點名' };
  if (!r.name) return no('沒寫是哪位學生，請寫全名。', [rollCall]);

  const days = r.when.filter(({ type }) => type === 'day' || type === 'week');
  if (days.length > 1 || days[0]?.type === 'week') return no('這裡一次只點今天的一堂課。', [rollCall], true);
  const day = days.length ? readDay(days[0], { monday: mondayOf(r.today), today: r.today }) : r.today;
  if (!day) return no(`「${days[0].raw}」不是正確的日期。`);
  if (day < r.today) return no(`${spokenDate(day)}已經過了，這裡只點今天的課。之前的課在點名頁的「待補點名」。`, [rollCall], true);
  if (day > r.today) return no(`${spokenDate(day)}還沒到，當天再點名。`, [rollCall], true);

  const at = (when, mark = ending) => sentenceFor(r, mark, { when: ['今天', when].filter(Boolean).join(' ') });
  const times = r.when.filter(({ type }) => type === 'time').map((token) => ({ raw: token.raw, ...readTime(token) }));
  const parts = unique(r.when.filter(({ type }) => type === 'part').map(({ raw }) => raw));
  if (times.length + parts.length > 1) return no('請只寫這堂課幾點開始。');
  const [time] = times;
  if (time?.error === 'half') return no(`「${time.raw}」是上午還是下午？`, ['上午', '下午'].map((half) => ({ name: `${half}${time.raw}`, sentence: at(`${half}${time.raw}`) })));
  if (time?.error) return no(`「${time.raw}」不是上課時間，請寫這堂課幾點開始。`);

  const pick = (lessons) => lessons.map((lesson) => ({ name: `${hm(lesson.startTime)} ${subjectOf(lesson)}`.trim(), sentence: at(hm(lesson.startTime)) }));
  const mine = r.known.filter((lesson) => lesson.studentName === r.name && lesson.date === r.today && (!r.subject || subjectOf(lesson) === r.subject))
    .sort((a, b) => hm(a.startTime).localeCompare(hm(b.startTime)));
  if (!mine.length) return no(`${r.name}今天沒有${r.subject}課。`, [rollCall], true);
  const [from, to] = PARTS[parts[0]] || [];
  const hits = mine.filter(({ startTime }) => (time ? hm(startTime) === time.value : !from || (hm(startTime) >= from && hm(startTime) < to)));
  if (!hits.length) return no(`${r.name}今天沒有那個時間的課，是下面哪一堂？`, pick(mine), true);
  const open = hits.filter((lesson) => lesson.id && lesson.status === 'scheduled');
  if (!open.length) {
    const [{ id, status: now, startTime }] = hits;
    const why = !id || now === 'completed' ? '要在點名頁處理' : `已經是「${attendanceSessionStatusLabel(now)}」。要改，請到點名頁`;
    return no(`${r.name}今天 ${hm(startTime)} 的課${why}。`, [rollCall], true);
  }
  if (open.length > 1) {
    return new Set(open.map(({ startTime }) => hm(startTime))).size < open.length ? no(`${r.name}今天有兩堂同時間的課，請到點名頁選。`, [rollCall], true)
      : no(`${r.name}今天有 ${open.length} 堂課，是哪一堂？`, pick(open), true);
  }
  const [lesson] = open;
  if (!status) return no(`${r.name}沒到，要點哪一種？`, ['缺席', '請假'].map((mark) => ({ name: mark, sentence: at(hm(lesson.startTime), mark) })), true);
  return { ok: true, intent: 'mark-attendance', lesson, status, answer: `帶你去點名：${r.name}今天 ${hm(lesson.startTime)}，已選「${statusLabelMap[status]}」，再按一次才會存。` };
}

/** Success is what to look for: `days` of { date, from, to }, how long, whose lessons to keep clear of, and which teachers. */
export function parseSlotSearch(text, ctx, now = '00:00') {
  const ending = '找時段';
  const r = read(text, ctx);
  if (/[改換調移]/.test(r.marked)) return askOneThing(r, ending, '找時段是多加一堂新的課。要改原本那堂，請寫改到哪一天、幾點。');
  const ask = askWho(r, ending) || readWhen(r, ending);
  if (ask.ok === false) return ask;
  const at = (when) => ({ name: when, sentence: sentenceFor(r, ending, { when: [when, ...r.when.filter(({ type }) => type === 'time' || type === 'part').map(({ raw }) => raw)].join(' ') }) });
  if (!ask.dates) return no(`要找${r.name}哪一天的時段？`, ['今天', '明天', '這週', '下週'].map(at), true);
  const lessons = r.name ? r.all.filter(({ studentName }) => studentName === r.name) : [];
  const rank = (lesson) => `${isLeaveStatus(lesson.status) ? 2 : Number(lesson.date < r.today)}${lesson.date}${lesson.startTime}`;
  const usable = r.known.filter((lesson) => r.name && lesson.studentName === r.name && (!r.subject || subjectOf(lesson) === r.subject) && (!ctx.courseId || lesson.studentClassId === ctx.courseId))
    .sort((a, b) => rank(a).localeCompare(rank(b)));
  // One lesson per contract, the next one if there is one: the added lesson is counted on that contract, so two contracts are never told apart by guessing.
  const contracts = [...new Map([...usable].reverse().map((lesson) => [lesson.studentClassId, lesson])).values()].reverse();
  if (contracts.length > 1) {
    return no(`${r.name}要加在哪一門課？`, contracts.map((one) => ({ name: `${subjectOf(one)} ${spokenDate(one.date)}${hm(one.startTime)} ${one.teacherName || ''}`.trim(),
      sentence: sentenceFor(r, ending, { subject: subjectOf(one) }), courseId: one.studentClassId })), true);
  }
  const lesson = contracts[0] || null;
  // The server books an added lesson for the contract's own teacher and checks only that one, whoever else is sent.
  const ownId = Number(lesson?.contractTeacherId || lesson?.teacherId);
  const teachers = lesson ? ctx.teachers.filter(({ id }) => Number(id) === ownId) : r.matches;
  if (r.name && (!lesson || isLeaveStatus(lesson.status) || !teachers.length)) {
    return no(!lesson ? `${r.name}這五週沒有${r.subject}課，不能從這裡加課。` : `${r.name}這門課不能從這裡加課，請到課程管理。`, [
      ...(!lesson && r.subject && lessons.length ? [{ name: '看其他的課', sentence: sentenceFor(r, ending, { subject: '' }) }] : []),
      { name: '打開課程管理', open: { target: 'course-mgmt', studentId: r.known.find(({ studentName }) => studentName === r.name).studentId, studentName: r.name } },
    ], true);
  }
  if (lesson && r.teacher && Number(r.teacher.id) !== ownId) {
    return no(`加課由這門課的${teachers[0].name}上。要換人，加好後再換老師。`, [{ name: `看${teachers[0].name}的時段`, sentence: sentenceFor(r, ending, { teacher: '' }), courseId: lesson.studentClassId }], true);
  }
  const usual = lesson?.endTime ? lengthOf(lesson) : 0;
  const minutes = usual >= 30 ? usual : 120; // the length the window opens with, also when a shorter time was typed
  const days = ask.dates.map((date) => {
    const from = ask.from || (dayOfWeekFromDate(date) > 5 ? '09:00' : '16:00'); // a weekday starts after school, like the slot finder on the course form
    const soonest = date === r.today ? clock(Math.ceil((minutesOf(now) + 1) / 30) * 30) : from;
    const until = ask.to && minutesOf(ask.to) - minutesOf(from) >= minutes ? ask.to : clock(minutesOf(from) + minutes);
    return { date, from: soonest > from ? soonest : from, to: ask.to ? until : (ask.from && !r.later ? clock(minutesOf(from) + minutes) : '21:30') };
  });
  const subject = SUBJECTS.find(({ label }) => label === r.subject)?.value || r.subject; // as the course form names it
  return { ok: true, name: r.name, subject, days, minutes, lessons, lesson, teachers, others: ['這週', '下週', '下下週'].filter((week) => !said(r).includes(week)).map((week) => Object.assign(at(week), { courseId: ctx.courseId })) };
}

/** A few free slots, spread over the days: one per teacher, or several times when only one teacher can take it. `busy` is { [date]: { [teacherId]: busySlots } }. */
export function suggestSlots({ days, minutes, lessons }, teachers, busy, branchId) {
  return days.flatMap(({ date, from, to }, day) => teachers.flatMap((_, i) => {
    const teacher = teachers[(i + day) % teachers.length]; // another teacher first each day, when several are free
    if (!busy[date][teacher.id]) return []; // not read is not free
    const mine = lessons.filter((own) => own.date === date).map((own) => ({ start_time: hm(own.startTime), end_time: hm(own.endTime), campus_id: branchId, class_type: 'one_on_one', remaining_capacity: 0 }));
    return buildScheduleCandidates({ date, windowStart: from, windowEnd: to, durationMinutes: minutes, busySlots: [...busy[date][teacher.id], ...mine], branchId })
      .filter(({ status }) => status === 'available')
      .reduce((kept, slot) => (!kept.length || (teachers.length === 1 && slot.start_time >= kept[kept.length - 1].end_time) ? [...kept, slot] : kept), [])
      .map((slot) => ({ date, start: slot.start_time, end: slot.end_time, teacher }));
  }).sort((a, b) => a.start.localeCompare(b.start)).map((slot, turn) => ({ ...slot, turn })))
    .sort((a, b) => a.turn - b.turn || a.date.localeCompare(b.date)).slice(0, 5);
}
