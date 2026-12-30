<template>
  <div class="course-form-wrapper">
    <p v-if="contextTitle" class="edit-context-title">{{ contextTitle }}</p>

    <div v-if="packageInfo && !scheduleOnly" class="package-info-banner">
      <span class="package-info-icon">📦</span>
      <div>
        <strong>{{ packageInfo.name || '共用方案' }}</strong>
        <span class="package-info-pool">方案池剩餘 {{ packageInfo.remaining_sessions ?? 0 }} / {{ packageInfo.total_sessions ?? 0 }} 堂</span>
        <span v-if="packageInfo.renewal_warning" class="package-info-warning" role="alert">
          ⚠️ {{ packageInfo.renewal_message || `未來預排超過剩餘 ${packageInfo.overage_sessions ?? 0} 堂，請安排續課` }}
        </span>
      </div>
    </div>

    <div v-if="!scheduleOnly && editability?.reasons?.length" class="editability-banner" role="status">
      <strong>一般欄位仍可編輯</strong>
      <p>堂數、收款與對帳資料請依上方分流處理，避免直接改寫已發生的紀錄。</p>
    </div>

    <div v-if="scopeWarning" class="scope-warning-banner">
      ⚠️ {{ scopeWarning }}（仍可儲存）
    </div>

    <p v-if="scheduleOnly" class="field-hint field-hint--info" data-testid="course-schedule-only">只修改之後的固定上課日與開始時間；每堂時長、總堂數、費用與收款資料沿用原設定，已點名／已核准的紀錄保留。</p>

    <!-- Section 1: 基本資料 -->
    <section v-if="!scheduleOnly" class="form-section">
      <h4 class="form-section-title">基本資料</h4>
      <div class="form-section-grid">
        <div class="form-group" :class="{ 'field-has-error': fieldErrors.subject }">
          <label>科目 <span class="required-star">*</span></label>
          <select aria-label="科目" v-model="form.subject">
            <option v-for="s in subjects" :key="s.value" :value="s.value">{{ s.label }}</option>
          </select>
          <span v-if="fieldErrors.subject" class="field-error">{{ fieldErrors.subject }}</span>
        </div>

        <div class="form-group" :class="{ 'field-has-error': fieldErrors.teacher_id || fieldErrors.teacher_effective_date }">
          <label>老師 <span class="required-star">*</span></label>
          <select aria-label="老師" v-model="form.teacher_id">
            <option value="">請選擇</option>
            <option v-for="t in teachers" :key="t.id" :value="t.id">{{ t.username }}</option>
          </select>
          <span v-if="fieldErrors.teacher_id" class="field-error">{{ fieldErrors.teacher_id }}</span>
          <label v-if="teacherChanged" class="teacher-effective-date">
            新老師從哪天開始教
            <input
              v-model="form.teacher_effective_date"
              type="date"
              data-testid="teacher-effective-date"
              :max="ymdInTaipei()"
              :aria-invalid="!!fieldErrors.teacher_effective_date"
              :aria-describedby="`${fieldId}-effective-hint`"
            />
          </label>
          <div v-if="teacherChanged" :id="`${fieldId}-effective-hint`" class="field-hint">
            <span v-if="fieldErrors.teacher_effective_date" class="field-error" role="alert">{{ fieldErrors.teacher_effective_date }}</span>
            <span v-else>可選今天或更早的日期，留空從今天開始。生效日前的堂次保留原老師。</span>
            若要更換未來某一堂的老師，請到該堂選「調課或換老師」。舊版請選「代課」。
          </div>
          <div v-if="form.teacher_id" class="teacher-schedule-hint">
            <span v-if="teacherScheduleLoading" class="teacher-schedule-meta">載入排課中…</span>
            <template v-else-if="teacherSchedule.length">
              <span class="teacher-schedule-meta">近兩週排課：</span>
              <span v-for="s in teacherScheduleDisplay" :key="s.key" class="teacher-busy-chip">{{ s.label }}</span>
            </template>
            <span v-else class="teacher-schedule-meta teacher-schedule-empty">近兩週無排課</span>
          </div>
          <p v-if="teacherChanged" class="field-hint field-hint--warning">
            已更換正班老師；儲存後未來未上堂次會改由新老師負責，已點名／已核准歷史堂次不改。
          </p>
        </div>

        <div class="form-group">
          <label>開課日</label>
          <input aria-label="開課日" v-model="form.first_class_date" type="date" />
        </div>

        <div class="form-group">
          <label>類型</label>
          <select aria-label="類型" v-model="form.class_type">
            <option value="one_on_one">一對一</option>
            <option value="one_on_two">一對二</option>
            <option value="one_on_three">一對三</option>
            <option value="tutoring">輔導</option>
            <option value="trial">試聽</option>
          </select>
        </div>

        <div v-if="form.class_type === 'trial'" class="form-group">
          <label for="cef-trial-target">試聽班型</label>
          <select id="cef-trial-target" v-model="form.trial_target_class_type">
            <option :value="null">未指定（每時段最多 1 位試聽）</option>
            <option v-for="opt in TRIAL_TARGET_CLASS_TYPE_OPTIONS" :key="opt.value" :value="opt.value">{{ opt.label }}</option>
          </select>
        </div>

        <div v-if="teachingCampusOptions.length > 1" class="form-group span-full">
          <label for="cef-teaching-campus">上課分校</label>
          <select
            id="cef-teaching-campus"
            v-model="form.teaching_campus_id"
            aria-label="上課分校"
            data-testid="teaching-campus-select"
            :disabled="teachingCampusLoading"
          >
            <option v-for="opt in teachingCampusOptions" :key="String(opt.id)" :value="opt.id">{{ opt.name }}</option>
          </select>
          <span class="field-hint field-hint--info">
            {{ teachingCampusLoading ? '載入合作分校老師與教室中…' : '學費與帳單仍留在原報名分校；排課、老師、教室、刷卡與兼職薪資會依上課分校計算。' }}
          </span>
        </div>

        <div class="form-group span-full">
          <label>教室</label>
          <select v-model="form.room_id" aria-label="教室">
            <option :value="null">請選擇教室</option>
            <option v-for="r in rooms" :key="r.id" :value="r.id">{{ r.name }}{{ r.memo ? ' — ' + r.memo : '' }}</option>
          </select>
        </div>
      </div>
    </section>

    <!-- Section 2: 費用與繳費 -->
    <section v-if="!scheduleOnly" class="form-section">
      <h4 class="form-section-title">費用與繳費</h4>
      <p v-if="form.class_type === 'tutoring'" class="field-hint field-hint--info">參考單價供既有課務與核薪使用，不是向學生收費。延續下一期請用「延續輔導課（不收費）」。</p>
      <div class="form-section-grid">
        <div class="form-group">
          <label>計費方式</label>
          <div class="rate-unit-toggle">
            <button
              type="button"
              class="rate-unit-btn"
              :class="{ active: effectiveRateUnit === 'session' }"
              :aria-pressed="effectiveRateUnit === 'session'"
              @click="form.rate_unit = 'session'"
              :disabled="hasPerDayDuration"
            >
              <Check v-if="effectiveRateUnit === 'session'" class="rate-unit-check" aria-hidden="true" />按堂計費
            </button>
            <button
              type="button"
              class="rate-unit-btn"
              :class="{ active: effectiveRateUnit === 'hour' }"
              :aria-pressed="effectiveRateUnit === 'hour'"
              @click="form.rate_unit = 'hour'"
            >
              <Check v-if="effectiveRateUnit === 'hour'" class="rate-unit-check" aria-hidden="true" />按時計費
            </button>
          </div>
          <span v-if="hasPerDayDuration" class="rate-unit-hint">不同時段時長不一，自動切換為按時計費</span>
        </div>

        <div class="form-group">
          <label :for="`${fieldId}-rate`">{{ form.class_type === 'tutoring' ? '課務與核薪參考單價（元）' : effectiveRateUnit === 'hour' ? '每小時費用（元）' : '單堂費用（元）' }}</label>
          <input :id="`${fieldId}-rate`" v-model.number="form.rate_per_30min" type="number" min="0" step="1" placeholder="1500" />
        </div>

        <div class="form-group">
          <label>每堂時數</label>
          <select aria-label="每堂時數" v-model.number="form.duration_hours">
            <option :value="1">1 小時</option>
            <option :value="1.5">1.5 小時</option>
            <option :value="2">2 小時</option>
            <option :value="2.5">2.5 小時</option>
            <option :value="3">3 小時</option>
          </select>
        </div>

        <div class="form-group">
          <label>{{ form.class_type === 'tutoring' ? '課程期間計算方式' : '繳費方式' }}</label>
          <select v-model="form.payment_type" aria-label="繳費方式">
            <option value="session">堂數制</option>
            <option value="monthly">月結</option>
          </select>
        </div>

        <div class="form-group">
          <label>排課方式</label>
          <select aria-label="排課方式" v-model="form.scheduling_policy">
            <option value="auto_recurrence">自動固定排課</option>
            <option value="manual_occurrence">逐堂手動排課</option>
          </select>
          <span v-if="form.scheduling_policy === 'manual_occurrence'" class="field-hint field-hint--info">
            既有堂次會保留；之後每次只新增一堂，取消／請假後不會自動補尾堂。
          </span>
        </div>

        <div v-if="form.payment_type === 'session'" class="form-group">
          <label :for="`${fieldId}-sessions`">{{ packageInfo ? '方案共用總堂數' : '購買堂數' }}</label>
          <input
            v-if="packageInfo"
            :id="`${fieldId}-sessions`"
            :value="packageInfo.total_sessions ?? form.sessions_purchased"
            type="number"
            disabled
          />
          <input
            v-else
            :id="`${fieldId}-sessions`"
            v-model.number="form.sessions_purchased"
            type="number"
            min="0"
            placeholder="8"
            :disabled="lockedFields.has('sessions_purchased')"
          />
          <button v-if="adjustLessons && !packageInfo && lockedFields.has('sessions_purchased')" type="button" class="ghost small tw:min-h-11" data-testid="adjust-lessons" @click="adjustLessons()">加減堂數</button>
          <span v-else-if="!packageInfo && lockedFields.has('sessions_purchased')" class="field-hint field-hint--warning">堂數請到「合約／堂次調整」加減。</span>
        </div>

        <template v-if="form.payment_type === 'monthly'">
          <div class="form-group">
            <label>結束日 *</label>
            <input aria-label="結束日" v-model="form.end_date" type="date" :min="form.first_class_date || undefined" />
            <span v-if="fieldErrors.end_date" class="field-error">{{ fieldErrors.end_date }}</span>
          </div>
          <div class="form-group" :class="{ 'field-has-warning': fieldWarnings.settlement_day }">
            <label>每月結算日</label>
            <select aria-label="每月結算日" v-model.number="form.settlement_day">
              <option :value="null">請選擇</option>
              <option v-for="d in settlementDayOptions" :key="d" :value="d">每月 {{ d }} 號</option>
            </select>
            <span v-if="fieldWarnings.settlement_day" class="field-warning">{{ fieldWarnings.settlement_day }}</span>
          </div>
          <div class="form-group">
            <label>本月規劃堂數</label>
            <template v-if="monthlyPlan && form.scheduling_policy !== 'manual_occurrence'">
              <span class="field-hint field-hint--info monthly-plan-count">{{ monthlyPlan.month }} 固定時段估計 {{ monthlyPlan.count }} 堂</span>
              <span class="field-hint">此為規劃估計；實際收費依確認已上堂數。</span>
              <button v-if="monthlyOverride" type="button" class="monthly-plan-action" @click="useMonthlyPlan">改用固定時段估計</button>
              <button v-else type="button" class="monthly-plan-action" @click="monthlyOverride = true">手動修正例外</button>
            </template>
            <span v-else class="field-hint">無法依固定時段估計，請填寫規劃堂數；實際收費依確認已上堂數。</span>
            <input v-if="monthlyOverride || !monthlyPlan || form.scheduling_policy === 'manual_occurrence'" v-model.number="form.monthly_sessions" type="number" min="0" :aria-label="monthlyOverride ? '手動修正本月規劃堂數' : '本月規劃堂數'" placeholder="依學生個案" />
          </div>
        </template>

        <CoursePaymentDateField
          v-model="form.paid_at"
          :locked="lockedFields.has('paid_at') || !!paymentLockMessage"
          :lock-message="paymentLockMessage"
          :unavailable="paymentStateUnavailable"
          @open-billing="emit('open-billing')"
        />

        <div v-if="showRemaining && !packageInfo" class="form-group">
          <label>剩餘堂數</label>
          <div class="tw:flex tw:items-center tw:gap-2">
            <Button type="button" variant="secondary" class="tw:size-14 tw:text-2xl" aria-label="減少" data-testid="remaining-minus" :disabled="!(Number(form.remaining_sessions) > 0)" @click="bumpRemaining(-1)">−</Button>
            <Input :model-value="form.remaining_sessions" type="number" min="0" step="1" inputmode="numeric" aria-label="剩餘堂數" class="tw:h-14 tw:text-center tw:text-[length:var(--tpl-text-list)]" @update:model-value="(v) => (form.remaining_sessions = v === '' ? v : Number(v))" />
            <Button type="button" variant="secondary" class="tw:size-14 tw:text-2xl" aria-label="增加" data-testid="remaining-plus" @click="bumpRemaining(1)">＋</Button>
          </div>
        </div>
      </div>
    </section>

    <!-- Section 3: 排課時段 -->
    <section class="form-section">
      <h4 class="form-section-title">
        上課時段
        <span v-if="packageInfo && form.payment_type === 'session'" aria-live="polite">
          {{ form.scheduling_policy === 'manual_occurrence' ? '逐堂選日期' : '每週 ' + (form.day_time_slots || []).length + ' 堂' }}
        </span>
      </h4>
      <div class="form-section-grid">
        <div class="form-group span-full">
          <!-- in-app #613: the rows are the schedule (their weekdays are the course's days); the planner opens on request. -->
          <div class="tw:flex tw:flex-col tw:gap-3">
            <p v-if="!(form.day_time_slots || []).length" class="slot-help-text" data-testid="course-slot-empty">還沒有上課時段，按「＋ 新增時段」加一天。</p>
            <div
              v-for="(slot, idx) in (form.day_time_slots || [])"
              :key="`slot-${idx}-${slot.day}-${slot.start_time}`"
              class="tw:flex tw:flex-col tw:gap-2 tw:rounded-xl tw:border tw:border-solid tw:border-[var(--ds-hairline)] tw:p-3"
              data-testid="course-slot-row"
            >
              <div class="tw:flex tw:items-center tw:justify-between tw:gap-2">
                <strong class="tw:text-tpl-body tw:tabular-nums" data-testid="course-slot-summary">{{ slotSummary(slot) }}</strong>
                <button
                  v-if="(form.day_time_slots || []).length > 1"
                  type="button"
                  :class="rowAction.secondary"
                  @click="removeSlot(idx)"
                >
                  移除
                </button>
              </div>
              <div class="tw:flex tw:flex-wrap tw:items-center tw:gap-2">
                <select
                  :class="SLOT_FIELD"
                  class="tw:w-24"
                  :aria-label="`第${idx + 1}天星期`"
                  :value="Number(slot.day)"
                  @change="updateSlotDay(idx, $event.target.value)"
                >
                  <option v-for="d in dayOptions" :key="`opt-${idx}-${d.value}`" :value="d.value">週{{ d.label }}</option>
                </select>
                <select
                  :ref="(el) => { startSelects[idx] = el; }"
                  :class="SLOT_FIELD"
                  class="tw:w-28"
                  :aria-label="`第${idx + 1}天開始時間`"
                  :value="String(slot.start_time || form.start_time).slice(0, 5)"
                  @change="updateSlotTime(idx, $event.target.value)"
                >
                  <option v-for="t in timeOptions" :key="`${idx}-${t}`" :value="t">{{ t }}</option>
                </select>
                <span class="tw:inline-flex tw:items-center tw:gap-1">
                  <input
                    type="number"
                    :class="SLOT_FIELD"
                    class="tw:w-16 tw:text-center"
                    :disabled="scheduleOnly"
                    :aria-label="`第${idx + 1}天時數`"
                    :value="Number(slot.duration_hours ?? form.duration_hours)"
                    min="0.5"
                    step="0.5"
                    inputmode="decimal"
                    @change="updateSlotDuration(idx, $event.target.value)"
                  />
                  <span aria-hidden="true">小時</span>
                </span>
              </div>
              <div
                v-if="slotConflict(slot)"
                role="status"
                class="tw:flex tw:flex-wrap tw:items-center tw:justify-between tw:gap-2 tw:rounded-xl tw:bg-[var(--ds-danger-wash)] tw:p-3 tw:text-[var(--ds-danger-text)]"
                data-testid="course-slot-conflict"
              >
                <span class="tw:min-w-0 tw:text-pretty">{{ slotConflict(slot) }}</span>
                <button type="button" :class="rowAction.secondary" data-testid="course-slot-change-time" @click="focusSlotStart(idx)">換時間</button>
              </div>
            </div>
            <div class="tw:flex tw:flex-wrap tw:gap-2">
              <button
                v-if="(form.day_time_slots || []).length < 7"
                type="button"
                :class="rowAction.secondary"
                data-testid="course-slot-add"
                @click="addTimeSlot"
              >
                ＋ 新增時段
              </button>
              <button
                v-if="!scheduleOnly"
                type="button"
                :class="rowAction.secondary"
                :aria-expanded="plannerOpen"
                data-testid="course-slot-planner-toggle"
                @click="plannerOpen = !plannerOpen"
              >
                找老師空檔
              </button>
            </div>
            <TeacherAvailabilityPlanner
              v-if="!scheduleOnly && plannerOpen"
              :teacher-id="form.teacher_id"
              :teacher="selectedTeacher"
              :student-id="form.student_id"
              :branch-id="effectiveBranchId"
              :teaching-campus-id="form.teaching_campus_id || null"
              :class-type="form.class_type"
              :payment-type="form.payment_type"
              :start-date="form.first_class_date"
              :end-date="form.end_date"
              :days-of-week="sortedSelectedDays"
              :day-time-slots="form.day_time_slots"
              :duration-hours="form.duration_hours"
              :time-options="timeOptions"
              :fetch-availability="fetchAvailability"
              @apply="applyAvailabilityCandidate"
            />
            <p class="slot-help-text">
              每一列是一個固定時段，同一天可排多段（最多 7 段）。儲存後系統會重排未來未上堂次，已點名／已核准堂次保留原狀。
            </p>
          </div>
        </div>

        <div v-if="!scheduleOnly" class="form-group span-full">
          <label :for="`${fieldId}-memo`">備註</label>
          <textarea
            :id="`${fieldId}-memo`"
            v-model="form.memo"
            rows="2"
            placeholder="課程或地點補充"
            :maxlength="STUDENT_CLASS_MEMO_MAX_LENGTH"
          ></textarea>
          <p class="slot-help-text">最多 {{ STUDENT_CLASS_MEMO_MAX_LENGTH }} 字，可貼上給家長看的繳費說明。</p>
        </div>
      </div>
    </section>
  </div>
