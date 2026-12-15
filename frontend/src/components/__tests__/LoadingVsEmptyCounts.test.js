import { describe, it, expect } from 'vitest';
import fc from 'fast-check';
import { directorDayTotals } from '../../lib/directorDashboardTasks';
import { readFileSync } from 'node:fs';
import { resolve, dirname } from 'node:path';
import { fileURLToPath } from 'node:url';

const dir = dirname(fileURLToPath(import.meta.url));
const read = (name) => readFileSync(resolve(dir, '../../pages', name), 'utf8');

describe('loading shows placeholders, not fake zero / fake empty', () => {
  it('list headers show the dash until the first load finishes', () => {
    expect(read('StudentsList.vue')).toContain("studentsLoaded ? branchStudentTotal : '—'");
    expect(read('TeachersList.vue')).toContain("teachersLoaded ? teachers.length : '—'");
    expect(read('CourseManagement.vue')).toContain("coursesLoading && !groupedCourses.length ? '—'");
  });

  it('LearningRecordsPage keeps the skeleton until the first fetch settles', () => {
    const s = read('LearningRecordsPage.vue');
    expect(s).toContain('(recordsPagination.loading || !recordsSettled) && records.length === 0');
    expect(s).toContain('recordsSettled.value = true');
  });

  it('BranchHealthBoard starts in loading state with a skeleton', () => {
    const s = read('BranchHealthBoard.vue');
    expect(s).toContain('const loading = ref(true)');
    expect(s).toContain('<div v-if="showSkeleton"');
    expect(s).toContain('<Skeleton v-for="n in 6"');
  });
});

describe('one source per count on the director dashboard', () => {
  const s = read('DirectorDashboard.vue');
  it('pending evaluations use the server total, not the 100-row page length', () => {
    expect(s).toContain('directorEvaluations(payload)');
    expect(s).toContain('pendingEvaluationsTotal.value = total');
    expect(s).not.toMatch(/\{\{ pendingEvaluations\.length \}\}/);
  });
  it('unread notifications come from action-inbox/count like sidebar and center', () => {
    expect(s).toContain("read('action-inbox/count?branch_id=' + branch)");
  });
  it('only real lessons can be marked, including when there are previews', () => {
    expect(s).toContain('directorDayTotals(todaySchedules.value)');
    const lesson = fc.constantFrom(
      { status: 'scheduled' }, { status: 'scheduled', ended_unmarked: true },
      { status: 'completed', ended_unmarked: true }, { status: 'completed' }, { status: 'leave' },
      { status: 'projected' }, { status: 'leave_requested' }, { status: 'rescheduled' }, { status: 'suspended' },
    );
    fc.assert(fc.property(fc.array(lesson), rows => {
      const counts = directorDayTotals(rows);
      const official = rows.filter(row => ['scheduled', 'completed', 'leave'].includes(row.status));
      expect(counts.rollCallTotal).toBe(official.length);
      expect(counts.settled).toBe(official.filter(row => row.status !== 'scheduled' && !row.ended_unmarked).length);
      expect(counts.pending + counts.settled).toBe(official.length);
      expect(counts.endedUnmarked).toBeLessThanOrEqual(counts.pending);
      expect(counts.preview + counts.requested + counts.moved + counts.suspended).toBe(rows.length - official.length);
    }), { seed: 20261216, numRuns: 100 });
    expect(s).toContain("read('director/today-sessions?branch_id=' + branch)");
    expect(s).not.toContain('/v1/class-sessions');
    expect(s).not.toContain(".from('schedules')");
  });
});
