<script setup>
import { BookOpen, ChevronDown, Loader2, MessageSquare } from 'lucide-vue-next';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { onMounted } from 'vue';
import { Button } from '@/components/ui/button';
import { Textarea } from '@/components/ui/textarea';
import { StatusBadge } from '@/components/ui/page';

defineProps({
  allLearningRecords: { type: Array, default: () => [] },
  learningRecordsBySubject: { type: Array, default: () => [] },
  visibleLearningRecordGroups: { type: Array, default: () => [] },
  lrTotal: { type: Number, default: 0 },
  lrHasMore: { type: Boolean, default: false },
  lrLoading: { type: Boolean, default: false },
  lrError: { type: String, default: '' },
  lrSubjectFilter: { type: String, default: '' },
  lrRecordsMissingFeedbackCount: { type: Number, default: 0 },
  expandedRecords: { type: Object, required: true },
  crossCampusActionsEnabled: { type: Boolean, default: true },
  parentFeedbackStarters: { type: Array, default: () => [] },
  feedbackLength: { type: Function, required: true },
  canSubmitFeedback: { type: Function, required: true },
  formatFeedbackTime: { type: Function, required: true },
});

const emit = defineEmits([
  'panel-ready',
  'update:lrSubjectFilter',
  'jump-feedback',
  'toggle-record',
  'feedback-box-open',
  'append-starter',
  'prepare-draft',
  'submit-feedback',
  'load-thread',
  'submit-reply',
  'load-more',
  'goto-schedule',
]);

onMounted(() => emit('panel-ready'));

const perfLabel = (v) => ({ good: '表現優良', average: '表現普通', bad: '需加強' }[v] || v || '');
const hwLabel = (v) => ({ completed: '作業已完成', partial: '作業部分完成', incomplete: '作業未完成', missing: '作業還沒交' }[v] || '');

const recordQuickLine = (record) => [
  record.Performance ? perfLabel(record.Performance) : null,
  record.HomeworkStatus ? hwLabel(record.HomeworkStatus) : null,
  record.teacher_name || null,
].filter(Boolean).join('・');
</script>

