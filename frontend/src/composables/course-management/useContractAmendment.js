import { getCurrentInstance, onActivated, onBeforeUpdate, onScopeDispose, ref } from 'vue';
import { captureRequestScope, changedPageOwner, storedPageOwner } from '../../lib/requestScope';
import { authedFetch, getAccessToken } from '../../lib/authedFetch';

// Contract amendment (調整合約總堂數) preview/submit and revert (撤銷調整) flows for
// CourseManagement: modal state, the contract-amendment[/preview|/revert[/preview]]
// requests, the stale-preview guard and their error copy. The page owns the adjustment
// chooser (which course types may amend) and supplies `reload` (list refresh) and
// `notify` (toast) for the post-success UI.
const JSON_HEADERS = { 'Content-Type': 'application/json', Accept: 'application/json' };
const NEED_LOGIN = '登入狀態已失效，請重新登入。';

const STALE = '預覽已過期，請重新預覽後再送出。';

function matchesCourse(preview, id) {
  return preview?.student_class_id != null && String(preview.student_class_id) === String(id);
}

async function post(url, body, fallbackMessage, current) {
  const token = await getAccessToken();
  if (!current()) return;
  if (!token) throw new Error(NEED_LOGIN);
  const res = await authedFetch(url, {
    method: 'POST', credentials: 'include', headers: JSON_HEADERS, body: JSON.stringify(body),
  }, token);
  if (!current()) return;
  const data = await res.json().catch(() => null);
  if (!current()) return;
  if (!res.ok) throw new Error(data?.message || fallbackMessage);
  return data;
}

// The parent closes the revert dialog by setting its show ref directly.
// Reopening even the same course starts a distinct visit. Keep an uninterrupted
// visit across an ordinary page switch or a credential refresh by the same user.
function dialogVisit(show, course, preview, loading, submitting, error) {
  const owner = storedPageOwner();
  let disposed = false;
  let visit = null;

  function reset() {
    visit = null;
    show.value = false;
    course.value = null;
    preview.value = null;
    loading.value = false;
    submitting.value = false;
    error.value = '';
  }

  function expire() {
    if (visit && !visit.owns()) reset();
  }

  if (getCurrentInstance()) {
    onBeforeUpdate(expire);
    onActivated(expire);
  }
  onScopeDispose(() => { disposed = true; reset(); }, true);

  function begin(c) {
    expire();
    if (disposed || !c?.id || changedPageOwner(owner, storedPageOwner())) return;
    reset();
    const id = c.id;
    const inScope = captureRequestScope();
    const owns = () => visit === ticket && !disposed && inScope() && String(course.value?.id) === String(id);
    const ticket = { id, owns, current: () => owns() && show.value };
    visit = ticket;
    course.value = c;
    show.value = true;
    return ticket;
  }

  function active() {
    expire();
    return visit?.current() ? visit : null;
  }

  return { begin, reset, active };
}

export function useContractAmendment({ reload, notify }) {
  const showModal = ref(false);
  const course = ref(null);
  const preview = ref(null);
  const previewLoading = ref(false);
  const submitting = ref(false);
  const error = ref('');

  const amend = dialogVisit(showModal, course, preview, previewLoading, submitting, error);

  function open(c) {
    amend.begin(c);
  }

  function close() {
    if (submitting.value || previewLoading.value) return;
    amend.reset();
  }

  async function loadPreview(newSessionCount) {
    const c = amend.active();
    if (!c || previewLoading.value || submitting.value) return;
    previewLoading.value = true;
    error.value = '';
    preview.value = null;
    try {
      const data = await post(`/api/v1/student-classes/${c.id}/contract-amendment/preview`,
        { new_session_count: Number(newSessionCount) }, '無法預覽合約調整。', c.current);
      if (!c.current()) return;
      if (!matchesCourse(data, c.id) || Number(data.new_session_count) !== Number(newSessionCount)) {
        throw new Error(STALE);
      }
      preview.value = data;
    } catch (e) {
      if (c.current()) error.value = e?.message || '無法預覽合約調整。';
    } finally {
      if (c.current()) previewLoading.value = false;
    }
  }

  async function submit({ newSessionCount, reason }) {
    const c = amend.active();
    if (!c || !preview.value || previewLoading.value || submitting.value) return;
    if (!matchesCourse(preview.value, c.id) || Number(preview.value.new_session_count) !== Number(newSessionCount)) {
      error.value = STALE;
      preview.value = null;
      return;
    }
    submitting.value = true;
    error.value = '';
    try {
      const body = await post(`/api/v1/student-classes/${c.id}/contract-amendment`,
        { new_session_count: Number(newSessionCount), reason }, '合約調整失敗。', c.current);
      if (!c.current()) return;
      showModal.value = false;
      preview.value = null;
      await reload();
      if (!c.owns()) return;
      notify({
        title: '合約已提前結束',
        description: body?.message || `已調整為 ${newSessionCount} 堂；已上課紀錄保留，帳務未變更。`,
        variant: 'success', durationMs: 7000,
      });
    } catch (e) {
      if (c.current()) error.value = e?.message || '合約調整失敗。';
    } finally {
      if (c.owns()) submitting.value = false;
    }
  }

  // Revert (撤銷調整) of an amended course.
  const showRevertModal = ref(false);
  const revertCourse = ref(null);
  const revertPreview = ref(null);
  const revertLoading = ref(false);
  const revertSubmitting = ref(false);
  const revertError = ref('');
  const revert = dialogVisit(showRevertModal, revertCourse, revertPreview, revertLoading, revertSubmitting, revertError);
  const revertRequest = (c, path, body) => post(
    `/api/v1/student-classes/${c.id}/contract-amendment/revert${path}`, body, '撤銷調整失敗。', c.current);

  async function openRevert(courseToRestore) {
    const c = revert.begin(courseToRestore);
    if (!c) return;
    revertLoading.value = true;
    try {
      const data = await revertRequest(c, '/preview', {});
      if (!c.current()) return;
      if (!matchesCourse(data, c.id)) throw new Error(STALE);
      revertPreview.value = data;
    } catch (e) {
      if (c.current()) revertError.value = e?.message || '無法預覽撤銷調整。';
    } finally {
      if (c.current()) revertLoading.value = false;
    }
  }

  async function submitRevert(reason) {
    const c = revert.active();
    if (!c || revertLoading.value || revertSubmitting.value || !matchesCourse(revertPreview.value, c.id)) return;
    revertSubmitting.value = true;
    revertError.value = '';
    try {
      const body = await revertRequest(c, '', { reason });
      if (!c.current()) return;
      showRevertModal.value = false;
      revertPreview.value = null;
      await reload();
      if (c.owns()) notify({ title: '已撤銷調整', description: body?.message, variant: 'success', durationMs: 7000 });
    } catch (e) {
      if (c.current()) revertError.value = e?.message || '撤銷調整失敗。';
    } finally {
      if (c.owns()) revertSubmitting.value = false;
    }
  }

  return {
    showModal, course, preview, previewLoading, submitting, error, open, close, loadPreview, submit,
    showRevertModal, revertCourse, revertPreview, revertLoading, revertSubmitting, revertError, openRevert, submitRevert,
  };
}
