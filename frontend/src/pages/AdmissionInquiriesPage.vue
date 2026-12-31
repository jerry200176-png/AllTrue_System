<template>
  <main :class="['admission-page', standalone ? 'admission-page-public' : 'admission-page-staff']">
    <section v-if="standalone && !clientEnabled" class="admission-public-card admission-disabled" role="status">
      <div class="admission-kicker">全真一對一</div>
      <h1>問班入口準備中</h1>
      <p class="admission-lead">請稍後再試，或直接聯絡附近分校。</p>
    </section>
    <section v-if="standalone && clientEnabled" class="admission-public-card">
      <div class="admission-kicker">全真一對一</div>
      <h1>找到適合孩子的學習安排</h1>
      <p class="admission-lead">留下需求，分校主任會與您聯絡安排試聽。</p>

      <div v-if="submitted" class="admission-success" role="status">
        <CircleCheck :size="44" aria-hidden="true" />
        <h2>已收到問班需求</h2>
        <p>謝謝您，我們會依照您留下的時段與需求聯絡。</p>
        <Button type="button" class="admission-button" @click="resetPublic">再提交一筆需求</Button>
      </div>

      <form v-else class="admission-form" @submit.prevent="submitPublic">
        <div class="admission-progress" aria-label="問班進度">
          <span :class="{ active: step >= 1 }" :aria-current="step === 1 ? 'step' : undefined">1 基本資料</span>
          <span :class="{ active: step >= 2 }" :aria-current="step === 2 ? 'step' : undefined">2 學習需求</span>
        </div>
        <p v-if="errorMessage" class="admission-error" role="alert" aria-live="assertive">{{ errorMessage }}</p>
        <fieldset v-if="step === 1">
          <legend id="admission-step-title" tabindex="-1">先讓我們知道怎麼聯絡您</legend>
          <label for="admission-campus">分校 <span>*</span>
            <select id="admission-campus" v-model="publicForm.campus_id" required>
              <option value="" disabled>請選擇方便的分校</option>
              <option v-for="branch in branches" :key="branch.id" :value="branch.id">{{ branch.name }}</option>
            </select>
            <small v-if="presetBranchInfo && publicForm.campus_id === presetBranchInfo.id" class="admission-branch-preset-hint">已為您預選「{{ presetBranchInfo.name }}」</small>
          </label>
          <label for="admission-parent-name">家長稱呼 <span>*</span><input id="admission-parent-name" v-model.trim="publicForm.parent_name" required maxlength="64" autocomplete="name" /></label>
          <label for="admission-parent-phone">聯絡電話 <span>*</span><input id="admission-parent-phone" v-model.trim="publicForm.parent_phone" required maxlength="32" inputmode="tel" autocomplete="tel" /></label>
          <label for="admission-student-name">學生姓名 <span>*</span><input id="admission-student-name" v-model.trim="publicForm.student_name" required maxlength="64" /></label>
          <Button type="button" class="admission-button" @click="advancePublicStep">下一步</Button>
        </fieldset>
        <fieldset v-else>
          <legend id="admission-step-title" tabindex="-1">孩子想學什麼？</legend>
          <label for="admission-grade">年級 <span>*</span>
            <select id="admission-grade" v-model="publicForm.grade" required>
              <option value="" disabled>請選擇年級</option>
              <option v-for="grade in grades" :key="grade.value" :value="grade.value">{{ grade.label }}</option>
            </select>
          </label>
          <label for="admission-school">學校 <span>*</span><input id="admission-school" v-model.trim="publicForm.school_name" required maxlength="128" /></label>
          <label for="admission-subject">想詢問的科目 <span>*</span>
            <select id="admission-subject" v-model="publicForm.subject" required>
              <option value="" disabled>請選擇科目</option>
              <option v-for="subject in subjects" :key="subject.value" :value="subject.value">{{ subject.label }}</option>
            </select>
          </label>
          <label for="admission-slot">方便時段 <span>*</span>
            <select id="admission-slot" v-model="publicForm.preferred_slots[0]" required>
              <option value="" disabled>請選擇一個時段</option>
              <option v-for="slot in slots" :key="slot" :value="slot">{{ slot }}</option>
            </select>
          </label>
          <label>補充說明 <textarea v-model.trim="publicForm.public_notes" maxlength="500" rows="3" placeholder="例如：希望加強的單元（選填）"></textarea></label>
          <label class="admission-consent"><input v-model="publicForm.consent" type="checkbox" required /> 我同意 AllTrue 以此需求聯絡我 <span>*</span></label>
          <div class="admission-actions">
            <Button type="button" variant="outline" class="admission-button" @click="setPublicStep(1)">上一步</Button>
            <Button class="admission-button" type="submit" :aria-busy="busy || undefined" :disabled="busy">送出問班需求</Button>
          </div>
        </fieldset>
      </form>
    </section>

    <PageShell v-if="!standalone">
      <PageHeader title="新生問班">
        <template #actions>
          <Button type="button" variant="outline" class="admission-button" :disabled="!linkBranchName || copyPending" :title="linkBranchName ? publicFormUrl : '請先選擇分校'" @click="copyPublicLink"><Copy :size="16" aria-hidden="true" />{{ copyLabel }}</Button>
          <Button type="button" variant="outline" class="admission-button" aria-label="查看表單（公開問班）" @click="openPublicForm"><ExternalLink :size="16" aria-hidden="true" />查看表單</Button>
          <Button type="button" variant="outline" class="admission-button" :aria-busy="loading || undefined" :disabled="loading || busy" @click="loadQueue()"><RefreshCw aria-hidden="true" />重新整理</Button>
        </template>
      </PageHeader>
      <div class="admission-filters-bar">
        <div class="admission-filters" role="search" aria-label="詢問篩選">
          <label for="admission-status-filter">狀態
            <select id="admission-status-filter" v-model="statusFilter" :disabled="busy" @change="loadQueue(1)">
              <option value="">全部</option>
              <option v-for="(label, key) in statusNames" :key="key" :value="key">{{ label }}</option>
            </select>
          </label>
        </div>
        <div v-if="loaded" class="admission-stats-strip" aria-label="處理摘要">
          <span v-if="summary?.this_week != null" class="admission-stat-chip">本週新問班 {{ summary.this_week }} 筆</span>
          <template v-if="canFilterWork">
            <Button v-for="choice in workChoices" :key="choice.key" type="button" variant="outline"
              :class="['admission-stat-chip', choice.tone]" :disabled="busy" :aria-pressed="workFilter === choice.key"
              @click="selectWork(choice.key)">
              <component :is="workFilter === choice.key ? Check : choice.icon" aria-hidden="true" />
              {{ choice.count }} 筆{{ choice.label }}
            </Button>
          </template>
          <template v-else>
            <span v-if="urgentCount" class="admission-stat-chip urgent"><Clock :size="16" aria-hidden="true" />{{ urgentCount }} 筆需盡速聯絡</span>
            <span v-if="unclaimedCount" class="admission-stat-chip unassigned"><UserRoundSearch :size="16" aria-hidden="true" />{{ unclaimedCount }} 筆待認領</span>
          </template>
          <span class="admission-stat-chip"><Inbox :size="16" aria-hidden="true" />{{ workFilter ? '符合' : '共' }} {{ total }} 筆詢問</span>
        </div>
      </div>
      <p v-if="errorMessage" class="admission-error" role="alert" aria-live="assertive">{{ errorMessage }}</p>
      <Button v-if="errorMessage && workFilter && !loaded" type="button" variant="outline" @click="clearFilter">查看全部詢問</Button>
      <div v-if="loading" class="admission-skeleton" role="status" aria-label="載入詢問中"><div v-for="n in 4" :key="n" class="admission-skeleton-row"></div></div>
      <div v-else-if="loaded && !inquiries.length && (statusFilter || workFilter)" class="admission-empty compact">
        <h2 v-if="workFilter">目前沒有符合篩選的待辦</h2>
        <h2 v-else>沒有「{{ statusLabel(statusFilter) }}」的詢問</h2>
        <Button type="button" variant="outline" @click="clearFilter">查看全部詢問</Button>
      </div>
      <div v-else-if="loaded && !inquiries.length" class="admission-empty">
        <UserRoundCheck :size="48" aria-hidden="true" />
        <h2>目前沒有新詢問</h2>
        <p class="admission-empty-lead">公開問班送出後，這裡會出現下一步工作。主任可在此進行「聯絡家長 → 安排試聽 → 記錄結果 → 正式報名」完整推進。</p>
        <div class="admission-empty-flow" aria-label="招生處理流程">
          <div class="admission-flow-step"><div class="admission-flow-num">1</div><strong>家長送出需求</strong><small>透過公開問班頁面提交</small></div>
          <span class="admission-flow-arrow" aria-hidden="true">→</span>
          <div class="admission-flow-step"><div class="admission-flow-num">2</div><strong>主任電訪確認</strong><small>了解年級科目與合適時段</small></div>
          <span class="admission-flow-arrow" aria-hidden="true">→</span>
          <div class="admission-flow-step"><div class="admission-flow-num">3</div><strong>安排體驗試聽</strong><small>選派老師並建立試聽課程</small></div>
          <span class="admission-flow-arrow" aria-hidden="true">→</span>
          <div class="admission-flow-step"><div class="admission-flow-num">4</div><strong>試聽轉正報名</strong><small>試聽後沿用資料轉正式課</small></div>
        </div>
        <div class="admission-empty-actions">
          <Button type="button" class="admission-button" :disabled="!linkBranchName || copyPending" @click="copyPublicLink"><Copy :size="16" aria-hidden="true" />{{ copyLabel }}</Button>
          <Button type="button" variant="outline" class="admission-button" @click="openPublicForm"><ExternalLink :size="16" aria-hidden="true" />查看公開問班表單</Button>
          <Button type="button" variant="outline" class="admission-button" :aria-busy="loading || undefined" :disabled="loading" @click="loadQueue()"><RefreshCw v-if="!loading" :size="16" aria-hidden="true" />重新整理</Button>
        </div>
        <div class="admission-empty-hint-card">
          <div class="admission-hint-title"><CircleHelp :size="16" aria-hidden="true" /><strong>家長若透過 LINE、電話或現場來訪？</strong></div>
          <p>您可以開啟公開問班表單代為記錄，或點擊「複製問班連結」將表單分享至 LINE 官方帳號、社群貼文或即時訊息。家長送出後將立即在此顯示，學生資料不需在排課時重複建檔。</p>
        </div>
      </div>
      <div v-else-if="loaded" class="admission-staff-grid">
        <section class="admission-queue" aria-label="詢問清單">
          <nav v-if="lastPage > 1" aria-label="詢問換頁" class="admission-pages">
            <Button type="button" variant="outline" :disabled="busy || page === 1" @click="changePage(page - 1)">上一頁</Button>
            <span role="status">第 {{ page }}／{{ lastPage }} 頁</span>
            <Button type="button" variant="outline" :disabled="busy || page >= lastPage" @click="changePage(page + 1)">下一頁</Button>
          </nav>
          <div ref="queueList" class="admission-rows">
            <button v-for="{ item, badge } in queueItems" :key="item.id" type="button" :class="['admission-queue-item', { selected: selectedId === item.id }]" :aria-pressed="selectedId === item.id" :disabled="busy" @click="selectInquiry(item.id)">
              <div class="admission-queue-top">
                <span :class="['admission-status', 'status-' + item.status]">{{ statusLabel(item.status) }}</span>
                <span v-if="badge" :class="['admission-badge', badge.type]">{{ badge.label }}</span>
                <span v-else-if="!item.owner_id && openInquiry(item)" class="admission-badge unassigned">待認領</span>
              </div>
              <strong>{{ item.student_name }}</strong>
              <small>{{ item.subject }} · {{ item.parent_phone }}</small>
              <small v-if="item.owner_name">負責：{{ item.owner_name }}</small>
              <small v-if="item.next_action && item.next_action !== 'claim' && openInquiry(item)" class="admission-next">下一步：{{ nextActionLabel(item.next_action) }}</small>
            </button>
          </div>
        </section>
        <p v-if="loadingDetail" role="status">載入詢問內容中…</p>
        <article v-else-if="detail" id="admission-detail" class="admission-detail">
          <div class="admission-pipeline-wrapper">
            <ol class="admission-pipeline" aria-label="招生進度">
              <li v-for="(stage, idx) in PIPELINE_STAGES" :key="stage.key"
                :aria-current="stage.key === detail.status ? 'step' : undefined"
                :class="['admission-pipeline-node', getStageState(stage.key, detail.status)]">
                <span class="admission-pipeline-marker" aria-hidden="true">
                  <Check v-if="getStageState(stage.key, detail.status) === 'completed'" :size="14" aria-hidden="true" />
                  <span v-else>{{ idx + 1 }}</span>
                </span>
                <span class="admission-pipeline-label">{{ stage.label }}</span>
              </li>
            </ol>
          </div>
          <div class="admission-detail-head">
            <div>
              <span :class="['admission-status', 'status-' + detail.status]">{{ statusLabel(detail.status) }}</span>
              <span v-if="detailBadge" :class="['admission-badge', detailBadge.type]">{{ detailBadge.label }}</span>
              <h2>{{ detail.student_name }}</h2>
              <p>{{ [detail.grade, detail.school_name, detail.subject].filter(Boolean).join(' · ') }}</p>
            </div>
            <a class="admission-phone" :href="'tel:' + detail.parent_phone"><Phone :size="16" aria-hidden="true" />{{ detail.parent_name }} · {{ detail.parent_phone }}</a>
          </div>
          <dl class="admission-meta">
            <div><dt>方便時段</dt><dd>{{ (detail.preferred_slots || []).join('、') || '未填' }}</dd></div>
            <div>
              <dt>目前負責</dt>
              <dd>
                <Button v-if="!detail.owner_id && openInquiry(detail)" type="button" class="admission-button" :aria-busy="busy || undefined" :disabled="busy" @click="claimInquiry">由我負責</Button>
                <span v-else>{{ detail.owner_name || '未指派' }}</span>
              </dd>
            </div>
          </dl>
          <p v-if="detail.public_notes" class="admission-note"><strong>家長留言　</strong>{{ detail.public_notes }}</p>
          <div v-if="openInquiry(detail)" class="admission-panel">
            <h3>安排下次追蹤</h3>
            <div class="admission-mini-form"><input v-model="followUpAt" type="date" aria-label="下次追蹤日期" /><Button type="button" class="admission-button" :aria-busy="busy || undefined" :disabled="busy" @click="saveFollowUp">儲存追蹤</Button></div>
          </div>
          <div class="admission-workflow" aria-label="當前推進動作">
            <div v-if="openInquiry(detail)" class="admission-action-box">
              <div v-if="detail.next_action && detail.next_action !== 'claim'" class="admission-action-title"><CirclePlay :size="16" aria-hidden="true" /><strong>下一步：{{ nextActionLabel(detail.next_action) }}</strong></div>
              <div v-if="detail.status === 'new'" class="admission-action-content">
                <textarea v-model="contactNote" aria-label="聯絡重點" rows="2" maxlength="1000" placeholder="記錄本次聯絡重點（選填）"></textarea>
                <div class="admission-action-buttons">
                  <Button type="button" class="admission-button" :aria-busy="busy || undefined" :disabled="busy" @click="contactInquiry">記錄已電訪聯絡</Button>
                  <Button type="button" variant="destructive" class="admission-button" :aria-busy="busy || undefined" :disabled="busy" @click="markLost">標為暫不繼續</Button>
                </div>
                <div class="admission-direct-trial-toggle"><button type="button" class="admission-link-btn" @click="showDirectTrial = !showDirectTrial">{{ showDirectTrial ? '收起直接排試聽' : '家長已明確預約？點此直接安排試聽 →' }}</button></div>
              </div>
              <div v-if="detail.status === 'contacted' || (detail.status === 'new' && showDirectTrial)" class="admission-action-content">
                <p>為學生選派老師、日期與時段建立試聽課。系統會自動建置試聽課程，後續若轉正式課可直接沿用。</p>
                <label v-if="holdsHere.length" class="admission-hold-pick">用試聽暫留（選填）
                  <select v-model="trial.trial_hold_id" data-testid="admission-trial-hold" @change="applyHold">
                    <option value="">不用暫留</option>
                    <option v-for="h in holdsHere" :key="h.id" :value="String(h.id)">{{ h.hold_date }} {{ h.start_time }}–{{ h.end_time }} {{ h.teacher_name }}{{ h.note ? '｜' + h.note : '' }}</option>
                  </select>
                </label>
                <div class="admission-mini-form admission-trial-form">
                  <select v-model="trial.teacher_id" aria-label="試聽老師" required><option value="" disabled>選擇老師</option><option v-for="teacher in teachers" :key="teacher.id" :value="teacher.id">{{ teacher.name || teacher.Name || teacher.username }}</option></select>
                  <input v-model="trial.trial_date" type="date" required aria-label="試聽日期" />
                  <label class="admission-time">開始<input :value="trial.start_time" type="time" required aria-label="開始時間" @input="moveStart($event.target.value)" /></label>
                  <label class="admission-time">結束<input v-model="trial.end_time" type="time" required aria-label="結束時間" /></label>
                </div>
                <p v-if="!trialLengthOk" class="admission-error" role="alert">結束時間要比開始時間晚 30 分鐘到 8 小時。</p>
                <div class="admission-action-buttons">
                  <Button type="button" class="admission-button" :aria-busy="busy || undefined" :disabled="busy || !trial.teacher_id || !trial.trial_date || !trialLengthOk" @click="scheduleTrial">建立試聽（帶入學生資料）</Button>
                  <Button v-if="detail.status === 'contacted'" type="button" variant="destructive" class="admission-button" :aria-busy="busy || undefined" :disabled="busy" @click="markLost">標為暫不繼續</Button>
                </div>
              </div>
              <div v-if="detail.status === 'trial_scheduled'" class="admission-action-content">
                <p>試聽課程已建立。試聽結束後，請在此記錄學生出席狀況與家長回饋。</p>
                <select v-model="trialResult" aria-label="試聽結果"><option value="attended">已出席</option><option value="no_show">未到</option><option value="cancelled">取消</option><option value="not_suitable">不合適</option></select>
                <div class="admission-action-buttons">
                  <Button type="button" class="admission-button" :aria-busy="busy || undefined" :disabled="busy" @click="recordResult">儲存結果</Button>
                </div>
              </div>
              <div v-if="detail.status === 'trial_completed'" class="admission-action-content">
                <p>試聽結果為<strong>{{ resultLabel(detail.trial_result) || '未記錄' }}</strong>。{{ canEnroll ? '確認堂數與開課日後即可報名。' : '僅已出席的試聽可轉正式報名。' }}</p>
                <div v-if="canEnroll" class="admission-mini-form"><input v-model="formal.sessions" type="number" min="1" max="500" aria-label="正式堂數" /><input v-model="formal.start_date" type="date" aria-label="正式開課日" /></div>
                <div class="admission-action-buttons">
                  <Button v-if="canEnroll" type="button" class="admission-button" :aria-busy="busy || undefined" :disabled="busy || !formal.start_date" @click="enroll">轉正式報名</Button>
                  <Button type="button" variant="destructive" class="admission-button" :aria-busy="busy || undefined" :disabled="busy" @click="markLost">標為暫不繼續</Button>
                </div>
              </div>
            </div>
            <div v-if="detail.status === 'enrolled'" class="admission-success compact" role="status"><CircleCheck :size="16" aria-hidden="true" />已連結正式課程</div>
            <div v-if="detail.status === 'lost'" class="admission-empty compact" role="status">
              <span>此詢問已結案（暫不繼續）。</span>
              <label class="admission-time">回訪日期<input v-model="followUpAt" type="date" aria-label="回訪日期" /></label>
              <Button type="button" class="admission-button" :aria-busy="busy || undefined" :disabled="busy" @click="runAction('follow-up', { reopen: true, follow_up_at: followUpAt || null })">恢復這筆詢問</Button>
            </div>
          </div>
          <details v-if="detail.history?.length" class="admission-history" aria-label="詢問歷程">
            <summary>處理歷程（{{ detail.history.length }}）</summary>
            <ol><li v-for="event in detail.history" :key="event.occurred_at + event.reason_code"><strong>{{ historyLabel(event) }}</strong><time>{{ formatDateTime(event.occurred_at) }}</time></li></ol>
          </details>
        </article>
      </div>
    </PageShell>
  </main>
