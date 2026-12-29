import { onScopeDispose, reactive, watch } from 'vue';
import { isDirectorRole } from '../lib/roleCapabilities.js';
import { isPackageMember } from '../lib/courseMoneyState.js';

const positive = id => Number.isSafeInteger(id) && id > 0;
const stale = '課程或分校資料已變更，請回學費收取重新選取。';
const unavailable = '目前無法核對課程，請重查，或略過這一門。';

// Fetch only one course at a time. Do not resolve the student from the current page of a paginated list.
export function readRenewalCourse(payload, scope) {
  const list = Array.isArray(payload) ? payload : payload?.data;
  const c = Array.isArray(list) && list.length === 1 && list[0];
  // A paid, still-running contract can move to history when the last lesson is used.
  const completed = c?.history_reason === 'completed' && c.remaining_sessions === 0
    && (c.remaining_minutes == null || c.remaining_minutes === 0);
  if (!c || c.id !== scope.courseId || c.student_id !== scope.studentId
    || Number(c.student?.CampusID) !== scope.branchId || !c.student_name || !(c.subject_name || c.subject)
    || !positive(c.teacher_id) || c.payment_type !== 'session' || c.ScheduleMode !== 'count'
    || c.status !== 'active' || c.closed_reason || c.renewed_by_newer_course || Number(c.Stop) > 0
    || (c.is_active_course === false && !completed) || c.payment_status !== 'paid'
    || ['trial', 'tutoring'].includes(c.class_type) || isPackageMember(c)
    || c.usage_balance_status === 'review_required') throw new Error(stale);
  return c;
}

export function useRenewalSelection({ props, active, consume, token, request, open, close, refresh }) {
  const flow = reactive({
    scope: null, loading: false, problem: '', summary: '', uncertain: false, checking: false,
    reviewed: 0, skipped: 0, needsReview: 0,
  });
  let controller, queue = [], index = 0, verify = null;
  function retire() {
    controller?.abort();
    controller = verify = null;
    if (flow.scope) close();
    queue = [];
    index = 0;
    Object.assign(flow, { scope: null, summary: '', problem: '', loading: false, uncertain: false, checking: false });
  }

  function finish() {
    const { reviewed, skipped, needsReview } = flow;
    retire();
    flow.summary = ['已建立 ' + reviewed + ' 門', '略過 ' + skipped + ' 門', ...(needsReview ? ['待核對 ' + needsReview + ' 門'] : [])].join('，');
    if (reviewed || needsReview) refresh();
  }

  async function load() {
    if (index === queue.length) return finish();
    controller?.abort();
    controller = new AbortController();
    const { signal } = controller;
    const { studentId, courseId } = queue[index];
    const branchId = Number(props.branchId);
    flow.scope = { studentId, courseId, branchId, signal, progress: '第 ' + (index + 1) + '/' + queue.length + ' 門' };
    flow.loading = true;
    flow.problem = '';
    try {
      const access = await token();
      if (signal.aborted) return;
      if (!access) throw new Error(unavailable);
      const query = new URLSearchParams({ student_id: studentId, course_id: courseId, campus_id: branchId });
      const res = await request('/api/v1/student-classes?' + query, { signal, credentials: 'include', cache: 'no-store' }, access);
      if (!res.ok) throw new Error(unavailable);
      const payload = await res.json();
      if (signal.aborted) return;
      const course = readRenewalCourse(payload, flow.scope);
      if (!open(course)) throw new Error(unavailable);
    } catch (e) {
      if (!signal.aborted) flow.problem = e?.message === stale ? stale : unavailable;
    } finally {
      if (!signal.aborted) flow.loading = false;
    }
  }

  function advance(committed = false) {
    if (!flow.scope || flow.loading || flow.checking) return;
    if (committed === true) flow.reviewed++;
    else if (flow.uncertain) flow.needsReview++;
    else flow.skipped++;
    flow.uncertain = false;
    verify = null;
    close();
    index++;
    return load();
  }

  function stop() {
    if (!flow.scope || flow.checking) return;
    if (flow.uncertain) flow.needsReview++;
    flow.skipped += queue.length - index - Number(flow.uncertain);
    finish();
  }

  function hold(recheck) {
    if (!flow.scope || typeof recheck !== 'function') return;
    flow.uncertain = true;
    verify = recheck;
  }

  async function recheck() {
    if (!verify || flow.checking) return;
    const owner = controller;
    flow.checking = true;
    let message;
    try { message = await verify(); } catch { message = '目前無法核對建立結果，請稍後再查，不要重送。'; }
    if (controller !== owner) return;
    flow.checking = false;
    return message;
  }

  function start(selection) {
    retire();
    const { branchId, items } = selection;
    if (!isDirectorRole(props.userRole) || branchId !== Number(props.branchId) || !positive(branchId)
      || !Array.isArray(items) || !items.length || !items.every(i => positive(i?.studentId) && positive(i?.courseId))
      || new Set(items.map(i => i.courseId)).size !== items.length) {
      flow.summary = stale;
      return;
    }
    queue = items.map(({ studentId, courseId }) => ({ studentId, courseId }));
    flow.reviewed = flow.skipped = flow.needsReview = 0;
    return load();
  }

  watch([() => props.branchId, () => props.userRole, active], retire, { flush: 'sync' });
  watch([() => props.initialRenewals, active], ([selection, shown]) => {
    if (!selection || !shown) return;
    consume();
    void start(selection);
  }, { immediate: true, flush: 'post' });
  onScopeDispose(retire);
  return Object.assign(flow, { advance, stop, hold, recheck, retry: () => !flow.loading && flow.problem && load() });
}
