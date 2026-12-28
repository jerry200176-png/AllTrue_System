import { afterEach, describe, expect, it, vi } from 'vitest';
import { flushPromises, mount } from '@vue/test-utils';
import ParentMessageWeeksCard from '../ParentMessageWeeksCard.vue';

const week = (total, asked = {}, answered = {}) => ({
  week_start: '2027-01-04',
  total,
  asked: { schedule: 0, attendance: 0, balance: 0, unpaid: 0, leave: 0, makeup: 0, handoff: 0, unclear: 0, ...asked },
  answered: { sent: 0, edited: 0, typed: 0, closed: 0, waiting: 0, ...answered },
});
const answer = { enabled: true, weeks: [week(5, { schedule: 3, unclear: 2 }, { sent: 4, waiting: 1 }), week(9, { leave: 9 }, { edited: 9 })], unclear: [{ text: '冷氣會開嗎', count: 2 }] };
const respond = (body, ok = true, status = ok ? 200 : 500) => vi.fn(async () => ({ ok, status, json: async () => body }));
const show = async (fetchMock) => {
  vi.stubGlobal('fetch', fetchMock);
  const view = mount(ParentMessageWeeksCard, { props: { token: 'tok' } });
  await flushPromises();
  return view;
};
const row = (view, label) => view.findAll('tr').find((tr) => tr.find('th').text() === label).findAll('td').map((td) => td.text());

afterEach(() => vi.unstubAllGlobals());

describe('ParentMessageWeeksCard (#6440)', () => {
  it('shows this week and last week side by side, and the sentences nobody could read', async () => {
    const fetchMock = respond(answer);
    const view = await show(fetchMock);
    expect(fetchMock).toHaveBeenCalledWith('/api/v1/admin/parent-message-weeks', { headers: { Accept: 'application/json', Authorization: 'Bearer tok' } });
    expect(view.findAll('thead th').map((th) => th.text())).toEqual(['項目', '本週', '上週']);
    expect(row(view, '家長問了幾句')).toEqual(['5', '9']);
    expect(row(view, '課表')).toEqual(['3', '0']);
    expect(row(view, '請假')).toEqual(['0', '9']);
    expect(row(view, '看不懂')).toEqual(['2', '0']);
    expect(row(view, '原樣送出')).toEqual(['4', '0']);
    expect(row(view, '改過再送')).toEqual(['0', '9']);
    expect(row(view, '還沒處理')).toEqual(['1', '0']);
    expect(view.get('[data-testid="unclear-sentences"]').findAll('span').map((x) => x.text())).toEqual(['冷氣會開嗎', '2 次']);
  });

  it('is not there while every campus is off, no message came in, or it could not be read', async () => {
    for (const fetchMock of [
      respond({ enabled: false, weeks: [], unclear: [] }),
      respond({ enabled: true, weeks: [week(0), week(0)], unclear: [] }),
      respond({ message: 'Forbidden' }, false),
      vi.fn(async () => { throw new Error('offline'); }),
    ]) {
      expect((await show(fetchMock)).find('[data-testid="parent-message-weeks"]').exists()).toBe(false);
    }
  });

  it('clears everything when the sign-in ended or this account may no longer look, even with an empty answer', async () => {
    const empty = vi.fn(async () => ({ ok: false, status: 403, json: async () => { throw new SyntaxError('empty'); } }));
    for (const refused of [respond({}, false, 401), respond({}, false, 403), empty]) {
      const view = await show(respond(answer));
      vi.stubGlobal('fetch', refused);
      await view.setProps({ refreshing: true });
      await flushPromises();
      expect(view.find('[data-testid="parent-message-weeks"]').exists()).toBe(false);
    }
  });

  it('lists two long sentences that look the same once shortened', async () => {
    const warn = vi.spyOn(console, 'warn').mockImplementation(() => {});
    const view = await show(respond(answer));
    vi.stubGlobal('fetch', respond({ ...answer, unclear: [{ text: '同一段…', count: 2 }, { text: '同一段…', count: 1 }] }));
    await view.setProps({ refreshing: true });
    await flushPromises();
    expect(view.findAll('[data-testid="unclear-sentences"] li')).toHaveLength(2);
    expect(warn).not.toHaveBeenCalled();
    warn.mockRestore();
  });

  it('reads again with the page, keeps what it shows when that fails, and drops it for another account', async () => {
    const view = await show(respond(answer));
    vi.stubGlobal('fetch', respond({}, false));
    await view.setProps({ refreshing: true });
    await flushPromises();
    expect(fetch).toHaveBeenCalledTimes(1);
    expect(row(view, '課表')).toEqual(['3', '0']);
    await view.setProps({ token: 'other' });
    await flushPromises();
    expect(view.find('[data-testid="parent-message-weeks"]').exists()).toBe(false);
  });
});