</template>

<script setup>
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { enrollAdmission } from '../lib/admissionEnrollment.js';
import { admissionAction, getAdmissionBranches, getAdmissionTeachers, getTrialHolds, submitAdmissionInquiry } from '../api';
import { addDays } from '../lib/calendarDateUtils.js';
import { ymdInTaipei } from '../lib/sessionDates.js';
import { addMinutesToTime } from '../lib/learningRecordDate.js';
import { holdDurationMinutes } from '../lib/trialHolds.js';
import { GRADES, SUBJECTS } from '../lib/constants';
import { buildPublicAdmissionsUrl, parsePublicAdmissionsContext, matchPresetCampus, publicLinkBranchName } from '../lib/admissionsUrl';
import { clipboardBusy, copyTextExclusive } from '../lib/clipboardLock.js';
import perfFlags from '../lib/perfFlags';
import { Check, CircleCheck, CircleHelp, CirclePlay, Clock, Copy, ExternalLink, Inbox, Phone, RefreshCw, UserRoundCheck, UserRoundSearch } from 'lucide-vue-next';
import { PageHeader, PageShell } from '../components/ui/page';
import { Button } from '../components/ui/button';
import { admissionDay, openInquiry, useAdmissionQueue } from '../composables/useAdmissionQueue.js';

