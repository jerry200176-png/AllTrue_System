<!-- #6440: parent questions from LINE. Nothing is sent until the director presses 送出, and only the text in the box is sent. -->
<template>
  <Card v-if="page.items.length || page.notice" class="tpl-card tw:gap-3 tw:rounded-3xl tw:p-5 tw:shadow-tpl-card" data-testid="parent-messages">
    <h2 class="tw:m-0 tw:flex tw:items-center tw:gap-3 tw:text-tpl-body tw:font-bold">
      <span class="tpl-tile tpl-g-green tw:rounded-[0.6875rem] tw:shadow-tpl-tile"><Mail :size="22" :stroke-width="1.5" aria-hidden="true" /></span>
      家長訊息
      <span class="director-num tw:ml-auto tw:rounded-full tw:bg-muted tw:px-3 tw:py-1 tw:tabular-nums">{{ page.total }}</span>
    </h2>
    <p v-if="page.notice" role="status" class="tw:m-0 tw:text-tpl-body tw:font-semibold">{{ page.notice }}</p>
    <ul class="tw:m-0 tw:grid tw:list-none tw:gap-4 tw:p-0">
      <li v-for="item in page.items" :key="item.id" class="tw:grid tw:min-w-0 tw:gap-2 tw:border-t tw:border-border tw:pt-4 tw:text-tpl-body tw:[overflow-wrap:anywhere]">
        <p class="tw:m-0 tw:text-tpl-secondary tw:tabular-nums">{{ item.students.join('、') || '未綁定的家長' }}・{{ sentAt(item.sent_at) }}</p>
        <p class="tw:m-0 tw:font-semibold tw:whitespace-pre-line">{{ item.body }}</p>
        <p v-if="item.reason" class="tw:m-0">{{ item.reason }}</p>
        <Textarea
          v-if="item.can_reply && page.openId === item.id"
          :model-value="textOf(item)"
          class="tw:text-tpl-body tw:md:text-tpl-body"
          maxlength="1000"
          :aria-label="`回覆：${item.body}`"
          :disabled="page.busy"
          @update:model-value="page.edits[item.id] = { text: $event, seen: seen(item) }"
        />
        <div class="tw:flex tw:flex-wrap tw:gap-2">
          <Button v-if="item.can_reply && page.openId === item.id" type="button" class="tw:min-h-11 tw:px-6 tw:text-tpl-body tw:font-bold" :disabled="page.busy || !textOf(item).trim()" @click="act(item, 'reply')">送出</Button>
          <Button v-else-if="item.can_reply" type="button" variant="outline" class="tw:min-h-11 tw:text-tpl-body" :disabled="page.busy" @click="page.openId = item.id">{{ item.draft ? '看回覆' : '自己回覆' }}</Button>
          <Button type="button" variant="outline" class="tw:min-h-11 tw:text-tpl-body" :disabled="page.busy" @click="act(item, 'close')">不用回</Button>
        </div>
      </li>
    </ul>
  </Card>
</template>

<script setup>
import { onActivated, onBeforeUnmount, ref, watch } from 'vue';
import { Mail } from 'lucide-vue-next';
import { Button } from './ui/button';
import { Card } from './ui/card';
import { Textarea } from './ui/textarea';
import { captureRequestScope } from '../lib/requestScope.js';

const PATH = '/api/v1/parent-messages';
const props = defineProps({
  branchId: { type: [Number, String], default: null },
  getToken: { type: Function, required: true },
  refreshing: { type: Boolean, default: false }, // the page's own 重新整理
});
// Families' words belong to one campus and one account: a new visit is a new object, and a late answer to the old one is dropped.
const blank = () => ({ items: [], total: 0, notice: '', openId: null, busy: false, edits: {} }); // edits: id → { text, seen }
const page = ref(blank());
let sameAccount = () => false;
const left = (mine) => mine !== page.value || !sameAccount();

const seen = (item) => JSON.stringify([item.draft, item.bound]);
const textOf = (item) => page.value.edits[item.id]?.text ?? item.draft ?? '';
const sentAt = (iso) => new Intl.DateTimeFormat('zh-TW', { timeZone: 'Asia/Taipei', month: 'numeric', day: 'numeric', hour: '2-digit', minute: '2-digit', hourCycle: 'h23' }).format(new Date(iso));

async function call(path, options = {}) {
  const headers = { Accept: 'application/json', 'Content-Type': 'application/json', Authorization: `Bearer ${props.getToken()}` };
  const response = await fetch(path, { ...options, headers });
  return { ok: response.ok, body: await response.json().catch(() => ({})) };
}

async function load() {
  const mine = page.value;
  const campus = Number(props.branchId) || 0;
  if (!campus) return;
  try {
    const { ok, body } = await call(`${PATH}?branch_id=${campus}`);
    if (left(mine) || !ok) return;
    mine.items = body.enabled === true ? body.items : [];
    mine.total = body.total ?? 0;
    // Words typed over numbers or children that have changed since are not offered again.
    mine.edits = Object.fromEntries(mine.items.filter((item) => mine.edits[item.id]?.seen === seen(item)).map((item) => [item.id, mine.edits[item.id]]));
    if (!mine.items.some((item) => item.id === mine.openId)) mine.openId = mine.items.find((item) => item.draft && item.can_reply)?.id ?? null;
  } catch {
    // Offline: what is on the page stays.
  }
}

function start() {
  sameAccount = captureRequestScope();
  page.value = blank();
  load();
}

async function act(item, action) {
  const mine = page.value;
  if (mine.busy) return;
  mine.busy = true;
  mine.notice = '';
  const reply = action === 'reply' ? { text: textOf(item).trim(), draft: item.draft, bound: item.bound } : {};
  let said;
  try {
    const { ok, body } = await call(`${PATH}/${item.id}/${action}`, { method: 'POST', body: JSON.stringify({ branch_id: Number(props.branchId), ...reply }) });
    said = ok ? (action === 'reply' ? '已傳給家長。' : '') : (body.message || '沒有完成，請再試一次。');
  } catch {
    said = action === 'reply' ? '連線中斷，不確定有沒有傳出去。請重新整理再看。' : '連線中斷，請再試一次。';
  }
  if (left(mine)) return;
  await load();
  mine.notice = said;
  mine.busy = false;
}

watch(() => Number(props.branchId) || 0, start, { immediate: true });
watch(() => props.refreshing, (now) => { if (now && !page.value.busy) load(); });
onActivated(() => { if (!sameAccount()) start(); });
onBeforeUnmount(() => { page.value = blank(); });
</script>
