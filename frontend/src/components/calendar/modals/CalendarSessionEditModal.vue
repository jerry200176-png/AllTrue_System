<!--
  CalendarSessionEditModal（#740 Modals — 單堂檢視 / 編輯）
  Presentational：僅在 editingCourseId 時顯示。建立新課程走 UniversalClassScheduler。
  5 props：show / form / ratePer2h / session / options（Meta/Linear 分組）。
  CSS 自 SmartCalendar.vue 搬移（session-info / schedule-actions / eval-summary / conflict）。
-->
<template>
  <DetailSheet
    :open="show"
    :title="session.isTeacher ? '單堂詳細資訊' : '單堂檢視'"
    content-class="session-edit-modal"
    :close-button-attrs="{ 'aria-label': '關閉單堂檢視', 'data-testid': 'calendar-session-close', class: 'tw:flex tw:size-11 tw:items-center tw:justify-center tw:rounded-full tw:border-0 tw:bg-transparent' }"
    @close-auto-focus="$emit('close-auto-focus', $event)"
    @update:open="open => { if (!open) $emit('close'); }"
  >
    <div class="session-edit-body">
      <div v-if="session.actionDate" class="session-info-card">
        <div v-if="session.studentName" class="tw:mb-2 tw:min-w-0 tw:break-words">
          <p class="tw:m-0 tw:text-tpl-list tw:font-semibold" data-testid="calendar-session-student">{{ session.studentName }}</p>
          <p v-if="session.subjectLabel" class="tw:m-0 tw:text-tpl-body tw:text-tpl-secondary">{{ session.subjectLabel }}</p>
        </div>
        <div class="session-info-row">
          <span class="session-info-key">本堂日期</span>
          <span class="session-info-val"><strong>{{ session.actionDate }}</strong>（{{ session.dayName }}）</span>
        </div>
        <div class="session-info-row">
          <span class="session-info-key">上課時間</span>
          <span class="session-info-val">{{ form.start_time }} ~ {{ session.endTime }}（{{ form.duration_hours }} 小時）</span>
        </div>
        <div v-if="session.branchName || session.roomName" class="session-info-row">
          <span class="session-info-key">分校／教室</span>
          <span class="session-info-val">{{ [session.branchName, session.roomName].filter(Boolean).join(' · ') }}</span>
        </div>
        <div v-if="session.rollCallStatus" class="session-info-row">
          <span class="session-info-key">點名狀態</span>
          <span class="session-info-val session-rc-val">
            <span :class="['rc-tag', `rc-${session.rollCallStatus.kind}`]" style="position: static; margin-right: 6px;">{{ session.rollCallStatus.label }}</span>
            <span>{{ session.rollCallStatus.text }}</span>
          </span>
        </div>
        <div v-if="!session.isTeacher && form.class_type === 'tutoring'" class="session-info-row">
          <span class="session-info-key">本堂費用</span>
          <span class="session-info-val" data-testid="calendar-tutoring-no-fee">輔導課不另收費</span>
        </div>
        <div v-else-if="!session.isTeacher && session.chargeDisplay" class="session-info-row">
          <span class="session-info-key">本堂費用</span>
          <span class="session-info-val">
            <strong>NT$ {{ session.chargeDisplay.value.toLocaleString() }}</strong>
            <span v-if="session.chargeDisplay.isAdjusted" class="session-charge-adjusted">（已依實際時長調整）</span>
            <span v-else class="session-charge-standard">（標準費用）</span>
          </span>
        </div>
      </div>
      <p class="hint occurrence-hint">
        {{ session.isTeacher ? '查看本堂課詳細設定。如需點名或填寫評量請使用下方按鈕。' : '僅可進行單堂操作（請假／調課／加課）。如需修改整門課設定，請至「課程管理」。' }}
      </p>

      <div v-if="session.conflictWarning" class="conflict-box conflict-box-prominent">
        <span class="material-symbols-outlined conflict-icon">warning</span>
        <div>
          <strong>衝堂警告</strong>
          <p>{{ session.conflictWarning }}</p>
        </div>
      </div>

      <div class="schedule-actions-box">
        <div class="schedule-actions-title">{{ session.isTeacher ? '快速前往' : '單堂操作' }}</div>
        <div class="schedule-actions-btns">
          <template v-if="!session.isTeacher">
            <Button type="button" variant="outline" :class="control.row" class="action-btn leave" @click="$emit('leave')">📋 請假</Button>
            <Button type="button" variant="outline" :class="control.row" class="action-btn reschedule" @click="$emit('reschedule')">{{ session.featureSubstituteV2 ? '調課或換老師' : '🔄 調課' }}</Button>
          </template>
          <Button type="button" variant="outline" :class="control.row" class="action-btn attendance" data-testid="calendar-goto-attendance" @click="$emit('goto-attendance')">✓ 出缺勤</Button>
          <Button type="button" variant="outline" :class="control.row" v-if="!session.isTeacher" class="action-btn" data-testid="calendar-all-lessons" @click="$emit('all-lessons')">📋 看全部堂次</Button>
          <Button type="button" variant="outline" :class="control.row" v-if="session.canViewHistory" class="action-btn" data-testid="calendar-session-history" @click="$emit('history')">異動紀錄</Button>
          <Button type="button" variant="outline" :class="control.row" v-if="session.isTeacher" class="action-btn learning" data-testid="calendar-goto-learning" @click="$emit('goto-learning')">✎ 學習評量</Button>
          <Button type="button" variant="outline" :class="control.row"
            v-if="!session.isTeacher && !session.featureSubstituteV2"
            class="action-btn substitute"
            @click="$emit('substitute')"
          >👤 換代課老師</Button>
          <Button type="button" variant="outline" :class="control.row"
            v-if="!session.isTeacher && session.canCancelSession"
            class="action-btn cancel-session"
            @click="$emit('show-cancel-confirm')"
          >🚫 取消本堂</Button>
          <Button type="button" variant="outline" :class="control.row"
            v-if="!session.isTeacher && session.canMoveContract"
            class="action-btn move-contract"
            data-testid="calendar-move-contract"
            @click="$emit('open-move-contract')"
          >↪ 改到其他合約</Button>
        </div>
        <div v-if="!session.isTeacher && session.moveContract?.open" class="session-recovery" data-testid="calendar-move-contract-panel">
          <strong>把本堂改到同學生的其他合約</strong>
          <span v-if="session.moveContract.loading">載入合約中…</span>
          <span v-else-if="!session.moveContract.targets.length">沒有其他可選的合約</span>
          <template v-else>
            <label for="move-contract-target">目標合約</label>
            <select id="move-contract-target" v-model="session.moveContract.targetId">
              <option value="">請選擇</option>
              <option v-for="t in session.moveContract.targets" :key="t.id" :value="t.id">
                {{ t.other_subject ? '改成' + (t.subject_name || '另一科') + '課（共用堂數）｜' : '' }}#{{ t.id }}｜{{ t.start_date || '—' }} ~ {{ t.end_date || '—' }}｜已用 {{ t.used_sessions }}／{{ t.session_count }}｜剩 {{ t.remaining_sessions }}{{ t.closed ? '（已結束）' : '' }}
              </option>
            </select>
            <label for="move-contract-reason">改派原因（必填）</label>
            <input id="move-contract-reason" v-model="session.moveContract.reason" maxlength="255" placeholder="例如：續約後堂次掛錯合約" />
            <button
              class="action-btn move-contract"
              data-testid="calendar-move-contract-submit"
              :disabled="!session.moveContract.targetId || !session.moveContract.reason?.trim() || session.moveContract.submitting"
              @click="$emit('submit-move-contract')"
            >{{ session.moveContract.submitting ? '處理中...' : '確認改派' }}</button>
          </template>
        </div>
        <div v-if="!session.isTeacher && session.cancelState.show" class="cancel-session-confirm">
          <p data-testid="calendar-cancel-target">確定取消 {{ session.cancelTargetLabel }} 這堂課？<br><small>取消後仍可從本視窗安全復原；系統會先檢查是否有新變更或衝堂。</small></p>
          <div class="cancel-session-confirm-btns">
            <button class="action-btn" style="background:var(--ds-canvas-soft);color:var(--ds-ink);" @click="$emit('dismiss-cancel-confirm')">不取消</button>
            <button class="action-btn cancel-session" :disabled="session.cancelState.loading" @click="$emit('confirm-cancel')">
              {{ session.cancelState.loading ? '處理中...' : '確定取消本堂' }}
            </button>
          </div>
        </div>
        <template v-if="!session.isTeacher">
          <div v-if="session.recovery?.loading" class="session-recovery session-recovery--loading">正在檢查是否可安全復原…</div>
          <div v-else-if="session.recovery?.available" class="session-recovery" role="status">
            <strong>這堂課可安全復原</strong>
            <span>取消前狀態：{{ session.recovery.previousStatusLabel || session.recovery.previous_status }}</span>
            <span class="session-recovery-impact">會同步排課、評量／點名與堂數</span>
            <label for="session-recovery-reason">復原原因</label>
            <input id="session-recovery-reason" v-model="session.recovery.reason" maxlength="255" placeholder="例如：主任誤取消" />
            <button class="action-btn restore-session" :disabled="!session.recovery.reason?.trim() || session.recovery.submitting" @click="$emit('restore-session')">
              {{ session.recovery.submitting ? '復原中...' : '↩ 復原上一個變更' }}
            </button>
          </div>
        </template>
      </div>

      <div class="modal-form-sections course-ref-section">
        <div class="form-section-label">課程資料（僅供參考）</div>
        <p class="course-ref-hint">
          {{ session.isTeacher ? '以下為基本課程設定。' : '以下為整門課設定，不可在此修改。如需調整請至「課程管理」。' }}
        </p>
        <div class="ref-grid">
          <div class="form-group">
            <label for="lesson-detail-student">學生</label>
            <SearchableSelect
              input-id="lesson-detail-student"
              v-model="form.student_id"
              :options="options.studentSelectOptions"
              disabled
              placeholder="輸入學生姓名搜尋..."
            />
          </div>
          <div class="form-group">
            <label for="lesson-detail-subject">科目</label>
            <select id="lesson-detail-subject" v-model="form.subject" disabled>
              <option v-for="s in options.subjectOptions" :key="s.value" :value="s.value">{{ s.label }}</option>
            </select>
          </div>
          <div class="form-group">
            <label for="lesson-detail-teacher-id">老師</label>
            <select id="lesson-detail-teacher-id" v-model="form.teacher_id" disabled @change="$emit('teacher-change')">
              <option value="">請選擇</option>
              <option v-for="t in options.teachers" :key="t.id" :value="t.id">{{ t.username }}</option>
            </select>
          </div>
          <div class="form-group">
            <label for="lesson-detail-class-type">類型</label>
            <select id="lesson-detail-class-type" v-model="form.class_type" disabled>
              <option value="one_on_one">一對一</option>
              <option value="one_on_two">一對二</option>
              <option value="one_on_three">一對三</option>
              <option value="tutoring">輔導</option>
              <option value="trial">試聽</option>
            </select>
          </div>
        </div>

        <template v-if="!session.isTeacher">
          <div class="form-section-label">時段與費用</div>
          <div class="ref-grid">
            <div class="form-group">
              <label>課程時長</label>
              <p class="computed-time">{{ form.duration_hours }} 小時</p>
            </div>
            <div class="form-group">
              <label>一堂課費用</label>
              <p class="computed-time">${{ ratePer2h }}</p>
            </div>
          </div>

          <div class="form-section-label">繳費狀態（僅供參考）</div>
          <div class="ref-grid">
            <div class="form-group">
              <label for="lesson-detail-payment-type">繳費方式</label>
              <select id="lesson-detail-payment-type" v-model="form.payment_type" disabled>
                <option value="session">堂數制</option>
                <option value="monthly">月結</option>
              </select>
            </div>
            <template v-if="form.payment_type === 'monthly'">
              <div class="form-group">
                <label for="lesson-detail-settlement-day">結算日</label>
                <select id="lesson-detail-settlement-day" v-model.number="form.settlement_day" disabled>
                  <option :value="null">請選擇</option>
                  <option v-for="day in options.settlementDayOptions" :key="day" :value="day">每月 {{ day }} 號</option>
                </select>
              </div>
              <div class="form-group">
                <label for="lesson-detail-monthly-sessions">本月預排堂數</label>
                <input id="lesson-detail-monthly-sessions" v-model.number="form.monthly_sessions" type="number" min="1" disabled />
              </div>
            </template>
            <div v-if="form.payment_type === 'session'" class="form-group">
              <label for="lesson-detail-remaining-sessions">剩餘堂數</label>
              <input id="lesson-detail-remaining-sessions" v-model.number="form.remaining_sessions" type="number" disabled />
            </div>
          </div>
        </template>
      </div>

      <section ref="evaluationSection" tabindex="-1" aria-label="評量紀錄">
        <div v-if="session.evalStatus === 'loading'" class="eval-loading" role="status">載入評量紀錄中…</div>
        <div v-else-if="session.evalStatus === 'error'" class="tw:flex tw:flex-wrap tw:items-center tw:justify-between tw:gap-2 tw:p-2">
          <p class="tw:m-0 tw:text-tpl-body" role="alert">評量紀錄載入失敗</p>
          <Button type="button" variant="outline" :class="control.row" @click="evaluationSection?.focus(); $emit('retry-evaluations')">
            重新載入評量
          </Button>
        </div>
        <p v-else-if="session.evalStatus === 'unavailable'" class="tw:m-0 tw:p-2 tw:text-tpl-body" role="alert">
          評量紀錄無法查看，請確認登入狀態與存取權限。
        </p>
        <div v-else-if="session.evalRecords.length > 0" class="eval-summary-box">
          <div class="eval-summary-title">評量表紀錄（今日前已上課程）</div>
          <table class="eval-summary-table">
            <thead>
              <tr><th>日期</th><th>科目</th><th>老師</th><th>狀態</th></tr>
            </thead>
            <tbody>
              <tr v-for="ev in session.evalRecords" :key="ev.id">
                <td>{{ ev.session_date }}</td>
                <td>{{ ev.subject }}</td>
                <td>{{ ev.teacher_name }}</td>
                <td>
                  <span :class="['eval-status-tag', ev.status]">
                    {{ ev.status_label }}
                  </span>
                </td>
              </tr>
            </tbody>
          </table>
          <div v-if="parentFeedbackRecords.length > 0" class="eval-feedback-box" data-testid="calendar-parent-feedback">
            <div class="eval-feedback-head">
              <span class="eval-summary-title tw:m-0">家長留言（{{ parentFeedbackRecords.length }} 則）</span>
              <Button
                type="button"
                variant="outline"
                :class="control.row"
                data-testid="calendar-goto-parent-messages"
                @click="$emit('goto-parent-messages')"
              >
                {{ session.isTeacher ? '前往家長回覆' : '前往家長留言' }}
              </Button>
            </div>
            <ul class="eval-feedback-list">
              <li v-for="ev in parentFeedbackRecords" :key="`fb-${ev.id}`" class="eval-feedback-item">
                <div class="eval-feedback-meta">
                  <span>{{ ev.session_date }}</span>
                  <span v-if="isFeedbackUnread(ev)" class="eval-feedback-badge eval-feedback-badge--unread">新留言</span>
                  <span v-else-if="ev.parent_feedback?.awaiting_staff_reply" class="eval-feedback-badge">尚未回覆</span>
                  <span v-else class="eval-feedback-badge eval-feedback-badge--replied">已回覆</span>
                </div>
                <p class="eval-feedback-content">{{ ev.parent_feedback.content }}</p>
              </li>
            </ul>
          </div>
        </div>
        <div v-else-if="session.evalStatus === 'ready'" class="eval-empty">（尚無評量紀錄）</div>
      </section>

    </div>
    <template #footer>
      <Alert v-if="session.exceptionDeleteError" tone="danger" role="alert" class="tw:text-tpl-body">
        {{ session.exceptionDeleteError }}
      </Alert>
      <div class="actions session-edit-actions">
        <template v-if="!session.isTeacher">
          <button v-if="session.editingException && session.editingExceptionIsExtra" class="danger" @click="$emit('cancel-makeup')">取消補課</button>
          <button v-if="session.canDeleteException && !session.editingExceptionIsExtra" class="danger" :disabled="session.deletingException" @click="$emit('delete-exception')">
            {{ session.deletingException ? '刪除中…' : '刪除此調課' }}
          </button>
        </template>
        <div style="flex:1"></div>
        <Button type="button" variant="outline" :class="control.row" class="ghost" @click="$emit('close')">關閉</Button>
      </div>
    </template>
  </DetailSheet>
