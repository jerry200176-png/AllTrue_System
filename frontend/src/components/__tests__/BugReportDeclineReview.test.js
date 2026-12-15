import { afterEach, describe, expect, it, vi } from 'vitest';
import { flushPromises, mount } from '@vue/test-utils';
import Review from '../BugReportLoggedReview.vue';
import { getLoggedReview, approveLoggedReview } from '../../lib/bugReportsApi';

vi.mock('../../lib/bugReportsApi', () => ({ getLoggedReview: vi.fn(), approveLoggedReview: vi.fn() }));
const draft = { request_id: 'request-1', commit_sha: 'a'.repeat(40), public_reply: '這項建議暫時不採用。' };
let wrapper;
async function open(data = draft, selfFiled = false) {
  getLoggedReview.mockResolvedValueOnce(data);
  wrapper = mount(Review, { props: { bugId: 12, selfFiled }, attachTo: document.body });
  await flushPromises();
  return wrapper;
}
const main = () => wrapper.get('form');
const dialog = action => document.querySelector(`[data-testid="confirm-dialog-${action}"]`);
async function submit() {
  await main().get('input').setValue('founder-go-test-6159');
  await main().trigger('submit');
  await flushPromises();
}
afterEach(() => {
  wrapper?.unmount();
  document.body.innerHTML = '';
  vi.resetAllMocks();
});

describe('pending in-app review', () => {
  it('shows the original answer and only requests a change of disposition', async () => {
    const { public_reply, ...ids } = draft;
    const w = await open({ ...ids, existing_answer: '從日誌選學生，再按下載。', answer_review_proof: 'reviewed-answer' });
    expect(main().attributes('aria-label')).toBe('核准標記為已回答');
    expect(w.text()).toContain('從日誌選學生');
    expect(w.text()).not.toContain(public_reply);
    approveLoggedReview.mockResolvedValueOnce({ request_id: ids.request_id, status: 'approved' });
    await submit();
    expect(document.body.textContent).toContain('不會再傳送訊息');
    dialog('confirm').click();
    await flushPromises();
    expect(approveLoggedReview).toHaveBeenCalledExactlyOnceWith(12, { ...ids, answer_review_proof: 'reviewed-answer', approval_reference: 'founder-go-test-6159' });
    expect(w.text()).toBe('已核准，等待系統標記為已回答。');
  });

  it('requires a new preview when the answer lacks its signed review proof', async () => {
    const w = await open({ request_id: 'r1', commit_sha: draft.commit_sha, existing_answer: '原答覆' });
    expect(w.find('form').exists()).toBe(false);
    expect(w.text()).toContain('重新核對');
    expect(approveLoggedReview).not.toHaveBeenCalled();
  });

  it('never displays a decline for the reporter reviewing their own question', async () => {
    const w = await open(draft, true);
    expect(w.find('form').exists()).toBe(false);
    expect(w.text()).not.toContain(draft.public_reply);
    expect(approveLoggedReview).not.toHaveBeenCalled();
  });

  it('never offers approval for a draft that mixes actions', async () => {
    const w = await open({ ...draft, existing_answer: '先前的答覆' });
    expect(w.find('form').exists()).toBe(false);
    expect(w.get('[role="alert"]').text()).toContain('重新核對');
  });

  it('renders nothing without an eligible draft', async () => {
    const w = await open(null);
    expect(w.text()).toBe('');
    expect(w.find('form').exists()).toBe(false);
  });

  it('requires the reference and explicit confirmation, then sends only the reviewed identifiers once', async () => {
    const w = await open();
    expect(w.text()).toContain(draft.public_reply);
    expect(main().get('input').element.value).toBe('');
    await main().trigger('submit');
    expect(dialog('confirm')).toBeNull();
    await submit();
    dialog('cancel').click();
    await flushPromises();
    expect(approveLoggedReview).not.toHaveBeenCalled();
    approveLoggedReview.mockResolvedValueOnce({ request_id: 'request-1', status: 'approved' });
    await submit();
    const button = dialog('confirm');
    button.click();
    button.click();
    await flushPromises();
    expect(approveLoggedReview).toHaveBeenCalledExactlyOnceWith(12, {
      request_id: 'request-1', commit_sha: draft.commit_sha, approval_reference: 'founder-go-test-6159',
    });
    expect(w.text()).toContain('已核准');
    expect(w.find('form').exists()).toBe(false);
  });

  it('never carries an old response, confirmation or reference into another report', async () => {
    let finish;
    const w = await open(new Promise(resolve => { finish = resolve; }));
    getLoggedReview.mockResolvedValueOnce({ ...draft, request_id: 'request-2', public_reply: '第二筆回覆' });
    await w.setProps({ bugId: 13 }); await flushPromises();
    finish(draft); await flushPromises();
    expect(w.text()).toContain('第二筆回覆');
    expect(w.text()).not.toContain(draft.public_reply);
    await submit();
    getLoggedReview.mockResolvedValueOnce(draft);
    await w.setProps({ bugId: 14 }); await flushPromises();
    expect(dialog('confirm')).toBeNull();
    expect(main().get('input').element.value).toBe('');
    expect(approveLoggedReview).not.toHaveBeenCalled();
  });

  it('requires a new read if approval fails or the result does not match', async () => {
    const w = await open();
    approveLoggedReview.mockResolvedValueOnce({ request_id: 'other', status: 'approved' });
    await submit(); dialog('confirm').click(); await flushPromises();
    expect(w.get('[role="alert"]').text()).toContain('重新核對');
    expect(w.find('form').exists()).toBe(false);
    getLoggedReview.mockResolvedValueOnce(null);
    await w.get('button').trigger('click'); await flushPromises();
    expect(w.text()).toBe('');
    expect(approveLoggedReview).toHaveBeenCalledTimes(1);
  });
});
