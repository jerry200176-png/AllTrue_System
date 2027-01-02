import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { flushPromises, mount } from '@vue/test-utils';
import axe from 'axe-core';
import SeasonPlanPage from '../../pages/SeasonPlanPage.vue';
import DirectorHomeCards from '../DirectorHomeCards.vue';
import SeasonPlanCard from '../SeasonPlanCard.vue';
import { getRoleFeatureMap } from '../../lib/roleFeatureMap.js';

const reply = (body, status = 200) => ({ ok: status < 400, status, json: async () => body });
const row = (id, over = {}) => ({
  student_id: id, student_name: `測試${id}號`, grade_label: '國二', course_id: id * 10, subject: '數學', teacher_name: '測試老師', class_type_label: '一對一',
  reasons: [{ kind: 'stuck', text: '應用題列式還要提示', on: '2026-12-19' }, { kind: 'exam', text: '五月會考', on: null }],
  slots: [{ date: '2027-01-22', start_time: '14:00', end_time: '16:00', shared: false, booked: false }, { date: '2027-01-26', start_time: '10:00', end_time: '12:00', shared: true, booked: false }],
  open_lessons: 5, book: 'open', book_via: 'manual-sessions', pulls: [],
  message: `您好，測試${id}號的寒假加課時間`, only_closure: false, decision: null, parent_answer: null, ...over,
});
const season = { key: 'winter-2027', name: '寒假', starts_on: '2027-01-21', ends_on: '2027-02-10', closed_dates: ['2027-02-04'] };
const plan = (items) => ({ enabled: true, season, counts: { held_back: 3 }, items });
const summary = (counts) => ({ enabled: true, season, counts: { open: 0, approved: 0, skipped: 0, closure_only: 0, ...counts } });

let read;
let save;
let calls;
let view;
const buttons = (root = view) => root.findAll('button').map((b) => b.text());
const press = async (text, root = view) => {
  await root.findAll('button').find((b) => b.text() === text).trigger('click');
  await flushPromises();
};
const student = (id) => view.findAll('[data-testid="season-row"]').find((li) => li.text().includes(`測試${id}號`));
const chips = () => view.findAll('[data-slot="filter-chip"]').map((c) => c.text().replace(/\s+/g, ' '));
async function open(component = SeasonPlanPage, props = {}) {
  view = mount(component, { props: { branchId: 3, ...props }, attachTo: document.body });
  await flushPromises();
}

beforeEach(() => {
  vi.useFakeTimers({ toFake: ['Date'], now: new Date('2027-01-05T10:00:00+08:00') });
  read = () => reply(plan([row(1), row(2), row(3, { decision: 'approved' }), row(4, { decision: 'skipped' })]));
  save = (body) => reply({ decision: body.decision, parent_answer: body.parent_answer, slots: body.slots ?? row(1).slots, message: `已存的訊息 ${body.student_id}` });
  calls = [];
  vi.stubGlobal('fetch', vi.fn(async (url, options = {}) => {
    if ((options.method ?? 'GET') === 'GET') return read(String(url));
    calls.push([options.method, String(url), JSON.parse(options.body)]);
    return save(JSON.parse(options.body));
  }));
});
afterEach(() => {
  view?.unmount();
  vi.useRealTimers();
  vi.unstubAllGlobals();
});