const props = defineProps({ standalone: { type: Boolean, default: false }, branchId: { type: [Number, String], default: null }, token: { type: String, default: '' }, enabled: { type: Boolean, default: null } });
const standalone = computed(() => props.standalone);
const clientEnabled = computed(() => props.enabled !== null && props.enabled !== undefined ? Boolean(props.enabled) : Boolean(perfFlags.ADMISSIONS_FUNNEL_V1));
const branches = ref([]), presetBranchInfo = ref(null), teachers = ref([]);
const step = ref(1), busy = ref(false), submitted = ref(false);
const errorMessage = ref(''), contactNote = ref(''), followUpAt = ref('');
const {
  inquiries, selectedId, detail, loaded, loading, loadingDetail, page, lastPage, total,
  statusFilter, workFilter, canFilterWork, followUpThrough, summary, unclaimedCount, urgentCount, loadQueue, selectInquiry,
} = useAdmissionQueue(props, errorMessage);
const workChoices = computed(() => [
  { key: 'due', tone: 'urgent', icon: Clock, count: urgentCount.value, label: '需盡速聯絡' },
  { key: 'unclaimed', tone: 'unassigned', icon: UserRoundSearch, count: unclaimedCount.value, label: '待認領' },
].filter(choice => choice.count > 0 || workFilter.value === choice.key));

