import { flushPromises, mount } from '@vue/test-utils';
import { defineComponent, h, ref } from 'vue';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { useSharedBookingReview } from '../useSharedBookingReview.js';

const source = { id: 7, student_id: 37, PackageID: 26, branch_id: 2, is_active_course: true, subject: '歷史' };
const sister = { ...source, id: 9, subject: '數學' };
const good = { ok: true, json: async () => ({ data: [source, sister], last_page: 1 }) };
const current = () => ({ source, courses: [source], branchId: 2 });
const mounted = [];
function render(reply = async () => good, initial = current(), navigation) {
  const context = ref(initial);
  const request = vi.fn(reply);
  const getToken = vi.fn(async () => 'test');
  let review;
  const wrapper = mount(defineComponent({
    setup() {
      review = useSharedBookingReview({
        scope: () => context.value, sessionRows: () => ({}), today: () => '2026-12-28', request, getToken, navigation,
      });
      return () => h('div');
    },
  }));
  mounted.push(wrapper);
  return { context, ...review, request, getToken };
}
afterEach(() => {
  while (mounted.length) mounted.pop().unmount();
  vi.useRealTimers();
});
describe('#6781 single-course links', () => {
  it.each([
    ['visible sibling', true, false, false, 'list'],
    ['filtered sibling', false, false, false, 'dialog'],
    ['already in manager', true, true, false, 'dialog'],
    ['temporary handoff filters', true, false, true, 'dialog'],
  ])('opens a %s in the correct place and defers restoration only for a handoff', async (_, listed, manager, handoff, target) => {
    const calls = [];
    const narrowed = ref(handoff);
    const navigation = {
      narrowed, managerOpen: () => manager,
      deferRestore: () => calls.push('defer'),
      close() {
        expect(narrowed.value).toBe(false);
        calls.push('close');
        r.context.value = null;
      },
      openManager: c => calls.push('dialog ' + c.id),
      openList: c => calls.push('list ' + c.id),
    };
    const r = render(undefined, listed ? { ...current(), courses: [source, sister] } : current(), navigation);
    await flushPromises();
    r.open(999);
    expect(calls).toEqual([]);
    r.open(9);
    r.open(9); // Context has closed, even if the view has not rendered again yet.
    expect(calls).toEqual([...(handoff ? ['defer'] : []), 'close', target + ' 9']);
  });
  it('queries one student with the campus filter, leaves the original list intact and drops other pools', async () => {
    const bad = [
      { student_id: 63 }, { PackageID: 27 }, { branch_id: 4 }, { id: [27] }, { Stop: 1 }, { status: 'inactive' },
    ].map((patch, n) => ({ ...sister, id: 20 + n, ...patch }));
    const r = render(async () => ({ ok: true, json: async () => ({ data: [source, ...bad, sister], last_page: 1 }) }));
    await flushPromises();
    expect(r.request).toHaveBeenCalledTimes(1);
    const [url, options, token] = r.request.mock.calls[0];
    expect(url).toBe('/api/v1/student-classes?campus_id=2&student_id=37&page_by=student&per_page=1');
    expect(options.body).toBeUndefined();
    expect(token).toBe('test');
    expect(r.context.value.courses).toHaveLength(1);
    expect(r.links.value.map(x => x.courseId)).toEqual([7, 9]);
    expect(r.find(9)).toMatchObject({ id: 9, subject: '數學', data_source: 'laravel' });
    expect(r.find(20)).toBeUndefined();
    r.context.value = { ...current(), courses: [source, sister] };
    await flushPromises();
    expect(r.request).toHaveBeenCalledTimes(2);
    r.context.value = null;
    expect(r.find(9)).toBeUndefined();
    expect(r.links.value).toEqual([]);
  });
  it('includes a third subject hidden by a list filter and excludes other campuses', async () => {
    const third = { ...source, id: 11, subject: '物理' };
    const other = { ...third, id: 12, student: { CampusID: 4 } };
    const r = render(async () => ({
      ok: true, json: async () => ({ data: [source, sister, third, other], last_page: 1 }),
    }), { ...current(), courses: [source, sister] });
    await flushPromises();
    expect(r.request).toHaveBeenCalledTimes(1);
    expect(r.links.value.map(x => x.courseId)).toEqual([7, 9, 11]);
    expect(r.find(11)?.subject).toBe('物理');
    expect(r.find(12)).toBeUndefined();
    expect(r.context.value.courses).toHaveLength(2);
  });
  it('ignores late responses after closing and reopening even if transport ignores abort', async () => {
    let resolve;
    const r = render(() => new Promise(done => { resolve = done; }));
    await flushPromises();
    const first = resolve;
    const controller = r.request.mock.calls[0][1].signal;
    expect(r.state.value).toBe('loading');
    r.context.value = null;
    await flushPromises();
    expect(controller.aborted).toBe(true);
    r.context.value = current();
    await flushPromises();
    first(good);
    await flushPromises();
    expect(r.find(9)).toBeUndefined();
    expect(r.state.value).toBe('loading');
    resolve(good);
    await flushPromises();
    expect(r.find(9)?.id).toBe(9);
  });
  it('never selects siblings of an unverified source or an ambiguous response', async () => {
    for (const page of [{ data: [sister], last_page: 1 }, { data: [source, sister], last_page: 2 },
      { data: [source, sister, sister], last_page: 1 }, null]) {
      const r = render(async () => ({ ok: true, json: async () => page }));
      await flushPromises();
      expect(r.state.value).toBe('failed');
      expect(r.find(9)).toBeUndefined();
      expect(r.find(7)?.id).toBe(7);
    }
  });
  it('aborts a timed out query and only keeps previously verified lessons', async () => {
    vi.useFakeTimers({ toFake: ['setTimeout', 'clearTimeout'] });
    let resolve;
    const r = render(() => new Promise(done => { resolve = done; }));
    await flushPromises();
    await vi.advanceTimersByTimeAsync(7100);
    expect(r.request.mock.calls[0][1].signal.aborted).toBe(true);
    expect(r.state.value).toBe('failed');
    resolve(good);
    await flushPromises();
    expect(r.find(9)).toBeUndefined();
    expect(r.find(7)?.id).toBe(7);
  });
});
