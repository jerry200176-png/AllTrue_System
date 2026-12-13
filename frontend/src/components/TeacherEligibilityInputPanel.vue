<template>
  <section ref="panel" class="eligibility-input-panel tw:rounded-xl tw:border tw:bg-card tw:p-4" aria-labelledby="payroll-input-heading">
    <div class="tw:flex tw:flex-wrap tw:items-center tw:justify-between tw:gap-2">
      <div>
        <h3 id="payroll-input-heading" class="tw:text-tpl-list tw:font-semibold">資料補登與審核</h3>
        <p v-if="!loading && !loadError && queueItems.length" class="tw:text-tpl-body tw:text-tpl-secondary">
          待你處理 {{ pendingCount }} 筆，全部 {{ queueItems.length }} 筆
        </p>
      </div>
      <div class="tw:flex tw:flex-wrap tw:gap-2">
        <Button v-if="!loadError" type="button" variant="ghost" class="tw:min-h-11" :disabled="busy" @click="loadInputs">更新待辦</Button>
        <Button data-payroll-add type="button" class="tw:min-h-11" :disabled="busy || !!loadError || !teachers.length" @click="addEntry">
          <Plus class="tw:size-4" aria-hidden="true" />新增一筆
        </Button>
      </div>
    </div>
    <p v-if="!teachers.length" class="tw:mt-2 tw:text-tpl-body tw:text-tpl-secondary">目前沒有可選的正職老師，請確認分校和搜尋條件。</p>
    <p v-if="message" class="tw:mt-2 tw:text-tpl-body" role="status">{{ message }}</p>
    <p v-if="actionError" class="tw:mt-2 tw:text-tpl-body tw:text-destructive" role="alert">{{ actionError }}</p>
    <div v-if="loadError" class="tw:mt-2 tw:flex tw:flex-wrap tw:items-center tw:gap-2" role="alert">
      <span class="tw:text-tpl-body tw:text-destructive">{{ loadError }}</span>
      <Button data-payroll-retry variant="outline" type="button" class="tw:min-h-11" @click="loadInputs">重試</Button>
    </div>
    <p v-else-if="loading" role="status" class="tw:mt-2 tw:text-tpl-body tw:text-tpl-secondary">載入待辦中…</p>
    <p v-else-if="!queueItems.length" class="tw:mt-2 tw:text-tpl-body tw:text-tpl-secondary">{{ filtering ? '查無符合的補登資料' : '本月尚無補登資料' }}</p>
    <div v-else>
      <Button v-if="completedCount && !filtering" type="button" variant="ghost" class="tw:mt-1 tw:min-h-11"
        :aria-expanded="showCompleted" aria-controls="payroll-queue" @click="showCompleted = !showCompleted">
        {{ showCompleted ? '收起' : '查看' }}已處理 {{ completedCount }} 筆
      </Button>
      <ul id="payroll-queue" class="tw:mt-2 tw:divide-y">
        <li v-for="item in visibleItems" :key="item.key" class="tw:flex tw:flex-wrap tw:items-center tw:justify-between tw:gap-x-4 tw:gap-y-2 tw:py-3 tw:last:pb-0">
          <div class="tw:min-w-0 tw:flex-1 tw:basis-60 tw:text-tpl-body tw:tabular-nums tw:[overflow-wrap:anywhere]">
            <div class="tw:flex tw:flex-wrap tw:items-baseline tw:gap-x-3 tw:gap-y-1">
              <strong>{{ item.title }}</strong>
              <span :class="item.tone === 'done' ? 'tw:text-tpl-secondary' : 'tw:font-medium tw:text-primary'">{{ item.statusLabel }}</span>
            </div>
            <p>{{ item.subtitle }}</p>
            <p v-if="item.description" class="tw:text-tpl-secondary">{{ item.description }}</p>
          </div>
          <div v-if="item.canEdit || item.canWithdraw || item.action" class="tw:flex tw:flex-wrap tw:gap-2" role="group" :aria-label="item.title + ' ' + item.subtitle">
            <Button v-if="item.canEdit" :data-payroll-edit="item.key" type="button" variant="outline" class="tw:min-h-11" :disabled="busy || !validId(item.id) || !teachers.length" @click="startEdit(item)">修改</Button>
            <Button v-if="item.canWithdraw" type="button" variant="ghost" class="tw:min-h-11" :disabled="busy || !validId(item.id)" @click="act(item, true)">{{ item.tone === 'done' ? '退回' : '撤回' }}</Button>
            <Button v-if="item.action" type="button" class="tw:min-h-11" :disabled="busy || !validId(item.id)" @click="act(item)">{{ actions[item.action].label }}</Button>
            <span v-if="busyKey === item.key" class="tw:self-center tw:text-tpl-body" role="status">處理中…</span>
          </div>
        </li>
      </ul>
    </div>

    <FormDialog
      :open="editorOpen"
      :title="editingKey ? '修改' + formTitle : '新增一筆'"
      :description="periodLabel"
      :dirty="dirty"
      :loading="saving"
      :submit-disabled="!teachers.length"
      :submit-label="editingKey ? '儲存修改' : '送出待審核'"
      @update:open="editorOpen = $event"
      @close-auto-focus="restoreEditorFocus"
      @submit="submitForm"
    >
      <fieldset class="data-form tw:min-w-0 tw:tabular-nums" :disabled="saving">
        <label v-if="!editingKey">資料類型
          <select v-model="formType" aria-label="資料類型">
            <option value="achievement">升學成果／年度績優</option>
            <option value="deduction">扣除案件</option>
            <option value="allowance">行政加給</option>
            <option value="cash">現金加扣款</option>
          </select>
        </label>

        <template v-if="formType === 'event'">
          <label>資料類型
            <select v-model="eventForm.event_type">
              <option value="leave">請假／補課抵扣</option>
              <option value="holiday">假日曆補登（少用）</option>
              <option value="official_closure">官方活動／統一公休（少用）</option>
            </select>
          </label>
          <p class="field-hint">{{ eventHint }}</p>
          <label v-if="eventForm.event_type === 'leave'">老師
            <select v-model="eventForm.teacher_id" required>
              <option value="">請選擇老師</option>
              <option v-for="teacher in teachers" :key="teacher.teacher_id" :value="teacher.teacher_id">{{ teacher.teacher_name }}（{{ teacher.teacher_id }}）</option>
            </select>
          </label>
          <div class="form-two-col">
            <label>日期
              <input v-model="eventForm.event_date" type="date" required />
            </label>
            <label v-if="eventForm.event_type === 'leave'">請假時數
              <input v-model="eventForm.hours" type="number" min="0" step="0.5" required />
            </label>
          </div>
          <label v-if="eventForm.event_type === 'leave'">假別
            <input v-model.trim="eventForm.leave_type" placeholder="例：特休、假日假、事假" />
          </label>
          <div v-if="eventForm.event_type === 'leave'" class="form-two-col">
            <label>假日假可抵時數
              <input v-model="eventForm.holiday_leave_hours" type="number" min="0" step="0.5" placeholder="沒有則留白" />
            </label>
            <label>補課狀態
              <select v-model="eventForm.makeup_completed">
                <option value="">尚未確認</option>
                <option value="true">已完成補課</option>
                <option value="false">未完成補課</option>
              </select>
            </label>
          </div>
          <label>佐證／備註
            <textarea v-model.trim="eventForm.evidence" rows="2" placeholder="可填公告編號、檔案名稱、補課紀錄或備註"></textarea>
          </label>
        </template>

        <template v-else-if="formType === 'achievement'">
          <label>老師
            <select v-model="achievementForm.teacher_id" required>
              <option value="">請選擇老師</option>
              <option v-for="teacher in teachers" :key="teacher.teacher_id" :value="teacher.teacher_id">{{ teacher.teacher_name }}（{{ teacher.teacher_id }}）</option>
            </select>
          </label>
          <label>成果類型
            <select v-model="achievementForm.outcome_key">
              <option value="student_outcome">學生升學成果</option>
              <option value="employee_of_year">年度績優員工</option>
              <option value="other_commendation">其他值得表揚（每項加 5%，最多三個月）</option>
            </select>
          </label>
          <div class="form-two-col">
            <label>學生編號（升學成果）
              <input v-model="achievementForm.student_id" type="number" min="1" placeholder="可留白，若系統已有名單" />
            </label>
            <label>科目
              <input v-model.trim="achievementForm.subject" placeholder="例：英文" />
            </label>
          </div>
          <label v-if="achievementForm.outcome_key === 'employee_of_year'">得獎年度
            <input v-model="achievementForm.award_year" type="number" min="2027" max="2100" placeholder="2027起適用次年度12個月" required />
          </label>
          <div class="form-two-col">
            <label>生效日
              <input v-model="achievementForm.starts_on" type="date" required />
            </label>
            <label>失效日
              <input v-model="achievementForm.ends_on" type="date" required />
            </label>
          </div>
          <label>{{ achievementForm.outcome_key === 'other_commendation' ? '表揚事由與證明' : '證明文件／連結／檔名' }}
            <textarea v-model.trim="achievementForm.evidence" rows="2" required placeholder="請填證明文件名稱、雲端連結或檔案編號"></textarea>
          </label>
        </template>

        <template v-else-if="formType === 'deduction'">
          <label>老師
            <select v-model="deductionForm.teacher_id" required>
              <option value="">請選擇老師</option>
              <option v-for="teacher in teachers" :key="teacher.teacher_id" :value="teacher.teacher_id">{{ teacher.teacher_name }}（{{ teacher.teacher_id }}）</option>
            </select>
          </label>
          <label>案件類型
            <select v-model="deductionForm.deduction_key">
              <option value="harassment">疑似騷擾成立</option>
              <option value="major_complaint">重大客訴成立</option>
              <option value="unexcused_late">無故遲到早退影響營運</option>
              <option value="property_damage">嚴重破壞公物</option>
              <option value="rights_loss">造成補習班權益受損</option>
            </select>
          </label>
          <div class="form-two-col">
            <label>生效日
              <input v-model="deductionForm.starts_on" type="date" required />
            </label>
            <label>失效日（可留白）
              <input v-model="deductionForm.ends_on" type="date" />
            </label>
          </div>
          <label>事實說明／審核備註
            <textarea v-model.trim="deductionForm.reason" rows="3" required placeholder="請填事實、相關紀錄與主任確認依據"></textarea>
          </label>
          <p class="form-warning">主任確認、總部核准後才會扣除。</p>
        </template>

        <template v-else-if="formType === 'allowance'">
          <label>老師
            <select v-model="allowanceForm.teacher_id" required>
              <option value="">請選擇老師</option>
              <option v-for="teacher in teachers" :key="'a'+teacher.teacher_id" :value="teacher.teacher_id">{{ teacher.teacher_name }}（{{ teacher.teacher_id }}）</option>
            </select>
          </label>
          <label>職務
            <select v-model="allowanceForm.role_key">
              <option value="admin_assist">行政協助</option>
              <option value="head_tutor">總導師</option>
              <option value="deputy_director">副主任</option>
              <option value="holiday_16h">假日倍率調整（系統算的不合實況時）</option>
              <option value="weekday_afternoon">平日下午倍率調整（系統算的不合實況時）</option>
            </select>
          </label>
          <div class="form-two-col">
            <label>{{ isRateAdjustment ? '調整後倍率' : '加給倍率' }}（0–{{ allowanceRateMax }}%）
              <input v-model.number="allowanceForm.rate" type="number" min="0" :max="allowanceRateMax" step="0.25" required />
            </label>
            <label>生效日
              <input v-model="allowanceForm.starts_on" type="date" required />
            </label>
          </div>
          <label>{{ isRateAdjustment ? '失效日' : '失效日（可留白）' }}
            <input v-model="allowanceForm.ends_on" type="date" :required="isRateAdjustment" />
          </label>
          <label>判定依據
            <textarea v-model.trim="allowanceForm.reason" rows="3" required placeholder="主任判定職務與倍率的依據"></textarea>
          </label>
          <p class="form-warning">主任確認、總部核准後才計入倍率並允許鎖定。</p>
        </template>

        <template v-else-if="formType === 'cash'">
          <label>老師
            <select v-model="cashForm.teacher_id" required>
              <option value="">請選擇老師</option>
              <option v-for="teacher in teachers" :key="'c'+teacher.teacher_id" :value="teacher.teacher_id">{{ teacher.teacher_name }}（{{ teacher.teacher_id }}）</option>
            </select>
          </label>
          <label>金額（正加負扣）
            <input v-model.number="cashForm.amount" type="number" step="1" required />
          </label>
          <div class="form-two-col">
            <label>生效日
              <input v-model="cashForm.starts_on" type="date" required />
            </label>
            <label>失效日（可留白）
              <input v-model="cashForm.ends_on" type="date" />
            </label>
          </div>
          <label>原因
            <textarea v-model.trim="cashForm.reason" rows="3" required placeholder="獨立現金加扣款原因，不進倍率"></textarea>
          </label>
          <p class="form-warning">主任確認、總部核准後才計入獎金。已鎖定月份無法變更。</p>
        </template>

        <div v-if="formError" class="tw:mt-2 tw:text-tpl-body tw:text-destructive" role="alert">{{ formError }}</div>
      </fieldset>
    </FormDialog>
  </section>
