<template>
  <div class="li-page">

    <AtPageHeader
      title="家長 LINE 通知設定"
      description="設定完成後，家長加入官方帳號即可收到學習報告連結。"
      icon="chat"
      data-guide="line-header"
    >
      <template #actions>
        <AtButton shape="rect" variant="ghost" icon="refresh" :disabled="loading || saving" @click="loadAll">重新整理</AtButton>
      </template>
    </AtPageHeader>

    <!-- 狀態總覽 -->
    <div class="card" data-guide="line-status">
      <div class="li-top">
        <h3>目前連線狀態</h3>
      </div>

      <div v-if="status && !loadError" class="status-row">
        <div class="sc" :class="status.channel_configured ? 'ok' : 'pending'">
          <span class="sc-dot"></span>
          <div>
            <div class="sc-title">LINE 官方帳號</div>
            <div class="sc-desc">{{ status.channel_configured ? '已連線' : '尚未設定' }}</div>
          </div>
        </div>
        <div class="sc" :class="status.liff_configured ? 'ok' : 'pending'">
          <span class="sc-dot"></span>
          <div>
            <div class="sc-title">手機一鍵開啟</div>
            <div class="sc-desc">{{ status.liff_configured ? '已設定' : '尚未設定' }}</div>
          </div>
        </div>
        <div class="sc" :class="status.bound_count > 0 ? 'ok' : 'pending'" data-guide="line-bound-parents">
          <span class="sc-dot"></span>
          <div>
            <div class="sc-title">已綁定家長</div>
            <div class="sc-desc">{{ status.bound_count }} 位</div>
          </div>
        </div>
      </div>
      <div v-else-if="loading" class="hint li-state" role="status" aria-live="polite">載入中…</div>
      <div v-else-if="loadError" class="hint err-banner" role="alert" aria-live="assertive">{{ loadError }}</div>
    </div>

    <!-- 設定表單 -->
    <div class="card" data-guide="line-config">
      <h3>🔑 填入 LINE 設定</h3>
      <p class="hint mb">以下資訊從 LINE 官方帳號後台取得。先看「3 步驟快速開始」，卡住再看下方完整教學與排查。</p>

      <div class="notify-warning mb">
        <strong>重要更新：</strong>LINE Notify 已於 2025-03-31 結束。請使用 LINE Official Account + Messaging API 進行通知設定。
      </div>

      <div v-if="status" class="campus-badge">設定分校：{{ status.campus_name }}</div>

      <div class="quick-start mb">
        <h4>⚡ 3 步驟快速開始（新手建議）</h4>
        <ol>
          <li v-for="(item, idx) in quickStart" :key="idx">{{ item }}</li>
        </ol>
      </div>

      <div class="field">
        <label for="line-channel-token">頻道授權碼 <span class="required">*</span></label>
        <div class="input-row">
          <input
            id="line-channel-token"
            v-model="form.messaging_channel_token"
            :type="show.token ? 'text' : 'password'"
            :placeholder="status?.has_channel_token ? '（已設定，輸入新值可覆蓋）' : '貼上 LINE 後台的頻道授權碼…'"
            :disabled="saving"
            class="mono-input"
          />
          <AtButton type="button" shape="rect" size="sm" variant="ghost" class="toggle-btn" :disabled="saving" @click="show.token = !show.token">{{ show.token ? '隱藏' : '顯示' }}</AtButton>
        </div>
        <p class="field-hint">LINE Developers → Messaging API → Channel access token（請選長期授權碼）</p>
      </div>

      <div class="field">
        <label for="line-channel-secret">頻道密鑰 <span class="required">*</span></label>
        <div class="input-row">
          <input
            id="line-channel-secret"
            v-model="form.messaging_channel_secret"
            :type="show.secret ? 'text' : 'password'"
            :placeholder="status?.has_channel_secret ? '（已設定，輸入新值可覆蓋）' : '貼上 LINE 後台的頻道密鑰…'"
            :disabled="saving"
            class="mono-input"
          />
          <AtButton type="button" shape="rect" size="sm" variant="ghost" class="toggle-btn" :disabled="saving" @click="show.secret = !show.secret">{{ show.secret ? '隱藏' : '顯示' }}</AtButton>
        </div>
        <p class="field-hint">LINE Developers → Basic settings → Channel secret</p>
      </div>

      <div class="field">
        <label for="line-liff-id">手機開啟代碼 <span class="optional">（選填，讓家長在 LINE 內直接開啟頁面）</span></label>
        <input
          id="line-liff-id"
          v-model="form.liff_id"
          type="text"
          placeholder="例：1234567890-AbCdEfGh"
          :disabled="saving"
          class="mono-input"
        />
        <p class="field-hint">LINE Developers → LIFF 分頁建立後會得到一組代碼</p>
      </div>

      <div class="save-row">
        <AtButton shape="rect" variant="primary" :loading="saving" :disabled="!canSaveSettings" @click="saveSettings">
          {{ saving ? '儲存中…' : '儲存設定' }}
        </AtButton>
        <span v-if="saveMsg" class="save-msg" :class="saveOk ? 'ok' : 'err'" role="status" aria-live="polite">{{ saveMsg }}</span>
      </div>
    </div>

    <!-- 刷卡 LINE 通知開關（每間分校自己決定） -->
    <div class="card" v-if="notify">
      <h3>🔔 刷卡通知家長</h3>
      <label class="notify-row">
        <input
          type="checkbox"
          :checked="notify.settings.swipe"
          :disabled="notifySaving"
          @change="toggleNotify('swipe', $event.target)"
        />
        <span>
          <strong>學生刷卡時，用 LINE 通知家長（到班／離班＋照片）</strong>
          <span class="field-hint notify-desc">關掉後刷卡照常記錄出勤，只是不傳 LINE 給家長。</span>
        </span>
      </label>
      <span v-if="notifyMsg" class="save-msg" :class="notifyOk ? 'ok' : 'err'" role="status" aria-live="polite">{{ notifyMsg }}</span>
    </div>

    <SectionCard v-if="status && !loadError" title="Webhook 網址" data-guide="line-webhook">
      <div :class="sectionBody">
        <div class="tw:grid tw:min-w-0 tw:gap-2">
          <h4 class="tw:font-semibold">LINE Webhook</h4>
          <div :class="copyRow">
            <code :class="webhookCode">{{ status.webhook_url }}</code>
            <Button type="button" variant="outline" :class="control.row" @click="copy(status.webhook_url, 'webhook-line')">
              {{ copied === 'webhook-line' ? '已複製 LINE 網址' : '複製 LINE 網址' }}
            </Button>
          </div>
          <p :class="hint">在 LINE Developers 的 Messaging API 貼上網址，並開啟「Use webhook」。</p>
        </div>
        <div class="tw:grid tw:min-w-0 tw:gap-2">
          <h4 class="tw:font-semibold">Telegram Webhook</h4>
          <div :class="copyRow">
            <code :class="webhookCode">{{ telegramWebhookUrl }}</code>
            <Button type="button" variant="outline" :class="control.row" @click="copy(telegramWebhookUrl, 'webhook-telegram')">
              {{ copied === 'webhook-telegram' ? '已複製 Telegram 網址' : '複製 Telegram 網址' }}
            </Button>
          </div>
          <p :class="hint">用 BotFather 或 setWebhook 設定 Telegram Webhook 網址。</p>
        </div>
      </div>
    </SectionCard>

    <SectionCard title="設定步驟" data-guide="line-setup-steps">
      <div :class="sectionBody" class="tw:gap-2">
        <div v-for="(step, i) in steps" :key="i" class="tw:rounded-xl tw:border tw:border-border">
          <Button
            type="button"
            variant="ghost"
            :class="control.row"
            class="tw:h-auto tw:min-h-11 tw:w-full tw:justify-start tw:py-2 tw:text-left tw:whitespace-normal"
            :aria-expanded="openStep === i"
            :aria-controls="`line-step-${i}`"
            @click="openStep = openStep === i ? -1 : i"
          >
            <span class="tw:min-w-0 tw:flex-1">{{ i + 1 }}. {{ step.title }}</span>
            <ChevronDown aria-hidden="true" class="tw:size-4 tw:shrink-0" :class="{ 'tw:rotate-180': openStep === i }" />
          </Button>
          <div v-show="openStep === i" :id="`line-step-${i}`" class="tw:min-w-0 tw:space-y-2 tw:border-t tw:border-border tw:p-4 tw:[overflow-wrap:anywhere]">
            <template v-if="openStep === i">
              <p v-for="(line, j) in step.lines" :key="j" v-html="line"></p>
            </template>
          </div>
        </div>
      </div>
    </SectionCard>

    <SectionCard title="家長綁定說明" data-guide="line-parent-guide">
      <div :class="sectionBody">
        <p>家長加入補習班 LINE 官方帳號後，可傳送以下指令完成綁定。</p>
        <div class="tw:rounded-xl tw:bg-muted tw:p-3">
          <code>綁定 學生姓名<br />例：綁定 王小明</code>
        </div>
        <p :class="hint">綁定成功後，家長傳送任意訊息即可取得查看連結。遇到同名學生，系統會提示改用「綁定 學號」。</p>
        <div class="tw:flex tw:flex-wrap tw:gap-2">
          <Button type="button" variant="outline" :class="control.row" @click="copyParentGuide('short')">
            {{ copied === 'guide-short' ? '已複製家長簡版' : '複製家長簡版' }}
          </Button>
          <Button type="button" variant="outline" :class="control.row" @click="copyParentGuide('full')">
            {{ copied === 'guide-full' ? '已複製管理員長版' : '複製管理員長版' }}
          </Button>
        </div>
      </div>
    </SectionCard>
    <span class="tw:sr-only" aria-live="polite">{{ copied ? '已複製' : '' }}</span>

    <TelegramBindingReview :branch-id="branchId" />

    <SectionCard title="常見錯誤排查">
      <ul :class="sectionBody" class="tw:m-0 tw:list-none">
        <li v-for="item in troubleshooting" :key="item.title" class="tw:grid tw:gap-1">
          <strong>{{ item.title }}</strong>
          <p :class="hint">{{ item.desc }}</p>
        </li>
      </ul>
    </SectionCard>
  </div>