</template>

<script setup>
import { computed, ref } from 'vue';
import { Alert } from '../../ui/alert';
import { Button } from '../../ui/button';
import { control } from '../../ui/page/tones.js';
import DetailSheet from '../../app-overlay/DetailSheet.vue';
import SearchableSelect from '../../SearchableSelect.vue';

const props = defineProps({
  show: { type: Boolean, default: false },
  form: { type: Object, required: true },
  ratePer2h: { type: Number, default: 0 },
  session: {
    type: Object,
    default: () => ({
      actionDate: '',
      dayName: '',
      endTime: '',
      chargeDisplay: null,
      conflictWarning: null,
      isTeacher: false,
      featureSubstituteV2: false,
      canCancelSession: false,
      cancelTargetLabel: '',
      cancelState: { show: false, loading: false },
      recovery: { loading: false, available: false, reason: '', submitting: false },
      editingException: false,
      editingExceptionIsExtra: false,
      evalRecords: [],
      evalStatus: 'idle',
      roomName: '',
      branchName: '',
      rollCallStatus: null,
    }),
  },
  options: {
    type: Object,
    default: () => ({
      studentSelectOptions: [],
      subjectOptions: [],
      teachers: [],
      settlementDayOptions: [],
    }),
  },
});
const evaluationSection = ref(null);
const parentFeedbackRecords = computed(() =>
  (props.session?.evalRecords || []).filter((ev) => Boolean(ev?.parent_feedback?.content))
);
const isFeedbackUnread = (ev) =>
  props.session?.isTeacher
    ? Boolean(ev?.parent_feedback?.unread_for_teacher)
    : Boolean(ev?.parent_feedback?.unread_for_director);