</template>

<script setup>
import { Plus } from 'lucide-vue-next';
import { Button } from '@/components/ui/button';
import FormDialog from '@/components/app-overlay/FormDialog.vue';
import { ymdInTaipei } from '@/lib/sessionDates.js';
import { computed, onBeforeUnmount, reactive, ref, shallowRef, watch } from 'vue';
import {
  approveTeacherEligibilityAdminAllowance,
  approveTeacherEligibilityCashAdjustment,
  approveTeacherEligibilityDeduction,
  approveTeacherEligibilityEvent,
  confirmTeacherEligibilityAdminAllowance,
  confirmTeacherEligibilityCashAdjustment,
  confirmTeacherEligibilityDeduction,
  createTeacherEligibilityAchievement,
  createTeacherEligibilityAdminAllowance,
  createTeacherEligibilityCashAdjustment,
  createTeacherEligibilityDeduction,
  fetchTeacherEligibilityInputs,
  updateTeacherEligibilityAchievement,
  updateTeacherEligibilityAdminAllowance,
  updateTeacherEligibilityCashAdjustment,
  updateTeacherEligibilityDeduction,
  updateTeacherEligibilityEvent,
  verifyTeacherEligibilityAchievement,
  withdrawTeacherEligibilityAchievement,
  withdrawTeacherEligibilityAdminAllowance,
  withdrawTeacherEligibilityCashAdjustment,
  withdrawTeacherEligibilityDeduction,
  withdrawTeacherEligibilityEvent,
} from '../lib/teacherEligibilityApi.js';
import { eventKindHint, eventKindLabel, eventSubtitle } from '../lib/teacherEligibilityDisplay.js';