function selectWork(work) {
  workFilter.value = workFilter.value === work ? '' : work;
  changePage(1);
}
const queueList = ref(null);
async function changePage(target) {
  await loadQueue(target);
  await nextTick();
  queueList.value?.querySelector('[aria-pressed="true"]')?.focus();
}
const trialResult = ref('attended'), showDirectTrial = ref(false), copiedBranch = ref(null), copyPending = clipboardBusy;
let copyTimer = null, copyGen = 0;

const publicForm = ref({ campus_id: '', parent_name: '', parent_phone: '', student_name: '', grade: '', school_name: '', subject: '', preferred_slots: [''], public_notes: '', consent: false });
const newTrial = () => ({ teacher_id: '', trial_date: '', start_time: '16:00', end_time: '18:00', trial_hold_id: '' });
const trial = ref(newTrial());
// 試聽暫留 (in-app #575): a held slot prefills the trial; the server checks it still matches and releases it.
const trialHolds = ref([]);
const holdsHere = computed(() => trialHolds.value.filter((h) => Number(h.campus_id) === Number(props.branchId)));
function applyHold() {
  const hold = holdsHere.value.find((h) => String(h.id) === String(trial.value.trial_hold_id));
  if (hold) trial.value = { ...trial.value, teacher_id: hold.teacher_id, trial_date: hold.hold_date, start_time: hold.start_time, end_time: hold.end_time };
}
const trialMinutes = computed(() => holdDurationMinutes(trial.value));
const trialLengthOk = computed(() => trialMinutes.value >= 30 && trialMinutes.value <= 480); // the server's own limits
// Moving the start keeps the length, as calendars do.
function moveStart(start_time) {
  const end_time = trialLengthOk.value && start_time ? addMinutesToTime(start_time, trialMinutes.value) : trial.value.end_time;
  trial.value = { ...trial.value, start_time, end_time };
}
let holdRequest = 0;
async function loadTrialHolds(view) {
  const request = ++holdRequest;
  const today = ymdInTaipei();
  // ponytail: a failed read only hides the picker; the trial can still be booked by hand.
  try {
    const rows = await getTrialHolds(props.token, today, addDays(today, 60));
    if (view === staffView && request === holdRequest) trialHolds.value = Array.isArray(rows) ? rows : [];
  } catch {
    if (view === staffView && request === holdRequest) trialHolds.value = [];
  }
}
const canEnroll = computed(() => detail.value?.status === 'trial_completed'
  && detail.value.trial_result === 'attended' && Boolean(detail.value.trial_student_class_id));
