<script setup>
import { computed, onUnmounted, ref, watch } from 'vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';

const props = defineProps({
  campus: Object,
  branchCode: String,
  api: { type: Function, required: true },
  saving: Boolean,
});
const code = defineModel({ type: String, required: true });
const acknowledged = defineModel('acknowledged', { type: Boolean, required: true });
const visible = ref(false);
const notice = ref('');
const hasDraft = computed(() => Boolean(code.value.trim()));
const canCheck = computed(() => props.campus?.has_swipe_token && !hasDraft.value && props.branchCode === props.campus.code);
const result = ref('');
const checking = ref(false);
let controller, timer, deadline;

function finish(message = '') {
  controller?.abort();
  clearTimeout(timer);
  clearTimeout(deadline);
  checking.value = false;
  result.value = message;
}
onUnmounted(() => finish());
watch([code, () => props.campus, () => props.branchCode], () => {
  visible.value = acknowledged.value = false;
  notice.value = '';
  finish();
}, { flush: 'sync' });

function generate() {
  try {
    const bytes = crypto.getRandomValues(new Uint8Array(32));
    code.value = Array.from(bytes, b => b.toString(16).padStart(2, '0')).join('');
  } catch {
    notice.value = '無法安全產生授權碼，請使用支援安全亂數的瀏覽器。';
  }
}
async function copy() {
  const draft = code.value;
  try {
    await navigator.clipboard.writeText(draft);
    if (draft === code.value) notice.value = '已複製新授權碼';
  } catch {
    if (draft === code.value) notice.value = '無法複製，請按「顯示」後手動複製。';
  }
}

// Ignore the receipt that already existed when the test began, including its expiry.
function check() {
  if (!canCheck.value || checking.value) return;
  const id = props.campus.id;
  controller = new AbortController();
  const { signal } = controller;
  let baseline;
  checking.value = true;
  result.value = '等待本分校讀卡程式回報，最多 45 秒。不用刷卡。';
  deadline = setTimeout(() => finish('未收到新回報。請確認讀卡程式已更新，並核對網路、分校代碼和授權碼。'), 45000);
  async function read() {
    try {
      const res = await props.api('/admin/campuses/' + id + '/reader-status', { cache: 'no-store', signal });
      const data = await res.json();
      if (signal.aborted) return;
      const marker = data.heartbeat;
      if (!res.ok || data.campus_id !== id || !(marker === null || (typeof marker === 'string' && marker.trim()))) {
        throw new Error('Invalid reader status');
      }
      if (baseline === undefined) baseline = marker;
      else if (marker && marker !== baseline) {
        finish('連線成功，本分校至少一台讀卡程式已回報。');
        return;
      }
      timer = setTimeout(read, 5000);
    } catch {
      if (!signal.aborted) finish('無法取得連線狀態，請稍後重試。');
    }
  }
  read();
}
</script>

<template>
  <div class="tw:grid tw:min-w-0 tw:gap-2 tw:text-tpl-body">
    <div class="tw:flex tw:flex-wrap tw:items-center tw:gap-2">
      <label for="reader-code" class="tw:mr-auto tw:font-semibold">授權碼</label>
      <Button type="button" variant="outline" class="tw:min-h-11" data-testid="reader-generate"
        :disabled="saving" @click="generate">{{ hasDraft ? '重新產生' : '產生新授權碼' }}</Button>
    </div>
    <div class="tw:flex tw:min-w-0 tw:items-center tw:gap-2">
      <Input id="reader-code" v-model="code" data-testid="reader-code" :type="visible ? 'text' : 'password'"
        :placeholder="campus ? '留空保留原設定' : '留空則由系統自動產生'" autocomplete="new-password"
        :disabled="saving" :spellcheck="false" autocapitalize="off" maxlength="128" class="tw:min-h-11" />
      <Button v-if="hasDraft" type="button" variant="outline" class="tw:min-h-11" @click="visible = !visible">{{ visible ? '隱藏' : '顯示' }}</Button>
      <Button v-if="hasDraft" type="button" variant="outline" class="tw:min-h-11" data-testid="reader-copy" @click="copy">複製</Button>
    </div>
    <div v-if="notice" role="status">{{ notice }}</div>
    <label v-if="hasDraft" class="tw:flex tw:min-h-11 tw:items-start tw:gap-2">
      <input v-model="acknowledged" data-testid="reader-ack" :disabled="saving" type="checkbox" class="tw:mt-1 tw:size-5 tw:shrink-0" />
      <span>我已另存新碼，儲存後無法再查看。<strong v-if="campus">舊碼會立即失效，請同步更新本分校所有刷卡機。</strong></span>
    </label>
    <template v-else-if="canCheck">
      <Button type="button" variant="outline" class="tw:min-h-11 tw:justify-self-start" data-testid="reader-check"
        :disabled="saving" @click="checking ? finish() : check()">{{ checking ? '停止測試' : '測試設備連線' }}</Button>
      <div v-if="result" data-testid="reader-result" role="status">{{ result }}</div>
    </template>
    <div v-else-if="campus && !campus.has_swipe_token">尚未設定授權碼，請先產生並儲存。</div>
    <div v-else-if="campus">請先儲存分校代碼再測試。</div>
  </div>
</template>
