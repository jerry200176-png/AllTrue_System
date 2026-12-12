import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { flushPromises, mount } from '@vue/test-utils';

vi.mock('../../../api', () => ({ getParentExamResults: vi.fn(), getParentExamReportable: vi.fn(async () => ({ data: [] })) }));
import { getParentExamResults } from '../../../api';
import ParentExamResults from '../ParentExamResults.vue';

const ROUNDS = [{
  id: 7, title: '第一次段考', exam_date: '2026-10-15', subjects: [
    { name: '國文', max_score: 100, score: 85, is_absent: false, parent_comment: '閱讀進步。\n作文再加油。' },
    { name: '英文', max_score: 100, score: null, is_absent: true, parent_comment: null },
  ],
}];

const wrappers = [];
const mountIt = async () => {
  const w = mount(ParentExamResults, { props: { token: 'tok-a' }, attachTo: document.body });
  wrappers.push(w);
  await flushPromises();
  return w;
};

beforeEach(() => { getParentExamResults.mockReset(); getParentExamResults.mockResolvedValue({ data: ROUNDS }); });
afterEach(() => { wrappers.splice(0).forEach((w) => w.unmount()); document.body.innerHTML = ''; });

describe('ParentExamResults', () => {
  it('shows every year as a transcript: newest term first, old terms kept, blanks never 0, then the teacher\'s words', async () => {
    getParentExamResults.mockResolvedValue({ data: [
      { id: 9, title: '115-1 第二次段考', exam_date: '2026-12-01', grade: 8, subjects: [{ name: '數學', max_score: 100, score: 72, is_absent: false, parent_comment: null }] },
      { ...ROUNDS[0], grade: 8 },
      { id: 3, title: '114-2 第一次段考', exam_date: '2026-03-20', grade: 7, subjects: [{ name: '數學', max_score: 100, score: 0, is_absent: false, parent_comment: null }] },
    ] });
    const w = await mountIt();
    expect(getParentExamResults).toHaveBeenCalledWith('tok-a');
    const terms = w.findAll('[data-testid="transcript-term"]');
    expect(terms.map((t) => t.find('summary').text())).toEqual(['國二上學期・115 學年', '國一下學期・114 學年']);
    expect(terms.map((t) => t.element.open)).toEqual([true, false]);
    expect(terms[0].findAll('tbody tr').map((r) => r.findAll('th,td').map((c) => c.text()))).toEqual([['國文', '85', '—'], ['英文', '缺考', '—'], ['數學', '—', '72']]);
    expect(terms[0].findAll('thead th').map((c) => c.text())).toEqual(['科目', '第一次10/15', '第二次12/01']);
    expect(terms[1].findAll('td').map((c) => c.text())).toEqual(['0']);
    const comment = w.findAll('[data-testid="exam-comment"]');
    expect(comment).toHaveLength(1);
    expect(comment[0].element.textContent).toBe('國文：閱讀進步。\n作文再加油。');
    expect(comment[0].classes()).toContain('tw:whitespace-pre-line');
  });

  it('keeps the words of earlier exams when a newer one has its own', async () => {
    getParentExamResults.mockResolvedValue({ data: [
      { id: 9, title: '第二次段考', exam_date: '2026-12-01', grade: 8, subjects: [{ name: '英文', max_score: 100, score: 90, is_absent: false, parent_comment: '單字有背。' }] }, ROUNDS[0],
    ] });
    const w = await mountIt();
    expect(w.findAll('[data-testid="exam-words"] h4').map((h) => h.text())).toEqual(['老師的話・第二次段考', '老師的話・第一次段考']);
    expect(w.findAll('[data-testid="exam-comment"]')).toHaveLength(2);
  });

  it('renders a comment as text, never as HTML', async () => {
    getParentExamResults.mockResolvedValue({ data: [{ ...ROUNDS[0], subjects: [{ ...ROUNDS[0].subjects[0], parent_comment: '<b>粗體</b>' }] }] });
    const w = await mountIt();
    expect(w.find('[data-testid="exam-comment"] b').exists()).toBe(false);
    expect(w.find('[data-testid="exam-comment"]').text()).toContain('<b>粗體</b>');
  });

  it('shows nothing when there are no rounds, or when the request fails', async () => {
    getParentExamResults.mockResolvedValue({ data: [] });
    expect((await mountIt()).find('[data-testid="parent-exam-results"]').exists()).toBe(false);
    getParentExamResults.mockRejectedValue(Object.assign(new Error('x'), { status: 500 }));
    const w = await mountIt();
    expect(w.find('[data-testid="parent-exam-results"]').exists()).toBe(false);
    expect(w.text()).toBe('');
  });
});
