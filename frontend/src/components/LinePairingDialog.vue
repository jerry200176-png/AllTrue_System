<template>
  <Dialog :open="!!student" @update:open="(v) => { if (!v) $emit('close'); }">
    <DialogContent v-if="student" data-testid="line-pairing-dialog" class="tw:flex tw:flex-col tw:gap-4 tw:sm:max-w-sm tw:max-h-[90dvh] tw:overflow-y-auto">
      <DialogHeader>
        <DialogTitle class="tw:text-tpl-list tw:font-bold">{{ student.name }} 的 LINE 綁定 QR</DialogTitle>
        <DialogDescription class="tw:text-tpl-body tw:text-tpl-secondary"><span v-if="student.campus_name" class="tw:block">{{ student.campus_name }}</span>家長用 LINE 掃碼後按「送出」。只綁這位學生，限用一次。</DialogDescription>
      </DialogHeader>
      <p v-if="error" class="tw:m-0 tw:text-tpl-body tw:text-[var(--ds-danger-text)]" role="alert" data-testid="line-pairing-error">{{ error }}</p>
      <template v-else-if="issued">
        <!-- eslint-disable-next-line vue/no-v-html -- SVG drawn in the browser from our own link; the code never goes to a QR service -->
        <div class="tw:mx-auto tw:w-full tw:max-w-60 tw:aspect-square tw:rounded-2xl tw:bg-white tw:p-2" data-testid="line-pairing-qr" role="img" aria-label="LINE 綁定 QR code" v-html="qrSvg"></div>
        <div class="tw:flex tw:items-center tw:justify-between tw:gap-2">
          <span class="tw:text-tpl-body tw:tabular-nums tw:text-tpl-secondary">有效至 {{ fmt(issued.expires_at) }}</span>
          <Button variant="outline" :class="control.row" data-testid="line-pairing-copy" @click="copy">{{ copied ? '已複製' : '複製連結' }}</Button>
        </div>
      </template>
      <p v-else-if="issuing" class="tw:m-0 tw:text-tpl-body tw:text-tpl-secondary" role="status">產生中…</p>
      <p v-if="notice" role="status" class="tw:m-0 tw:text-tpl-body tw:text-tpl-secondary">{{ notice }}</p>
      <Button v-if="retry" type="button" :class="control.row" data-testid="line-pairing-retry" :disabled="busy" @click="issue">重新產生綁定 QR</Button>
      <ul v-if="others.length" class="tw:m-0 tw:grid tw:list-none tw:divide-y tw:divide-border tw:p-0" aria-label="還沒用的綁定碼">
        <li v-for="c in others" :key="c.id" class="tw:flex tw:items-center tw:justify-between tw:gap-2 tw:py-2">
          <span class="tw:text-tpl-body tw:tabular-nums tw:text-tpl-secondary">還沒用・有效至 {{ fmt(c.expires_at) }}</span>
          <Button variant="outline" :class="control.row" :data-testid="`line-pairing-revoke-${c.id}`" :disabled="busy" :aria-label="`作廢第 ${c.id} 組綁定碼`" @click="revoke(c.id)">作廢</Button>
        </li>
      </ul>
      <Button type="button" variant="outline" :class="control.row" data-testid="line-pairing-refresh" @click="$emit('close')">關閉並更新綁定狀態</Button>
    </DialogContent>
  </Dialog>
</template>

<script setup>
// PB-05 (#1441, in-app #416): staff show a one-time QR; the parent scans it and presses send in LINE.
// Opening the dialog issues one code. The link is shown once (the server keeps only a hash), so earlier
// unused codes are listed without their QR and can only be revoked.
import { computed, onBeforeUnmount, onDeactivated, ref, watch } from 'vue';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { control } from '@/components/ui/page';
import { authedFetch } from '../lib/authedFetch';

const props = defineProps({ student: { type: Object, default: null } });
defineEmits(['close']);
const issued = ref(null);
const codes = ref([]);
const qrSvg = ref('');
const error = ref('');
const notice = ref('');
const copied = ref(false);
const busy = ref(false);
const issuing = ref(false);
const retry = ref(false);
const others = computed(() => codes.value.filter((c) => c.id !== issued.value?.id));
const headers = { Accept: 'application/json' };
const fmt = (iso) => new Date(iso).toLocaleString('zh-TW', { month: '2-digit', day: '2-digit', hour: '2-digit', minute: '2-digit', hour12: false });
const positive = (n) => Number.isSafeInteger(n) && n > 0;

