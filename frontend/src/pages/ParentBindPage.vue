<script setup>
// PB-06 (#1442): the form behind 「綁定孩子」. It only copies the message; the parent sends it from their own LINE, so LINE
// says who is asking. Nothing typed here leaves this page by itself, and none of it may go into a URL (names, phone).
// Text format: LineWebhookController::handleBindingRequest.
import { computed, onMounted, reactive, ref, watch } from 'vue';
import { Loader2 } from 'lucide-vue-next';
import { Alert } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import { Card, CardContent } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { copyTextExclusive } from '../lib/clipboardLock.js';

const RELATIONSHIPS = ['媽媽', '爸爸', '其他家人'];
const input = 'tw:h-12 tw:rounded-xl tw:text-[length:var(--tpl-text-body)]';

const state = ref('loading'); // loading | form | closed | failed
const campus = ref(null);
const error = ref('');
const step = ref(''); // '' | copied | manual
const form = reactive({ name: '', relationship: '', phone: '' });

const phone = computed(() => form.phone.replace(/[\s-]/g, ''));
const problem = computed(() => {
  if (!form.name.trim()) return '請填孩子的姓名。';
  if (!form.relationship) return '請選您和孩子的關係。';
  return /^09\d{8}$/.test(phone.value) ? '' : '手機請填 09 開頭的 10 個數字。';
});
const message = computed(() => `綁定申請 ${form.name.trim().replace(/\s+/g, ' ')} ${form.relationship} ${phone.value}`);
const chat = computed(() => `https://line.me/R/oaMessage/${encodeURIComponent(campus.value?.line_id ?? '')}`);
watch(form, () => { step.value = ''; error.value = ''; });

async function load() {
  state.value = 'loading';
  try {
    const id = Number(new URLSearchParams(window.location.hash.split('?')[1] || '').get('campus'));
    if (!Number.isSafeInteger(id) || id <= 0) {
      state.value = 'closed';
      return;
    }
    const res = await fetch(`/api/v1/parent/binding-form?campus_id=${id}`, { headers: { Accept: 'application/json' } });
    if (res.status === 404) {
      state.value = 'closed';
      return;
    }
    const body = await res.json();
    if (!res.ok || !body?.line_id) throw new Error('no line account');
    campus.value = body;
    state.value = 'form';
  } catch {
    state.value = 'failed';
  }
}

async function send() {
  error.value = problem.value;
  if (error.value) return;
  const text = message.value;
  const copied = await copyTextExclusive(text);
  if (copied === null) return;
  // The phone may ask for permission first; what is on the clipboard now may name another child.
  if (text !== message.value) {
    error.value = '您剛剛改了內容，請再按一次「複製申請，打開 LINE」。';
    return;
  }
  step.value = copied ? 'copied' : 'manual';
  if (copied) window.open(chat.value, '_self');
}

onMounted(load);
</script>

<template>
  <main class="tw:mx-auto tw:min-h-dvh tw:w-full tw:max-w-md tw:bg-background tw:px-4 tw:py-6 tw:text-tpl-body tw:text-foreground" data-testid="parent-bind" data-private-clicks>
    <Card class="tw:gap-0 tw:py-7 tw:shadow-none">
      <CardContent class="tw:flex tw:flex-col tw:gap-5 tw:px-6">
        <div class="tw:text-center">
          <h1 class="tw:m-0 tw:text-tpl-page tw:font-bold">綁定孩子</h1>
          <p v-if="campus" class="tw:m-0 tw:mt-1 tw:text-tpl-secondary">{{ campus.campus_name }}</p>
        </div>

        <p v-if="state === 'loading'" class="tw:m-0 tw:flex tw:justify-center tw:py-6" role="status">
          <Loader2 class="tw:size-7 tw:animate-spin tw:motion-reduce:animate-none" aria-hidden="true" /><span class="tw:sr-only">載入中</span>
        </p>
        <Alert v-else-if="state === 'closed'" tone="warning" title="這間分校還沒開放">請直接傳 LINE 訊息問分校。</Alert>
        <template v-else-if="state === 'failed'">
          <Alert tone="danger" title="暫時打不開">請檢查網路，再試一次。</Alert>
          <Button type="button" class="tw:h-12 tw:rounded-full tw:shadow-none" @click="load">再試一次</Button>
        </template>

        <div v-else class="tw:flex tw:flex-col tw:gap-4">
          <div class="tw:flex tw:flex-col tw:gap-1.5">
            <Label for="bind-name" class="tw:font-semibold">孩子的姓名</Label>
            <Input id="bind-name" v-model="form.name" :class="input" required maxlength="32" autocomplete="off" />
          </div>
          <fieldset class="tw:m-0 tw:min-w-0 tw:border-0 tw:p-0">
            <legend class="tw:mb-1.5 tw:p-0 tw:font-semibold">您是孩子的</legend>
            <div class="tw:grid tw:grid-cols-3 tw:gap-2">
              <label
                v-for="label in RELATIONSHIPS"
                :key="label"
                class="tw:flex tw:min-h-12 tw:cursor-pointer tw:items-center tw:justify-center tw:rounded-xl tw:border tw:border-input tw:px-1 tw:text-center tw:text-tpl-body! tw:font-semibold tw:has-checked:border-primary tw:has-checked:bg-primary tw:has-checked:text-primary-foreground tw:has-focus-visible:ring-3 tw:has-focus-visible:ring-ring/50"
              >
                <input v-model="form.relationship" type="radio" name="relationship" :value="label" class="tw:sr-only" />{{ label }}
              </label>
            </div>
          </fieldset>
          <div class="tw:flex tw:flex-col tw:gap-1.5">
            <Label for="bind-phone" class="tw:font-semibold">您的手機</Label>
            <Input id="bind-phone" v-model="form.phone" :class="input" type="tel" inputmode="numeric" autocomplete="tel-national" placeholder="09 開頭的 10 個數字" required maxlength="13" />
          </div>
          <p v-if="error" class="tw:m-0 tw:rounded-xl tw:bg-[var(--ds-danger-wash)] tw:px-4 tw:py-2.5 tw:text-[var(--ds-danger-text)]" role="alert">{{ error }}</p>
          <Button type="button" class="tw:h-12 tw:w-full tw:rounded-full tw:text-[length:var(--tpl-text-body)] tw:font-semibold tw:shadow-none" data-testid="bind-send" @click="send">複製申請，打開 LINE</Button>
          <template v-if="step">
            <Alert tone="info" :title="step === 'copied' ? '已複製，還差一步' : '請自己複製下面這段文字'">
              到「{{ campus.campus_name }}」的 LINE 貼上，按「傳送」。分校收到後會馬上回覆您。
            </Alert>
            <textarea :value="message" readonly rows="2" aria-label="要傳給分校的文字" class="tw:w-full tw:resize-none tw:rounded-xl tw:border tw:border-input tw:bg-background tw:p-3 tw:text-tpl-body tw:text-foreground" data-testid="bind-message" @focus="$event.target.select()" />
            <Button as="a" :href="chat" variant="outline" class="tw:h-12 tw:w-full tw:rounded-full tw:text-[length:var(--tpl-text-body)] tw:font-semibold tw:text-foreground! tw:no-underline tw:shadow-none" data-testid="bind-open">打開 LINE</Button>
          </template>
        </div>
      </CardContent>
    </Card>
  </main>
</template>
