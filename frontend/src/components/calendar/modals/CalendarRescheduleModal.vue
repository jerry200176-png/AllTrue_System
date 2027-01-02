<!--
  CalendarRescheduleModal（#740 Modals — 調課）
  Presentational：父層持有 rescheduleForm 與 submitReschedule API 邏輯。
  UI 模板（#4989）：FormDialog（components/ui/dialog），不再使用 .modal-overlay。
-->
<template>
  <FormDialog
    :open="show"
    :title="edit ? '改這堂課' : '調課'"
    :description="edit ? studentName + ' · ' + subjectLabel : rescheduleDesc"
    :submit-label="!form.new_date ? '請選擇新日期' : edit?.label || '確認調課'"
    :loading="submitting"
    :submit-disabled="!!dateError || !form.new_date || submitDisabled || (edit && !edit.ready)"
    @update:open="(open) => { if (!open) $emit('close'); }"
    @submit="$emit('submit')"
  >
    <div class="tw:flex tw:flex-col tw:gap-4">
      <div v-if="edit" class="source-slot">原時段 <strong>{{ originalSlotLabel }}</strong></div>
      <dl v-else class="tw:m-0 tw:grid tw:grid-cols-[max-content_minmax(0,1fr)] tw:items-baseline tw:gap-x-4 tw:gap-y-2">
        <dt class="tw:text-tpl-caption tw:text-tpl-secondary">學生</dt>
        <dd
          class="tw:m-0 tw:overflow-x-auto tw:whitespace-nowrap tw:text-tpl-body tw:font-semibold"
          :title="studentName"
          tabindex="0"
        >{{ studentName }}</dd>
        <dt class="tw:text-tpl-caption tw:text-tpl-secondary">科目</dt>
        <dd class="tw:m-0 tw:break-words tw:text-tpl-body">{{ subjectLabel }}</dd>
        <dt class="tw:text-tpl-caption tw:text-tpl-secondary">原時段</dt>
        <dd class="tw:m-0 tw:break-words tw:text-tpl-body">{{ originalSlotLabel }}</dd>
      </dl>
      <div :class="edit ? 'change-fields' : 'tw:grid tw:grid-cols-1 tw:gap-4 tw:border-t tw:pt-4 tw:sm:grid-cols-2'">
        <div class="tw:flex tw:min-w-0 tw:flex-col tw:gap-2">
          <Label for="cal-reschedule-date">新日期</Label>
          <Input id="cal-reschedule-date" v-model="form.new_date" type="date" :disabled="submitting || edit?.uncertain" class="tw:h-11"
            :aria-invalid="!!dateError" :aria-describedby="dateError ? 'cal-date-error' : undefined" />
        </div>
        <div class="tw:flex tw:min-w-0 tw:flex-col tw:gap-2">
          <Label for="cal-reschedule-start">新開始時間</Label>
          <select
            id="cal-reschedule-start"
            v-model="form.new_start"
            :disabled="submitting || edit?.uncertain"
            class="tw:h-11 tw:w-full tw:rounded-md tw:border tw:border-input tw:bg-background tw:px-3 tw:text-tpl-body"
            @change="$emit('new-start-change')"
          >
            <option v-for="t in slots" :key="t" :value="t">{{ t }}</option>
          </select>
        </div>
        <div class="tw:flex tw:min-w-0 tw:flex-col tw:gap-2 tw:sm:col-span-2">
          <span class="tw:text-sm tw:font-medium">預計新結束時間</span>
          <p class="tw:m-0 tw:flex tw:h-11 tw:items-center tw:rounded-md tw:bg-muted tw:px-3 tw:text-tpl-body tw:font-semibold tw:tabular-nums">{{ edit ? (edit.slot?.end || '—') : newEndTime }}</p>
        </div>
      </div>
      <Alert v-if="dateError" id="cal-date-error" tone="warning">{{ dateError }}</Alert>
      <template v-else>
        <LessonTeacherChoice v-if="edit" :edit="edit" :disabled="submitting || edit?.uncertain" />
        <Alert v-if="edit?.keep && !edit.slot" tone="warning">請選擇當天能上完整堂課的時間。</Alert>
        <Alert v-if="(!edit || (edit.keep && !edit.uncertain && edit.timeChanged && edit.slot)) && preview && preview.status === 'ready'" :tone="preview.blocked ? 'warning' : 'success'" :title="preview.blocked ? '送出前提醒：可能有衝堂' : '送出前檢查'">
          <p class="tw:m-0 tw:text-tpl-caption">{{ preview.message }}</p>
          <ul v-if="preview.blocked && preview.conflicts.length" class="tw:mt-2 tw:mb-0 tw:pl-5 tw:text-tpl-caption">
            <li v-for="item in preview.conflicts" :key="item">{{ item }}</li>
          </ul>
        </Alert>
        <Alert v-if="error && (!edit || (edit.keep && !edit.uncertain))" tone="danger"><span class="tw:text-tpl-caption">{{ error }}</span></Alert>
        <slot />
      </template>
    </div>
  </FormDialog>
</template>

<script setup>
import { computed } from 'vue';
import { pastRescheduleError } from '@/lib/rescheduleDate';
import LessonTeacherChoice from '../LessonTeacherChoice.vue';
import { FormDialog } from '@/components/app-overlay';
import { Alert } from '@/components/ui/alert';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { RESCHEDULE_ACTION_DESC } from '../../../lib/scheduleDisplay';

const props = defineProps({
  edit: { type: Object, default: null },
  show: { type: Boolean, default: false },
  form: { type: Object, required: true },
  studentName: { type: String, default: '—' },
  subjectLabel: { type: String, default: '—' },
  originalSlotLabel: { type: String, default: '—' },
  newEndTime: { type: String, default: '--:--' },
  preview: { type: Object, default: null },
  timeOptions: { type: Array, default: () => [] },
  error: { type: String, default: '' },
  submitting: { type: Boolean, default: false },
  submitDisabled: { type: Boolean, default: false }, // a proposed plan is open: its own button confirms
});
defineEmits(['close', 'submit', 'new-start-change']);
const dateError = computed(() => pastRescheduleError(props.form.original_date, props.form.new_date));
const rescheduleDesc = RESCHEDULE_ACTION_DESC;
const slots = computed(() => props.edit && props.form.original_start && !props.timeOptions.includes(props.form.original_start)
  ? [...props.timeOptions, props.form.original_start].sort() : props.timeOptions);
</script>

<style scoped>
.source-slot { display: flex; justify-content: space-between; gap: 12px; font-variant-numeric: tabular-nums; }
.change-fields { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 14px; }
.change-fields > :first-child { grid-column: 1 / -1; }
.change-fields > :last-child { grid-column: auto; }
.change-fields input, .change-fields select { min-width: 0; max-width: 100%; font-size: var(--ds-font-size-lg); }
</style>