</template>

<script setup>
import { ymdInTaipei } from '@/lib/sessionDates.js';
import { computed, inject, nextTick, reactive, ref, useId, watch } from 'vue';
import { checkTeacherScope, STUDENT_CLASS_MEMO_MAX_LENGTH } from '../lib/constants';
import { fetchTeacherAvailability } from '../lib/substituteApi.js';
import TeacherAvailabilityPlanner from './TeacherAvailabilityPlanner.vue';
import CoursePaymentDateField from './CoursePaymentDateField.vue';
import { Input } from '@/components/ui/input';
import { Button } from '@/components/ui/button';
import { Check } from '@lucide/vue';
import { rowAction } from '@/components/ui/page';
import { monthlyScheduleEstimate } from '../lib/monthlyScheduleEstimate.js';
import { TRIAL_TARGET_CLASS_TYPE_OPTIONS } from '../lib/trialTarget.js';
import { trackedFetch } from '../lib/loadingBar';

const fieldId = useId();
const props = defineProps({
  modelValue: { type: Object, required: true },
  branchId: { type: [Number, String], default: 0 },
  fetchAvailability: { type: Function, default: fetchTeacherAvailability },
  teachers: { type: Array, default: () => [] },
  rooms: { type: Array, default: () => [] },
  subjects: { type: Array, default: () => [] },
  dayOptions: { type: Array, default: () => [] },
  timeOptions: { type: Array, default: () => [] },
  settlementDayOptions: { type: Array, default: () => [] },
  showRemaining: { type: Boolean, default: false },
  scheduleOnly: { type: Boolean, default: false },
  studentGrade: { type: [String, Number], default: null },
  packageInfo: { type: Object, default: null },
  contextTitle: { type: String, default: '' },
  editability: { type: Object, default: null },
  paymentStateUnavailable: { type: Boolean, default: false },
  // Schedule conflicts from the last failed save (`conflicts` of the 409); each shows under the row it is about.
  slotConflicts: { type: Array, default: () => [] },
  teachingCampusOptions: { type: Array, default: () => [] },
  teachingCampusLoading: { type: Boolean, default: false },
});

