<script setup>
import { CheckCircle2 } from 'lucide-vue-next';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import { Button } from '@/components/ui/button';
import TextSizeToggle from '../TextSizeToggle.vue';
import ParentTelegramBind from '../ParentTelegramBind.vue';

defineProps({
  studentName: { type: String, default: '' },
  lineLinked: { type: Boolean, default: false },
  notificationPrefsLoading: { type: Boolean, default: false },
  notificationPrefsSaving: { type: Boolean, default: false },
  notificationPrefsError: { type: String, default: '' },
  learningFeedbackPush: { type: Boolean, default: true },
  telegramBindAvailable: { type: Boolean, default: false },
  token: { type: String, default: '' },
  parentReleaseNotes: { type: Array, default: () => [] },
});

const emit = defineEmits(['toggle-feedback-push', 'logout']);
</script>

<template>
  <div id="parent-panel-settings" class="tw:flex tw:flex-col tw:gap-4" role="region" aria-label="設定">
    <!-- 顯示設定（字級，與 parent-text-size.spec.js 鍵盤路徑完全相容） -->
    <Card class="tw:gap-2 tw:py-5 tw:shadow-none">
      <CardHeader class="tw:px-5 tw:pb-1">
        <CardTitle class="tw:m-0 tw:text-tpl-list tw:font-bold">顯示設定</CardTitle>
        <CardDescription class="tw:text-tpl-caption tw:text-tpl-secondary">選擇適合您的字級，這台裝置會記住您的選擇。</CardDescription>
      </CardHeader>
      <CardContent class="tw:px-5"><TextSizeToggle /></CardContent>
    </Card>

    <!-- LINE 綁定 -->
    <Card class="tw:gap-2 tw:py-5 tw:shadow-none">
      <CardHeader class="tw:px-5 tw:pb-1">
        <CardTitle class="tw:m-0 tw:text-tpl-list tw:font-bold">LINE 綁定</CardTitle>
      </CardHeader>
      <CardContent class="tw:px-5">
        <div v-if="lineLinked" class="tw:flex tw:items-center tw:gap-2.5 tw:rounded-2xl tw:bg-[var(--ds-success-wash)] tw:px-4 tw:py-3 tw:text-tpl-caption tw:font-medium tw:text-[var(--ds-success-text)]">
          <CheckCircle2 class="tw:size-5 tw:shrink-0" aria-hidden="true" />
          <span>已綁定 LINE，可直接從 LINE 官方帳號進入查看</span>
        </div>
        <div v-else class="tw:flex tw:flex-col tw:gap-2.5">
          <p class="tw:m-0 tw:text-tpl-body tw:text-foreground">尚未綁定 LINE。請加入補習班 LINE 官方帳號，並輸入：</p>
          <code class="tw:block tw:rounded-xl tw:bg-muted tw:px-4 tw:py-3 tw:text-center tw:text-tpl-body tw:font-semibold tw:text-foreground">
            綁定 {{ studentName || '學生姓名' }} 手機號碼
          </code>
          <p class="tw:m-0 tw:text-tpl-caption tw:text-tpl-secondary">綁定後即可透過 LINE 查看剩餘堂數與學習評量。</p>
        </div>
      </CardContent>
    </Card>

    <!-- 通知設定 -->
    <Card class="tw:gap-3 tw:py-5 tw:shadow-none">
      <CardHeader class="tw:px-5 tw:pb-0">
        <CardTitle class="tw:m-0 tw:text-tpl-list tw:font-bold">通知設定</CardTitle>
      </CardHeader>
      <CardContent class="tw:flex tw:flex-col tw:gap-3 tw:px-5">
        <p v-if="notificationPrefsError" class="tw:m-0 tw:rounded-xl tw:bg-[var(--ds-danger-wash)] tw:px-4 tw:py-2.5 tw:text-tpl-caption tw:text-[var(--ds-danger-text)]" role="alert">
          {{ notificationPrefsError }}
        </p>
        <p v-else-if="notificationPrefsLoading" class="tw:m-0 tw:text-tpl-caption tw:text-tpl-secondary">載入通知設定…</p>
        <label v-else class="tw:flex tw:min-h-12 tw:cursor-pointer tw:items-start tw:gap-3 tw:rounded-2xl tw:bg-muted/60 tw:px-4 tw:py-3">
          <input
            type="checkbox"
            class="tw:mt-1 tw:size-5 tw:shrink-0 tw:accent-[var(--ds-brand-ink)]"
            :checked="learningFeedbackPush"
            :disabled="notificationPrefsSaving || !lineLinked"
            @change="(e) => emit('toggle-feedback-push', e)"
          />
          <span class="tw:flex tw:flex-col tw:gap-0.5">
            <strong class="tw:text-tpl-body tw:font-semibold tw:text-foreground">學習回饋通知</strong>
            <span class="tw:text-tpl-caption tw:text-tpl-secondary">
              {{ lineLinked ? '老師回覆您的留言時，透過 LINE 提醒您' : '綁定 LINE 後才可開啟推播通知' }}
            </span>
          </span>
        </label>
        <ParentTelegramBind v-if="telegramBindAvailable" :token="token" />
      </CardContent>
    </Card>

    <!-- 與您有關的更新 -->
    <Card v-if="parentReleaseNotes.length" class="tw:gap-0 tw:py-5 tw:shadow-none" data-guide="parent-updates">
      <CardHeader class="tw:px-5 tw:pb-2">
        <CardTitle class="tw:m-0 tw:text-tpl-list tw:font-bold">與您有關的更新</CardTitle>
      </CardHeader>
      <CardContent class="tw:px-5">
        <ul class="tw:m-0 tw:flex tw:list-none tw:flex-col tw:divide-y tw:divide-border tw:p-0">
          <li v-for="note in parentReleaseNotes" :key="note.id" class="tw:py-3 tw:first:pt-1 tw:last:pb-1">
            <p class="tw:m-0 tw:text-tpl-body tw:font-semibold tw:text-foreground">{{ note.title }}</p>
            <p class="tw:m-0 tw:mt-1 tw:text-tpl-caption tw:text-tpl-secondary">{{ note.summary }}</p>
          </li>
        </ul>
      </CardContent>
    </Card>

    <!-- 登出 -->
    <Button
      type="button"
      variant="outline"
      class="tw:h-12 tw:w-full tw:rounded-full tw:border-border tw:bg-card tw:text-[length:var(--tpl-text-body)] tw:font-semibold tw:text-foreground tw:shadow-none tw:hover:bg-muted"
      @click="emit('logout')"
    >登出</Button>
  </div>
</template>