const formal = ref({ sessions: 8, start_date: '' });
const grades = GRADES, subjects = SUBJECTS;
const slots = ['平日下午', '平日晚上', '週六上午', '週六下午', '週日上午'];

const statusNames = { new: '新詢問', contacted: '已聯絡', trial_scheduled: '已安排試聽', trial_completed: '已完成試聽', enrolled: '已報名', lost: '暫不繼續' };
const nextActionNames = { claim: '先認領負責', contact: '聯絡家長', schedule_trial: '安排試聽', record_result: '記錄試聽結果', enroll: '轉正式報名', enroll_or_lost: '報名或結案', mark_lost: '標為暫不繼續', done: '已完成', review: '檢視' };
const PIPELINE_STAGES = [{ key: 'new', label: '新詢問' }, { key: 'contacted', label: '已聯絡' }, { key: 'trial_scheduled', label: '安排試聽' }, { key: 'trial_completed', label: '試聽結果' }, { key: 'enrolled', label: '正式報名' }];

const statusLabel = s => statusNames[s] || s;
const nextActionLabel = a => nextActionNames[a] || a;
const resultLabel = r => ({ attended: '已出席', no_show: '未到', cancelled: '取消', not_suitable: '不合適' }[r] || r);
function formatDateTime(value) {
  if (!value) return '';
  // Audit events use Taipei SQL timestamps. ISO times already include their own offset.
  const taipei = /^\d{4}-\d\d-\d\d[ T]\d\d:\d\d:\d\d(?:\.\d+)?$/.test(value);
  const time = new Date(taipei ? value.replace(' ', 'T') + '+08:00' : value);
  return Number.isNaN(time.getTime()) ? '' : time.toLocaleString('zh-TW', { dateStyle: 'short', timeStyle: 'short', timeZone: 'Asia/Taipei' });
}
const historyLabel = e => ({ submit: '收到問班需求', contacted: '已聯絡家長', owner_assigned: '認領負責', trial_scheduled: '已安排試聽', trial_completed: '已記錄試聽結果', enrolled: '已連結正式課程', lost: '已結案', reopened: '已重新開啟', resubmitted: '家長再次送出，已重新開啟', follow_up_saved: '已更新追蹤' }[e.reason_code] || '更新詢問');

const publicFormUrl = computed(() => {
  if (typeof window === 'undefined') return buildPublicAdmissionsUrl({ branchId: props.branchId });
  return buildPublicAdmissionsUrl({ origin: window.location.origin || '', pathname: window.location.pathname || '', branchId: props.branchId });
});
const linkBranchName = computed(() => publicLinkBranchName(branches.value, props.branchId));
const copySuccess = computed(() => copiedBranch.value !== null && String(copiedBranch.value) === String(props.branchId));
const copyLabel = computed(() => linkBranchName.value ? (copySuccess.value ? `已複製${linkBranchName.value}問班連結` : `複製${linkBranchName.value}問班連結`) : '請先選擇分校');
const queueItems = computed(() => inquiries.value.map(item => ({
  item, badge: openInquiry(item) ? getFollowUpMeta(item.follow_up_at) : null,
})));
const detailBadge = computed(() => detail.value && openInquiry(detail.value)
  ? getFollowUpMeta(detail.value.follow_up_at) : null);

function getFollowUpMeta(dateStr) {
  const target = admissionDay(dateStr);
  if (!target) return null;
  const today = followUpThrough.value || ymdInTaipei();
  if (target < today) return { type: 'overdue', label: `逾期 (${target.slice(5)})` };
  if (target === today) return { type: 'today', label: '今日需追蹤' };
  return { type: 'future', label: `追蹤 ${target.slice(5)}` };
}

function getStageState(stageKey, currentStatus) {
  const order = ['new', 'contacted', 'trial_scheduled', 'trial_completed', 'enrolled'];
  if (currentStatus === 'lost') return 'inactive';
  const cIdx = order.indexOf(currentStatus), tIdx = order.indexOf(stageKey);
  return tIdx < cIdx ? 'completed' : (tIdx === cIdx ? 'current' : 'pending');
}

async function copyPublicLink() {
  if (!linkBranchName.value || copyPending.value) return;
  const branch = props.branchId, url = publicFormUrl.value, gen = ++copyGen;
  clearTimeout(copyTimer);
  copiedBranch.value = null;
  const ok = await copyTextExclusive(url);
  if (ok === null || gen !== copyGen || String(branch) !== String(props.branchId)) return;
  if (!ok) { errorMessage.value = '複製失敗，請再按一次'; return; }
  copiedBranch.value = branch;
  copyTimer = setTimeout(() => { if (gen === copyGen) copiedBranch.value = null; }, 2500);
}
function openPublicForm() {
  if (typeof window !== 'undefined') window.open(publicFormUrl.value, '_blank', 'noopener,noreferrer');
}

function setPublicStep(v) { step.value = v; nextTick(() => document.getElementById('admission-step-title')?.focus()); }
function advancePublicStep(e) {
  const invalid = e.currentTarget.closest('fieldset')?.querySelector(':invalid');
  if (invalid) { invalid.focus(); return; }
  setPublicStep(2);
}

function applyPresetBranch() {
  if (!branches.value.length) return;
  const target = parsePublicAdmissionsContext({ hash: typeof window !== 'undefined' ? window.location.hash : '', search: typeof window !== 'undefined' ? window.location.search : '', propBranchId: props.branchId });
  if (target) {
    const matched = matchPresetCampus(branches.value, target);
    if (matched) { publicForm.value.campus_id = matched.id; presetBranchInfo.value = matched; return; }
  }
  presetBranchInfo.value = null;
}