const emit = defineEmits(['update:modelValue', 'open-billing']);
// #6779: the course drawer provides the way to 合約／堂次調整, the one place a used contract's lesson count changes.
const adjustLessons = inject('adjustLessons', ref(null));

const defaultForm = {
  subject: 'Math',
  teacher_id: '',
  class_type: 'one_on_one',
  trial_target_class_type: null,
  rate_per_30min: 0,
  rate_unit: 'session',
  duration_hours: 2,
  payment_type: 'session',
  scheduling_policy: 'auto_recurrence',
  sessions_purchased: 8,
  settlement_day: null,
  monthly_sessions: null,
  day_of_week: 0,
  days_of_week: [],
  day_time_slots: [],
  start_time: '16:00',
  end_time: '18:00',
  first_class_date: '',
  end_date: '',
  teaching_campus_id: null,
  room_id: null,
  memo: '',
  remaining_sessions: 0,
  paid_at: '',
  original_paid_at: '',
  original_teacher_id: '',
  teacher_effective_date: '',
};

const form = reactive({ ...defaultForm, ...(props.modelValue || {}) });
const effectiveBranchId = computed(() => form.teaching_campus_id || props.branchId);
// 剩餘堂數 −/+ : one tap, step 1, never below 0 (same as the old AtNumberStepper).
const bumpRemaining = (d) => { form.remaining_sessions = Math.max(0, (Number(form.remaining_sessions) || 0) + d); };
const monthlyOverride = ref(false);
const monthlyPlan = computed(() => form.payment_type === 'monthly' && form.scheduling_policy !== 'manual_occurrence'
  ? monthlyScheduleEstimate({ startDate: form.first_class_date, endDate: form.end_date, slots: form.day_time_slots || [] })
  : null);
