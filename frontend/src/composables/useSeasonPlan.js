// 假期加課: one campus's list, read fresh on every visit. Nothing here sends a message or books a lesson.
import { computed, ref, watch } from 'vue';
import { authedFetch } from '../lib/authedFetch.js';
import { humanizeApiErrorMessage } from '../lib/humanizeApiErrorMessage.js';
import { captureRequestScope } from '../lib/requestScope.js';

const PATH = '/api/v1/season-plan';

async function call(path, current, options = {}) {
  const response = await authedFetch(path, { ...options, headers: { Accept: 'application/json', 'Content-Type': 'application/json' } }, undefined, current);
  const body = await response.json().catch(() => ({}));
  if (!response.ok) throw Object.assign(new Error('season-plan'), { said: body.message });
  return body;
}

/** 要看 = nobody decided yet. Rows, not students: two courses of one student are two decisions. */
export const viewOf = (item) => item.decision ?? 'open';

export function useSeasonPlan(branchId) {
  const plan = ref(null); // the last answer for this campus: { branchId, enabled, season, items }
  const loading = ref(true);
  const failed = ref(false);
  const counts = computed(() => (plan.value?.items ?? []).reduce((sum, item) => ({ ...sum, [viewOf(item)]: sum[viewOf(item)] + 1 }), { open: 0, approved: 0, skipped: 0 }));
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
      const { enabled, season, items } = await call(`${PATH}?branch_id=${branch}`, current);
      if (!current()) return;
      if (enabled === true && !(season?.key && Array.isArray(items))) throw new Error('season-plan');
      plan.value = { branchId: branch, enabled: enabled === true, season, items: enabled === true ? items.map((item) => ({ ...item, saving: false, error: '' })) : [] };
    } catch {
      if (current()) failed.value = true;
    }
    if (mine === turn) loading.value = false;
  }
  watch(() => Number(branchId()) || 0, load, { immediate: true });

  /** Shows the decision at once; puts the old one back when it was not saved. */
  async function decide(item, decision, parentAnswer = null) {
    if (item.saving) return;
    const before = { decision: item.decision, parent_answer: item.parent_answer };
    const { branchId: branch, season } = plan.value;
    Object.assign(item, { decision, parent_answer: parentAnswer, saving: true, error: '' });
    try {
      const saved = await call(`${PATH}/decision`, captureRequestScope(), {
        method: 'PUT',
        body: JSON.stringify({ branch_id: branch, season_key: season.key, student_id: item.student_id, course_id: item.course_id, decision, parent_answer: parentAnswer }),
      });
      Object.assign(item, { decision: saved.decision, parent_answer: saved.parent_answer });
    } catch (error) {
      Object.assign(item, before, { error: humanizeApiErrorMessage(error.said, '沒有存到，請再按一次。') });
    }
    item.saving = false;
  }

  return { plan, loading, failed, counts, load, decide };
}
