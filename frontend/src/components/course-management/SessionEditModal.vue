<template>
  <div v-if="show" class="modal-overlay" @click.self="dismiss" @keydown.esc.stop="dismiss">
    <div class="modal course-modal session-edit-modal" style="max-width: 520px;" role="dialog" aria-modal="true" :aria-label="title">
      <h3 class="modal-title">{{ title }}</h3>
      <p class="modal-desc">{{ form.student_name }} — {{ subjectLabel }}</p>
      <LessonPickerSelect :picker="(submitting || writing) && lessonPicker ? { ...lessonPicker, busy: true } : lessonPicker" @pick="$emit('pick-lesson', $event)" />

      <div class="session-edit-info">
        <div class="se-row"><span class="se-label">本堂日期</span><span>{{ form.session_date }}</span></div>
        <div class="se-row"><span class="se-label">上課時間</span><span>{{ form.start_time || '—' }} ~ {{ form.end_time || '—' }}</span></div>
        <div class="se-row"><span class="se-label">老師</span><span>{{ form.teacher_name || '—' }}</span></div>
        <div class="se-row">
          <span class="se-label">目前狀態</span>
          <span :class="['se-status-badge', 'se-st-' + form.current_status]">{{ statusLabel(form.current_status) }}</span>
        </div>
        <div v-if="form.attendance_time" class="se-row"><span class="se-label">點名時間</span><span>{{ form.attendance_time }}</span></div>
        <div v-if="form.lr_status && form.lr_status !== 'missing'" class="se-row"><span class="se-label">評量</span><span>{{ form.lr_status }}</span></div>
      </div>

      <LessonCancellation v-if="cancelLesson && mode === 'menu'" :lesson="cancelLesson" :label="cancelTargetLabel(cancelLesson)"
        :saving="submitting" :can-reduce="canReduce && !form.attendance_time" @writing="writing = $event"
        @keep="emit('confirm-cancellation', $event)" @dismiss="cancelLesson = null"
        @refresh="emit('refresh-lesson')" @reduced="emit('lesson-reduced', $event)" />
      <div v-else-if="mode === 'menu'" class="session-edit-actions">
        <h4 class="se-section-title">單堂操作</h4>
        <div class="se-action-grid se-action-grid-compact">
          <button v-if="canTransition('scheduled')" class="se-action-btn se-btn-scheduled" :disabled="submitting" @click="$emit('status-change', 'scheduled')">
            {{ undoLabel }}
          </button>
          <button v-if="canTransition('attended')" class="se-action-btn se-btn-attended" @click="$emit('status-change', 'attended')">標記已上</button>
          <button v-if="canTransition('leave') || canTransition('leave_adjusted')" class="se-action-btn se-btn-leave" @click="canTransition('leave_adjusted') ? $emit('start-retro-leave') : $emit('status-change', 'leave')">標記請假</button>
          <button v-if="canTransition('absent')" class="se-action-btn se-btn-absent" @click="$emit('status-change', 'absent')">缺席</button>
          <button v-if="canTransition('late')" class="se-action-btn se-btn-late" @click="$emit('status-change', 'late')">遲到</button>
          <button v-if="canTransition('cancelled')" class="se-action-btn se-btn-cancelled" :disabled="submitting" @click="askCancel">取消堂次</button>
          <button
            class="se-action-btn se-btn-reschedule"
            title="搬到不同日期／時段上課（例如星期六改星期四），原堂次紀錄會保留"
            @click="$emit('start-reschedule')"
          >{{ featureSubstituteV2 ? '調課或換老師' : '調課（換日期）' }}</button>
          <button
            v-if="!featureSubstituteV2"
            class="se-action-btn se-btn-substitute"
            @click="$emit('start-substitute')"
          >換代課老師</button>
          <button
            class="se-action-btn se-btn-edit-note"
            title="只調整同一天的上課時間或加備註，無法換到別的日期——換日期請用「調課」"
            @click="$emit('start-edit-note-time')"
          >備註 / 當天時段</button>
        </div>
        <div v-if="form.leaveUndoIssue" class="tw:mt-3 tw:space-y-2">
          <p role="alert" class="tw:tabular-nums tw:text-[var(--ds-danger-text)]">{{ form.leaveUndoIssue.message }}</p>
          <Button v-if="form.leaveUndoIssue.canRequestReview" type="button" variant="outline"
            @click="requestLeaveReview(form.session_id, form.leaveUndoIssue.message)">填寫核對需求</Button>
        </div>
        <p v-else-if="form.current_status !== 'leave'" class="se-action-hint">要換到別天上課請按「調課」；只是同一天時間微調或加備註請按「備註 / 當天時段」。</p>
      </div>

      <div v-if="mode === 'retro-leave'" class="session-edit-retro">
        <h4 class="se-section-title">補請假確認</h4>
        <div class="retro-leave-warning">
          <strong>此堂已上課/已點名</strong>，確認後將沖回堂數並作廢該堂出缺勤與評量記錄。
        </div>
        <div class="form-group">
          <label>補請假原因（選填）</label>
          <input v-model="form.reason" type="text" placeholder="例：家長臨時通知" style="width: 100%;" />
        </div>
        <div class="actions">
          <button class="ghost" @click="$emit('set-mode', 'menu')">返回</button>
          <AtSubmitButton shape="rect" :pending="submitting" pending-text="處理中…" @click="$emit('do-retro-leave')">確認補請假</AtSubmitButton>
        </div>
      </div>

      <div v-if="mode === 'substitute'" class="session-edit-substitute">
        <h4 class="se-section-title">換代課老師</h4>
        <p class="se-sub-hint">僅替換此堂授課老師，不影響課程主檔與後續排課。</p>
        <div class="form-group">
          <label>代課老師</label>
          <select v-model="form.substitute_teacher_id">
            <option value="">請選擇</option>
            <option v-for="t in teachers" :key="t.id" :value="t.id">{{ t.username }}</option>
          </select>
        </div>
        <div class="form-group">
          <label>原因（選填）</label>
          <input v-model="form.substitute_reason" type="text" placeholder="例：正班老師請假" style="width: 100%;" />
        </div>
        <div class="actions">
          <button class="ghost" @click="$emit('set-mode', 'menu')">返回</button>
          <AtSubmitButton shape="rect" :pending="submitting" :disabled="!form.substitute_teacher_id" pending-text="處理中…" @click="$emit('do-substitute')">確認代課</AtSubmitButton>
        </div>
      </div>

      <div v-if="mode === 'reschedule'" class="session-edit-reschedule">
        <h4 v-if="!lessonEdit" class="se-section-title">調課 — 選擇新時段</h4>
        <div class="se-reschedule-grid">
          <div class="form-group">
            <label for="session-edit-reschedule-date">新日期</label>
            <input id="session-edit-reschedule-date" v-model="form.new_date" :disabled="submitting || lessonEdit?.uncertain" type="date"
              :aria-invalid="!!dateError" :aria-describedby="dateError ? 'session-date-error' : undefined" />
          </div>
          <div class="form-group">
            <label for="session-edit-reschedule-start">新開始時間</label>
            <select id="session-edit-reschedule-start" v-model="form.new_start" :disabled="submitting || lessonEdit?.uncertain">
              <option v-for="t in rescheduleStartOptions" :key="t" :value="t">{{ t }}</option>
            </select>
          </div>
          <div class="form-group">
            <label>預計新結束</label>
            <p class="computed-end-time">{{ rescheduleSlot?.end || '—' }}</p>
          </div>
        </div>
        <Alert v-if="dateError" id="session-date-error" tone="warning">{{ dateError }}</Alert>
        <p v-else-if="form.new_start && !rescheduleSlot && (!lessonEdit || lessonEdit.keep)" class="se-action-hint" role="status">請選擇當天能上完整堂課的開始時間。</p>
        <LessonTeacherChoice v-if="lessonEdit && !dateError" :edit="lessonEdit" :disabled="submitting" />
        <div v-if="!lessonEdit || (lessonEdit.keep && !lessonEdit.uncertain)" style="margin: 8px 0;">
          <Button type="button" class="tw:w-full tw:min-h-11" variant="outline" @click="$emit('fetch-makeup')" :disabled="makeupLoading || submitting">
            {{ makeupLoading ? '查詢中…' : makeupQueryLabel }}
          </Button>
        </div>
        <div class="tw:flex tw:justify-end tw:gap-2 tw:mt-4">
          <Button type="button" variant="outline" class="tw:min-h-11" :disabled="submitting" @click="$emit('set-mode', 'menu')">返回</Button>
          <Button type="button" class="tw:min-h-11" :disabled="submitting || !!dateError || !form.new_date || !rescheduleSlot || (lessonEdit && !lessonEdit.ready)" @click="$emit('do-reschedule')">
            {{ submitting ? '儲存中…' : !form.new_date ? '請選擇新日期' : lessonEdit?.label || '確認調課' }}
          </Button>
        </div>
      </div>

      <div v-if="form.blocked && !dateError && (!lessonEdit || lessonEdit.keep) && (mode === 'reschedule' || mode === 'substitute')" class="se-blocked" role="alert">
        <strong>{{ form.blocked.message }}</strong>
        <ul class="se-blocked-list" aria-label="衝堂的課">
          <li v-for="b in form.blocked.blockers" :key="`${b.source}-${b.source_id}`">
            {{ scheduleBlockerLabel(b, form.blocked.date) }}
            <Button v-if="b.course_id" type="button" variant="outline" size="sm" class="se-open-blocker" @click="$emit('open-course', b)">打開那堂課</Button>
          </li>
        </ul>
      </div>

      <div v-if="mode === 'edit-note-time'" class="session-edit-note-time">
        <h4 class="se-section-title">備註 / 調整時段</h4>
        <div v-if="form.lr_status === 'approved'" class="se-info-banner se-banner-info">
          此堂已有核准評量，修改結束時間後評量記錄時間也會同步更新。
        </div>
        <div class="se-time-grid">
          <div class="form-group">
            <label>開始時間</label>
            <input v-model="form.edit_start_time" type="time" step="1800" class="se-time-input" />
          </div>
          <div class="form-group">
            <label>結束時間</label>
            <input v-model="form.edit_end_time" type="time" step="1800" class="se-time-input" />
          </div>
        </div>
        <p v-if="timeRangeError" class="se-inline-error" role="alert">{{ timeRangeError }}</p>

        <div class="se-charge-preview" :class="chargePreviewClass" aria-live="polite">
          <template v-if="chargePreview.kind === 'tutoring'">
            <span class="se-charge-label">此堂費用</span>
            <span class="se-charge-empty">輔導課不另收費</span>
          </template>
          <template v-else-if="chargePreview.kind === 'ok'">
            <span class="se-charge-label">此堂費用</span>
            <span class="se-charge-value">NT$ {{ chargePreview.value.toLocaleString() }}</span>
            <span v-if="chargePreview.unit === 'hour' && chargePreview.deltaText" class="se-charge-delta">{{ chargePreview.deltaText }}</span>
            <small v-if="chargePreview.unit === 'hour'" class="se-charge-hint">實際 {{ chargePreview.actualMinutes }} 分鐘 / 標準 {{ chargePreview.standardMinutes }} 分鐘</small>
            <small v-else class="se-charge-hint">按堂計費：每堂固定金額，時段調整不影響收費</small>
          </template>
          <template v-else-if="chargePreview.kind === 'no-rate'">
            <span class="se-charge-label">此堂費用</span>
            <span class="se-charge-empty">費率未設定，無法計算</span>
          </template>
          <template v-else>
            <span class="se-charge-label">此堂費用</span>
            <span class="se-charge-empty">請輸入有效的時段</span>
          </template>
        </div>

        <div class="form-group">
          <label>備註</label>
          <input v-model="form.note" type="text" placeholder="例：今日加課 1 小時，已收費" style="width: 100%;" maxlength="200" />
        </div>
        <small v-if="chargePreview.unit === 'hour'" class="field-note">修改後評量表的結束時間也會同步；按時計費：儲存後會依實際時長更新此堂費用，並同步調整課程總費用。</small>
        <small v-else class="field-note">修改後評量表的結束時間也會同步；按堂計費：時段調整不影響本堂費用與課程總費用。</small>
        <div class="actions">
          <button class="ghost" @click="$emit('set-mode', 'menu')">返回</button>
          <AtSubmitButton shape="rect" :pending="submitting" :disabled="!!timeRangeError" pending-text="儲存中…" @click="onSaveClick">儲存</AtSubmitButton>
        </div>
      </div>

      <div v-if="mode === 'menu' && !cancelLesson" class="actions" style="margin-top: 16px; justify-content: space-between;">
        <button class="ghost" @click="$emit('close')">關閉</button>
      </div>

      <div v-if="submitting" class="se-loading">處理中…</div>
    </div>
  </div>
