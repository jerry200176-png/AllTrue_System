<template>
  <div class="tw:grid tw:gap-2" data-testid="legacy-flag-actions">
    <p v-if="hasConfirmedReport" class="tw:m-0 tw:text-tpl-body tw:font-semibold tw:text-pretty tw:text-[var(--ds-warning-text)]" data-testid="legacy-flag-help">{{ LEGACY_CONFIRMED_REPORT_HELP }}</p>
    <template v-else>
      <p class="tw:m-0 tw:text-tpl-body tw:font-semibold tw:text-pretty tw:text-[var(--ds-warning-text)]" data-testid="legacy-flag-help">{{ LEGACY_FLAG_ACTION_HELP }}</p>
      <div v-if="!hideButtons" class="tw:flex tw:flex-wrap tw:gap-2">
        <Button :class="control.row" :disabled="busy" data-testid="legacy-backfill-open" @click="openBackfill">已收過，補登收款</Button>
        <Button variant="outline" :class="control.row" :disabled="busy" data-testid="legacy-clear-open" @click="openClear">其實沒收，改成未繳</Button>
      </div>
    </template>

    <FormDialog
      :open="clearOpen && !hasConfirmedReport"
      title="改成未繳"
      description="只把舊的「已收」標記拿掉，這門課會變成未繳：有帳單就依帳單未收額、沒有帳單就依合約金額列入收款。不會動任何帳單或收款紀錄。"
      submit-label="改成未繳"
      size="sm"
      submit-testid="legacy-clear-submit"
      :loading="busy"
      :dirty="!!reason.trim()"
      data-testid="legacy-clear-dialog"
      @update:open="(isOpen) => { if (!isOpen) clearOpen = false; }"
      @submit="submitClear"
    >
      <div class="tw:flex tw:flex-col tw:gap-4">
        <p v-if="sharedPackage" class="tw:m-0 tw:text-tpl-body tw:text-pretty" data-testid="legacy-shared-note">{{ LEGACY_SHARED_PACKAGE_NOTE }}</p>
        <div class="tw:flex tw:flex-col tw:gap-2">
          <Label :for="`legacy-reason-${courseId}`">原因 <span aria-hidden="true">*</span></Label>
          <Textarea :id="`legacy-reason-${courseId}`" v-model="reason" :rows="2" :disabled="busy" data-testid="legacy-clear-reason" />
        </div>
        <Alert v-if="error" tone="danger" data-testid="legacy-error">{{ error }}</Alert>
      </div>
    </FormDialog>
  </div>
</template>

<script setup>
import { ref, watch } from 'vue';
import { FormDialog } from '@/components/app-overlay';
import { Alert } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';
import { Textarea } from '@/components/ui/textarea';
import { control } from '@/components/ui/page';
import { clearLegacyPaidFlag } from '../../lib/paymentActions.js';
import { LEGACY_FLAG_ACTION_HELP, LEGACY_CONFIRMED_REPORT_HELP, LEGACY_SHARED_PACKAGE_NOTE } from '../../lib/courseMoneyState.js';

// Founder GO 2026-10-21 (docs/DIRECTOR_PAYMENT_ALERT_RULES.md §只有舊「已收」標記): the 需核對 card says what to do next.
const props = defineProps({
  courseId: { type: Number, required: true },
  // Existing same-course API report status; unrelated to receipt display amount/date.
  hasConfirmedReport: { type: Boolean, default: false },
  // A shared package's members are one obligation: clearing the mark clears them all (server rule), so say so.
  sharedPackage: { type: Boolean, default: false },
  // ContractCard offers the two actions in its ••• menu and drives the dialog through the exposed openers.
  hideButtons: { type: Boolean, default: false },
});
const emit = defineEmits(['backfill', 'resolved']);

const busy = ref(false);
const error = ref('');
const clearOpen = ref(false);
const reason = ref('');
watch(() => props.hasConfirmedReport, (confirmed) => { if (confirmed) clearOpen.value = false; });

function openBackfill() {
  if (!props.hasConfirmedReport) emit('backfill');
}

function openClear() {
  if (props.hasConfirmedReport) return;
  reason.value = '';
  error.value = '';
  clearOpen.value = true;
}

// A failure keeps the dialog open with the reason and the server's sentence.
async function submitClear() {
  if (busy.value) return;
  if (props.hasConfirmedReport) return;
  if (reason.value.trim().length < 2) { error.value = '請寫下原因（至少 2 個字）。'; return; }
  busy.value = true;
  error.value = '';
  const res = await clearLegacyPaidFlag(props.courseId, reason.value.trim());
  busy.value = false;
  if (!res.ok) { error.value = res.message; return; }
  clearOpen.value = false;
  emit('resolved');
}
defineExpose({ openBackfill, openClear });
</script>
