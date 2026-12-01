import { describe, it, expect } from 'vitest';
import { readFileSync } from 'node:fs';
import { resolve, dirname } from 'node:path';
import { fileURLToPath } from 'node:url';

const __dirname = dirname(fileURLToPath(import.meta.url));
const source = readFileSync(resolve(__dirname, '../../pages/SmartCalendar.vue'), 'utf8');

// In-app #364: 「只看有課老師」 must use the same predicate as the day grid,
// otherwise a course outside the rendered hours leaves an empty teacher column.
describe('SmartCalendar has-course filter', () => {
  it('derives has-course from the renderable grid hours', () => {
    const fn = source.slice(source.indexOf('const teacherHasCourseToday'), source.indexOf('const withBusyFlag'));
    expect(fn).toContain('hours.some(');
    expect(fn).toContain('getCoursesForAliasSetAt(aliasSet, h)');
  });

  it('keeps the grid cell and the filter on one shared matcher', () => {
    expect(source).toContain('const getCoursesForTeacherAt = (teacherId, hour) => getCoursesForAliasSetAt(getTeacherAliasIdSet(teacherId), hour);');
  });

  // In-app #624: a deactivated (離職) teacher with no lesson in the loaded week gets no column;
  // one who still holds a course or a substitute lesson keeps it.
  it('seeds teacher columns with active teachers plus deactivated teachers who still have lessons', () => {
    const fn = source.slice(source.indexOf('const filterTeacherOptions'), source.indexOf('// Add any teachers found in courses'));
    expect(fn).toContain('[...courses.value, ...filteredCourses.value, ...trialHolds.value]'); // a held 試聽暫留 keeps the column too
    expect(fn).toContain('.filter(t => isAssignableTeacher(t) || busyIds.has(Number(t.id)))');
    expect(fn).not.toContain('teachers.value.forEach(t => map.set(t.id, t.username));');
  });
});