defineEmits([
  'close', 'close-auto-focus', 'leave', 'reschedule', 'substitute', 'substitute-v2', 'goto-attendance', 'goto-learning', 'goto-parent-messages', 'all-lessons', 'history',
  'show-cancel-confirm', 'dismiss-cancel-confirm', 'confirm-cancel',
  'restore-session', 'open-move-contract', 'submit-move-contract',
  'delete-exception', 'cancel-makeup', 'teacher-change', 'retry-evaluations',
]);
</script>

<style scoped>
.conflict-box {
  background: var(--ds-danger-wash);
  border: 1px solid var(--ds-danger);
  border-radius: 8px;
  padding: 12px 14px;
  margin-bottom: 16px;
  color: var(--ds-danger-text);
  font-size: var(--tpl-text-caption);
  line-height: 1.5;
}
.conflict-box-prominent {
  display: flex;
  align-items: flex-start;
  gap: 12px;
  background: var(--ds-danger-wash);
  border: 2px solid var(--ds-danger);
  padding: 14px 16px;
  margin-bottom: 16px;
  border-radius: 8px;
  color: var(--ds-danger-text);
  font-size: var(--tpl-text-body);
  line-height: 1.5;
}
.conflict-box-prominent strong { font-size: var(--tpl-text-body); }
.conflict-box-prominent p { margin: 4px 0 0 0; font-size: var(--tpl-text-caption); line-height: 1.45; }
.conflict-icon { font-size: 20px; line-height: 1; flex-shrink: 0; }
.occurrence-hint { margin: 0 0 12px 0; padding: 8px 10px; background: var(--ds-canvas-soft, var(--ds-canvas-soft)); color: var(--ds-ink-mute, var(--ds-ink-mute)); border-radius: 6px; font-size: var(--tpl-text-caption); }
.session-info-card {
  background: var(--ds-canvas-soft);
  border: 1px solid var(--ds-border);
  border-radius: 8px;
  padding: 12px 14px;
  margin-bottom: 12px;
}
.session-info-row {
  display: flex;
  align-items: baseline;
  gap: 10px;
  padding: 3px 0;
}
.session-info-key {
  font-size: var(--tpl-text-caption);
  font-weight: 600;
  color: var(--ds-ink);
  min-width: 60px;
  flex-shrink: 0;
}
.session-info-val {
  font-size: var(--tpl-text-body);
  color: var(--ds-ink);
}
.session-charge-adjusted {
  margin-left: 6px;
  font-size: var(--tpl-text-caption);
  color: var(--ds-danger-text);
  font-weight: 600;
}
.session-charge-standard {
  margin-left: 6px;
  font-size: var(--tpl-text-caption);
  color: var(--ds-ink-mute);
}
.course-ref-section {
  background: var(--ds-canvas);
  border: 1px solid var(--ds-canvas-soft);
  border-radius: 8px;
  padding: 0 12px 12px;
  margin-top: 12px;
}
.course-ref-hint {
  font-size: var(--tpl-text-caption);
  color: var(--ds-ink-mute);
  margin: 0 0 8px 0;
  line-height: 1.4;
}
.modal-form-sections { margin-top: 4px; }
.ref-grid {
  display: grid;
  grid-template-columns: 1fr 1fr;
  gap: 16px;
}
.form-section-label {
  font-size: var(--tpl-text-caption);
  font-weight: 600;
  line-height: 1.4;
  color: var(--text-light);
  letter-spacing: 0.04em;
  margin: 20px 0 10px 0;
  padding-bottom: 6px;
  border-bottom: 1px solid var(--border-color);
}
.form-section-label:first-child { margin-top: 0; }
.modal-form-sections .form-group { margin-bottom: 0; }
.modal-form-sections label {
  display: block;
  font-size: var(--tpl-text-caption);
  font-weight: 600;
  line-height: 1.4;
  margin-bottom: 6px;
  color: var(--text-color);
}
.modal-form-sections select,
.modal-form-sections input {
  font-size: var(--tpl-text-body);
  line-height: 1.4;
  padding: 8px 10px;
  width: 100%;
}
.computed-time {
  margin: 0;
  padding: 10px 12px;
  background: var(--bg-muted, var(--ds-canvas-soft));
  border-radius: 8px;
  font-weight: 600;
  font-size: var(--tpl-text-body);
  line-height: 1.4;
  color: var(--text);
}
.schedule-actions-box {
  margin-top: 16px;
  padding: 12px;
  background: var(--ds-canvas-soft);
  border-radius: 8px;
  border: 1px solid var(--ds-canvas-soft);
}
.schedule-actions-title {
  font-size: var(--tpl-text-caption);
  font-weight: 700;
  color: var(--ds-ink-mute);
  margin-bottom: 8px;
}
.schedule-actions-btns {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(min(100%, 8rem), 1fr));
  gap: 8px;
}
.schedule-actions-btns .action-btn {
  min-height: 44px;
  height: auto;
  white-space: normal;
  overflow-wrap: anywhere;
}
.action-btn {
  flex: 1;
  min-width: 0;
  padding: 8px 12px;
  border: 2px solid transparent;
  border-radius: 8px;
  font-size: var(--tpl-text-caption);
  font-weight: 600;
  cursor: pointer;
  transition: all 0.2s;
  text-align: center;
  font-family: inherit;
  line-height: 1.4;
}
.action-btn.leave { background: var(--ds-warning-wash); color: var(--ds-primary-text); border-color: var(--ds-warning); }
.action-btn.leave:hover { background: var(--ds-warning-wash); }
.action-btn.attendance { background: var(--ds-success-wash); color: var(--ds-success-text); border-color: var(--ds-success-text); }
.action-btn.attendance:hover { background: var(--ds-success-wash); }
.action-btn.learning { background: var(--ds-primary-wash); color: var(--ds-primary-text); border-color: var(--ds-primary-wash); }
.action-btn.learning:hover { background: var(--ds-canvas-soft); }
.action-btn.reschedule { background: var(--ds-canvas-soft); color: var(--ds-ink-mute); border-color: var(--ds-ink-mute); }
.action-btn.reschedule:hover { background: var(--ds-canvas-soft); }
.action-btn.substitute { background: var(--ds-canvas-soft); color: var(--ds-ink); border-color: var(--ds-ink-mute); }
.action-btn.substitute:hover { background: var(--ds-canvas-soft); }
.action-btn.cancel-session { background: var(--ds-danger-wash); color: var(--ds-danger-text); border-color: var(--ds-danger-text); }
.action-btn.cancel-session:hover:not(:disabled) { background: var(--ds-danger-wash); }
.action-btn.cancel-session:disabled { opacity: 0.6; cursor: not-allowed; }