</template>

<script setup>
import { trackedFetch as fetch } from '../lib/loadingBar';
import { ref, onMounted, onBeforeUnmount, watch, computed } from 'vue';
import { ChevronDown } from 'lucide-vue-next';
import { Button } from '@/components/ui/button';
import { SectionCard } from '@/components/ui/page';
import { control } from '@/components/ui/page/tones.js';
import AtButton from '../components/design-system/AtButton.vue';
import AtPageHeader from '../components/design-system/AtPageHeader.vue';
import TelegramBindingReview from '../components/TelegramBindingReview.vue';
import { supabase } from '../supabase';
import { humanizeApiErrorMessage } from '../lib/humanizeApiErrorMessage.js';

const sectionBody = 'tw:grid tw:min-w-0 tw:gap-4 tw:px-5 tw:pb-4';
const hint = 'tw:text-tpl-caption tw:text-tpl-secondary tw:[overflow-wrap:anywhere]';
const copyRow = 'tw:flex tw:min-w-0 tw:flex-col tw:gap-2 tw:rounded-xl tw:bg-muted tw:p-3 tw:sm:flex-row tw:sm:items-center';
const webhookCode = 'tw:min-w-0 tw:flex-1 tw:text-tpl-caption tw:[overflow-wrap:anywhere]';

