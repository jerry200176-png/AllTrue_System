import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import { describe, expect, it } from 'vitest';
import { getNavigationGroups, sidebarMoreTrigger } from '../../lib/navigationRegistry';

const appSource = readFileSync(resolve(__dirname, '../../App.vue'), 'utf8');
const registrySource = readFileSync(resolve(__dirname, '../../lib/navigationRegistry.js'), 'utf8');
const pageSource = (name) => readFileSync(resolve(__dirname, '../../pages', name), 'utf8');

describe('sidebar navigation UX contract', () => {
  it('uses work-oriented group names and keeps course lookup beside students', () => {
    for (const marker of ["title: '今日工作'", "title: '教學現場'", "key: 'students-courses'", "title: '學生與課程'", "label: '課程查找'"]) {
      expect(registrySource).toContain(marker);
    }
    expect(getNavigationGroups('director').flatMap(group => group.items.map(item => item.page)))
      .toContain('course-mgmt');
    expect(registrySource).toContain("title: '帳務與管理'");
  });

  it('refreshes every badge from one timer, so no count is asked for twice a minute', () => {
    const polling = appSource.slice(appSource.indexOf('function _startBadgePolling()'), appSource.indexOf('function _stopBadgePolling()'));
    expect(polling.match(/setInterval\(/g)).toHaveLength(1);
    expect(polling).toContain('quietly(refreshUnreadNotifications)');
    const run = appSource.slice(appSource.indexOf('async function runBadgeRefresh()'), appSource.indexOf('async function mergeTeacherLearningPendingBadge()'));
    for (const badge of ['Bug', 'Chat', 'DirectorPending', 'TeacherAttendance', 'ScheduleDiscrepancy', 'ParentFeedback', 'TeacherLearningPending']) expect(run).toMatch(new RegExp(`merge${badge}(Unread)?Badge\\(\\)`));
  });

  it('exposes active state and accessible names in every navigation renderer', () => {
    expect(appSource).toContain(":aria-current=\"isNavItemActive(item) ? 'page' : undefined\"");
    expect(appSource).toContain(":aria-label=\"sidebarCollapsed ? item.label : undefined\"");
    expect(appSource).toContain(":aria-current=\"tab.page !== 'more' && active === tab.page ? 'page' : undefined\"");
    expect(appSource).toContain(':aria-expanded="String(isSidebarGroupOpen(group))"');
    expect(appSource).toContain('class="sidebar-more-trigger"');
    expect(appSource).toContain('id="sidebar-more-trigger"');
    expect(appSource).toContain('aria-controls="sidebar-more-panel"');
    expect(appSource).toContain('class="sidebar-more-panel"');
    expect(appSource).toContain('tabindex="-1"');
    expect(appSource).toContain('id="mobile-more-sheet"');
    // The sheet is always dark, so it takes the dark tokens; with the day tokens its titles were dark on dark.
    expect(appSource).toMatch(/id="mobile-more-sheet"\s+class="more-sheet open"\s+data-theme="dark"/);
    // Arriving results go in above the features, so the keyboard selection starts over.
    expect(appSource).toMatch(/groups: result\.groups, loading: false, error: '' \};\s+globalSearchActiveIndex\.value = -1;/);
    expect(appSource).toContain('aria-labelledby="mobile-more-title"');
    expect(appSource).toContain(':aria-expanded="tab.page === \'more\' ? String(showMoreMenu) : undefined"');
    expect(appSource).toContain('type="button"');
  });

  it('gives both More surfaces a predictable open, dismiss, and focus-return contract', () => {
    expect(appSource).toContain('function toggleSidebarMore()');
    expect(appSource).toContain('function closeSidebarMore(restoreFocus = true)');
    expect(appSource).toContain('function toggleMoreMenu()');
    expect(appSource).toContain('function closeMoreMenu(restoreFocus = true)');
    expect(appSource).toContain("@keydown.esc.prevent=\"closeSidebarMore()\"");
    expect(appSource).toContain("@keydown.esc.prevent=\"closeMoreMenu()\"");
    expect(appSource).toContain("document.querySelector('#sidebar-more-trigger')?.focus()");
    expect(appSource).toContain("document.querySelector('#mobile-more-trigger')?.focus()");
  });

  it('keeps personal display tools out of the navigation rail', () => {
    expect(appSource).not.toContain('class="shortcut-hint"');
    expect(appSource).not.toContain('class="theme-switcher"');
    expect(appSource).toContain('class="account-menu-tools"');
    expect(appSource).toContain('class="account-menu-shortcuts"');
    expect(appSource).toContain('material-symbols-outlined theme-btn-icon');
  });

  it('does not duplicate course management in the teaching group', () => {
    const teachingGroup = getNavigationGroups('director').find(group => group.key === 'teaching');
    expect(teachingGroup.items.map(item => item.page)).not.toContain('course-mgmt');
  });

  it('supports progressive search and keyboard navigation in sidebar more panel', () => {
    expect(appSource).toContain('class="sidebar-more-search-input"');
    expect(appSource).toContain('sidebarMoreSearchQuery');
    expect(appSource).toContain('sidebarMoreFilteredGroups');
    expect(appSource).toContain('mobileMoreSearchInput');
    expect(appSource).toContain('mobileMoreSearchQuery');
    expect(appSource).toContain('mobileMoreFilteredGroups');
    expect(appSource).toContain('全域搜尋 · {{ globalSearchShortcutLabel }}');
    expect(appSource).toContain("? '⌘K' : 'Ctrl+K'");
    expect(appSource).toContain('搜尋學生、老師、課程或功能…');
    expect(appSource).toContain('GlobalSearchResults');
    expect(appSource).toContain('onGlobalSearchKeydown');
    expect(appSource).toContain('globalSearchRequestGuard');
    expect(appSource).toContain("event.key === 'ArrowDown'");
    expect(appSource).toContain("event.key === 'ArrowUp'");
    expect(appSource).toContain('handleGlobalKeydown');
    expect(appSource).toContain("window.scrollTo({ top: 0, behavior: 'instant' })");
  });

  it('keeps high-frequency lookup affordances consistent', () => {
    const course = pageSource('CourseManagement.vue');
    const learning = pageSource('LearningRecordsPage.vue');
    const attendance = pageSource('AttendancePage.vue');

    expect(course).toContain('id="course-filter-student" v-model="filters.name" type="search"');
    expect(course).toContain('id="course-filter-teacher" v-model="filters.teacher_name" type="search"');
    expect(learning).toContain('v-model="filters.student_name"');
    expect(learning).toContain('type="search"');
    expect(learning).toContain('placeholder="搜尋學生姓名…"');
    expect(attendance).toContain('placeholder="搜尋課程（學生／科目）…"');
    expect(attendance).toContain('placeholder="搜尋學生姓名…"');
    expect(attendance).not.toContain('placeholder="搜尋課程（學生/科目）..."');
    expect(attendance).not.toContain('placeholder="搜尋學生姓名..."');
  });

  it('labels the desktop trigger 搜尋 when the role has no low-frequency groups (in-app #390)', () => {
    const director = sidebarMoreTrigger(getNavigationGroups('director'));
    expect(director).toEqual({ label: '搜尋', icon: 'search' });

    const teacherGroups = getNavigationGroups('teacher');
    expect(sidebarMoreTrigger(teacherGroups)).toEqual({ label: '更多功能', icon: 'apps' });
    const teacherMoreLabels = teacherGroups
      .filter(group => group.primary === false)
      .flatMap(group => group.items.map(item => item.label));
    expect(teacherMoreLabels).toContain('科目數統計');

    expect(appSource).toContain('{{ sidebarMoreTriggerInfo.label }}</span>');
    expect(appSource).toContain("sidebarMoreTriggerInfo.label === '搜尋' ? '搜尋'");
    expect(appSource).toContain('<h2 id="sidebar-more-title">{{ sidebarMoreTriggerInfo.label }}</h2>');
  });

  it('keeps the sidebar footer compact: branch dropdown, no duplicate user card', () => {
    expect(appSource).toContain('id="sidebar-branch-select"');
    expect(appSource).not.toContain('class="user-block"');
    expect(appSource).toContain('class="more-breadcrumb"');
    expect(appSource).toContain('v-if="role === \'super_admin\'"\n          class="build-stamp-bar"');
  });

  it('refreshes sidebar badges once at a time and in parallel', () => {
    expect(appSource).toContain('let badgeRefreshInFlight = null;');
    expect(appSource).toContain('if (badgeRefreshInFlight) {');
    expect(appSource).toContain('} while (badgeRefreshAgain);');
    expect(appSource).toMatch(/await Promise\.allSettled\(\[\s*mergeBugUnreadBadge\(\),/);
    expect(appSource).not.toMatch(/await mergeBugUnreadBadge\(\);\s*await mergeChatUnreadBadge\(\);/);
  });
});
