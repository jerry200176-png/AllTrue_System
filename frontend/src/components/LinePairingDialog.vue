<template>
  <Dialog :open="!!student" @update:open="(v) => { if (!v) $emit('close'); }">
    <DialogContent v-if="student" data-testid="line-pairing-dialog" class="tw:flex tw:flex-col tw:gap-4 tw:sm:max-w-sm">
      <DialogHeader>
        <DialogTitle class="tw:text-tpl-list tw:font-bold">{{ student.name }} 的 LINE 綁定 QR</DialogTitle>
        <DialogDescription class="tw:text-tpl-body tw:text-tpl-secondary">家長用 LINE 掃描後按送出。一組只能用一次。</DialogDescription>
      </DialogHeader>
      <p v-if="error" class="tw:m-0 tw:text-tpl-body tw:text-[var(--ds-danger-text)]" role="alert" data-testid="line-pairing-error">{{ error }}</p>
      <template v-else-if="issued">
        <!-- eslint-disable-next-line vue/no-v-html -- SVG drawn in the browser from our own link; the code never goes to a QR service -->
        <div class="tw:mx-auto tw:size-56 tw:rounded-2xl tw:bg-white tw:p-2" data-testid="line-pairing-qr" role="img" aria-label="LINE 綁定 QR code" v-html="qrSvg"></div>
        <div class="tw:flex tw:items-center tw:justify-between tw:gap-2">
          <span class="tw:text-tpl-body tw:tabular-nums tw:text-tpl-secondary">有效至 {{ fmt(issued.expires_at) }}</span>
          <Button variant="outline" :class="control.row" data-testid="line-pairing-copy" @click="copy">{{ copied ? '已複製' : '複製連結' }}</Button>
        </div>
      </template>
      <p v-else class="tw:m-0 tw:text-tpl-body tw:text-tpl-secondary" role="status">產生中…</p>
      <ul v-if="others.length" class="tw:m-0 tw:grid tw:list-none tw:divide-y tw:divide-border tw:p-0" aria-label="還沒用的綁定碼">
        <li v-for="c in others" :key="c.id" class="tw:flex tw:items-center tw:justify-between tw:gap-2 tw:py-2">
          <span class="tw:text-tpl-body tw:tabular-nums tw:text-tpl-secondary">還沒用・有效至 {{ fmt(c.expires_at) }}</span>
          <Button variant="outline" :class="control.row" :data-testid="`line-pairing-revoke-${c.id}`" :disabled="busy" @click="revoke(c.id)">作廢</Button>
        </li>
      </ul>
    </DialogContent>
  </Dialog>
</template>

<script setup>
// PB-05 (#1441, in-app #416): staff show a one-time QR; the parent scans it and presses send in LINE.
// Opening the dialog issues one code. The link is shown once (the server keeps only a hash), so earlier
// unused codes are listed without their QR and can only be revoked.
import { computed, ref, watch } from 'vue';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { control } from '@/components/ui/page';
import { authedFetch } from '../lib/authedFetch';

const props = defineProps({ student: { type: Object, default: null } }); // { id, name }
defineEmits(['close']);
const issued = ref(null);
const codes = ref([]);
const qrSvg = ref('');
const error = ref('');
const copied = ref(false);
const busy = ref(false);
const others = computed(() => codes.value.filter((c) => c.id !== issued.value?.id));
const base = () => `/api/v1/students/${props.student.id}/line-pairing-codes`;
const fmt = (iso) => new Date(iso).toLocaleString('zh-TW', { month: '2-digit', day: '2-digit', hour: '2-digit', minute: '2-digit', hour12: false });

async function loadCodes() {
  const res = await authedFetch(base(), { headers: { Accept: 'application/json' } });
  if (res.ok) codes.value = (await res.json()).codes || [];
}

watch(() => props.student?.id, async (id) => {
  issued.value = null; codes.value = []; qrSvg.value = ''; error.value = ''; copied.value = false;
  if (id == null) return;
  try {
    const res = await authedFetch(base(), { method: 'POST', headers: { Accept: 'application/json', 'Content-Type': 'application/json' }, body: '{}' });
    const json = await res.json().catch(() => ({}));
    const { default: qrcode } = await import('qrcode-generator');
    if (props.student?.id !== id) return; // after every await, so another student's QR is never shown
    if (res.status === 201) {
      const qr = qrcode(0, 'M');
      qr.addData(json.url);
      qr.make();
      qrSvg.value = qr.createSvgTag({ cellSize: 4, margin: 2, scalable: true });
      issued.value = json;
    } else {
      error.value = json.code === 'ACTIVE_CREDENTIAL_CAP' ? '最多 4 組，請先作廢一組' : res.status === 503 ? '這個分校的 LINE 還沒設定好，無法產生' : '無法產生綁定 QR';
    }
    await loadCodes();
  } catch {
    if (props.student?.id === id) error.value = '無法產生綁定 QR';
  }
}, { immediate: true });

async function copy() {
  await navigator.clipboard.writeText(issued.value.url);
  copied.value = true;
}

async function revoke(id) {
  busy.value = true;
  try {
    await authedFetch(`${base()}/${id}`, { method: 'DELETE', headers: { Accept: 'application/json' } });
    await loadCodes();
  } finally {
    busy.value = false;
  }
}
</script>