</template>

<script setup>
import { Button } from '@/components/ui/button';
import AtSubmitButton from '../design-system/AtSubmitButton.vue';
import { computed, ref, watch } from 'vue';
import LessonCancellation from '../calendar/LessonCancellation.vue';
import { cancelTargetLabel, lessonSnapshot } from '../../lib/classSessionPick';
import LessonPickerSelect from './LessonPickerSelect.vue';
import { askConfirm } from '../../composables/useConfirmDialog';
import { getSubjectLabel } from '../../lib/constants';
import LessonTeacherChoice from '../calendar/LessonTeacherChoice.vue';
import { Alert } from '@/components/ui/alert';
import { pastRescheduleError } from '@/lib/rescheduleDate';
import { lessonRescheduleSlot } from '../../lib/calendarFormat';
import { MAKEUP_SLOT_QUERY_LABEL, scheduleBlockerLabel } from '../../lib/scheduleDisplay';
import { SESSION_STATUS_LABELS, SESSION_STATUS_TRANSITIONS } from '../../lib/sessionStatus';
import { requestLeaveReview } from '../../lib/leaveUndo';

const props = defineProps({
  show: Boolean,
  canReduce: Boolean,
  form: Object,
  mode: String,
  submitting: Boolean,
  timeOptions: Array,
  todayYmd: String,
  makeupLoading: Boolean,
  teachers: { type: Array, default: () => [] },
  // PRD 9c058f19：啟用代課 V2 卡片式 Modal（由父層處理 open-substitute-v2 事件）
  featureSubstituteV2: { type: Boolean, default: false },
  lessonEdit: { type: Object, default: null },
  lessonPicker: { type: Object, default: null },
});
const emit = defineEmits([
  'confirm-cancellation', 'lesson-reduced', 'refresh-lesson',
  'close', 'set-mode', 'status-change', 'start-retro-leave', 'do-retro-leave',
  'start-reschedule', 'do-reschedule', 'fetch-makeup',
  'start-substitute', 'do-substitute', 'open-substitute-v2',
  'start-edit-note-time', 'do-edit-note-time', 'pick-lesson', 'open-course',
]);

