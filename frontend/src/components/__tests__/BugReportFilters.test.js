import { mount, flushPromises } from '@vue/test-utils';
import { afterEach, describe, expect, it, vi } from 'vitest';
import Page from '../../pages/BugReportsPage.vue';
import { fetchBugReports } from '../../lib/bugReportsApi';

vi.mock('../../lib/bugReportsApi', () => ({
  fetchBugReports: vi.fn(async () => ({ data: [] })),
  getToken: () => '',
}));
vi.mock('../../api', () => ({ getParentFeedbackUnreadCount: async () => 0 }));

const latest = () => fetchBugReports.mock.calls.at(-1)[1];
let page;
afterEach(() => {
  page?.unmount();
  vi.useRealTimers();
  vi.clearAllMocks();
});

describe('feedback status selection', () => {
  it.each(['teacher', 'super_admin'])('keeps logged feedback selected when narrowing the list for %s', async (userRole) => {
    page = mount(Page, { props: { branchId: 1, userRole } });
    await flushPromises();
    const logged = page.findAll('button').find((b) => b.text() === '已記錄未做');
    await logged.trigger('click');
    expect(latest().status).toBe('logged');
    await page.get('#advanced-report-filters-toggle').trigger('click');
    await page.get('#report-filter-sort').setValue('created_at_asc');
    expect(latest()).toMatchObject({ status: 'logged', sort: 'created_at_asc' });
    vi.useFakeTimers();
    await page.get('#report-filter-keyword').setValue('教材');
    await vi.advanceTimersByTimeAsync(400);
    expect(latest()).toMatchObject({ status: 'logged', keyword: '教材' });
    expect(logged.attributes('aria-pressed')).toBe('true');
    const status = page.get('#report-filter-status');
    expect(status.element.value).toBe('logged');
    await status.setValue('closed');
    expect(latest().status).toBe('closed');
    expect(logged.attributes('aria-pressed')).toBe('false');
    await status.setValue('');
    expect(latest().status).toBeUndefined();
  });

  it('keeps resolved reports separate from closed reports', async () => {
    page = mount(Page, { props: { branchId: 1, userRole: 'teacher' } });
    await flushPromises();
    await page.findAll('button').find((b) => b.text() === '已解決').trigger('click');
    expect(latest().status).toBe('resolved');
  });
});