const props = defineProps({ branchId: { type: Number, default: null } });

const loading = ref(false);
const loadError = ref('');
const saving  = ref(false);
const status  = ref(null);
const saveMsg = ref('');
const saveOk  = ref(true);
const canSaveSettings = computed(() => Boolean(status.value) && !loading.value && !loadError.value && !saving.value);
let campusRevision = 0;
let statusReadRevision = 0;
let saveResetTimer;
let disposed = false;
const copied  = ref('');
let copyResetTimer;
const openStep = ref(0);
const notify = ref(null);
const notifySaving = ref(false);
const notifyMsg = ref('');
const notifyOk = ref(true);

const emptySettings = () => ({ messaging_channel_token: '', messaging_channel_secret: '', liff_id: '' });
const form = ref(emptySettings());
const show = ref({ token: false, secret: false });
const quickStart = [
  '到 LINE Official Account Manager 啟用 Messaging API（會自動建立 channel）',
  '從 LINE Developers 複製頻道授權碼與頻道密鑰，貼回此頁並儲存',
  '在 Messaging API 的 Webhook settings 貼上本頁網址，開啟 Use webhook 並 Verify',
];
const troubleshooting = [
  {
    title: 'Webhook Verify 失敗',
    desc: '確認 URL 完整含分校參數、網址可外網連線，並在 LINE 後台開啟 Use webhook 再重試。',
  },
  {
    title: '授權碼儲存後仍顯示未連線',
    desc: '請重新產生長期授權碼後貼上，避免複製到短期碼或多餘空白字元。',
  },
  {
    title: '頻道密鑰貼錯欄位',
    desc: '頻道密鑰在 Basic settings，不在 Messaging API 的授權碼區塊。',
  },
  {
    title: 'LIFF 可建但家長點開錯頁',
    desc: '請確認 LIFF Endpoint 使用本頁提供網址，不可沿用舊版 /#/parent 路徑。',
  },
  {
    title: '家長綁定無回應',
    desc: '確認 OA 已加為好友、Webhook Verify 成功，並先在本頁確認狀態卡顯示「LINE 官方帳號已連線」。',
  },
];

