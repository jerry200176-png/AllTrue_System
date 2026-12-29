// in-app #665: finished, fully paid contracts fold behind one line; anything still needing the director stays in view.
import { it, expect, vi, afterEach } from 'vitest';
import { mount, flushPromises } from '@vue/test-utils';
import AccountingLedgerModal from '../AccountingLedgerModal.vue';

afterEach(() => { vi.unstubAllGlobals(); localStorage.clear(); document.body.innerHTML = ''; });

const course = (id, over = {}) => ({ id, subject: `科目${id}`, schedule_mode: 'count', charge: 4400, paid: true, stop: true, package_id: null, start_date: '2026-01-01', end_date: '2026-02-01', ...over });
const lines = () => document.body.querySelectorAll('[data-testid="contract-line"]').length;
const toggle = () => document.body.querySelector('[data-testid="ledger-done-contracts-toggle"]');

function mountLedger(courses, props = {}) {
  localStorage.setItem('alltrue_session', JSON.stringify({ access_token: 't', user: { role: 'director' } }));
  // every paid course has its confirmed payment on record, except the flag-only one
  const receipts = courses.filter((c) => c.paid && !c.flagOnly).map((c) => ({ report_id: 100 + c.id, student_class_id: c.id, status: 'confirmed', amount: 4400, payment_date: '2026-01-05' }));
  const payload = { summary: {}, scope: { student_class_id: null }, anomalies: [], courses, receipts, invoices: [] };
  vi.stubGlobal('fetch', vi.fn(async (url) => (String(url).startsWith('/api/v1/accounting/ledger')
    ? { ok: true, status: 200, json: async () => payload } : { ok: true, status: 200, json: async () => ([]) })));
  return mount(AccountingLedgerModal, { attachTo: document.body, props: { show: true, studentId: 1, branchId: 1, studentWide: true, ...props }, global: { renderStubDefaultSlot: true, stubs: { Transition: false, teleport: true } } });
}

it('folds old paid contracts, keeps unpaid, flag-only and still-running ones, and opens on click', async () => {
  const w = mountLedger([
    course(1), course(2), course(3),
    course(4, { paid: false }), // not paid
    course(5, { flagOnly: true }), // paid mark only, no payment on record: needs review
    course(6, { end_date: '2099-01-01' }), // still running
    course(7, { stop: false, remaining_sessions: 2 }), // count contract with lessons left
    course(9, { stop: false, remaining_sessions: 0 }), // used up, never closed: folds
    course(8, { record_block: { code: 'month_partly_billed', message: 'x' } }), // the card shows a warning
  ]);
  await flushPromises();
  expect(lines()).toBe(5);
  expect(toggle().textContent).toContain('已結清的舊合約（4）');
  toggle().click();
  await flushPromises();
  expect(lines()).toBe(9);
  w.unmount();
});

it('does not fold a single old contract, nor the contract the drawer was opened on', async () => {
  let w = mountLedger([course(1), course(4, { paid: false })]);
  await flushPromises();
  expect(lines()).toBe(2);
  expect(toggle()).toBeNull();
  w.unmount();
  document.body.innerHTML = '';
  w = mountLedger([course(1), course(2), course(3)], { studentId: null, studentClassId: 2, studentWide: false });
  await flushPromises();
  expect(lines()).toBe(1);
  expect(toggle().textContent).toContain('（2）');
  w.unmount();
});
