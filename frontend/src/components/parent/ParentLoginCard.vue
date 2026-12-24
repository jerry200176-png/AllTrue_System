<script setup>
import { Loader2 } from 'lucide-vue-next';
import { Card, CardContent } from '@/components/ui/card';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';

defineProps({
  autoLineNotBound: { type: Boolean, default: false },
  autoLineMode: { type: Boolean, default: false },
  liffAvailable: { type: Boolean, default: false },
  loginLoading: { type: Boolean, default: false },
  loginError: { type: String, default: '' },
  name: { type: String, default: '' },
  phone: { type: String, default: '' },
});

const emit = defineEmits(['update:name', 'update:phone', 'login', 'login-line']);
</script>

<template>
  <Card class="tw:mx-auto tw:mt-6 tw:gap-0 tw:py-7 tw:shadow-none" data-guide="parent-login-card">
    <CardContent class="tw:flex tw:flex-col tw:gap-5 tw:px-6">
      <div class="tw:flex tw:flex-col tw:gap-1.5 tw:text-center">
        <h2 class="tw:m-0 tw:text-tpl-page tw:font-bold tw:tracking-tight tw:text-foreground">家長 / 學生入口</h2>
        <p v-if="autoLineNotBound" class="tw:m-0 tw:text-tpl-caption tw:text-tpl-secondary tw:text-pretty">
          此 LINE 帳號尚未綁定學生。請用下方「學生姓名 + 手機號碼」登入；或在官方帳號輸入「綁定 學生姓名 手機號碼」後再開啟。
        </p>
        <p v-else-if="autoLineMode" class="tw:m-0 tw:text-tpl-caption tw:text-tpl-secondary">
          已嘗試透過 LINE 自動登入；若未進入，請輸入學生資料登入。
        </p>
        <p v-else class="tw:m-0 tw:text-tpl-caption tw:text-tpl-secondary tw:text-balance">
          輸入學生姓名與聯絡手機，查看課表、評量與繳費。
        </p>
      </div>

      <form class="tw:flex tw:flex-col tw:gap-4" @submit.prevent="emit('login')">
        <div class="tw:flex tw:flex-col tw:gap-1.5">
          <Label for="parent-login-name" class="tw:text-tpl-caption tw:font-semibold tw:text-foreground">學生姓名</Label>
          <Input
            id="parent-login-name"
            :model-value="name"
            type="text"
            autocomplete="name"
            placeholder="請輸入學生姓名"
            class="tw:h-12 tw:rounded-xl tw:text-[length:var(--tpl-text-body)]"
            @keydown.enter="emit('login')"
            @update:model-value="(v) => emit('update:name', String(v ?? ''))"
          />
        </div>

        <div class="tw:flex tw:flex-col tw:gap-1.5">
          <Label for="parent-login-phone" class="tw:text-tpl-caption tw:font-semibold tw:text-foreground">聯絡手機號碼</Label>
          <Input
            id="parent-login-phone"
            :model-value="phone"
            type="tel"
            autocomplete="tel"
            placeholder="請輸入手機號碼"
            class="tw:h-12 tw:rounded-xl tw:text-[length:var(--tpl-text-body)]"
            @keydown.enter="emit('login')"
            @update:model-value="(v) => emit('update:phone', String(v ?? ''))"
          />
        </div>

        <div class="tw:mt-1 tw:flex tw:flex-col tw:gap-2.5">
          <Button
            type="button"
            class="tw:h-12 tw:w-full tw:rounded-full tw:text-[length:var(--tpl-text-body)] tw:font-semibold tw:shadow-none"
            :disabled="loginLoading"
            @click="emit('login')"
          >
            <Loader2 v-if="loginLoading" class="tw:mr-2 tw:size-4 tw:animate-spin tw:motion-reduce:animate-none" aria-hidden="true" />
            {{ loginLoading ? '登入中…' : '登入' }}
          </Button>
          <Button
            v-if="liffAvailable"
            type="button"
            variant="secondary"
            class="tw:h-12 tw:w-full tw:rounded-full tw:bg-[var(--ds-success)] tw:text-[length:var(--tpl-text-body)] tw:font-semibold tw:text-white tw:shadow-none tw:hover:opacity-90"
            :disabled="loginLoading"
            @click="emit('login-line')"
          >
            LINE 登入
          </Button>
        </div>

        <p v-if="loginError" class="pp-error tw:m-0 tw:rounded-xl tw:bg-[var(--ds-danger-wash)] tw:px-4 tw:py-2.5 tw:text-tpl-caption tw:text-[var(--ds-danger-text)]" role="alert">
          {{ loginError }}
        </p>
      </form>
      <!-- #6584: staff who open the site inside LINE land here; this is their way out (staff=1 is honoured by lib/lineEntry.js). -->
      <a href="/?staff=1" data-testid="parent-login-staff-link" class="tw:mt-3 tw:flex tw:min-h-11 tw:items-center tw:justify-center tw:text-tpl-caption tw:text-tpl-secondary tw:underline">老師／職員登入</a>
    </CardContent>
  </Card>
</template>
