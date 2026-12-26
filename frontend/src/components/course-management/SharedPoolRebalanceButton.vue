<template>
  <button type="button" class="small primary" style="margin-left:6px" :disabled="busy" @click.stop="run">
    {{ busy ? '計算中…' : '預覽各科排課' }}
  </button>
  <span v-if="error" class="hint" role="alert">{{ error }}</span>
</template>

<script setup>
import { ref, watch } from 'vue';
import { rebalancePackage } from '../../lib/coursePackagesApi';
import { useScopedConfirm } from '../../composables/useConfirmDialog';
import { captureRequestScope } from '../../lib/requestScope';

const props = defineProps({ packageId: { type: Number, required: true } });
const emit = defineEmits(['done']);
const busy = ref(false);
const error = ref('');
const beginReview = useScopedConfirm(() => props.packageId);
watch(() => props.packageId, () => { error.value = ''; });

const count = n => Number.isSafeInteger(n) && n >= 0;
function usablePreview(p) {
  return p?.dry_run === true && count(p.remaining_sessions) && count(p.planned_after)
    && Array.isArray(p.subjects) && p.subjects.length > 0
    && p.subjects.every(s => typeof s?.subject === 'string' && s.subject.trim() && count(s.before) && count(s.after));
}

async function run() {
  const id = props.packageId;
  if (busy.value || !Number.isSafeInteger(id) || id < 1) return;
  const scope = beginReview();
  const sameAccount = captureRequestScope();
  const current = () => scope.owns() && sameAccount();
  busy.value = true;
  error.value = '';
  try {
    const preview = await rebalancePackage(id, true);
    if (!current()) return;
    if (!usablePreview(preview)) {
      error.value = '預覽資料不完整，請重新載入上課日期。';
      return;
    }
    const lines = preview.subjects.map(s => `${s.subject}　${s.before} → ${s.after} 堂`).join('\n');
    const reason = typeof preview.shortfall_reason === 'string' ? preview.shortfall_reason.trim() : '';
    const warning = preview.planned_after < preview.remaining_sessions ? `尚有堂數未排入。${reason || '請先核對各科時段。'}\n`
      : preview.planned_after > preview.remaining_sessions ? `預排超出方案剩餘堂數，請先核對已保留的課。\n` : '';
    const ok = await scope.ask({
      title: '預覽各科排課',
      message: `方案剩餘 ${preview.remaining_sessions} 堂，重排後預計上課 ${preview.planned_after} 堂。\n${lines}\n${warning}依各科開課日與上課時段先後排課，不必均分。今天、已點名、已調課和逐堂手動安排的課會保留。\n取消就不變更課表。`,
      confirmLabel: '重排未來課程',
    });
    if (!ok || !current()) return;
    await rebalancePackage(id, false);
    if (current()) emit('done');
  } catch (e) {
    if (current()) error.value = e?.message || '請先重新載入上課日期，確認課表後再試。';
  } finally {
    busy.value = false;
  }
}
</script>
