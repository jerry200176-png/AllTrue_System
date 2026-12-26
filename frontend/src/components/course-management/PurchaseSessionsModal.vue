<template>
  <!-- placement="right": the same form in the side sheet (uiux #4659 step 7); fields, hints and emits are unchanged. -->
  <AtDialog v-if="placement === 'right'" :open="show" size="md" placement="right" panel-class="purchase-sessions-panel" :title="dialogTitle" title-id="purchase-sheet-title" @close="!submitting && $emit('close')">
    <p class="modal-desc">{{ form.student_name }} - {{ subjectLabel }}</p>
    <p v-if="!isPackageMode" class="modal-note premium-note">{{ packageNote }}</p>
    <div class="form-group">
      <label for="purchase-sheet-sessions">{{ sessionsLabel }}</label>
      <input :disabled="submitting" class="tw:text-tpl-body" id="purchase-sheet-sessions" v-model.number="form.sessions" type="number" min="1" step="1" data-testid="purchase-sheet-sessions" />
      <PackageRenewalHistory v-if="isPackageMode" :state="history" :value="form.sessions" :correcting="isSetMode" :disabled="submitting" @reload="$emit('reload')" />
    </div>
    <div v-if="!isPackageMode" class="form-group">
      <label for="purchase-sheet-start">新批次開始日期</label>
      <input :disabled="submitting" class="tw:text-tpl-body" id="purchase-sheet-start" v-model="form.start_date" type="date" />
    </div>
    <RenewalTimeFields v-if="!isPackageMode && !isTrialMode" :form="form" :disabled="submitting" />
    <div v-if="!isPackageMode && form.price_per_session != null" class="form-group">
      <label for="purchase-sheet-session-price">新批次單堂費用</label>
      <input :disabled="submitting" class="tw:text-tpl-body" id="purchase-sheet-session-price" v-model.number="form.price_per_session" type="number" min="0" step="any" />
    </div>
    <Alert v-if="errorMessage" ref="errorNotice" tone="danger" tabindex="-1" class="tw:whitespace-pre-line tw:[overflow-wrap:anywhere]">
      <span class="tw:text-tpl-body">{{ errorMessage }}</span>
    </Alert>
    <template #actions>
      <button class="ghost" :disabled="submitting" @click="$emit('close')">取消</button>
      <AtSubmitButton shape="rect" :disabled="isPackageMode && !history.data?.editable" :pending="submitting" pending-text="處理中…" @click="$emit('submit')">{{ submitLabel }}</AtSubmitButton>
    </template>
  </AtDialog>
  <div v-else-if="show" class="modal-overlay" @click.self="!submitting && $emit('close')">
    <div class="modal course-modal premium-renewal-modal purchase-sessions-panel" style="max-width: 420px;">
      <div class="premium-modal-header">
        <span class="premium-modal-icon">＋</span>
        <div>
          <p class="premium-kicker">Renewal Batch</p>
          <h3 class="modal-title">{{ isTrialMode ? '試聽轉正式課程' : (isPackageMode ? '調整共用方案堂數' : '續課') }}</h3>
          <p class="modal-desc">{{ form.student_name }} - {{ subjectLabel }}</p>
        </div>
      </div>

      <div v-if="isPackageMode" class="package-op-toggle" role="tablist">
        <button
          type="button"
          role="tab"
          :class="['package-op-btn', { active: form.package_op !== 'set' }]"
          :disabled="submitting"
          @click="selectOp('add')"
        >續課（加堂數）</button>
        <button
          type="button"
          role="tab"
          :class="['package-op-btn', { active: form.package_op === 'set' }]"
          :disabled="submitting"
          @click="selectOp('set')"
        >設定總堂數</button>
      </div>

      <p v-if="!isPackageMode" class="modal-note premium-note">
        {{ packageNote }}
      </p>
      <div class="form-group">
        <label for="purchase-modal-sessions">{{ sessionsLabel }}</label>
        <input :disabled="submitting" class="tw:text-tpl-body" id="purchase-modal-sessions" v-model.number="form.sessions" type="number" min="1" step="1" />
        <PackageRenewalHistory v-if="isPackageMode" :state="history" :value="form.sessions" :correcting="isSetMode" :disabled="submitting" @reload="$emit('reload')" />
      </div>
      <div v-if="!isPackageMode" class="form-group">
        <label for="purchase-modal-start">新批次開始日期</label>
        <input :disabled="submitting" class="tw:text-tpl-body" id="purchase-modal-start" v-model="form.start_date" type="date" />
      </div>
      <RenewalTimeFields v-if="!isPackageMode && !isTrialMode" :form="form" :disabled="submitting" />
      <div v-if="!isPackageMode && form.price_per_session != null" class="form-group">
        <label for="purchase-modal-session-price">新批次單堂費用</label>
        <input :disabled="submitting" class="tw:text-tpl-body" id="purchase-modal-session-price" v-model.number="form.price_per_session" type="number" min="0" step="any" />
      </div>
      <Alert v-if="errorMessage" ref="errorNotice" tone="danger" tabindex="-1" class="tw:whitespace-pre-line tw:[overflow-wrap:anywhere]">
        <span class="tw:text-tpl-body">{{ errorMessage }}</span>
      </Alert>
      <div class="actions">
        <button class="ghost" :disabled="submitting" @click="$emit('close')">取消</button>
        <AtSubmitButton shape="rect" :disabled="isPackageMode && !history.data?.editable" :pending="submitting" pending-text="處理中…" @click="$emit('submit')">
          {{ submitLabel }}
        </AtSubmitButton>
      </div>
    </div>
  </div>
</template>

<script setup>
import PackageRenewalHistory from './PackageRenewalHistory.vue';
import RenewalTimeFields from './RenewalTimeFields.vue';
import AtDialog from '../design-system/AtDialog.vue';
import AtSubmitButton from '../design-system/AtSubmitButton.vue';
import { computed, ref, watch } from 'vue';
import { Alert } from '../ui/alert';
import { getSubjectLabel } from '../../lib/constants';

const props = defineProps({
  show: Boolean,
  errorMessage: { type: String, default: '' },
  placement: { type: String, default: 'center' },
  form: Object,
  submitting: { type: Boolean, default: false },
  isPackageMode: { type: Boolean, default: false },
  isTrialMode: { type: Boolean, default: false },
  history: { type: Object, default: () => ({}) },
});
defineEmits(['close', 'submit', 'reload']);
const errorNotice = ref(null);
watch(() => props.errorMessage, message => {
  if (message) errorNotice.value?.$el?.focus();
}, { flush: 'post' });
const subjectLabel = computed(() => getSubjectLabel(props.form?.subject));
const isSetMode = computed(() => props.isPackageMode && props.form?.package_op === 'set');
const sessionsLabel = computed(() => (props.isTrialMode ? '正式課程堂數' : (isSetMode.value ? '設定後的總堂數' : '續課堂數')));
const dialogTitle = computed(() => (props.isTrialMode ? '試聽轉正式課程' : (props.isPackageMode ? '調整共用方案堂數' : '續課')));
const submitLabel = computed(() => (props.isTrialMode ? '確認轉為正式' : (isSetMode.value ? '確認設定' : '確認續課')));
function selectOp(op) {
  if (!props.form || props.form.package_op === op) return;
  props.form.package_op = op;
  // Pre-fill the shared input with a sensible value for the chosen operation:
  // 'set' starts from the current total (an absolute), 'add' from a small delta.
  props.form.sessions = op === 'set' ? (props.history.data?.total_sessions ?? '') : 8;
}
const packageNote = computed(() => {
  if (props.isTrialMode) {
    return '試聽堂次與評量會保留在歷史紀錄；未來試聽排課會取消，正式課程從你選的日期重新排 8 堂。不會搬移或重複計算試聽堂次。';
  }
  // in-app #485: say plainly that unfinished lessons stay (pinned by PurchaseBatchClosesSourceTest).
  return '加買堂數：原本還沒上完的課照常上，不會被結案。新買的堂數會建立一筆新的未繳課程批次，接在最後一堂之後排課。原課程要等已繳費、堂數全部用完，才會自動結清。';
});
</script>

<style>
.purchase-sessions-panel :is(legend, button, .form-group input, fieldset input, select) {
  font-size: var(--tpl-text-body);
}
.purchase-sessions-panel :is(.form-group label, fieldset label, .modal-note, .modal-desc, .field-hint) {
  font-size: var(--tpl-text-caption);
}
.purchase-sessions-panel :is(.at-dialog__title, .modal-title) {
  font-size: var(--tpl-text-unit);
}
.purchase-sessions-panel :is(button, input, select) {
  min-width: 44px;
  min-height: 44px;
}
</style>

<style scoped>
.course-modal { width: 100%; max-width: 560px; max-height: 90vh; overflow-y: auto; }
.premium-renewal-modal {
  position: relative;
  overflow-y: auto;
  max-height: 90dvh;
  border: 1px solid rgba(245, 124, 0, 0.2);
  box-shadow: 0 24px 70px rgba(15, 23, 42, 0.22), inset 0 1px 0 rgba(255,255,255,0.7);
  background:
    radial-gradient(circle at top right, rgba(245,124,0,0.14), transparent 34%),
    linear-gradient(180deg, rgba(255,255,255,0.98), rgba(248,250,252,0.96));
}
.premium-renewal-modal::before {
  content: '';
  position: absolute;
  inset: 0 0 auto;
  height: 4px;
  background: var(--ds-brand-gradient, linear-gradient(90deg, var(--ds-primary-soft), var(--ds-primary)));
}
.premium-modal-header { display: flex; gap: 14px; align-items: flex-start; margin-bottom: 16px; }
.premium-modal-icon {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  width: 42px;
  height: 42px;
  border-radius: 16px;
  color: var(--ds-primary-text);
  background: var(--ds-primary-wash, var(--ds-primary-wash));
  border: 1px solid rgba(245, 124, 0, 0.3);
  box-shadow: 0 10px 26px rgba(245,124,0,0.18);
  font-weight: 900;
}
.premium-kicker { margin: 0 0 2px; color: var(--ds-brand-orange, var(--ds-primary)); font-size: 11px; font-weight: 800; letter-spacing: 0.12em; text-transform: uppercase; }
.package-op-toggle { display: flex; gap: 6px; margin: 0 0 14px; padding: 4px; background: var(--ds-canvas-soft, var(--ds-canvas-soft)); border: 1px solid var(--ds-hairline, var(--ds-hairline)); border-radius: 12px; }
.package-op-btn { flex: 1; padding: 8px 10px; border: 0; border-radius: 9px; background: transparent; color: var(--text-light, var(--ds-ink-mute)); font-size: 13px; font-weight: 700; cursor: pointer; transition: var(--transition, all 0.2s ease); }
.package-op-btn:hover:not(.active):not(:disabled) { color: var(--text, var(--ds-ink)); }
.package-op-btn.active { background: var(--card-bg, var(--ds-canvas)); color: var(--ds-primary-text); box-shadow: var(--ds-shadow-1, 0 1px 3px rgba(0,55,112,0.08)); }
.package-op-btn:disabled { cursor: not-allowed; opacity: 0.6; }
.field-hint { display: block; margin-top: 6px; color: var(--text-light, var(--ds-ink-mute)); }
.modal-title { font-weight: 800; color: var(--text); margin: 0 0 4px; }
.modal-desc { color: var(--text-light); margin: 0; line-height: 1.6; }
.modal-note { background: var(--ds-primary-wash); border: 1px solid var(--ds-warning); border-radius: 8px; color: var(--ds-warning); line-height: 1.6; margin: -8px 0 16px; padding: 10px 12px; }
.premium-note { margin-top: 8px; border-radius: 14px; border-color: var(--ds-warning-wash); background: linear-gradient(135deg, var(--ds-warning-wash), var(--ds-warning-wash)); }
</style>