const telegramWebhookUrl = computed(() => {
  const campusId = status.value?.campus_id;
  if (!campusId) return '';
  const telegramPath = `/api/v1/telegram/webhook/${campusId}`;
  const lineWebhookUrl = String(status.value?.webhook_url || '');
  if (lineWebhookUrl) {
    const replaced = lineWebhookUrl.replace(/\/api\/v1\/line\/webhook\/[^/]+$/, telegramPath);
    if (replaced !== lineWebhookUrl) return replaced;
  }
  const origin = typeof window !== 'undefined' ? window.location.origin : '';
  return `${origin}${telegramPath}`;
});

const steps = computed(() => {
  const origin = typeof window !== 'undefined' ? window.location.origin : '';
  const id = String(form.value.liff_id || status.value?.liff_id_value || '').trim();
  const parentEndpoint = id
    ? `${origin}/?parent_liff_id=${encodeURIComponent(id)}#/parent`
    : `${origin}/#/parent`;
  return [
    {
      title: '建立 LINE 官方帳號 & 開啟 Messaging API',
      lines: [
        '1. 用電腦打開 <strong>LINE Official Account Manager</strong>（<code>manager.line.biz</code>）',
        '2. 登入後點擊右上角「設定」→「Messaging API」→「啟用 Messaging API」',
        '3. 選擇或建立一個 Provider，完成後系統會帶你到 LINE Developers Console',
        '✅ 完成後你就有了一個可以接收訊息的官方帳號',
      ],
    },
    {
      title: '取得頻道授權碼與頻道密鑰',
      lines: [
        '1. 進入 <strong>LINE Developers Console</strong>（<code>developers.line.biz</code>）',
        '2. 點擊你的 Channel → 上方選「<strong>Messaging API</strong>」分頁',
        '3. 往下捲找到「<strong>Channel access token</strong>」→ 點「<strong>Issue</strong>」產生 Token → 複製貼到上方表單',
        '4. 點上方「<strong>Basic settings</strong>」分頁 → 找「<strong>Channel secret</strong>」→ 複製貼到上方表單',
        '5. 回到本頁點「<strong>儲存設定</strong>」',
      ],
    },
    {
      title: '填入 Webhook 網址（讓系統接收家長訊息）',
      lines: [
        '1. 在 LINE Developers → Messaging API 分頁，找「<strong>Webhook settings</strong>」',
        '2. 點「<strong>Edit</strong>」，將上方的 Webhook 網址貼入',
        '3. 開啟「<strong>Use webhook</strong>」開關',
        '4. 點「<strong>Verify</strong>」，若顯示「Success」表示設定成功 ✅（網址結尾會有一組分校代號數字，請完整複製）',
      ],
    },
    {
      title: '（選）設定 LIFF，讓家長在 LINE 內直接開啟頁面',
      lines: [
        '若不設定，家長點連結會用手機瀏覽器開啟，設定後體驗更流暢。',
        '1. 在 LINE Developers → 你的 Channel → 上方選「<strong>LIFF</strong>」分頁',
        '2. 點「<strong>Add</strong>」，Size 選「<strong>Full</strong>」',
        `3. <strong>Endpoint URL</strong> 請填下面這一行（<strong>每個分校都要不同</strong>；多校共用同一網址會讓家長連續跳出「別校」官方帳號授權）：<br><code style="display:block;word-break:break-all;margin:6px 0;">${parentEndpoint}</code>`,
        '若已用舊版只填 <code>/#/parent</code> 建立過 LIFF，請在 LINE Developers 編輯該 LIFF，把 Endpoint 改成上面網址。',
        '4. Scopes 勾選「<strong>profile</strong>」→ 按「Add」建立',
        '5. 建立後會出現 <strong>LIFF ID</strong>（格式：1234567890-xxxxxxxx），複製貼到上方表單儲存（儲存後步驟 3 會顯示含正確 ID 的網址）',
      ],
    },
  ];
});

