import { afterEach, describe, expect, it, vi } from 'vitest';
import { flushPromises, mount } from '@vue/test-utils';
import { authedFetch } from '../../../lib/authedFetch.js';
import { invalidateRequestScope } from '../../../lib/requestScope.js';
import LessonPriceChange from '../LessonPriceChange.vue';

vi.mock('../../../lib/authedFetch.js', () => ({ authedFetch: vi.fn() }));

const offer = {
  available: true, rate: 2200, class_type: 'one_on_two', version: 'a'.repeat(64),
  lessons: Array.from({ length: 8 }, (_, i) => ({ id: 10 + i, date: '2026-08-0' + (i + 1) })),
};
const reply = (data, ok = true) => ({ ok, json: async () => data });
async function open(body = offer) {
  authedFetch.mockResolvedValueOnce(reply(body));
  const wrapper = mount(LessonPriceChange, { props: { courseId: 7 } });
  await flushPromises();
  return wrapper;
}
async function fill(w) {
  await w.get('button').trigger('click');
  await w.get('[aria-label="開始改價的堂次"]').setValue('11');
  await w.get('[aria-label="原計價班型"]').setValue('one_on_one');
  await w.get('input').setValue('1500');
}

describe('one change of price in the billing tab', () => {
  afterEach(() => { vi.resetAllMocks(); });
  it('keeps the form collapsed, then previews the two charges before a single explicit save', async () => {
    const w = await open();
    expect(w.text()).toBe('從某堂起改價');
    expect(w.find('form').exists()).toBe(false);
    await fill(w);
    expect(w.text()).toContain('一對一');
    expect(w.text()).toContain('一對一 1 堂，每堂 2,200 元');
    expect(w.text()).toContain('一對二 7 堂，每堂 1,500 元');
    expect(w.text()).toContain('10,500');
    expect(w.text()).toContain('12,700');
    expect(authedFetch).toHaveBeenCalledTimes(1);
    authedFetch.mockResolvedValueOnce(reply({ charge: 12700 }));
    await Promise.all([w.get('form').trigger('submit'), w.get('form').trigger('submit')]);
    await flushPromises();
    expect(authedFetch).toHaveBeenCalledTimes(2);
    const [url, init] = authedFetch.mock.calls[1];
    expect(url).toBe('/api/v1/student-classes/7/contract-amendment/price');
    expect(init.method).toBe('POST');
    expect(JSON.parse(init.body)).toEqual({
      first_type: 'one_on_one', next_type: 'one_on_two', class_session_id: 11,
      next_rate: 1500, expected_charge: 12700, version: offer.version,
    });
    expect(w.emitted('saved')).toHaveLength(1);
    expect(w.find('input').exists()).toBe(false);
    expect(w.text()).toContain('12,700');
  });

  it('hides the action for ineligible courses and shows a saved split without another edit', async () => {
    expect((await open({ available: false })).text()).toBe('');
    const saved = await open({ available: false, price_segments: [
      { class_type: 'one_on_one', sessions: 1, unit_price: 2200, amount: 2200 },
      { class_type: 'one_on_two', sessions: 7, unit_price: 1500, amount: 10500 },
    ] });
    expect(saved.find('button').exists()).toBe(false);
    expect(saved.text()).toContain('12,700');
  });

  it('excludes the first and same-day boundaries, fractions, zero and unchanged fees', async () => {
    const w = await open({ ...offer, lessons: [offer.lessons[0], { ...offer.lessons[1], date: offer.lessons[0].date }, ...offer.lessons.slice(2)] });
    await w.get('button').trigger('click');
    expect(w.text()).toContain('只能從當天第一堂起改價');
    expect(w.find('option[value="10"]').exists()).toBe(false);
    expect(w.find('option[value="11"]').exists()).toBe(false);
    await w.get('[aria-label="開始改價的堂次"]').setValue('12');
    await w.get('[aria-label="原計價班型"]').setValue('one_on_one');
    for (const value of ['0', '1.1', '2200', '-1', '1e3', '999999']) {
      await w.get('input').setValue(value);
      await w.get('form').trigger('submit');
    }
    expect(authedFetch).toHaveBeenCalledTimes(1);
    expect(w.emitted('saved')).toBeUndefined();
  });

  it('never submits an offer from a previous branch, or signals success on stale prices', async () => {
    const w = await open();
    await fill(w);
    authedFetch.mockResolvedValueOnce(reply({ message: '請重新核對帳務' }, false));
    await w.get('form').trigger('submit');
    await flushPromises();
    expect(w.get('[role="alert"]').text()).toContain('請重新核對帳務');
    invalidateRequestScope();
    await w.get('form').trigger('submit');
    expect(authedFetch).toHaveBeenCalledTimes(2);
    expect(w.emitted('saved')).toBeUndefined();
  });
});