const props = defineProps({
  branchId: { type: [Number, String], default: null },
  teachers: { type: Array, default: () => [] },
  filtering: { type: Boolean, default: false },
  refreshing: { type: Boolean, default: false },
  userRole: { type: String, default: '' },
  userId: { type: [Number, String], default: null },
  start: { type: String, default: '' },
  end: { type: String, default: '' },
});
const emit = defineEmits(['changed']);

const formType = ref('achievement');
const panel = ref(null);
const loading = ref(false);
const saving = ref(false);
const busyKey = ref('');
const editorOpen = ref(false);
const initialValues = ref('');
const formError = ref('');
const loadError = ref('');
const actionError = ref('');
const message = ref('');
const editTarget = shallowRef(null);
const editingKey = computed(() => editTarget.value?.key || '');
const busy = computed(() => props.refreshing || loading.value || saving.value || !!busyKey.value);
const periodLabel = computed(() => props.start && props.end ? `結算期間 ${props.start} 至 ${props.end}` : '請核對老師和生效日期。');
const validId = id => (typeof id === 'number' || (typeof id === 'string' && /^[1-9]\d*$/.test(id))) && Number.isSafeInteger(Number(id)) && Number(id) > 0;
const emptyRecords = () => ({ events: [], achievements: [], deductions: [], admin_allowances: [], cash_adjustments: [] });
const inputRecords = ref(emptyRecords());
let scope = 0;
let readVersion = 0;