async function getAuthHeaders() {
  const { data: { session } } = await supabase.auth.getSession();
  const token = session?.access_token;
  const h = { 'Content-Type': 'application/json', Accept: 'application/json' };
  if (token) h['Authorization'] = `Bearer ${token}`;
  return h;
}

async function loadStatus() {
  const requestRevision = ++statusReadRevision;
  const campus = props.branchId;
  const previousLiff = status.value?.liff_id_value || '';
  loading.value = true;
  loadError.value = '';
  try {
    const url = campus ? `/api/v1/line/status?branch_id=${campus}` : '/api/v1/line/status';
    const res = await fetch(url, { headers: await getAuthHeaders(), credentials: 'include' });
    const data = await res.json().catch(() => null);
    if (requestRevision !== statusReadRevision) return;
    if (res.ok) {
      const confirmedCampus = Number(data?.campus_id);
      if (!Number.isInteger(confirmedCampus) || confirmedCampus <= 0 || (campus && campus !== confirmedCampus)) {
        loadError.value = '目前無法確認設定分校，請重新整理。';
        return;
      }
      status.value = data;
      if (form.value.liff_id === previousLiff) form.value.liff_id = data.liff_id_value || '';
    } else {
      const fallback = `無法載入狀態（HTTP ${res.status}）`;
      loadError.value = res.status === 403
        ? '無權限檢視此分校的 LINE 設定'
        : humanizeApiErrorMessage(data?.message, fallback);
    }
  } catch {
    if (requestRevision === statusReadRevision) {
      loadError.value = '連線失敗，請確認網路後再按「重新整理」。';
    }
  } finally {
    if (requestRevision === statusReadRevision) loading.value = false;
  }
}

