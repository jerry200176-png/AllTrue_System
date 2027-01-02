import { afterEach, describe, expect, it, vi } from 'vitest';
import { flushPromises, mount } from '@vue/test-utils';
import ExamGradesPage from '../../pages/ExamGradesPage.vue';

vi.mock('../../supabase', () => ({
  supabase: { auth: { getSession: async () => ({ data: { session: null } }) } },
}));

const presets = [
  { from: 3, through: 6, names: ['國語', '英文', '數學', '社會', '自然'] },
  { from: 1, through: 6, names: ['國語', '數學'] },
  { from: 3, through: 9, names: ['國文', '英文', '數學', '社會', '自然'] },
  { from: 3, through: 12, names: ['國文', '英文', '數學'] },
  { from: 1, through: 12, names: ['國文', '數學'] },
];
let page;
const sends = [];
const dialog = () => document.querySelector('[role=dialog]');
const byText = text => [...(dialog() || document).querySelectorAll('button')].find(b => b.textContent.trim() === text);
const names = () => [...dialog().querySelectorAll('[data-testid=exam-chosen-subject]')].map(e => e.textContent.trim());
const click = async el => { el.click(); await flushPromises(); };
const grade = n => click(dialog().querySelectorAll('.exam-grade-option input')[n - 1]);
const type = async (el, text) => {
  el.value = text;
  el.dispatchEvent(new Event('input', { bubbles: true }));
  await flushPromises();
};
async function open(templates = presets) {
  vi.stubGlobal('fetch', vi.fn(async (url, opts = {}) => {
    if (opts.method === 'POST') sends.push(JSON.parse(opts.body));
    return { ok: true, json: async () => ({ data: [], meta: { subject_presets: templates } }) };
  }));
  page = mount(ExamGradesPage, { props: { branchId: 1, userRole: 'director' }, attachTo: document.body });
  await flushPromises();
  await click(byText('開新段考'));
  await type(dialog().querySelector('#exam-form-title'), '第一次段考');
}
afterEach(() => { page?.unmount(); sends.length = 0; vi.unstubAllGlobals(); document.body.innerHTML = ''; });

describe('new exam subjects by grade', () => {
  it.each([[1, 1], [2, 1], [3, 0], [6, 0], [7, 2], [9, 2], [10, 3], [12, 3]])('previews and creates exactly the names for grade %i', async (id, row) => {
    await open();
    await grade(id);
    expect(names()).toEqual(presets[row].names);
    expect(dialog().textContent).not.toContain('地科');
    await click(byText('建立'));
    expect(sends).toHaveLength(1);
    expect(sends[0].subjects).toEqual(presets[row].names.map((name, sort_order) => ({ name, sort_order })));
  });

  it('uses the API list and changes only untouched defaults when switching grades', async () => {
    await open([{ from: 1, through: 2, names: ['語文'] }, ...presets]);
    await grade(2);
    expect(names()).toEqual(['語文']);
    await grade(12);
    expect(names()).toEqual(['國文', '數學']);
    expect(dialog().textContent).toContain('共用');
    await grade(2);
    expect(names()).toEqual(['國文', '英文', '數學']);
    await click(byText('加科目'));
    await click(byText('歷史'));
    await click(byText('地理'));
    await click(dialog().querySelector('[aria-label="移除英文"]'));
    await grade(7);
    expect(names()).toEqual(['國文', '數學', '歷史', '地理']);
    await click(byText('建立'));
    expect(sends[0].subjects.map(s => s.name)).toEqual(['國文', '數學', '歷史', '地理']);
  });

  it('lets a director add a local subject, rejects an empty list and supports an explicit reset', async () => {
    await open();
    await grade(1);
    for (const name of ['國語', '數學']) await click(dialog().querySelector('[aria-label="移除' + name + '"]'));
    await click(byText('建立'));
    expect(sends).toHaveLength(0);
    expect(dialog().textContent).toContain('至少要有一個科目');
    await click(byText('依年級重設'));
    expect(names()).toEqual(['國語', '數學']);
    await click(byText('加科目'));
    await click(byText('自訂科目'));
    await type(dialog().querySelector('input[aria-label^="科目 "]'), '生活');
    await grade(2);
    await click(byText('建立'));
    expect(sends[0].subjects.map(s => s.name)).toEqual(['國語', '數學', '生活']);
  });

  it('can still select subjects with an older API and never silently creates a duplicate', async () => {
    await open([]);
    await grade(7);
    expect(dialog().textContent).toContain('暫時讀不到年級預設');
    await click(byText('加科目'));
    await click(byText('物理'));
    await click(byText('自訂科目'));
    const field = dialog().querySelector('input[aria-label^="科目 "]');
    await type(field, '物理');
    await click(byText('建立'));
    expect(dialog().textContent).toContain('科目名稱重複');
    expect(sends).toHaveLength(0);
    await type(field, '歷史');
    await click(byText('建立'));
    expect(sends[0].subjects.map(s => s.name)).toEqual(['物理', '歷史']);
  });
});
