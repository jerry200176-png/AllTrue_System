import { afterEach, describe, expect, it, vi } from 'vitest';
import { flushPromises, mount } from '@vue/test-utils';
import Review from '../BugReportDeclineReview.vue';
import { getDeclineReview, approveDecline } from '../../lib/bugReportsApi';

vi.mock('../../lib/bugReportsApi', () => ({ getDeclineReview: vi.fn(), approveDecline: vi.fn() }));
const draft = { request_id: 'request-1', commit_sha: 'a'.repeat(40), public_reply: '這項建議暫時不採用。' };
let wrapper;
async function open(data = draft) {
  getDeclineReview.mockResolvedValueOnce(data);
  wrapper = mount(Review, { props: { bugId: 12 }, attachTo: document.body });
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

describe('pending in-app decline', () => {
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
    expect(approveDecline).not.toHaveBeenCalled();
    approveDecline.mockResolvedValueOnce({ request_id: 'request-1', status: 'approved' });
    await submit();
    const button = dialog('confirm');
    button.click();
    button.click();
    await flushPromises();
    expect(approveDecline).toHaveBeenCalledExactlyOnceWith(12, {
      request_id: 'request-1', commit_sha: draft.commit_sha, approval_reference: 'founder-go-test-6159',
    });
    expect(w.text()).toContain('已核准');
    expect(w.find('form').exists()).toBe(false);
  });

  it('never carries an old response, confirmation or reference into another report', async () => {
    let finish;
    const w = await open(new Promise(resolve => { finish = resolve; }));
    getDeclineReview.mockResolvedValueOnce({ ...draft, request_id: 'request-2', public_reply: '第二筆回覆' });
    await w.setProps({ bugId: 13 }); await flushPromises();
    finish(draft); await flushPromises();
    expect(w.text()).toContain('第二筆回覆');
    expect(w.text()).not.toContain(draft.public_reply);
    await submit();
    getDeclineReview.mockResolvedValueOnce(draft);
    await w.setProps({ bugId: 14 }); await flushPromises();
    expect(dialog('confirm')).toBeNull();
    expect(main().get('input').element.value).toBe('');
    expect(approveDecline).not.toHaveBeenCalled();
  });

  it('requires a new read if approval fails or the result does not match', async () => {
    const w = await open();
    approveDecline.mockResolvedValueOnce({ request_id: 'other', status: 'approved' });
    await submit(); dialog('confirm').click(); await flushPromises();
    expect(w.get('[role="alert"]').text()).toContain('重新核對');
    expect(w.find('form').exists()).toBe(false);
    getDeclineReview.mockResolvedValueOnce(null);
    await w.get('button').trigger('click'); await flushPromises();
    expect(w.text()).toBe('');
    expect(approveDecline).toHaveBeenCalledTimes(1);
  });
});