async function saveSettings() {
  if (!canSaveSettings.value) return;
  const scope = campusRevision;
  const campus = Number(status.value.campus_id);
  const { messaging_channel_token, messaging_channel_secret, liff_id } = form.value;
  const body = { branch_id: campus, liff_id: liff_id.trim() };
  if (messaging_channel_token.trim()) body.messaging_channel_token = messaging_channel_token.trim();
  if (messaging_channel_secret.trim()) body.messaging_channel_secret = messaging_channel_secret.trim();
  saving.value = true;
  saveMsg.value = '';
  clearTimeout(saveResetTimer);
  try {
    const headers = await getAuthHeaders();
    if (scope !== campusRevision) return;
    const res = await fetch('/api/v1/line/settings', {
      method: 'POST',
      headers,
      credentials: 'include',
      body: JSON.stringify(body),
    });
    const data = await res.json();
    if (scope !== campusRevision) return;
    if (res.ok) {
      if (Number(data?.status?.campus_id) !== campus) {
        saveOk.value = false;
        saveMsg.value = '無法確認儲存結果，請重新整理。';
        status.value = null;
        loadError.value = saveMsg.value;
        return;
      }
      saveOk.value = true;
      saveMsg.value = '已儲存設定';
      status.value = data.status;
      resetForm(data.status.liff_id_value || '');
    } else {
      saveOk.value = false;
      saveMsg.value = data.message || '儲存失敗';
    }
  } catch {
    if (scope === campusRevision) {
      saveOk.value = false;
      saveMsg.value = '連線錯誤，請稍後再試';
    }
  } finally {
    saving.value = false;
    if (scope === campusRevision) {
      saveResetTimer = setTimeout(() => { saveMsg.value = ''; }, 4000);
    } else if (!disposed && Number(props.branchId || status.value?.campus_id) === campus) {
      loadStatus();
    }
  }
}

async function copy(text, key) {
  if (!text) return;
  const scope = campusRevision;
  try {
    await navigator.clipboard.writeText(text);
  } catch {
    return;
  }
  if (scope !== campusRevision) return;
  copied.value = key;
  clearTimeout(copyResetTimer);
  copyResetTimer = setTimeout(() => { copied.value = ''; }, 2000);
}

function copyParentGuide(mode = 'short') {
  const shortText = '加入補習班 LINE 官方帳號後，請傳送以下訊息完成綁定：\n\n綁定 學生姓名\n例：綁定 王小明\n\n綁定成功後，傳任何訊息都可以收到查看學習狀況的連結。';
  const fullText = [
    '【LINE 綁定操作（給家長）】',
    '1) 請先加入補習班 LINE 官方帳號',
    '2) 傳送：綁定 學生姓名（例：綁定 王小明）',
    '3) 收到確認訊息後，日後只要傳任意訊息即可收到查看連結',
    '※ 若同名學生，系統會提示改用學號綁定',
  ].join('\n');
  if (mode === 'full') {
    copy(fullText, 'guide-full');
    return;
  }
  copy(shortText, 'guide-short');
}

function notifyUrl() {
  return props.branchId ? `/api/v1/line/notify-settings?branch_id=${props.branchId}` : '/api/v1/line/notify-settings';
}

// 每次讀取／儲存都拿新號碼；只有最新那次的回應能改畫面（防切分校、重新整理跟儲存互相蓋掉）。
let notifySeq = 0;
let reloadAfterSave = false;

async function loadNotify() {
  // 儲存中不讀（可能讀到舊值）：作廢進行中的請求，等存完再讀目前分校。
  if (notifySaving.value) {
    notifySeq++;
    reloadAfterSave = true;
    return;
  }
  const seq = ++notifySeq;
  let data = null;
  try {
    const res = await fetch(notifyUrl(), { headers: await getAuthHeaders(), credentials: 'include' });
    data = res.ok ? await res.json() : null;
  } catch (e) {
    console.error('Failed to load LINE notify settings:', e);
  }
  if (seq === notifySeq) notify.value = data?.settings ? data : null;
}