const today = ymdInTaipei();
const eventForm = reactive({
  event_type: 'leave', event_date: props.start || today, teacher_id: '', hours: '', leave_type: '',
  holiday_leave_hours: '', makeup_completed: '', evidence: '',
});
const achievementForm = reactive({
  teacher_id: '', student_id: '', outcome_key: 'student_outcome', subject: '', award_year: '', evidence: '',
  starts_on: props.start || today, ends_on: props.end || today,
});
const deductionForm = reactive({
  teacher_id: '', deduction_key: 'harassment', reason: '', starts_on: props.start || today, ends_on: '',
});
const allowanceForm = reactive({
  teacher_id: '', role_key: 'admin_assist', rate: 5, reason: '', starts_on: props.start || today, ends_on: '',
});
const cashForm = reactive({
  teacher_id: '', amount: 0, reason: '', starts_on: props.start || today, ends_on: '',
});

const formTitle = computed(() => ({
  event: '假日／公休／請假事件', achievement: '升學成果／年度績優', deduction: '扣除案件', allowance: '行政加給', cash: '現金加扣款',
}[formType.value]));
const eventHint = computed(() => eventKindHint(eventForm.event_type));
// A rate adjustment replaces the system's 假日／平日下午 rate for its dates; the ranges are the announcement's.
const replacesRate = key => ['holiday_16h', 'weekday_afternoon'].includes(key);
const isRateAdjustment = computed(() => replacesRate(allowanceForm.role_key));
const allowanceRateMax = computed(() => (allowanceForm.role_key === 'weekday_afternoon' ? 5 : 10));
const isHq = computed(() => props.userRole === 'super_admin');
const needsReview = item => item.action && validId(item.id);
const queueItems = computed(() => {
  const teachersById = new Map(props.teachers.map((teacher) => [String(teacher.teacher_id), teacher.teacher_name]));
  const teacherName = (id) => teachersById.get(String(id)) || (validId(id) ? '老師編號 ' + id : '未指定老師');
  const items = [];
  for (const row of inputRecords.value.events) {
    if (row.status === 'withdrawn') continue;
    const pending = row.status !== 'approved';
    items.push({
      key: `event-${row.id}`, kind: 'event', id: row.id, row,
      title: eventKindLabel(row.event_type), subtitle: eventSubtitle(row, teacherName(row.teacher_id)),
      description: row.evidence || row.leave_type || '',
      statusLabel: pending ? '待主任核准' : '已核准', tone: pending ? 'pending' : 'done',
      action: pending ? 'approve-event' : '', canEdit: pending, canWithdraw: true,
    });
  }
  for (const row of inputRecords.value.achievements) {
    if (row.status === 'withdrawn') continue;
    const pending = row.status !== 'verified';
    items.push({
      key: `achievement-${row.id}`, kind: 'achievement', id: row.id, row,
      title: achievementLabel(row.outcome_key), subtitle: `${teacherName(row.teacher_id)}｜${row.starts_on || '未設生效日'}`,
      description: row.evidence || '尚未填寫證明文件',
      statusLabel: pending ? '待主任確認' : '已確認', tone: pending ? 'pending' : 'done',
      action: pending ? 'verify-achievement' : '', canEdit: pending, canWithdraw: true,
    });
  }
  for (const row of inputRecords.value.deductions) {
    if (row.status === 'approved' || row.status === 'withdrawn') {
      if (row.status === 'withdrawn') continue;
      items.push({
        key: `deduction-${row.id}`, kind: 'deduction', id: row.id, row,
        title: deductionLabel(row.deduction_key), subtitle: `${teacherName(row.teacher_id)}｜${row.starts_on || '未設生效日'}`,
        description: row.reason || '尚未填寫事實說明', statusLabel: '已核准', tone: 'done',
        action: '', canEdit: false, canWithdraw: true,
      });
      continue;
    }
    const confirmed = Boolean(row.director_confirmed_at);
    items.push({
      key: `deduction-${row.id}`, kind: 'deduction', id: row.id, row,
      title: deductionLabel(row.deduction_key), subtitle: `${teacherName(row.teacher_id)}｜${row.starts_on || '未設生效日'}`,
      description: row.reason || '尚未填寫事實說明',
      statusLabel: confirmed ? '待總部核准' : '待主任確認', tone: confirmed ? 'hq' : 'pending',
      action: confirmed && isHq.value ? 'approve-deduction' : (confirmed ? '' : 'confirm-deduction'),
      canEdit: !confirmed, canWithdraw: !confirmed,
    });
  }
  for (const row of inputRecords.value.admin_allowances) {
    if (row.status === 'withdrawn') continue;
    // Headquarters can take back a confirmed or approved rate adjustment; that puts the system's rate back.
    const hqCanReturn = isHq.value && replacesRate(row.role_key);
    if (row.status === 'approved') {
      items.push({
        key: `allowance-${row.id}`, kind: 'allowance', id: row.id, row,
        title: allowanceLabel(row.role_key), subtitle: `${teacherName(row.teacher_id)}｜${row.rate}%｜${row.starts_on || '未設生效日'}`,
        description: row.reason || '', statusLabel: '已核准', tone: 'done',
        action: '', canEdit: false, canWithdraw: hqCanReturn,
      });
      continue;
    }
    const confirmed = Boolean(row.director_confirmed_at);
    items.push({
      key: `allowance-${row.id}`, kind: 'allowance', id: row.id, row,
      title: allowanceLabel(row.role_key), subtitle: `${teacherName(row.teacher_id)}｜${row.rate}%｜${row.starts_on || '未設生效日'}`,
      description: row.reason || '',
      statusLabel: confirmed ? '待總部核准' : '待主任確認', tone: confirmed ? 'hq' : 'pending',
      action: confirmed && isHq.value ? 'approve-allowance' : (confirmed ? '' : 'confirm-allowance'),
      canEdit: !confirmed, canWithdraw: !confirmed || hqCanReturn,
    });
  }
  for (const row of inputRecords.value.cash_adjustments) {
    if (row.status === 'withdrawn') continue;
    const amountLabel = `${Number(row.amount) > 0 ? '+' : ''}${row.amount}`;
    if (row.status === 'approved') {
      items.push({
        key: `cash-${row.id}`, kind: 'cash', id: row.id, row,
        title: `現金加扣款 ${amountLabel}`, subtitle: `${teacherName(row.teacher_id)}｜${row.starts_on || '未設生效日'}`,
        description: row.reason || '', statusLabel: '已核准', tone: 'done',
        action: '', canEdit: false, canWithdraw: false,
      });
      continue;
    }
    const confirmed = Boolean(row.director_confirmed_at);
    items.push({
      key: `cash-${row.id}`, kind: 'cash', id: row.id, row,
      title: `現金加扣款 ${amountLabel}`, subtitle: `${teacherName(row.teacher_id)}｜${row.starts_on || '未設生效日'}`,
      description: row.reason || '',
      statusLabel: confirmed ? '待總部核准' : '待主任確認', tone: confirmed ? 'hq' : 'pending',
      action: confirmed && isHq.value ? 'approve-cash' : (confirmed ? '' : 'confirm-cash'),
      canEdit: !confirmed, canWithdraw: !confirmed,
    });
  }
  const visible = props.filtering ? items.filter(({ row }) => teachersById.has(String(row.teacher_id))) : items;
  // Mirror the existing review steps. The API still checks every action.
  const isMe = id => validId(props.userId) && String(props.userId) === String(id);
  for (const item of visible) {
    const { row } = item;
    if (row.branch_id === null) {
      item.subtitle += '｜未指定分校';
      if (!isHq.value) item.canEdit = false;
    }
    if (isMe(row.teacher_id)) {
      item.action = '';
      if (item.kind !== 'allowance' || replacesRate(row.role_key)) item.canWithdraw = false;
      if (item.kind === 'allowance' && replacesRate(row.role_key)) item.canEdit = false;
    }
    if (item.tone === 'hq' && isHq.value && (isMe(row.director_confirmed_by) || isMe(row.teacher_id))) {
      item.action = '';
      item.statusLabel = '待其他總部人員核准';
    }
  }
  const priority = item => needsReview(item) ? 0 : item.tone === 'done' ? 2 : 1;
  return visible.sort((a, b) => priority(a) - priority(b));
});
const showCompleted = ref(false);
const pendingCount = computed(() => queueItems.value.filter(needsReview).length);
const completedCount = computed(() => queueItems.value.filter(item => item.tone === 'done').length);
const visibleItems = computed(() => showCompleted.value || props.filtering
  ? queueItems.value
  : queueItems.value.filter(item => item.tone !== 'done'));

