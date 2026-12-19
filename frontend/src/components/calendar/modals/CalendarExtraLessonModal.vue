<!--
  CalendarExtraLessonModal（#740 Modals — 加課）
  Presentational：父層持有 extraForm 與 submitExtraLesson API 邏輯。
  UI 模板（#4989）：FormDialog（components/ui/dialog），不再使用 .modal-overlay；補登已結束時段改用站內確認，不再 window.confirm。
-->
<template>
  <FormDialog
    :open="show"
    title="加課"
    :description="isMonthly ? '月結制加課需額外繳費，老師需上傳評量表' : '堂數制加課會提早用完堂數（不額外收費），老師需上傳評量表'"
    submit-label="確認加課"
    :loading="submitting"
    :submit-disabled="!canSubmit"
    @update:open="(open) => { if (!open) $emit('close'); }"
    @submit="handleSubmit"
  >
    <div class="tw:flex tw:flex-col tw:gap-4">
      <dl class="tw:m-0 tw:grid tw:grid-cols-2 tw:gap-x-4 tw:gap-y-3">
        <div class="tw:col-span-2 tw:min-w-0">
          <dt class="tw:text-tpl-caption tw:text-tpl-secondary">學生</dt>
          <dd class="tw:m-0 tw:break-words tw:text-tpl-body tw:font-semibold">{{ studentLabel }}</dd>
        </div>
        <div class="tw:min-w-0">
          <dt class="tw:text-tpl-caption tw:text-tpl-secondary">科目</dt>
          <dd class="tw:m-0 tw:break-words tw:text-tpl-body">{{ subjectText }}</dd>
        </div>
        <div class="tw:min-w-0">
          <dt class="tw:text-tpl-caption tw:text-tpl-secondary">老師</dt>
          <dd class="tw:m-0 tw:break-words tw:text-tpl-body">{{ teacherLabel }}</dd>
        </div>
        <div class="tw:min-w-0">
          <dt class="tw:text-tpl-caption tw:text-tpl-secondary">類型</dt>
          <dd class="tw:m-0 tw:break-words tw:text-tpl-body">{{ classTypeLabel(form.class_type) }}</dd>
        </div>
      </dl>
      <div class="tw:grid tw:grid-cols-1 tw:gap-4 tw:sm:grid-cols-2">
        <div class="tw:flex tw:min-w-0 tw:flex-col tw:gap-2">
          <Label for="calendar-extra-date">日期</Label>
          <Input id="calendar-extra-date" v-model="form.schedule_date" type="date" :disabled="submitting" class="tw:h-11" @change="$emit('check')" />
        </div>
        <div class="tw:flex tw:min-w-0 tw:flex-col tw:gap-2">
          <Label for="calendar-extra-duration">時長</Label>
          <select
            id="calendar-extra-duration"
            v-model.number="form.duration_hours"
            :disabled="submitting"
            class="tw:h-11 tw:w-full tw:rounded-md tw:border tw:border-input tw:bg-background tw:px-3 tw:text-tpl-body"
            @change="$emit('duration-change')"
          >
            <option v-for="h in durationOptions" :key="h" :value="h">{{ h }} 小時</option>
          </select>
        </div>
        <div class="tw:flex tw:min-w-0 tw:flex-col tw:gap-2">
          <Label for="calendar-extra-start">開始時間</Label>
          <Input id="calendar-extra-start" v-model="form.start_time" type="time" step="1800" :disabled="submitting" class="tw:h-11" aria-describedby="calendar-extra-start-hint" @change="$emit('start-time-change')" />
          <p id="calendar-extra-start-hint" class="tw:m-0 tw:text-tpl-caption tw:text-tpl-secondary">僅可選整點或半點</p>
        </div>
        <div class="tw:flex tw:min-w-0 tw:flex-col tw:gap-2">
          <span class="tw:text-sm tw:font-medium">預計結束時間</span>
          <p class="tw:m-0 tw:flex tw:h-11 tw:items-center tw:rounded-md tw:bg-muted tw:px-3 tw:text-tpl-body tw:font-semibold tw:tabular-nums">{{ newEndTime }}</p>
        </div>
      </div>
      <p v-if="checking" class="tw:m-0 tw:text-tpl-caption tw:text-tpl-secondary" role="status">正在檢查加課時段…</p>
      <Alert v-else-if="checkError" tone="danger">
        <span class="tw:text-tpl-caption">{{ checkError }}</span>
        <Button type="button" variant="outline" class="tw:mt-2 tw:min-h-11" @click="$emit('check')">重新檢查</Button>
      </Alert>
      <Alert v-else-if="check && !check.can_add" tone="danger">
        <span class="tw:text-tpl-caption">{{ check.message || '此時段無法加課。' }}</span>
        <!-- #6442: a full course cannot be cleared by checking again; offer 續課 to those who can renew, else nothing. -->
        <template v-if="check.error_code === 'SESSIONS_FULL'">
          <Button v-if="canRenew" type="button" variant="outline" class="tw:mt-2 tw:min-h-11" @click="$emit('renew')">{{ RENEW_LESSONS_LABEL }}</Button>
        </template>
        <Button v-else type="button" variant="outline" class="tw:mt-2 tw:min-h-11" @click="$emit('check')">重新檢查</Button>
      </Alert>
      <Alert v-else-if="check?.is_ended" tone="warning">
        <label class="tw:flex tw:min-h-11 tw:cursor-pointer tw:items-center tw:gap-3 tw:text-tpl-body">
          <input v-model="form.auto_approve" type="checkbox" :disabled="submitting" class="tw:size-5 tw:shrink-0 tw:accent-primary" />
          <span>此時段已結束；我確認要直接補登、扣堂並自動核准評量</span>
        </label>
      </Alert>
    </div>
  </FormDialog>
  <ConfirmDialog
    v-model:open="askBackfill"
    title="補登已經過去的課？"
    :description="`${form.schedule_date} ${form.start_time} 已經過去，送出後會直接標記為已上課並自動核准評量。`"
    confirm-label="補登加課"
    @confirm="$emit('submit')"
  />