async function toggleNotify(key, input) {
  const value = input.checked;
  const branch = props.branchId;
  const seq = ++notifySeq;
  notifySaving.value = true;
  notifyMsg.value = '';
  let ok = false;
  let msg = '連線錯誤，請稍後再試';
  let settings = null;
  try {
    const body = { settings: { [key]: value } };
    if (branch != null && branch !== '') body.branch_id = Number(branch);
    const res = await fetch('/api/v1/line/notify-settings', {
      method: 'PUT',
      headers: await getAuthHeaders(),
      credentials: 'include',
      body: JSON.stringify(body),
    });
    const data = await res.json();
    ok = res.ok;
    msg = res.ok ? '已儲存通知設定' : (data.message || '儲存失敗');
    settings = data.settings;
  } catch {
    // msg 維持連線錯誤
  } finally {
    notifySaving.value = false;
    if (seq === notifySeq) {
      notifyOk.value = ok;
      notifyMsg.value = msg;
      if (ok) notify.value = { ...notify.value, settings };
      else input.checked = !value; // 沒存成功 → 勾選框退回原狀
      setTimeout(() => { notifyMsg.value = ''; }, 4000);
    } else if (!ok) {
      input.checked = !value;
    }
    if (reloadAfterSave) {
      reloadAfterSave = false;
      loadNotify();
    }
  }
}

function loadAll() {
  loadStatus();
  loadNotify();
}

function resetForm(liffId = '') {
  form.value = { ...emptySettings(), liff_id: liffId };
  show.value = { token: false, secret: false };
}

onMounted(loadAll);
onBeforeUnmount(() => {
  disposed = true;
  campusRevision++;
  statusReadRevision++;
  clearTimeout(copyResetTimer);
  clearTimeout(saveResetTimer);
});
watch(() => props.branchId, () => {
  campusRevision++;
  resetForm();
  status.value = null;
  saveMsg.value = '';
  clearTimeout(saveResetTimer);
  copied.value = '';
  clearTimeout(copyResetTimer);
  notify.value = null;
  notifyMsg.value = '';
  loadAll();
}, { flush: 'sync' });
</script>

<style scoped>
.li-page { max-width: 780px; margin: 0 auto; }

.card {
  background: var(--ds-canvas);
  border-radius: 14px;
  border: 1px solid var(--ds-canvas-soft);
  box-shadow: 0 2px 8px rgba(15,23,42,0.05);
  padding: 24px;
  margin-bottom: 16px;
}

/* Critical setup actions use the shared touch target and focus treatment. */
.li-page .at-btn,
.li-page input,
.step-head {
  min-height: var(--ds-control-height-touch, 44px);
}
.li-state { padding: 12px 0; }
.err-banner {
  display: flex;
  align-items: flex-start;
  gap: 12px;
  justify-content: space-between;
}
.url-box .at-btn { flex-shrink: 0; }
.url-box :deep(.at-copy) { flex-shrink: 0; }
.url-box :deep(.at-copy .at-btn) { min-height: var(--ds-control-height-touch, 44px); }
.save-row { flex-wrap: wrap; }

h2 { margin: 0 0 4px; font-size: 20px; font-weight: 700; color: var(--ds-ink); }
h3 { margin: 0 0 12px; font-size: 15px; font-weight: 700; color: var(--ds-ink); }
.sub { margin: 0; font-size: 13px; color: var(--ds-ink-mute); }
.hint { font-size: 12px; color: var(--ds-ink-mute); }
.err-banner {
  padding: 12px 14px;
  border-radius: 8px;
  background: var(--ds-danger-wash);
  border: 1px solid var(--ds-danger-wash);
  color: var(--ds-danger);
  font-size: 13px;
  font-weight: 600;
}
.hint.mb { margin-bottom: 14px; }
.mb { margin-bottom: 14px; }

.notify-warning {
  padding: 10px 12px;
  border-radius: 8px;
  border: 1px solid var(--ds-warning);
  background: var(--ds-warning-wash);
  color: var(--ds-warning);
  font-size: 12px;
}

