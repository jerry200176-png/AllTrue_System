// Billing UX F-5a1: the old table's 改成不收 / 撤銷收款 / 結案 live on the drawer's contract card. The card only
// offers and emits; the page answers with its existing dialogs (same requests, reasons and audit fields).
import { describe, it, expect, vi } from 'vitest';
import { mount, flushPromises } from '@vue/test-utils';
import { readFileSync } from 'node:fs';
import { resolve, dirname } from 'node:path';
import { fileURLToPath } from 'node:url';

vi.mock('../../lib/authedFetch.js', () => ({ authedFetch: async () => ({ ok: true, status: 200, json: async () => ({ sessions: [] }) }), getAccessToken: async () => 'tok' }));
import ContractCard from '../tuition/ContractCard.vue';
import { openCardMenu, menuItem } from './cardMenu.js';

const card = (rowActions) => mount(ContractCard, { props: { focused: true, course: { id: 9, subject: '數學' }, rowActions } });
const page = readFileSync(resolve(dirname(fileURLToPath(import.meta.url)), '../../pages/TuitionCollectionPage.vue'), 'utf8');

describe('ContractCard row actions (F-5a1)', () => {
  it('offers no money action without rowActions', async () => {
    const w = card(null);
    await flushPromises();
    await openCardMenu(w);
    for (const id of ['waive', 'void', 'settle']) expect(menuItem(id)).toBeNull();
  });

  it('shows only the allowed actions and emits the kind', async () => {
    const w = card({ waive: true, void: false, settle: true });
    await flushPromises();
    await openCardMenu(w);
    expect(menuItem('void')).toBeNull();
    menuItem('waive').click();
    await flushPromises();
    await openCardMenu(w);
    menuItem('settle').click();
    expect(w.emitted('row-action')).toEqual([['waive'], ['settle']]);
  });
});

describe('Shared package close explanation (#5494)', () => {
  it('keeps the reason visible expanded and collapsed without hiding money or offering a false close', async () => {
    const reason = '共用方案須整包核對，目前不能只結束其中一門課。';
    const w = mount(ContractCard, { props: { focused: true, course: { id: 91, package_id: 81, subject: '合成共用科目' }, outstanding: 800,
      rowActions: { settle: false, settleBlockedReason: reason, packageCloseReview: true } } });
    try {
      await flushPromises();
      expect(w.get('[data-testid="contract-package-close"]').text()).toBe(reason);
      expect(w.get('[data-testid="contract-money"]').text()).toContain('800');
      await openCardMenu(w);
      expect(menuItem('settle')).toBeNull();
      await w.get('[data-testid="contract-toggle"]').trigger('click');
      expect(w.get('[data-testid="contract-package-close"]').text()).toBe(reason);
      const support = w.get('[data-testid="contract-package-close-review"]');
      expect(support.text()).toBe('結束整個方案');
      expect(support.attributes('aria-describedby')).toBe(w.get('[data-testid="contract-package-close"]').attributes('id'));
      await support.trigger('click');
      expect(w.emitted('row-action')).toEqual([['packageCloseReview']]);
    } finally { w.unmount(); }
  });
});

describe('page wiring (F-5a1)', () => {
  it('derives the drawer actions from the old table rules and reuses the existing dialogs', () => {
    expect(page).toContain("waive: canVoid.value && r.payment_status === 'pending_reconciliation' && Boolean(r.closed_reason)");
    expect(page).toContain('void: canVoid.value && paidGroup && hasVoidableReceipt(r)');
    // Package vs standalone close eligibility is exercised with mounted page behavior in TuitionCollectionPackageClose.test.js.
    expect(page).toContain("if (kind === 'waive') openWaiveDialog(row);");
    expect(page).toContain("else if (kind === 'void') openVoidDialog(row);");
    expect(page).toContain("else if (kind === 'settle') openSettleDialog(row);");
    expect(page).toContain('@row-action="onLedgerRowAction"');
    // keyboard: into the dialog on open, back to the drawer on close
    expect(page).toContain(`document.querySelector('[data-testid="tc-void-dialog"] textarea, [data-testid="tc-waive-dialog"] textarea, [data-testid="tc-settle-confirm"]')?.focus()`);
    expect(page).toContain('ledgerModal.value?.focus()');
  });
});
