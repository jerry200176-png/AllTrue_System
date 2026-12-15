// uiux #4659 step 7: 續課 on a course row opens the renewal form in the right-side sheet, no page jump.
import { describe, it, expect, vi, afterEach } from 'vitest';
import { shallowMount, mount, flushPromises } from '@vue/test-utils';
import { askConfirm, settleConfirm } from '../../composables/useConfirmDialog';
import ConfirmDialogHost from '../course-management/ConfirmDialogHost.vue';
import CourseManagement from '../../pages/CourseManagement.vue';
import PurchaseSessionsModal from '../course-management/PurchaseSessionsModal.vue';

const authed = vi.hoisted(() => ({ authedFetch: vi.fn(), getAccessToken: vi.fn(async () => 'tok') }));
vi.mock('../../lib/authedFetch', async (orig) => ({ ...(await orig()), ...authed }));

let wrapper;
afterEach(() => { wrapper?.unmount(); vi.unstubAllGlobals(); document.body.innerHTML = ''; });
async function open() {
  vi.stubGlobal('fetch', vi.fn(async () => ({ ok: false, status: 503, json: async () => ({}), text: async () => '{}' })));
  wrapper = shallowMount(CourseManagement, { props: { branchId: 7, userRole: 'director' } });
  await flushPromises();
  return wrapper.vm.$.setupState;
}
const session = { id: 810001, student_id: 810001, student_name: 'S', subject: 'math', class_type: 'regular', payment_type: 'session', sessions_purchased: 8, sessions_used: 8, rate_per_30min: 1000, rate_unit: 'session' };

describe('row 續課 opens in the side sheet', () => {
  it('plain session course: sheet placement, no navigate emit', async () => {
    const s = await open();
    s.openCommercialPurchaseEntry(session);
    expect(s.showPurchaseModal).toBe(true);
    expect(s.purchaseAsSheet).toBe(true);
    expect(s.purchaseForm.price_per_session).toBe(1200);
    expect(wrapper.emitted('navigate')).toBeUndefined();
  });

  it('monthly and tutoring renewals keep their existing hop', async () => {
    const s = await open();
    s.openCommercialPurchaseEntry({ ...session, payment_type: 'monthly' });
    s.openCommercialPurchaseEntry({ ...session, class_type: 'tutoring' });
    expect(wrapper.emitted('navigate')).toHaveLength(2);
    expect(s.purchaseAsSheet).toBe(false);
  });

  it('other entries to the purchase form stay centered', async () => {
    const s = await open();
    s.openCommercialPurchaseEntry(session);
    s.showPurchaseModal = false;
    s.openPurchaseModal(session);
    expect(s.purchaseAsSheet).toBe(false);
  });
});

describe('renewal confirmation belongs to its current page', () => {
  let host;
  afterEach(() => { settleConfirm(false); host?.unmount(); });
  async function preview() {
    const s = await open();
    host = mount(ConfirmDialogHost, { attachTo: document.body });
    s.openCommercialPurchaseEntry({ ...session, student_name: '測試甲', teacher_id: 3 });
    const slots = [{ day: 2, start_time: '14:30', duration_minutes: 45 }];
    Object.assign(s.purchaseForm, { sessions: 2, start_date: '2027-01-05', day_time_slots: slots });
    authed.authedFetch.mockClear();
    authed.authedFetch.mockResolvedValueOnce({ ok: true, json: async () => ({
      preview_id: 'preview', state_hash: 'state', mode: 'purchase_batch', severity: 'ok',
      source_course: { id: session.id }, proposed_course: { teacher_id: 3, sessions: 2, charge: 2400 },
      schedule: { created_sessions: 2, first_session_date: '2027-01-05', last_session_date: '2027-01-12', day_time_slots: slots },
      billing: { amount_due: 2400 },
    }) });
    const pending = s.submitPurchaseSessions();
    await flushPromises();
    expect(document.body.textContent).toContain('測試甲');
    expect(document.body.textContent).toContain('2,400');
    return { pending };
  }
  it.each(['logout', 'campus', 'role', 'close'])('clears the old preview on %s, including in a new host', async change => {
    const { pending } = await preview();
    if (change === 'logout') { wrapper.unmount(); wrapper = null; }
    if (change === 'campus') await wrapper.setProps({ branchId: 8 });
    if (change === 'role') await wrapper.setProps({ userRole: 'teacher' });
    if (change === 'close') wrapper.vm.$.setupState.showPurchaseModal = false;
    host.unmount();
    host = mount(ConfirmDialogHost, { attachTo: document.body });
    await flushPromises();
    expect(document.body.textContent).not.toContain('測試甲');
    expect(document.body.querySelector('[role="alertdialog"]')).toBeNull();
    await pending;
    expect(authed.authedFetch.mock.calls.some(([url]) => url.endsWith('renewal-confirm'))).toBe(false);
  });
  it('leaves another page’s later confirmation alone', async () => {
    const { pending } = await preview();
    const other = askConfirm('另一頁的確認');
    wrapper.unmount(); wrapper = null;
    await flushPromises();
    expect(document.body.textContent).toContain('另一頁的確認');
    settleConfirm(true);
    expect(await other).toBe(true);
    await pending;
  });
});