const title = computed(() => props.lessonEdit ? '改這堂課' : '單堂檢視');
const cancelLesson = ref(null);
const writing = ref(false);
watch(() => [props.show, props.mode, props.form, props.form.session_id, props.form.current_status,
  props.form.session_date, props.form.start_time, props.form.end_time, props.form.student_class_id],
() => { cancelLesson.value = null; }, { flush: 'sync' });
function askCancel() {
  const f = props.form;
  cancelLesson.value = lessonSnapshot({ ...f, id: f.session_id, status: f.current_status }, f.course?.id);
}
function dismiss() {
  if (!props.submitting && !writing.value) emit('close');
}
const makeupQueryLabel = MAKEUP_SLOT_QUERY_LABEL;
const undoLabel = computed(() => {
  if (props.form?.current_status !== 'leave') return '改為未上';
  if (props.submitting) return '核對中…';
  return props.form.leaveUndoIssue ? '重新核對' : '取消請假';
});
const subjectLabel = computed(() => getSubjectLabel(props.form?.subject));
const statusLabel = (s) => SESSION_STATUS_LABELS[s] || s || '—';
const canTransition = (target) => {
  const allowed = SESSION_STATUS_TRANSITIONS[props.form?.current_status] || [];
  return allowed.includes(target);
};
const dateError = computed(() => props.mode === 'reschedule' && pastRescheduleError(props.form.session_date, props.form.new_date));
const rescheduleSlot = computed(() => lessonRescheduleSlot(props.form?.new_start, props.form?.duration_hours));
const rescheduleStartOptions = computed(() => {
  const options = props.timeOptions ?? [];
  const original = props.form?.start_time;
  return original && !options.includes(original) ? [original, ...options] : options;
});

