import { beforeEach, describe, expect, it } from 'vitest';
import { flushPromises } from '@vue/test-utils';
import { byId, json, mockStudyWeek, mountIt, task, TASKS } from './studyWeekFixture';

describe('student scope of bulk changes and deletion (issue 5269)', () => {
  let calls, routes;
  const urls = { copy: 'POST /api/v1/students/1/study-tasks/copy-week', remove: 'DELETE /api/v1/study-tasks/2', apply: 'POST /api/v1/study-tasks/1/apply-to-students' };
  const receipt = {
    copy: { data: [], skipped: 1 }, remove: { message: 'ok' },
    apply: { data: { results: [{ student_id: 7, status: 'created' }], created: 1, skipped: 0, refused: 0 } },
  };
  beforeEach(() => {
    ({ calls, routes } = mockStudyWeek(() => TASKS));
    routes['GET /api/v1/students/1/study-classmates'] = () => json({ data: [{ id: 7, name: '同學甲' }, { id: 8, name: '同學乙' }] });
    routes['GET /api/v1/students/2/study-tasks'] = () => json({ data: [task(22, '2026-11-09', { student_id: 2 })] });
  });
  async function act(w, op) {
    if (op === 'copy') await byId(w, 'copy-week').trigger('click');
    if (op === 'remove') {
      await byId(w, 'title-2').trigger('click');
      await byId(w, 'f-delete').trigger('click'); await flushPromises();
      document.querySelector('[data-testid="confirm-dialog-confirm"]').click();
    }
    if (op === 'apply') {
      await byId(w, 'title-1').trigger('click');
      await byId(w, 'f-apply').trigger('click'); await flushPromises();
      await byId(w, 'mate-7').setValue(true);
      await byId(w, 'apply-go').trigger('click');
    }
    await flushPromises();
  }
  for (const op of ['copy', 'remove', 'apply']) {
    it.each([200, 403, 500])('%s response stays with original student for ' + op, async (status) => {
      let release;
      routes[urls[op]] = () => new Promise(resolve => { release = () => resolve(json(status === 200 ? receipt[op] : {}, status)); });
      const w = await mountIt();
      await act(w, op);
      await w.setProps({ studentId: 2 }); await flushPromises();
      calls.length = 0;
      release(); await flushPromises();
      expect(byId(w, 'title-22').exists()).toBe(true);
      expect(byId(w, 'copy-week').exists()).toBe(true);
      expect(byId(w, 'notice').exists()).toBe(false);
      expect(byId(w, 'action-error').exists()).toBe(false);
      expect(calls).toEqual([]);
    });
    it('does not pronounce success for ' + op + ' without a receipt', async () => {
      routes[urls[op]] = () => json({});
      const w = await mountIt();
      await act(w, op);
      expect(byId(w, 'notice').exists()).toBe(false);
      expect(w.text()).toContain('無法確認');
      expect(calls.filter(c => c.method !== 'GET')).toHaveLength(1);
    });
  }

  for (const op of ['remove', 'copy']) {
    it.each([200, 403, 408])('ignores %s after switching week for ' + op, async (status) => {
      let release;
      routes[urls[op]] = () => new Promise(resolve => { release = () => resolve(json(receipt[op], status)); });
      const w = await mountIt();
      await act(w, op);
      routes['GET /api/v1/students/1/study-tasks'] = () => json({ data: [] });
      await byId(w, 'week-next').trigger('click'); await flushPromises();
      calls.length = 0;
      release(); await flushPromises();
      expect(byId(w, 'copy-week').attributes('disabled')).toBeUndefined();
      expect(byId(w, 'notice').exists()).toBe(false);
      expect(byId(w, 'action-error').exists()).toBe(false);
      expect(calls).toEqual([]);
    });

    it.each([408, 503, 'offline'])('only reloads after %s for ' + op, async (status) => {
      routes[urls[op]] = () => {
        if (status === 'offline') throw new Error('offline');
        return json(null, status);
      };
      const w = await mountIt();
      calls.length = 0;
      await act(w, op);
      expect(byId(w, 'notice').exists()).toBe(false);
      expect(byId(w, 'action-error').text()).toContain('無法確認');
      expect(calls.map(c => c.method)).toEqual([op === 'copy' ? 'POST' : 'DELETE', 'GET']);
      expect(calls[1].url).toBe('/api/v1/students/1/study-tasks?from=2026-11-09&to=2026-11-15');
    });
  }

  it('cannot unlock a second copy in a reopened profile', async () => {
    const waits = [];
    routes[urls.copy] = () => new Promise(resolve => waits.push(() => resolve(json(receipt.copy))));
    const w = await mountIt();
    await act(w, 'copy');
    for (const studentId of [2, 1]) { await w.setProps({ studentId }); await flushPromises(); }
    await act(w, 'copy');
    waits[0](); await flushPromises();
    expect(byId(w, 'copy-week').attributes('disabled')).toBeDefined();
    expect(byId(w, 'notice').exists()).toBe(false);
    await act(w, 'copy');
    expect(waits).toHaveLength(2);
    waits[1](); await flushPromises();
    expect(byId(w, 'notice').text()).toContain('沒有新增');
  });

  for (const [op, label] of [['copy', '複製'], ['remove', '刪除']]) {
    it('offers only a list refresh if the server confirmed ' + op + ' but the read failed', async () => {
      routes[urls[op]] = () => json(receipt[op]);
      const w = await mountIt();
      routes['GET /api/v1/students/1/study-tasks'] = () => json(null, 503);
      calls.length = 0;
      await act(w, op);
      expect(byId(w, 'load-error').text()).toContain(`已收到${label}回覆`);
      expect(byId(w, 'copy-week').attributes('disabled')).toBeDefined();
      await byId(w, 'copy-week').trigger('click');
      routes['GET /api/v1/students/1/study-tasks'] = () => json({ data: TASKS.filter(t => op === 'copy' || t.id !== 2) });
      await byId(w, 'load-error').get('button').trigger('click'); await flushPromises();
      expect(byId(w, 'load-error').exists()).toBe(false);
      expect(byId(w, 'copy-week').attributes('disabled')).toBeUndefined();
      expect(calls.map(c => c.method)).toEqual([op === 'copy' ? 'POST' : 'DELETE', 'GET', 'GET']);
    });
    it('keeps a late read from changing another profile after ' + op, async () => {
      routes[urls[op]] = () => json(receipt[op]);
      let release;
      const w = await mountIt();
      routes['GET /api/v1/students/1/study-tasks'] = () => new Promise(resolve => { release = () => resolve(json({ data: [] })); });
      await act(w, op);
      await w.setProps({ studentId: 2 }); await flushPromises();
      release(); await flushPromises();
      expect(byId(w, 'title-22').exists()).toBe(true);
      expect(byId(w, 'notice').exists()).toBe(false);
      expect(byId(w, 'action-error').exists()).toBe(false);
    });
  }

  it('reconciles one 408 response to a tick without issuing another write', async () => {
    const w = await mountIt();
    routes['PATCH /api/v1/study-tasks/1'] = () => json(null, 408);
    routes['GET /api/v1/students/1/study-tasks'] = () => json({ data: [{ ...TASKS[0], done_at: '2026-11-13 11:30:00' }] });
    calls.length = 0;
    await byId(w, 'done-1').setValue(true); await flushPromises();
    expect(byId(w, 'done-1').element.checked).toBe(true);
    expect(calls.map(c => c.method)).toEqual(['PATCH', 'GET']);
  });

  const sample = task(12, '2026-11-14');
  it.each([
    null, { data: [], skipped: '0' }, { data: [], skipped: 101 }, { data: [], skipped: -1 },
    { data: [sample, sample], skipped: 0 }, { data: [TASKS[0]], skipped: 1 },
    ...[{ student_id: 2 }, { due_date: '2026-11-22' }, { done_at: '2026-11-11 18:20:00' }].map(patch => ({ data: [{ ...sample, ...patch }], skipped: 0 })),
  ])('rejects a broken copy reply %#', async body => {
    routes[urls.copy] = () => json(body);
    const w = await mountIt();
    await act(w, 'copy');
    expect(byId(w, 'action-error').text()).toContain('無法確認');
    expect(byId(w, 'notice').exists()).toBe(false);
    expect(calls.filter(c => c.method === 'POST')).toHaveLength(1);
  });

  it('says when the deleted task is still listed', async () => {
    routes[urls.remove] = () => json(receipt.remove);
    const w = await mountIt();
    await act(w, 'remove');
    expect(byId(w, 'title-2').exists()).toBe(true);
    expect(byId(w, 'action-error').text()).toContain('仍在清單');
    expect(byId(w, 'notice').exists()).toBe(false);
  });

  it('says when a created task does not appear in the refreshed list', async () => {
    routes[urls.copy] = () => json({ data: [sample], skipped: 0 });
    const w = await mountIt();
    await act(w, 'copy');
    expect(byId(w, 'action-error').text()).toContain('清單');
    expect(byId(w, 'notice').exists()).toBe(false);
  });

  const first = receipt.apply.data.results[0];
  it.each([
    null, { created: 0 }, { refused: 1 }, { skipped: null }, { results: [] },
    { results: [first, first] }, { results: [{ ...first, student_id: 8 }] }, { results: [{ ...first, status: 'other' }] },
    { results: [{ ...first, status: ['created'] }] }, { results: [{ ...first, status: 'toString' }] },
  ])('keeps selection when recipients and totals disagree %#', async patch => {
    routes[urls.apply] = () => json({ data: patch && { ...receipt.apply.data, ...patch } });
    const w = await mountIt();
    await act(w, 'apply');
    expect(byId(w, 'apply-error').text()).toContain('無法確認');
    expect(byId(w, 'mate-7').element.checked).toBe(true);
    expect(byId(w, 'mate-8').element.checked).toBe(false);
    expect(byId(w, 'notice').exists()).toBe(false);
    expect(calls.filter(c => c.method === 'POST')).toHaveLength(1);
  });

  it('counts refusals separately and accepts out-of-order results', async () => {
    routes[urls.apply] = () => json({ data: { ...receipt.apply.data, refused: 1, results: [{ student_id: 8, status: 'refused' }, first] } });
    const w = await mountIt();
    await byId(w, 'title-1').trigger('click');
    await byId(w, 'f-apply').trigger('click'); await flushPromises();
    await byId(w, 'mate-7').setValue(true); await byId(w, 'mate-8').setValue(true);
    await byId(w, 'apply-go').trigger('click'); await flushPromises();
    expect(byId(w, 'notice').text()).toBe('已套用到 1 位，1 位無法套用');
  });
});
