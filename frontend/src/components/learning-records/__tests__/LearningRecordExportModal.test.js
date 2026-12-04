import { describe, it, expect, vi } from 'vitest';
import { flushPromises, mount } from '@vue/test-utils';

vi.mock('../../../supabase', () => ({ supabase: { auth: { getSession: vi.fn() } } }));
vi.mock('../../../lib/learningRecordExport', () => ({ exportStudentCards: vi.fn() }));

import LearningRecordExportModal from '../LearningRecordExportModal.vue';

describe('LearningRecordExportModal', () => {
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
});
