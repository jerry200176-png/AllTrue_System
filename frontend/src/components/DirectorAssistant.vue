<!-- #6468: 主任助理. One sentence in, one answer out, by rules; what they cannot read may come back from a model as one button. It opens screens and changes no lesson; only the kind of sentence and how it ended is kept, never the words. -->
<template>
  <Card v-if="enabled" class="tpl-card tw:gap-3 tw:rounded-3xl tw:p-5 tw:shadow-tpl-card" data-testid="director-assistant">
    <h2 class="tw:flex tw:items-center tw:gap-3 tw:text-tpl-body tw:font-bold">
      <span class="tpl-tile tpl-g-orange tw:rounded-[0.6875rem] tw:shadow-tpl-tile"><MessageCircle :size="22" :stroke-width="1.5" aria-hidden="true" /></span>
      主任助理
    </h2>
    <form class="tw:flex tw:min-w-0 tw:gap-2" :class="{ 'tw:flex-wrap tw:sm:flex-nowrap': supported }" @submit.prevent="send(text)">
      <Input
        v-model="text"
        type="text"
        class="tw:h-14 tw:rounded-2xl tw:text-tpl-body tw:md:text-tpl-body"
        placeholder="要做什麼？"
        aria-label="跟主任助理說要做什麼"
        autocomplete="off"
        enterkeyhint="send"
      />
      <Button v-if="supported" type="button" :variant="listening ? 'default' : 'outline'" class="tw:h-14 tw:flex-1 tw:rounded-2xl tw:px-5 tw:text-tpl-body tw:font-bold tw:sm:flex-none" :aria-pressed="listening" :disabled="busy" data-testid="director-assistant-speak" @click="speech.toggle">
        <component :is="listening ? Square : Mic" :size="20" :stroke-width="1.5" aria-hidden="true" />{{ listening ? '正在聽' : '用講的' }}
      </Button>
      <Button type="submit" :class="{ 'tw:flex-1 tw:sm:flex-none': supported }" class="tw:h-14 tw:rounded-2xl tw:px-5 tw:text-tpl-body tw:font-bold" :disabled="busy">送出</Button>
    </form>
    <div v-if="!answers.length" class="tw:flex tw:flex-wrap tw:gap-2">
      <Button v-for="example in ASSISTANT_EXAMPLES" :key="example" type="button" variant="outline" class="tw:h-auto tw:min-h-11 tw:max-w-full tw:whitespace-normal tw:text-tpl-body" @click="send(example)">{{ example }}</Button>
    </div>
    <ul role="log" aria-label="助理的回答" class="tw:m-0 tw:flex tw:list-none tw:flex-col tw:gap-3 tw:p-0 tw:text-tpl-body" :class="{ 'tw:hidden': !answers.length }">
      <li v-for="item in answers" :key="item.id" class="tw:min-w-0 tw:break-words">
        <span class="tw:block tw:text-tpl-secondary">{{ item.asked }}</span>
        <span v-if="item.answer" class="tw:block tw:font-semibold">{{ item.answer }}</span>
        <span v-else role="status" class="tw:block tw:font-semibold">正在看課表…</span>
        <span v-if="item.choices.length" class="tw:mt-2 tw:flex tw:flex-wrap tw:gap-2">
          <Button v-for="choice in item.choices" :key="choice.name + choice.sentence" type="button" variant="outline" class="tw:h-auto tw:min-h-11 tw:max-w-full tw:whitespace-normal tw:text-tpl-body" :disabled="busy" @click="choice.open ? choice.open() : send(choice.sentence, choice.courseId)">{{ choice.name }}</Button>
        </span>
      </li>
    </ul>
  </Card>
</template>

<script setup>
import { onActivated, onBeforeUnmount, onDeactivated, ref, watch } from 'vue';
import { MessageCircle, Mic, Square } from 'lucide-vue-next';
import { Button } from './ui/button';
import { Card } from './ui/card';
import { Input } from './ui/input';
import { useSpeechInput } from '../composables/useSpeechInput.js';
import { recordSentence } from '../lib/assistantLog.js';
import { askModel, mayAskModel, modelNames, proposedSentence } from '../lib/assistantModel.js';
import { parseAttendance, parseLeaveRun, parseSlotSearch, parseTeacherChange, parseTeacherLeave, requestShape, suggestSlots } from '../lib/assistantRequests.js';
import { fetchClassSessionsProjection } from '../lib/classSessionsApi.js';
import { isAssignableTeacher } from '../lib/courseTeacherOptions.js';
import { ASSISTANT_EXAMPLES, askWhatFor, offer, readAssistantSentence } from '../lib/directorAssistant.js';
import { captureRequestScope } from '../lib/requestScope.js';
import { fetchTeachersAvailability } from '../lib/substituteApi.js';
import { dayOfWeekFromDate } from '../lib/calendarFormat.js';
import { mentionsLesson, onlyName, parseScheduleSentence, sentenceRange, sentenceShape, spokenDate } from '../lib/scheduleSentence.js';
import { ymdInTaipei } from '../lib/sessionDates.js';