function achievementLabel(key) { return ({ employee_of_year: '年度績優員工', other_commendation: '其他值得表揚' }[key] || '學生升學成果'); }
function deductionLabel(key) {
  return ({ harassment: '疑似騷擾成立', major_complaint: '重大客訴成立', unexcused_late: '無故遲到早退影響營運', property_damage: '嚴重破壞公物', rights_loss: '造成補習班權益受損' }[key] || key || '扣除案件');
}
function allowanceLabel(key) {
  return ({ admin_assist: '行政協助', head_tutor: '總導師', deputy_director: '副主任', holiday_16h: '假日倍率調整', weekday_afternoon: '平日下午倍率調整' }[key] || key || '行政加給');
}

function resetForm() {
  editTarget.value = null;
  eventForm.event_type = 'leave'; eventForm.event_date = props.start || today; eventForm.teacher_id = ''; eventForm.hours = '';
  eventForm.leave_type = ''; eventForm.holiday_leave_hours = ''; eventForm.makeup_completed = ''; eventForm.evidence = '';
  achievementForm.teacher_id = ''; achievementForm.student_id = ''; achievementForm.outcome_key = 'student_outcome'; achievementForm.subject = '';
  achievementForm.award_year = ''; achievementForm.evidence = ''; achievementForm.starts_on = props.start || today; achievementForm.ends_on = props.end || today;
  deductionForm.teacher_id = ''; deductionForm.deduction_key = 'harassment'; deductionForm.reason = ''; deductionForm.starts_on = props.start || today; deductionForm.ends_on = '';
  allowanceForm.teacher_id = ''; allowanceForm.role_key = 'admin_assist'; allowanceForm.rate = 5; allowanceForm.reason = ''; allowanceForm.starts_on = props.start || today; allowanceForm.ends_on = '';
  cashForm.teacher_id = ''; cashForm.amount = 0; cashForm.reason = ''; cashForm.starts_on = props.start || today; cashForm.ends_on = '';
}