function useMonthlyPlan() {
  if (!monthlyPlan.value) return;
  monthlyOverride.value = false;
  form.monthly_sessions = monthlyPlan.value.count;
}
let syncingFromParent = false;
let lastEmittedModel = null;

const teacherSchedule = ref([]);
const teacherScheduleLoading = ref(false);
const lockedFields = computed(() => new Set(props.editability?.locked_fields || []));
const paymentLockMessage = computed(() => {
  if (props.packageInfo) return '共用方案的付款不可只更改單一科目，請至帳務中心確認整個方案的收款。';
  if (props.editability?.reasons?.some((reason) => reason.code === 'payment_report_locked')) {
    return '已有繳費回報，清空日期不會取消回報。請至帳務中心核對或更正。';
  }
  return '';
});

const teacherScheduleDisplay = computed(() => {
  const dayNames = ['', '一', '二', '三', '四', '五', '六', '日'];
  const seen = new Set();
  return teacherSchedule.value
    .map((s, i) => {
      const d = new Date(s.date + 'T00:00:00');
      const dow = d.getDay() || 7;
      const mm = d.getMonth() + 1;
      const dd = d.getDate();
      return { key: i, label: `${mm}/${dd}(${dayNames[dow]}) ${s.start}` };
    })
    .filter((s) => { if (seen.has(s.label)) return false; seen.add(s.label); return true; });
});