async function loadPublic() {
  try { branches.value = await getAdmissionBranches(); applyPresetBranch(); } catch (err) { errorMessage.value = err.message; }
}
async function submitPublic() {
  busy.value = true; errorMessage.value = '';
  try { await submitAdmissionInquiry({ ...publicForm.value, campus_id: Number(publicForm.value.campus_id), preferred_slots: publicForm.value.preferred_slots.filter(Boolean) }); submitted.value = true; } catch (err) { errorMessage.value = err.message; } finally { busy.value = false; }
}
function resetPublic() {
  submitted.value = false;
  publicForm.value = { campus_id: presetBranchInfo.value ? presetBranchInfo.value.id : '', parent_name: '', parent_phone: '', student_name: '', grade: '', school_name: '', subject: '', preferred_slots: [''], public_notes: '', consent: false };
  setPublicStep(1);
}

let staffView = 0;
watch(detail, (row) => {
  showDirectTrial.value = false;
  contactNote.value = row?.staff_notes || '';
  followUpAt.value = row?.status === 'lost' ? ymdInTaipei() : admissionDay(row?.follow_up_at);
  trial.value = newTrial();
  formal.value = { sessions: 8, start_date: '' };
  trialResult.value = 'attended';
});

function clearFilter() {
  workFilter.value = '';
  statusFilter.value = '';
  loadQueue(1);
}

async function claimInquiry() { await runAction('claim'); }
async function saveFollowUp() { await runAction('follow-up', { follow_up_at: followUpAt.value || null, staff_notes: contactNote.value }); }
async function contactInquiry() { await runAction('contact', { staff_notes: contactNote.value }); }
async function scheduleTrial() {
  const { teacher_id, trial_date, start_time, trial_hold_id } = trial.value;
  const scheduled = await runAction('trial', { teacher_id: Number(teacher_id), trial_date, start_time, duration_minutes: trialMinutes.value, trial_hold_id: trial_hold_id ? Number(trial_hold_id) : null });
  if (scheduled) await loadTrialHolds(staffView);
}
async function recordResult() { await runAction('trial-result', { trial_result: trialResult.value }); }
async function markLost() { await runAction('lost', { staff_notes: contactNote.value }); }
async function enroll() {
  if (!canEnroll.value) return;
  if (!formal.value.start_date) { errorMessage.value = '請填寫正式開課日。'; return; }
  await runAction('enroll', { sessions: Number(formal.value.sessions), start_date: formal.value.start_date, class_type: 'one_on_one' });
}
async function runAction(action, payload) {
  if (busy.value || !detail.value) return false;
  const view = staffView;
  const inquiry = detail.value;
  const token = props.token;
  busy.value = true;
  errorMessage.value = '';
  try {
    if (action === 'enroll') await enrollAdmission(token, inquiry, payload, () => view === staffView);
    else await admissionAction(token, inquiry.id, action, payload);
    if (view !== staffView) return false;
    await loadQueue();
    return view === staffView;
  } catch (err) {
    if (view === staffView) errorMessage.value = err.message;
    return false;
  } finally {
    if (view === staffView) busy.value = false;
  }
}

async function loadStaff() {
  workFilter.value = '';
  const view = ++staffView;
  teachers.value = [];
  trialHolds.value = [];
  busy.value = false;
  errorMessage.value = '';
  if (!branches.value.length) getAdmissionBranches().then((rows) => { branches.value = rows; }).catch(() => {});
  await loadQueue(1);
  if (view !== staffView || !props.token || !props.branchId) return;
  try {
    const rows = await getAdmissionTeachers(props.token, props.branchId);
    if (view === staffView) teachers.value = rows;
  } catch (err) {
    if (view === staffView && !errorMessage.value) errorMessage.value = err.message;
  }
  if (view === staffView) await loadTrialHolds(view);
}

onMounted(() => standalone.value ? loadPublic() : loadStaff());
watch(() => props.branchId, () => { copyGen++; clearTimeout(copyTimer); copiedBranch.value = null; });
watch([() => props.branchId, () => props.token], () => {
  if (standalone.value) applyPresetBranch();
  else loadStaff();
});
onBeforeUnmount(() => { staffView++; copyGen++; clearTimeout(copyTimer); });
</script>