function snapshot() {
  return JSON.stringify([formType.value, eventForm, achievementForm, deductionForm, allowanceForm, cashForm]);
}
const dirty = computed(() => editorOpen.value && snapshot() !== initialValues.value);

async function loadInputs() {
  const version = ++readVersion;
  loading.value = true;
  loadError.value = '';
  try {
    const data = await fetchTeacherEligibilityInputs({ start: props.start, end: props.end, branchId: props.branchId });
    if (version !== readVersion) return;
    const validRows = rows => Array.isArray(rows) && rows.every(row =>
      row && typeof row === 'object' && !Array.isArray(row)
      && (!props.branchId || row.branch_id == null || Number(row.branch_id) === Number(props.branchId)));
    if (!Object.keys(emptyRecords()).every(key => validRows(data?.[key]))) {
      throw new Error('待辦資料不完整，請重新讀取。');
    }
    inputRecords.value = data;
  } catch (error) {
    if (version !== readVersion) return;
    inputRecords.value = emptyRecords();
    loadError.value = error?.message || '無法載入薪資要件待辦';
  } finally {
    if (version === readVersion) loading.value = false;
  }
}

let focusAfterSave = false;
watch(busy, pending => {
  if (pending || !focusAfterSave) return;
  focusAfterSave = false;
  if (document.activeElement === document.body) restoreEditorFocus();
}, { flush: 'post' });

