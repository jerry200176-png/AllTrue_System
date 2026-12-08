import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { DOMWrapper, flushPromises, mount } from '@vue/test-utils';
import LearningRecordsPage from '../../pages/LearningRecordsPage.vue';

// TrueFit V1 (#4970): the editor shows the previous lesson's 下次要驗收什麼 and grades it into CheckResult.
vi.mock('../../supabase', () => ({ supabase: { auth: { getSession: vi.fn(async () => ({ data: { session: { access_token: 'fixture-token' } } })) } } }));

const record = {
  id: 501, Status: 'approved', student_id: 1, StudentClassID: 10, ClassSessionID: 1501, TeacherID: 9001,
  student_name: '測試學生', Subject: '數學', SessionDate: '2026-11-01', StartTime: '10:00', EndTime: '11:00', Progress: '已儲存進度',
};
const json = (body) => new Response(JSON.stringify(body), { status: 200, headers: { 'Content-Type': 'application/json' } });
const modal = () => new DOMWrapper(document.body).find('.lr-modal--learning-form');
let wrapper, previousCheck, saved;

beforeEach(() => {
  localStorage.clear();
  saved = [];
  previousCheck = { id: 400, session_date: '2026-10-25', next_check: '移項三題' };
  vi.stubGlobal('fetch', vi.fn(async (url, init) => {
    const u = String(url);
    if (u.includes('/latest-approved-summary')) return previousCheck === 'fail' ? new Response('{}', { status: 500 }) : json({ summary: null, previous_check: previousCheck });
    if (u.includes('/learning-records?')) return json({ data: [record], current_page: 1, last_page: 1, total: 1, status_counts: { approved: 1, pending: 0 } });
    if (u.endsWith('/learning-records/501')) {
      const sent = JSON.parse(init?.body || '{}');
      saved.push(sent);
      return json({ ...record, ...sent, StudentID: sent.StudentID, Status: 'pending' });
    }
    return json({ data: [] });
  }));
});
afterEach(() => { wrapper?.unmount(); wrapper = null; vi.restoreAllMocks(); vi.unstubAllGlobals(); document.body.innerHTML = ''; });

async function openEditor() {
  window.innerWidth = 1440;
  wrapper = mount(LearningRecordsPage, { props: { branchId: 1, userRole: 'director', userId: 9001 }, attachTo: document.body });
  await flushPromises();
  await wrapper.find('#lr-review-tab-approved').trigger('click'); await flushPromises();
  const edit = wrapper.findAll('button').find(b => b.text() === '編輯評量');
  expect(edit).toBeTruthy();
  await edit.trigger('click'); await flushPromises();
  expect(modal().exists()).toBe(true);
}

it('shows the agreed check and carries it forward on 還不會 when 下次要驗收 is empty', async () => {
  await openEditor();
  const card = modal().get('[data-testid="lr-prev-check"]');
  expect(card.text()).toContain('上次約定驗收：移項三題（10/25）');
  expect(card.findAll('label').map(l => l.text())).toEqual(['獨立完成', '需要提示', '還不會']);
  await card.get('input[value="not_yet"]').setValue(true);
  expect(modal().get('#lr-editor-next-check').element.value).toBe('移項三題');
});

it('never overwrites a check the teacher already wrote, and hides the card without a previous check', async () => {
  await openEditor();
  await modal().get('#lr-editor-next-check').setValue('去括號');
  await modal().get('[data-testid="lr-prev-check"] input[value="not_yet"]').setValue(true);
  expect(modal().get('#lr-editor-next-check').element.value).toBe('去括號');
  wrapper.unmount(); wrapper = null; document.body.innerHTML = '';
  previousCheck = { id: 400, session_date: '2026-10-25', next_check: '' };
  await openEditor();
  expect(modal().find('[data-testid="lr-prev-check"]').exists()).toBe(false);
});

it('sends the graded check id but still closes after a save with no later edits', async () => {
  await openEditor();
  await modal().get('[data-testid="lr-prev-check"] input[value="independent"]').setValue(true);
  await modal().get('form').trigger('submit'); await flushPromises();
  expect(saved).toHaveLength(1);
  expect(saved[0]).toMatchObject({ CheckResult: 'independent', check_of_record_id: 400, check_text: '移項三題' });
  expect(modal().exists()).toBe(false); // #6094: the payload's extra key must not look like an unsaved edit
});

it('asks again when the saved result graded another check, keeps it for the same check, and can be cleared (#6094)', async () => {
  Object.assign(record, { CheckResult: 'independent', CheckOfRecordID: 399 });
  try {
    await openEditor();
    expect(modal().get('[data-testid="lr-prev-check"] input[value="independent"]').element.checked).toBe(false);
    wrapper.unmount(); wrapper = null; document.body.innerHTML = '';
    record.CheckOfRecordID = 400;
    await openEditor();
    const card = modal().get('[data-testid="lr-prev-check"]');
    expect(card.get('input[value="independent"]').element.checked).toBe(true);
    // The kept result grades the text the card shows, and that text is what gets sent.
    await modal().get('form').trigger('submit'); await flushPromises();
    expect(saved.at(-1)).toMatchObject({ CheckResult: 'independent', check_of_record_id: 400, check_text: '移項三題' });
    wrapper.unmount(); wrapper = null; document.body.innerHTML = '';
    await openEditor();
    await modal().get('[data-testid="lr-prev-check"] [data-testid="lr-check-clear"]').trigger('click');
    const card2 = modal().get('[data-testid="lr-prev-check"]');
    expect(card2.findAll('input:checked')).toHaveLength(0);
    expect(card2.find('[data-testid="lr-check-clear"]').exists()).toBe(false);
  } finally {
    delete record.CheckResult; delete record.CheckOfRecordID;
  }
});

it('keeps the form when a picked result cannot be confirmed because the previous check failed to load (#6094)', async () => {
  Object.assign(record, { CheckResult: 'independent', CheckOfRecordID: 400 });
  previousCheck = 'fail';
  try {
    await openEditor();
    await modal().get('form').trigger('submit'); await flushPromises();
    expect(saved).toHaveLength(0);
    expect(modal().exists()).toBe(true);
    expect(modal().text()).toContain('上一堂的驗收還沒載入');
  } finally {
    delete record.CheckResult; delete record.CheckOfRecordID;
  }
});
