<script setup>
import { ref } from 'vue';
import '@/styles.css';
import '@/ui.css';
import FormDialog from '@/components/app-overlay/FormDialog.vue';
import DetailSheet from '@/components/app-overlay/DetailSheet.vue';
import ToastStack from '@/components/app-overlay/ToastStack.vue';
import LearningRecordExportModal from '@/components/learning-records/LearningRecordExportModal.vue';
import ConfirmDialogHost from '@/components/course-management/ConfirmDialogHost.vue';
import { askConfirm } from '@/composables/useConfirmDialog';
import { useToast } from '@/composables/useToast';
import { successorImpactItems } from '@/lib/leaveSuccessorShift';

const open = ref(false), sheet = ref(false), legacy = ref(false), exportOpen = ref(false), result = ref(''), submitted = ref(0);
const exportTrigger = ref(null);
const params = new URLSearchParams(location.search);
const dirty = params.has('dirty'), loading = params.has('loading'), size = params.get('size') || 'md';
const toast = useToast();
function submitForm() {
  submitted.value++;
  if (params.has('notify')) toast.error('請核對目前欄位後再試一次。', { title: '合成操作通知', duration: 0 });
}
const renewalMessage = () => successorImpactItems({
  moves: Array.from({ length: 24 }, (_, n) => ({
    role: 'successor',
    from: { date: `2026-10-${String(n + 1).padStart(2, '0')}`, start: '10:00', end: '12:00' },
    to: { date: `2026-11-${String(n + 1).padStart(2, '0')}`, start: '10:00', end: '12:00' },
  })),
  old_end_date: '2026-10-24', successor_end_date: '2026-11-24', blockers: [],
}).join('\n');
const confirm = async () => { result.value = String(await askConfirm({ title: '測試確認？', message: params.has('long-confirm') ? renewalMessage() : '僅使用合成資料。', confirmLabel: '繼續' })); };
</script>
<template>
    <main><h1>合成測試</h1>
      <button @click="open = true">開啟表單</button>
      <button @click="sheet = true">開啟詳情</button>
      <button @click="legacy = true">開啟舊視窗</button>
      <button ref="exportTrigger" @click="exportOpen = true">開啟評量匯出</button>
      <output data-testid="result">{{ result }}</output><output data-testid="submitted">{{ submitted }}</output>
      <FormDialog v-model:open="open" title="合成表單" description="測試長表單捲動。" :dirty="dirty" :loading="loading" :size="size" @submit="submitForm">
        <label v-for="n in 30" :key="n" :for="'field-' + n" style="display:block; margin-bottom:16px">
          測試欄位 {{ n }}<input :id="'field-' + n" style="display:block; width:100%; box-sizing:border-box" />
        </label>
      </FormDialog>
      <DetailSheet v-model:open="sheet" title="合成詳情"><button @click="confirm">詳情內確認</button></DetailSheet>
      <div v-if="legacy" class="modal-overlay"><div class="modal">
        <button @click="confirm">舊視窗內確認</button>
      </div></div>
      <LearningRecordExportModal v-if="exportOpen" :branch-id="1" :return-focus="exportTrigger" @close="exportOpen = false" />
      <ToastStack />
      <ConfirmDialogHost />
    </main>
</template>
