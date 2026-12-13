import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { flushPromises, mount } from '@vue/test-utils';
import axe from 'axe-core';

vi.hoisted(() => vi.stubEnv('VITE_PARENT_STUDY_ASSISTANT', 'true'));
vi.mock('../../../lib/sessionDates', () => ({ ymdInTaipei: () => '2026-12-13' }));
vi.mock('../../../api', () => ({ getParentStudyTasks: vi.fn() }));
import { getParentStudyTasks } from '../../../api';
import ParentStudyWeek from '../ParentStudyWeek.vue';
import '../ParentStudyAnswer.vue';

const row = (title, due = '2026-12-13') => ({ id: 1, title, due_date: due, kind: 'homework', done_at: null, minutes: null });
const week = { week_start: '2026-12-07', week_end: '2026-12-13', data: [row('習作')], has_more: false };
let wrapper;
beforeEach(async () => {
  getParentStudyTasks.mockReset().mockResolvedValue(week);
  wrapper = mount(ParentStudyWeek, { props: { token: 'current' }, attachTo: document.body });
  await flushPromises();
  await vi.waitFor(() => expect(wrapper.find('details').exists()).toBe(true));
  wrapper.get('details').element.open = true;
});
afterEach(() => {
  wrapper?.unmount();
  document.body.innerHTML = '';
  vi.useRealTimers();
});
const answer = () => wrapper.get('[data-testid="study-answer"]').text();
async function ask(text) {
  await wrapper.get('input').setValue(text);
  await wrapper.get('form').trigger('submit');
  await flushPromises();
}

