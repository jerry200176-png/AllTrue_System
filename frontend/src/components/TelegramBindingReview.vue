<template>
  <div class="tbr card" data-testid="tg-review">
    <h3>Telegram 綁定確認</h3>
    <!-- AT#6818 -->
    <p class="tbr-help">不認得的 Telegram 請解除綁定。已確認是家長本人時，請家長從家長入口取得綁定碼，在原本的私人對話重新驗證，不用先解除。</p>
    <p v-if="notice" class="tbr-help" role="alert">{{ notice }}</p>
    <p v-if="error" class="tbr-error" role="alert">{{ error }}</p>
    <p v-else-if="loaded && !rows.length" class="tbr-help">目前沒有已綁定的 Telegram。</p>
    <!-- #5029: an error is a line above the table, never instead of it (a failed 解除 leaves the rows to retry). -->
    <table v-if="rows.length" class="tbr-table">
      <thead>
        <tr><th>學生</th><th>Telegram 名稱</th><th></th></tr>
      </thead>
      <tbody>
        <tr v-for="r in rows" :key="r.key">
          <td>{{ r.student_name }}</td>
          <td>{{ r.telegram_name || '無法取得' }}</td>
          <td v-if="pending && pending.key === r.key" class="tbr-confirm">
            確定解除？
            <Button size="sm" variant="destructive" data-testid="tg-confirm" :disabled="unbinding" @click="unbind">解除</Button>
            <Button size="sm" variant="ghost" data-testid="tg-cancel" @click="pending = null">取消</Button>
          </td>
          <td v-else><Button size="sm" variant="ghost" data-testid="tg-unbind" :disabled="unbinding" @click="pending = r">解除</Button></td>
        </tr>
      </tbody>
    </table>
  </div>
</template>

<script setup>
import { trackedFetch as fetch } from '../lib/loadingBar';
import { ref, computed, onMounted, watch } from 'vue';
import { Button } from './ui/button';
import { supabase } from '../supabase';

const props = defineProps({ branchId: { type: Number, default: null } });
const data = ref([]);
const loaded = ref(false);
const error = ref('');
const notice = ref('');
let loadVersion = 0;
const pending = ref(null);
const unbinding = ref(false);

const rows = computed(() => data.value.flatMap((s) => s.bindings.map((b) => ({
  key: `${s.student_id}-${b.slot}`, student_id: s.student_id, student_name: s.student_name, slot: b.slot, fp: b.fp, telegram_name: b.telegram_name,
}))));

async function call(path, opts = {}) {
  const { data: { session } } = await supabase.auth.getSession();
  const headers = { 'Content-Type': 'application/json', Accept: 'application/json' };
  if (session?.access_token) headers.Authorization = `Bearer ${session.access_token}`;
  return fetch(`/api/v1/telegram/bindings${path}`, { headers, credentials: 'include', ...opts });
}

async function load(onSuccess = '') {
  const version = ++loadVersion;
  error.value = '';
  notice.value = '';
  pending.value = null;
  loaded.value = false;
  data.value = [];
  try {
    const res = await call(props.branchId ? `?branch_id=${props.branchId}` : '');
    if (!res.ok) throw new Error();
    const result = await res.json();
    if (version !== loadVersion) return;
    data.value = result.data;
    notice.value = onSuccess;
    loaded.value = true;
  } catch {
    if (version !== loadVersion) return;
    error.value = '無法載入 Telegram 綁定，請稍後再試。';
  }
}

async function unbind() {
  const r = pending.value;
  if (!r || unbinding.value) return;
  const branch = props.branchId;
  unbinding.value = true;
  notice.value = '';
  pending.value = null;
  try {
    const body = { student_id: r.student_id, slot: r.slot, fp: r.fp };
    if (props.branchId) body.branch_id = props.branchId;
    const res = await call('/unbind', { method: 'POST', body: JSON.stringify(body) });
    if (branch !== props.branchId) return;
    if (res.status === 409) {
      await load('這個 Telegram 綁定剛被變更，已重新整理，請再確認一次。');
      return;
    }
    if (!res.ok) throw new Error();
    await load();
  } catch {
    if (branch !== props.branchId) return;
    error.value = '解除失敗，請稍後再試。';
  } finally {
    unbinding.value = false;
  }
}

onMounted(load);
watch(() => props.branchId, () => load());
</script>

<style scoped>
.tbr-help { color: var(--ds-ink-mute); }
.tbr-error { color: var(--ds-danger-text); }
.tbr-table { width: 100%; border-collapse: collapse; }
.tbr-table th, .tbr-table td { text-align: left; padding: 8px; border-bottom: 1px solid var(--ds-hairline); }
</style>
