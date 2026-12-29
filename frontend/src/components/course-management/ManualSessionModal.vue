<template>
  <PackageBatchDialog v-if="show && batchOpen && batchPackage"
    :key="course.id" :plan="batchPackage" :course-id="Number(course.id)" :first-date="form.session_date"
    @back="batchOpen = false" @booked="$emit('booked', $event)" />
  <div v-else-if="show" class="modal-overlay" @click.self="submitting || $emit('close')">
    <div class="modal course-modal manual-session-modal" role="dialog" aria-modal="true" aria-label="排課">
      <h3 class="modal-title">排課</h3>
      <Button v-if="batchPackage" type="button" variant="outline" class="tw:my-2 tw:min-h-11 tw:w-full" :disabled="submitting" @click="batchOpen = true">
        批次排課
      </Button>
      <Button v-else-if="batchFailed" type="button" variant="outline" class="tw:my-2 tw:min-h-11" @click="batchRetry++">
        重新載入批次排課
      </Button>
      <p v-else-if="isMonthly" class="modal-desc">月結按實際上課計費。</p>

      <section v-if="isMonthly" class="manual-session-history" aria-label="過去課堂處理">
        <p>這裡只新增尚未結束的課。<template v-if="canBackfill">已經上過、系統裡沒有這一堂：按「補登」。</template>已取消的課：先查看原堂次，從原紀錄復原。</p>
        <button v-if="canBackfill" type="button" class="ghost small" data-testid="manual-session-backfill" :disabled="submitting" @click="$emit('backfill')">補登</button>
        <button type="button" class="ghost small" data-testid="manual-session-history" :disabled="submitting" @click="$emit('view-history')">查看過去及已取消的課</button>
      </section>

      <div class="manual-session-grid">
        <label class="form-group">
          <span>上課日期</span>
          <input ref="dateInput" v-model="form.session_date" type="date" :min="today" :disabled="submitting" @change="$emit('check')" />
        </label>
        <label class="form-group">
          <span>開始時間</span>
          <input v-model="form.start_time" type="time" step="1800" :disabled="submitting" @change="$emit('check')" />
        </label>
      </div>

      <div v-if="checking" class="manual-session-state" role="status" aria-live="polite">檢查額度與衝堂中…</div>
      <div v-else-if="result" class="manual-session-result" :class="[result.can_add ? 'ok' : 'error', { 'package-review': advice }]" role="status" aria-live="polite">
        <strong>{{ advice?.headline || (result.can_add ? '可以預約' : (result.message || '無法預約')) }}</strong>
        <span>
          預計時段 {{ result.start_time }}–{{ result.end_time }}（{{ result.duration_minutes }} 分鐘）
          <template v-if="isMonthly">；月結會依實際上課計費</template>
          <template v-else-if="!replacedLesson">；可預約額度 {{ result.available_sessions ?? 0 }} 堂</template>
        </span>
        <span v-if="advice?.next">{{ advice.next }}</span>
        <div v-if="advice?.review && sharedLessons.length" class="shared-lessons">
          <span v-if="lookupState === 'loading'">正在查詢共用科目…</span>
          <span v-else-if="lookupState === 'failed'">其他科目暫時無法載入，請按「重新檢查」。</span>
          <button v-for="lesson in sharedLessons" :key="lesson.courseId"
            type="button" class="ghost" data-testid="review-shared-lesson" :disabled="submitting"
            @click="$emit('review-shared', lesson.courseId)">
            查看{{ lesson.subject }}堂次
            <span v-if="lesson.date">{{ lesson.date }} {{ lesson.time }}</span>
          </button>
        </div>
        <span v-else-if="advice?.review">目前查不到可查看的課程，請重新整理。</span>
        <span v-if="!advice && result.renewal_warning" class="manual-session-warning">⚠️ {{ result.renewal_message }}</span>
        <span v-if="replacedLesson" class="manual-session-warning">堂數已排滿，這堂會換掉最遠的一堂：{{ replacedLesson }}</span>
        <template v-if="result.conflict_detail">
          <span v-if="!blockers.length">衝堂詳情：{{ result.conflict_detail.message || result.conflict_detail.type || '已有其他排課' }}</span>
          <ul v-else class="manual-session-blockers" aria-label="衝堂的課">
            <li v-for="b in blockers" :key="`${b.source}-${b.source_id}`">
              {{ scheduleBlockerLabel(b, form.session_date) }}
              <button v-if="b.course_id" type="button" class="ghost small manual-session-open-blocker" @click="$emit('open-course', b)">打開那堂課</button>
            </li>
          </ul>
          <button type="button" class="ghost small manual-session-change-slot" @click="focusDate">換一個時段</button>
        </template>
        <button v-if="!result.can_add" type="button" class="manual-session-retry ghost" @click="$emit('check')">重新檢查</button>
      </div>

      <button
        v-if="isMonthly && ['monthly_date_range_required', 'MONTHLY_DATE_RANGE_REQUIRED'].includes(result?.error_code)"
        type="button"
        class="ghost small manual-session-edit-course"
        @click="$emit('edit-course')"
      >先設定月結結束日</button>

      <section v-if="isMonthly && result?.next_period" class="manual-session-next-period" aria-label="下一期排課">
        <p>舊期到期日 {{ result.next_period.source_end }}。此堂須使用涵蓋 {{ form.session_date }} 的合約。</p>
        <button v-for="candidate in result.next_period.candidates" :key="candidate.id" type="button" class="ghost small"
          :disabled="submitting || checking" @click="$emit('next-period', candidate.id)">選用 {{ candidate.start_date }} ～ {{ candidate.end_date }} 合約</button>
        <button v-if="!result.next_period.candidates?.length" type="button" class="primary small"
          :disabled="submitting || checking" @click="$emit('next-period', null)">預覽建立下一期未繳費合約</button>
        <p>會先核對合約及衝堂，再由您確認新增這一堂。</p>
      </section>

      <div class="actions">
        <button type="button" class="ghost" :disabled="submitting" @click="$emit('close')">取消</button>
        <AtSubmitButton shape="rect" :pending="submitting" :disabled="checking || !result?.can_add" pending-text="建立中…" @click="$emit('submit')">
          建立這一堂
        </AtSubmitButton>
      </div>
    </div>
  </div>