const selectedTeacher = computed(() => {
  const tid = Number(form.teacher_id);
  return tid > 0 ? (props.teachers || []).find((t) => Number(t.id) === tid) : null;
});

const scopeWarning = computed(() => {
  const teacher = selectedTeacher.value;
  if (!teacher) return null;
  return checkTeacherScope(teacher, form.subject, props.studentGrade, props.subjects);
});

const dayLabelMap = { 1: '一', 2: '二', 3: '三', 4: '四', 5: '五', 6: '六', 7: '日' };
// in-app #613: the course's days are the rows' weekdays (no separate day chips), so they cannot disagree.
const sortedSelectedDays = computed(() => (
  [...new Set((form.day_time_slots || []).map((s) => Number(s?.day)).filter((d) => d >= 1 && d <= 7))].sort((a, b) => a - b)
));
const SLOT_FIELD = 'tw:h-11 tw:rounded-lg tw:border tw:border-solid tw:border-[var(--ds-hairline)] tw:bg-card tw:px-2 tw:text-tpl-body';
const plannerOpen = ref(false);
const startSelects = [];
const slotSummary = (slot) => {
  const start = String(slot?.start_time || form.start_time || '').slice(0, 5);
  const hours = Number(slot?.duration_hours ?? form.duration_hours) || 0;
  return `週${dayLabelMap[Number(slot?.day)] || '？'} ${start}–${computeEndTime(start, hours) || '—'}（${hours} 小時）`;
};
// The server names a recurring clash by the edited row's weekday and start time; its message starts with the clash dates.
// A row can clash on teacher and room at once, so every matching message is shown.
const slotConflict = (slot) => (props.slotConflicts || []).filter((c) => c?.message
  && Number(c.day_of_week) === Number(slot?.day)
  && String(c.start_time || '').slice(0, 5) === String(slot?.start_time || form.start_time || '').slice(0, 5))
  .map((c) => c.message).join(' ');
const focusSlotStart = (idx) => startSelects[idx]?.focus();
const hasPerDayDuration = computed(() => {
  const vals = (form.day_time_slots || [])
    .map((s) => Number(s?.duration_hours || 0))
    .filter((v) => v > 0);
  if (vals.length < 2) return false;
  return new Set(vals.map((v) => v.toFixed(1))).size > 1;
});
const effectiveRateUnit = computed(() => {
  if (!props.scheduleOnly && hasPerDayDuration.value) return 'hour';
  return form.rate_unit === 'hour' ? 'hour' : 'session';
});
const teacherChanged = computed(() => {
  if (!form.original_teacher_id || !form.teacher_id) return false;
  return String(form.original_teacher_id) !== String(form.teacher_id);
});

