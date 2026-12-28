import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { flushPromises, mount, shallowMount } from '@vue/test-utils';
import App from '../../App.vue';
import BugReportLauncher from '../BugReportLauncher.vue';
import { supabase } from '../../supabase';
import { writeActingAs } from '../../lib/staffActingContext';
import { branches, restorePublicBranchDirectory } from '../../lib/useBranches';
import { submitBugReport, fetchOpenReportsOnPage } from '../../lib/bugReportsApi';

vi.mock('../../lib/bugReportsApi', async (importOriginal) => ({
  ...(await importOriginal()),
  submitBugReport: vi.fn(async () => ({ id: 17 })),
  fetchOpenReportsOnPage: vi.fn(async () => []),
}));

let dialog, waitForTeacher;
const directory = [
  { id: 9, name: '合成甲校' },
  { id: 15, name: '合成乙校' },
  { id: 501, name: '合成丙校' },
];
const state = () => app.vm.$.setupState;
const launcher = () => app.findComponent(BugReportLauncher).props();
let app, directorIds, teacherIds;

beforeEach(() => {
  directorIds = [15];
  teacherIds = [9];
  const user = {
    id: 419, name: '合成帳號', role: 'director', campuses: [...directorIds],
    capabilities: ['director', 'teacher'], must_change_password: false,
  };
  const session = { user, access_token: 'offline-fixture' };
  writeActingAs('director');
  localStorage.setItem('alltrue_session', JSON.stringify(session));
  localStorage.setItem('app_branch', '15');
  sessionStorage.setItem('alltrue_brand_intro_seen_token', session.access_token);
  vi.spyOn(supabase.auth, 'getSession').mockResolvedValue({ data: { session }, error: null });
  vi.spyOn(supabase.auth, 'onAuthStateChange').mockImplementation(() => {});
  vi.stubGlobal('fetch', vi.fn(async (url, init) => {
    const path = new URL(String(url), 'https://fixture.invalid').pathname;
    if (path.endsWith('/branches')) return Response.json(directory);
    if (path.endsWith('/campuses')) return Response.json(directory.filter(b => directorIds.includes(b.id)));
    if (path.endsWith('/me')) {
      const mode = new Headers(init.headers).get('X-Acting-As');
      if (mode === 'teacher') await waitForTeacher;
      return Response.json({
        ...user, role: mode, acting_as: mode, campuses: mode === 'teacher' ? teacherIds : directorIds,
      });
    }
    if (path.endsWith('/me/pin/status')) return Response.json({ verified: true, pin_set: true });
    if (path.includes('/notifications')) return Response.json({ data: [], unread_count: 0 });
    return Response.json([]);
  }));
  vi.stubGlobal('__alltrueActingAsFetchBridge', false);
  vi.stubGlobal('matchMedia', () => ({ matches: false, addEventListener() {}, removeEventListener() {} }));
  vi.stubGlobal('__APP_BUILD_TIME__', '2026-12-28T00:00:00Z');
  vi.stubGlobal('scrollTo', vi.fn());
});

afterEach(async () => {
  dialog?.unmount();
  dialog = null;
  waitForTeacher = null;
  vi.clearAllMocks();
  app?.unmount();
  app = null;
  // A shallow-mounted async route can still be importing TeacherHomePage at unmount.
  // Drain nested imports before restoring the fixtures or tearing down this worker.
  await vi.dynamicImportSettled();
  restorePublicBranchDirectory();
  vi.restoreAllMocks();
  vi.unstubAllGlobals();
  localStorage.clear();
  sessionStorage.clear();
  history.replaceState({}, '', '/');
});

async function openTeacherProfile() {
  app = shallowMount(App);
  await vi.waitFor(() => expect(state().loading).toBe(false));
  await flushPromises();
  expect(state().role).toBe('director');
  expect(branches.value.map(b => b.id)).toEqual(directorIds);
  expect(launcher().branchId).toBe(15);
  await state().switchStaffMode('teacher');
  await flushPromises();
  expect(state().role).toBe('teacher');
  expect(state().userProfile.branch_ids).toEqual(teacherIds);
}

it.each([
  [[9], 9, '合成甲校'],
  [[501], 501, '合成丙校'],
  [[9, 15], 15, '合成乙校'],
  [['9', '501'], 9, '合成甲校'],
])('uses the teacher campuses %j and the same report source after leaving director mode', async (ids, selected, label) => {
  teacherIds = ids;
  await openTeacherProfile();
  expect(state().teacherBranches.map(b => b.id)).toEqual(ids.map(Number));
  expect(state().currentBranch).toBe(selected);
  expect(localStorage.getItem('app_branch')).toBe(String(selected));
  expect(launcher()).toMatchObject({ branchId: selected, branchName: label });
});

it('rejects an old director bookmark, while a second teacher campus can still open', async () => {
  teacherIds = [9, 501];
  await openTeacherProfile();
  for (const [requested, expected] of [[15, 9], [501, 501], [15, 501]]) {
    history.replaceState({}, '', '/?app_page=teacher-home&branch_id=' + requested);
    state().applyDeepLinkFromUrl();
    await flushPromises();
    expect(state().currentBranch).toBe(expected);
    expect(launcher().branchId).toBe(expected);
  }
});