</template>

<script setup>
import AtSubmitButton from '../design-system/AtSubmitButton.vue';
import { computed, defineAsyncComponent, ref, watch } from 'vue';
import { Button } from '../ui/button';
import { getPackage } from '../../lib/coursePackagesApi.js';
import { packageBookingAdvice } from '../../lib/sharedBookingReview.js';
import { scheduleBlockerLabel, uniqueScheduleBlockers } from '../../lib/scheduleDisplay.js';

const PackageBatchDialog = defineAsyncComponent(() => import('./PackageBatchDialog.vue'));
const props = defineProps({
  show: Boolean,
  course: { type: Object, default: null },
  form: { type: Object, required: true },
  result: { type: Object, default: null },
  checking: Boolean,
  submitting: Boolean,
  isMonthly: Boolean,
  sharedLessons: { type: Array, default: () => [] },
  lookupState: { type: String, default: '' },
  canBackfill: { type: Boolean, default: true }, // off for a paused or closed course
  today: { type: String, required: true },
});
defineEmits(['close', 'check', 'submit', 'edit-course', 'next-period', 'open-course', 'review-shared', 'view-history', 'backfill', 'booked']);
const advice = computed(() => props.isMonthly ? null : packageBookingAdvice(props.result));
const replacedLesson = computed(() => props.result?.can_add ? props.result.gives_up : null);
const batchOpen = ref(false);
const batchPackage = ref(null);
const batchRetry = ref(0);
const batchFailed = ref(false);
watch(() => [props.show, props.course, props.isMonthly, batchRetry.value], async ([show, course, monthly], _, onCleanup) => {
  batchOpen.value = false;
  batchPackage.value = null;
  batchFailed.value = false;
  const id = Number(course?.PackageID ?? course?.package_id);
  if (!show || monthly || !(id > 0) || course.scheduling_policy !== 'manual_occurrence' || Number(course.Stop)) return;
  let active = true;
  onCleanup(() => { active = false; });
  const pkg = await getPackage(id).catch(() => null);
  if (active && !pkg) batchFailed.value = true;
  if (active && Number(pkg?.id) === id && pkg.manual_batch_limit > 0
    && pkg.members?.some(m => Number(m.student_class_id) === Number(course.id) && !Number(m.stop) && m.scheduling_policy === 'manual_occurrence')) {
    batchPackage.value = pkg;
  }
}, { immediate: true });
const dateInput = ref(null);
// Who holds the slot: overlap_details from the server's schedule conflicts, de-duplicated.
const blockers = computed(() => uniqueScheduleBlockers(props.result?.conflicts));
const focusDate = () => dateInput.value?.focus();
</script>

<style scoped>
.manual-session-modal { max-width: 460px; max-height: 90dvh; overflow-y: auto; }
.manual-session-result.error.package-review { color: var(--ds-text-primary); line-height: 1.55; }
.package-review strong { color: var(--ds-danger-text); }
.package-review .manual-session-retry { min-height: 44px; }
.shared-lessons { min-width: 0; margin-top: 6px; display: grid; gap: 6px; color: var(--ds-text-secondary); }
.shared-lessons button { background: var(--ds-surface); min-width: 0; display: flex; justify-content: space-between; flex-wrap: wrap; align-items: center; gap: 4px; min-height: 44px; overflow-wrap: anywhere; white-space: normal; }
.shared-lessons button span { font-variant-numeric: tabular-nums; }
@media (max-width: 420px) { .manual-session-modal .manual-session-grid { grid-template-columns: minmax(0, 1fr); } }
.manual-session-grid { display: grid; grid-template-columns: 1fr 1fr; gap: 12px; }
.manual-session-grid .form-group { display: flex; flex-direction: column; gap: 6px; }
.manual-session-grid span { font-size: .86rem; font-weight: 600; color: var(--ds-text-secondary); }
.manual-session-state, .manual-session-result { margin-top: 14px; padding: 12px; border-radius: 10px; display: grid; gap: 4px; font-size: .88rem; }
.manual-session-result.ok { background: var(--ds-success-wash); color: var(--ds-success); }
.manual-session-result.error { background: var(--ds-danger-wash); color: var(--ds-danger); }
.manual-session-blockers { margin: 0; padding-left: 18px; overflow-wrap: anywhere; }
.manual-session-warning { color: var(--ds-warning); font-weight: 600; line-height: 1.5; }
.manual-session-retry { justify-self: start; margin-top: 4px; }
.manual-session-next-period, .manual-session-history { margin-top: 14px; display: grid; gap: 8px; font-size: .88rem; }
.manual-session-next-period p, .manual-session-history p { margin: 0; color: var(--ds-text-secondary); }
.manual-session-history button { min-height: 44px; }
.manual-session-edit-course { margin-top: 10px; width: 100%; }
@media (max-width: 560px) { .manual-session-grid { grid-template-columns: 1fr; } }
</style>