</template>

<script setup>
import { computed, ref } from 'vue';
import { ConfirmDialog, FormDialog } from '@/components/app-overlay';
import { Alert } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { classTypeLabel } from '../../../lib/calendarFormat';
import { RENEW_LESSONS_LABEL } from '../../../lib/courseIntent';

const props = defineProps({
  show: { type: Boolean, default: false },
  form: { type: Object, required: true },
  studentOptions: { type: Array, default: () => [] },
  subjectOptions: { type: Array, default: () => [] },
  teachers: { type: Array, default: () => [] },
  newEndTime: { type: String, default: '--:--' },
  isMonthly: { type: Boolean, default: false },
  check: { type: Object, default: null },
  ready: { type: Boolean, default: false },
  submitting: { type: Boolean, default: false },
  checking: { type: Boolean, default: false },
  checkError: { type: String, default: '' },
  canRenew: { type: Boolean, default: false },
});
const emit = defineEmits(['close', 'submit', 'duration-change', 'start-time-change', 'check', 'renew']);
const durationOptions = [1, 1.5, 2, 2.5, 3];
const askBackfill = ref(false);
// The student, subject, teacher and type come from the lesson that was clicked; they are shown, not edited.
const studentLabel = computed(() => props.studentOptions.find((o) => String(o.value) === String(props.form.student_id))?.label || '—');
const subjectText = computed(() => props.subjectOptions.find((o) => o.value === props.form.subject)?.label || props.form.subject || '—');
const teacherLabel = computed(() => props.teachers.find((t) => String(t.id) === String(props.form.teacher_id))?.username || '—');
const canSubmit = computed(() => !props.submitting && props.ready && !props.checking && !props.checkError && props.check?.can_add === true);
function handleSubmit() {
  if (!canSubmit.value) return;
  if (props.check?.is_ended && props.form?.auto_approve) {
    askBackfill.value = true;
    return;
  }
  emit('submit');
}
</script>
