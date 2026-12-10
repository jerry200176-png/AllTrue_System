// #4529 A (competitor gap #3922 item 3): 待補評量 and 看未填評量 open the learning page on 未填, on the same scope
// their count used (#571 lesson): a student's course ids (not a name search), or the card's campus and window.
import { describe, it, expect } from 'vitest';
import { readFileSync } from 'node:fs';
import { resolve, dirname } from 'node:path';
import { fileURLToPath } from 'node:url';
import { fillRateWindow, studentUnfilledNav, unfilledTargetFromNav } from '../../lib/learningUnfilledTarget.js';

const __dirname = dirname(fileURLToPath(import.meta.url));
const read = (p) => readFileSync(resolve(__dirname, p), 'utf8');

describe('Student list 待補評量 entry (#4529 A)', () => {
  it('the shortcut sends the student course ids, not a name', () => {
    const list = read('../../pages/StudentsList.vue');
    expect(list).toContain("@click=\"$emit('navigate', studentUnfilledNav(student, getStudentAllCourses(student.id)))\">待補評量</button>");
    expect(list).not.toContain("studentName: student.name, onlyUnfilled: true");
    const nav = studentUnfilledNav({ id: 7, name: '學生甲' }, [{ id: 31 }, { id: '42' }, { id: 31 }, { id: null }]);
    expect(nav).toEqual({ target: 'learning', onlyUnfilled: true, studentClassIds: [31, 42], label: '學生甲' });
    expect(nav).not.toHaveProperty('studentName');
  });

  it('the tooltip says approved-but-empty evaluations are included, as the page 未填 on every status lists them', () => {
    expect(read('../../pages/StudentsList.vue')).toContain('title="這位學生所有課程中還沒寫內容的評量（含已核准但空白的）"');
  });

  it('App keeps the ids, or a campus window only for the campus the page opens on', () => {
    const app = read('../../App.vue');
    expect(app).toContain('learningTargetUnfilled.value = unfilledTargetFromNav(payload, currentBranch.value);');
    expect(app).toContain(':target-unfilled="learningTargetUnfilled"');
    expect(unfilledTargetFromNav({ target: 'learning', onlyUnfilled: true, studentClassIds: [31, '42'], label: 'x' }, 3))
      .toEqual({ studentClassIds: [31, 42], label: 'x', startDate: '', endDate: '' });
    const campus = { target: 'learning', onlyUnfilled: true, branchId: 3, startDate: '2026-11-16', endDate: '2026-11-29' };
    expect(unfilledTargetFromNav(campus, 3)).toEqual({ studentClassIds: [], label: '', startDate: '2026-11-16', endDate: '2026-11-29' });
    expect(unfilledTargetFromNav(campus, 4)).toBeNull();
    expect(unfilledTargetFromNav({ target: 'learning' }, 3)).toBeNull();
    expect(unfilledTargetFromNav({ ...campus, target: 'students' }, 3)).toBeNull();
  });

  it('the page applies the campus-wide 未填 filter with the card date range, on every status', () => {
    const page = read('../../pages/LearningRecordsPage.vue');
    expect(page).toContain("'targetStudentName', 'targetUnfilled', 'feedbackFocusToken'");
    expect(page).toContain("filters.start_date = unfilledTarget.startDate || '';");
    expect(page).toContain("filters.end_date = unfilledTarget.endDate || '';");
    expect(page).toContain("if (targetStudentClassIds.value.length) defaultWindowDisabled.value = true;\n  reviewTab.value = 'all';");
    expect(page).toContain('const onlyUnfilled = ref(Boolean(unfilledTarget));');
    expect(page).not.toContain('openedForStudent && props.targetOnlyUnfilled');
  });

  it('the page asks the server for the student course ids', () => {
    const page = read('../../pages/LearningRecordsPage.vue');
    expect(page).toContain("if (targetStudentClassIds.value.length) params.set('student_class_ids', targetStudentClassIds.value.join(','));");
    expect(page).toContain('data-testid="lr-target-student-scope"');
  });

  it('the scope chip is a 44px target with a cancel label and counts as an active filter', () => {
    const page = read('../../pages/LearningRecordsPage.vue');
    const chip = page.slice(page.indexOf('v-if="targetStudentClassIds.length"'), page.indexOf('的課程 · 取消</FilterChip>'));
    expect(chip).toContain(":aria-label=\"`取消只看${targetStudentLabel || '這位學生'}的課程`\"");
    expect(chip).toContain(':toggle="false"');
    expect(chip).not.toContain('aria-pressed');
    expect(page).toMatch(/\.lr-target-scope-chip \{\s*min-height: 44px;/);
    expect(page).toContain("|| filters.subject\n    || targetStudentClassIds.value.length)");
  });

  it('未填 also lists empty rejected records on 全部, which can be edited again (the card counts them)', () => {
    const page = read('../../pages/LearningRecordsPage.vue');
    expect(page).toContain("if (r.Status === 'rejected') return reviewTab.value === 'all';");
    expect(page).toContain("r.Status === 'approved' || r.Status === 'rejected';\n  }).length");
    expect(page).toContain("s === 'approved' || s === 'rejected')) c.unfilled += 1;");
  });

  it('a stale 家長回饋 focus token plus a 未填 target opens 未填, not parent messages (Codex #5774 P2)', () => {
    const app = read('../../App.vue');
    const page = read('../../pages/LearningRecordsPage.vue');
    // App drops the stale intent on an explicit 未填 request ...
    const nav = app.indexOf('learningTargetUnfilled.value = unfilledTargetFromNav(payload, currentBranch.value);');
    expect(nav).toBeGreaterThan(-1);
    expect(app.slice(nav, nav + 300)).toContain('if (learningTargetUnfilled.value) learningFeedbackFocusToken.value = 0;');
    // ... and the page lets any 未填 target win over a token it still receives.
    expect(page).toContain('if (props.feedbackFocusToken && !openedForStudent && !unfilledTarget) nextTick(() => applyFeedbackFocus());');
    expect(page.indexOf('const unfilledTarget = props.targetUnfilled || null;'))
      .toBeLessThan(page.indexOf('if (props.feedbackFocusToken && !openedForStudent && !unfilledTarget)'));
    expect(page).toContain('const onlyUnfilled = ref(Boolean(unfilledTarget));');
  });

  it('the fallback window is today and the days before it, like the fill-rate report', () => {
    expect(fillRateWindow(14, new Date(2026, 10, 29, 9))).toEqual({ startDate: '2026-11-16', endDate: '2026-11-29' });
    expect(fillRateWindow(7, new Date(2026, 0, 3, 9))).toEqual({ startDate: '2025-12-28', endDate: '2026-01-03' });
  });
});
