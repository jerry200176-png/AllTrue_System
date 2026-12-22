import { afterEach, describe, expect, it, vi } from 'vitest';
import { flushPromises, mount } from '@vue/test-utils';
import axe from 'axe-core';
import SchedulingNotesDialog from '../SchedulingNotesDialog.vue';

const ok = (body, status = 200) => ({ ok: status < 400, status, json: async () => body });
const wrappers = [];

function mountDialog(fetchImpl, props = {}) {
  const w = mount(SchedulingNotesDialog, {
    props: {
      branchId: 3,
      getToken: async () => 'tok',
      fetchImpl,
      ...props,
    },
    global: {
      stubs: {
        Dialog: {
          props: ['open'],
          template: '<div v-if="open" role="dialog" aria-label="排課筆記"><slot /></div>',
        },
        DialogContent: { template: '<section><slot /></section>' },
        DialogHeader: { template: '<header><slot /></header>' },
        DialogTitle: { template: '<h2><slot /></h2>' },
        DialogDescription: { template: '<p><slot /></p>' },
        DialogFooter: { template: '<footer><slot /></footer>' },
      },
    },
  });
  wrappers.push(w);
  return w;
}

afterEach(() => {
  wrappers.splice(0).forEach((w) => w.unmount());
});

describe('SchedulingNotesDialog (#6468)', () => {
  it('stays hidden when schedule-chain pilot is disabled for the campus', async () => {
    const fetchImpl = vi.fn(async () => ok({ enabled: false, notes_count: 0 }));
    const w = mountDialog(fetchImpl);
    await flushPromises();
    expect(w.find('[data-testid="scheduling-notes-trigger"]').exists()).toBe(false);
  });

  it('shows count badge, loads campus notes, deletes a note, and has no axe violations', async () => {
    const calls = [];
    const fetchImpl = vi.fn(async (url, init = {}) => {
      calls.push([init.method || 'GET', url]);
      if (url.includes('/schedule-chain?')) return ok({ enabled: true, notes_count: 2 });
      if (url.includes('/scheduling-notes?')) {
        return ok({
          data: [
            { id: 10, student_id: 1, student_name: '王小明', text: '這堂課固定，不要動' },
            { id: 11, student_id: 2, student_name: '李小華', text: '週三 18:00–20:00 不行' },
          ],
        });
      }
      if (init.method === 'DELETE' && url.endsWith('/scheduling-notes/10')) return ok({ removed: true });
      return ok({});
    });

    const w = mountDialog(fetchImpl);
    await flushPromises();

    const trigger = w.get('[data-testid="scheduling-notes-trigger"]');
    expect(trigger.text()).toBe('排課筆記（2）');

    await trigger.trigger('click');
    await flushPromises();

    const items = w.findAll('[data-testid="scheduling-note-item"]');
    expect(items).toHaveLength(2);
    expect(items[0].text()).toContain('王小明：這堂課固定，不要動');

    document.body.appendChild(w.element);
    const axeRes = await axe.run(w.element, { rules: { 'color-contrast': { enabled: false } } });
    expect(axeRes.violations).toEqual([]);
    w.element.remove();

    await w.get('[aria-label="刪除筆記：王小明 這堂課固定，不要動"]').trigger('click');
    await flushPromises();

    expect(calls.filter(([m]) => m === 'DELETE')).toEqual([['DELETE', '/api/v1/scheduling-notes/10']]);
    expect(w.findAll('[data-testid="scheduling-note-item"]')).toHaveLength(1);
    expect(w.get('[data-testid="scheduling-notes-trigger"]').text()).toBe('排課筆記（1）');
  });

  it('shows empty state and search filter when more than 5 notes exist', async () => {
    const six = Array.from({ length: 6 }, (_, i) => ({
      id: i + 1,
      student_id: i + 1,
      student_name: `學生${i + 1}`,
      text: i === 4 ? '週五整天不行' : '這堂課固定，不要動',
    }));
    let list = [];
    const fetchImpl = vi.fn(async (url) => {
      if (url.includes('/schedule-chain?')) return ok({ enabled: true, notes_count: list.length });
      return ok({ data: list });
    });

    const w = mountDialog(fetchImpl);
    await flushPromises();
    await w.get('[data-testid="scheduling-notes-trigger"]').trigger('click');
    await flushPromises();
    expect(w.find('[data-testid="scheduling-notes-empty"]').exists()).toBe(true);

    list = six;
    await w.setProps({ branchId: 4 });
    await flushPromises();
    await w.get('[data-testid="scheduling-notes-trigger"]').trigger('click');
    await flushPromises();
    expect(w.find('[data-testid="scheduling-notes-search"]').exists()).toBe(true);
    await w.get('[data-testid="scheduling-notes-search"]').setValue('週五');
    expect(w.findAll('[data-testid="scheduling-note-item"]')).toHaveLength(1);
    expect(w.get('[data-testid="scheduling-note-item"]').text()).toContain('學生5');

    // Deleting the matching row drops total notes to 5, but the active filter input must stay visible so the user can clear it.
    await w.get('[aria-label="刪除筆記：學生5 週五整天不行"]').trigger('click');
    await flushPromises();
    expect(w.find('[data-testid="scheduling-notes-search"]').exists()).toBe(true);
    await w.get('[data-testid="scheduling-notes-search"]').setValue('');
    expect(w.findAll('[data-testid="scheduling-note-item"]')).toHaveLength(5);
  });

  it('prevents a stale refresh from restoring a deleted note when reopening the dialog', async () => {
    let releaseRefresh;
    let getCount = 0;
    const initial = [
      { id: 10, student_id: 1, student_name: '王小明', text: '這堂課固定，不要動' },
      { id: 11, student_id: 2, student_name: '李小華', text: '週三整天不行' },
    ];
    const fetchImpl = vi.fn(async (url, init = {}) => {
      if (url.includes('/schedule-chain?')) return ok({ enabled: true, notes_count: 2 });
      if (url.includes('/scheduling-notes?')) {
        getCount += 1;
        if (getCount === 1) return ok({ data: initial });
        return new Promise((resolve) => {
          releaseRefresh = () => resolve(ok({ data: initial }));
        });
      }
      if (init.method === 'DELETE') return ok({ removed: true });
      return ok({});
    });

    const w = mountDialog(fetchImpl);
    await flushPromises();
    await w.get('[data-testid="scheduling-notes-trigger"]').trigger('click');
    await flushPromises();

    // Close and reopen so a refresh GET is in flight while cached rows are visible.
    await w.findAll('button').find((b) => b.text() === '關閉').trigger('click');
    await w.get('[data-testid="scheduling-notes-trigger"]').trigger('click');
    await flushPromises();
    expect(w.get('[aria-label="刪除筆記：王小明 這堂課固定，不要動"]').attributes('disabled')).toBeDefined();

    releaseRefresh();
    await flushPromises();
    expect(w.get('[aria-label="刪除筆記：王小明 這堂課固定，不要動"]').attributes('disabled')).toBeUndefined();
    await w.get('[aria-label="刪除筆記：王小明 這堂課固定，不要動"]').trigger('click');
    await flushPromises();
    expect(w.findAll('[data-testid="scheduling-note-item"]')).toHaveLength(1);
    expect(w.get('[data-testid="scheduling-notes-trigger"]').text()).toBe('排課筆記（1）');
  });

  it('shows an error without retrying when deletion loses connection', async () => {
    const fetchImpl = vi.fn(async (url, init = {}) => {
      if (url.includes('/schedule-chain?')) return ok({ enabled: true, notes_count: 1 });
      if (url.includes('/scheduling-notes?')) {
        return ok({ data: [{ id: 20, student_id: 9, student_name: '陳同學', text: '這堂課固定，不要動' }] });
      }
      if (init.method === 'DELETE') throw new TypeError('Failed to fetch');
      return ok({});
    });
    const w = mountDialog(fetchImpl);
    await flushPromises();
    await w.get('[data-testid="scheduling-notes-trigger"]').trigger('click');
    await flushPromises();
    await w.get('[aria-label="刪除筆記：陳同學 這堂課固定，不要動"]').trigger('click');
    await flushPromises();

    expect(w.get('[role="alert"]').text()).toContain('連線中斷');
    expect(fetchImpl.mock.calls.filter(([, init]) => init?.method === 'DELETE')).toHaveLength(1);
  });
});