const fieldErrors = computed(() => {
  const errors = {};
  if (!form.subject) errors.subject = '科目為必填';
  if (!form.teacher_id) errors.teacher_id = '老師為必填';
  if (!props.scheduleOnly && teacherChanged.value && form.teacher_effective_date > ymdInTaipei()) {
    errors.teacher_effective_date = '新老師的生效日只能選今天或更早。';
  }
  if (form.payment_type === 'monthly' && !form.end_date) errors.end_date = '月結課程必須設定課程結束日';
  if (form.payment_type === 'monthly' && form.end_date && form.first_class_date && form.end_date < form.first_class_date) {
    errors.end_date = '結束日不可早於開課日';
  }
  return errors;
});

const fieldWarnings = computed(() => {
  const warnings = {};
  if (form.payment_type === 'monthly' && !form.settlement_day) {
    warnings.settlement_day = '月結方式建議設定結算日';
  }
  return warnings;
});

const hasErrors = computed(() => Object.keys(fieldErrors.value).length > 0);

defineExpose({ hasErrors, fieldErrors });

watch(
  () => form.teacher_id,
  async (tid) => {
    teacherSchedule.value = [];
    if (!tid) return;
    teacherScheduleLoading.value = true;
    try {
      const session = JSON.parse(localStorage.getItem('alltrue_session') || 'null');
      const token = session?.access_token;
      if (!token) return;
      const from = ymdInTaipei();
      const to = ymdInTaipei(new Date(Date.now() + 13 * 86400000));
      const resp = await trackedFetch(
        `/api/v1/class-sessions?teacher_id=${tid}&start=${from}&end=${to}&status=scheduled&per_page=200`,
        { headers: { Authorization: `Bearer ${token}`, Accept: 'application/json' } }
      );
      if (!resp.ok) return;
      const json = await resp.json();
      teacherSchedule.value = (json.data || []).map((s) => ({
        date: s.session_date || s.SessionDate || '',
        start: String(s.start_time || s.StartTime || '').slice(0, 5),
        end: String(s.end_time || s.EndTime || '').slice(0, 5),
      }));
    } catch (_) {
      // silently ignore
    } finally {
      teacherScheduleLoading.value = false;
    }
  }
);

watch(
  () => props.modelValue,
  (next) => {
    if (next === lastEmittedModel) return;
    syncingFromParent = true;
    Object.assign(form, defaultForm, next || {});
    if (!Array.isArray(form.days_of_week)) form.days_of_week = [];
    if (!Array.isArray(form.day_time_slots)) form.day_time_slots = [];
    syncDayTimeSlotsFromSelection();
    monthlyOverride.value = form.monthly_sessions != null && form.monthly_sessions !== monthlyPlan.value?.count;
    nextTick(() => {
      syncingFromParent = false;
      if (!monthlyOverride.value && monthlyPlan.value && form.monthly_sessions !== monthlyPlan.value.count) {
        form.monthly_sessions = monthlyPlan.value.count;
      }
    });
  },
  { immediate: true }
);

watch(monthlyPlan, (plan) => {
  if (!syncingFromParent && !monthlyOverride.value && plan) form.monthly_sessions = plan.count;
});

watch(
  form,
  () => {
    if (syncingFromParent) return;
    const payload = {
      ...form,
      rate_unit: effectiveRateUnit.value,
      days_of_week: sortedSelectedDays.value,
      day_time_slots: [...(form.day_time_slots || [])].map((slot) => ({
        day: Number(slot?.day || 0),
        start_time: String(slot?.start_time || '').slice(0, 5),
        duration_hours: Number(slot?.duration_hours || 0) || undefined,
        duration_minutes: Number(slot?.duration_hours || 0) > 0 ? Math.round(Number(slot.duration_hours) * 60) : undefined,
      })),
    };
    lastEmittedModel = payload;
    emit('update:modelValue', payload);
  },
  { deep: true }
);

watch(
  () => form.day_time_slots,
  (slots) => {
    if (syncingFromParent) return;
    if (Array.isArray(slots) && slots.length > 0 && slots[0]?.start_time) {
      form.start_time = String(slots[0].start_time).slice(0, 5);
    }
  },
  { deep: true }
);

function syncDayTimeSlotsFromSelection() {
  let chipDays = new Set(
    [...new Set((form.days_of_week || []).map((d) => Number(d)).filter((d) => d >= 1 && d <= 7))]
  );
  let slots = [...(form.day_time_slots || [])];

  if (chipDays.size === 0 && slots.length > 0 && syncingFromParent) {
    form.days_of_week = [...new Set(slots.map((s) => Number(s?.day || 0)).filter((d) => d >= 1 && d <= 7))].sort((a, b) => a - b);
    chipDays = new Set(form.days_of_week);
  }

  if (syncingFromParent && slots.length > 0) {
    const fromSlots = slots.map((s) => Number(s?.day || 0)).filter((d) => d >= 1 && d <= 7);
    const fromParent = Array.isArray(form.days_of_week) ? form.days_of_week.map(Number).filter((d) => d >= 1 && d <= 7) : [];
    const mergedDays = [...new Set([...fromParent, ...fromSlots])].sort((a, b) => a - b);
    form.days_of_week = mergedDays;
    chipDays = new Set(mergedDays);
  }

  if (chipDays.size > 0) {
    slots = slots.filter((s) => chipDays.has(Number(s?.day || 0)));
  } else if (!syncingFromParent) {
    slots = [];
  }

  const baseTime = String(form.start_time || '16:00').slice(0, 5);
  const dur = form.duration_hours || 2;
  for (const day of [...chipDays].sort((a, b) => a - b)) {
    if (!slots.some((s) => Number(s.day) === day)) {
      slots.push({
        day,
        start_time: baseTime,
        duration_hours: dur,
      });
    }
  }
  slots.sort((a, b) => Number(a.day) - Number(b.day) || String(a.start_time || '').localeCompare(String(b.start_time || '')));
  form.day_time_slots = slots;
}