describe('SeasonPlanPage', () => {
  it('lists the students to look at with the reason, dates and message, and counts simply', async () => {
    await open();
    expect(view.get('h2').text()).toBe('寒假加課');
    expect(chips()).toEqual(['要看 2', '已核准 1', '略過 1']);
    const text = student(1).text();
    for (const part of ['國二', '數學', '12/19', '應用題列式還要提示', '五月會考', '1/22（五）14:00–16:00', '加入現有班', '您好，測試1號的寒假加課時間']) expect(text).toContain(part);
    expect(buttons(student(1))).toEqual(['核准', '略過']);
    expect(student(3)).toBeUndefined();
    expect(view.text()).not.toMatch(/保留|對照/); // held-back students are the measurement's business, not the director's
    expect((await axe.run(view.element)).violations.map((v) => v.id)).toEqual([]);
  });

  it('approves in place, then copies on click, then takes the parent\'s answer', async () => {
    const writeText = vi.fn(async () => {});
    vi.stubGlobal('navigator', { clipboard: { writeText } });
    await open();
    await press('核准', student(1));
    expect(calls).toEqual([['PUT', '/api/v1/season-plan/decision', { branch_id: 3, season_key: 'winter-2027', student_id: 1, course_id: 10, decision: 'approved', parent_answer: null, slots: row(1).slots }]]);
    expect(chips()).toEqual(['要看 1', '已核准 2', '略過 1']);
    expect(buttons(student(1))).toEqual(['復原', '複製訊息', '家長答應', '家長不要']); // the row stays where it was
    expect(writeText).not.toHaveBeenCalled();
    await press('複製訊息', student(1));
    expect(writeText).toHaveBeenCalledWith('已存的訊息 1');
    expect(buttons(student(1))).toContain('已複製');
    await press('家長答應', student(1));
    expect(calls[1][2]).toMatchObject({ decision: 'approved', parent_answer: 'yes' });
    await student(1).findAll('button').filter((b) => b.text() === '排課')[1].trigger('click');
    expect(view.emitted('navigate')).toEqual([[{ target: 'course-mgmt', intent: 'manual-session', studentId: 1, courseId: 10, date: '2027-01-26', startTime: '10:00', endTime: '12:00' }]]);
  });

  describe('after 家長答應', () => {
    const [first, second] = row(1).slots;
    const done = (slot) => ({ ...slot, booked: true });
    const PULL = '堂數已排滿，會先用最後面的課：3/31、3/24';
    const pull = { open_lessons: 0, book: 'pull', book_via: 'add-session', pulls: [{ date: '2027-03-31', start_time: '18:00' }, { date: '2027-03-24', start_time: '18:00' }] }; // farthest first
    const renew = { open_lessons: 0, book: 'renew', book_via: null };
    const answered = async (over) => {
      read = () => reply(plan([row(1, { decision: 'approved', parent_answer: 'yes', ...over })]));
      await open();
    };
    it.each([
      ['room left', {}, ['復原', '排課', '排課']],
      ['one date booked', { slots: [done(first), second] }, ['復原', '排課']],
      ['full, the last lessons move', pull, ['復原', '排課', '排課']],
      ['nothing left to use', renew, ['復原', '續課']],
      ['nothing left to use, one date booked', { ...renew, slots: [done(first), second] }, ['復原', '續課']],
      ['every date booked', { ...renew, slots: [done(first), done(second)] }, ['復原']],
      ['every date booked on a full course', { ...pull, slots: [done(first), done(second)] }, ['復原']],
      ['the dates are gone', { slots: [] }, ['復原', '排課']],
      ['the dates are gone and nothing is left', { ...renew, slots: [] }, ['復原', '續課']],
    ])('%s', async (_, over, expected) => {
      await answered(over);
      expect(buttons(student(1))).toEqual(expected);
      expect(student(1).text().includes(PULL)).toBe(over.book === 'pull' && expected.includes('排課'));
      expect(student(1).text().match(/已排課/g)?.length ?? 0).toBe((over.slots ?? []).filter((slot) => slot.booked).length);
    });

    it.each([['add-session', 'quick-add'], ['manual-sessions', 'manual-session']])('books through the window the server names: %s', async (book_via, intent) => {
      await answered({ ...pull, book_via });
      await student(1).findAll('button').filter((b) => b.text() === '排課')[1].trigger('click');
      expect(view.emitted('navigate')).toEqual([[{ target: 'course-mgmt', intent, studentId: 1, courseId: 10, date: '2027-01-26', startTime: '10:00', endTime: '12:00' }]]);
    });

    it('never opens a booking window for a course with nothing left, whatever it is sent', async () => {
      await answered({ ...renew, book_via: 'add-session' });
      expect(buttons(student(1))).toEqual(['復原', '續課']);
    });

    it('reads the list again on the way back from a booking', async () => {
      await answered(pull);
      view.unmount();
      await answered({ ...pull, pulls: pull.pulls.slice(1), slots: [done(first), second] });
      expect(fetch).toHaveBeenCalledTimes(2);
      expect(buttons(student(1))).toEqual(['復原', '排課']);
      expect(student(1).text()).toContain('會先用最後面的課：3/24');
    });

    it.each([
      ['another subject', ['英文', '英文'], '英文 3/31、3/24'],
      ['the same subject', ['數學', '數學'], '3/31、3/24'],
      ['both', ['英文', '數學'], '英文 3/31、數學 3/24'],
    ])('names the subject of the lessons used when it is not the row\'s: %s', async (_, subjects, text) => {
      await answered({ ...pull, pulls: pull.pulls.map((lesson, i) => ({ ...lesson, subject: subjects[i] })) });
      expect(student(1).text()).toContain(`會先用最後面的課：${text}`);
    });

    it('leaves the sentence about the lessons used out when other rows already take them all', async () => {
      await answered({ ...pull, pulls: [] });
      expect(student(1).text()).not.toContain('會先用最後面的課');
      expect(buttons(student(1))).toContain('排課');
    });

    it('shows a date that has passed plainly, with nothing to press', async () => {
      const past = { ...first, date: '2026-01-20' };
      await answered({ ...pull, slots: [past, second] });
      expect(student(1).text()).toContain('1/20');
      expect(buttons(student(1))).toEqual(['復原', '排課']);
      view.unmount();
      await answered({ ...renew, slots: [past, done(second)] });
      expect(buttons(student(1))).toEqual(['復原']);
    });

    it('opens the existing 續課 window of that student and course, and saves nothing by itself', async () => {
      await answered(renew);
      await press('續課', student(1));
      expect(view.emitted('navigate')).toEqual([[{ target: 'students', intent: 'purchase', studentId: 1, courseId: 10 }]]);
      expect(calls).toEqual([]);
    });

    it('offers no booking before the parent has answered', async () => {
      await answered({ ...pull, parent_answer: null });
      expect(buttons(student(1))).toEqual(['復原', '複製訊息', '家長答應', '家長不要']);
      expect(student(1).text()).not.toContain('堂數已排滿');
    });
  });

  it.each([
    ['排課', {}],
    ['續課', { book: 'renew', book_via: null }],
  ])('opens %s only once 家長答應 is stored', async (name, over) => {
    let answer;
    save = () => new Promise((done) => { answer = done; });
    read = () => reply(plan([row(1, { decision: 'approved', ...over })]));
    await open();
    await press('家長答應', student(1));
    const shut = student(1).findAll('button').filter((b) => b.text() === name).map((b) => b.element.disabled);
    answer(reply({ decision: 'approved', parent_answer: 'yes' }));
    await flushPromises();
    expect(shut.length && shut.every(Boolean)).toBe(true);
    await press(name, student(1));
    expect(view.emitted('navigate')).toHaveLength(1);
  });

  it('steps back one step at a time', async () => {
    await open();
    await press('核准', student(1));
    await press('家長不要', student(1));
    expect(buttons(student(1))).toEqual(['復原']);
    await press('復原', student(1));
    expect(calls.at(-1)[2]).toMatchObject({ decision: 'approved', parent_answer: null });
    await press('復原', student(1));
    expect(calls.at(-1)[2]).toMatchObject({ decision: null, parent_answer: null });
    await press('略過', student(1));
    expect(buttons(student(1))).toEqual(['復原']);
  });

  it('shows the decision at once and puts it back, with the reason, when it was not saved', async () => {
    let answer;
    save = () => new Promise((done) => { answer = done; });
    await open();
    await press('核准', student(1));
    expect(chips()[1]).toBe('已核准 2');
    for (const name of ['複製訊息', '家長答應']) expect(student(1).findAll('button').find((b) => b.text() === name).attributes('disabled')).toBeDefined(); // nothing to copy until it is stored
    answer(reply({ message: '這門課剛剛結束了。' }, 409));
    await flushPromises();
    expect(chips()).toEqual(['要看 2', '已核准 1', '略過 1']);
    expect(buttons(student(1))).toEqual(['核准', '略過']);
    expect(student(1).get('[role="alert"]').text()).toBe('這門課剛剛結束了。');
    save = () => { throw new TypeError('Failed to fetch'); };
    await press('核准', student(1));
    expect(student(1).get('[role="alert"]').text()).toBe('沒有存到，請再按一次。');
  });

  it.each([[422, '沒有日期，不能核准。'], [503, '其他人正在儲存，請再試一次。']])('shows the server\'s words on %s', async (status, message) => {
    save = () => reply({ message }, status);
    await open();
    await press('核准', student(1));
    expect(student(1).get('[role="alert"]').text()).toBe(message);
    expect(buttons(student(1))).toEqual(['核准', '略過']);
  });

  it('puts the fresh dates and message on the row, still undecided, when the shown ones were taken', async () => {
    const fresh = row(1, { slots: [{ date: '2027-01-28', start_time: '18:00', end_time: '20:00', shared: false, booked: false }], message: '新的訊息' });
    save = () => reply({ message: '有時段剛被排走，沒有儲存。請看新的日期再決定。', item: fresh }, 409);
    await open();
    await press('核准', student(1));
    expect(chips()[0]).toBe('要看 2');
    expect(student(1).get('[role="alert"]').text()).toBe('有時段剛被排走，沒有儲存。請看新的日期再決定。');
    expect(student(1).text()).toContain('1/28（四）18:00–20:00');
    expect(student(1).text()).toContain('新的訊息');
    expect(student(1).text()).not.toContain('1/22');
    save = (body) => reply({ ...body, message: '新的訊息' });
    await press('核准', student(1));
    expect(calls.at(-1)[2].slots).toEqual(fresh.slots);
    expect(student(1).find('[role="alert"]').exists()).toBe(false);
  });

  it('offers only 復原 on an approved row whose dates are all taken', async () => {
    read = () => reply(plan([row(3, { decision: 'approved', slots: [] })]));
    await open();
    expect(student(3).text()).toContain('這些時間都被排走了');
    expect(student(3).text()).not.toContain('您好');
    expect(buttons(student(3))).toEqual(['復原']);
  });

  it('keeps students who only lose a lesson to the closure in their own filter', async () => {
    read = () => reply(plan([row(1, { only_closure: true }), row(2), row(5, { only_closure: true, decision: 'approved' })]));
    await open();
    expect(chips()).toEqual(['要看 1', '已核准 1', '略過 0', '過年停課 1']);
    expect(student(1)).toBeUndefined();
    await press('過年停課 1');
    expect(buttons(student(1))).toEqual(['核准', '略過']);
  });

  it('shows no date beside a reason that has none', async () => {
    read = () => reply(plan([row(1, { reasons: [{ kind: 'exam', text: '接下來要考會考', on: null }] })]));
    await open();
    expect(student(1).find('ul li').text()).toBe('接下來要考會考');
  });

  it('says so when the browser did not copy', async () => {
    vi.stubGlobal('navigator', { clipboard: { writeText: async () => { throw new Error('denied'); } } });
    await open();
    await press('核准', student(1));
    await press('複製訊息', student(1));
    expect(student(1).get('[role="alert"]').text()).toContain('沒有複製');
    expect(buttons(student(1))).toContain('複製訊息');
  });

  it('opens on the approved ones when nothing is left to look at', async () => {
    read = () => reply(plan([row(3, { decision: 'approved' })]));
    await open();
    expect(student(3)).toBeDefined();
    await press('要看 0');
    expect(view.text()).toContain('都看完了');
  });

  it('has a loading, an empty, a closed and an error state', async () => {
    read = () => new Promise(() => {});
    await open();
    expect(view.find('[aria-busy="true"]').exists()).toBe(true);
    view.unmount();
    read = () => reply(plan([]));
    await open();
    expect(view.text()).toContain('目前沒有要加課的學生');
    view.unmount();
    read = () => reply({ enabled: false });
    await open();
    expect(view.text()).toContain('這間分校還沒有開放');
    view.unmount();
    read = () => reply({}, 500);
    await open();
    expect(view.get('[role="alert"]').text()).toContain('名單沒有載入');
    read = () => reply(plan([row(1)]));
    await press('再試一次');
    expect(student(1)).toBeDefined();
  });

  it('never shows one campus\'s students under another, and saves to the campus the row came from', async () => {
    let late;
    read = (url) => (url.endsWith('=3') ? new Promise((done) => { late = () => done(reply(plan([row(1)]))); }) : reply(plan([row(2)])));
    await open();
    await view.setProps({ branchId: 4 });
    await flushPromises();
    late();
    await flushPromises();
    expect(student(1)).toBeUndefined();
    await press('核准', student(2));
    expect(calls[0][2].branch_id).toBe(4);
  });
});

