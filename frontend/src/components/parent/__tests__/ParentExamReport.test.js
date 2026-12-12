import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { flushPromises, mount } from '@vue/test-utils';

vi.mock('../../../api', () => ({ getParentExamReportable: vi.fn(), reportParentExamScore: vi.fn() }));
import { getParentExamReportable, reportParentExamScore } from '../../../api';
import ParentExamReport from '../ParentExamReport.vue';

const empty = { score: null, is_absent: false, source: null, needs_check: false, pending_score: null, pending_is_absent: false, pending_source: null };
const rounds = (math) => ({ data: [{ id: 7, title: '八上第二次段考', exam_date: '2026-12-01', subjects: [{ id: 31, name: '數學', max_score: 100, ...empty, ...math }] }] });

let wrapper;
const mountIt = async () => {
  wrapper = mount(ParentExamReport, { props: { token: 'tok-a' }, attachTo: document.body });
  await flushPromises();
  return wrapper;
};
const button = (text) => wrapper.findAll('button').find((b) => b.text() === text);

beforeEach(() => { getParentExamReportable.mockReset(); reportParentExamScore.mockReset(); });
afterEach(() => { wrapper?.unmount(); document.body.innerHTML = ''; });

describe('ParentExamReport', () => {
  it('a student fills in 72: sends it once, shows it back, and tells the parent card to reload', async () => {
    getParentExamReportable.mockResolvedValueOnce(rounds()).mockResolvedValue(rounds({ score: 72, source: 'student' }));
    reportParentExamScore.mockResolvedValue({ status: 'created', message: '已送出，老師會收到通知。' });
    await mountIt();
    await button('填分數').trigger('click');
    expect(button('送出').attributes('disabled')).toBeDefined();
    await button('我是學生').trigger('click');
    await wrapper.find('input[type=number]').setValue('72');
    await wrapper.find('form').trigger('submit');
    await flushPromises();
    expect(reportParentExamScore).toHaveBeenCalledWith('tok-a', 7, { exam_round_subject_id: 31, score: 72, is_absent: false, reporter: 'student' });
    expect(wrapper.find('[data-testid=exam-report-done]').text()).toBe('數學：已送出，老師會收到通知。');
    expect(wrapper.find('[data-testid=exam-report-subject]').text()).toContain('72（學生填）');
    expect(wrapper.emitted('saved')).toHaveLength(1);
    expect(document.activeElement.getAttribute('aria-label')).toBe('更正 數學'); // focus goes back to the row
  });

  it('缺考 is sent without a score, never as 0', async () => {
    getParentExamReportable.mockResolvedValue(rounds());
    reportParentExamScore.mockResolvedValue({ message: 'ok' });
    await mountIt();
    await button('填分數').trigger('click');
    await wrapper.find('input[type=checkbox]').setValue(true);
    await wrapper.find('form').trigger('submit');
    expect(reportParentExamScore.mock.calls[0][2]).toMatchObject({ score: null, is_absent: true, reporter: 'parent' });
  });

  it('two different numbers are both shown', async () => {
    getParentExamReportable.mockResolvedValue(rounds({ score: 72, source: 'student', needs_check: true, pending_score: 75, pending_source: 'parent' }));
    await mountIt();
    expect(wrapper.find('[data-testid=exam-report-subject]').text()).toContain('72（學生填）');
    expect(wrapper.find('[data-testid=exam-report-check]').text()).toContain('75（家長填）');
  });

  it('a subject the teacher already entered says so, without a number and without a button', async () => {
    getParentExamReportable.mockResolvedValue(rounds({ staff_entered: true }));
    await mountIt();
    expect(wrapper.find('[data-testid=exam-report-staff]').text()).toBe('老師已登記，之後公布');
    expect(button('填分數')).toBeUndefined();
  });

  it('an empty score is never sent, not even as 0', async () => {
    getParentExamReportable.mockResolvedValue(rounds());
    await mountIt();
    await button('填分數').trigger('click');
    await wrapper.find('form').trigger('submit');
    expect(reportParentExamScore).not.toHaveBeenCalled();
  });

  it('a save that finishes after the child was switched changes nothing on the new child\'s card', async () => {
    getParentExamReportable.mockResolvedValue(rounds());
    let finish;
    reportParentExamScore.mockReturnValue(new Promise((r) => { finish = r; }));
    await mountIt();
    await button('填分數').trigger('click');
    await wrapper.find('input[type=number]').setValue('72');
    await wrapper.find('form').trigger('submit');
    await wrapper.setProps({ token: 'tok-b' });
    finish({ message: '已送出。' });
    await flushPromises();
    expect(reportParentExamScore.mock.calls[0][0]).toBe('tok-a');
    expect(wrapper.find('[data-testid=exam-report-done]').text()).toBe('');
    expect(wrapper.emitted('saved')).toBeUndefined();
  });

  it('a refused score keeps the form open and says why', async () => {
    getParentExamReportable.mockResolvedValue(rounds());
    reportParentExamScore.mockRejectedValue(new Error('分數超出這一科的範圍'));
    await mountIt();
    await button('填分數').trigger('click');
    await wrapper.find('input[type=number]').setValue('720');
    await wrapper.find('form').trigger('submit');
    await flushPromises();
    expect(wrapper.find('[role=alert]').text()).toBe('分數超出這一科的範圍');
    expect(wrapper.find('input[type=number]').element.value).toBe('720');
  });

  it('shows nothing when there is no exam to fill in, or the request fails', async () => {
    getParentExamReportable.mockResolvedValue({ data: [] });
    expect((await mountIt()).find('[data-testid=parent-exam-report]').exists()).toBe(false);
    wrapper.unmount();
    getParentExamReportable.mockRejectedValue(new Error('x'));
    expect((await mountIt()).find('[data-testid=parent-exam-report]').exists()).toBe(false);
  });
});