// One immutable context per opening, including an immediate close and reopen of the same student.
let active = null;
function clear() {
  active = null;
  issued.value = null;
  codes.value = [];
  qrSvg.value = error.value = notice.value = '';
  copied.value = busy.value = issuing.value = retry.value = false;
}
onBeforeUnmount(clear);
onDeactivated(clear);
watch([() => props.student?.id, () => props.student?.branch_id], ([id, campus]) => {
  clear();
  if (!props.student) return;
  if (!positive(Number(id)) || (campus != null && !positive(Number(campus)))) {
    error.value = '請先重新載入學生資料。';
    return;
  }
  active = {
    url: `/api/v1/students/${Number(id)}/line-pairing-codes`,
    scope: campus == null ? '' : `?expected_campus_id=${Number(campus)}`,
    body: JSON.stringify(campus == null ? {} : { expected_campus_id: Number(campus) }),
  };
  void issue();
}, { immediate: true });

function lostAccess(res) {
  if (![401, 403, 409].includes(res.status)) return false;
  clear();
  error.value = '學生分校或權限已變更，請關閉後再試。';
  return true;
}

async function loadCodes(ctx) {
  try {
    const res = await authedFetch(ctx.url + ctx.scope, { headers });
    if (ctx !== active) return;
    if (lostAccess(res)) return;
    if (!res.ok) throw new Error();
    const json = await res.json();
    if (ctx !== active) return;
    codes.value = json.codes.filter((c) => positive(c?.id));
  } catch {
    if (ctx === active) notice.value = '其他未使用的綁定碼暫時無法載入。';
  }
}

async function issue() {
  const ctx = active;
  if (!ctx || busy.value || issued.value) return;
  issuing.value = busy.value = true;
  retry.value = false;
  error.value = notice.value = '';
  try {
    const res = await authedFetch(ctx.url, { method: 'POST', headers: { ...headers, 'Content-Type': 'application/json' }, body: ctx.body });
    if (ctx !== active) return;
    const json = await res.json().catch(() => ({}));
    if (ctx !== active) return;
    if (res.status === 422 && json.code === 'ACTIVE_CREDENTIAL_CAP') {
      error.value = '最多 4 組，請先作廢一組';
    } else if (res.status === 201 && positive(json.id) && json.url?.startsWith('https://line.me/R/oaMessage/') && Number.isFinite(Date.parse(json.expires_at))) {
      const { default: qrcode } = await import('qrcode-generator');
      if (ctx !== active) return;
      const qr = qrcode(0, 'M');
      qr.addData(json.url);
      qr.make();
      qrSvg.value = qr.createSvgTag({ cellSize: 4, margin: 16, scalable: true });
      issued.value = json;
    } else {
      error.value = res.status === 503 ? '這個分校的 LINE 還沒設定好，無法產生'
        : res.status === 409 ? '學生分校或狀態已變更，請關閉後再試。' : '無法產生綁定 QR';
      return;
    }
    await loadCodes(ctx);
  } catch {
    if (ctx === active) error.value = '無法產生綁定 QR';
  } finally {
    if (ctx === active) issuing.value = busy.value = false;
  }
}

async function copy() {
  const ctx = active;
  if (!ctx || !issued.value) return;
  copied.value = false;
  notice.value = '';
  try {
    await navigator.clipboard.writeText(issued.value.url);
    if (ctx === active) copied.value = true;
  } catch {
    if (ctx === active) notice.value = '無法複製連結，請讓家長直接掃碼。';
  }
}

async function revoke(id) {
  const ctx = active;
  if (!ctx || busy.value || !others.value.some((c) => c.id === id)) return;
  busy.value = true;
  notice.value = '';
  try {
    const res = await authedFetch(`${ctx.url}/${id}${ctx.scope}`, { method: 'DELETE', headers });
    if (ctx !== active || lostAccess(res)) return;
    if (!res.ok) throw new Error();
    codes.value = codes.value.filter((c) => c.id !== id);
    if (!issued.value) {
      error.value = '';
      retry.value = true;
    }
    notice.value = '已作廢一組綁定碼。';
    await loadCodes(ctx);
  } catch {
    if (ctx === active) notice.value = '無法確認是否作廢，請關閉後再試。';
  } finally {
    if (ctx === active) busy.value = false;
  }
}
</script>
