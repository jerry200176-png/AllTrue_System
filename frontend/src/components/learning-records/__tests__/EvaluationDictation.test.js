import { afterEach, beforeEach, describe, it, expect, vi } from 'vitest';
import { DOMWrapper, flushPromises, mount } from '@vue/test-utils';
import EvaluationDictation from '../EvaluationDictation.vue';
import LearningRecordsPage from '../../../pages/LearningRecordsPage.vue';

vi.mock('../../../supabase', () => ({ supabase: { auth: { getSession: vi.fn(async () => ({ data: { session: { access_token: 'fixture-token' } } })) } } }));

afterEach(() => vi.unstubAllGlobals());

// A browser that can hear Mandarin on the device, unless a test says otherwise.
let made;
let answer;
class OnDevice {
  static available = vi.fn(async () => answer);
  static install = vi.fn();
  constructor() { made.push(this); }
  start = vi.fn();
  stop = vi.fn();
  abort = vi.fn();
}
OnDevice.prototype.processLocally = false;
const heard = text => ({ resultIndex: 0, results: [Object.assign([{ transcript: text }], { isFinal: true })] });
// The one kind of browser that is asked: Chrome on a computer.
const CHROME = { userAgentData: { mobile: false, platform: 'Windows', brands: [{ brand: 'Google Chrome' }] } };
async function open(Recognition = OnDevice, props = {}, browser = CHROME) {
  made = [];
  vi.stubGlobal('navigator', browser);
  if (Recognition) vi.stubGlobal('SpeechRecognition', Recognition);
  const w = mount(EvaluationDictation, { props });
  await flushPromises();
  return { w, listen: () => w.find('[data-testid="lr-dictation-listen"]'), fill: () => w.find('[data-testid="lr-dictation-fill"]') };
}

describe('EvaluationDictation', () => {
  beforeEach(() => { answer = 'available'; vi.clearAllMocks(); });

  it('sends the sorted fields up and keeps what matched no field for the teacher', async () => {
    const w = mount(EvaluationDictation);
    expect(w.find('[data-testid="lr-dictation-listen"]').exists()).toBe(false); // this browser cannot listen: typing or the keyboard mic still works
    expect(w.find('[data-testid="lr-dictation-fill"]').attributes('disabled')).toBeDefined();

    await w.find('textarea').setValue('他今天有點累，授課進度 多項式乘法，上課狀況普通');
    await w.find('[data-testid="lr-dictation-fill"]').trigger('click');

    expect(w.emitted('fill')).toEqual([[{ Progress: '多項式乘法', Performance: 'average' }]]);
    expect(w.find('textarea').element.value).toBe('他今天有點累');
    expect(w.find('[data-testid="lr-dictation-status"]').text()).toContain('已填 2 格');
  });

  it('fills nothing when no label was said', async () => {
    const w = mount(EvaluationDictation);
    await w.find('textarea').setValue('他今天有點累');
    await w.find('[data-testid="lr-dictation-fill"]').trigger('click');
    expect(w.emitted('fill')).toBeUndefined();
    expect(w.find('[data-testid="lr-dictation-status"]').text()).toContain('沒對到格子');
  });

  it('listens only on the device and adds what was heard to the box', async () => {
    const { w, listen } = await open();
    expect(OnDevice.available).toHaveBeenCalledWith({ langs: ['zh-TW'], processLocally: true });
    expect(made).toHaveLength(0);
    await listen().trigger('click');
    expect(made[0]).toMatchObject({ lang: 'zh-TW', processLocally: true });
    expect(made[0].start).toHaveBeenCalledTimes(1);
    made[0].onresult(heard('授課進度 配方法'));
    await w.vm.$nextTick();
    expect(w.find('textarea').element.value).toBe('授課進度 配方法，');
  });

  it.each(['downloadable', 'downloading', 'unavailable', undefined])('has no microphone button and downloads nothing when the browser answers %s', async (said) => {
    answer = said;
    const { listen } = await open();
    expect(listen().exists()).toBe(false);
    expect(OnDevice.install).not.toHaveBeenCalled();
  });

  it('has no microphone button where on-device listening cannot be confirmed', async () => {
    const onlyThroughServer = class {};
    const cannotPromise = class { static available = async () => 'available'; }; // no processLocally to set
    const refuses = class { static available = async () => { throw new Error('no'); }; };
    refuses.prototype.processLocally = false;
    for (const Recognition of [onlyThroughServer, cannotPromise, refuses]) {
      expect((await open(Recognition)).listen().exists()).toBe(false);
    }
  });

  // HB#394: asking crashed the whole tab in Samsung Internet, so its teachers could not open an evaluation at all.
  it.each([
    ['Samsung Internet on a phone', { userAgentData: { mobile: true, platform: 'Android', brands: [{ brand: 'Chromium' }, { brand: 'Samsung Internet' }] } }],
    ['Samsung Internet on a tablet or showing the desktop site', { userAgentData: { mobile: false, platform: 'Linux', brands: [{ brand: 'Chromium' }, { brand: 'Samsung Internet' }] } }],
    ['Chrome on an Android tablet', { userAgentData: { mobile: false, platform: 'Android', brands: [{ brand: 'Google Chrome' }] } }],
    ['a browser that does not say what it is', {}],
    ['a test browser', { ...CHROME, webdriver: true }],
  ])('never asks %s, and the box still works by typing', async (_name, browser) => {
    const { w, listen, fill } = await open(OnDevice, {}, browser);
    expect(OnDevice.available).not.toHaveBeenCalled();
    expect(listen().exists()).toBe(false);
    await w.find('textarea').setValue('授課進度 配方法');
    await fill().trigger('click');
    expect(w.emitted('fill')).toEqual([[{ Progress: '配方法' }]]);
  });

  it('waits for the last words before it fills the form', async () => {
    const { w, listen, fill } = await open();
    await listen().trigger('click');
    made[0].onresult(heard('授課進度 配方法'));
    await w.vm.$nextTick();
    await fill().trigger('click');
    expect(made[0].stop).toHaveBeenCalledTimes(1);
    expect(w.emitted('fill')).toBeUndefined();
    expect(fill().attributes('disabled')).toBeDefined();
    made[0].onresult(heard('卡在 負號'));
    made[0].onend();
    await w.vm.$nextTick();
    expect(w.emitted('fill')).toEqual([[{ Progress: '配方法', StuckPoints: '負號' }]]);
    expect(w.find('textarea').element.value).toBe('');
  });

  it('also waits when the teacher pressed stop first', async () => {
    const { w, listen, fill } = await open();
    await listen().trigger('click');
    await listen().trigger('click');
    await fill().trigger('click');
    made[0].onresult(heard('授課進度 配方法'));
    made[0].onend();
    expect(w.emitted('fill')).toEqual([[{ Progress: '配方法' }]]);
  });

  it('keeps what does not fit under the typed text', async () => {
    const { w, fill } = await open(null, { form: { StuckPoints: '字'.repeat(1999) } });
    await w.find('textarea').setValue('卡在 負號');
    await fill().trigger('click');
    expect(w.emitted('fill')).toBeUndefined();
    expect(w.find('textarea').element.value).toBe('卡在 負號');
  });

  it('shows a changed score or choice and waits for the teacher to confirm it', async () => {
    const form = { QuizScore: '70', Performance: 'good', HomeworkStatus: 'completed', Progress: '已打的字' };
    const w = mount(EvaluationDictation, { props: { form } });
    await w.find('textarea').setValue('上次作業已完成，週考 85 分，授課進度 配方法，上課狀況普通');
    await w.find('[data-testid="lr-dictation-fill"]').trigger('click');

    expect(w.emitted('fill')).toEqual([[{ HomeworkStatus: 'completed', Progress: '配方法' }]]);
    expect(w.find('[data-testid="lr-dictation-change"]').text()).toContain('週考成績 70 → 85、上課狀況 良好 → 普通');

    await w.find('[data-testid="lr-dictation-confirm"]').trigger('click');
    expect(w.emitted('fill')[1]).toEqual([{ QuizScore: '85', Performance: 'average' }]);
    expect(w.find('[data-testid="lr-dictation-change"]').exists()).toBe(false);
  });

  it('stops listening and drops a late result when it goes away', async () => {
    const { w, listen, fill } = await open();
    await listen().trigger('click');
    await fill().trigger('click');
    w.unmount();
    expect(made[0].abort).toHaveBeenCalledTimes(1);
    expect([made[0].onresult, made[0].onend]).toEqual([null, null]);
  });
});

