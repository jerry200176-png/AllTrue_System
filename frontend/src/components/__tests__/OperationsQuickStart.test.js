import { describe, expect, it } from 'vitest';
import { readFileSync } from 'node:fs';
import { resolve, dirname } from 'node:path';
import { fileURLToPath } from 'node:url';

const __dirname = dirname(fileURLToPath(import.meta.url));
const source = readFileSync(resolve(__dirname, '../OperationsQuickStart.vue'), 'utf8');
const pageSource = (name) => readFileSync(resolve(__dirname, `../../pages/${name}`), 'utf8');

describe('operations quick-start UX contract', () => {
  it('uses one reusable task-first component with accessible current state', () => {
    for (const marker of [
      'data-testid="operations-quick-start"',
      'role="list"',
      ':aria-current="currentId && currentId === step.id ? \'step\' : undefined"',
      ':aria-label="`${step.title}：${step.description || step.action || \'\'}`"',
      "defineEmits(['select'])",
    ]) expect(source).toContain(marker);
  });

  it('collapses to one-column touch targets on small screens', () => {
    expect(source).toContain('@media (max-width: 720px)');
    expect(source).toContain('grid-template-columns: 1fr');
    expect(source).toContain('min-height');
  });

  it('keeps the director, billing, and calendar flows on existing safe paths', () => {
    const director = pageSource('DirectorDashboard.vue');
    const billing = pageSource('TuitionCollectionPage.vue');
    const calendar = pageSource('SmartCalendar.vue');
    for (const marker of ['收款與核帳', '新增排課', '調課／代課', "intent: 'pending'", "intent: 'quick-add'", "intent: 'reschedule'"]) {
      expect(director).toContain(marker);
    }
    for (const marker of ['clear-initial-tab']) {
      expect(billing).toContain(marker);
    }
    for (const marker of ['排課處理流程', '調課', '換代課', 'clear-initial-intent']) {
      expect(calendar).toContain(marker);
    }
    expect(calendar).toContain('v-if="!isTeacher"');
  });

  it('keeps the director first viewport task-first and progressively discloses secondary tools', () => {
    const director = pageSource('DirectorDashboard.vue');
    const focusIndex = director.search(/<TabsContent\s+as="section"\s+value="focus"/);
    const fillRateIndex = director.indexOf('class="surface-panel director-fill-rate-panel"');
    const quickStartIndex = director.indexOf('class="director-secondary-tools"');
    const analysisIndex = director.indexOf('class="director-analysis"');

    expect(focusIndex).toBeGreaterThan(-1);
    expect(quickStartIndex).toBeGreaterThan(focusIndex);
    expect(analysisIndex).toBeGreaterThan(director.indexOf('id="payments-sec"'));
    expect(fillRateIndex).toBeGreaterThan(analysisIndex);
    expect(director).toContain('查看為什麼這些工作排在前面');
    expect(director).toContain('常用操作');
    expect(director).toContain('v-if="analysisOpen" class="director-analysis__body"');
    expect(director).toContain('@toggle="secondaryToolsOpen = $event.currentTarget.open"');
  });

  it('keeps course, billing, and calendar primary work ahead of guidance panels', () => {
    const course = pageSource('CourseManagement.vue');
    const billing = pageSource('TuitionCollectionPage.vue');
    const calendar = pageSource('SmartCalendar.vue');

    expect(course).toContain('data-testid="course-help"');
    expect(course).toContain('class="course-stats-disclosure"');
    expect(billing).not.toContain('帳務處理流程'); // F-5: the step guidance went with the queue table
    expect(calendar).toContain('class="calendar-process-disclosure"');
    expect(calendar).toContain('data-guide="calendar-toolbar"');
  });
});