function restoreEditorFocus(event) {
  event?.preventDefault();
  if (editorOpen.value || busy.value || !panel.value) return;
  const edit = editingKey.value && panel.value.querySelector(`[data-payroll-edit="${editingKey.value}"]:enabled`);
  (edit || panel.value.querySelector('[data-payroll-add]:enabled, [data-payroll-retry]'))?.focus();
}

function showEditor() {
  formError.value = '';
  actionError.value = '';
  message.value = '';
  initialValues.value = snapshot();
  editorOpen.value = true;
}

function addEntry() {
  if (busy.value || loadError.value || !props.teachers.length) return;
  resetForm();
  formType.value = 'achievement';
  showEditor();
}

function startEdit(item) {
  if (busy.value || !item.canEdit || !validId(item.id) || !queueItems.value.includes(item)) return;
  resetForm();
  editTarget.value = item;
  formType.value = item.kind;
  const row = item.row || {};
  if (item.kind === 'event') {
    eventForm.event_type = row.event_type || 'leave';
    eventForm.event_date = row.event_date || '';
    eventForm.teacher_id = row.teacher_id ? String(row.teacher_id) : '';
    eventForm.hours = row.hours ?? '';
    eventForm.leave_type = row.leave_type || '';
    eventForm.holiday_leave_hours = row.holiday_leave_hours ?? '';
    eventForm.makeup_completed = row.makeup_completed === true || row.makeup_completed === 1 ? 'true' : (row.makeup_completed === false || row.makeup_completed === 0 ? 'false' : '');
    eventForm.evidence = row.evidence || '';
  } else if (item.kind === 'achievement') {
    achievementForm.teacher_id = String(row.teacher_id || '');
    achievementForm.student_id = row.student_id || '';
    achievementForm.outcome_key = row.outcome_key || 'student_outcome';
    achievementForm.subject = row.subject || '';
    achievementForm.award_year = row.award_year || '';
    achievementForm.evidence = row.evidence || '';
    achievementForm.starts_on = row.starts_on || '';
    achievementForm.ends_on = row.ends_on || '';
  } else if (item.kind === 'cash') {
    cashForm.teacher_id = String(row.teacher_id || '');
    cashForm.amount = Number(row.amount || 0);
    cashForm.reason = row.reason || '';
    cashForm.starts_on = row.starts_on || '';
    cashForm.ends_on = row.ends_on || '';
  } else if (item.kind === 'allowance') {
    allowanceForm.teacher_id = String(row.teacher_id || '');
    allowanceForm.role_key = row.role_key || 'admin_assist';
    allowanceForm.rate = Number(row.rate || 0);
    allowanceForm.reason = row.reason || '';
    allowanceForm.starts_on = row.starts_on || '';
    allowanceForm.ends_on = row.ends_on || '';
  } else {
    deductionForm.teacher_id = String(row.teacher_id || '');
    deductionForm.deduction_key = row.deduction_key || 'harassment';
    deductionForm.reason = row.reason || '';
    deductionForm.starts_on = row.starts_on || '';
    deductionForm.ends_on = row.ends_on || '';
  }
  showEditor();
}

const actions = {
  'approve-event': { label: '主任核准', run: approveTeacherEligibilityEvent },
  'verify-achievement': { label: '確認成果', run: verifyTeacherEligibilityAchievement },
  'confirm-deduction': { label: '主任確認', run: confirmTeacherEligibilityDeduction },
  'confirm-allowance': { label: '主任確認', run: confirmTeacherEligibilityAdminAllowance },
  'confirm-cash': { label: '主任確認', run: confirmTeacherEligibilityCashAdjustment },
  'approve-deduction': { label: '總部核准', run: approveTeacherEligibilityDeduction },
  'approve-allowance': { label: '總部核准', run: approveTeacherEligibilityAdminAllowance },
  'approve-cash': { label: '總部核准', run: approveTeacherEligibilityCashAdjustment },
};
const withdraw = {
  event: withdrawTeacherEligibilityEvent,
  achievement: withdrawTeacherEligibilityAchievement,
  deduction: withdrawTeacherEligibilityDeduction,
  allowance: withdrawTeacherEligibilityAdminAllowance,
  cash: withdrawTeacherEligibilityCashAdjustment,
};

async function act(item, withdrawing = false) {
  if (busy.value || !validId(item.id) || !queueItems.value.includes(item)) return;
  const run = withdrawing ? item.canWithdraw && withdraw[item.kind] : actions[item.action]?.run;
  if (!run) return;
  const target = scope;
  busyKey.value = item.key;
  actionError.value = '';
  message.value = '';
  try {
    await run(item.id);
    if (target !== scope) return;
    message.value = withdrawing ? (item.tone === 'done' ? '已退回。' : '已撤回。') : '已更新待辦。';
    emit('changed');
    await loadInputs();
  } catch (error) {
    if (target === scope) actionError.value = error?.message || '無法更新待辦。';
  } finally {
    if (target === scope) busyKey.value = '';
  }
}

