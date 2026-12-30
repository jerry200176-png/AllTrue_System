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

let dialog, waitForTeacher, teacherFetch;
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
      if (mode === 'teacher') {
        const failure = await teacherFetch?.(init);
        if (failure) return failure;
        await waitForTeacher;
      }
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
  teacherFetch = null;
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

async function mountWithReportLauncher() {
  // Shallow stubs of async components see the wrapper, which has no declared props.
  // Mount just the real launcher so role changes exercise the actual campus binding.
  app = shallowMount(App, { global: { stubs: { BugReportLauncher: false } } });
  await vi.waitFor(() => expect(state().loading).toBe(false));
  await vi.waitFor(() => expect(launcher().branchId).toBe(15));
}

async function openTeacherProfile() {
  await mountWithReportLauncher();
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

it.each([[[9, 15], 15], [[9], 9], [[], null]])(
  'overlapping SIGNED_IN and login callbacks keep only an authorized preference for %j (#6189)', async (ids, expected) => {
    await mountWithReportLauncher();
    await flushPromises();
    expect(state().currentBranch).toBe(15);
    history.replaceState({}, '', '/?app_page=teacher-home');
    const listener = supabase.auth.onAuthStateChange.mock.calls.at(-1)[0];
    const login = JSON.parse(localStorage.getItem('alltrue_session'));
    login.user = { ...login.user, role: 'teacher', campuses: [] };
    writeActingAs('teacher');
    localStorage.setItem('alltrue_session', JSON.stringify(login));
    supabase.auth.getSession.mockResolvedValue({ data: { session: login } });
    teacherIds = ids;
    let release;
    const firstReply = new Promise(resolve => { release = resolve; });
    let finish;
    const secondReply = new Promise(resolve => { finish = resolve; });
    teacherFetch = vi.fn().mockImplementationOnce(() => firstReply).mockImplementationOnce(() => secondReply);
    const first = listener('SIGNED_IN', login);
    try {
      await flushPromises();
      expect(state().currentBranch).toBeNull();
      await state().handleLoginSuccess({ user: login.user, profile: login.user });
      await flushPromises();
      expect(teacherFetch).toHaveBeenCalledTimes(2);
      expect(launcher().branchId).toBeNull();
      expect(localStorage.getItem('app_branch')).toBeNull();
      finish();
      await vi.waitFor(() => expect(state().userProfile.branch_ids).toEqual(ids));
    } finally {
      finish();
      release(Response.json({ ...login.user, role: 'teacher', campuses: [501] }));
      await first;
    }
    await flushPromises();
    expect(state().currentBranch).toBe(expected);
    expect(launcher().branchId).toBe(expected);
    expect(localStorage.getItem('app_branch')).toBe(expected === null ? null : String(expected));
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
  await mountWithReportLauncher();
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

it.each(['network', 'unavailable', 'timeout'])('lets a teacher recover from a %s error without guessing a campus', async failure => {
  await mountWithReportLauncher();
  await flushPromises();
  teacherFetch = vi.fn().mockImplementationOnce(async init => {
    if (failure === 'network') throw new TypeError('offline');
    if (failure === 'timeout') {
      if (!init.signal) throw new Error('missing timeout');
      return new Promise((_, reject) => init.signal.addEventListener('abort', () => reject(init.signal.reason)));
    }
    return new Response(null, { status: 503 });
  });
  if (failure === 'timeout') vi.useFakeTimers({ toFake: ['setTimeout', 'clearTimeout'] });
  try {
    const switching = state().switchStaffMode('teacher');
    if (failure === 'timeout') await vi.advanceTimersByTimeAsync(15001);
    await switching;
  } finally {
    vi.useRealTimers();
  }
  await flushPromises();
  expect(launcher().branchId).toBeNull();
  expect(localStorage.getItem('app_branch')).toBeNull();
  expect(await openReport()).toBeNull();
  expect(fetchOpenReportsOnPage).not.toHaveBeenCalled();
  if (failure === 'timeout') expect(teacherFetch.mock.calls[0][0].signal?.aborted).toBe(true);
  expect(launcher().teacherScopeFailed).toBe(true);
  expect(app.text()).toContain('無法確認任教分校');
  const retry = app.get('[data-test="retry-teacher-scope"]');
  let resume;
  waitForTeacher = new Promise(resolve => { resume = resolve; });
  try {
    await Promise.all([retry.trigger('click'), retry.trigger('click')]);
    await flushPromises();
    expect(teacherFetch).toHaveBeenCalledTimes(2);
    expect(app.find('[data-test="retry-teacher-scope"]').exists()).toBe(false);
    expect(launcher().branchId).toBeNull();
  } finally {
    resume();
  }
  await vi.waitFor(() => expect(launcher().branchId).toBe(9));
  expect(app.text()).not.toContain('無法確認任教分校');
  expect(localStorage.getItem('app_branch')).toBe('9');
  expect(submitBugReport).not.toHaveBeenCalled();
});

it('keeps retry available through repeated failures and removes it for a confirmed empty scope', async () => {
  await mountWithReportLauncher();
  teacherFetch = vi.fn().mockRejectedValueOnce(new TypeError('offline'))
    .mockResolvedValueOnce(new Response(null, { status: 503 }));
  teacherIds = [];
  await state().switchStaffMode('teacher');
  for (let attempt = 1; attempt <= 2; attempt += 1) {
    await flushPromises();
    expect(teacherFetch).toHaveBeenCalledTimes(attempt);
    expect(launcher().branchId).toBeNull();
    await app.get('[data-test="retry-teacher-scope"]').trigger('click');
  }
  await vi.waitFor(() => expect(state().userProfile.branch_ids).toEqual([]));
  expect(launcher().branchId).toBeNull();
  expect(launcher().teacherScopeFailed).toBe(false);
  expect(app.find('[data-test="retry-teacher-scope"]').exists()).toBe(false);
  expect(await openReport()).toBeNull();
});

it('does not display a late teacher profile error over the restored director scope', async () => {
  await mountWithReportLauncher();
  let reject;
  waitForTeacher = new Promise((_, fail) => { reject = fail; });
  const switching = state().switchStaffMode('teacher');
  await flushPromises();
  await state().switchStaffMode('director');
  reject(new TypeError('offline'));
  await switching;
  await flushPromises();
  expect(state().role).toBe('director');
  expect(launcher().branchId).toBe(15);
  expect(app.find('[data-test="retry-teacher-scope"]').exists()).toBe(false);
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
