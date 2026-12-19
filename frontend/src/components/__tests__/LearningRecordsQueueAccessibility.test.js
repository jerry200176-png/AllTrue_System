import { describe, it, expect } from 'vitest';
import { readFileSync } from 'node:fs';
import { resolve, dirname } from 'node:path';
import { fileURLToPath } from 'node:url';

const __dirname = dirname(fileURLToPath(import.meta.url));
const source = readFileSync(resolve(__dirname, '../../pages/LearningRecordsPage.vue'), 'utf8');

describe('LearningRecords review queue accessibility', () => {
  it('exposes director review statuses as a labelled tablist', () => {
    expect(source).toContain('role="tablist" aria-label="主任評量審核佇列"');
    expect(source).toContain('id="lr-review-tab-pending"');
    expect(source).toContain('id="lr-review-tab-changes_requested"');
    expect(source).toContain('id="lr-review-tab-approved"');
    expect(source).toContain('id="lr-review-tab-rejected"');
    // Founder 2026-12-04: one way to send a record back (需修改); old 已退回 rows stay readable.
    expect(source).not.toContain('批次退回'); expect(source).not.toContain('/reject`');
    expect(readFileSync(resolve(__dirname, '../../pages/DirectorDashboard.vue'), 'utf8')).not.toContain('learning-records/${evalItem.id}/reject');
    expect(source).toContain('id="lr-review-tab-all"');
    expect(source).toContain('aria-controls="lr-review-panel"');
  });

  it('exposes teacher filter statuses as a labelled tablist', () => {
    expect(source).toContain('role="tablist" aria-label="老師評量審核狀態"');
    expect(source).toContain('id="lr-teacher-tab-all"');
    expect(source).toContain('id="lr-teacher-tab-pending"');
    expect(source).toContain('id="lr-teacher-tab-changes_requested"');
    expect(source).toContain('id="lr-teacher-tab-approved"');
  });

  it('opens the teacher review queue on actionable pending work', () => {
    expect(source).toContain("const teacherFilterTab = ref('pending');");
  });

  it('keeps the shared review list in one labelled tabpanel', () => {
    expect(source).toContain(":id=\"pageMode === 'records' ? 'lr-review-panel' : undefined\"");
    expect(source).toContain(":role=\"pageMode === 'records' ? 'tabpanel' : undefined\"");
    expect(source).toContain(":tabindex=\"pageMode === 'records' ? 0 : undefined\"");
    expect(source).toContain(":aria-labelledby=\"pageMode === 'records' ? (isDirectorRole ? `lr-review-tab-${reviewTab}` : `lr-teacher-tab-${teacherFilterTab}`) : undefined\"");
  });

  it('keeps filter clearing separate from the expand/collapse control', () => {
    const headerStart = source.indexOf('<SectionCard data-guide="learning-filters"');
    const headerEnd = source.indexOf('<div v-show="showAdvancedFilters"', headerStart);
    const header = source.slice(headerStart, headerEnd);
    const clearControl = header.match(/<Button[^>]+@click="clearAdvancedFilters"[^>]*>/);

    expect(headerStart).toBeGreaterThanOrEqual(0);
    expect(headerEnd).toBeGreaterThan(headerStart);
    expect(header).toContain('<CollapsibleGroup');
    expect(header).toContain('controls="lr-advanced-filters"');
    expect(header).toContain(':expanded="showAdvancedFilters"');
    expect(clearControl).not.toBeNull();
    expect(clearControl[0]).toContain('type="button"');
    expect(clearControl[0]).not.toContain('@toggle');
    expect(header).toContain('#actions>');
  });

  it('exposes every quick filter chip as a real toggle button', () => {
    const start = source.indexOf('data-guide="learning-quick-filters"');
    const end = source.indexOf('data-guide="learning-teacher-login-entry"', start);
    const quickFilters = source.slice(start, end);
    const sharedChip = readFileSync(resolve(__dirname, '../ui/page/FilterChip.vue'), 'utf8');
    const filterButtons = [...quickFilters.matchAll(/<FilterChip\b(?:[^"'<>]|"[^"]*"|'[^']*')*>/g)].map((match) => match[0]);
    const scopeChip = filterButtons.filter((openingTag) => openingTag.includes('data-testid="lr-target-student-scope"'));
    const historyChip = filterButtons.filter((openingTag) => openingTag.includes('data-testid="lr-history-student"'));
    const toggles = filterButtons.filter((openingTag) => !scopeChip.includes(openingTag) && !historyChip.includes(openingTag));

    expect(sharedChip).toMatch(/<button\s+type="button"/);
    expect(sharedChip).toContain(':aria-pressed="props.toggle ? props.active : undefined"');
    expect(sharedChip).toContain('toggle: { type: Boolean, default: true }');
    expect(scopeChip).toHaveLength(1);
    expect(historyChip).toHaveLength(1);
    expect(historyChip[0]).toContain(':toggle="false"');
    expect(historyChip[0]).not.toContain('aria-pressed');
    expect(historyChip[0]).not.toContain('aria-label');
    expect(toggles.length).toBeGreaterThan(0);
    for (const openingTag of toggles) {
      expect(openingTag).toContain(':active=');
      expect(openingTag).not.toContain(':toggle="false"');
    }
    expect(scopeChip[0]).toContain(':toggle="false"');
    expect(scopeChip[0]).toContain(':aria-label="`取消只看');
    expect(scopeChip[0]).not.toContain('aria-pressed');
  });

  it('makes parent-feedback preview chips keyboard-operable disclosures', () => {
    const feedbackButtons = [...source.matchAll(/<button[^>]*:class="\['lr-parent-feedback-chip'[^>]*>/g)]
      .map((match) => match[0]);

    expect(feedbackButtons).toHaveLength(2);
    for (const openingTag of feedbackButtons) {
      expect(openingTag).toContain('type="button"');
      expect(openingTag).toContain(':aria-expanded="feedbackPreviewOpen.has(record.id) ? \'true\' : \'false\'"');
      expect(openingTag).toContain(':aria-label=');
      expect(openingTag).toContain('@click.stop="toggleFeedbackPreview(record)"');
    }
    expect(source).not.toMatch(/<span[^>]*lr-parent-feedback-chip[^>]*>/);
  });

  it('names batch-selection checkboxes with review context', () => {
    const rowCheckboxes = [...source.matchAll(/<input[\s\S]*?type="checkbox"[\s\S]*?>/g)]
      .map((match) => match[0])
      .filter((openingTag) => openingTag.includes('selection.toggle(record.id)'));

    expect(rowCheckboxes).toHaveLength(2);
    for (const openingTag of rowCheckboxes) {
      expect(openingTag).toContain(':aria-label="\'選取\' + (record.student_name || \'未命名學生\')');
      expect(openingTag).toContain('record.SessionDate');
      expect(openingTag).toContain('record.Subject || record.student_class_label || \'未分類\'');
    }

    const selectAllCheckboxes = [...source.matchAll(/<Checkbox[^>]*:model-value="selectAllState"[\s\S]*?\/>/g)]
      .map((match) => match[0]);
    expect(selectAllCheckboxes).toHaveLength(2);
    expect(selectAllCheckboxes[0]).toContain('aria-label="全選本頁"');
    expect(selectAllCheckboxes[1]).toContain('aria-label="全選本頁評量"');
    for (const openingTag of selectAllCheckboxes) {
      expect(openingTag).toContain(':disabled="selection.empty"');
      expect(openingTag).toContain('@update:model-value="(value) => selection.toggleAll(value === true)"');
    }
  });

  it('distinguishes assessment completion from director review status on cards', () => {
    expect(source).toContain('{{ cardReviewStatusLabel(record.Status) }}');
    expect(source).toContain('{{ cardFillLabel(record) }}');
    expect(source).toContain("from '../lib/learningRecordStatusLabels'");
    expect(source).toContain('fillStatusLabel(hasLearningRecordBody(record)');
    expect(source).toContain('reviewStatusLabel(status');
    expect(source).toContain('director: isDirectorRole.value');
  });

  it('uses the same director fill/review labels in table list view', () => {
    const tableStart = source.indexOf('class="lr-table-scroll"');
    expect(tableStart).toBeGreaterThanOrEqual(0);
    const tableSlice = source.slice(tableStart, tableStart + 8000);
    expect(tableSlice).toContain('{{ cardFillLabel(record) }}');
    expect(tableSlice).toContain('{{ cardReviewStatusLabel(record.Status) }}');
    expect(tableSlice).not.toContain('{{ fillLabel(record) }}');
    expect(tableSlice).not.toContain('{{ statusLabel(record.Status) }}');
    expect(source).toContain('評量內容：未填／已填');
    expect(source).toContain('審核：待主任核准／老師需修改／已核准／已退回');
  });

  it('#4488 student groups are disclosure cards: name filter beside the toggle, not nested in a summary', () => {
    const start = source.indexOf('<CollapsibleGroup\n            :expanded="openGroupKeys.has(group.key)"');
    const group = source.slice(start, source.indexOf('</CollapsibleGroup>', start));
    expect(start).toBeGreaterThanOrEqual(0);
    expect(source).not.toContain('<details\n          v-for="(group) in filteredGroupedRecords"');
    expect(source).not.toContain('AtDisclosureCard');
    expect(group).toContain('@toggle="setGroupOpen(group.key, !openGroupKeys.has(group.key))"');
    expect(group).toContain('<template #lead>');
    expect(group).toContain('@click="filterByStudent(group)"');
    expect(group.indexOf('<template #lead>')).toBeLessThan(group.indexOf('<template #title>'));
  });
});
