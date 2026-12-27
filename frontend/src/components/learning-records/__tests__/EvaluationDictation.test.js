import { afterEach, describe, it, expect, vi } from 'vitest';
import { DOMWrapper, flushPromises, mount } from '@vue/test-utils';
import EvaluationDictation from '../EvaluationDictation.vue';
import LearningRecordsPage from '../../../pages/LearningRecordsPage.vue';

vi.mock('../../../supabase', () => ({ supabase: { auth: { getSession: vi.fn(async () => ({ data: { session: { access_token: 'fixture-token' } } })) } } }));

afterEach(() => vi.unstubAllGlobals());

describe('EvaluationDictation', () => {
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

  it('adds what the browser heard to the box', async () => {
    let heard;
    vi.stubGlobal('SpeechRecognition', class { start() { heard = this; } stop() { this.onend(); } abort() {} });
    const w = mount(EvaluationDictation);
    await w.find('[data-testid="lr-dictation-listen"]').trigger('click');
    expect(heard.lang).toBe('zh-TW');
    heard.onresult({ resultIndex: 0, results: [Object.assign([{ transcript: '授課進度 配方法' }], { isFinal: true })] });
    await w.vm.$nextTick();
    expect(w.find('textarea').element.value).toBe('授課進度 配方法，');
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
    let heard;
    const abort = vi.fn();
    vi.stubGlobal('SpeechRecognition', class { start() { heard = this; } stop() {} abort() { abort(); } });
    const w = mount(EvaluationDictation);
    await w.find('[data-testid="lr-dictation-listen"]').trigger('click');
    w.unmount();
    expect(abort).toHaveBeenCalledTimes(1);
    expect(heard.onresult).toBeNull();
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
