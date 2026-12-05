import { describe, it, expect } from 'vitest';
import { readFileSync } from 'node:fs';
import { resolve, dirname } from 'node:path';
import { fileURLToPath } from 'node:url';

const __dirname = dirname(fileURLToPath(import.meta.url));
const source = readFileSync(resolve(__dirname, '../../pages/SubjectUnitsTimelinePage.vue'), 'utf8');

describe('SubjectUnitsPage report contract', () => {
  it('keeps the daily comparison dimensions and role copy visible in the page contract', () => {
    expect(source).toContain('/v1/finance/subject-units/timeline');
    expect(source).toContain('老師 × 日期 × 分校 × 科目');
    expect(source).toContain('只顯示我的資料');
    expect(source).toContain('正課');
    expect(source).toContain('輔導／試聽');
    expect(source).toContain('核薪');
    expect(source).toContain('final_payroll_subject_count');
    expect(source).toContain('原始合計');
    expect(source).toContain('每日核薪科目數（原始）');
    expect(source).toContain('不在明細或區間統計逐筆除以 8');
    expect(source).toContain('整月符合既有核薪規則的原始科目數合計 ÷ 8');
    expect(source).toContain('data-guide="subject-units-trend"');
    expect(source).toContain(':aria-pressed="focusedDate === day.date"');
    expect(source).toContain('title="日明細"');
    expect(source).toContain('data-guide="subject-units-contributions"');
    expect(source).toContain('teacherContributions');
    expect(source).toContain('原始科目數先完整加總，最後總計才 ÷ 8');
    expect(source).toContain('const showCalcGuide = ref(false);');
  });

  it('does not expose a self-only campus percentage to teacher users', () => {
    expect(source).toContain('v-if="showCampusProportion"');
    expect(source).toContain("const showCampusProportion = computed(() => effectiveRole.value !== 'teacher');");
    expect(source).toContain('responseRole.value = payload?.scope?.role || props.userRole;');
  });

  it('supports simple director-only single-column sorting for contribution metrics', () => {
    expect(source).toContain('showContributionSorting');
    expect(source).toContain(':data-sort-key="column.key"');
    for (const key of ['teacher', 'raw', 'payroll', 'proportion']) {
      expect(source).toContain(`{ key: '${key}', label:`);
    }
    expect(source).toContain('sortedTeacherContributions');
    expect(source).toContain("if (!showContributionSorting.value) return;");
    expect(source).toContain("contributionSortDirection.value === 'asc' ? 'desc' : 'asc'");
    expect(source).not.toContain('savedSort');
  });
});
