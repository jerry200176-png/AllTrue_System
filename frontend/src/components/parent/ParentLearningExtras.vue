<script setup>
import { onMounted } from 'vue';
import { CheckCircle2, ChevronDown, Star } from 'lucide-vue-next';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Button } from '@/components/ui/button';
import { Textarea } from '@/components/ui/textarea';
import { StatusBadge } from '@/components/ui/page';
import { lessonStatusLabel } from '../../lib/parentLabels';

defineProps({
  announcements: { type: Array, default: () => [] },
  attendanceHistory: { type: Array, default: () => [] },
  showAllAttendance: { type: Boolean, default: false },
  crossCampusActionsEnabled: { type: Boolean, default: true },
  fbStudent: { type: Object, default: null },
  fbSwitching: { type: Boolean, default: false },
  fbCategories: { type: Array, default: () => [] },
  fbCategory: { type: String, default: '' },
  fbRating: { type: Number, default: 0 },
  fbContent: { type: String, default: '' },
  fbSubmitting: { type: Boolean, default: false },
  fbSuccess: { type: Boolean, default: false },
  fbError: { type: String, default: '' },
  fbCanSubmit: { type: Boolean, default: false },
  section: { type: String, default: 'bottom' }, // 'top' = announcements, 'bottom' = attendance + voice
});

const emit = defineEmits([
  'panel-ready',
  'show-all-attendance',
  'update:fbCategory',
  'update:fbRating',
  'update:fbContent',
  'submit-voice',
]);

onMounted(() => emit('panel-ready'));

const attendanceTone = (status) => {
  const s = String(status || '').toLowerCase();
  if (['present', 'attended', 'completed'].includes(s)) return 'success';
  if (s === 'late') return 'warning';
  if (s === 'absent') return 'danger';
  return 'neutral';
};
</script>

