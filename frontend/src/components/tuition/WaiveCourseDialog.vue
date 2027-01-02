<template>
  <Dialog :open="!!course" @update:open="(v) => { if (!v && !loading) $emit('close'); }">
    <DialogContent v-if="course" data-testid="tc-waive-dialog" class="tw:flex tw:flex-col tw:gap-4 tw:sm:max-w-md">
      <DialogHeader>
        <DialogTitle class="tw:text-tpl-list tw:font-bold">改成「{{ WAIVED_LABEL }}」</DialogTitle>
        <DialogDescription class="tw:text-tpl-caption tw:text-tpl-secondary">這筆改成「{{ WAIVED_LABEL }}」，不再列入未繳。紀錄會保留。</DialogDescription>
      </DialogHeader>
      <div class="tw:flex tw:flex-col tw:gap-1 tw:rounded-2xl tw:bg-muted tw:px-4 tw:py-3">
        <span class="tw:text-tpl-body tw:font-semibold tw:text-foreground">{{ course.student_name }} — {{ course.subject }}</span>
        <small class="tw:text-tpl-caption tw:tabular-nums tw:text-tpl-secondary" data-testid="tc-waive-amount">{{ amount === null ? (failed ? '無法取得不收金額' : '金額載入中…') : `不收金額 NT$ ${amount.toLocaleString('zh-TW')}` }}</small>
      </div>
      <div class="tw:flex tw:flex-col tw:gap-1.5">
        <label class="tw:text-tpl-caption tw:font-semibold tw:text-foreground" for="tc-waive-reason">不收原因（必填）</label>
        <textarea id="tc-waive-reason" v-model="reason" :disabled="loading || locked" @input="!locked && (error = '')" class="tw:w-full tw:rounded-xl tw:border tw:border-border tw:bg-card tw:p-3 tw:text-tpl-body tw:text-foreground tw:outline-none tw:focus-visible:ring-3 tw:focus-visible:ring-ring/50 tw:disabled:opacity-50" placeholder="請輸入不收原因…" maxlength="200" rows="3"></textarea>
        <div class="tw:text-right tw:text-tpl-caption tw:tabular-nums tw:text-tpl-secondary">{{ reason.length }} / 200</div>
      </div>
      <div v-if="error" ref="errorNotice">
        <p class="tw:m-0 tw:text-tpl-body tw:text-[var(--ds-danger-text)]" role="alert" data-testid="tc-waive-error">{{ error }}</p>
      </div>
      <DialogFooter class="tw:gap-2">
        <Button variant="outline" :class="[control.row, 'tw:text-foreground']" :disabled="loading" @click="$emit('close')">取消</Button>
        <Button variant="destructive" :class="control.row" data-testid="tc-waive-confirm" :disabled="locked || reason.trim().length < 2 || loading || amount === null" @click="confirm">
          <Loader2 v-if="loading" class="tw:size-4 tw:animate-spin" :stroke-width="2" aria-hidden="true" />
          改成「{{ WAIVED_LABEL }}」
        </Button>
      </DialogFooter>
    </DialogContent>
  </Dialog>
</template>

<script setup>
// 確認不收 for one ended contract that still owes. One dialog for 帳務中心 and 課程管理 (in-app #610), so the
// amount and the request are the same wherever it is opened. The amount is the server's own waivable_amount,
// sent back as expected_amount: the server refuses if it changed in between.
import { onActivated, onDeactivated, ref, watch } from 'vue';
import { Loader2 } from '@lucide/vue';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { control } from '@/components/ui/page';
import { authedFetch } from '../../lib/authedFetch'; // it attaches the live session token itself
import { captureRequestScope } from '../../lib/requestScope.js';
import { WAIVED_LABEL } from '../../lib/courseMoneyState.js';

const props = defineProps({ course: { type: Object, default: null } }); // { id, student_name, subject }
const emit = defineEmits(['close', 'waived']);
const reason = ref('');
const amount = ref(null);
const failed = ref(false);
const loading = ref(false);
const locked = ref(false);
const error = ref('');
const errorNotice = ref(null);
watch(error, (message) => {
  if (message) errorNotice.value?.scrollIntoView?.({ block: 'nearest' });
}, { flush: 'post' });

