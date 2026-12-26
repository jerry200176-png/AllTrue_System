<template>
  <Button type="button" variant="secondary" class="tw:min-h-11 tw:rounded-full" :disabled="busy || uncertain" @click.stop="run">
    {{ busy ? '計算中…' : '預覽各科排課' }}
  </Button>
  <span v-if="error" class="tw:w-full tw:text-tpl-body tw:text-destructive" role="alert">{{ error }}</span>
</template>

<script setup>
import { Button } from '@/components/ui/button';
import { ref, watch } from 'vue';
import { ymdInTaipei } from '../../lib/sessionDates';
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

const count = n => Number.isSafeInteger(n) && n >= 0;
const validDay = day => {
  if (typeof day !== 'string' || !/^\d{4}-\d{2}-\d{2}$/.test(day)) return false;
  const date = new Date(day + 'T12:00:00+08:00');
  return Number.isFinite(date.getTime()) && ymdInTaipei(date) === day;
};
const slots = (dates, today) => Array.isArray(dates) && dates.every(date => typeof date === 'string'
  && /^\d{4}-\d{2}-\d{2} (?:[01]\d|2[0-3]):[0-5]\d–(?:[01]\d|2[0-3]):[0-5]\d$/.test(date)
  && validDay(date.slice(0, 10)) && date.slice(0, 10) >= today);
function usablePreview(p) {
  return p?.dry_run === true && count(p.remaining_sessions) && count(p.planned_after)
    && validDay(p.today) && typeof p.preview_token === 'string' && p.preview_token.trim() && count(p.past_unrecorded_sessions)
    && Array.isArray(p.subjects) && p.subjects.length > 0
    && p.subjects.every(s => typeof s?.subject === 'string' && s.subject.trim() && count(s.before) && count(s.after)
      && slots(s.added, p.today) && slots(s.removed, p.today) && s.removed.every(t => !t.startsWith(p.today))
      && s.removed.length <= s.before && s.before - s.removed.length + s.added.length === s.after);
}

function changes(preview) {
  const lines = [];
  for (const row of preview.subjects) {
    for (const slot of row.added) {
      if (slot.startsWith(preview.today)) lines.push('今天新增' + row.subject + ' ' + slot.slice(11));
    }
  }
  if (preview.past_unrecorded_sessions) {
    lines.push('過去有 ' + preview.past_unrecorded_sessions + ' 堂待核對。請先確認實際上課紀錄，以免補登後超出餘額。');
  }
  for (const row of preview.subjects) {
    lines.push(row.subject + '　' + row.before + ' → ' + row.after + ' 堂');
    for (const slot of row.added) {
      if (!slot.startsWith(preview.today)) lines.push('新增 ' + slot);
    }
    for (const slot of row.removed) lines.push('移除 ' + slot);
  }
  return lines.join('\n');
}

async function run() {
  if (busy.value || uncertain.value || !Number.isSafeInteger(props.packageId) || props.packageId < 1) return;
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
    if (!usablePreview(preview)) {
      error.value = '預覽資料不完整，請重新載入上課日期。';
      return;
    }
    const lines = changes(preview);
    const reason = typeof preview.shortfall_reason === 'string' ? preview.shortfall_reason.trim() : '';
    const warning = preview.planned_after < preview.remaining_sessions ? `尚有堂數未排入。${reason || '請先核對各科時段。'}\n`
      : preview.planned_after > preview.remaining_sessions ? `預排超出方案剩餘堂數，請先核對已保留的課。\n` : '';
    const ok = await ask({
      title: '預覽各科排課',
      message: `方案剩餘 ${preview.remaining_sessions} 堂，重排後預計上課 ${preview.planned_after} 堂。\n${lines}\n${warning}依各科開課日與上課時段先後排課，不必均分。今天已排、已點名、已調課和逐堂手動安排的課會保留。\n取消就不變更課表。`,
      confirmLabel: '重排未來課程',
    });
    if (!ok || !current()) return;
    confirming = true;
    const result = await rebalancePackage(id, false, preview.preview_token);
    if (result?.dry_run !== false || result.today !== preview.today || result.planned_after !== preview.planned_after
      || result.remaining_sessions !== preview.remaining_sessions || result.past_unrecorded_sessions !== preview.past_unrecorded_sessions
      || result.shortfall_reason !== preview.shortfall_reason || result.not_held_sessions !== preview.not_held_sessions
      || JSON.stringify(result.subjects) !== JSON.stringify(preview.subjects)) {
      throw new Error('無法核對重排結果。請重新載入上課日期，先不要再次送出。');
    }
    if (!current()) return;
    emit('done');
  } catch (e) {
    if (!current()) return;
    if (confirming && !e?.rejected && e?.status !== 409) {
      uncertain.value = true;
      error.value = '無法確認排課結果。請重新整理並確認課表，先不要再次送出。';
    } else {
      error.value = e?.message || '預覽未完成，請重新整理後再試。';
    }
  } finally {
    if (seq === attempt) busy.value = false;
  }
}
</script>