function minutesOf(hhmm) {
  if (!hhmm || typeof hhmm !== 'string') return null;
  const m = hhmm.match(/^(\d{2}):(\d{2})$/);
  if (!m) return null;
  return Number(m[1]) * 60 + Number(m[2]);
}
function diffMinutes(start, end) {
  const s = minutesOf(start);
  const e = minutesOf(end);
  if (s == null || e == null) return null;
  const d = e - s;
  return d > 0 ? d : null;
}

const timeRangeError = computed(() => {
  const s = props.form?.edit_start_time;
  const e = props.form?.edit_end_time;
  if (!s || !e) return '';
  const sMin = minutesOf(s);
  const eMin = minutesOf(e);
  if (sMin == null || eMin == null) return '';
  if (eMin <= sMin) return '結束時間必須晚於開始時間';
  return '';
});

const chargePreview = computed(() => {
  if (props.form?.course?.class_type === 'tutoring') return { kind: 'tutoring' };
  const rate = Number(props.form?.contract_rate ?? 0);
  const dur = Number(props.form?.contract_session_duration ?? 0);
  const unit = String(props.form?.contract_rate_unit || 'session').toLowerCase();
  if (!(rate > 0) || !(dur > 0)) {
    return { kind: 'no-rate' };
  }
  const actual = diffMinutes(props.form?.edit_start_time, props.form?.edit_end_time);
  if (actual == null) return { kind: 'no-time' };

  // 按堂計費（session mode）：費用固定等於合約 Rate，不隨時段長度縮放。
  // 業界慣例：按堂收費是「一堂多少錢」的契約，時段微調不影響收費。
  if (unit !== 'hour') {
    const value = Math.round(rate);
    return {
      kind: 'ok',
      unit: 'session',
      value,
      standard: value,
      deltaText: '',
      tone: 'standard',
      actualMinutes: actual,
      standardMinutes: dur,
      deviationRatio: 0,
    };
  }

  // 按時計費（hour mode）：依實際時長按小時比例計費。
  const value = Math.round(rate * (actual / 60));
  const standard = Math.round(rate * (dur / 60));
  const deltaAbs = value - standard;
  let deltaText = '';
  let tone = 'standard';
  if (deltaAbs > 0) { deltaText = `+NT$ ${deltaAbs.toLocaleString()}（高於標準）`; tone = 'higher'; }
  else if (deltaAbs < 0) { deltaText = `-NT$ ${Math.abs(deltaAbs).toLocaleString()}（低於標準）`; tone = 'lower'; }

  return {
    kind: 'ok',
    unit: 'hour',
    value,
    standard,
    deltaText,
    tone,
    actualMinutes: actual,
    standardMinutes: dur,
    deviationRatio: standard > 0 ? Math.abs(deltaAbs) / standard : 0,
  };
});