function addTimeSlot() {
  if ((form.day_time_slots || []).length >= 7) return;
  const usedDays = new Set((form.day_time_slots || []).map((slot) => Number(slot?.day || 0)));
  const firstUnused = (props.dayOptions || []).map((d) => Number(d.value)).find((day) => day >= 1 && day <= 7 && !usedDays.has(day));
  const days = sortedSelectedDays.value;
  const day = firstUnused || (days.length ? days[days.length - 1] : 1);
  const baseTime = String(form.start_time || '16:00').slice(0, 5);
  form.day_time_slots = [...(form.day_time_slots || []), {
    day,
    start_time: baseTime,
    duration_hours: form.duration_hours || 2,
  }];
}

function removeSlot(idx) {
  form.day_time_slots = (form.day_time_slots || []).filter((_, i) => i !== idx);
}

function applyAvailabilityCandidate(candidate) {
  if (!candidate) return;
  const startMinutes = String(candidate.start_time || '').split(':').map(Number);
  const endMinutes = String(candidate.end_time || '').split(':').map(Number);
  const durationHours = ((endMinutes[0] * 60 + endMinutes[1]) - (startMinutes[0] * 60 + startMinutes[1])) / 60;
  plannerOpen.value = false;
  form.day_time_slots = [{
    day: Number(candidate.weekday),
    start_time: candidate.start_time,
    duration_hours: durationHours > 0 ? durationHours : form.duration_hours,
  }];
  form.start_time = candidate.start_time;
}

function updateSlotDay(idx, dayVal) {
  const d = Number(dayVal);
  if (d < 1 || d > 7) return;
  form.day_time_slots = (form.day_time_slots || []).map((slot, i) => (
    i === idx ? { ...slot, day: d } : slot
  ));
}

function updateSlotTime(idx, nextTime) {
  const t = String(nextTime || '').slice(0, 5);
  // Emit the first slot and legacy start together; the parent otherwise receives the old start.
  if (idx === 0) form.start_time = t;
  form.day_time_slots = (form.day_time_slots || []).map((slot, i) => (
    i === idx ? { ...slot, start_time: t } : slot
  ));
}

function updateSlotDuration(idx, rawValue) {
  const dur = Math.max(0.5, Math.round(Number(rawValue) * 2) / 2);
  form.day_time_slots = (form.day_time_slots || []).map((slot, i) => (
    i === idx ? { ...slot, duration_hours: dur } : slot
  ));
}

function computeEndTime(startRaw, durHours) {
  const start = String(startRaw || '');
  const duration = Number(durHours != null ? durHours : form.duration_hours) || 0;
  if (!start || !duration) return '';
  const [hRaw, mRaw] = start.split(':');
  const h = Number(hRaw);
  const m = Number(mRaw);
  if (!Number.isFinite(h) || !Number.isFinite(m)) return '';
  const totalMins = h * 60 + m + duration * 60;
  const endH = Math.floor(totalMins / 60) % 24;
  const endM = totalMins % 60;
  return `${String(endH).padStart(2, '0')}:${String(endM).padStart(2, '0')}`;
}

</script>

<style scoped>
.course-form-wrapper {
  display: flex;
  flex-direction: column;
  gap: 18px;
}

.edit-context-title,
.package-info-pool,
.package-info-warning {
  font-size: var(--tpl-text-caption);
}

.edit-context-title {
  margin: 0;
  color: var(--ds-ink-mute);
  line-height: 1.4;
}

.package-info-banner {
  display: flex;
  align-items: center;
  gap: 10px;
  padding: 10px 14px;
  background: var(--ds-success-wash);
  border: 1px solid var(--ds-success);
  border-radius: 8px;
  font-size: var(--tpl-text-caption);
  color: var(--ds-success-text);
}
.package-info-icon { font-size: 18px; }
.package-info-pool {
  display: block;
  color: var(--ds-success-text);
  margin-top: 2px;
}
.package-info-warning {
  display: block;
  margin-top: 4px;
  color: var(--ds-warning-text);
  line-height: 1.45;
}

.form-section {
  border: 1px solid var(--ds-canvas-soft);
  border-radius: 10px;
  padding: 16px;
  background: var(--ds-canvas);
}

.form-section-title {
  margin: 0 0 14px 0;
  font-size: var(--tpl-text-unit);
  font-weight: 600;
  color: var(--ds-ink);
  padding-bottom: 8px;
  border-bottom: 1px solid var(--ds-canvas-soft);
}

.form-section-grid {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: 14px 16px;
}

.form-section-grid > .form-group {
  min-width: 0;
}