describe('SeasonPlanCard on 今日工作台', () => {
  beforeEach(() => { read = () => reply(summary({ open: 2, approved: 1 })); });

  it('reads the summary alone, shows the counts and opens the page', async () => {
    await open(SeasonPlanCard);
    expect(fetch.mock.calls.map(([url]) => url)).toEqual(['/api/v1/season-plan?branch_id=3&summary=1']);
    expect(view.text().replace(/\s+/g, '')).toBe('寒假加課要看2・已核准1');
    await view.get('button').trigger('click');
    expect(view.emitted('open')).toHaveLength(1);
  });

  it.each([
    ['the campus is not switched on', () => reply({ enabled: false })],
    ['there is nobody to act on', () => reply(summary({}))],
    ['the list cannot be read', () => reply({}, 500)],
    ['the server does not know the feature', () => reply({ data: [] })],
  ])('is not there at all when %s', async (_, answer) => {
    read = answer;
    await open(SeasonPlanCard);
    expect(view.find('button').exists()).toBe(false);
    expect(view.text()).toBe('');
  });

  it('sits among the home page cards and sends the director to the page', async () => {
    read = (url) => (url.includes('/season-plan') ? reply(summary({ open: 2 })) : reply({}, 404));
    await open(DirectorHomeCards, { getToken: () => 'fixture' });
    await view.get('[data-testid="season-plan-card"]').trigger('click');
    expect(view.emitted('navigate')).toEqual([[{ target: 'season-plan' }]]);
  });

  it('reads again when the home page refreshes', async () => {
    await open(SeasonPlanCard);
    read = () => reply(summary({ approved: 1, closure_only: 4 }));
    await view.setProps({ refreshing: true });
    await flushPromises();
    expect(view.text().replace(/\s+/g, '')).toBe('寒假加課要看0・已核准1');
  });

  it('waits for a decision still being saved, so it never shows the old numbers', async () => {
    let answer;
    save = () => new Promise((done) => { answer = done; });
    read = () => reply(plan([row(1)]));
    await open();
    await press('核准', student(1));
    view.unmount();
    fetch.mockClear();
    await open(SeasonPlanCard);
    expect(fetch).not.toHaveBeenCalled();
    read = () => reply(summary({ approved: 1 }));
    answer(reply({ decision: 'approved', parent_answer: null }));
    await flushPromises();
    expect(view.text().replace(/\s+/g, '')).toContain('要看0・已核准1');
  });
});

it('is not listed in the feature map while only some campuses have it', () => {
  expect(getRoleFeatureMap('director').allItems.some((item) => item.page === 'season-plan')).toBe(false);
});