const chargePreviewClass = computed(() => {
  const p = chargePreview.value;
  if (!p || p.kind !== 'ok') return 'se-charge-neutral';
  if (p.tone === 'higher') return 'se-charge-higher';
  if (p.tone === 'lower') return 'se-charge-lower';
  return 'se-charge-standard';
});

async function onSaveClick() {
  if (timeRangeError.value) return;
  const p = chargePreview.value;
  // 僅按時計費（hour mode）才檢查偏離標準提示；按堂計費費用固定，不需提醒。
  if (p?.kind === 'ok' && p.unit === 'hour' && (p.deviationRatio ?? 0) >= 0.5) {
    const ok = await askConfirm({
      title: '這堂的費用和標準差很多',
      message: `此堂費用 NT$ ${p.value.toLocaleString()}，標準費用 NT$ ${p.standard.toLocaleString()}（差異 ${Math.round(p.deviationRatio * 100)}%）。`,
      confirmLabel: '仍要儲存',
    });
    if (!ok) return;
  }
  emit('do-edit-note-time');
}
</script>

<style scoped>
.course-modal { width: 100%; max-width: 560px; max-height: 90vh; overflow-y: auto; }
.modal-title { font-size: 1.15rem; font-weight: 700; color: var(--text); margin-bottom: 8px; }
.modal-desc { color: var(--text-light); font-size: 13px; margin-bottom: 20px; line-height: 1.6; }
.session-edit-info { background: var(--ds-canvas-soft); border-radius: 10px; padding: 12px 16px; margin-bottom: 16px; display: flex; flex-direction: column; gap: 6px; }
.se-row { display: flex; align-items: center; gap: 8px; font-size: 0.93em; }
.se-label { font-weight: 600; color: var(--ds-ink-mute); min-width: 70px; }
.se-status-badge { display: inline-block; padding: 2px 10px; border-radius: 999px; font-size: 0.85em; font-weight: 600; }
.se-st-scheduled { background: var(--ds-canvas-soft); color: var(--ds-ink); }
.se-st-attended, .se-st-late { background: var(--ds-success-wash); color: var(--ds-success); }
.se-st-absent { background: var(--ds-danger-wash); color: var(--ds-danger); }
.se-st-excused, .se-st-leave { background: var(--ds-warning-wash); color: var(--ds-warning); }
.se-st-leave_adjusted { background: var(--ds-warning-wash); color: var(--ds-danger); }
.se-st-cancelled { background: var(--ds-canvas-soft); color: var(--ds-ink-mute); }
.se-section-title { font-size: 0.95em; font-weight: 600; color: var(--ds-ink-secondary); margin: 0 0 10px; }
.se-action-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(110px, 1fr)); gap: 8px; }
.se-action-grid-compact { grid-template-columns: repeat(3, minmax(0, 1fr)); }
.se-action-btn {
  min-height: 44px;
  padding: 8px; border-radius: 8px; border: 1px solid var(--ds-hairline); background: var(--ds-canvas);
  font-size: 0.88em; font-weight: 500; cursor: pointer; text-align: center; transition: all 0.15s ease;
}
.se-action-btn:hover { transform: translateY(-1px); box-shadow: 0 2px 8px rgba(0,0,0,0.08); }
.se-btn-leave { border-color: var(--ds-warning); color: var(--ds-warning); } .se-btn-leave:hover { background: var(--ds-warning-wash); }
.se-btn-scheduled { border-color: var(--ds-ink-mute); color: var(--ds-ink-mute); } .se-btn-scheduled:hover { background: var(--ds-canvas-soft); }
.se-btn-reschedule { border-color: var(--primary); color: var(--ds-primary-text); font-weight: 600; } .se-btn-reschedule:hover { background: var(--primary-bg); }
.se-btn-substitute { border-color: var(--ds-ink-mute); color: var(--ds-ink); } .se-btn-substitute:hover { background: var(--ds-canvas-soft); }
.se-sub-hint { font-size: 0.85em; color: var(--ds-ink-mute); margin: 0 0 12px; }
.se-action-hint { font-size: 0.82em; color: var(--ds-ink-mute); margin: 10px 0 0; }
.se-loading { text-align: center; color: var(--ds-ink-mute); padding: 8px 0; font-size: 0.9em; }
.session-edit-reschedule .se-reschedule-grid { display: grid; grid-template-columns: 1fr 1fr; gap: 10px; }
.session-edit-reschedule .se-reschedule-grid .form-group:last-child { grid-column: 1 / -1; }
.retro-leave-warning { margin: 8px 0; padding: 10px 14px; border-radius: 8px; background: var(--ds-warning-wash); border: 1px solid var(--ds-warning-wash); color: var(--ds-danger); font-size: 0.92em; }
.computed-end-time { margin: 0; font-weight: 600; font-size: 1rem; }
.se-btn-edit-note { border-color: var(--ds-success); color: var(--ds-success); }
.se-btn-edit-note:hover { background: var(--ds-success-wash); }
.se-btn-attended { border-color: var(--ds-success); color: var(--ds-success); } .se-btn-attended:hover { background: var(--ds-success-wash); }
.se-btn-late { border-color: var(--ds-danger); color: var(--ds-danger); } .se-btn-late:hover { background: var(--ds-danger-wash); }
.se-btn-absent { border-color: var(--ds-danger); color: var(--ds-danger); } .se-btn-absent:hover { background: var(--ds-danger-wash); }
.se-btn-cancelled { border-color: var(--ds-canvas-soft); color: var(--ds-ink); } .se-btn-cancelled:hover { background: var(--ds-canvas-soft); }
.se-info-banner { margin: 0 0 12px; padding: 10px 14px; border-radius: 8px; font-size: 0.88em; }
.se-banner-info { background: var(--ds-canvas-soft, var(--ds-canvas-soft)); border: 1px solid var(--ds-hairline, var(--ds-hairline)); color: var(--ds-ink, var(--ds-ink)); }
.field-note { display: block; margin-top: 4px; font-size: 0.8em; color: var(--ds-ink-mute); }

