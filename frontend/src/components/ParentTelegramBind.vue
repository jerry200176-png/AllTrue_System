<script setup>
// #1139, AT#6818. Use the same private chat to reverify an existing Telegram binding.
import { ref, watch } from 'vue';
import { Button } from '@/components/ui/button';
import { createParentTelegramBindCode } from '../api';

const props = defineProps({ token: { type: String, required: true } });
const code = ref('');
const error = ref('');
const busy = ref(false);
const copied = ref(false);

let version = 0;
watch(() => props.token, () => {
  version++;
  code.value = '';
  error.value = '';
  copied.value = false;
  busy.value = false;
});

async function request() {
  const current = ++version;
  busy.value = true;
  code.value = '';
  error.value = '';
  copied.value = false;
  try {
    const result = await createParentTelegramBindCode(props.token);
    if (version === current) code.value = result.code;
  } catch (e) {
    if (version === current) error.value = e?.message || '綁定碼還沒準備好，請再試一次';
  } finally {
    if (version === current) busy.value = false;
  }
}

async function copy() {
  try {
    const current = version;
    await navigator.clipboard.writeText(code.value);
    if (version === current) copied.value = true;
  } catch {
    // clipboard unavailable: the code stays selectable on screen
  }
}
</script>

<template>
  <div class="tg-bind">
    <Button type="button" class="tg-bind__btn" :disabled="busy" @click="request">綁定 Telegram 通知</Button>
    <p class="tg-bind__hint">已綁定的家長可在原本的私人對話重新驗證，不用先解除綁定。</p>
    <p v-if="error" class="tg-bind__error" role="alert">{{ error }}</p>
    <div v-if="code" class="tg-bind__result">
      <button type="button" class="tg-bind__code tw:text-3xl" data-testid="tg-code" aria-label="複製綁定碼" @click="copy">{{ code }}</button>
      <span v-if="copied" class="tg-bind__ok">已複製</span>
      <p class="tg-bind__hint">請私訊本校 Telegram 機器人，傳送 /start 加上這組代碼，10 分鐘內有效。請勿貼到群組。</p>
    </div>
  </div>
</template>

<style scoped>
.tg-bind { margin-top: 16px; }
.tg-bind__btn { min-height: 44px; font-size: var(--ds-font-size-lg); background: var(--ds-ink); color: var(--ds-on-primary); }
.tg-bind__code { display: block; min-height: 44px; margin-top: 12px; padding: 8px 16px; font-family: ui-monospace, monospace; font-weight: 700; line-height: 1.2; letter-spacing: .12em; color: var(--ds-ink); background: var(--ds-canvas); border: 2px solid var(--ds-brand-amber); border-radius: var(--ds-radius-lg); cursor: pointer; user-select: all; }
.tg-bind__ok { margin-left: 8px; font-size: var(--ds-font-size-lg); color: var(--ds-ink); }
.tg-bind__hint, .tg-bind__error { margin-top: 8px; font-size: var(--ds-font-size-lg); line-height: 1.5; }
.tg-bind__error { color: var(--ds-danger-text); }
</style>
