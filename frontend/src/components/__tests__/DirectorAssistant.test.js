import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { flushPromises, mount } from '@vue/test-utils';
import { h, KeepAlive, reactive } from 'vue';
import DirectorAssistant from '../DirectorAssistant.vue';
import { ASSISTANT_EXAMPLES } from '../../lib/directorAssistant.js';
import { invalidateRequestScope } from '../../lib/requestScope.js';

const reply = (body, status = 200) => ({ ok: status < 400, status, json: async () => body });
const row = { id: 7, student_class_id: 70, student_id: 1, student_name: '王小明', session_date: '2026-12-30', start_time: '16:00', end_time: '18:00', status: 'scheduled' };
const lessons = () => reply({ api_kind: 'projection', completeness: 'full', data: [row] });
let reads;
let kept; // what was recorded: [method, url, body]
let projection;
let teacherRows;
let pilot;
let model; // what the second reading answers
let asked; // what it was asked
let view;

async function open(branchId = 3) {
  view = mount(DirectorAssistant, { props: { branchId, getToken: () => 'test-token' } });
  await flushPromises();
}
async function send(text) {
  await view.get('input').setValue(text);
  await view.get('form').trigger('submit');
  await flushPromises();
}
const log = () => view.get('[role="log"]').text();

describe('DirectorAssistant (#6468)', () => {
  beforeEach(() => {
    vi.useFakeTimers({ toFake: ['Date'], now: new Date('2026-12-24T10:00:00+08:00') });
    reads = [];
    kept = [];
    pilot = () => reply({ enabled: true });
    model = () => reply({ available: false, reason: 'off' });
    asked = [];
    projection = lessons;
    teacherRows = [{ id: 21, name: '陳大文' }, { id: 22, name: '離職老師', status: 'inactive' }];
    vi.stubGlobal('fetch', vi.fn(async (url, options) => {
      if (url.startsWith('/api/v1/assistant-sentences')) {
        expect(options.headers.Authorization).toBe('Bearer test-token');
        kept.push([options.method, url, JSON.parse(options.body)]);
        return reply({ id: 41, key: 'k41' }, 201);
      }
      if (url === '/api/v1/schedule-sentence/parse') {
        asked.push(JSON.parse(options.body));
        return model();
      }
      expect(options?.method ?? 'GET').toBe('GET'); // it never writes anything else
      reads.push(url);
      if (url.startsWith('/api/v1/teachers/availability')) return reply({ teachers: [{ teacher_id: 21, busy_slots: [] }] });
      if (url.startsWith('/api/v1/teachers?')) return reply({ data: teacherRows });
      return url.includes('/schedule-chain') ? pilot(url) : projection(url);
    }));
  });
  afterEach(() => {
    view?.unmount();
    vi.unstubAllGlobals();
    vi.useRealTimers();
  });

  it.each([
    ['not a pilot', () => reply({ enabled: false })],
    ['refused', () => reply({ message: 'Forbidden' }, 403)],
    ['offline', () => { throw new Error('offline'); }],
  ])('stays off the page when the campus is %s', async (_name, answer) => {
    pilot = answer;
    await open();
    expect(view.find('[data-testid="director-assistant"]').exists()).toBe(false);
  });

  it('is one box, one send button and three examples, each of which sends itself', async () => {
    await open();
    expect(view.findAll('input')).toHaveLength(1);
    expect(view.findAll('button')).toHaveLength(4);
    expect(reads).toEqual(['/api/v1/schedule-chain?branch_id=3']);
    await view.findAll('button[type="button"]')[0].trigger('click');
    await flushPromises();
    expect(view.emitted('navigate')[0][0].action).toMatchObject({ intent: 'leave', date: '2026-12-30' });
    expect(view.findAll('button')).toHaveLength(1);
    await send('你好');
    expect(log()).toContain('我會調課、請假');
  });

  it('puts spoken words in the box, and only the director sends them', async () => {
    const made = [];
    const OnDevice = class {
      static available = async () => 'available';
      constructor() { made.push(this); }
      start() {}
      stop() {}
      abort() { this.aborted = true; }
    };
    OnDevice.prototype.processLocally = false;
    vi.stubGlobal('SpeechRecognition', OnDevice);
    vi.stubGlobal('navigator', { userAgentData: { mobile: false, platform: 'Windows', brands: [{ brand: 'Google Chrome' }] } });
    const say = (words) => made.at(-1).onresult({ resultIndex: 0, results: [Object.assign([{ transcript: words }], { isFinal: true })] });
    await open();
    const speak = view.get('[data-testid="director-assistant-speak"]');
    expect([speak.text(), speak.attributes('aria-pressed'), speak.attributes('type')]).toEqual(['用講的', 'false', 'button']);
    await view.get('input').setValue('王小明');
    await speak.trigger('click');
    expect([speak.text(), speak.attributes('aria-pressed')]).toEqual(['正在聽', 'true']);
    say('下週三');
    say('請假');
    await flushPromises();
    expect(view.get('input').element.value).toBe('王小明 下週三 請假');
    expect(log()).toBe('');
    expect(kept).toEqual([]);
    expect(view.emitted('navigate')).toBeUndefined();
    await view.get('form').trigger('submit');
    await flushPromises();
    expect(view.emitted('navigate')[0][0].action).toMatchObject({ intent: 'leave', date: '2026-12-30' });
    expect([made[0].aborted, speak.attributes('aria-pressed')]).toEqual([true, 'false']);
    say('太晚了');
    await flushPromises();
    expect(view.get('input').element.value).toBe('');
    await speak.trigger('click');
    await view.setProps({ branchId: 4 }); // another campus: the microphone does not stay on
    await flushPromises();
    expect(made[1].aborted).toBe(true);
  });

  it('has no microphone button where the browser cannot listen', async () => {
    await open();
    expect(view.find('[data-testid="director-assistant-speak"]').exists()).toBe(false);
  });

  it('shows the sentence and one progress line while it looks', async () => {
    await open();
    let answer;
    projection = () => new Promise((resolve) => { answer = resolve; });
    await send('王小明 下週三 請假');
    expect(log()).toContain('王小明 下週三 請假');
    expect(view.findAll('[role="status"]').map((line) => line.text())).toEqual(['正在看課表…']);
    answer(lessons());
    await flushPromises();
    expect(view.find('[role="status"]').exists()).toBe(false);
    expect(view.emitted('navigate')).toHaveLength(1);
  });

  it('asks what to do for a student when only the name is typed', async () => {
    await open();
    await send('王小明');
    expect(log()).toContain('王小明要做什麼？下週三 請假換老師找時段');
    expect(view.emitted('navigate')).toBeUndefined();
  });

  it('offers the closest name, and one tap finishes the sentence', async () => {
    await open();
    await send('王曉明 下週三 請假');
    expect(log()).toContain('本分校找不到「王曉明」');
    await view.findAll('[role="log"] button')[0].trigger('click');
    await flushPromises();
    expect(view.emitted('navigate')[0][0].action).toMatchObject({ intent: 'leave', courseId: 70 });
  });

  // The preview finding: the campus changed and changed back on another page, so branchId looked the same here.
  it('still answers after the campus changed and changed back on another page', async () => {
    const page = reactive({ home: true });
    const navigate = vi.fn();
    view = mount({ render: () => h(KeepAlive, null, { default: () => (page.home
      ? h(DirectorAssistant, { branchId: 3, getToken: () => 'test-token', onNavigate: navigate }) : null) }) });
    await flushPromises();
    page.home = false;
    await flushPromises();
    invalidateRequestScope();
    page.home = true;
    await flushPromises();
    await send('王小明 下週三 請假');
    expect(navigate).toHaveBeenCalledTimes(1);
    invalidateRequestScope(); // also without leaving the page
    await send('王小明 下週三 請假');
    expect(navigate).toHaveBeenCalledTimes(2);
  });

  describe('several days of leave in one sentence', () => {
    const week = () => reply({ api_kind: 'projection', completeness: 'full', data: [{ ...row, id: 6, session_date: '2026-12-28' }, row] });
    const buttons = () => view.get('[role="log"]').findAll('button');

    it('lists the lessons, opens one leave window per tap, and drops only a lesson that was confirmed', async () => {
      await open();
      projection = week;
      await send('王小明 下週一到三 請假');
      expect(view.emitted('navigate')).toBeUndefined(); // nothing opens before a tap
      expect(log()).toContain('還有 2 堂課');
      expect(kept).toEqual([['POST', '/api/v1/assistant-sentences', { branch_id: 3, intent: 'leave', has_student: true, date_kind: 'week', has_time: false, has_teacher: false, has_subject: false, understood: true, action: 'leave' }]]);
      await buttons()[0].trigger('click');
      const [[first]] = view.emitted('navigate');
      expect(first).toMatchObject({ target: 'calendar', studentId: 1, date: '2026-12-28', action: { intent: 'leave', branchId: 3, courseId: 70, sessionId: 6, date: '2026-12-28', startTime: '16:00' } });
      await first.action.report('cancelled');
      expect(buttons()).toHaveLength(2);
      await first.action.report('confirmed');
      expect(buttons().map((button) => button.text())).toEqual([expect.stringContaining('12/30（週三）16:00')]);
      await buttons()[0].trigger('click');
      await view.emitted('navigate')[1][0].action.report('confirmed');
      expect(buttons()).toHaveLength(0);
      expect(log()).toContain('都按過確認了');
    });

    it.each(['王小明 下週一到三 不請假', '王小明 下週 請假嗎'])('lists nothing for %s', async (sentence) => {
      await open();
      projection = week;
      await send(sentence);
      expect(log()).toContain('看不懂');
      expect(buttons().map((button) => button.text())).toEqual(ASSISTANT_EXAMPLES);
      expect(kept[0][2]).toMatchObject({ understood: false, action: null });
    });

    it('lists nothing when the campus changes while it looks, and a late save brings no old list back', async () => {
      await open();
      let answer;
      projection = () => new Promise((resolve) => { answer = resolve; });
      await send('王小明 下週一到三 請假');
      await view.setProps({ branchId: 4 });
      answer(week());
      await flushPromises();
      expect(buttons()).toHaveLength(0);
      projection = week;
      await send('王小明 下週一到三 請假');
      await buttons()[0].trigger('click');
      const { report } = view.emitted('navigate')[0][0].action;
      await view.setProps({ branchId: 3 });
      await flushPromises();
      await report('confirmed');
      expect(log()).toBe('');
    });
  });

  it('says so when the account changes while it looks', async () => {
    await open();
    projection = () => { invalidateRequestScope(); return lessons(); };
    await send('王小明 下週三 請假');
    expect(log()).toContain('請再送出一次');
    expect(view.emitted('navigate')).toBeUndefined();
  });

  it('hands one lesson and its new time to the calendar', async () => {
    await open();
    await send('王小明 下週三 改 週五 18:00');
    expect(reads[1]).toBe('/api/v1/class-sessions/projection?branch_id=3&start=2026-12-21&end=2027-01-24');
    const [[payload]] = view.emitted('navigate');
    expect(payload).toMatchObject({
      target: 'calendar', studentId: 1, courseId: 70, date: '2026-12-30',
      action: { intent: 'reschedule', branchId: 3, courseId: 70, date: '2026-12-30', startTime: '16:00', newDate: '2027-01-01', newStart: '18:00' },
    });
    expect(payload.action.isCurrent()).toBe(true);
    invalidateRequestScope();
    expect(payload.action.isCurrent()).toBe(false);
    expect(log()).toContain('按確認才會存');
    expect(view.get('input').element.value).toBe('');
  });

  it('keeps an unclear sentence and says what is missing', async () => {
    await open();
    await send('王小明 週三 請假');
    expect(log()).toContain('這週三已經過了');
    expect(view.get('input').element.value).toBe('王小明 週三 請假');
    expect(view.emitted('navigate')).toBeUndefined();
  });

  it('says a day is over, and opens nothing', async () => {
    projection = () => reply({ api_kind: 'projection', completeness: 'full', data: [{ ...row, session_date: '2026-12-23' }] });
    await open();
    for (const sentence of ['王小明 昨天 請假', '王小明 12/23 請假', '昨天 請假']) {
      await send(sentence);
      expect(view.findAll('[role="log"] li')[0].text()).toContain('12/23（週三）已經過了');
    }
    expect(log()).not.toContain('看不懂');
    expect(view.emitted('navigate')).toBeUndefined();
  });

  it('opens a page or the leave list without reading the timetable', async () => {
    await open();
    await send('點名');
    await send('請假');
    expect(view.emitted('navigate')).toEqual([[{ target: 'attendance' }]]);
    expect(view.emitted('show-leaves')).toHaveLength(1);
    expect(reads).toHaveLength(1);
  });

  it.each([
    ['the server fails', () => reply({}, 500), '課表讀不到，什麼都沒有改'],
    ['the line is down', () => { throw new Error('offline'); }, '課表讀不到，什麼都沒有改'],
    ['the campus is not theirs', () => reply({}, 403), '這不是你的分校'],
  ])('says nothing was changed when %s', async (_name, answer, words) => {
    await open();
    projection = answer;
    await send('王小明 下週三 請假');
    expect(log()).toContain(words);
    expect(view.get('input').element.value).toBe('王小明 下週三 請假');
    expect(view.get('button[type="submit"]').attributes('disabled')).toBeUndefined();
  });

  it('opens the substitute window for that lesson, with the teacher who was named', async () => {
    await open();
    await send('王小明 下週三 換成陳老師');
    expect(view.emitted('navigate')[0][0]).toMatchObject({ target: 'calendar', date: '2026-12-30', action: { intent: 'substitute', sessionId: 7, newTeacherId: 21 } });
    expect(kept[0][2]).toMatchObject({ understood: true, action: 'substitute', intent: 'substitute', has_student: true });
  });

  it('takes 「到了」 to the roll call of that lesson, and never for a negation or after the director left', async () => {
    projection = () => reply({ api_kind: 'projection', completeness: 'full', data: [{ ...row, session_date: '2026-12-24' }] });
    await open();
    for (const text of ['王小明 今天 還沒到', '王小明 今天 沒到', '王小明 昨天 到了']) await send(text);
    expect(view.emitted('navigate')).toBeUndefined();
    await send('王小明 今天 遲到');
    expect(log()).toContain('已選「遲到」，再按一次才會存');
    const [[{ target, action }]] = view.emitted('navigate');
    expect([target, action]).toEqual(['attendance', { branchId: 3, sessionId: 7, studentName: '王小明', startTime: '16:00', status: 'late', isCurrent: expect.any(Function), report: expect.any(Function) }]);
    await action.report('confirmed');
    expect(kept.at(-2)[2]).toEqual({ branch_id: 3, intent: 'mark-attendance', has_student: true, date_kind: 'near', has_time: false, has_teacher: false, has_subject: false, understood: true, action: 'mark-attendance' });
    expect(kept.at(-1)).toEqual(['PATCH', '/api/v1/assistant-sentences/41', { branch_id: 3, outcome: 'confirmed', key: 'k41' }]);

    const answer = globalThis.fetch.getMockImplementation();
    globalThis.fetch.mockImplementation((url, options) => { if (url.includes('/projection')) invalidateRequestScope(); return answer(url, options); });
    await send('王小明 今天 到了');
    expect(log()).toContain('請再送出一次');
    expect(view.emitted('navigate')).toHaveLength(1);
  });

  it.each(['陳老師 下週三 請假', '陳大文 下週三 請假'])('opens the teacher leave window for that day: %s', async (text) => {
    projection = () => reply({ api_kind: 'projection', completeness: 'full', data: [{ ...row, teacher_id: 21 }] });
    await open();
    await send(text);
    const [[payload]] = view.emitted('navigate');
    expect(payload).toMatchObject({ target: 'calendar', date: '2026-12-30', action: { intent: 'teacher-leave', branchId: 3, teacherId: 21, date: '2026-12-30', dateEnd: '2026-12-30' } });
    expect(payload.studentId).toBeUndefined();
    expect(kept.map(([, , body]) => body)).toEqual([{ branch_id: 3, intent: 'teacher-leave', has_student: false, date_kind: 'week', has_time: false, has_teacher: true, has_subject: false, understood: true, action: 'teacher-leave' }]);
    expect(asked).toEqual([]); // no model
  });

  it('opens no teacher leave for 「不請假」, or when the director left while the names were read', async () => {
    projection = () => reply({ api_kind: 'projection', completeness: 'full', data: [{ ...row, teacher_id: 21 }] });
    await open();
    await send('陳老師 下週三 不請假');
    expect(log()).toContain('看不懂「不」');
    const answer = globalThis.fetch.getMockImplementation();
    globalThis.fetch.mockImplementation((url, options) => { if (url.startsWith('/api/v1/teachers?')) invalidateRequestScope(); return answer(url, options); });
    await send('陳大文 下週三 請假');
    expect(log()).toContain('請再送出一次');
    expect(view.emitted('navigate')).toBeUndefined();
    expect(asked).toEqual([]);
  });

  it('asks which teacher after the student is tapped, and opens nothing before that', async () => {
    projection = () => reply({ api_kind: 'projection', completeness: 'full', data: [{ ...row, student_name: '張大同' }, { ...row, id: 8, student_class_id: 80, student_id: 2, student_name: '張小美' }] });
    teacherRows = [{ id: 21, name: '林美玉' }, { id: 23, name: '林志明' }];
    await open();
    const tap = async (name) => { await view.findAll('[role="log"] li')[0].findAll('button').find((button) => button.text() === name).trigger('click'); await flushPromises(); };
    await send('張同學 下週三 換林老師');
    await tap('張大同');
    expect(log()).toContain('是哪一位老師？');
    expect(view.emitted('navigate')).toBeUndefined();
    await tap('林志明');
    expect(view.emitted('navigate')[0][0].action).toMatchObject({ intent: 'substitute', sessionId: 7, newTeacherId: 23 });
  });

  it('lists free slots, and one tap opens the add window filled in', async () => {
    projection = () => reply({ api_kind: 'projection', completeness: 'full', data: [{ ...row, teacher_id: 21 }] });
    localStorage.setItem('alltrue_session', JSON.stringify({ access_token: 'test-token' }));
    await open();
    await send('王同學下週三晚上有沒有空');
    expect(log()).toContain('王小明 12/30（週三） 16:00 到 18:00 有課');
    expect(view.emitted('navigate')).toBeUndefined();
    const slot = view.findAll('[role="log"] button');
    expect(slot.map((button) => button.text())).toEqual(['12/30（週三）18:00 陳大文']);
    await slot[0].trigger('click');
    expect(view.emitted('navigate')[0][0].action).toMatchObject({ intent: 'add-lesson', sessionId: 7, newDate: '2026-12-30', newStart: '18:00', newTeacherId: 21, minutes: 120 });
    const closed = { branch_id: 3, has_student: true, date_kind: 'week', has_time: true, has_teacher: false, has_subject: false };
    expect(kept[0][2]).toEqual({ ...closed, intent: 'add-lesson', understood: true, action: 'add-lesson' }); // the whole body: no word of it
    await send('找下週能排的時段');
    await view.findAll('[role="log"] button')[0].trigger('click');
    expect(view.emitted('navigate')[1][0].action).toMatchObject({ intent: 'new-course', dow: 1, newDate: '2026-12-28', newStart: '16:00', newTeacherId: 21, subject: '' });
    await send('下週 英文 找時段');
    await view.findAll('[role="log"] button')[0].trigger('click');
    expect(view.emitted('navigate')[2][0].action).toMatchObject({ intent: 'new-course', subject: 'English' });
    expect(kept[1][2]).toEqual({ ...closed, has_student: false, has_time: false, intent: 'add-lesson', understood: true, action: 'calendar' });
    localStorage.clear();
  });

  it('never opens a teacher change for a sentence that also moves the lesson', async () => {
    await open();
    await send('王小明 下週三 改到週五18:00 換陳老師');
    expect(view.emitted('navigate')).toBeUndefined();
    const halves = view.findAll('[role="log"] button');
    expect(halves.map((button) => button.text())).toEqual(['只換老師', '只改時間']);
    await halves[1].trigger('click');
    await flushPromises();
    expect(view.emitted('navigate')[0][0].action).toMatchObject({ intent: 'reschedule', sessionId: 7, newDate: '2027-01-01', newStart: '18:00' });
  });

  it.each(['王小明 以後不要換老師', '王小明 下週三 都不要換老師'])('opens nothing and offers no change of that lesson for: %s', async (text) => {
    await open();
    await send(text);
    expect(log()).toContain('看不懂「不」');
    expect(view.findAll('[role="log"] button').map((button) => button.text())).toEqual(ASSISTANT_EXAMPLES); // the fixed examples, nothing about that lesson
    expect(view.emitted('navigate')).toBeUndefined();
  });

  it('asks which of two contracts for one subject, and hands over the one that was tapped', async () => {
    localStorage.setItem('alltrue_session', JSON.stringify({ access_token: 'test-token' }));
    projection = () => reply({ api_kind: 'projection', completeness: 'full', data: [{ ...row, subject: 'Math' }, { ...row, teacher_id: 21, id: 8, student_class_id: 80, session_date: '2026-12-31', end_time: '17:00', subject: 'Math' }] });
    await open();
    await send('王小明 下週一 18:00到18:30 找時段');
    const contracts = view.findAll('[role="log"] button');
    expect(contracts).toHaveLength(2);
    expect(view.emitted('navigate')).toBeUndefined();
    await contracts[1].trigger('click');
    await flushPromises();
    await view.findAll('[role="log"] li')[0].get('button').trigger('click');
    expect(view.emitted('navigate')[0][0]).toMatchObject({ courseId: 80, action: { courseId: 80, sessionId: 8, newStart: '18:00', minutes: 60 } });
    localStorage.clear();
  });

  it.each(['天氣真好', '王小明 下週五 請假', '王小明 每天 換老師', '換老師', '找時段', '王小明 下週三 不能換老師'])('is never a dead end: %s', async (text) => {
    await open();
    await send(text);
    expect(view.findAll('[role="log"] button').length).toBeGreaterThanOrEqual(1);
    expect(view.emitted('navigate')).toBeUndefined();
  });

  const guess = (fields) => reply({ available: true, result: { intent: 'leave', student: 0, teacher: null, subject: null, date: '2026-12-30', time: null, new_date: null, new_time: null, confident: true, ...fields } });

  it('offers what the model read as one button, and the rules open the window after the tap', async () => {
    model = () => guess();
    await open();
    await send('王小明下週三感冒要休息');
    expect(asked).toEqual([{ branch_id: 3, sentence: '王小明下週三感冒要休息', students: ['王小明'], teachers: ['陳大文'], subjects: [] }]);
    expect(log()).toContain('是這個意思嗎？');
    expect(view.emitted('navigate')).toBeUndefined();
    const buttons = view.findAll('[role="log"] button');
    expect(buttons.map((button) => button.text())).toEqual(['王小明 12/30 請假']);
    expect(kept[0][2]).toMatchObject({ understood: false, action: null });
    await buttons[0].trigger('click');
    await flushPromises();
    expect(view.emitted('navigate')[0][0].action).toMatchObject({ intent: 'leave', courseId: 70, date: '2026-12-30' });
    expect(asked).toHaveLength(1);
  });

  it('asks nobody when the rules understood, or offered something themselves', async () => {
    await open();
    for (const sentence of ['王小明 下週三 請假', '點名', '王小明', '王小明 昨天 請假', '王曉明 下週三 請假', '王小明 下週三 不請假']) await send(sentence);
    expect(asked).toEqual([]);
  });

  it('answers as before when there is no key, and does not ask again', async () => {
    await open();
    await send('王小明下週三感冒要休息');
    await send('天氣真好');
    expect(asked).toHaveLength(1);
    expect(view.findAll('[role="log"] li')[0].findAll('button').map((button) => button.text())).toEqual(ASSISTANT_EXAMPLES);
  });

  it.each([
    ['fails', () => reply({}, 500)], ['is asked too often', () => reply({}, 429)],
    ['is offline', () => { throw new Error('offline'); }], ['does not know either', () => guess({ intent: 'not_understood', student: null, date: null })],
  ])('answers as before when the model %s', async (_name, answer) => {
    model = answer;
    await open();
    await send('王小明下週三感冒要休息');
    expect(log()).toContain('沒寫要調課還是請假');
    expect(view.findAll('[role="log"] button').length).toBeGreaterThanOrEqual(1);
    expect(view.get('button[type="submit"]').attributes('disabled')).toBeUndefined();
  });

  it('drops the model\'s answer when the campus changes meanwhile', async () => {
    await open();
    let answer;
    model = () => new Promise((resolve) => { answer = resolve; });
    await send('王小明下週三感冒要休息');
    await view.setProps({ branchId: 4 });
    await flushPromises();
    answer(guess());
    await flushPromises();
    expect(log()).toBe('');
    expect(kept.map(([, , body]) => [body.branch_id, body.understood])).toEqual([[3, null]]);
  });

  it('still asks in the next campus when the one before answers late that it is off', async () => {
    await open();
    let answer;
    model = () => new Promise((resolve) => { answer = resolve; });
    await send('王小明下週三感冒要休息');
    await view.setProps({ branchId: 4 });
    await flushPromises();
    answer(reply({ available: false, reason: 'off' }));
    await flushPromises();
    model = () => guess();
    await send('王小明下週三感冒要休息');
    expect(asked.map(({ branch_id }) => branch_id)).toEqual([3, 4]);
  });

  it.each([
    ['the campus changes', async () => { await view.setProps({ branchId: 4 }); }],
    ['the wait is over', async () => { await vi.advanceTimersByTimeAsync(10000); }],
  ])('sends nothing to the model when %s while the teachers are read', async (_name, happen) => {
    await open();
    vi.useFakeTimers({ toFake: ['Date', 'setTimeout', 'clearTimeout'], now: new Date('2026-12-24T10:00:00+08:00') });
    const usual = globalThis.fetch;
    let release;
    vi.stubGlobal('fetch', (url, init) => (String(url).startsWith('/api/v1/teachers')
      ? new Promise((resolve) => { release = () => resolve(usual(url, init)); }) : usual(url, init)));
    await view.get('input').setValue('王小明下週三感冒要休息');
    await view.get('form').trigger('submit');
    await flushPromises();
    await happen();
    release();
    await flushPromises();
    expect(asked).toEqual([]);
  });

  it('gives up on a lookup that never comes back', async () => {
    await open();
    vi.useFakeTimers({ toFake: ['Date', 'setTimeout', 'clearTimeout'], now: new Date('2026-12-24T10:00:00+08:00') });
    projection = () => new Promise(() => {});
    await view.get('input').setValue('王小明 下週三 請假');
    await view.get('form').trigger('submit');
    await vi.advanceTimersByTimeAsync(10000);
    expect(log()).toContain('課表讀不到，什麼都沒有改');
  });

  it('cancels the lookup when the director leaves the home page', async () => {
    const page = reactive({ home: true });
    const navigate = vi.fn();
    view = mount({ render: () => h(KeepAlive, null, { default: () => (page.home
      ? h(DirectorAssistant, { branchId: 3, getToken: () => 'test-token', onNavigate: navigate }) : null) }) });
    await flushPromises();
    let answer;
    projection = () => new Promise((resolve) => { answer = resolve; });
    await send('王小明 下週三 請假');
    page.home = false;
    await flushPromises();
    answer(lessons());
    await flushPromises();
    expect(navigate).not.toHaveBeenCalled();
    page.home = true;
    await flushPromises();
    expect(log()).toContain('沒有打開那堂課');
    projection = lessons;
    await send('王小明 下週三 請假');
    expect(navigate).toHaveBeenCalledTimes(1);
  });

  it('keeps the kind of every sentence, whether it was understood and what it opened', async () => {
    await open();
    const sentences = [
      ['王小明 下週三 請假', true, 'leave', 'leave', true, 'week'], ['王小明 下週三 改 週五 18:00', true, 'reschedule', 'reschedule', true, 'week', true],
      ['點名', true, 'attendance', 'attendance', null, 'none'], ['請假', true, 'leave-list', 'leave-list', null, 'none'],
      ['王小明', true, null, 'student-only', true, 'none'], ['王小明 昨天 請假', true, null, 'leave', true, 'near'], // read in full, only the day says no
      ['王小明 下週三 不請假', false, null, 'leave', true, 'week'], ['你好', false, null, 'not_understood', false, 'none'],
      ['王曉明 下週三 請假', false, null, 'leave', false, 'week'],
    ];
    for (const [sentence] of sentences) await send(sentence);
    expect(kept).toEqual(sentences.map(([, understood, action, intent, student, day, time = false]) => ['POST', '/api/v1/assistant-sentences',
      { branch_id: 3, intent, has_student: student, date_kind: day, has_time: time, has_teacher: false, has_subject: false, understood, action }]));
  });

  it('never sends any word of the sentence, whatever is in it', async () => {
    await open();
    const words = ['王小明', '小明明', 'Zoe Wu', '+886 977 977 977', '測試市範例路 88 號 5 樓', '氣喘住院，爸媽離婚'];
    for (const sentence of [`${words.join(' ')} 請假`, words.join(' '), `點名 ${words.join(' ')}`, ...words]) await send(sentence);
    expect(kept).toHaveLength(9);
    const sent = JSON.stringify(kept);
    for (const word of words) for (let i = 0; i < word.length - 1; i += 1) expect(sent).not.toContain(word.slice(i, i + 2));
  });

  it('reports how the dialog ended on the same record, in order', async () => {
    await open();
    await send('王小明 下週三 請假');
    const { report } = view.emitted('navigate')[0][0].action;
    report('cancelled');
    await report('confirmed');
    expect(kept.slice(1)).toEqual(['cancelled', 'confirmed'].map((outcome) => ['PATCH', '/api/v1/assistant-sentences/41', { branch_id: 3, outcome, key: 'k41' }]));
  });

  it('keeps a sentence nobody could judge as unknown, also for the campus it was typed in', async () => {
    await open();
    projection = () => reply({}, 500);
    await send('王小明 下週三 請假');
    let answer;
    projection = () => new Promise((resolve) => { answer = resolve; });
    await send('王小明 下週三 請假');
    await view.setProps({ branchId: 4 });
    answer(lessons());
    await flushPromises();
    expect(kept.map(([, , body]) => [body.branch_id, body.understood])).toEqual([[3, null], [3, null]]);
  });

  it('answers as usual when the record cannot be kept', async () => {
    await open();
    const usual = fetch;
    vi.stubGlobal('fetch', vi.fn((url, options) => (url.includes('assistant-sentences') ? Promise.reject(new Error('offline')) : usual(url, options))));
    await send('王小明 下週三 請假');
    const [[{ action }]] = view.emitted('navigate');
    expect(action.intent).toBe('leave');
    await expect(action.report('confirmed')).resolves.toBeUndefined();
  });

  it('drops a late answer and all names when the campus changes', async () => {
    await open();
    let answer;
    projection = () => new Promise((resolve) => { answer = resolve; });
    await send('王小明 下週三 請假');
    await view.setProps({ branchId: 4 });
    await flushPromises();
    answer(lessons());
    await flushPromises();
    expect(view.emitted('navigate')).toBeUndefined();
    expect(view.get('[role="log"]').text()).toBe('');
    expect(view.get('input').element.value).toBe('');
  });
});