.quick-start {
  border: 1px solid var(--ds-success-wash);
  background: var(--ds-success-wash);
  border-radius: 10px;
  padding: 12px 14px;
}
.quick-start h4 {
  margin: 0 0 8px;
  font-size: 13px;
  color: var(--ds-success);
}
.quick-start ol {
  margin: 0;
  padding-left: 18px;
}
.quick-start li {
  margin: 6px 0;
  font-size: 13px;
  color: var(--ds-ink);
  line-height: 1.5;
}

.li-top {
  display: flex;
  justify-content: space-between;
  align-items: flex-start;
  gap: 12px;
  margin-bottom: 20px;
}

/* Status row */
.status-row { display: flex; gap: 12px; flex-wrap: wrap; }
.sc {
  flex: 1;
  min-width: 140px;
  display: flex;
  align-items: center;
  gap: 10px;
  padding: 12px 14px;
  border-radius: 10px;
  border: 1px solid var(--ds-canvas-soft);
  background: var(--ds-canvas-soft);
}
.sc.ok    { border-color: var(--ds-success-wash); background: var(--ds-success-wash); }
.sc.pending { border-color: var(--ds-warning-wash); background: var(--ds-warning-wash); }
.sc-dot {
  width: 10px; height: 10px;
  border-radius: 50%;
  background: var(--ds-ink-mute);
  flex-shrink: 0;
}
.sc.ok .sc-dot    { background: var(--ds-success); }
.sc.pending .sc-dot { background: var(--ds-warning); }
.sc-title { font-size: 12px; font-weight: 700; color: var(--ds-ink); }
.sc-desc  { font-size: 13px; color: var(--ds-ink-mute); margin-top: 1px; }

/* Form */
.field { margin-bottom: 18px; }
.field label { display: block; font-size: 13px; font-weight: 600; color: var(--ds-ink); margin-bottom: 6px; }
.required { color: var(--ds-danger); }
.optional { font-size: 11px; color: var(--ds-ink-mute); font-weight: 400; }
.field-hint { font-size: 11px; color: var(--ds-ink-mute); margin: 4px 0 0; }

.input-row { display: flex; gap: 8px; }
.input-row input { flex: 1; }

.mono-input {
  width: 100%;
  padding: 10px 12px;
  border: 1px solid var(--ds-canvas-soft);
  border-radius: 8px;
  font-size: 13px;
  font-family: 'Courier New', monospace;
  color: var(--ds-ink);
  background: var(--ds-canvas-soft);
  box-sizing: border-box;
}
.mono-input:focus { outline: none; border-color: var(--ds-success); background: var(--ds-canvas); }

.toggle-btn {
  padding: 0 14px;
  border: 1px solid var(--ds-canvas-soft);
  border-radius: 8px;
  background: var(--ds-canvas-soft);
  font-size: 12px;
  cursor: pointer;
  white-space: nowrap;
  color: var(--ds-ink);
}
.toggle-btn:hover { background: var(--ds-canvas-soft); }

.campus-badge {
  display: inline-block;
  background: var(--ds-canvas-soft);
  color: var(--ds-ink-mute);
  border: 1px solid var(--ds-canvas-soft);
  border-radius: 8px;
  padding: 4px 12px;
  font-size: 12px;
  font-weight: 600;
  margin-bottom: 16px;
}

.save-row { display: flex; align-items: center; gap: 12px; margin-top: 4px; }
.save-msg { font-size: 13px; font-weight: 600; }
.notify-row { display: flex; gap: 10px; align-items: flex-start; padding: 6px 0; cursor: pointer; }
.notify-row input { margin-top: 3px; }
.notify-desc { display: block; }
.save-msg.ok { color: var(--ds-success); }
.save-msg.err { color: var(--ds-danger); }

@media (max-width: 640px) {
  .li-page { width: 100%; }
  .card { padding: 16px; }
  .status-row { flex-direction: column; }
  .li-top { flex-direction: column; }
  .save-row,
  .err-banner {
    align-items: stretch;
    flex-direction: column;
  }
  .save-row .at-btn { width: 100%; }
}
</style>