describe('opt-in parent study questions', () => {
  it('offers one known action for today, with no second read or model request', async () => {
    const details = wrapper.get('details').element;
    details.open = false;
    const summary = wrapper.get('summary');
    expect(summary.text()).toContain('還有 1 項未完成');
    summary.element.click();
    await flushPromises();
    expect(details.open).toBe(true);
    expect(answer()).toBe('習作。');
    expect(getParentStudyTasks).toHaveBeenCalledTimes(1);
    expect(wrapper.findAll('summary')).toHaveLength(1);
    getParentStudyTasks.mockResolvedValueOnce({ ...week, data: [{ ...row('已完成'), done_at: '2026-12-13' }] });
    await ask('已經完成幾項');
    expect(answer()).toContain('已完成 1 項');
    expect(summary.text()).toBe('問讀書進度');
    expect(getParentStudyTasks).toHaveBeenCalledTimes(2);
  });

  it('rechecks the current child on every question and keeps the original list in sync', async () => {
    await ask('這週有哪些作業沒做');
    expect(getParentStudyTasks).toHaveBeenCalledTimes(2);
    expect(answer()).toContain('習作');
    getParentStudyTasks.mockResolvedValueOnce({ week_start: '2026-11-30', data: [row('上週訂正', '2026-12-06')] });
    await ask('那上週呢？');
    expect(getParentStudyTasks).toHaveBeenLastCalledWith('current', '2026-11-30');
    expect(answer()).toContain('上週訂正');
    expect(wrapper.get('[data-testid="study-days"]').text()).toContain('上週訂正');
    expect(wrapper.get('input').element.value).toBe('');
    expect((await axe.run(wrapper.element)).violations.map((v) => v.id)).toEqual([]);
  });

  it('never sends the question, assumes a different child, or acts on a request for changes', async () => {
    await ask('妹妹這週有幾個作業');
    expect(answer()).toContain('切換孩子');
    await ask('幫我請假');
    expect(answer()).toContain('沒有送出');
    expect(getParentStudyTasks).toHaveBeenCalledTimes(1);
    expect(getParentStudyTasks.mock.calls[0]).toEqual(['current', '2026-12-07']);
  });

  it('forgets the previous turn on child change and discards the former reply', async () => {
    let finish;
    getParentStudyTasks.mockImplementationOnce(() => new Promise((resolve) => { finish = resolve; }));
    await ask('這週有哪些作業沒做');
    expect(answer()).toContain('正在確認');
    getParentStudyTasks.mockResolvedValueOnce({ ...week, data: [row('新孩子')] });
    await wrapper.setProps({ token: 'sibling' });
    await flushPromises();
    finish({ ...week, data: [row('舊孩子')] });
    await flushPromises();
    expect(wrapper.text()).not.toContain('舊孩子');
    expect(wrapper.text()).toContain('新孩子');
    expect(wrapper.get('details').element.open).toBe(false);
    wrapper.get('details').element.open = true;
    await ask('上週呢');
    expect(answer()).toContain('想看');
    expect(getParentStudyTasks).toHaveBeenCalledTimes(3);
  });

  it('never presents a partial page as all done', async () => {
    getParentStudyTasks.mockResolvedValueOnce({ ...week, has_more: true, data: [{ ...row('第一項'), done_at: '2026-12-12' }] });
    await ask('這週進度');
    expect(answer()).toContain('不完整');
    expect(wrapper.get('summary').text()).toBe('問讀書進度');
    expect(wrapper.text()).not.toContain('都完成');
    expect(wrapper.text()).toContain('只列出前 1 項');
  });

  it('clears an expired session and keeps the ordinary retry button working', async () => {
    getParentStudyTasks.mockRejectedValueOnce(Object.assign(new Error('private'), { status: 401 }));
    await ask('這週讀書進度');
    expect(wrapper.text()).toContain('請重新登入');
    expect(answer()).toBe('');
    expect(wrapper.text()).not.toContain('習作');
    await wrapper.get('[data-testid="study-retry"]').trigger('click');
    await flushPromises();
    expect(wrapper.text()).toContain('習作');
    await ask('上週呢');
    expect(answer()).toContain('想看');
  });

  it('confirms the meaning of a completion day before a read, scoped to the current child', async () => {
    await ask('今天完成幾項？');
    expect(answer()).toContain('12/13 到期');
    expect(wrapper.get('[data-testid="study-answer"] button').text()).toContain('12/13 到期');
    expect(getParentStudyTasks).toHaveBeenCalledTimes(1);
    getParentStudyTasks.mockResolvedValueOnce({ ...week, data: [
      { ...row('昨天到期今天補完', '2026-12-12'), done_at: '2026-12-13' },
      { ...row('提前完成'), id: 2, done_at: '2026-12-10' },
    ] });
    await wrapper.get('[data-testid="study-answer"] button').trigger('click');
    await flushPromises();
    expect(wrapper.find('[data-testid="study-answer"] button').exists()).toBe(false);
    expect(getParentStudyTasks).toHaveBeenCalledTimes(2);
    expect(answer()).toContain('12/13 到期');
    expect(answer()).toContain('提前完成');
    expect(answer()).not.toContain('今天補完');
    await ask('昨天完成幾項');
    await wrapper.setProps({ token: 'other-child' });
    await flushPromises();
    await ask('好');
    expect(getParentStudyTasks).toHaveBeenCalledTimes(3);
    expect(answer()).not.toContain('提前完成');
  });

  it('accepts a text confirmation for a due period and expires the choice', async () => {
    await ask('今天完成了哪些？');
    await ask('好');
    expect(answer()).toContain('12/13 到期');
    expect(getParentStudyTasks).toHaveBeenCalledTimes(2);
    vi.useFakeTimers({ toFake: ['setTimeout', 'clearTimeout'] });
    await ask('今天完成了哪些？');
    await vi.advanceTimersByTimeAsync(300_001);
    expect(wrapper.find('[data-testid="study-answer"] button').exists()).toBe(false);
    await ask('好');
    expect(getParentStudyTasks).toHaveBeenCalledTimes(2);
  });

  it('waits for a missing date and does not reuse context after an unsupported scope', async () => {
    await ask('還剩幾項功課沒做？');
    expect(answer()).toContain('哪一天');
    expect(getParentStudyTasks).toHaveBeenCalledTimes(1);
    await ask('今天');
    expect(answer()).toContain('習作');
    expect(getParentStudyTasks).toHaveBeenCalledTimes(2);
    await ask('換妹妹呢');
    await ask('那上週呢');
    expect(getParentStudyTasks).toHaveBeenCalledTimes(2);
    expect(answer()).toContain('想看');
  });

  it('forgets on manual week changes and closes questions', async () => {
    await ask('這週進度');
    getParentStudyTasks.mockResolvedValueOnce({ data: [], week_start: '2026-11-30' });
    await wrapper.get('[data-testid="week-prev"]').trigger('click');
    await flushPromises();
    expect(wrapper.get('details').element.open).toBe(false);
    expect(answer()).toBe('');
    expect(wrapper.text()).not.toContain('習作');
  });

  it('expires after five minutes without persisting a transcript', async () => {
    vi.useFakeTimers({ toFake: ['setTimeout', 'clearTimeout'] });
    await ask('本週進度');
    expect(answer()).toContain('完成 0 項');
    await vi.advanceTimersByTimeAsync(300_001);
    expect(answer()).toBe('');
    await ask('上週呢');
    expect(answer()).toContain('想看');
  });
});