/* 單堂時間費率自動計算 — SessionEditModal 精緻化 */
.se-time-grid {
  display: grid;
  grid-template-columns: 1fr 1fr;
  gap: 10px;
}
.se-time-input {
  width: 100%;
  min-height: 44px;
  padding: 8px 10px;
  border: 1px solid var(--ds-hairline-input);
  border-radius: 8px;
  font-size: 15px;
}
.se-time-input:focus { outline: none; border-color: var(--primary, var(--ds-primary)); box-shadow: var(--ds-focus-ring, 0 0 0 3px rgba(245,124,0,0.22)); }
.se-blocked { margin-top: 12px; padding: 12px; border-radius: var(--ds-radius-lg); display: grid; gap: 6px; font-size: var(--ds-font-size-md); background: var(--ds-danger-wash); color: var(--ds-danger); white-space: pre-line; }
.se-blocked-list { margin: 0; padding-left: 18px; display: grid; gap: 6px; overflow-wrap: anywhere; }
.se-blocked-list li { display: flex; flex-wrap: wrap; align-items: center; gap: 6px; }
.se-open-blocker { min-height: 44px; } /* touch hit area: directors use phones */
.se-inline-error {
  margin: 6px 0 10px;
  padding: 8px 12px;
  background: var(--ds-danger-wash);
  border: 1px solid var(--ds-danger-wash);
  border-radius: 8px;
  color: var(--ds-danger);
  font-size: 0.85em;
}
.se-charge-preview {
  margin: 12px 0 14px;
  padding: 12px 14px;
  border-radius: 10px;
  display: flex;
  flex-wrap: wrap;
  align-items: baseline;
  gap: 8px 12px;
  border: 1px solid transparent;
  transition: background 0.15s ease, border-color 0.15s ease;
}
.se-charge-label { font-size: 0.85em; font-weight: 600; color: var(--ds-ink-mute); min-width: 64px; }
.se-charge-value { font-size: 1.25rem; font-weight: 700; letter-spacing: 0.3px; }
.se-charge-delta { font-size: 0.85em; font-weight: 600; }
.se-charge-hint { width: 100%; font-size: 0.78em; color: var(--ds-ink-mute); }
.se-charge-empty { font-size: 0.9em; color: var(--ds-ink-mute); font-style: italic; }
.se-charge-standard { background: var(--ds-canvas-soft); border-color: var(--ds-canvas-soft); }
.se-charge-standard .se-charge-value { color: var(--ds-ink-mute); }
.se-charge-higher { background: var(--ds-warning-wash); border-color: var(--ds-warning-wash); }
.se-charge-higher .se-charge-value { color: var(--ds-danger); }
.se-charge-higher .se-charge-delta { color: var(--ds-danger); }
.se-charge-lower { background: var(--ds-canvas-soft); border-color: var(--ds-canvas-soft); }
.se-charge-lower .se-charge-value { color: var(--ds-ink-mute); }
.se-charge-lower .se-charge-delta { color: var(--ds-ink-mute); }
.se-charge-neutral { background: var(--ds-canvas-soft); border-color: var(--ds-canvas-soft); }

@media (max-width: 520px) {
  .se-action-grid-compact { grid-template-columns: repeat(2, minmax(0, 1fr)); }
  .se-time-grid { grid-template-columns: 1fr; }
}
</style>
