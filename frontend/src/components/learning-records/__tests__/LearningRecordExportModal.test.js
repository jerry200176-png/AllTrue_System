import { afterEach, describe, it, expect, vi } from 'vitest';
import { flushPromises, mount } from '@vue/test-utils';

vi.mock('../../../supabase', () => ({ supabase: { auth: { getSession: vi.fn() } } }));
vi.mock('../../../lib/learningRecordExport', () => ({ exportStudentCards: vi.fn() }));

import LearningRecordExportModal from '../LearningRecordExportModal.vue';
import { supabase } from '../../../supabase';
import { exportStudentCards } from '../../../lib/learningRecordExport';

afterEach(() => {
  vi.clearAllMocks();
  vi.unstubAllGlobals();
});

describe('LearningRecordExportModal', () => {
  it.each([7, 8])('keeps the chosen student across export pages and stops on another id (%s)', async secondId => {
    supabase.auth.getSession.mockResolvedValue({ data: { session: { access_token: 'synthetic' } } });
    const record = { id: 8, student_id: 7, student_name: '合成同名', SessionDate: '2026-10-05' };
    const fetchPages = vi.fn()
      .mockResolvedValueOnce({ ok: true, json: async () => ({ data: [record], has_more: true, next_before_id: 8 }) })
      .mockResolvedValueOnce({ ok: true, json: async () => ({ data: [{ ...record, id: 5, student_id: secondId }], has_more: false }) });
    vi.stubGlobal('fetch', fetchPages);
    const w = mount(LearningRecordExportModal, { props: { branchId: 2, studentName: '合成同名', studentId: 7 }, attachTo: document.body });
    try {
      await flushPromises();
      const dialog = document.body.querySelector('[role="dialog"]');
      expect(dialog.textContent).toContain('只匯出「合成同名」');
      dialog.querySelector('button[type="submit"]').click();
      await flushPromises();
      expect(fetchPages).toHaveBeenCalledTimes(2);
      for (const [url] of fetchPages.mock.calls) {
        const q = new URL(url, 'https://example.test').searchParams;
        expect(q.get('student_id')).toBe('7');
        expect(q.has('student_name')).toBe(false);
      }
      expect(exportStudentCards).toHaveBeenCalledTimes(secondId === 7 ? 1 : 0);
    } finally { w.unmount(); }
  });

  it('renders with a prefilled date range and emits close on cancel', async () => {
    const w = mount(LearningRecordExportModal, { props: { branchId: 1 }, attachTo: document.body });
    try {
      await flushPromises();
      const dialog = document.body.querySelector('[role="dialog"]');
      expect(dialog.textContent).toContain('匯出學習評量圖');
      const [start, end] = dialog.querySelectorAll('input[type="date"]');
      expect(start.value).toMatch(/^\d{4}-\d{2}-01$/);
      expect(end.value).toMatch(/^\d{4}-\d{2}-\d{2}$/);
      expect(start.labels[0].textContent).toBe('開始日期');
      expect(end.labels[0].textContent).toBe('結束日期');
      dialog.querySelector('button[data-variant="outline"]').click();
      expect(w.emitted('close')).toHaveLength(1);
    } finally {
      w.unmount();
    }
  });

  it('collects every page in the selected student and course scope before exporting', async () => {
    supabase.auth.getSession.mockResolvedValue({ data: { session: { access_token: 'synthetic' } } });
    const records = [
      { id: 2, student_id: 7, student_name: '測試學生甲', SessionDate: '2026-10-06' },
      { id: 1, student_id: 7, student_name: '測試學生甲', SessionDate: '2026-10-05' },
    ];
    const fetchPages = vi.fn()
      .mockResolvedValueOnce({ ok: true, json: async () => ({ data: [records[0]], has_more: true, next_before_id: 2 }) })
      .mockResolvedValueOnce({ ok: true, json: async () => ({ data: [records[1]], has_more: false }) });
    vi.stubGlobal('fetch', fetchPages);
    const w = mount(LearningRecordExportModal, {
      props: { branchId: 2, studentName: '測試學生甲', studentClassIds: [12, 18], studentLabel: '學生甲的課程' },
      attachTo: document.body,
    });
    try {
      await flushPromises();
      const dialog = document.body.querySelector('[role="dialog"]');
      expect(dialog.textContent).toContain('符合姓名「測試學生甲」');
      dialog.querySelector('button[type="submit"]').click();
      await flushPromises();
      const queries = fetchPages.mock.calls.map(([url]) => new URL(url, 'https://example.test').searchParams);
      expect(queries.map(params => params.get('before_id'))).toEqual(['0', '2']);
      for (const params of queries) {
        expect(params.get('branch_id')).toBe('2');
        expect(params.get('student_class_ids')).toBe('12,18');
        expect(params.get('student_name')).toBe('測試學生甲');
        expect(params.get('status')).toBe('approved');
      }
      expect(exportStudentCards).toHaveBeenCalledTimes(1);
      expect(exportStudentCards.mock.calls[0][0].groupedRecords[0].records).toEqual([records[1], records[0]]);
    } finally {
      w.unmount();
    }
  });

  it('cancels a pending request and ignores records delivered after closing', async () => {
    supabase.auth.getSession.mockResolvedValue({ data: { session: { access_token: 'synthetic' } } });
    const pending = Promise.withResolvers();
    const fetchPage = vi.fn().mockReturnValue(pending.promise);
    vi.stubGlobal('fetch', fetchPage);
    const w = mount(LearningRecordExportModal, { attachTo: document.body });
    try {
      await flushPromises();
      const dialog = document.body.querySelector('[role="dialog"]');
      dialog.querySelector('button[type="submit"]').click();
      await flushPromises();
      const { signal } = fetchPage.mock.calls[0][1];
      const cancel = dialog.querySelector('button[data-variant="outline"]');
      expect(cancel.disabled).toBe(false);
      cancel.click();
      expect(w.emitted('close')).toHaveLength(1);
      expect(signal.aborted).toBe(true);
      pending.resolve({ ok: true, json: async () => ({ data: [{ student_name: '不應下載' }] }) });
      await flushPromises();
      expect(exportStudentCards).not.toHaveBeenCalled();
    } finally {
      w.unmount();
    }
  });
});