function entryPayload(kind) {
  if (kind === 'event') {
    const leave = eventForm.event_type === 'leave';
    return {
      ...eventForm,
      teacher_id: leave && eventForm.teacher_id ? Number(eventForm.teacher_id) : null,
      hours: leave && eventForm.hours !== '' ? Number(eventForm.hours) : null,
      leave_type: leave ? eventForm.leave_type : null,
      holiday_leave_hours: leave && eventForm.holiday_leave_hours !== '' ? Number(eventForm.holiday_leave_hours) : null,
      makeup_completed: leave && eventForm.makeup_completed !== '' ? eventForm.makeup_completed === 'true' : null,
    };
  }
  const form = writers[kind].form;
  const payload = { ...form, teacher_id: Number(form.teacher_id), starts_on: form.starts_on || null, ends_on: form.ends_on || null };
  if (kind === 'achievement') {
    payload.student_id = form.student_id ? Number(form.student_id) : null;
    payload.award_year = form.award_year ? Number(form.award_year) : null;
  }
  return payload;
}

const writers = {
  event: { update: updateTeacherEligibilityEvent },
  achievement: { form: achievementForm, create: createTeacherEligibilityAchievement, update: updateTeacherEligibilityAchievement },
  cash: { form: cashForm, create: createTeacherEligibilityCashAdjustment, update: updateTeacherEligibilityCashAdjustment },
  allowance: { form: allowanceForm, create: createTeacherEligibilityAdminAllowance, update: updateTeacherEligibilityAdminAllowance },
  deduction: { form: deductionForm, create: createTeacherEligibilityDeduction, update: updateTeacherEligibilityDeduction },
};

async function submitForm() {
  if (!editorOpen.value || busy.value || !props.teachers.length) return;
  const kind = formType.value;
  const writer = writers[kind];
  const editing = editTarget.value;
  if (editing ? editing.kind !== kind || !validId(editing.id) || !writer?.update : !writer?.create) {
    formError.value = '無法確認原紀錄，請關閉並更新待辦。';
    return;
  }
  const target = scope;
  saving.value = true;
  formError.value = '';
  try {
    const payload = entryPayload(kind);
    if (kind !== 'event' && !payload.starts_on) {
      formError.value = '請填寫生效日，才能核對適用月份。';
      return;
    }
    // An unassigned record must stay unassigned, even when viewed from a campus.
    if (editing && editing.row.branch_id !== undefined) payload.branch_id = editing.row.branch_id;
    else if (props.branchId) payload.branch_id = Number(props.branchId);
    if (editing) await writer.update(Number(editing.id), payload);
    else await writer.create(payload);
    if (target !== scope) return;
    focusAfterSave = true;
    editorOpen.value = false;
    message.value = editing ? '已儲存修改。' : '已送出，可在待辦清單確認。';
    emit('changed');
    await loadInputs();
  } catch (error) {
    if (target === scope) formError.value = error?.message || '送出失敗，請檢查欄位後再試。';
  } finally {
    if (target === scope) saving.value = false;
  }
}

function resetScope() {
  scope++;
  showCompleted.value = false;
  focusAfterSave = false;
  editorOpen.value = false;
  saving.value = false;
  busyKey.value = '';
  message.value = '';
  actionError.value = '';
  formError.value = '';
  inputRecords.value = emptyRecords();
  resetForm();
  loadInputs();
}

watch(() => [props.branchId, props.start, props.end, props.userRole, props.userId], resetScope, { immediate: true });
onBeforeUnmount(() => { scope++; readVersion++; });
</script>

<style scoped>
.data-form {
  margin: 0;
  padding: 0;
  border: 0;
  font-size: var(--tpl-text-body);
}
.data-form label {
  font-size: inherit;
  display: flex;
  flex-direction: column;
  gap: 6px;
  min-width: 0;
  margin-bottom: 12px;
  font-weight: 500;
}
.data-form :is(input, select, textarea) {
  min-width: 0;
  width: 100%;
  min-height: 44px;
  box-sizing: border-box;
  padding: 9px 10px;
  border: 1px solid var(--ui-border);
  border-radius: 8px;
  background: var(--ds-canvas);
  color: var(--ds-ink);
  /* Preserve the iOS zoom floor in styles.css at the selected text size. */
  font-size: max(16px, var(--tpl-text-body)) !important;
  font-weight: 400;
}
.form-two-col { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 10px; }
.form-warning, .field-hint { color: var(--ds-ink-mute); line-height: 1.5; margin-bottom: 8px; }
@media (max-width: 560px) {
  .form-two-col { grid-template-columns: minmax(0, 1fr); gap: 0; }
}
</style>