describe('sheet submit', () => {
  it('success closes the sheet, posts purchase-batch, and the list reloads quietly with no navigate', async () => {
    authed.authedFetch.mockImplementation(async (url) => ({
      ok: true, status: 200,
      json: async () => (String(url).includes('purchase-batch') ? { new_course: { id: 810002, session_count: 8, created_sessions: 8, paid: 0 } } : {}),
    }));
    const s = await open();
    s.openCommercialPurchaseEntry(session);
    authed.authedFetch.mockClear();
    await s.submitPurchaseSessions();
    await flushPromises();
    const urls = authed.authedFetch.mock.calls.map((c) => c[0]);
    expect(urls[0]).toBe('/api/v1/student-classes/810001/purchase-batch');
    expect(JSON.parse(authed.authedFetch.mock.calls[0][1].body)).toMatchObject({ sessions: 8, mode: 'new_purchase', price_per_session: 1200 });
    expect(s.showPurchaseModal).toBe(false);
    expect(wrapper.emitted('navigate')).toBeUndefined();
  });

  it('prefills the weekly times and sends only the edited schedule on a normal renewal', async () => {
    const s = await open();
    s.openCommercialPurchaseEntry({ ...session, day_time_slots: [{ day: 1, start_time: '09:00', duration_hours: 0.8, duration_minutes: 45 }, { day: 4, start_time: '17:00', duration_hours: 1.3, duration_minutes: 75 }] });
    expect(s.purchaseForm.original_slots.map(slot => slot.duration_minutes)).toEqual([45, 75]);
    expect(s.purchaseForm.day_time_slots).toBeNull();
    const slots = [{ ...s.purchaseForm.original_slots[0], day: 3 }, s.purchaseForm.original_slots[1]];
    s.purchaseForm.day_time_slots = slots;
    authed.authedFetch.mockClear();
    await s.submitPurchaseSessions();
    expect(JSON.parse(authed.authedFetch.mock.calls[0][1].body).day_time_slots).toEqual([
      { day: 3, start_time: '09:00', duration_minutes: 45 }, { day: 4, start_time: '17:00', duration_minutes: 75 },
    ]);
  });

  it.each([
    ['sessions', 0, '請輸入正確堂數'],
    ['start_date', '', '請選擇新批次開始日期'],
  ])('validates %s before submitting the renewal', async (field, value, message) => {
    const s = await open();
    s.openCommercialPurchaseEntry(session);
    s.purchaseForm[field] = value;
    await flushPromises();
    authed.authedFetch.mockClear();
    await s.submitPurchaseSessions();
    expect(s.purchaseError).toBe(message);
    expect(s.showPurchaseModal).toBe(true);
    expect(authed.authedFetch).not.toHaveBeenCalled();
  });

  it('uses the confirmed values when authentication finishes later', async () => {
    const s = await open();
    s.openCommercialPurchaseEntry(session);
    Object.assign(s.purchaseForm, { sessions: 8, start_date: '2026-12-14',
      day_time_slots: [{ day: 2, start_time: '14:30', duration_minutes: 45 }] });
    let finishAuth;
    authed.getAccessToken.mockImplementationOnce(() => new Promise(resolve => { finishAuth = resolve; }));
    authed.authedFetch.mockClear();
    const pending = s.submitPurchaseSessions();
    s.purchaseForm.sessions = 12;
    s.purchaseForm.start_date = '2026-12-21';
    s.purchaseForm.price_per_session = 1900;
    s.purchaseForm.day_time_slots[0].start_time = '16:00';
    finishAuth('tok');
    await pending;
    expect(JSON.parse(authed.authedFetch.mock.calls[0][1].body)).toMatchObject({
      sessions: 8, start_date: '2026-12-14', price_per_session: 1200,
      day_time_slots: [{ day: 2, start_time: '14:30', duration_minutes: 45 }],
    });
  });

  it('failure keeps the sheet open', async () => {
    authed.authedFetch.mockImplementation(async () => ({ ok: false, status: 422, json: async () => ({ message: 'x' }) }));
    const s = await open();
    s.openCommercialPurchaseEntry(session);
    await s.submitPurchaseSessions();
    expect(s.purchaseError).toBe('x');
    expect(s.showPurchaseModal).toBe(true);
  });
});

describe('PurchaseSessionsModal placement="right"', () => {
  const form = { sessions: 8, start_date: '2026-11-05', student_name: 'S', subject: 'Math', package_op: 'add' };
  const mountSheet = () => mount(PurchaseSessionsModal, { props: { show: true, placement: 'right', form }, attachTo: document.body });

  it('renders inside the sheet; 確認續課 emits submit, 取消 emits close, state kept', async () => {
    wrapper = mountSheet();
    const panel = document.querySelector('.at-dialog__panel--sheet');
    expect(panel).not.toBeNull();
    expect(panel.textContent).toContain('確認續課');
    [...panel.querySelectorAll('button')].find((b) => b.textContent.includes('確認續課')).click();
    [...panel.querySelectorAll('button')].find((b) => b.textContent.trim() === '取消').click();
    await flushPromises();
    expect(wrapper.emitted('submit')).toHaveLength(1);
    expect(wrapper.emitted('close')).toHaveLength(1);
    expect(form.sessions).toBe(8);
  });

  it.each(['center', 'right'])('locks course values while a %s renewal is pending', async placement => {
    wrapper = mount(PurchaseSessionsModal, { props: { show: true, placement, submitting: true,
      form: { ...form, price_per_session: 1200 } }, attachTo: document.body });
    const fields = [...document.querySelectorAll('.purchase-sessions-panel .form-group input')];
    expect(fields).toHaveLength(3);
    expect(fields.every(field => field.disabled)).toBe(true);
    await wrapper.setProps({ submitting: false });
    expect(fields.every(field => !field.disabled)).toBe(true);
  });

  it('default placement is unchanged (centered modal)', () => {
    wrapper = mount(PurchaseSessionsModal, { props: { show: true, form }, attachTo: document.body });
    expect(wrapper.find('.modal-overlay').exists()).toBe(true);
    expect(document.querySelector('.at-dialog__panel--sheet')).toBeNull();
  });
});
