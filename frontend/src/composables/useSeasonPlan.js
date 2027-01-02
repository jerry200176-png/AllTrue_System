// 假期加課: one campus's list, read fresh on every visit. Nothing here sends a message or books a lesson.
import { computed, ref, watch } from 'vue';
import { authedFetch } from '../lib/authedFetch.js';
import { humanizeApiErrorMessage } from '../lib/humanizeApiErrorMessage.js';
import { captureRequestScope } from '../lib/requestScope.js';

const PATH = '/api/v1/season-plan';

async function call(path, current, options = {}) {
  const response = await authedFetch(path, { ...options, headers: { Accept: 'application/json', 'Content-Type': 'application/json' } }, undefined, current);
  const body = await response.json().catch(() => ({}));
  if (!response.ok) throw Object.assign(new Error('season-plan'), { said: body.message, item: body.item });
  return body;
}

/** The filter a row belongs to; the names are the summary's counts. Rows, not students: two courses of one student are two decisions. */
export const viewOf = (item) => item.decision ?? (item.only_closure ? 'closure_only' : 'open');
const NONE = Object.freeze({ open: 0, approved: 0, skipped: 0, closure_only: 0 });
let saves = Promise.resolve(); // a read started right after a decision waits for it, so the home card never shows the old numbers

/** `summary` reads the counts alone (the home page must not load every student). */
export function useSeasonPlan(branchId, { summary = false } = {}) {
  const plan = ref(null); // the last answer for this campus: { branchId, enabled, season, items, counts }
  const loading = ref(true);
  const failed = ref(false);
  const counts = computed(() => (summary ? { ...NONE, ...plan.value?.counts }
    : (plan.value?.items ?? []).reduce((sum, item) => ({ ...sum, [viewOf(item)]: sum[viewOf(item)] + 1 }), NONE)));
  let turn = 0;

  async function load() {
    const mine = ++turn;
    const sameScope = captureRequestScope();
    const current = () => mine === turn && sameScope();
    const branch = Number(branchId()) || 0;
    if (plan.value?.branchId !== branch) plan.value = null; // another campus's students go at once
    if (!branch) return;
    loading.value = true;
    failed.value = false;
    try {
      await saves;
      const body = await call(`${PATH}?branch_id=${branch}${summary ? '&summary=1' : ''}`, current);
      if (!current()) return;
      const enabled = body.enabled === true;
      if (enabled && !(body.season?.key && (summary ? body.counts : Array.isArray(body.items)))) throw new Error('season-plan');
      const items = enabled && !summary ? body.items.map((item) => ({ ...item, saving: false, error: '' })) : [];
      plan.value = { branchId: branch, enabled, season: body.season, items, counts: enabled ? body.counts : null };
    } catch {
      if (current()) failed.value = true;
    }
    if (mine === turn) loading.value = false;
  }
  watch(() => Number(branchId()) || 0, load, { immediate: true });

  /** Shows the decision at once; puts the old one back when it was not saved, or the server's fresh row when its dates were taken. */
  async function decide(item, decision, parentAnswer = null) {
    if (item.saving) return;
    const before = { decision: item.decision, parent_answer: item.parent_answer };
    const { branchId: branch, season } = plan.value;
    Object.assign(item, { decision, parent_answer: parentAnswer, saving: true, error: '' });
    try {
      const sent = call(`${PATH}/decision`, captureRequestScope(), {
        method: 'PUT',
        body: JSON.stringify({
          branch_id: branch, season_key: season.key, student_id: item.student_id, course_id: item.course_id, decision, parent_answer: parentAnswer,
          ...(decision === 'approved' ? { slots: item.slots } : {}),
        }),
      });
      saves = Promise.allSettled([saves, sent]);
      const saved = await sent;
      // The dates and the message come back as stored, so what is copied is what was approved.
      Object.assign(item, { decision: saved.decision, parent_answer: saved.parent_answer, slots: saved.slots ?? item.slots, message: saved.message ?? item.message });
    } catch (error) {
      Object.assign(item, before, error.item, { error: humanizeApiErrorMessage(error.said, '沒有存到，請再按一次。') });
    }
    item.saving = false;
  }

  return { plan, loading, failed, counts, load, decide };
}
