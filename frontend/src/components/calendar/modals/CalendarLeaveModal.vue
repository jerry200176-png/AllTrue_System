<!--
  CalendarLeaveModal（#740 Modals — 請假登記）
  Presentational：父層持有 leaveForm 與 submitLeave API 邏輯。
  UI 模板（#4989）：FormDialog（components/ui/dialog），不再使用 .modal-overlay。
-->
<template>
  <FormDialog
    :open="show"
    title="請假登記"
    description="請假不扣堂數、不需填寫評量表"
    submit-label="確認請假"
    :loading="submitting"
    :submit-disabled="!canSubmit"
    @update:open="(open) => { if (!open) $emit('close'); }"
    @submit="$emit('submit')"
  >
    <div class="tw:flex tw:flex-col tw:gap-4">
      <dl class="tw:m-0 tw:grid tw:grid-cols-2 tw:gap-x-4 tw:gap-y-3">
        <div class="tw:min-w-0">
          <dt class="tw:text-tpl-caption tw:text-tpl-secondary">學生</dt>
          <dd class="tw:m-0 tw:break-words tw:text-tpl-body tw:font-semibold">{{ studentName }}</dd>
        </div>
        <div class="tw:min-w-0">
          <dt class="tw:text-tpl-caption tw:text-tpl-secondary">科目</dt>
          <dd class="tw:m-0 tw:break-words tw:text-tpl-body">{{ subjectLabel }}</dd>
        </div>
        <div class="tw:col-span-2 tw:min-w-0">
          <dt class="tw:text-tpl-caption tw:text-tpl-secondary">原時段</dt>
          <dd class="tw:m-0 tw:break-words tw:text-tpl-body">{{ originalSlotLabel }}</dd>
        </div>
      </dl>
      <div class="tw:flex tw:flex-col tw:gap-2">
        <Label for="calendar-leave-date">請假日期</Label>
        <Input id="calendar-leave-date" v-model="form.schedule_date" type="date" :disabled="submitting" class="tw:h-11" />
      </div>
      <div class="tw:rounded-lg tw:border tw:border-border tw:bg-muted tw:p-4" role="note" aria-label="請假影響預覽">
        <strong class="tw:block tw:text-tpl-body">{{ impactPreview?.title || '請假送出前影響預覽' }}</strong>
        <p v-if="previewLoading" class="tw:mt-1 tw:mb-0 tw:text-tpl-caption tw:text-tpl-secondary">正在取得請假影響預覽，完成前不可送出。</p>
        <p v-else-if="previewError" class="tw:mt-1 tw:mb-0 tw:text-tpl-caption tw:text-tpl-secondary">無法確認這次請假的影響，請重試後再送出。</p>
        <p v-else-if="previewReady" class="tw:mt-1 tw:mb-0 tw:text-tpl-caption tw:text-tpl-secondary">{{ impactPreview?.summary }}</p>
        <p v-else class="tw:mt-1 tw:mb-0 tw:text-tpl-caption tw:text-tpl-secondary">正在等待請假影響預覽。</p>
        <ul v-if="previewReady" class="tw:my-3 tw:pl-5 tw:text-tpl-caption tw:leading-relaxed">
          <li v-for="item in impactItems" :key="item">{{ item }}</li>
        </ul>
        <p v-if="previewError" class="tw:mt-3 tw:mb-0 tw:text-tpl-caption tw:text-destructive" role="alert">{{ previewError }}</p>
        <SuccessorLeaveBlockers :blockers="impactPreview?.blockers || []" :date="impactPreview?.date || form.schedule_date" @navigate="$emit('navigate', $event)" />
        <Button v-if="previewError" type="button" variant="outline" class="tw:mt-3 tw:min-h-11" @click="$emit('retry-preview')">重新取得預覽</Button>
        <label v-if="previewReady" class="tw:mt-3 tw:flex tw:min-h-11 tw:cursor-pointer tw:items-center tw:gap-3 tw:text-tpl-body">
          <input v-model="impactAccepted" type="checkbox" class="tw:size-5 tw:shrink-0 tw:accent-primary" />
          <span>我已確認上述影響，確定要送出這次請假</span>
        </label>
      </div>
      <p v-if="error" class="tw:m-0 tw:text-tpl-caption tw:text-destructive" role="alert">請假登記失敗：{{ error }}</p>
    </div>
  </FormDialog>
</template>

<script setup>
import { computed, ref, watch } from 'vue';
import { FormDialog } from '@/components/app-overlay';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import SuccessorLeaveBlockers from '../../course-management/SuccessorLeaveBlockers.vue';

const props = defineProps({
  show: { type: Boolean, default: false },
  form: { type: Object, required: true },
  studentName: { type: String, default: '—' },
  subjectLabel: { type: String, default: '—' },
  originalSlotLabel: { type: String, default: '—' },
  impactPreview: { type: Object, default: null },
  previewReady: { type: Boolean, default: false },
  previewLoading: { type: Boolean, default: false },
  previewError: { type: String, default: '' },
  error: { type: String, default: '' },
  submitting: { type: Boolean, default: false },
});
defineEmits(['close', 'submit', 'retry-preview', 'navigate']);
const impactAccepted = ref(false);
const impactItems = computed(() => {
  const items = props.impactPreview?.items;
  return Array.isArray(items) ? items : [];
});
const canSubmit = computed(() => Boolean(props.form?.schedule_date) && props.previewReady && props.impactPreview && impactAccepted.value);
watch(() => [props.show, JSON.stringify(props.form), props.previewReady], () => { impactAccepted.value = false; });
</script>
