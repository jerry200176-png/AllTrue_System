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
        <textarea id="tc-waive-reason" v-model="reason" @input="error = ''" class="tw:w-full tw:rounded-xl tw:border tw:border-border tw:bg-card tw:p-3 tw:text-tpl-body tw:text-foreground tw:outline-none tw:focus-visible:ring-3 tw:focus-visible:ring-ring/50" placeholder="請輸入不收原因…" maxlength="200" rows="3"></textarea>
        <div class="tw:text-right tw:text-tpl-caption tw:tabular-nums tw:text-tpl-secondary">{{ reason.length }} / 200</div>
      </div>
      <p v-if="error" class="tw:m-0 tw:text-tpl-body tw:text-[var(--ds-danger-text)]" role="alert" data-testid="tc-waive-error">{{ error }}</p>
      <DialogFooter class="tw:gap-2">
        <Button variant="outline" :class="[control.row, 'tw:text-foreground']" :disabled="loading" @click="$emit('close')">取消</Button>
        <Button variant="destructive" :class="control.row" data-testid="tc-waive-confirm" :disabled="reason.trim().length < 2 || loading || amount === null" @click="confirm">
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
import { ref, watch } from 'vue';
import { Loader2 } from '@lucide/vue';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { control } from '@/components/ui/page';
import { authedFetch } from '../../lib/authedFetch'; // it attaches the live session token itself
import { WAIVED_LABEL } from '../../lib/courseMoneyState.js';

const props = defineProps({ course: { type: Object, default: null } }); // { id, student_name, subject }
const emit = defineEmits(['close', 'waived']);
const reason = ref('');
const amount = ref(null);
const failed = ref(false);
const loading = ref(false);
const error = ref('');

watch(() => props.course?.id, async (id) => {
  reason.value = ''; amount.value = null; failed.value = false; error.value = '';
  if (id == null) return;
  try {
    const resp = await authedFetch(`/api/v1/accounting/settled-courses?course_id=${encodeURIComponent(id)}`, { headers: { Accept: 'application/json' } });
    const match = resp.ok ? ((await resp.json()).data || [])[0] : null;
    if (props.course?.id !== id) return; // another contract was opened meanwhile
    if (match) amount.value = Number(match.waivable_amount ?? 0); else failed.value = true;
  } catch { if (props.course?.id === id) failed.value = true; }
}, { immediate: true });

async function confirm() {
  const text = reason.value.trim();
  if (!props.course || text.length < 2 || amount.value === null || loading.value) return;
  loading.value = true; error.value = '';
  try {
    const resp = await authedFetch(`/api/v1/accounting/courses/${props.course.id}/waive`, {
      method: 'POST',
      headers: { Accept: 'application/json', 'Content-Type': 'application/json' },
      body: JSON.stringify({ reason: text, expected_amount: amount.value }),
    });
    if (!resp.ok) throw new Error((await resp.json().catch(() => ({}))).message || `操作失敗（${resp.status}）`);
    emit('waived', props.course);
  } catch (e) {
    error.value = e.message || `改成「${WAIVED_LABEL}」失敗`;
  } finally {
    loading.value = false;
  }
}
</script>
