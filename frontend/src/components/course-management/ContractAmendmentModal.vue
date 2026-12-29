<template>
  <FormDialog
    :open="show"
    title="提前結束／調整合約總堂數"
    :description="`${course?.student_name || '此學生'}／${subjectLabel}／來源課程`"
    submit-label="確認提前結束"
    submit-testid="amendment-submit"
    :loading="submitting || loadingPreview"
    :dirty="!!reason.trim()"
    :submit-disabled="loadingPreview || !preview || !cleanReason || preview.new_session_count !== newSessionCount"
    data-testid="contract-amendment-dialog"
    @update:open="(isOpen) => { if (!isOpen) $emit('close'); }"
    @submit="onSubmit"
  >
    <div class="tw:flex tw:flex-col tw:gap-4">
      <Alert tone="info" title="這不是堂次轉移">不需要目標課程；原合約與已上課紀錄保留，未來預排只會被取消。</Alert>

      <dl class="tw:m-0 tw:divide-y tw:divide-border tw:rounded-xl tw:border tw:border-border tw:text-tpl-body">
        <div class="tw:flex tw:items-baseline tw:justify-between tw:gap-4 tw:px-4 tw:py-2"><dt class="tw:text-tpl-secondary">目前總堂數</dt><dd class="tw:m-0 tw:font-bold tw:tabular-nums">{{ currentCount }}</dd></div>
        <div class="tw:flex tw:items-baseline tw:justify-between tw:gap-4 tw:px-4 tw:py-2"><dt class="tw:text-tpl-secondary">目前剩餘</dt><dd class="tw:m-0 tw:font-bold tw:tabular-nums">{{ currentRemaining }}</dd></div>
        <div class="tw:flex tw:items-baseline tw:justify-between tw:gap-4 tw:px-4 tw:py-2"><dt class="tw:text-tpl-secondary">已完成</dt><dd class="tw:m-0 tw:font-bold tw:tabular-nums">{{ preview?.completed_sessions ?? '—' }}</dd></div>
      </dl>

      <div class="tw:flex tw:flex-col tw:gap-2">
        <Label for="amendment-new-count">調整後總堂數</Label>
        <div class="tw:flex tw:flex-wrap tw:items-center tw:gap-2">
          <Input id="amendment-new-count" v-model.number="newSessionCount" type="number" @keydown.enter.prevent inputmode="numeric" min="1" :max="Math.max(1, currentCount - 1)" step="1" :disabled="submitting || loadingPreview" class="tw:h-11 tw:w-32 tw:text-tpl-body tw:tabular-nums" />
          <Button type="button" variant="outline" :class="control.row" data-testid="amendment-preview" :disabled="loadingPreview || submitting || !validCount" @click="$emit('preview', newSessionCount)">
            {{ loadingPreview ? '檢查中…' : '預覽影響' }}
          </Button>
        </div>
        <p class="tw:m-0 tw:text-tpl-body tw:text-tpl-secondary tw:text-pretty">新總堂數不可低於已完成堂數；送出前必須先完成預覽。</p>
      </div>

      <div v-if="preview" class="tw:flex tw:flex-col tw:gap-3 tw:rounded-xl tw:border tw:border-border tw:bg-muted tw:p-4" role="status" data-testid="amendment-preview-result">
        <p class="tw:m-0 tw:flex tw:items-center tw:justify-center tw:gap-3 tw:text-tpl-list tw:tabular-nums"><strong>{{ preview.original_session_count }} 堂</strong><span aria-hidden="true">→</span><strong>{{ preview.new_session_count }} 堂</strong></p>
        <dl class="tw:m-0 tw:grid tw:grid-cols-[minmax(0,1fr)_auto] tw:gap-x-4 tw:gap-y-2 tw:text-tpl-body">
          <dt>剩餘堂數</dt><dd class="tw:m-0 tw:text-right tw:font-semibold tw:tabular-nums">{{ preview.original_remaining_sessions }} → {{ preview.new_remaining_sessions }}</dd>
          <dt>會取消的 ClassSession</dt><dd class="tw:m-0 tw:text-right tw:font-semibold tw:tabular-nums">{{ preview.affected_future_scheduled_count }}</dd>
          <dt>會取消的排程投影</dt><dd class="tw:m-0 tw:text-right tw:font-semibold tw:tabular-nums">{{ preview.affected_future_schedules_count ?? 0 }}</dd>
        </dl>
        <p v-if="preview.affected_future_scheduled?.length" class="tw:m-0 tw:text-tpl-body tw:text-tpl-secondary tw:text-pretty">
          會取消的未來堂次：{{ preview.affected_future_scheduled.map((row) => `${row.date} ${row.start_time}-${row.end_time}`).join('、') }}
        </p>
        <Alert v-if="Number(preview.forfeited_sessions) > 0" tone="warning">
          調整後將放棄 {{ preview.forfeited_sessions }} 堂未使用額度。
          <span v-if="preview.closes_contract">合約會提前結束，之後無法再排新堂次。</span>
          <span v-else>合約仍可使用，剩餘 {{ preview.new_remaining_sessions }} 堂可繼續排課。</span>
        </Alert>
        <p v-if="preview.financial_mutation === 'charge'" class="tw:m-0 tw:text-tpl-body tw:tabular-nums" data-testid="amendment-new-charge">
          合約金額 NT${{ Number(preview.original_charge || 0).toLocaleString() }} → <strong>NT${{ Number(preview.new_charge || 0).toLocaleString() }}</strong>
        </p>
        <p class="tw:m-0 tw:text-tpl-body tw:text-tpl-secondary tw:text-pretty">帳務摘要：Invoice {{ preview.financial?.invoice_count ?? 0 }} 筆／Payment {{ preview.financial?.payment_count ?? 0 }} 筆／PaymentReport {{ preview.financial?.payment_report_count ?? 0 }} 筆。{{ preview.financial_note }}</p>
      </div>

      <Alert v-if="errorMessage" tone="danger" data-testid="amendment-error">{{ errorMessage }}</Alert>

      <div class="tw:flex tw:flex-col tw:gap-2">
        <Label for="amendment-reason">調整原因（必填）</Label>
        <Textarea id="amendment-reason" v-model="reason" :rows="3" maxlength="255" :disabled="submitting" placeholder="例如：學生不再繼續上課，主任確認提前結束本期合約" />
      </div>
    </div>
  </FormDialog>
