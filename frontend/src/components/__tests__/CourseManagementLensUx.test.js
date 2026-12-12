import { describe, it, expect } from 'vitest';
import { readFileSync } from 'node:fs';
import { resolve, dirname } from 'node:path';
import { fileURLToPath } from 'node:url';
import { usageBalanceWarningTitle } from '../../lib/courseRowWarnings';
const __dirname = dirname(fileURLToPath(import.meta.url));
const pagePath = resolve(__dirname, '../../pages/CourseManagement.vue'), source = readFileSync(pagePath, 'utf8');
const usageNotice = readFileSync(resolve(__dirname, '../course-management/CourseUsageReviewNotice.vue'), 'utf8');
describe('CourseManagement lens UX', () => {
  it('keeps the lens role, triage summary, and resettable accessible filters', () => {
    for (const marker of ['course-lens-guidance', 'course-lens-summary', 'const courseLensMetrics = computed', '剩餘 2 堂以下', '堂數待對帳', 'usageReviewCount', 'CourseUsageReviewNotice', 'for="course-filter-student"', 'id="course-filter-student"', 'data-testid="course-filter-clear"', '清除篩選', 'function clearCourseFilters()', ':focus-visible', 'course-lens-nav-action', "@click=\"emit('navigate', 'students')\""]) {
      expect(source).toContain(marker);
    }
    expect(source).not.toContain('唯讀營運視圖');
    expect(source).toContain('course-header-create');
  });

  it('keeps the usage reconciliation warning visible in history cards', () => {
    const historySection = source.slice(source.indexOf('v-else class="history-section'));
    expect(historySection).toContain('<CourseUsageReviewNotice v-if="hc.usage_balance_status === \'review_required\'"');
    expect(historySection).toContain('@sessions="openUsageReviewSessions(hc)" @ledger="openLedgerForCourse(hc)"');
    expect(usageNotice).toContain('堂數待對帳');
  });

  it('provides a read-only next step from active-course reconciliation warnings', () => {
    const activeSection = source.slice(0, source.indexOf('v-else class="history-section'));
    expect(activeSection).toContain('<CourseUsageReviewNotice v-if="c.usage_balance_status === \'review_required\'"');
    expect(activeSection).toContain('@sessions="openUsageReviewSessions(c)" @ledger="openLedgerForCourse(c)"');
    expect(usageNotice).toContain('查看上課紀錄');
    expect(usageNotice).toContain('查看學生帳務');
    expect(usageNotice).not.toContain('意見與建議'); // one reason line, no instruction paragraph
  });

  it('uses the shared warning helper for active and history cards', () => {
    expect(usageNotice).toContain("import { usageBalanceWarningTitle } from '../../lib/courseRowWarnings.js'");
    expect(usageNotice).toContain('usageBalanceWarningTitle(course)');
  });

  it('does not turn a monthly null balance into a prepaid balance warning', () => {
    const monthly = {
      usage_balance_diagnostic: {
        stored_remaining_sessions: 0,
        expected_remaining_sessions: null,
        class_session_used_sessions: 1,
        ledger_used_sessions: 0,
        cancelled_usage_artifacts: 0,
      },
    };
    expect(usageBalanceWarningTitle(monthly)).not.toContain('原始記錄為剩');
    expect(usageBalanceWarningTitle(monthly)).toContain('課堂與扣堂紀錄還需核對');
    expect(usageBalanceWarningTitle({ usage_balance_diagnostic: {
      ...monthly.usage_balance_diagnostic,
      cancelled_usage_artifacts: 1,
    } })).toContain('已取消課堂');
    expect(usageBalanceWarningTitle({ usage_balance_diagnostic: {
      ...monthly.usage_balance_diagnostic,
      stored_remaining_sessions: 1,
      expected_remaining_sessions: 0,
    } })).toContain('原始記錄為剩 1 堂');
  });

  it('shows a plain explanation when older course rows lack detail counts', () => {
    const message = usageBalanceWarningTitle({ usage_balance_diagnostic: { stored_remaining_sessions: null, expected_remaining_sessions: 5 } });
    expect(message).toBe('課堂與扣堂紀錄還需核對。');
  });
});