it('does not keep a director selection if no teacher campus has a directory entry', async () => {
  teacherIds = [999];
  await openTeacherProfile();
  expect(state().teacherBranches).toEqual([]);
  expect(state().currentBranch).toBeNull();
  expect(launcher().branchId).toBeNull();
  expect(launcher().branchName).toBe('');
  expect(localStorage.getItem('app_branch')).toBeNull();
});

async function openReport() {
  // Exercise the real dialog with the props App actually passed and a fake HTTP boundary.
  dialog = mount(BugReportLauncher, { props: launcher() });
  await dialog.get('.fab').trigger('click');
  await flushPromises();
  return document.querySelector('#bug-report-description');
}

async function sendReport(input) {
  input.value = '合成測試';
  input.dispatchEvent(new Event('input', { bubbles: true }));
  await flushPromises();
  document.querySelector('.btn-submit')?.click();
  await flushPromises();
}

it.each([[[]], [[null, false, true, -1, 0, 9.5, '9.0', '9e0', [9], {}, 'NaN']]])(
  'never guesses a campus or opens a draft for confirmed invalid memberships %j', async ids => {
    teacherIds = ids;
    await openTeacherProfile();
    expect(state().currentBranch).toBeNull();
    expect(state().teacherBranches).toEqual([]);
    expect(localStorage.getItem('app_branch')).toBeNull();
    localStorage.setItem('app_branch', '15');
    expect(await openReport()).toBeNull();
    expect(fetchOpenReportsOnPage).not.toHaveBeenCalled();
    expect(submitBugReport).not.toHaveBeenCalled();
  },
);

it('ignores old director notification targets in teacher mode', async () => {
  await openTeacherProfile();
  state().onNavigateLearningFromTeacherHome({ branchId: 15, classSessionId: 14 });
  state().onNavigateExamFromTeacherHome({ campusId: 15, examRoundId: 24 });
  await flushPromises();
  expect(state().currentBranch).toBe(9);
  expect(launcher().currentPageKey).toBe('teacher-home');
  expect(localStorage.getItem('app_branch')).toBe('9');
});

it('does not reuse the director scope while the teacher profile is pending', async () => {
  let release;
  waitForTeacher = new Promise(resolve => { release = resolve; });
  app = shallowMount(App);
  await vi.waitFor(() => expect(state().loading).toBe(false));
  const switching = state().switchStaffMode('teacher');
  try {
    await flushPromises();
    expect(launcher().branchId).toBeNull();
    expect(await openReport()).toBeNull();
    expect(fetchOpenReportsOnPage).not.toHaveBeenCalled();
  } finally {
    release();
    await switching;
  }
  expect(launcher().branchId).toBe(9);
});

it.each([[[9], 9], [['999'], 999]])('routes the real draft and submission only within %j', async (ids, expected) => {
  teacherIds = ids;
  await openTeacherProfile();
  localStorage.setItem('app_branch', '15');
  await sendReport(await openReport());
  expect(fetchOpenReportsOnPage).toHaveBeenCalledWith(expected, 'teacher-home', '419');
  expect(submitBugReport).toHaveBeenCalledTimes(1);
  const [payload, reporter] = submitBugReport.mock.calls[0];
  expect(reporter).toBe('419');
  expect(payload.branch_id).toBe(expected);
  if (expected === 999) {
    expect(JSON.parse(payload.client_info).pageSnapshot).toBeNull();
    expect(payload.url).toBe(window.location.origin + '/');
  }
});

it('keeps draft text and stops the write when the teacher loses the campus', async () => {
  await openTeacherProfile();
  const input = await openReport();
  await dialog.setProps({ teacherCampusIds: [] });
  await sendReport(input);
  expect(submitBugReport).not.toHaveBeenCalled();
  expect(input.value).toBe('合成測試');
});

it('ignores a late suggestion when teacher membership changes before a retry', async () => {
  await openTeacherProfile();
  let reject;
  submitBugReport.mockImplementationOnce(() => new Promise((_, fail) => { reject = fail; }));
  const input = await openReport();
  await sendReport(input);
  await dialog.setProps({ teacherCampusIds: [] });
  reject(Object.assign(new Error('拒絕'), { code: 'campus_not_authorized', allowed_campus_ids: [9] }));
  await flushPromises();
  expect(submitBugReport).toHaveBeenCalledTimes(1);
  expect(input.value).toBe('合成測試');
});

it('does not retry on a former director campus suggested by an old response', async () => {
  await openTeacherProfile();
  submitBugReport.mockRejectedValueOnce(Object.assign(new Error('拒絕'), {
    code: 'campus_not_authorized', allowed_campus_ids: [15],
  }));
  await sendReport(await openReport());
  expect(submitBugReport).toHaveBeenCalledTimes(1);
  expect(submitBugReport.mock.calls[0][0].branch_id).toBe(9);
});

it('restores only the director subset on return and uses the next teacher profile on another switch', async () => {
  await openTeacherProfile();
  expect(launcher().branchId).toBe(9);
  await state().switchStaffMode('director');
  await flushPromises();
  expect(branches.value.map(b => b.id)).toEqual([15]);
  expect(launcher()).toMatchObject({ branchId: 15, branchName: '合成乙校' });
  teacherIds = [501];
  await state().switchStaffMode('teacher');
  await flushPromises();
  expect(state().teacherBranches.map(b => b.id)).toEqual([501]);
  expect(launcher()).toMatchObject({ branchId: 501, branchName: '合成丙校' });
});
