<!--
  CalendarSubstituteLegacyModal（#740 Modals — 舊版代課 select）
  Presentational：feature flag 關閉時使用；V2 走 SubstituteTeacherPickerModal。
  UI 模板（#4989）：FormDialog（components/ui/dialog），不再使用 .modal-overlay。
-->
<template>
  <FormDialog
    :open="show"
    title="換代課老師"
    description="僅替換此堂授課老師，不影響課程主檔與後續排課。"
    submit-label="確認代課"
    :loading="submitting"
    :submit-disabled="!form.substitute_teacher_id"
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
        <div class="tw:min-w-0">
          <dt class="tw:text-tpl-caption tw:text-tpl-secondary">日期 / 時段</dt>
          <dd class="tw:m-0 tw:break-words tw:text-tpl-body">{{ sessionSlotLabel }}</dd>
        </div>
        <div class="tw:min-w-0">
          <dt class="tw:text-tpl-caption tw:text-tpl-secondary">正班老師</dt>
          <dd class="tw:m-0 tw:break-words tw:text-tpl-body">{{ form.original_teacher_name || '—' }}</dd>
        </div>
      </dl>
      <div class="tw:flex tw:flex-col tw:gap-2">
        <Label for="calendar-substitute-teacher">代課老師 <span class="tw:text-destructive" aria-hidden="true">*</span></Label>
        <select
          id="calendar-substitute-teacher"
          v-model="form.substitute_teacher_id"
          required
          class="tw:h-11 tw:w-full tw:rounded-md tw:border tw:border-input tw:bg-background tw:px-3 tw:text-tpl-body"
        >
          <option value="">請選擇</option>
          <option v-for="t in teachers" :key="t.id" :value="t.id">{{ t.username }}</option>
        </select>
      </div>
      <div class="tw:flex tw:flex-col tw:gap-2">
        <Label for="calendar-substitute-reason">原因（選填）</Label>
        <Input id="calendar-substitute-reason" v-model="form.reason" type="text" placeholder="例：正班老師請假" class="tw:h-11" />
      </div>
    </div>
  </FormDialog>
</template>

<script setup>
import { FormDialog } from '@/components/app-overlay';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';

defineProps({
  show: { type: Boolean, default: false },
  form: { type: Object, required: true },
  studentName: { type: String, default: '—' },
  subjectLabel: { type: String, default: '—' },
  sessionSlotLabel: { type: String, default: '—' },
  teachers: { type: Array, default: () => [] },
  submitting: { type: Boolean, default: false },
});
defineEmits(['close', 'submit']);
</script>
