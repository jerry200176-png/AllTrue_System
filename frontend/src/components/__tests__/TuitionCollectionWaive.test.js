import { describe, it, expect } from 'vitest';
import { readFileSync } from 'node:fs';
import { resolve, dirname } from 'node:path';
import { fileURLToPath } from 'node:url';

const __dirname = dirname(fileURLToPath(import.meta.url));
const source = readFileSync(resolve(__dirname, '../../pages/TuitionCollectionPage.vue'), 'utf8');

describe('tuition 確認不收 (waive) action', () => {
  it('is shown on the settled_pending row only for directors', () => {
    // F-5: the button moved to the drawer's contract card; the page still decides who sees it.
    expect(source).toContain("waive: canVoid.value && r.payment_status === 'pending_reconciliation' && Boolean(r.closed_reason)");
    expect(source).toContain("if (kind === 'waive') openWaiveDialog(row);");
    expect(source).toContain('return isDirectorRole(role);'); // canVoid: the one director check
  });

  it('requires a reason and posts it to the waive endpoint, then refreshes', () => {
    expect(source).toContain(':disabled="waiveReason.trim().length < 2 || waiveLoading || waivableAmount === null"');
    expect(source).toContain('/api/v1/accounting/courses/${waiveTarget.value.id}/waive');
    expect(source).toContain('JSON.stringify({ reason, expected_amount: waivableAmount.value })');
    expect(source).toContain('waivable_amount');
    expect(source).not.toContain('waiveTarget.payable_outstanding');
    expect(source).toMatch(/已改成「\$\{WAIVED_LABEL\}」[\s\S]{0,120}loadAlerts\(\), loadSettledCourses\(\)/);
  });

  it('labels waived rows in the settled table instead of 正常', () => {
    expect(source).toContain(`<StatusBadge v-if="row.closed_reason === 'waived'" tone="neutral">{{ WAIVED_LABEL }}</StatusBadge>`);
  });

  it('F7 S3a: shows the backend reconciliation label and the review-required state instead of 正常', () => {
    expect(source).toContain(`<StatusBadge v-if="row.pending_reconciliation" tone="warning">{{ row.closed_reason ? ENDED_PENDING_LABEL : PAUSED_PENDING_LABEL }}</StatusBadge>`);
    expect(source).toContain(`<StatusBadge v-if="row.payment_review_required" tone="warning" :title="REVIEW_REQUIRED_LABEL">{{ REVIEW_REQUIRED_SHORT_LABEL }}</StatusBadge>`);
    expect(source).toContain(`!row.pending_reconciliation && !row.payment_review_required" class="tw:text-tpl-caption tw:text-tpl-secondary">正常`);
    expect(source).toContain('{{ reviewReasonsText(row.review_reasons) }}'); // #4797; #6124 item 5: reasons in one line, the how-to stays on the course's review notice
    expect(source).not.toContain('怎麼處理');
  });

  it('hides 確認不收 on paused rows (no closed_reason) because the waive endpoint rejects them', () => {
    expect(source).toContain("pending_reconciliation' && Boolean(r.closed_reason)");
  });

  it('refuses to batch-select or submit rows whose payable is null or 0', () => {
    expect(source).toContain("const batchAmount = (r) => Number(r?.payable_outstanding ?? r?.payable_amount ?? (r?.can_record_unbilled_count ? r?.charge : 0) ?? 0);");
    expect(source).toContain("const hasBatchAmount = (r) => batchAmount(r) > 0;");
    expect(source).toContain("(r.payable_status === 'invoiced' || r.can_record_unbilled_count === true) && hasBatchAmount(r)"); // what the student list may pick
    expect(source.match(/&& hasBatchAmount\(r\)\)/g)).toHaveLength(3); // preview rows, submit rows, open-preview rows
  });
});

describe('tuition 已核對 (#4798)', () => {
  it('shows only on review rows with nothing owed, and posts to the check endpoint then reloads', () => {
    expect(source).toContain('v-if="row.payment_review_required && row.outstanding_amount === 0"');
    expect(source).toContain('`tc-review-check-${row.student_class_id}`');
    expect(source).toContain('/api/v1/student-classes/${row.student_class_id}/payment-review/check');
    expect(source).toContain('確認這門課的帳都對了？標記後就不再列在待核對。');
    // askConfirm() only resolves through a mounted host (Codex P1 on #4828).
    expect(source).toMatch(/<ConfirmDialogHost \/>/);
    expect(source).toContain("import ConfirmDialogHost from '../components/course-management/ConfirmDialogHost.vue';");
    expect(source).toMatch(/payment-review\/check[\s\S]{0,400}json\.message[\s\S]{0,300}loadAlerts\(\), loadSettledCourses\(\)/);
  });
});

describe('tuition 需核對 next steps (in-app #469)', () => {
  it('offers 到課程處理 only for the reasons fixed in course management, and no bill button for old months', () => {
    expect(source).toContain(`v-if="row.payment_review_required && reviewNeeds(row, 'course')" variant="outline" :class="[control.row, 'tw:text-foreground']" :data-testid="\`tc-review-course-\${row.student_class_id}\`" @click="emit('navigate', { target: 'course-mgmt', studentId: row.student_id, courseId: row.student_class_id, studentName: row.student_name })"`);
    expect(source).not.toContain('tc-review-drafts-');
  });
});
