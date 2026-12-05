import { describe, it, expect } from 'vitest';
import { readFileSync } from 'node:fs';
import { resolve, dirname } from 'node:path';
import { fileURLToPath } from 'node:url';

const __dirname = dirname(fileURLToPath(import.meta.url));
const source = readFileSync(resolve(__dirname, '../../pages/TeachersList.vue'), 'utf8');

describe('TeachersList status workspace accessibility', () => {
  it('connects each status tab to its controlled panel', () => {
    // AtTabs derives teachers-tab-{value} / teachers-panel-{value} from id-prefix
    expect(source).toContain('id-prefix="teachers"');
    for (const v of ['active', 'pending', 'suspended']) expect(source).toContain(`value: '${v}'`);
  });

  it('keeps the selected status content in a labelled tabpanel', () => {
    expect(source).toContain(':id="`teachers-panel-${tab}`"');
    expect(source).toContain(':aria-labelledby="`teachers-tab-${tab}`"');
    expect(source).toContain('role="tabpanel"');
    expect(source).toContain('tabindex="0"');
  });

  it('uses semantic status colors and readable RFID identifiers', () => {
    expect(source).toContain('class="badge badge--pending"');
    expect(source).toContain('class="badge badge--suspended"');
    expect(source).toContain('color: var(--ds-warning);');
    expect(source).toContain('color: var(--ds-ink-secondary);');
    expect(source).toContain('font-variant-numeric: tabular-nums;');
  });

  it('labels teacher management modal surfaces as dialogs', () => {
    const dialogs = source.match(/<DialogContent\b[\s\S]*?<\/DialogContent>/g) ?? [];
    expect(dialogs).toHaveLength(2);
    expect(dialogs.map(dialog => ({
      titles: (dialog.match(/<DialogTitle\b/g) ?? []).length,
      descriptions: (dialog.match(/<DialogDescription\b/g) ?? []).length,
    }))).toEqual([{ titles: 1, descriptions: 1 }, { titles: 1, descriptions: 1 }]);
    expect(source).toContain('<Dialog :open="showModal || showAddModal"');
    expect(source).toContain("{{ isEditing ? '編輯老師' : '新增老師' }}</DialogTitle>");
    expect(source).toContain('@close-auto-focus="restoreTeacherFormTrigger"');
    expect(source).toContain('<Dialog :open="showBulkModal"');
    expect(source).toContain('批次新增老師</DialogTitle>');
    expect(source).toContain('for="teacher-bulk-input"');
    expect(source).toContain('aria-describedby="teacher-bulk-hint"');
    expect(source).toContain('@click="closeModal">取消</Button>');
    expect(source).toContain('type="submit" form="teacher-editor-form"');
    expect(source).toContain('@submit.prevent="submitForm"');
    expect(source).toContain('@click="copyBulkCredentials"');
    expect(source).toContain('@click="downloadBulkCredentialsCsv"');
    expect(source).toContain('@click="refillBulkWithFailedRows"');
    expect(source).toContain('@click="closeBulkModal">關閉</Button>');
    expect(source).toContain('@click="submitBulkTeachers"');
  });

  it('associates teacher filters with their visible labels', () => {
    expect(source).toContain('<label for="teachers-search">搜尋（姓名／電話）</label>');
    expect(source).toContain('id="teachers-search"');
    expect(source).not.toContain('id="teachers-status-filter"');
    expect(source).toContain('<label for="teachers-subject-filter">科目</label>');
    expect(source).toContain('id="teachers-subject-filter"');
  });

  it('keeps the current results visible and ignores stale search responses', () => {
    expect(source).toContain('shouldShowInitialListSkeleton(loading.value, teachers.value)');
    expect(source).toContain('isCurrentListRequest(requestId, loadRequestId)');
    expect(source).toContain('let rankRequestId = 0;');
  });
});