<style scoped>
.admission-page-staff { container: admission-staff / inline-size; }
.admission-page { color: var(--ds-ink); font-family: var(--font-ui, system-ui, sans-serif); }
.admission-page-public { min-height: 100%; display: grid; place-items: center; padding: 24px 16px; background: linear-gradient(150deg, var(--ds-primary-wash), var(--ds-canvas)); }
.admission-public-card { width: min(100%, 560px); padding: clamp(24px, 5vw, 48px); border: 1px solid var(--ds-hairline); border-radius: 16px; background: var(--ds-canvas); box-shadow: var(--ds-shadow-2); }
.admission-kicker { color: var(--ds-cta); font-size: 12px; font-weight: 800; letter-spacing: .12em; text-transform: uppercase; }
h1 { margin: 8px 0; font-size: clamp(26px, 5vw, 36px); line-height: 1.2; }
.admission-lead, .admission-staff-header p, .admission-hint { color: var(--ds-ink-mute); line-height: 1.6; }
.admission-form { margin-top: 28px; }
.admission-progress { display: flex; gap: 8px; margin-bottom: 24px; color: var(--ds-ink-mute); font-size: 13px; }
.admission-progress span { flex: 1; padding-bottom: 8px; border-bottom: 2px solid var(--ds-hairline); }
.admission-progress .active { color: var(--ds-cta); border-color: var(--ds-cta); font-weight: 700; }
fieldset { border: 0; } legend { margin-bottom: 16px; font-size: 18px; font-weight: 700; }
label { display: grid; gap: 6px; margin: 14px 0; font-size: 13px; font-weight: 600; } label span { color: var(--ds-danger); }
input, select, textarea { width: 100%; min-height: 44px; padding: 10px 12px; border: 1px solid var(--ds-hairline-input); border-radius: var(--ds-radius-md); background: var(--ds-canvas); color: var(--ds-ink); font: inherit; } textarea { min-height: 90px; resize: vertical; }
/* iOS gives date and time fields a width of their own and they stick out of the card (#6951). */
input[type="date"], input[type="time"] { min-width: 0; -webkit-appearance: none; appearance: none; }
.admission-time { margin: 0; gap: 4px; min-width: 0; }
.admission-time input { font-size: var(--ds-font-size-md); font-weight: 400; }
.admission-actions { display: flex; justify-content: space-between; gap: 12px; margin-top: 22px; } .admission-actions .admission-button:last-child { flex: 1; }
.admission-consent { display: flex; align-items: center; gap: 8px; } .admission-consent input { width: 20px; min-height: 20px; }
.admission-error { margin: 14px 0; padding: 10px 12px; border-radius: var(--ds-radius-md); background: var(--ds-danger-wash); color: var(--ds-danger); }
.admission-success { display: grid; gap: 10px; justify-items: start; padding: 24px 0; } .admission-success > svg { color: var(--ds-success); } .admission-success.compact { display: flex; align-items: center; padding: 16px; border-radius: var(--ds-radius-md); background: var(--ds-success-wash); color: var(--ds-success); }
.admission-filters { max-width: 240px; margin-bottom: 0; } .admission-filters label { margin: 0; }
.admission-staff-grid { display: grid; grid-template-columns: minmax(280px, 340px) minmax(0, 1fr); gap: 20px; align-items: start; } .admission-queue, .admission-detail, .admission-panel { border: 1px solid var(--ds-hairline); border-radius: var(--ds-radius-lg); background: var(--ds-canvas); box-shadow: var(--ds-shadow-1); }
.admission-pages { display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: 4px; padding: 8px; border-bottom: 1px solid var(--ds-hairline); }
.admission-pages button { min-height: 44px; }
.admission-pages, .admission-stat-chip { font-variant-numeric: tabular-nums; }
.admission-rows { max-height: 68dvh; overflow: auto; }
.admission-queue { overflow: hidden; } .admission-queue-item { display: grid; gap: 5px; width: 100%; padding: 16px; border: 0; border-bottom: 1px solid var(--ds-hairline); background: transparent; color: var(--ds-ink); text-align: left; cursor: pointer; } .admission-queue-item.selected { background: var(--ds-primary-wash); box-shadow: inset 3px 0 var(--ds-cta); } .admission-queue-item small { color: var(--ds-ink-mute); } .admission-next { color: var(--ds-cta) !important; font-weight: 600; }
.admission-status { display: inline-flex; width: fit-content; padding: 3px 8px; border-radius: 999px; background: var(--ds-info-wash); color: var(--ds-cta); font-size: 11px; font-weight: 700; }
.admission-detail { padding: clamp(18px, 4vw, 28px); display: grid; gap: 16px; } .admission-detail-head { display: flex; justify-content: space-between; gap: 20px; flex-wrap: wrap; padding-bottom: 16px; border-bottom: 1px solid var(--ds-hairline); } .admission-detail h2 { margin: 10px 0 4px; } .admission-detail p { color: var(--ds-ink-mute); margin: 0; } .admission-phone { color: var(--ds-cta); font-weight: 700; text-decoration: none; display: inline-flex; align-items: center; gap: 4px; }
.admission-meta { display: grid; grid-template-columns: repeat(auto-fit, minmax(130px, 1fr)); gap: 10px; margin: 0; padding: 14px; background: var(--ds-canvas-soft); border-radius: var(--ds-radius-md); } .admission-meta div { display: grid; gap: 2px; } .admission-meta dt { font-size: 12px; color: var(--ds-ink-mute); } .admission-meta dd { margin: 0; font-weight: 600; }
.admission-history { padding: 0 14px; border: 1px solid var(--ds-hairline); border-radius: var(--ds-radius-lg); background: var(--ds-canvas-soft); } .admission-history summary { cursor: pointer; min-height: 44px; line-height: 44px; font-weight: 600; }
.admission-history[open] { padding-bottom: 14px; } .admission-history ol { display: grid; gap: 8px; margin: 0; padding-left: 20px; } .admission-history li { display: flex; flex-wrap: wrap; justify-content: space-between; gap: 12px; color: var(--ds-ink); font-size: 13px; } .admission-history time { color: var(--ds-ink-mute); font-size: 12px; white-space: nowrap; }
.admission-note { margin: 0; padding: 12px; background: var(--ds-primary-wash); border-radius: var(--ds-radius-md); font-size: 13px; } .admission-workflow { display: grid; gap: 14px; } .admission-panel { display: grid; gap: 10px; padding: 16px; box-shadow: none; } .admission-panel h3 { font-size: 15px; margin: 0; } .admission-mini-form { display: grid; grid-template-columns: repeat(auto-fit, minmax(130px, 1fr)); gap: 10px; } .admission-hold-pick { display: grid; gap: 4px; font-size: var(--ds-font-size-md); font-weight: 600; } .admission-hold-pick select { min-height: 44px; font-weight: 400; }
.admission-trial-form { grid-template-columns: repeat(2, minmax(0, 1fr)); align-items: end; }
.admission-empty, .admission-loading { display: grid; justify-items: center; gap: 14px; padding: 48px 24px; text-align: center; color: var(--ds-ink-mute); } .admission-empty.compact { padding: 18px; border: 1px dashed var(--ds-hairline); border-radius: var(--ds-radius-md); display: flex; align-items: center; gap: 10px; text-align: left; } .admission-empty > svg { color: var(--ds-primary-text); }
.admission-skeleton { display: grid; gap: 12px; margin-bottom: 20px; } .admission-skeleton-row { height: 64px; border-radius: var(--ds-radius-md); background: linear-gradient(90deg, var(--ds-surface-0), var(--ds-primary-wash), var(--ds-surface-0)); background-size: 200% 100%; animation: admission-shimmer 1.2s ease-in-out infinite; }
@keyframes admission-shimmer { 0% { background-position: 100% 0; } 100% { background-position: -100% 0; } }