<template>
  <!-- 公告（學習頁最上方，有才顯示） -->
  <Card v-if="section === 'top' && announcements.length > 0" class="tw:gap-0 tw:py-5 tw:shadow-none">
    <CardHeader class="tw:px-5 tw:pb-2">
      <CardTitle class="tw:m-0 tw:text-tpl-list tw:font-bold">公告</CardTitle>
    </CardHeader>
    <CardContent class="tw:px-5">
      <ul class="tw:m-0 tw:flex tw:list-none tw:flex-col tw:divide-y tw:divide-border tw:p-0">
        <li v-for="ann in announcements" :key="ann.id" class="tw:py-3 tw:first:pt-1 tw:last:pb-1">
          <p class="tw:m-0 tw:text-tpl-body tw:font-semibold tw:text-foreground">{{ ann.Title || ann.title || '公告' }}</p>
          <p v-if="ann.Content || ann.content" class="tw:m-0 tw:mt-1 tw:text-tpl-caption tw:text-foreground/85 tw:whitespace-pre-line">
            {{ ann.Content || ann.content }}
          </p>
          <p class="tw:m-0 tw:mt-1 tw:text-tpl-caption tw:text-tpl-secondary">
            {{ ann.campus_name || '全校公告' }}<template v-if="ann.created_at">・{{ String(ann.created_at).substring(0, 10) }}</template>
          </p>
        </li>
      </ul>
    </CardContent>
  </Card>

  <!-- 出缺勤紀錄 + 預設收合的意見箱 -->
  <template v-else-if="section === 'bottom'">
    <Card id="pp-attendance-section" class="tw:gap-0 tw:py-5 tw:shadow-none" aria-labelledby="parent-attendance-title">
      <CardHeader class="tw:px-5 tw:pb-3">
        <CardTitle id="parent-attendance-title" class="tw:m-0 tw:text-tpl-list tw:font-bold">出缺勤紀錄</CardTitle>
      </CardHeader>
      <CardContent class="tw:flex tw:flex-col tw:gap-3 tw:px-5">
        <template v-if="attendanceHistory.length">
          <ul class="tw:m-0 tw:flex tw:list-none tw:flex-col tw:divide-y tw:divide-border tw:p-0">
            <li
              v-for="a in attendanceHistory.slice(0, showAllAttendance ? undefined : 10)"
              :key="a.id"
              class="pp-timeline-item tw:flex tw:items-center tw:justify-between tw:gap-3 tw:py-3 tw:first:pt-1 tw:last:pb-1"
            >
              <div class="tw:min-w-0">
                <p class="tw:m-0 tw:text-tpl-body tw:font-semibold tw:tabular-nums tw:text-foreground">
                  {{ a.date || (a.SignInDT ? String(a.SignInDT).substring(0, 10) : '—') }}
                </p>
                <p v-if="a.time || a.subject || a.teacher_name" class="tw:m-0 tw:mt-0.5 tw:text-tpl-caption tw:text-tpl-secondary">
                  {{ [a.subject, a.time, a.teacher_name].filter(Boolean).join('・') }}
                </p>
              </div>
              <StatusBadge :tone="attendanceTone(a.Status)">{{ lessonStatusLabel(a.Status) }}</StatusBadge>
            </li>
          </ul>
          <button
            v-if="attendanceHistory.length > 10 && !showAllAttendance"
            type="button"
            class="pp-attendance-more tw:inline-flex tw:min-h-11 tw:w-full tw:cursor-pointer tw:items-center tw:justify-center tw:rounded-full tw:border-0 tw:bg-secondary tw:px-4 tw:text-tpl-caption tw:font-semibold tw:text-foreground tw:transition-colors tw:hover:bg-muted"
            @click="emit('show-all-attendance')"
          >顯示更多（共 {{ attendanceHistory.length }} 筆）</button>
        </template>
        <div v-else class="tw:flex tw:flex-col tw:items-center tw:gap-1 tw:py-4 tw:text-center" role="status">
          <p class="tw:m-0 tw:text-tpl-body tw:font-medium tw:text-tpl-secondary">目前無出缺勤記錄</p>
          <p class="tw:m-0 tw:text-tpl-caption tw:text-tpl-secondary">老師完成點名後將自動顯示於此</p>
        </div>
      </CardContent>
    </Card>

    <Card class="tw:gap-0 tw:py-4 tw:shadow-none">
      <CardContent class="tw:px-5">
        <details class="tw:group">
          <summary class="tw:flex tw:min-h-11 tw:cursor-pointer tw:list-none tw:items-center tw:justify-between tw:gap-2">
            <div>
              <p class="tw:m-0 tw:text-tpl-body tw:font-semibold tw:text-foreground">給補習班的建議</p>
              <p class="tw:m-0 tw:text-tpl-caption tw:text-tpl-secondary">對行政、環境或課程安排有想法？點此留言</p>
            </div>
            <ChevronDown class="tw:size-5 tw:shrink-0 tw:text-tpl-secondary tw:transition-transform tw:group-open:rotate-180" aria-hidden="true" />
          </summary>

          <fieldset
            class="tw:m-0 tw:mt-4 tw:flex tw:min-w-0 tw:flex-col tw:gap-3.5 tw:border-0 tw:border-t tw:border-border tw:p-0 tw:pt-4"
            aria-label="填寫建議"
            :disabled="fbSubmitting || fbSwitching"
          >
            <div v-if="fbSuccess" role="status" class="tw:flex tw:items-center tw:gap-2 tw:rounded-2xl tw:bg-[var(--ds-success-wash)] tw:px-4 tw:py-3 tw:text-tpl-caption tw:font-medium tw:text-[var(--ds-success-text)]">
              <CheckCircle2 class="tw:size-5 tw:shrink-0" aria-hidden="true" />
              <span>感謝您的寶貴建議！全真團隊將認真參考。</span>
            </div>

            <template v-else>
              <p id="parent-suggestion-recipient" role="status" class="tw:m-0 tw:[overflow-wrap:anywhere] tw:text-tpl-body tw:font-semibold tw:text-foreground">
                <template v-if="fbSwitching">正在切換學生或分校，請稍候。</template>
                <template v-else>{{ fbStudent?.name || '目前學生' }} · 收件分校 {{ fbStudent?.campus_name || '學生所屬分校' }}</template>
              </p>
              <div>
                <p class="tw:m-0 tw:mb-2 tw:text-tpl-caption tw:font-semibold tw:text-foreground">選擇類型</p>
                <div class="tw:flex tw:flex-wrap tw:gap-2">
                  <button
                    v-for="c in fbCategories"
                    :key="c.key"
                    type="button"
                    class="tw:inline-flex tw:min-h-11 tw:cursor-pointer tw:items-center tw:rounded-full tw:border-0 tw:px-4 tw:text-tpl-caption tw:font-semibold tw:transition-colors"
                    :class="fbCategory === c.key ? 'tw:bg-primary tw:text-primary-foreground' : 'tw:bg-secondary tw:text-foreground'"
                    :disabled="!crossCampusActionsEnabled"
                    :aria-pressed="fbCategory === c.key"
                    @click="emit('update:fbCategory', c.key)"
                  >{{ c.label }}</button>
                </div>
              </div>

              <div>
                <p class="tw:m-0 tw:mb-1.5 tw:text-tpl-caption tw:font-semibold tw:text-foreground">滿意度<span class="tw:ml-1 tw:font-normal tw:text-tpl-secondary">（選填）</span></p>
                <div class="tw:flex tw:items-center tw:gap-1">
                  <button
                    v-for="n in 5"
                    :key="n"
                    type="button"
                    class="tw:inline-flex tw:size-11 tw:cursor-pointer tw:items-center tw:justify-center tw:rounded-full tw:border-0 tw:bg-transparent"
                    :aria-label="`${n} 顆星`"
                    :aria-pressed="fbRating === n ? 'true' : 'false'"
                    :disabled="!crossCampusActionsEnabled"
                    @click="emit('update:fbRating', fbRating === n ? 0 : n)"
                  >
                    <Star
                      class="tw:size-7"
                      :class="n <= fbRating ? 'tw:fill-[var(--ds-warning)] tw:text-[var(--ds-warning)]' : 'tw:text-border'"
                      aria-hidden="true"
                    />
                  </button>
                </div>
              </div>

              <div>
                <p class="tw:m-0 tw:mb-1.5 tw:text-tpl-caption tw:font-semibold tw:text-foreground">您的建議<span class="tw:ml-1 tw:font-normal tw:text-tpl-secondary">（最少 10 字）</span></p>
                <Textarea
                  :model-value="fbContent"
                  maxlength="500"
                  rows="4"
                  class="tw:text-[length:var(--tpl-text-body)]"
                  placeholder="例如：孩子對這學期的數學進步很多，希望繼續加強英文…"
                  aria-label="建議內容"
                  :disabled="!crossCampusActionsEnabled"
                  @update:model-value="(v) => emit('update:fbContent', String(v ?? ''))"
                />
                <p class="tw:m-0 tw:mt-1 tw:text-right tw:text-tpl-caption tw:tabular-nums" :class="fbContent.length >= 480 ? 'tw:text-[var(--ds-danger-text)]' : 'tw:text-tpl-secondary'">
                  {{ fbContent.length }} / 500
                </p>
              </div>

              <p v-if="fbError" class="tw:m-0 tw:text-tpl-caption tw:text-[var(--ds-danger-text)]" role="alert">{{ fbError }}</p>

              <Button
                type="button"
                class="tw:h-12 tw:w-full tw:rounded-full tw:text-[length:var(--tpl-text-body)] tw:font-semibold tw:shadow-none"
                :disabled="!fbCanSubmit || !crossCampusActionsEnabled"
                aria-describedby="parent-suggestion-recipient"
                @click="emit('submit-voice')"
              >
                {{ fbSubmitting ? '送出中…' : '送出建議' }}
              </Button>
              <p v-if="!crossCampusActionsEnabled" class="tw:m-0 tw:text-tpl-caption tw:text-tpl-secondary" role="status">
                目前為跨分校唯讀狀態，意見送出功能暫未開放。
              </p>
            </template>
          </fieldset>
        </details>
      </CardContent>
    </Card>
  </template>
</template>

<style scoped>
.pp-attendance-more:focus-visible {
  outline: 3px solid var(--ds-focus-ring);
  outline-offset: 2px;
}
</style>
