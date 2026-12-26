<template>
  <Button type="button" variant="secondary" class="tw:min-h-11 tw:rounded-full" :disabled="busy || uncertain" @click.stop="run">
    {{ busy ? '計算中…' : '各科輪流排' }}
  </Button>
  <span v-if="error" class="tw:w-full tw:text-tpl-body tw:text-destructive" role="alert">{{ error }}</span>
</template>

<script setup>
import { Button } from '@/components/ui/button';
import { ref, watch } from 'vue';
import { rebalancePackage } from '../../lib/coursePackagesApi';
import { captureRequestScope } from '../../lib/requestScope';
import { useScopedConfirm } from '../../composables/useConfirmDialog';

const props = defineProps({ packageId: { type: Number, required: true }, branchId: [String, Number] });
const emit = defineEmits(['done']);
const busy = ref(false);
const uncertain = ref(false);
const error = ref('');
const scope = () => [props.packageId, props.branchId];
const begin = useScopedConfirm(scope);
let attempt = 0;
watch(scope, () => {
  attempt += 1;
  busy.value = false;
  uncertain.value = false;
  error.value = '';
}, { flush: 'sync' });

function message(preview) {
  const lines = preview.subjects.map(s => s.subject + '：' + s.before + ' → ' + s.after + ' 堂');
  return [
    '方案剩 ' + preview.remaining_sessions + ' 堂，本次預排 ' + preview.planned_after + ' 堂。',
    ...lines,
    preview.shortfall_reason,
    '今天的課、已點名和調過的課會保留。',
  ].filter(Boolean).join('\n');
}

async function run() {
  if (busy.value || uncertain.value) return;
  const seq = ++attempt;
  const id = props.packageId;
  const { ask, owns } = begin();
  const sameAccount = captureRequestScope();
  const current = () => owns() && sameAccount() && seq === attempt;
  busy.value = true;
  error.value = '';
  let confirming = false;
  try {
    const preview = await rebalancePackage(id, true);
    if (!current()) return;
    if (preview?.dry_run !== true || !/^[0-9a-f]{64}$/.test(preview.preview_version)
        || !Number.isInteger(preview.remaining_sessions) || !Number.isInteger(preview.planned_after)
        || !Array.isArray(preview.subjects) || !preview.subjects.length) {
      error.value = '預覽資料不完整，請重新整理後再試。';
      return;
    }
    const ok = await ask({ title: '改成各科輪流排？', message: message(preview), confirmLabel: '改成輪流排' });
    if (!ok || !current()) return;
    confirming = true;
    const result = await rebalancePackage(id, false, preview.preview_version);
    if (!current()) return;
    if (result?.dry_run !== false || result.preview_version !== preview.preview_version) throw new Error('unconfirmed');
    emit('done');
  } catch (e) {
    if (!current()) return;
    if (confirming && !e?.rejected) {
      uncertain.value = true;
      error.value = '尚未收到排課結果，請重新整理並確認課表，避免重複排課。';
    } else {
      error.value = e?.message || '預覽未完成，請重新整理後再試。';
    }
  } finally {
    if (seq === attempt) busy.value = false;
  }
}
</script>