</template>

<script setup>
import { computed, ref, watch } from 'vue';
import { FormDialog } from '@/components/app-overlay';
import { Alert } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Textarea } from '@/components/ui/textarea';
import { control } from '@/components/ui/page';
import { getSubjectLabel } from '../../lib/constants';

const props = defineProps({
  show: Boolean,
  course: { type: Object, default: null },
  preview: { type: Object, default: null },
  loadingPreview: Boolean,
  submitting: Boolean,
  errorMessage: { type: String, default: '' },
});
const emit = defineEmits(['close', 'preview', 'submit']);
const newSessionCount = ref(1);
const reason = ref('');
const cleanReason = computed(() => reason.value.trim());
const subjectLabel = computed(() => getSubjectLabel(props.course?.subject_name || props.course?.subject || ''));
const currentCount = computed(() => Number(props.course?.sessions_purchased ?? props.course?.SessionCount ?? 0));
const currentRemaining = computed(() => Number(props.course?.remaining_sessions ?? props.course?.RemainingSessions ?? 0));
const validCount = computed(() => Number.isInteger(newSessionCount.value) && newSessionCount.value >= 1 && newSessionCount.value < currentCount.value);

watch(
  () => [props.show, props.course?.id ?? props.course?.ID, currentCount.value, currentRemaining.value],
  ([isShown]) => {
    if (!isShown) return;
    const used = Math.max(0, currentCount.value - currentRemaining.value);
    const maxAllowed = Math.max(1, currentCount.value - 1);
    // Default to one session above completed usage when possible so directors see a partial reduction first.
    newSessionCount.value = Math.min(maxAllowed, Math.max(used + 1, used || 1));
    reason.value = '';
  },
  { immediate: true },
);

function onSubmit() {
  if (!props.preview || !validCount.value || !cleanReason.value) return;
  emit('submit', { newSessionCount: newSessionCount.value, reason: cleanReason.value });
}
</script>