<template>
  <Card class="tw:gap-0 tw:py-5 tw:shadow-none" data-guide="parent-learning-card">
    <CardHeader class="tw:flex tw:flex-row tw:flex-wrap tw:items-center tw:justify-between tw:gap-2 tw:px-5 tw:pb-3">
      <div class="tw:flex tw:items-baseline tw:gap-2">
        <CardTitle class="tw:m-0 tw:text-tpl-list tw:font-bold">學習評量</CardTitle>
        <span v-if="lrTotal > 0" class="tw:text-tpl-caption tw:tabular-nums tw:text-tpl-secondary">共 {{ lrTotal }} 筆</span>
      </div>
      <Button
        v-if="allLearningRecords.length && crossCampusActionsEnabled"
        type="button"
        variant="secondary"
        class="pp-lr-engage-jump tw:min-h-11 tw:rounded-full tw:px-3.5 tw:text-[length:var(--tpl-text-caption)] tw:font-semibold tw:shadow-none"
        @click="emit('jump-feedback')"
      >
        <MessageSquare class="tw:mr-1.5 tw:size-4" aria-hidden="true" />
        {{ lrRecordsMissingFeedbackCount > 0 ? `留言給老師（${lrRecordsMissingFeedbackCount}）` : '更新留言' }}
      </Button>
    </CardHeader>

    <CardContent class="tw:flex tw:flex-col tw:gap-4 tw:px-5">
      <!-- 科目篩選 Pills -->
      <div v-if="allLearningRecords.length && learningRecordsBySubject.length > 1" class="tw:flex tw:flex-wrap tw:gap-2">
        <button
          type="button"
          class="tw:inline-flex tw:min-h-11 tw:cursor-pointer tw:items-center tw:rounded-full tw:border-0 tw:px-4 tw:text-tpl-caption tw:font-semibold tw:transition-colors tw:focus-visible:outline-none tw:focus-visible:ring-3 tw:focus-visible:ring-ring/50"
          :class="!lrSubjectFilter ? 'tw:bg-primary tw:text-primary-foreground' : 'tw:bg-secondary tw:text-foreground tw:hover:bg-muted'"
          @click="emit('update:lrSubjectFilter', '')"
        >全部</button>
        <button
          v-for="[subj] in learningRecordsBySubject"
          :key="'chip-' + subj"
          type="button"
          class="tw:inline-flex tw:min-h-11 tw:cursor-pointer tw:items-center tw:rounded-full tw:border-0 tw:px-4 tw:text-tpl-caption tw:font-semibold tw:transition-colors tw:focus-visible:outline-none tw:focus-visible:ring-3 tw:focus-visible:ring-ring/50"
          :class="lrSubjectFilter === subj ? 'tw:bg-primary tw:text-primary-foreground' : 'tw:bg-secondary tw:text-foreground tw:hover:bg-muted'"
          @click="emit('update:lrSubjectFilter', subj)"
        >{{ subj }}</button>
      </div>

      <!-- 依科目分組的乾淨列表 -->
      <template v-if="allLearningRecords.length">
        <section v-for="[lrSubject, lrGroup] in visibleLearningRecordGroups" :key="'grp-' + lrSubject" class="tw:flex tw:flex-col">
          <h4 class="pp-lr-subject-heading tw:m-0 tw:pb-1 tw:text-tpl-caption tw:font-semibold tw:text-tpl-secondary">
            {{ lrSubject }}
          </h4>
          <div class="tw:flex tw:flex-col tw:divide-y tw:divide-border">
            <article
              v-for="record in lrGroup"
              :key="record.id ?? record.ID"
              class="pp-report tw:py-3.5 tw:first:pt-1 tw:last:pb-1"
            >
              <div class="tw:flex tw:cursor-pointer tw:items-start tw:justify-between tw:gap-3" @click="emit('toggle-record', record.id ?? record.ID)">
                <div class="tw:min-w-0 tw:flex-1">
                  <div class="tw:flex tw:flex-wrap tw:items-center tw:gap-2">
                    <span class="tw:text-tpl-body tw:font-bold tw:text-foreground">{{ record.Subject || '課程' }}</span>
                    <span v-if="record.session_number" class="tw:text-tpl-caption tw:tabular-nums tw:text-tpl-secondary">第 {{ record.session_number }} 堂</span>
                    <StatusBadge :tone="record.parent_feedback ? 'success' : 'neutral'">
                      {{ record.parent_feedback ? '已回饋' : '可留言' }}
                    </StatusBadge>
                  </div>
                  <p class="tw:m-0 tw:mt-1 tw:text-tpl-caption tw:tabular-nums tw:text-tpl-secondary">
                    {{ record.SessionDate }}<template v-if="record.StartTime">・{{ record.StartTime?.substring(0, 5) }}–{{ record.EndTime?.substring(0, 5) }}</template><template v-if="record.campus_name">・{{ record.campus_name }}</template>
                  </p>
                  <p v-if="recordQuickLine(record)" class="tw:m-0 tw:mt-0.5 tw:text-tpl-caption tw:text-tpl-secondary">
                    {{ recordQuickLine(record) }}
                  </p>
                </div>

                <div class="tw:flex tw:shrink-0 tw:items-center tw:gap-2">
                  <div v-if="record.QuizScore != null && record.QuizScore !== ''" class="tw:text-right">
                    <span class="tw:text-tpl-list tw:font-bold tw:tabular-nums tw:text-foreground">{{ record.QuizScore }}</span>
                    <span class="tw:ml-0.5 tw:text-tpl-caption tw:text-tpl-secondary">分</span>
                  </div>
                  <button
                    type="button"
                    class="pp-expand-icon tw:inline-flex tw:size-11 tw:shrink-0 tw:cursor-pointer tw:items-center tw:justify-center tw:rounded-full tw:border-0 tw:bg-transparent tw:text-tpl-secondary tw:transition-transform tw:hover:bg-muted tw:focus-visible:outline-none tw:focus-visible:ring-3 tw:focus-visible:ring-ring/50"
                    :class="{ 'tw:rotate-180': expandedRecords.has(record.id ?? record.ID) }"
                    :aria-expanded="expandedRecords.has(record.id ?? record.ID) ? 'true' : 'false'"
                    :aria-label="expandedRecords.has(record.id ?? record.ID) ? '收合學習評量' : '展開學習評量'"
                    @click.stop="emit('toggle-record', record.id ?? record.ID)"
                  >
                    <ChevronDown class="tw:size-5" aria-hidden="true" />
                  </button>
                </div>
              </div>

              <!-- 展開詳情與雙向留言 -->
              <div v-if="expandedRecords.has(record.id ?? record.ID)" class="tw:mt-3 tw:flex tw:flex-col tw:gap-3 tw:rounded-2xl tw:bg-muted/60 tw:p-4">
                <div v-if="record.Progress || record.Content" class="tw:flex tw:flex-col tw:gap-0.5">
                  <span class="tw:text-tpl-caption tw:font-semibold tw:text-tpl-secondary">授課進度</span>
                  <p class="tw:m-0 tw:text-tpl-body tw:text-foreground tw:whitespace-pre-line">{{ record.Progress || record.Content }}</p>
                </div>
                <div v-if="record.NextHomework" class="tw:flex tw:flex-col tw:gap-0.5">
                  <span class="tw:text-tpl-caption tw:font-semibold tw:text-tpl-secondary">本次作業</span>
                  <p class="tw:m-0 tw:text-tpl-body tw:text-foreground tw:whitespace-pre-line">{{ record.NextHomework }}</p>
                </div>
                <div v-if="record.NextWeekTestScope" class="tw:flex tw:flex-col tw:gap-0.5">
                  <span class="tw:text-tpl-caption tw:font-semibold tw:text-tpl-secondary">下次週考範圍</span>
                  <p class="tw:m-0 tw:text-tpl-body tw:text-foreground tw:whitespace-pre-line">{{ record.NextWeekTestScope }}</p>
                </div>
                <div v-if="record.Comment" class="tw:flex tw:flex-col tw:gap-0.5">
                  <span class="tw:text-tpl-caption tw:font-semibold tw:text-tpl-secondary">老師的話</span>
                  <p class="tw:m-0 tw:text-tpl-body tw:text-foreground tw:whitespace-pre-line">{{ record.Comment }}</p>
                </div>

                <!-- 給老師的回饋 -->
                <div :id="'pp-fb-' + (record.id ?? record.ID)" class="pp-feedback-box tw:flex tw:flex-col tw:gap-2.5 tw:border-t tw:border-border tw:pt-3" @click.stop="emit('feedback-box-open', record)">
                  <div class="tw:flex tw:items-center tw:justify-between tw:gap-2">
                    <span class="tw:text-tpl-caption tw:font-semibold tw:text-foreground">給老師的回饋</span>
                    <StatusBadge v-if="record.parent_feedback?.has_unread_reply" tone="warning">老師回覆了</StatusBadge>
                  </div>
                  <p class="tw:m-0 tw:text-tpl-caption tw:text-tpl-secondary">
                    {{ record.parent_feedback ? '已送出給老師與主任查看。' : '有想補充給老師的嗎？可留下問題、觀察或鼓勵。' }}
                  </p>
                  <div v-if="crossCampusActionsEnabled" class="tw:flex tw:flex-wrap tw:gap-1.5" role="group" aria-label="快速帶入開頭">
                    <button
                      v-for="(line, idx) in parentFeedbackStarters"
                      :key="'pfs-' + idx"
                      type="button"
                      class="tw:min-h-11 tw:cursor-pointer tw:rounded-full tw:border tw:border-border tw:bg-card tw:px-3.5 tw:text-tpl-caption tw:text-foreground tw:hover:bg-secondary"
                      @click.stop="emit('append-starter', record, line)"
                    >{{ line }}</button>
                  </div>
                  <Textarea
                    :id="'pp-fb-ta-' + (record.id ?? record.ID)"
                    v-model="record._feedbackDraft"
                    class="tw:bg-card tw:text-[length:var(--tpl-text-body)]"
                    :disabled="!crossCampusActionsEnabled"
                    maxlength="500"
                    rows="3"
                    aria-label="給老師的回饋"
                    :placeholder="record.parent_feedback?.content || '例如：孩子回家說這個單元還不太熟，想請老師下次協助加強。'"
                    @focus="emit('prepare-draft', record)"
                  />
                  <div class="tw:flex tw:items-center tw:justify-between tw:gap-2">
                    <span class="tw:text-tpl-caption tw:tabular-nums" :class="feedbackLength(record) >= 480 ? 'tw:text-[var(--ds-danger-text)]' : 'tw:text-tpl-secondary'">
                      {{ feedbackLength(record) }} / 500
                    </span>
                    <Button
                      type="button"
                      class="tw:min-h-11 tw:rounded-full tw:px-5 tw:text-[length:var(--tpl-text-caption)] tw:font-semibold tw:shadow-none"
                      :disabled="record._feedbackSaving || !canSubmitFeedback(record)"
                      @click="emit('submit-feedback', record)"
                    >
                      {{ record._feedbackSaving ? '送出中…' : (record.parent_feedback ? '更新回饋' : '送出回饋') }}
                    </Button>
                  </div>
                  <p v-if="record._feedbackError" class="tw:m-0 tw:text-tpl-caption tw:text-[var(--ds-danger-text)]" role="alert">{{ record._feedbackError }}</p>
                  <p v-if="record.parent_feedback?.updated_at" class="tw:m-0 tw:text-tpl-caption tw:text-tpl-secondary">
                    上次更新：{{ formatFeedbackTime(record.parent_feedback.updated_at) }}
                  </p>

                  <!-- 雙向對話串 -->
                  <div v-if="record.parent_feedback?.replies?.length" class="tw:mt-1 tw:flex tw:flex-col tw:gap-2 tw:border-t tw:border-border tw:pt-3">
                    <span class="tw:text-tpl-caption tw:font-semibold tw:text-tpl-secondary">對話紀錄</span>
                    <div
                      v-for="rep in record.parent_feedback.replies"
                      :key="'pfr-' + rep.id"
                      class="tw:rounded-2xl tw:px-3.5 tw:py-2.5"
                      :class="rep.author_role === 'parent' ? 'tw:ml-6 tw:bg-primary tw:text-primary-foreground' : 'tw:mr-6 tw:bg-card tw:text-foreground'"
                    >
                      <p class="tw:m-0 tw:text-tpl-caption tw:opacity-75">
                        {{ rep.author_role === 'parent' ? '我（家長）' : (rep.author_name || (rep.author_role === 'director' ? '主任' : '老師')) }}・{{ formatFeedbackTime(rep.created_at) }}
                      </p>
                      <p class="tw:m-0 tw:mt-1 tw:text-tpl-body tw:whitespace-pre-line">{{ rep.content }}</p>
                    </div>
                  </div>

                  <p v-if="record._threadError" class="tw:m-0 tw:flex tw:items-center tw:gap-2 tw:text-tpl-caption tw:text-[var(--ds-danger-text)]" role="alert">
                    <span>{{ record._threadError }}</span>
                    <Button type="button" variant="outline" size="sm" @click.stop="emit('load-thread', record)">重試載入對話</Button>
                  </p>

                  <div v-if="record.parent_feedback" class="tw:flex tw:flex-col tw:gap-2 tw:pt-1">
                    <Textarea
                      v-model="record._replyDraft"
                      class="tw:bg-card tw:text-[length:var(--tpl-text-body)]"
                      maxlength="500"
                      rows="2"
                      aria-label="回覆老師"
                      placeholder="想再回覆老師嗎？例如：謝謝老師，孩子這週有按進度複習。"
                      @click.stop
                    />
                    <div class="tw:flex tw:items-center tw:justify-between tw:gap-2">
                      <span class="tw:text-tpl-caption tw:tabular-nums" :class="(record._replyDraft || '').length >= 480 ? 'tw:text-[var(--ds-danger-text)]' : 'tw:text-tpl-secondary'">
                        {{ (record._replyDraft || '').length }} / 500
                      </span>
                      <Button
                        type="button"
                        class="tw:min-h-11 tw:rounded-full tw:px-5 tw:text-[length:var(--tpl-text-caption)] tw:font-semibold tw:shadow-none"
                        :disabled="!crossCampusActionsEnabled || record._replySaving || !(record._replyDraft || '').trim()"
                        @click.stop="emit('submit-reply', record)"
                      >
                        {{ record._replySaving ? '送出中…' : '回覆老師' }}
                      </Button>
                    </div>
                    <p v-if="record._replyError" class="tw:m-0 tw:text-tpl-caption tw:text-[var(--ds-danger-text)]" role="alert">{{ record._replyError }}</p>
                    <p v-if="record._replyRefreshError" class="tw:m-0 tw:flex tw:items-center tw:gap-2 tw:text-tpl-caption tw:text-[var(--ds-danger-text)]" role="alert">
                      <span>{{ record._replyRefreshError }}</span>
                      <Button type="button" variant="outline" size="sm" @click.stop="emit('load-thread', record)">重試載入對話</Button>
                    </p>
                  </div>
                </div>
              </div>
            </article>
          </div>
        </section>
      </template>

      <p v-if="lrError" id="parent-records-error" role="alert"
        class="tw:m-0 tw:rounded-xl tw:bg-[var(--ds-danger-wash)] tw:px-4 tw:py-2.5 tw:text-tpl-caption tw:text-[var(--ds-danger-text)]">
        {{ lrError }}
      </p>
      <Button
        v-if="lrHasMore || lrError"
        type="button"
        variant="secondary"
        class="tw:min-h-11 tw:w-full tw:rounded-full tw:text-[length:var(--tpl-text-caption)] tw:font-semibold tw:shadow-none"
        :aria-describedby="lrError ? 'parent-records-error' : undefined"
        :disabled="lrLoading"
        @click="emit('load-more')"
      >
        <Loader2 v-if="lrLoading" class="tw:mr-1.5 tw:size-4 tw:animate-spin tw:motion-reduce:animate-none" aria-hidden="true" />
        <template v-if="lrLoading">載入中…</template>
        <template v-else-if="lrError">重試載入</template>
        <template v-else>載入更多（已顯示 {{ allLearningRecords.length }} / {{ lrTotal }} 筆）</template>
      </Button>

      <div
        v-if="!lrError && !allLearningRecords.length"
        class="tw:flex tw:flex-col tw:items-center tw:gap-2 tw:py-6 tw:text-center"
        role="status"
        data-guide="parent-learning-empty"
      >
        <BookOpen class="tw:size-8 tw:text-tpl-secondary" aria-hidden="true" />
        <p class="tw:m-0 tw:text-tpl-body tw:font-semibold tw:text-foreground">目前沒有已核准的學習評量</p>
        <p class="tw:m-0 tw:text-tpl-caption tw:text-tpl-secondary">老師完成複核後，這裡會顯示每堂課的進度、作業與建議。</p>
        <Button
          type="button"
          variant="secondary"
          class="tw:mt-2 tw:min-h-11 tw:rounded-full tw:px-5 tw:text-[length:var(--tpl-text-caption)] tw:shadow-none"
          @click="emit('goto-schedule')"
        >查看課表</Button>
      </div>
    </CardContent>
  </Card>
</template>
