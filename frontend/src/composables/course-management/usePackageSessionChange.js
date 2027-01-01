import { onScopeDispose, ref, watch } from 'vue';
import { getPackageSessionHistory, updatePackage } from '../../lib/coursePackagesApi.js';
import { isPackageMember } from '../../lib/courseMoneyState.js';
import { computePackageNextTotal } from '../../lib/packageSessions.js';
import { newKey } from '../../lib/paymentActions.js';
import { captureRequestScope, changedPageOwner, storedPageOwner } from '../../lib/requestScope.js';

const count = n => Number.isSafeInteger(n) && n >= 0;
const positive = n => count(n) && n > 0;
const receipt = r => positive(r?.revision) && ['renew', 'set', 'adjust'].includes(r.kind)
  && /^\d{4}-\d{2}-\d{2}$/.test(r.date) && [r.total_before, r.total_after, r.remaining_before, r.remaining_after].every(count)
  && r.total_after - r.total_before === r.amount && (r.kind !== 'renew' || r.amount > 0);
const inactive = '方案已異動，請重新核對';
// Only the known, public-safe ownership conflict may replace a generic error.
const ledgerConflict = '方案扣堂歸屬不一致，請先核對';
const conflictMessage = (error, fallback) =>
  error?.status === 409 && error.message === ledgerConflict ? ledgerConflict : fallback;
const blank = () => ({ loading: false, error: '', data: null });

export function usePackageSessionChange(activeCourse, campus, role) {
  const owner = storedPageOwner();
  const history = ref(blank());
  let current = () => false;
  let pending, operation;
  function invalidate() {
    current = () => false;
    history.value = blank();
    operation = pending = null;
  }

  async function reload() {
    invalidate();
    const course = activeCourse();
    if (!isPackageMember(course)) return;
    const pkg = Number(course.PackageID ?? course.package_id);
    const member = Number(course.id);
    const branch = Number(campus());
    const scope = captureRequestScope();
    const owns = () => current === owns && scope() && !changedPageOwner(owner, storedPageOwner());
    current = owns;
    if (![branch, member, pkg].every(positive) || !owns()) {
      history.value.error = inactive;
      return;
    }
    history.value.loading = true;
    try {
      const data = await getPackageSessionHistory(pkg, member);
      if (!owns()) return;
      if (data?.member_id !== member || data.package_id !== pkg || data.campus_id !== branch || !positive(data.student_id)
        || (course.student_id != null && Number(course.student_id) !== data.student_id)
        || !positive(data.total_sessions) || !count(data.remaining_sessions) || !count(data.revision)
        || !Array.isArray(data.changes) || !data.changes.every(receipt) || (data.changes[0]?.revision ?? 0) !== data.revision
        || typeof data.editable !== 'boolean') throw new Error();
      if (!count(data.used_sessions)) {
        history.value.error = '找不到方案已用堂數，請重新核對';
        return;
      }
      if (data.remaining_sessions !== Math.max(0, data.total_sessions - data.used_sessions)) throw new Error();
      history.value.data = data;
    } catch (error) {
      if (owns()) history.value.error = conflictMessage(error, '暫時無法核對各期堂數');
    } finally {
      if (current === owns) {
        history.value.loading = false;
        if (!owns()) history.value.error = inactive;
      }
    }
  }

  watch([activeCourse, campus, role, () => activeCourse()?.id, () => activeCourse()?.student_id,
    () => activeCourse()?.PackageID ?? activeCourse()?.package_id], reload, { flush: 'sync', immediate: true });
  onScopeDispose(invalidate);

  async function submit(mode, value, ownsForm) {
    const state = history.value;
    const data = state.data;
    const scope = current;
    if (!scope() || !ownsForm() || !data?.editable) throw new Error(state.error || inactive);
    const next = computePackageNextTotal({ mode, value, currentTotal: data.total_sessions, usedSessions: data.used_sessions });
    if (!next.ok) throw new Error(next.error);
    if (next.nextTotal < data.used_sessions) throw new Error('總堂數不可小於已使用堂數');
    if (next.nextTotal > 999) throw new Error('方案總堂數上限為 999 堂');
    if (next.nextTotal === data.total_sessions) throw new Error('總堂數未變更');
    const action = mode === 'set' ? 'set' : 'renew';
    if (pending) throw new Error('正在確認堂數');
    if (operation && (operation.action !== action || operation.quantity !== value)) {
      throw new Error('上次送出結果未確認，請先重新核對');
    }
    operation ??= {
      request_id: newKey(), member_id: data.member_id, student_id: data.student_id, campus_id: data.campus_id,
      action, quantity: value, revision: data.revision, expected_total: data.total_sessions, expected_used: data.used_sessions,
    };
    pending = operation;
    try {
      const response = await updatePackage(data.package_id, { total_sessions: next.nextTotal, session_change: operation });
      if (!scope() || !ownsForm()) return null;
      const row = response?.change;
      if (!receipt(row) || row.kind !== action || row.total_before !== data.total_sessions || row.total_after !== next.nextTotal
        || row.remaining_before !== data.remaining_sessions
        || row.revision <= data.revision || typeof response.replayed !== 'boolean') throw new Error();
      state.data = null; // Only a fresh read can open a second operation.
      const title = response.replayed ? '已確認上次紀錄，未重複加堂' : action === 'set' ? '共用堂數已更正' : '共用方案已續課';
      const delta = action === 'set' ? '總堂數更正為 ' + row.total_after : '本期新增 ' + row.amount;
      return { title, description: '原餘 ' + row.remaining_before + ' 堂，' + delta + ' 堂，當時可用 ' + row.remaining_after + ' 堂。' };
    } catch (error) {
      if (!scope() || !ownsForm()) return null;
      if ([403, 404, 409, 422].includes(error?.status)) {
        operation = null;
        state.error = error.status === 422 ? error.message : conflictMessage(error, inactive);
        state.data = null;
        throw new Error(state.error);
      }
      // Network loss may follow a committed write. Retry the identical intent with the original key.
      state.error = '結果待確認，可原樣重送或重新核對';
      throw new Error(state.error);
    } finally {
      if (current === scope) pending = null;
    }
  }
  return { history, reload, submit };
}