const active = ref(true);
onDeactivated(() => {
  active.value = false;
  if (props.course) emit('close');
});
onActivated(() => { active.value = true; });

// Each open/course visit owns its draft and responses, including reopening the same course.
let visit = null;
function current(owner) {
  if (!owner || owner !== visit || !active.value || !props.course || Number(props.course.id) !== owner.id) return false;
  if (owner.inScope()) return true;
  amount.value = null;
  reason.value = '';
  failed.value = true;
  locked.value = true;
  error.value = '使用者或分校已變動，請關閉後重新查詢。';
  return false;
}

function validAmount(row, expectedId) {
  if (!row || typeof row !== 'object') return null;
  if (!Number.isSafeInteger(row.student_class_id) || row.student_class_id !== expectedId) return null;
  const val = row.waivable_amount;
  if (!Number.isSafeInteger(val) || val <= 0) return null;
  return val;
}

watch([() => props.course, active], async ([course, visible], _, cleanup) => {
  reason.value = '';
  amount.value = null;
  failed.value = false;
  loading.value = false;
  locked.value = false;
  error.value = '';
  if (!course || !visible) {
    visit = null;
    return;
  }
  const id = Number(course.id);
  if (!Number.isSafeInteger(id) || id <= 0) {
    failed.value = true;
    visit = null;
    return;
  }
  const owner = { id, course, inScope: captureRequestScope() };
  visit = owner;
  const reader = new AbortController();
  cleanup(() => {
    if (visit === owner) visit = null;
    reader.abort();
  });
  try {
    const resp = await authedFetch(`/api/v1/accounting/settled-courses?course_id=${encodeURIComponent(id)}`, {
      headers: { Accept: 'application/json' },
      signal: reader.signal,
    }, undefined, () => current(owner));
    if (!current(owner)) return;
    if (!resp.ok) {
      failed.value = true;
      return;
    }
    const payload = await resp.json();
    if (!current(owner)) return;
    const rows = Array.isArray(payload?.data) ? payload.data : [];
    const match = rows.find((r) => Number.isSafeInteger(r?.student_class_id) && r.student_class_id === id);
    const parsed = validAmount(match, id);
    if (parsed !== null) amount.value = parsed;
    else failed.value = true;
  } catch {
    if (current(owner)) failed.value = true;
  }
}, { immediate: true });

function hold() {
  locked.value = true;
  error.value = '操作結果尚未確認。請先在帳務中心核對這門課的狀態，避免重複送出。';
}

async function confirm() {
  const owner = visit;
  const text = reason.value.trim();
  const expected = amount.value;
  if (!current(owner) || text.length < 2 || expected === null || loading.value || locked.value) return;
  loading.value = true;
  error.value = '';
  try {
    // Guard the session lookup too; once POST is dispatched, do not abort it.
    const resp = await authedFetch(`/api/v1/accounting/courses/${owner.id}/waive`, {
      method: 'POST',
      headers: { Accept: 'application/json', 'Content-Type': 'application/json' },
      body: JSON.stringify({ reason: text, expected_amount: expected }),
    }, undefined, () => current(owner));
    if (!current(owner)) return;
    if (!resp.ok) {
      const body = await resp.json().catch(() => ({}));
      if (!current(owner)) return;
      if (resp.status === 409) {
        locked.value = true;
        error.value = body.message || '金額已變動，請重新整理';
        return;
      }
      if (![400, 401, 403, 404, 422, 429].includes(resp.status)) return hold();
      error.value = body.message || `操作失敗（${resp.status}）`;
      return;
    }
    const result = await resp.json();
    if (!current(owner)) return;
    if (result?.success === false || result?.student_class_id !== owner.id || result?.outstanding_amount !== expected) {
      return hold();
    }
    locked.value = true;
    emit('waived', owner.course);
  } catch {
    if (current(owner)) hold();
  } finally {
    if (visit === owner) loading.value = false;
  }
}
</script>
