import { describe, it, expect } from 'vitest';
import { readFileSync } from 'node:fs';
import { resolve, dirname } from 'node:path';
import { fileURLToPath } from 'node:url';

const __dirname = dirname(fileURLToPath(import.meta.url));
const source = readFileSync(resolve(__dirname, '../../pages/SubjectUnitsTimelinePage.vue'), 'utf8');

describe('SubjectUnitsPage disclosure accessibility', () => {
  it('uses one labelled native toggle for the calculation guide', () => {
    const headerStart = source.indexOf('<div class="calc-guide-header">');
    const panelStart = source.indexOf('<div\n        v-show="showCalcGuide"', headerStart);
    const header = source.slice(headerStart, panelStart);

    expect(headerStart).toBeGreaterThanOrEqual(0);
    expect(panelStart).toBeGreaterThan(headerStart);
    expect(source).not.toContain('<div class="calc-guide-header" @click=');
    expect((header.match(/<button/g) || []).length).toBe(1);
    expect(header).toContain('class="ghost small calc-guide-toggle"');
    expect(header).toContain(':aria-expanded="showCalcGuide"');
    expect(header).toContain('aria-controls="subject-units-calc-guide-body"');
    expect(source).toContain('id="subject-units-calc-guide-body"');
  });

  it('uses one labelled native toggle for the level breakdown', () => {
    const headerStart = source.indexOf('<div class="level-breakdown-header">');
    const panelStart = source.indexOf('<div\n        v-show="showLevelBreakdown"', headerStart);
    const header = source.slice(headerStart, panelStart);

    expect(headerStart).toBeGreaterThanOrEqual(0);
    expect(panelStart).toBeGreaterThan(headerStart);
    expect(source).not.toContain('<div class="level-breakdown-header" @click=');
    expect((header.match(/<button/g) || []).length).toBe(1);
    expect(header).toContain('class="ghost small level-breakdown-toggle"');
    expect(header).toContain(':aria-expanded="showLevelBreakdown"');
    expect(header).toContain('aria-controls="subject-units-level-breakdown-body"');
    expect(source).toContain('id="subject-units-level-breakdown-body"');
  });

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
    expect(source).toContain('<p class="eyebrow">日明細</p>');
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

  it('lets every day row show which lessons add up to its count (in-app #387/#389)', () => {
    expect(source).toContain('entry.lessons');
    expect((source.match(/class="lesson-detail"/g) || []).length).toBe(2);
    expect(source).toContain('lessonLine(lesson)');
  });
});