/* Clarity workflow extensions */
.admission-branch-preset-hint { display: block; margin-top: 4px; font-size: 13px; color: var(--ds-cta); font-weight: 500; }
.admission-filters-bar { display: flex; justify-content: space-between; align-items: flex-end; gap: 16px; margin-bottom: 16px; flex-wrap: wrap; }
.admission-stats-strip { display: flex; gap: 8px; align-items: center; flex-wrap: wrap; }
.admission-stat-chip { display: inline-flex; align-items: center; gap: 4px; padding: 4px 10px; border-radius: 999px; background: var(--ds-canvas-soft); border: 1px solid var(--ds-hairline); font-size: 12px; color: var(--ds-ink); }
.admission-stat-chip.unassigned { background: var(--ds-primary-wash); color: var(--ds-cta); font-weight: 600; }
.admission-stat-chip.urgent { background: var(--ds-warning-wash); color: var(--ds-warning); font-weight: 600; }
button.admission-stat-chip { min-height: 44px; height: auto; font-size: 14px; color: var(--ds-ink); }
button.admission-stat-chip[aria-pressed="true"] { border-color: currentColor; }
button.admission-stat-chip:focus-visible { outline: 2px solid var(--ds-cta); outline-offset: 2px; }
.admission-empty-lead { max-width: 580px; font-size: 14px; line-height: 1.6; margin: 0; }
.admission-empty-flow { display: flex; align-items: center; justify-content: center; gap: 8px; padding: 14px 10px; border-radius: var(--ds-radius-md); background: var(--ds-canvas-soft); border: 1px solid var(--ds-hairline); flex-wrap: wrap; }
.admission-flow-step { display: grid; justify-items: center; gap: 2px; min-width: 100px; text-align: center; }
.admission-flow-num { width: 22px; height: 22px; border-radius: 50%; background: var(--ds-primary); color: var(--ds-on-primary); font-size: 11px; font-weight: 800; display: grid; place-items: center; }
.admission-flow-step strong { font-size: 12px; color: var(--ds-ink); } .admission-flow-step small { font-size: 10px; color: var(--ds-ink-mute); }
.admission-empty-actions { display: flex; justify-content: center; gap: 10px; flex-wrap: wrap; }
.admission-empty-hint-card { display: grid; gap: 6px; padding: 14px 18px; border-radius: var(--ds-radius-md); background: var(--ds-primary-wash); border: 1px solid var(--ds-hairline-input); text-align: left; }
.admission-hint-title { display: flex; align-items: center; gap: 6px; color: var(--ds-cta); font-size: 13px; font-weight: 700; }
.admission-empty-hint-card p { margin: 0; font-size: 12px; line-height: 1.5; color: var(--ds-ink); }
.admission-queue-top { display: flex; justify-content: space-between; align-items: center; gap: 6px; }
.admission-badge { display: inline-flex; padding: 2px 8px; border-radius: 999px; font-size: 11px; font-weight: 700; }
.admission-badge.overdue { background: var(--ds-danger-wash); color: var(--ds-danger-text); }
.admission-badge.today { background: var(--ds-warning-wash); color: var(--ds-warning-text); }
.admission-badge.future { background: var(--ds-canvas-soft); color: var(--ds-ink-mute); }
.admission-badge.unassigned { background: var(--ds-primary-wash); color: var(--ds-cta); }
.admission-pipeline-wrapper { container-type: inline-size; padding: 12px 14px; border-radius: var(--ds-radius-md); background: var(--ds-canvas-soft); border: 1px solid var(--ds-hairline); }
.admission-pipeline { display: grid; grid-template-columns: repeat(5, minmax(0, 1fr)); align-items: center; gap: 4px; margin: 0; padding: 0; list-style: none; }
.admission-pipeline-node { display: flex; align-items: center; gap: 4px; font-size: 12px; font-weight: 600; color: var(--ds-ink-mute); }
.admission-pipeline-node:not(:last-child)::after { content: ''; flex: 1; height: 2px; background: var(--ds-hairline); margin: 0 4px; }
.admission-pipeline-node.completed { color: var(--ds-success); } .admission-pipeline-node.completed::after { background: var(--ds-success); }
.admission-pipeline-node.current { color: var(--ds-cta); font-weight: 800; }
.admission-pipeline-marker { flex: none; width: 20px; height: 20px; border-radius: 50%; background: var(--ds-hairline); color: var(--ds-ink-mute); display: grid; place-items: center; font-size: 10px; font-weight: 800; }
.admission-pipeline-node.completed .admission-pipeline-marker { background: var(--ds-success); color: var(--ds-on-primary); }
.admission-pipeline-node.current .admission-pipeline-marker { background: var(--ds-cta); color: var(--ds-on-cta); }
@container (max-width: 480px) {
  .admission-pipeline { align-items: start; }
  .admission-pipeline-node { flex-direction: column; text-align: center; overflow-wrap: anywhere; }
  .admission-pipeline-node:not(:last-child)::after { display: none; }
}
.admission-action-box { display: grid; gap: 12px; padding: 16px; border-radius: var(--ds-radius-lg); background: var(--ds-canvas); border: 2px solid var(--ds-cta); }
.admission-action-title { display: flex; align-items: center; gap: 6px; color: var(--ds-cta); font-size: 15px; font-weight: 700; }
.admission-action-content { display: grid; gap: 10px; }
.admission-action-buttons { display: flex; gap: 10px; flex-wrap: wrap; align-items: center; margin-top: 4px; }
.admission-direct-trial-toggle { margin-top: 4px; border-top: 1px dashed var(--ds-hairline); padding-top: 6px; }
.admission-link-btn { min-height: 44px; padding: 8px 0; border: 0; background: transparent; color: var(--ds-cta); font-size: 12px; font-weight: 600; cursor: pointer; text-decoration: underline; }
.danger-text { color: var(--ds-danger); }

.admission-button { min-height: 44px; height: auto; max-width: 100%; white-space: normal; }

/* The menu takes 250px of an upright iPad, so list and detail stack by the room that is left, not by the screen (#6951). */
@container admission-staff (max-width: 760px) {
  .admission-staff-grid { grid-template-columns: minmax(0, 1fr); }
  .admission-rows { max-height: 31dvh; }
}
@media (max-width: 720px) {
  .admission-filters-bar { flex-direction: column; align-items: stretch; }
  .admission-meta { grid-template-columns: 1fr 1fr; }
  .admission-action-buttons { flex-direction: column; align-items: stretch; }
  .admission-action-buttons .admission-button { width: 100%; }
}
@media (prefers-reduced-motion: reduce) { *, *::before, *::after { animation-duration: .01ms !important; } }
</style>
