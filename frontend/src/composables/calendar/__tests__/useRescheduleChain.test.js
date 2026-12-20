import { describe, it, expect, vi } from 'vitest';
import { effectScope, nextTick, ref } from 'vue';
import { flushPromises } from '@vue/test-utils';
import { useRescheduleChain } from '../useRescheduleChain.js';

const option = (key, name) => ({ key, moves: [
  { session_id: 1, requested: true, student_id: 1, student_name: '甲', subject: '數學', from: { date: '2026-09-02', start: '18:00', end: '20:00' }, to: { date: '2026-09-04', start: '18:00', end: '20:00' } },
  { session_id: 2, requested: false, student_id: 2, student_name: name, subject: '英文', from: { date: '2026-09-04', start: '18:00', end: '20:00' }, to: { date: '2026-09-02', start: '18:00', end: '20:00' } },
] });
const ok = body => ({ ok: true, json: async () => body });

async function setup(answers = {}) {
  const calls = [];
  const fetchImpl = vi.fn(async (url, init) => {
    calls.push([init.method, url.replace('/api/v1/', ''), init.body ? JSON.parse(init.body) : null]);
    const key = `${init.method} ${url.replace('/api/v1/', '').split('?')[0]}`;
    const answer = answers[key];
    if (typeof answer === 'function') return answer();
    if (!answer && key === 'POST schedule-chain/apply') return ok({ committed: true });
    return answer ?? (key === 'GET schedule-chain' ? ok({ enabled: true }) : ok({ options: [option('a', '乙'), option('b', '丙')], notes: [], empty_reason: null, fits: false }));
  });
  const show = ref(true);
  const form = ref({ course_id: 5, original_date: '2026-09-02', original_start: '18:00', new_date: '2026-09-04', new_start: '18:00', duration_hours: 2, subject: 'math' });
  const error = ref('');
  const branchId = ref(9);
  const onApplied = vi.fn();
  const chain = effectScope().run(() => useRescheduleChain({ branchId, show, form, preview: ref({ blocked: true }), error, getToken: async () => 't', onApplied, fetchImpl }));
  await flushPromises();
  return { chain, calls, show, form, error, branchId, onApplied };
}

describe('useRescheduleChain', () => {
  it('stays hidden where the campus is not switched on', async () => {
    const { chain } = await setup({ 'GET schedule-chain': ok({ enabled: false }) });
    expect(chain.visible.value).toBe(false);
  });

  it('asks with the confirmed lesson and applies only the lessons of others', async () => {
    const { chain, calls, onApplied } = await setup();
    expect(chain.visible.value).toBe(true);
    await chain.on.plan();
    expect(calls.at(-1)).toEqual(['POST', 'schedule-chain/plan', { student_class_id: 5, old_date: '2026-09-02', old_start_time: '18:00', new_date: '2026-09-04', start_time: '18:00', end_time: '20:00', subject: 'math' }]);
    expect(chain.choosing.value).toBe(true);
    await chain.on.apply(chain.panel.value.options[0]);
    expect(calls.at(-1)[2].moves).toEqual([{ session_id: 2, from: option('a').moves[1].from, to: option('a').moves[1].to }]);
    expect(onApplied).toHaveBeenCalledTimes(1);
  });

  it('drops an answer that belongs to an earlier date', async () => {
    let release;
    const { chain, form } = await setup({ 'POST schedule-chain/plan': () => new Promise((r) => { release = () => r(ok({ options: [option('a', '乙')] })); }) });
    const pending = chain.on.plan();
    await flushPromises();
    form.value.new_date = '2026-09-05';
    await nextTick();
    release();
    await pending;
    expect(chain.panel.value.options).toBe(null);
    expect(chain.panel.value.loading).toBe(false);
  });

  it('saves a refusal as a note then asks again; a one-off no is only hidden', async () => {
    const { chain, calls } = await setup({ 'POST scheduling-notes': ok({ id: 1 }) });
    await chain.on.plan();
    await chain.on.refuse({ student_id: 2, student_name: '乙', kind: 'fixed' });
    expect(calls.slice(-2).map(c => c[1])).toEqual(['scheduling-notes', 'schedule-chain/plan']);
    expect(calls.at(-2)[2]).toEqual({ student_id: 2, kind: 'fixed' });
    const before = calls.length;
    chain.on.dismiss(chain.panel.value.options[0]);
    chain.on.dismiss(chain.panel.value.options[0]);
    expect(calls.length).toBe(before);
    expect(chain.panel.value).toMatchObject({ options: [], emptyReason: '沒有別的排法了。請換一個新時間。' });
  });

  it('hides English server text and sends nothing when the form changed while the token was fetched', async () => {
    const { chain, error, form, calls } = await setup({ 'POST schedule-chain/plan': { ok: false, json: async () => ({ message: 'The new date field must be a date after or equal to today.' }) } });
    await chain.on.plan();
    expect(error.value).toContain('沒有完成');
    const before = calls.length;
    const pending = chain.on.plan();
    form.value.new_date = '2026-09-06';
    await nextTick();
    await pending;
    expect(calls.length).toBe(before);
  });

  it('shows the server reason on a refused change and never claims success when the line drops', async () => {
    const { chain, error, onApplied } = await setup({ 'POST schedule-chain/apply': { ok: false, json: async () => ({ message: '課表剛剛有變動，請重新試排。' }) } });
    await chain.on.plan();
    await chain.on.apply(chain.panel.value.options[0]);
    expect(error.value).toBe('課表剛剛有變動，請重新試排。');
    const lost = await setup({ 'POST schedule-chain/apply': () => Promise.reject(new TypeError('Failed to fetch')) });
    await lost.chain.on.plan();
    await lost.chain.on.apply(lost.chain.panel.value.options[0]);
    expect(lost.error.value).toContain('不確定有沒有完成');
    expect(onApplied).not.toHaveBeenCalled();
    expect(lost.onApplied).not.toHaveBeenCalled();
  });

  it('says nothing changed when only the question for a proposal got lost', async () => {
    const { chain, error } = await setup({ 'POST schedule-chain/plan': { ok: true, json: async () => { throw new SyntaxError('cut'); } } });
    await chain.on.plan();
    expect(error.value).toContain('課表沒有變動');
    expect(chain.panel.value.loading).toBe(false);
  });

  it.each([
    ['an answer cut off half way', { ok: true, json: async () => { throw new SyntaxError('Unexpected end of JSON input'); } }],
    ['an answer that does not confirm the change', ok({})],
    ['an empty answer', ok(null)],
  ])('does not claim success on %s', async (_, answer) => {
    const { chain, error, onApplied } = await setup({ 'POST schedule-chain/apply': answer });
    await chain.on.plan();
    await chain.on.apply(chain.panel.value.options[0]);
    expect(error.value).toContain('不確定有沒有完成');
    expect(onApplied).not.toHaveBeenCalled();
  });
});
