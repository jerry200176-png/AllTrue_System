import { describe, it, expect } from 'vitest';
import { mount } from '@vue/test-utils';
import RescheduleChainPanel from '../RescheduleChainPanel.vue';

const options = [{ key: 'a', moves: [
  { session_id: 1, requested: true, student_id: 1, student_name: '王小明', subject: '數學', from: { date: '2026-12-23', start: '18:00', end: '20:00' }, to: { date: '2026-12-25', start: '18:00', end: '20:00' } },
  { session_id: 2, requested: false, student_id: 2, student_name: '林小安', subject: '英文', from: { date: '2026-12-25', start: '18:00', end: '20:00' }, to: { date: '2026-12-27', start: '14:00', end: '16:00' } },
] }];
const click = (w, text) => w.findAll('button').find(b => b.text() === text).trigger('click');

describe('RescheduleChainPanel', () => {
  it('shows who moves where and turns a "no" into a note the planner obeys', async () => {
    const w = mount(RescheduleChainPanel, { props: { options } });
    expect(w.text()).toContain('王小明要排進 12/25（五）18:00–20:00');
    expect(w.text()).toContain('改到 12/27（日）14:00–16:00');
    await click(w, '不行');
    await click(w, '記住：林小安 週日整天都不行');
    expect(w.emitted('refuse')[0][0]).toEqual({ student_id: 2, student_name: '林小安', kind: 'unavailable', weekday: 7 });
    await click(w, '不行');
    await click(w, '只有這次不行，不用記');
    expect(w.emitted('dismiss')[0][0].key).toBe('a');
    await click(w, '重新試排');
    expect(w.emitted('plan')).toHaveLength(1);
    await click(w, '就這樣排');
    expect(w.emitted('apply')[0][0].key).toBe('a');
  });

  it('says so when nothing has to move', () => {
    const w = mount(RescheduleChainPanel, { props: { options: [], fits: true } });
    expect(w.text()).toContain('這個時段排得進去');
    expect(w.text()).not.toContain('挪不出來');
  });
});