const KEPT_ANSWERS = 3;
const LOOKUP_MS = 10000;
const props = defineProps({
  branchId: { type: [Number, String], default: null },
  getToken: { type: Function, required: true },
});
const emit = defineEmits(['navigate', 'show-leaves']);
const enabled = ref(false);
const text = ref('');
const busy = ref(false);
const answers = ref([]); // newest first, right under the box
// Spoken words go into the box like typed ones; only the director sends them.
const speech = useSpeechInput((words) => { text.value = `${text.value} ${words}`.trim(); });
const { listening, supported } = speech;

// Names and answers belong to one campus and one account.
let visit = 0;
let sameAccount = () => false;
let answerId = 0;
let lookups = 0; // leaving the home page drops the lookup in flight
let modelOff = false; // no key, or this month's use is up: not asked again until the next visit

async function start() {
  const campus = Number(props.branchId) || 0;
  const mine = ++visit;
  sameAccount = captureRequestScope();
  enabled.value = false;
  busy.value = false;
  modelOff = false;
  speech.cancel();
  text.value = '';
  answers.value = [];
  if (!campus) return;
  try {
    const response = await fetch(`/api/v1/schedule-chain?branch_id=${campus}`, {
      headers: { Accept: 'application/json', Authorization: `Bearer ${props.getToken()}` },
    });
    const body = response.ok ? await response.json() : null;
    if (mine === visit && sameAccount()) enabled.value = body?.enabled === true;
  } catch {
    // No answer means no pilot: the page stays as it was.
  }
}
watch(() => Number(props.branchId) || 0, start, { immediate: true });
// The campus can change and change back while another page is open: same branchId, but a new visit.
onActivated(() => { if (!sameAccount()) start(); });
onDeactivated(() => {
  if (!busy.value) return;
  lookups += 1;
  busy.value = false;
  answers.value = answers.value.map((item) => (item.answer ? item : { ...item, answer: '你離開了首頁，沒有打開那堂課，請再送出一次。' }));
});
onBeforeUnmount(() => { visit += 1; });

/** Shows the sentence at once; the returned function fills in its one answer. */
function echo(asked) {
  const id = ++answerId;
  answers.value = [{ id, asked, answer: '', choices: [] }, ...answers.value].slice(0, KEPT_ANSWERS);
  return (answer, { done = false, choices = [] } = {}) => {
    answers.value = answers.value.map((item) => (item.id === id ? { ...item, answer, choices } : item));
    if (done) text.value = '';
  };
}

/** Gives up after LOOKUP_MS, so a line that hangs still gets an answer. */
async function inTime(reads) {
  let timer;
  const late = new Promise((_, reject) => { timer = setTimeout(() => reject(new Error('timeout')), LOOKUP_MS); });
  try {
    return await Promise.race([Promise.all(reads), late]);
  } finally {
    clearTimeout(timer);
  }
}

/** The campus's working teachers. */
async function readTeachers(branchId, token) {
  const response = await fetch(`/api/v1/teachers?per_page=all&branch_id=${branchId}&strict_branch=1`, { headers: { Accept: 'application/json', Authorization: `Bearer ${token}` } });
  if (!response.ok) throw Object.assign(new Error('teachers'), { status: response.status });
  const body = await response.json();
  return (Array.isArray(body) ? body : body.data).filter(isAssignableTeacher).map((t) => ({ id: Number(t.id), name: t.name || t.Name || t.username || '' })).filter(({ name }) => name);
}

/** { [date]: { [teacherId]: busySlots } }, from the same read the calendar's teacher picker uses. */
async function readBusy(days, teachers) {
  const groups = teachers.flatMap((_, i) => (i % 30 ? [] : [teachers.slice(i, i + 30).map(({ id }) => id)])); // the server's limit
  const pages = await inTime(days.flatMap(({ date }) => groups.map((ids) => fetchTeachersAvailability(ids, date).then((body) => [date, body.teachers]))));
  const busy = Object.fromEntries(days.map(({ date }) => [date, {}]));
  for (const [date, rows] of pages) for (const row of rows) busy[date][row.teacher_id] = row.busy_slots;
  return busy;
}