describe('EvaluationDictation on the evaluation page', () => {
  let page;
  afterEach(() => { page?.unmount(); vi.useRealTimers(); localStorage.clear(); document.body.innerHTML = ''; });

  it('clears the box and saves nothing to the first student\'s draft when a director picks another student', async () => {
    localStorage.clear();
    window.innerWidth = 1440;
    const lesson = { id: 1501, student_class_id: 10, student_id: 1, student_name: '測試學生甲', subject: '數學', session_date: '2026-11-01', start_time: '10:00', end_time: '11:00', status: 'attended' };
    vi.stubGlobal('fetch', vi.fn(async url => {
      const u = String(url);
      const data = u.includes('/class-sessions') ? [lesson]
        : u.includes('/students?') ? [{ id: 1, name: '測試學生甲' }, { id: 2, name: '測試學生乙' }] : [];
      return new Response(JSON.stringify({ data, current_page: 1, last_page: 1, total: data.length }), { status: 200, headers: { 'Content-Type': 'application/json' } });
    }));
    page = mount(LearningRecordsPage, {
      props: { branchId: 1, userRole: 'director', userId: 9001, targetSession: { classSessionId: 1501, sessionDate: '2026-11-01', branchId: 1 } },
      attachTo: document.body,
    });
    await flushPromises(); await flushPromises();
    const body = new DOMWrapper(document.body);
    const box = () => body.get('#lr-editor-dictation');
    const drafts = () => Object.keys(localStorage).filter(k => k.startsWith('lr_draft_')).map(k => localStorage.getItem(k)).join();
    const say = async text => { await box().setValue(text); await body.get('[data-testid="lr-dictation-fill"]').trigger('click'); };

    vi.useFakeTimers();
    await say('授課進度 甲的進度');
    vi.advanceTimersByTime(2000);
    expect(drafts()).toContain('甲的進度'); // the draft of the lesson that was opened

    await say('授課進度 還沒存的字');
    await box().setValue('甲的話還沒填');
    page.findAllComponents({ name: 'SearchableSelect' }).find(c => c.props('placeholder').includes('學生')).vm.$emit('update:modelValue', 2);
    await page.vm.$nextTick(); await page.vm.$nextTick();
    expect(box().element.value).toBe('');
    vi.advanceTimersByTime(2000);
    await say('授課進度 乙的進度');
    vi.advanceTimersByTime(2000);
    expect(drafts()).toContain('甲的進度');
    expect(drafts()).not.toContain('還沒存的字');
    expect(drafts()).not.toContain('乙的進度');
  });
});
