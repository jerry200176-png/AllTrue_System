<template>
  <Card class="tw:min-w-0 tw:gap-3 tw:p-3 tw:text-tpl-body tw:tabular-nums" role="region" aria-label="共用方案各期堂數">
    <span v-if="state.loading" role="status">核對堂數中…</span>
    <template v-if="data">
      <div class="tw:flex tw:flex-wrap tw:justify-between tw:gap-2">
        <strong>目前可用 {{ data.remaining_sessions }} 堂</strong>
        <span class="tw:text-tpl-secondary">目前共用總堂數 {{ data.total_sessions }} 堂 · 各科合計已用 {{ data.used_sessions }} 堂</span>
      </div>
      <div v-if="preview" aria-live="polite" class="tw:rounded-xl tw:bg-muted tw:p-3">
        {{ correcting ? '總堂數更正為' : '本期新增' }} {{ value }} 堂 · 預計可用 {{ preview }} 堂
      </div>
      <span v-else-if="!readonly && !data.editable" role="status">此方案目前無法調整</span>
      <ol v-if="data.changes.length" class="tw:m-0 tw:grid tw:max-h-56 tw:list-none tw:gap-3 tw:overflow-y-auto tw:p-0" aria-label="異動紀錄" tabindex="0">
        <li v-for="row in data.changes" :key="row.revision" class="tw:grid tw:gap-1 tw:wrap-anywhere">
          <strong>{{ row.date }} · {{ row.kind === 'renew' ? '續課 +' + row.amount + ' 堂' : '總堂數調整 ' + row.total_before + ' → ' + row.total_after + ' 堂' }}</strong>
          <span class="tw:text-tpl-secondary">當時可用 {{ row.remaining_before }} → {{ row.remaining_after }} 堂</span>
        </li>
      </ol>
      <span v-else class="tw:text-tpl-secondary">尚無分期紀錄</span>
      <span class="tw:text-tpl-body tw:text-tpl-secondary">分期紀錄前合計 {{ data.changes[data.changes.length - 1]?.total_before ?? data.total_sessions }} 堂</span>
    </template>
    <div v-if="state.error" class="tw:flex tw:flex-wrap tw:items-center tw:justify-between tw:gap-2">
      <span role="alert">{{ state.error }}</span>
      <Button type="button" variant="outline" class="tw:min-h-11" :disabled="disabled" @click="$emit('reload')">重新核對</Button>
    </div>
  </Card>
</template>

<script setup>
import { computed, ref, watch } from 'vue';
import { getPackageSessionHistory } from '../../lib/coursePackagesApi.js';
import { captureRequestScope } from '../../lib/requestScope.js';
import { Button } from '../ui/button';
import { Card } from '../ui/card';

const props = defineProps({ state: { type: Object, required: true }, value: [Number, String], correcting: Boolean, disabled: Boolean, readonly: Boolean });
defineEmits(['reload']);
const data = computed(() => props.state.data);
const preview = ref('');
watch([data, () => props.value, () => props.correcting, () => props.readonly], ([plan, value, correcting, readonly], _, cleanup) => {
  preview.value = '';
  const quantity = Number(value);
  if (readonly || !plan?.editable || !Number.isSafeInteger(quantity) || quantity < 1 || quantity > 999) return;
  const action = correcting ? 'set' : 'renew';
  const scope = captureRequestScope();
  const controller = new AbortController();
  const timer = setTimeout(async () => {
    if (!scope()) return;
    try {
      const response = await getPackageSessionHistory(plan.package_id, plan.member_id, { action, quantity }, controller.signal);
      if (!scope() || controller.signal.aborted) return;
      const fields = ['revision', 'package_id', 'member_id', 'student_id', 'campus_id', 'total_sessions', 'used_sessions', 'remaining_sessions', 'editable'];
      const row = response?.forecast;
      if (!fields.every(key => response?.[key] === plan[key]) || row?.action !== action || row.quantity !== quantity
        || !Number.isSafeInteger(row.total) || row.total < 1 || row.total > 999
        || !Number.isSafeInteger(row.remaining) || row.remaining < 0 || row.remaining > row.total) return;
      preview.value = String(row.remaining);
    } catch {
      // Never estimate a balance from an old snapshot. Submit checks the current revision and usage under lock.
    }
  }, 250);
  cleanup(() => { clearTimeout(timer); controller.abort(); });
}, { immediate: true, flush: 'sync' });
</script>