/** One sentence the rules do know, from the model's reading, or ''. Whatever goes wrong, the usual answer stands. */
async function secondReading(asked, { lessons, teachers, branchId, token, today, current }) {
  if (modelOff || !mayAskModel(asked)) return '';
  let late = false;
  try {
    const [guess] = await inTime([(async () => {
      const names = modelNames(lessons, teachers.length ? teachers : await readTeachers(branchId, token));
      if (late || !current()) return ''; // the wait is over, or the page or account moved on while the names were read: send nothing
      const body = await askModel({ token, branchId, sentence: asked, names });
      if (body?.available === false && current()) modelOff = true; // another campus may have it
      return body?.available ? proposedSentence(asked, body.result, names, lessons, today) : '';
    })()]);
    return guess;
  } catch {
    late = true;
    return '';
  }
}

/** Every sentence the rules did not understand ends here. A guess is one button: tapping it sends that sentence through the rules. */
const answerNotUnderstood = (message, guess = '') => (guess ? ['是這個意思嗎？', { choices: [{ name: guess, sentence: guess }] }] : offer(message));

async function send(sentence, courseId = null) {
  const asked = sentence.trim();
  if (!asked || busy.value) return;
  speech.cancel(); // what is heard after sending is not part of this sentence
  text.value = asked; // stays in the box until it is understood, so it can be corrected
  const say = echo(asked);
  const request = readAssistantSentence(asked);
  const branchId = Number(props.branchId);
  const token = props.getToken(); // the account that typed it, also when another one signs in while it looks
  let { kind } = request;
  let ctx = null; // what the rules read, once it is here
  const record = (understood, action = null, lessons = null) => {
    const shape = { ...sentenceShape(asked, lessons), ...(lessons && ['teacher', 'slots', 'teacher-leave', 'leave-run', 'attendance'].includes(kind) ? requestShape(asked, ctx) : {}) };
    const intent = { teacher: 'substitute', slots: 'add-lesson', 'teacher-leave': 'teacher-leave', attendance: 'mark-attendance' }[kind] ?? action ?? shape.intent;
    return recordSentence({ token, branchId, shape: { ...shape, intent }, understood, action });
  };
  if (request.answer && !request.maybeName) {
    say(...(request.kind === 'unknown' ? answerNotUnderstood(request.answer) : [request.answer, { done: true }]));
    record(request.kind !== 'unknown', request.open?.target ?? (request.kind === 'leave-list' ? request.kind : null));
    if (request.kind === 'open') emit('navigate', request.open);
    if (request.kind === 'leave-list') emit('show-leaves');
    return;
  }
  const mine = visit;
  const lookup = ++lookups;
  const dropped = () => mine !== visit || lookup !== lookups;
  const isCurrent = captureRequestScope();
  const today = ymdInTaipei();
  busy.value = true;
  try {
    const people = ['teacher', 'slots', 'teacher-leave'].includes(kind);
    let [{ items: lessons }, teachers] = await inTime([fetchClassSessionsProjection({ token, branchId, ...sentenceRange(today) }), people ? readTeachers(branchId, token) : []]);
    const moved = () => {
      if (!dropped() && isCurrent()) return false;
      record(null);
      if (!dropped()) say('帳號或分校剛換過，請再送出一次。'); // dropped: another campus or page
      return true;
    };
    if (moved()) return;
    if (request.maybeName) {
      const name = onlyName(asked, lessons);
      const guess = name ? '' : await secondReading(asked, { lessons, teachers, branchId, token, today, current: () => !dropped() && isCurrent() });
      if (moved()) return;
      record(Boolean(name), null, lessons);
      return say(...(name ? askWhatFor(name) : answerNotUnderstood(request.answer, guess)));
    }
    ctx = { sessions: lessons, teachers, today, courseId };
    const time = new Intl.DateTimeFormat('en-GB', { timeZone: 'Asia/Taipei', hour: '2-digit', minute: '2-digit' }).format(new Date());
    let result = kind === 'teacher' ? parseTeacherChange(asked, ctx) : kind === 'slots' ? parseSlotSearch(asked, ctx, time)
      : kind === 'teacher-leave' ? parseTeacherLeave(asked, ctx) : kind === 'attendance' ? parseAttendance(asked, ctx) : null;
    if (!result) {
      result = parseLeaveRun(asked, ctx);
      kind = result ? 'leave-run' : 'lesson';
      result ??= parseScheduleSentence(asked, lessons, today);
      if (!people && !result.ok && !result.understood && mentionsLesson(asked).leave) { // 「陳大文 明天 請假」: it may be a teacher's full name
        [teachers] = await inTime([readTeachers(branchId, token).catch(() => [])]);
        if (moved()) return;
        const away = parseTeacherLeave(asked, { ...ctx, teachers });
        if (away) [kind, ctx, result] = ['teacher-leave', { ...ctx, teachers }, away];
      }
    }
    if (!result.ok) {
      const guess = result.understood || result.choices?.length || kind === 'teacher-leave' ? '' : await secondReading(asked, { lessons, teachers, branchId, token, today, current: () => !dropped() && isCurrent() });
      if (moved()) return;
      record(result.understood === true, null, lessons);
      const choices = result.choices?.map((choice) => (choice.open ? { ...choice, open: () => emit('navigate', choice.open) } : choice));
      return say(...(choices?.length ? [result.message, { choices }] : answerNotUnderstood(result.message, guess)));
    }
    if (kind === 'teacher-leave') {
      const { intent, teacherId, start, end, answer } = result;
      say(answer, { done: true });
      emit('navigate', { target: 'calendar', date: start, action: { intent, branchId, teacherId, date: start, dateEnd: end, isCurrent, report: record(true, intent, lessons) } });
      return;
    }
    if (kind === 'attendance') {
      const { intent, lesson, status, answer } = result;
      say(answer, { done: true });
      emit('navigate', { target: 'attendance', action: { branchId, sessionId: lesson.id, studentName: lesson.studentName, startTime: lesson.startTime.slice(0, 5), status, isCurrent, report: record(true, intent, lessons) } });
      return;
    }
    const go = ({ intent, lesson, newDate, newStart, newTeacherId, minutes, subject }, report) => emit('navigate', { target: 'calendar', studentId: lesson?.studentId, courseId: lesson?.studentClassId, date: lesson?.date,
      action: { intent, branchId, courseId: lesson?.studentClassId, sessionId: lesson?.id, date: lesson?.date, startTime: lesson?.startTime, newDate, newStart, newTeacherId, minutes, subject, dow: newDate && dayOfWeekFromDate(newDate), isCurrent, report } });
    if (request.kind === 'slots') {
      const asking = result.teachers.length ? result.teachers : teachers;
      const slots = suggestSlots(result, asking, await readBusy(result.days, asking), branchId);
      if (moved()) return;
      const [{ date }] = result.days;
      const own = result.lessons.filter((lesson) => lesson.date === date).map(({ startTime, endTime }) => `${startTime} 到 ${endTime}`);
      const known = result.name && result.days.length === 1 ? `${result.name} ${spokenDate(date)}${own.length ? ` ${own.join('、')} 有課` : '沒有課'}。` : '';
      if (!slots.length) {
        record(true, null, lessons);
        return say(`${known}找不到老師有空的時段，要換一週看看嗎？`, { choices: result.others });
      }
      const report = record(true, result.lesson ? 'add-lesson' : 'calendar', lessons);
      const intent = result.lesson ? 'add-lesson' : 'new-course';
      return say(`${known}這些時段老師有空（一堂 ${result.minutes / 60} 小時），點一個就打開${result.lesson ? '加課' : '排課'}，按確認才會存。`, { done: true, choices: slots.map(({ date: newDate, start, teacher }) => ({
        name: `${spokenDate(newDate)}${start} ${teacher.name}`, open: () => go({ intent, lesson: result.lesson, newDate, newStart: start, newTeacherId: teacher.id, minutes: result.minutes, subject: result.subject }, result.lesson ? report : undefined) })) });
    }
    if (result.lessons) { // several days: one button per lesson, and a lesson that was confirmed leaves the list
      const report = record(true, result.intent, lessons);
      let left = result.lessons;
      const list = () => say(left.length ? `${result.who}還有 ${left.length} 堂課。一堂一堂點，按確認才會存。` : `${result.who}的課都按過確認了。`, { choices: left.map((one) => ({
        name: one.name, open: () => go({ intent: result.intent, lesson: one.lesson }, (outcome) => {
          if (outcome === 'confirmed') {
            left = left.filter((other) => other !== one);
            list();
          }
          return report(outcome);
        }) })) });
      list();
      text.value = '';
      return;
    }
    const { lesson } = result;
    say(`帶你去看${lesson.studentName} ${spokenDate(lesson.date)}的課，按確認才會存。`, { done: true });
    go(result, record(true, result.intent, lessons));
  } catch (error) {
    record(null);
    if (dropped()) return;
    if (error?.status === 403) say('這不是你的分校，什麼都沒有改。');
    else say('課表讀不到，什麼都沒有改，請再試一次。');
  } finally {
    if (!dropped()) busy.value = false;
  }
}
</script>
