<template>
  <FormDialog
    ref="dialog"
    :open="show"
    :title="form.is_monthly ? '補登' : '補課／補登（總堂數不變）'"
    :description="`${form.student_name} — ${subjectLabel}`"
    size="sm"
    :submit-label="submitLabel"
    :submit-disabled="submitDisabled"
    :show-close-button="false"
    focus-title-on-open
    data-testid="quick-add-session-dialog"
    @update:open="(open) => { if (!open) emit('close'); }"
    @submit="handleSubmit"
  >
    <fieldset :disabled="saving" class="tw:grid tw:min-w-0 tw:gap-4">
      <Alert v-if="billingNotice" :title="billingNotice.title" tone="success">{{ billingNotice.description }}</Alert>
      <details v-if="form.is_monthly" class="tw:text-sm tw:text-muted-foreground">
        <summary class="tw:cursor-pointer tw:min-h-11 tw:content-center tw:font-semibold">補登會計入月結</summary>
        <p class="tw:m-0">請選合約期間內實際上課的日期。未收款的單課帳單會重算，多課合併帳單請另行核對。已收款的帳單會標成需核對，差額另行處理。評量待填的堂次也會計費。</p>
      </details>
      <p v-else class="tw:m-0 tw:text-sm tw:text-muted-foreground">堂數制課程若堂次已排滿，系統會將最後一筆可調整的未來排課移至您選的日期，購買總堂數不會增加。</p>

      <div class="tw:grid tw:gap-2">
        <Label for="quick-add-date">本堂日期</Label>
        <Input id="quick-add-date" v-model="form.session_date" type="date" class="tw:h-11" @update:model-value="emit('check')" />
      </div>
      <div class="tw:grid tw:gap-2">
        <Label for="quick-add-time">開始時間</Label>
        <select
          id="quick-add-time"
          v-model="form.start_time"
          class="tw:h-11 tw:w-full tw:min-w-0 tw:rounded-md tw:border tw:border-input tw:bg-transparent tw:px-3 tw:text-base tw:outline-none tw:focus-visible:border-ring tw:focus-visible:ring-3 tw:focus-visible:ring-ring/50 tw:md:text-sm"
          @change="emit('check')"
        >
          <option v-for="time in timeOptions" :key="time" :value="time">{{ time }}</option>
        </select>
      </div>
      <div class="tw:grid tw:gap-2">
        <Label for="quick-add-duration">時長（分鐘）</Label>
        <Input id="quick-add-duration" v-model.number="form.duration_minutes" type="number" inputmode="numeric" min="30" max="480" step="1" class="tw:h-11" @update:model-value="emit('check')" />
      </div>
      <div class="tw:grid tw:gap-2">
        <Label for="quick-add-note">備註（選填）</Label>
        <Input id="quick-add-note" v-model.trim="form.note" type="text" class="tw:h-11" placeholder="例如：補課原因或家長備註" />
      </div>
      <label class="tw:flex tw:min-h-11 tw:cursor-pointer tw:items-center tw:gap-2 tw:text-sm">
        <input v-model="form.auto_approve" type="checkbox" class="tw:size-4 tw:shrink-0 tw:accent-primary" />
        <span>{{ form.is_monthly ? '同時核准評量並登記出席' : '若該堂已下課，直接補登並扣堂，評量同時自動核准' }}</span>
      </label>

      <Alert v-if="conflict && conflict.conflict_type !== 'none'" tone="warning" role="alert">
        <p class="tw:m-0 tw:font-semibold">{{ conflict.message }}</p>
        <Button v-if="conflict.error_code === 'USE_ORIGINAL_SESSION'" type="button" variant="outline" class="tw:mt-2 tw:min-h-11" @click="emit('view-history')">
          <History :size="16" aria-hidden="true" /> 查看原堂次
        </Button>
        <template v-else>
          <ul v-if="conflict.suggested_actions?.length" class="tw:my-2 tw:list-disc tw:pl-5">
            <li v-for="action in conflict.suggested_actions" :key="action">{{ action }}</li>
          </ul>
          <!-- #6442: no lesson can give way, so checking again cannot help; the real next step is 續課. -->
          <Button v-if="conflict.error_code === 'SESSIONS_FULL'" type="button" variant="outline" class="tw:mt-2 tw:min-h-11" @click="emit('renew')">{{ RENEW_LESSONS_LABEL }}</Button>
          <Button v-else-if="conflict.conflict_type !== 'invalid_input'" type="button" variant="outline" class="tw:mt-2 tw:min-h-11" @click="emit('check')">重新檢查</Button>
        </template>
      </Alert>

      <Alert v-else-if="conflict && conflict.existing_session_id">
        <p class="tw:m-0 tw:font-semibold">
          {{ form.is_monthly ? '這個時段已有月結課，送出會更新原堂次。' : '這個日期／時段已經有一堂課。送出只會更新這一堂，不會重複新增，也不會增加已購堂數。' }}
        </p>
        <p v-if="!form.is_monthly" class="tw:mt-1 tw:mb-0">如果是要完成點名，請在上課後到「出缺勤」處理。</p>
      </Alert>

      <Alert v-if="conflict?.package_planning?.renewal_warning" tone="warning">
        <p class="tw:m-0 tw:font-semibold">共用方案的未來預排已超過剩餘堂數，請先續課再排新的堂次。</p>
        <p class="tw:mt-1 tw:mb-0">{{ conflict.package_planning.renewal_message }}</p>
      </Alert>

      <Alert v-if="showAutoApproveWarning" tone="warning">
        此時段已經過去，送出後這堂會直接標記為「已上課」，評量也會自動核准，不會再進入審核清單。請確認日期／時間沒有選錯。
      </Alert>
    </fieldset>
  </FormDialog>
</template>

<script setup>
import { computed, ref } from 'vue';
import { History } from 'lucide-vue-next';
import FormDialog from '@/components/app-overlay/FormDialog.vue';
import { Alert } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { getSubjectLabel } from '../../lib/constants';
import { RENEW_LESSONS_LABEL } from '../../lib/courseIntent';
import { askConfirm } from '../../composables/useConfirmDialog';

const dialog = ref(null);
defineExpose({ focusTitle: () => dialog.value?.focusTitle() });

const props = defineProps({
  show: Boolean,
  form: Object,
  timeOptions: Array,
  conflict: { type: Object, default: null },
  billingNotice: { type: Object, default: null },
  checking: { type: Boolean, default: false },
  saving: Boolean,
});
const emit = defineEmits(['close', 'submit', 'check', 'view-history', 'renew']);
const subjectLabel = computed(() => getSubjectLabel(props.form?.subject));
const submitDisabled = computed(() =>
  props.checking || props.saving || props.conflict?.conflict_type !== 'none'
);
const showAutoApproveWarning = computed(() => !!(props.conflict?.is_ended && props.form?.auto_approve));

const submitLabel = computed(() => {
  if (props.saving) return '儲存中…';
  if (props.checking) return '檢查中…';
  return showAutoApproveWarning.value ? '確認補登（已上課＋自動核准）' : '確認送出';
});

async function handleSubmit() {
  if (submitDisabled.value) return;
  const checked = props.conflict;
  if (showAutoApproveWarning.value) {
    const ok = await askConfirm({
      title: '這堂課已經過去，要補登嗎？',
      message: `${props.form.session_date} ${props.form.start_time} 已經過去。補登後會直接標記為已上課，並自動核准評量。`,
      confirmLabel: '補登這一堂',
    });
    if (!ok || submitDisabled.value || checked !== props.conflict) return;
  }
  emit('submit');
}
</script>
