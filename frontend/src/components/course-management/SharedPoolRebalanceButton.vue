<template>
  <button type="button" class="small primary" style="margin-left:6px" :disabled="busy" @click.stop="run">
    {{ busy ? '計算中…' : '各科輪流排' }}
  </button>
  <span v-if="error" class="hint" role="alert">{{ error }}</span>
</template>

<script setup>
// Founder 2026-12-11: a shared plan whose first subjects took every lesson gets re-planned so the subjects take turns by date.
import { ref } from 'vue';
import { rebalancePackage } from '../../lib/coursePackagesApi';
import { useScopedConfirm } from '../../composables/useConfirmDialog';

const props = defineProps({ packageId: { type: Number, required: true } });
const emit = defineEmits(['done']);
const beginPreview = useScopedConfirm(() => props.packageId);
const busy = ref(false);
const error = ref('');

async function run() {
  if (busy.value) return;
  const packageId = props.packageId;
  const review = beginPreview();
  busy.value = true;
  error.value = '';
  try {
    const preview = await rebalancePackage(packageId, true);
    if (!review.owns()) return;
    const lines = (preview.subjects || []).map((s) => `${s.subject}：${s.before} → ${s.after} 堂`).join('\n');
    const ok = await review.ask({
      title: '改成各科輪流排？',
      message: `還沒上的課會依日期讓各科輪流，排到方案剩下的 ${preview.remaining_sessions} 堂為止。\n${lines}\n今天的課、已點名和調過的課不會動。`,
      confirmLabel: '改成輪流排',
    });
    if (!ok || !review.owns()) return;
    await rebalancePackage(packageId, false);
    if (review.owns()) emit('done');
  } catch (e) {
    if (review.owns()) error.value = e?.message || '沒有改成功，請再試一次。';
  } finally {
    busy.value = false;
  }
}
</script>
