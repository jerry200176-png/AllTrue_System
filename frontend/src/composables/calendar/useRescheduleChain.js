import { computed, onScopeDispose, ref, watch } from 'vue';
import { computeEndTime, normalizeTimeTo30 } from '../../lib/calendarFormat.js';
import { captureRequestScope } from '../../lib/requestScope.js';

/** #6468: the wanted slot is taken → ask the server which other lesson could move. Every answer belongs to one form state. */
export function useRescheduleChain({ branchId, show, form, preview, error, getToken, onApplied, fetchImpl = (...a) => fetch(...a) }) {
  const enabled = ref(false);
  const loading = ref(false);
  const submitting = ref(false);
  const options = ref(null);
  const notes = ref([]);
  const emptyReason = ref('');
  const fits = ref(false);
  let turn = 0; // a newer form, campus or dialog makes every older answer void

  const reset = () => {
    turn += 1;
    options.value = null;
    notes.value = [];
    emptyReason.value = '';
    fits.value = false;
    loading.value = false;
  };
  const lost = () => { throw new Error('連線斷了，不確定有沒有完成。請關掉視窗，重新整理課表確認。'); };
  const again = () => { throw new Error('連線斷了，還沒找到排法。課表沒有變動，請再按一次。'); };
  const call = async (method, path, body) => {
    const mine = turn;
    const visit = visitId;
    const token = await getToken();
    const broken = path === 'schedule-chain/plan' ? again : lost; // asking for a proposal changes nothing
    if (!inScope(visit) || (method !== 'GET' && mine !== turn)) throw new Error('畫面已經換過，這次沒有送出。請重新打開調課。');
    const response = await fetchImpl(`/api/v1/${path}`, {
      method, credentials: 'include',
      headers: { Accept: 'application/json', Authorization: `Bearer ${token}`, ...(body ? { 'Content-Type': 'application/json' } : {}) },
      ...(body ? { body: JSON.stringify(body) } : {}),
    }).catch(broken);
    const data = await response.json().catch(() => (response.ok ? broken() : {}));
    if (!inScope(visit)) throw new Error('畫面已經換過。請重新整理課表確認。');
    if (!response.ok) throw new Error(/[\u4e00-\u9fff]/.test(data?.message || '') ? data.message : '沒有完成。請確認日期不是過去，重新整理課表後再試。');
    return data;
  };
  const wanted = () => {
    const f = form.value;
    const start = normalizeTimeTo30(f.new_start);
    return {
      branch_id: Number(branchId.value), student_class_id: f.course_id, old_date: f.original_date, old_start_time: String(f.original_start).slice(0, 5),
      new_date: f.new_date, start_time: start, end_time: computeEndTime(start, f.duration_hours), subject: f.subject || null,
    };
  };

  // Bind every action to the account that opened the form, even before another tab's
  // storage event is delivered. A → B → A is still a different campus visit.
  let visitId = 0;
  let sameVisit = () => false;
  function invalidate() {
    visitId += 1;
    enabled.value = false;
    reset();
  }
  function inScope(visit) {
    if (visit !== visitId || !show.value) return false;
    if (sameVisit()) return true;
    invalidate();
    return false;
  }
  onScopeDispose(invalidate);
  watch([show, () => Number(branchId.value) || 0], async ([open, campus]) => {
    invalidate();
    if (!open || !Number.isSafeInteger(campus) || campus < 1) return;
    sameVisit = captureRequestScope();
    const visit = visitId;
    const answer = await call('GET', `schedule-chain?branch_id=${campus}`).catch(() => null);
    if (inScope(visit)) enabled.value = answer?.enabled === true;
  }, { immediate: true, flush: 'sync' });
  watch([form, () => form.value.new_date, () => form.value.new_start, () => form.value.duration_hours, () => form.value.subject], reset, { flush: 'sync' });

  // `replan`: asked again after a "no" was saved or a note removed. The server counts it as the same proposal.
  async function ask(replan) {
    if (!enabled.value || !inScope(visitId)) return;
    reset();
    const mine = turn;
    error.value = '';
    loading.value = true;
    try {
      const data = await call('POST', 'schedule-chain/plan', replan ? { ...wanted(), replan: true } : wanted());
      if (mine !== turn) return;
      options.value = data.options || [];
      notes.value = data.notes || [];
      emptyReason.value = data.empty_reason || '';
      fits.value = data.fits === true;
    } catch (e) {
      if (mine === turn) error.value = e.message;
    } finally {
      if (mine === turn) loading.value = false;
    }
  }
  const plan = () => ask(false); // also a click handler: never pass the event on as `replan`
  /** Writes are never repeated on their own: one tap, one request, and the server's words on failure. */
  async function write(run) {
    if (submitting.value || !enabled.value || !inScope(visitId)) return;
    const mine = turn;
    submitting.value = true;
    error.value = '';
    try {
      await run();
      return mine === turn;
    } catch (e) {
      if (mine === turn) error.value = e.message;
      return false;
    } finally {
      submitting.value = false;
    }
  }
  async function apply(option) {
    const body = { ...wanted(), moves: option.moves.filter(m => !m.requested).map(m => ({ session_id: m.session_id, from: m.from, to: m.to })) };
    if (await write(async () => (await call('POST', 'schedule-chain/apply', body))?.committed === true || lost())) await onApplied(option);
  }
  async function refuse(note) {
    const { student_id, kind, weekday, start_time, end_time } = note; // the name is only for the button
    if (await write(async () => {
      const data = await call('POST', 'scheduling-notes', { branch_id: Number(branchId.value), student_id, kind, weekday, start_time, end_time });
      if (!Number.isSafeInteger(data?.id) || data.id < 1) lost();
    })) await ask(true);
  }
  async function forget(note) {
    if (await write(async () => {
      const data = await call('DELETE', `scheduling-notes/${note.id}?branch_id=${Number(branchId.value)}`);
      if (data?.removed !== true) lost();
    })) await ask(true);
  }
  function dismiss(option) {
    if (!options.value.some(o => o.key === option.key)) return;
    // Only a count for the campus's numbers (#6468 phase 1). Nothing on screen depends on it, so a failure is silent.
    const campus = Number(branchId.value);
    Promise.resolve().then(getToken).then(token => fetchImpl('/api/v1/schedule-chain/refuse', {
      method: 'POST', credentials: 'include',
      headers: { Accept: 'application/json', Authorization: `Bearer ${token}`, 'Content-Type': 'application/json' },
      body: JSON.stringify({ branch_id: campus }),
    })).catch(() => {});
    options.value = options.value.filter(o => o.key !== option.key);
    if (!options.value.length) emptyReason.value = '沒有別的排法了。請換一個新時間。';
  }

  return {
    visible: computed(() => enabled.value && (Boolean(preview.value?.blocked) || Boolean(error.value) || loading.value || options.value !== null)),
    choosing: computed(() => Boolean(options.value?.length)),
    submitting,
    panel: computed(() => ({ options: options.value, notes: notes.value, emptyReason: emptyReason.value, fits: fits.value, loading: loading.value, submitting: submitting.value })),
    on: { plan, apply, refuse, forget, dismiss },
  };
}
