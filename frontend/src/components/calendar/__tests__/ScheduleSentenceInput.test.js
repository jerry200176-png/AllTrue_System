import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { mount } from '@vue/test-utils';
import ScheduleSentenceInput from '../ScheduleSentenceInput.vue';

const lessons = [{ id: 1, student_id: 1, student_name: '王小明', date: '2026-12-23', start_time: '16:00' }];

describe('ScheduleSentenceInput (#6468)', () => {
  beforeEach(() => { vi.useFakeTimers({ now: new Date('2026-12-24T10:00:00+08:00') }); });
  afterEach(() => { vi.useRealTimers(); });

  async function send(text, props = {}) {
    const w = mount(ScheduleSentenceInput, { props: { lessons, ...props } });
    await w.get('input').setValue(text);
    await w.get('form').trigger('submit');
    return w;
  }

  it('hands a readable sentence on and clears the box', async () => {
    const w = await send('王小明 週三 改 週五 18:00');
    expect(w.emitted('open')[0][0]).toMatchObject({ intent: 'reschedule', lesson: { id: 1 }, newDate: '2026-12-25', newStart: '18:00' });
    expect(w.get('input').element.value).toBe('');
    expect(w.get('[role="status"]').text()).toBe('');
  });

  it('keeps the sentence and says what is missing, until the director types again', async () => {
    const w = await send('王小明 週三');
    expect(w.emitted('open')).toBeUndefined();
    expect(w.get('input').element.value).toBe('王小明 週三');
    expect(w.get('[role="status"]').text()).toContain('沒寫要調課還是請假');
    await w.get('input').setValue('王小明 週三 請');
    expect(w.get('[role="status"]').text()).toBe('');
  });

  it('waits for the timetable', async () => {
    const w = await send('王小明 週三 請假', { loading: true });
    expect(w.emitted('open')).toBeUndefined();
    expect(w.get('[role="status"]').text()).toContain('還在載入');
  });
});