.session-rc-val {
  display: inline-flex;
  align-items: center;
}
.rc-tag {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  font-size: var(--tpl-text-caption);
  font-weight: 700;
  line-height: 1;
  padding: 2px 6px;
  border-radius: 4px;
}
.rc-done { background: var(--ds-success); color: var(--ds-canvas); }
.rc-missed { background: var(--ds-warning); color: var(--ds-canvas); }
.rc-leave { background: var(--ds-ink-mute); color: var(--ds-canvas); }
.rc-cancelled { background: var(--ds-ink-secondary); color: var(--ds-canvas); }
.rc-pending { background: var(--ds-canvas-soft); color: var(--ds-ink-mute); }
.cancel-session-confirm {
  margin-top: 10px;
  padding: 12px 14px;
  background: var(--ds-danger-wash);
  border: 1.5px solid var(--ds-danger);
  border-radius: 8px;
  font-size: var(--tpl-text-caption);
  color: var(--ds-danger-text);
}
.cancel-session-confirm p { margin: 0 0 10px; line-height: 1.5; }
.cancel-session-confirm small { color: var(--ds-ink); }
.cancel-session-confirm-btns { display: flex; gap: 8px; }
.session-recovery {
  display: grid;
  gap: 6px;
  margin-top: 10px;
  padding: 12px;
  border: 1px solid var(--ds-success);
  border-radius: 8px;
  background: var(--ds-success-wash);
  color: var(--ds-ink);
  font-size: var(--tpl-text-caption);
}
.session-recovery--loading { color: var(--ds-ink-mute); border-color: var(--ds-ink-mute); background: var(--ds-canvas); }
.session-recovery-impact { color: var(--ds-ink-mute); }
.session-recovery input { width: 100%; padding: 8px 10px; border: 1px solid var(--ds-hairline); border-radius: 6px; }
.restore-session { background: var(--ds-success-wash); color: var(--ds-success-text); border-color: var(--ds-success-text); }
.restore-session:disabled { opacity: 0.6; cursor: not-allowed; }
.eval-summary-box {
  margin-top: 16px;
  padding: 12px;
  background: var(--ds-canvas-soft, var(--ds-canvas-soft));
  border-radius: 8px;
  border: 1px solid var(--ds-hairline, var(--ds-canvas-soft));
}
.eval-summary-title {
  font-size: var(--tpl-text-caption);
  font-weight: 700;
  color: var(--ds-ink, var(--ds-ink));
  margin-bottom: 8px;
}
.eval-summary-table {
  width: 100%;
  border-collapse: collapse;
  font-size: var(--tpl-text-caption);
}
.eval-summary-table th, .eval-summary-table td {
  padding: 4px 8px;
  text-align: left;
  border-bottom: 1px solid var(--ds-hairline, var(--ds-canvas-soft));
}
.eval-summary-table th { color: var(--ds-ink-mute); font-weight: 600; font-size: var(--tpl-text-caption); }
.eval-status-tag { display: inline-block; padding: 1px 8px; border-radius: 10px; font-size: var(--tpl-text-caption); font-weight: 600; }
.eval-status-tag.approved { background: var(--ds-success-wash); color: var(--ds-success-text); }
.eval-status-tag.pending { background: var(--ds-warning-wash); color: var(--ds-primary-text); }
.eval-loading, .eval-empty {
  padding: 8px;
  font-size: var(--tpl-text-caption);
  color: var(--ds-ink-mute);
}
.eval-empty { color: var(--ds-ink-mute); }
.eval-feedback-box {
  margin-top: 12px;
  padding-top: 12px;
  border-top: 1px solid var(--ds-hairline);
}
.eval-feedback-head {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: 8px;
  margin-bottom: 8px;
}
.eval-feedback-list {
  list-style: none;
  margin: 0;
  padding: 0;
  display: grid;
  gap: 8px;
}
.eval-feedback-item {
  padding: var(--ds-space-2) var(--ds-space-3);
  border-radius: var(--ds-radius-lg);
  border: 1px solid var(--ds-hairline);
  background: var(--ds-canvas);
}
.eval-feedback-meta {
  display: flex;
  align-items: center;
  gap: var(--ds-space-2);
  font-size: var(--ds-font-size-xs);
  color: var(--ds-ink-secondary);
  margin-bottom: var(--ds-space-1);
}
.eval-feedback-badge {
  display: inline-flex;
  align-items: center;
  padding: 2px var(--ds-space-2);
  border-radius: var(--ds-radius-pill);
  font-size: var(--ds-font-size-xs);
  font-weight: 600;
  background: var(--ds-warning-wash);
  color: var(--ds-warning-text);
}
.eval-feedback-badge--unread {
  background: var(--ds-primary-wash);
  color: var(--ds-primary-text);
}
.eval-feedback-badge--replied {
  background: var(--ds-surface-2);
  color: var(--ds-ink-secondary);
}
.eval-feedback-content {
  margin: 0;
  font-size: var(--ds-font-size-sm);
  color: var(--ds-ink);
  white-space: pre-wrap;
  word-break: break-word;
}
.session-edit-actions {
  width: 100%;
  display: flex;
  align-items: center;
  gap: 10px;
  margin: 0;
  padding: 0;
  border: 0;
}
@media (max-width: 768px) {
  .ref-grid { grid-template-columns: 1fr; }
  .session-edit-actions { padding-bottom: env(safe-area-inset-bottom, 0px); }
}
</style>
