import { describe, it, expect } from 'vitest';
import { readFileSync } from 'node:fs';
import { resolve, dirname } from 'node:path';
import { fileURLToPath } from 'node:url';

const __dirname = dirname(fileURLToPath(import.meta.url));
const source = readFileSync(resolve(__dirname, '../../pages/LearningRecordsPage.vue'), 'utf8');

const lesson = readFileSync(resolve(__dirname, '../learning-records/LearningScheduleLesson.vue'), 'utf8');

describe('LearningRecords schedule accessibility', () => {
  it('labels the today/week view switch as a pressed-button group', () => {
    expect(source).toContain('role="group" aria-label="課表檢視"');
    expect(source).toContain(`:active="scheduleView === 'today'"`);
    expect(source).toContain(`:active="scheduleView === 'week'"`);
    expect(source).toContain(`@click="scheduleView = 'today'"`);
    expect(source).toContain(`@click="scheduleView = 'week'"`);
    expect(source.match(/<FilterChip :active="scheduleView ===/g)).toHaveLength(2);
    expect(source).toContain('aria-label="今日課程"');
  });

  it('gives week navigation and fill actions explicit button semantics', () => {
    expect(source).toContain('aria-label="上一週"');
    expect(source).toContain('aria-label="下一週"');
    expect(source).toContain('aria-live="polite"');
    expect(source).toContain('<h4 :id="`learning-schedule-${day.date}`"');
    expect(source).toContain(':aria-current="day.isToday');
    expect(source.match(/@open="openScheduleLesson\(lesson, \$event\)"/g)).toHaveLength(2);
    expect(lesson).toContain('<li ');
    expect(lesson).toContain('v-if="canOpen"');
    expect(lesson).toContain('type="button"');
    expect(lesson).toContain('lesson.timeRange');
    expect(lesson).toContain('lesson.studentName');
    expect(lesson).toContain(':aria-label=');
  });
});