.form-section-grid > .form-group > label {
  font-size: var(--tpl-text-body);
  overflow-wrap: anywhere;
}

.form-group > :is(select, input, textarea),
.teacher-effective-date > input {
  min-width: 0;
  max-width: 100%;
  min-height: 44px;
  /* This token stays above the app's 16px phone input-zoom floor. */
  font-size: var(--tpl-text-body) !important;
}

.rate-unit-toggle {
  display: flex;
  gap: 0;
  border: 1px solid var(--border-main, var(--ds-canvas-soft));
  border-radius: 6px;
  overflow: hidden;
  width: fit-content;
}
.rate-unit-btn {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  gap: 4px;
  min-height: 44px;
  padding: 5px 14px;
  font-size: var(--tpl-text-caption);
  border: none;
  background: var(--ds-canvas);
  cursor: pointer;
  color: var(--ds-ink);
  transition: background 0.1s, color 0.1s, transform 0.1s;
  &:first-child { border-right: 1px solid var(--border-main, var(--ds-canvas-soft)); }
  &:hover:not(.active):not(:disabled) { background: var(--ds-canvas-soft); }
  &:active:not(:disabled) { transform: scale(0.97); background: var(--ds-canvas-soft); }
  &.active { background: var(--ds-ink); color: var(--ds-canvas); font-weight: 600; }
  &:focus-visible { outline: 2px solid var(--ds-primary); outline-offset: -2px; }
  &:disabled { opacity: 0.5; cursor: default; }
}
.rate-unit-check { width: 1em; height: 1em; }
@media (prefers-reduced-motion: reduce) {
  .rate-unit-btn, .monthly-plan-action { transition: background 0.1s, color 0.1s; }
  .rate-unit-btn:active:not(:disabled), .monthly-plan-action:active { transform: none; }
}
.rate-unit-hint {
  font-size: var(--tpl-text-caption);
  color: var(--ds-ink-mute);
  margin-top: 2px;
  display: block;
}

.span-full {
  grid-column: 1 / -1;
}

.required-star {
  color: var(--ds-danger-text);
  font-weight: 700;
}

.field-has-error select,
.field-has-error input {
  border-color: var(--ds-danger) !important;
}
.field-error {
  display: block;
  font-size: var(--tpl-text-caption);
  color: var(--ds-danger-text);
  margin-top: 4px;
}

.field-has-warning select,
.field-has-warning input {
  border-color: var(--ds-warning) !important;
}
.field-warning {
  display: block;
  font-size: var(--tpl-text-caption);
  color: var(--ds-warning-text);
  margin-top: 4px;
}





.slot-help-text {
  margin: 0;
  color: var(--ds-ink-mute);
  font-size: var(--tpl-text-caption);
  line-height: 1.5;
}



.computed-end-time {
  margin: 0;
  min-height: 38px;
  display: flex;
  align-items: center;
  padding: 8px 10px;
  border-radius: 6px;
  background: var(--primary-bg, var(--ds-canvas-soft));
  color: var(--ds-primary-text);
  font-weight: 600;
}

.field-hint { font-size: var(--tpl-text-caption); margin-top: 4px; line-height: 1.4; }
.field-hint--success { color: var(--ds-success-text); }
.field-hint--warning { color: var(--ds-warning-text); }
.field-hint--info { color: var(--ds-ink-mute); font-style: italic; }
.monthly-plan-count { display: block; font-variant-numeric: tabular-nums; }
.monthly-plan-action {
  align-self: flex-start;
  border: 1px solid var(--ds-hairline);
  border-radius: 9999px;
  background: var(--ds-canvas);
  color: var(--ds-ink);
  padding: 5px 10px;
  font: inherit;
  cursor: pointer;
  min-height: 44px;
  transition: background 0.1s, transform 0.1s;
}
.monthly-plan-action:hover { background: var(--ds-canvas-soft); }
.monthly-plan-action:active { transform: scale(0.97); background: var(--ds-canvas-soft); }
.monthly-plan-action:focus-visible { outline: 2px solid var(--ds-primary); outline-offset: 2px; }

@media (max-width: 720px) {
  .form-section-grid {
    grid-template-columns: minmax(0, 1fr);
  }
}

.scope-warning-banner {
  background: var(--ds-warning-wash);
  border: 1px solid var(--ds-warning);
  border-radius: 8px;
  padding: 10px 14px;
  font-size: var(--tpl-text-caption);
  color: var(--ds-warning-text);
  line-height: 1.5;
}

.editability-banner {
  margin-bottom: 14px;
  padding: 10px 14px;
  border: 1px solid var(--ds-warning);
  border-radius: 8px;
  background: var(--ds-warning-wash);
  color: var(--ds-ink);
  font-size: var(--tpl-text-caption);
  line-height: 1.5;
}
.editability-banner p { margin: 4px 0 0; }

.teacher-schedule-hint {
  margin-top: 6px;
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 4px;
}
.teacher-schedule-meta {
  font-size: var(--tpl-text-caption);
  color: var(--text-light, var(--ds-ink-mute));
  overflow-wrap: anywhere;
}
.teacher-schedule-empty { font-style: italic; }
.teacher-busy-chip {
  display: inline-block;
  font-size: var(--tpl-text-caption);
  padding: 2px 7px;
  border-radius: 999px;
  background: var(--ds-warning-wash);
  color: var(--ds-warning-text);
  overflow-wrap: anywhere;
}
</style>
