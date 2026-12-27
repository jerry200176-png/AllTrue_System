import { afterEach, describe, it, expect, vi } from 'vitest';
import { mount } from '@vue/test-utils';
import EvaluationDictation from '../EvaluationDictation.vue';

afterEach(() => vi.unstubAllGlobals());

describe('EvaluationDictation', () => {
  it('sends the sorted fields up and keeps what matched no field for the teacher', async () => {
    const w = mount(EvaluationDictation);
    expect(w.find('[data-testid="lr-dictation-listen"]').exists()).toBe(false); // this browser cannot listen: typing or the keyboard mic still works
    expect(w.find('[data-testid="lr-dictation-fill"]').attributes('disabled')).toBeDefined();

    await w.find('textarea').setValue('他今天有點累，授課進度 多項式乘法，上課狀況普通');
    await w.find('[data-testid="lr-dictation-fill"]').trigger('click');

    expect(w.emitted('fill')).toEqual([[{ Progress: '多項式乘法', Performance: 'average' }]]);
    expect(w.find('textarea').element.value).toBe('他今天有點累');
    expect(w.find('[data-testid="lr-dictation-status"]').text()).toContain('已填 2 格');
  });

  it('fills nothing when no label was said', async () => {
    const w = mount(EvaluationDictation);
    await w.find('textarea').setValue('他今天有點累');
    await w.find('[data-testid="lr-dictation-fill"]').trigger('click');
    expect(w.emitted('fill')).toBeUndefined();
    expect(w.find('[data-testid="lr-dictation-status"]').text()).toContain('沒對到格子');
  });

  it('adds what the browser heard to the box', async () => {
    let heard;
    vi.stubGlobal('SpeechRecognition', class { start() { heard = this; } stop() { this.onend(); } abort() {} });
    const w = mount(EvaluationDictation);
    await w.find('[data-testid="lr-dictation-listen"]').trigger('click');
    expect(heard.lang).toBe('zh-TW');
    heard.onresult({ resultIndex: 0, results: [Object.assign([{ transcript: '授課進度 配方法' }], { isFinal: true })] });
    await w.vm.$nextTick();
    expect(w.find('textarea').element.value).toBe('授課進度 配方法，');
  });
});
