<template>
  <FormDialog
    :open="show"
    title="撤銷調整"
    :description="`${course?.student_name || '此學生'}／${subjectLabel}`"
    submit-label="確認撤銷調整"
    submit-testid="revert-submit"
    :loading="submitting"
    :dirty="!!reason.trim()"
    :submit-disabled="loadingPreview || !preview || !reason.trim()"
    data-testid="contract-revert-dialog"
    @update:open="(isOpen) => { if (!isOpen) $emit('close'); }"
    @submit="$emit('submit', reason.trim())"
  >
    <div class="tw:flex tw:flex-col tw:gap-4">
      <div v-if="loadingPreview" class="tw:flex tw:flex-col tw:gap-2" role="status" aria-label="檢查中…" data-testid="revert-loading">
        <Skeleton class="tw:h-6 tw:w-1/2" />
        <Skeleton class="tw:h-14 tw:w-full" />
      </div>
      <div v-if="preview" class="tw:flex tw:flex-col tw:gap-3 tw:rounded-xl tw:border tw:border-border tw:bg-muted tw:p-4" role="status" data-testid="revert-preview">
        <p class="tw:m-0 tw:flex tw:items-center tw:justify-center tw:gap-3 tw:text-tpl-list tw:tabular-nums"><strong>{{ preview.current_session_count }} 堂</strong><span aria-hidden="true">→</span><strong>{{ preview.restored_session_count }} 堂</strong></p>
        <p class="tw:m-0 tw:text-tpl-body tw:text-pretty">剩餘堂數 {{ preview.current_remaining_sessions }} → {{ preview.restored_remaining_sessions }}；將恢復 {{ preview.restorable_sessions_count }} 筆被取消的堂次、{{ preview.restorable_schedules_count }} 筆排程。</p>
        <Alert v-if="preview.unscheduled_remaining_sessions > 0" tone="warning">撤銷後有 {{ preview.unscheduled_remaining_sessions }} 堂尚未排課，系統不會自動排課，請自行安排。</Alert>
        <p v-if="preview.financial_mutation === 'charge'" class="tw:m-0 tw:text-tpl-body tw:text-tpl-secondary tw:text-pretty tw:tabular-nums" data-testid="revert-charge">合約金額 NT${{ Number(preview.current_charge || 0).toLocaleString() }} → <strong>NT${{ Number(preview.restored_charge || 0).toLocaleString() }}</strong>；已開的帳單、收款和收據不會改。</p>
        <p v-else class="tw:m-0 tw:text-tpl-body tw:text-tpl-secondary tw:text-pretty">合約金額不變；已開的帳單、收款和收據也不會改。</p>
      </div>
      <Alert v-if="errorMessage" tone="danger" data-testid="revert-error">{{ errorMessage }}</Alert>

      <div class="tw:flex tw:flex-col tw:gap-2">
        <Label for="revert-reason">撤銷原因（必填）</Label>
        <Textarea id="revert-reason" v-model="reason" :rows="3" maxlength="255" :disabled="submitting" />
      </div>
    </div>
  </FormDialog>
</template>

<script setup>
import { computed, ref, watch } from 'vue';
import { FormDialog } from '@/components/app-overlay';
import { Alert } from '@/components/ui/alert';
import { Label } from '@/components/ui/label';
import { Skeleton } from '@/components/ui/skeleton';
import { Textarea } from '@/components/ui/textarea';
import { getSubjectLabel } from '../../lib/constants';

const props = defineProps({
  show: Boolean,
  course: { type: Object, default: null },
  preview: { type: Object, default: null },
  loadingPreview: Boolean,
  submitting: Boolean,
  errorMessage: { type: String, default: '' },
});
defineEmits(['close', 'submit']);
const reason = ref('');
const subjectLabel = computed(() => getSubjectLabel(props.course?.subject_name || props.course?.subject || ''));
watch(() => props.show, (isShown) => { if (isShown) reason.value = ''; });
</script>
