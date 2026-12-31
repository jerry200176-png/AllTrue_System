<template>
  <div class="tw:mx-auto tw:grid tw:w-full tw:min-w-0 tw:max-w-3xl tw:gap-4 tw:px-[calc(var(--ds-space-4)-10px)] tw:pb-24 tw:text-tpl-body tw:text-foreground tw:md:px-0 tw:md:pb-10" data-testid="line-integration">
    <PageHeader
      title="家長 LINE 通知設定"
      context="家長加入分校官方帳號並完成綁定後，即可查看學習狀況。"
      data-guide="line-header"
    >
      <template #actions>
        <Button type="button" variant="outline" :class="control.page" :disabled="loading || saving" @click="loadAll">
          重新整理
        </Button>
      </template>
    </PageHeader>

    <SectionCard title="目前連線狀態" data-guide="line-status">
      <dl v-if="status && !loadError" class="tw:grid tw:min-w-0 tw:border-t tw:border-border tw:sm:grid-cols-3">
        <div :class="statusFact">
          <dt>LINE 官方帳號</dt>
          <dd class="tw:font-semibold">{{ status.channel_configured ? '已連線' : '尚未設定' }}</dd>
        </div>
        <div :class="statusFact">
          <dt>手機一鍵開啟</dt>
          <dd class="tw:font-semibold">{{ status.liff_configured ? '已設定' : '尚未設定' }}</dd>
        </div>
        <div :class="statusFact" data-guide="line-bound-parents">
          <dt>已綁定家長</dt>
          <dd class="tw:font-semibold tw:tabular-nums">{{ status.bound_count }} 位</dd>
        </div>
      </dl>
      <div v-else-if="loading" role="status" aria-label="正在載入 LINE 設定" :class="sectionBody">
        <Skeleton class="tw:h-11" />
      </div>
      <div v-else-if="loadError" :class="sectionBody">
        <Alert tone="danger" title="無法載入連線狀態">
          <p class="tw:[overflow-wrap:anywhere]">{{ loadError }}</p>
          <Button type="button" variant="outline" :class="control.row" class="tw:mt-2" @click="loadAll">重試</Button>
        </Alert>
      </div>
    </SectionCard>

    <SectionCard title="填入 LINE 設定" data-guide="line-config">
      <div :class="sectionBody">
        <p v-if="status" class="tw:[overflow-wrap:anywhere]">設定分校：<strong>{{ status.campus_name }}</strong></p>
        <Alert tone="warning" title="LINE Notify 已停止服務">
          <p>請使用 LINE 官方帳號和 Messaging API 設定通知。</p>
        </Alert>
        <details class="tw:min-w-0 tw:rounded-xl tw:border tw:border-border">
          <summary :class="disclosure">快速開始</summary>
          <ol class="tw:m-0 tw:list-decimal tw:space-y-2 tw:pb-4 tw:pl-9 tw:pr-4 tw:text-tpl-body">
            <li v-for="item in quickStart" :key="item">{{ item }}</li>
          </ol>
        </details>
        <form class="tw:min-w-0" @submit.prevent="saveSettings">
          <fieldset class="tw:m-0 tw:grid tw:min-w-0 tw:gap-4 tw:border-0 tw:p-0" :disabled="saving">
            <div :class="field">
              <label for="line-channel-token" class="tw:text-tpl-body tw:font-semibold">頻道授權碼</label>
              <div class="tw:grid tw:min-w-0 tw:grid-cols-[minmax(0,1fr)_auto] tw:gap-2">
                <Input
                  id="line-channel-token"
                  v-model="form.messaging_channel_token"
                  :type="show.token ? 'text' : 'password'"
                  :placeholder="status?.has_channel_token ? '已設定，可輸入新值' : '貼上頻道授權碼'"
                  aria-describedby="line-token-hint"
                  :class="codeInput"
                />
                <Button type="button" variant="outline" :class="control.row" aria-controls="line-channel-token" @click="show.token = !show.token">
                  {{ show.token ? '隱藏授權碼' : '顯示授權碼' }}
                </Button>
              </div>
              <p id="line-token-hint" :class="hint">LINE Developers → Messaging API → Channel access token（請選長期授權碼）</p>
            </div>
            <div :class="field">
              <label for="line-channel-secret" class="tw:text-tpl-body tw:font-semibold">頻道密鑰</label>
              <div class="tw:grid tw:min-w-0 tw:grid-cols-[minmax(0,1fr)_auto] tw:gap-2">
                <Input
                  id="line-channel-secret"
                  v-model="form.messaging_channel_secret"
                  :type="show.secret ? 'text' : 'password'"
                  :placeholder="status?.has_channel_secret ? '已設定，可輸入新值' : '貼上頻道密鑰'"
                  aria-describedby="line-secret-hint"
                  :class="codeInput"
                />
                <Button type="button" variant="outline" :class="control.row" aria-controls="line-channel-secret" @click="show.secret = !show.secret">
                  {{ show.secret ? '隱藏密鑰' : '顯示密鑰' }}
                </Button>
              </div>
              <p id="line-secret-hint" :class="hint">LINE Developers → Basic settings → Channel secret</p>
            </div>
            <div :class="field">
              <label for="line-liff-id" class="tw:text-tpl-body tw:font-semibold">手機開啟代碼 <span class="tw:font-normal tw:text-tpl-secondary">（選填）</span></label>
              <Input
                id="line-liff-id"
                v-model="form.liff_id"
                type="text"
                placeholder="例：1234567890-AbCdEfGh"
                aria-describedby="line-liff-hint"
                :class="codeInput"
              />
              <p id="line-liff-hint" :class="hint">從 LINE Developers 的 LIFF 分頁取得，讓家長在 LINE 內直接打開頁面。</p>
            </div>
            <div class="tw:flex tw:min-w-0 tw:flex-wrap tw:items-center tw:gap-3">
              <Button type="submit" :class="control.page" class="tw:w-full tw:sm:w-auto" :disabled="!canSaveSettings">{{ saving ? '儲存中…' : '儲存設定' }}</Button>
              <p v-if="saveMsg" role="status" :class="saveOk ? toneText.success : toneText.danger">{{ saveMsg }}</p>
            </div>
          </fieldset>
        </form>
      </div>
    </SectionCard>

    <SectionCard v-if="notify" title="家長通知管道">
      <div :class="sectionBody">
        <label v-for="item in notifyOptions" :key="item.key" class="tw:relative tw:flex tw:min-h-11 tw:cursor-pointer tw:items-start tw:gap-3 tw:rounded-xl tw:border tw:border-border tw:p-3 tw:text-tpl-body tw:focus-within:ring-3 tw:focus-within:ring-ring/50">
          <input
            type="checkbox"
            class="tw:peer tw:absolute tw:inset-0 tw:z-10 tw:m-0 tw:h-full tw:w-full tw:cursor-pointer tw:opacity-0"
            :data-testid="`notify-${item.key}`"
            :aria-describedby="`notify-${item.key}-description`"
            :aria-labelledby="`notify-${item.key}-label`"
            :checked="notify.settings[item.key]"
            :disabled="notifySaving || item.disabled"
            @change="toggleNotify(item.key, $event.target)"
          />
          <span aria-hidden="true" class="tw:mt-0.5 tw:grid tw:size-5 tw:shrink-0 tw:place-items-center tw:rounded tw:border tw:border-input tw:text-transparent tw:peer-checked:border-primary tw:peer-checked:bg-primary tw:peer-checked:text-primary-foreground tw:peer-disabled:opacity-50">
            <Check class="tw:size-4" />
          </span>
          <span class="tw:min-w-0">
            <strong :id="`notify-${item.key}-label`">{{ item.label }}</strong>
            <span :id="`notify-${item.key}-description`" :class="hint" class="tw:mt-1 tw:block">{{ item.description }}</span>
          </span>
        </label>
        <p v-if="notifyMsg" role="status" :class="notifyOk ? toneText.success : toneText.danger">{{ notifyMsg }}</p>
      </div>
    </SectionCard>

    <SectionCard v-if="status" title="Webhook 網址" data-guide="line-webhook">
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
        <p v-if="checkingGuide" aria-live="polite" :class="hint">正在確認分校的綁定方式…</p>
        <template v-else>
          <p>{{ guide.start }}</p>
          <ol v-if="selfService" class="tw:grid tw:list-decimal tw:gap-2 tw:pl-5">
            <li v-for="step in guide.steps" :key="step">{{ step }}</li>
          </ol>
          <template v-else>
            <p>{{ guide.qr }}</p>
            <p>{{ guide.phone }}</p>
            <div class="tw:min-w-0 tw:rounded-xl tw:bg-muted tw:p-3 tw:[overflow-wrap:anywhere]">
              <code>{{ guide.command }}<br />{{ guide.example }}</code>
            </div>
          </template>
          <p :class="hint">{{ guide.success }}</p>
          <p :class="hint">{{ selfService ? guide.contact : guide.help }}</p>
        </template>
        <div class="tw:flex tw:flex-wrap tw:gap-2">
          <Button type="button" variant="outline" :class="control.row" :disabled="checkingGuide" @click="copyParentGuide('short')">
            {{ copied === 'guide-short' ? '已複製家長簡版' : '複製家長簡版' }}
          </Button>
          <Button type="button" variant="outline" :class="control.row" :disabled="checkingGuide" @click="copyParentGuide('full')">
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
import { Check, ChevronDown } from 'lucide-vue-next';
import { Alert } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { PageHeader, SectionCard } from '@/components/ui/page';
import { control, toneText } from '@/components/ui/page/tones.js';
import { Skeleton } from '@/components/ui/skeleton';
import TelegramBindingReview from '../components/TelegramBindingReview.vue';
import { supabase } from '../supabase';
import { humanizeApiErrorMessage } from '../lib/humanizeApiErrorMessage.js';

const sectionBody = 'tw:grid tw:min-w-0 tw:gap-4 tw:px-5 tw:pb-4';
const statusFact = 'tw:grid tw:min-w-0 tw:grid-cols-2 tw:items-baseline tw:gap-x-3 tw:gap-y-1 tw:px-5 tw:py-3 tw:not-last:border-b tw:not-last:border-border tw:sm:block tw:sm:not-last:border-r tw:sm:not-last:border-b-0';
const field = 'tw:grid tw:min-w-0 tw:gap-2';
const hint = 'tw:text-tpl-caption tw:text-tpl-secondary tw:[overflow-wrap:anywhere]';
const codeInput = 'tw:h-11 tw:font-mono tw:text-tpl-body';
const copyRow = 'tw:flex tw:min-w-0 tw:flex-col tw:gap-2 tw:rounded-xl tw:bg-muted tw:p-3 tw:sm:flex-row tw:sm:items-center';
const webhookCode = 'tw:min-w-0 tw:flex-1 tw:text-tpl-caption tw:[overflow-wrap:anywhere]';
const disclosure = 'tw:min-h-11 tw:cursor-pointer tw:px-4 tw:py-2.5 tw:font-semibold tw:focus-visible:ring-3 tw:focus-visible:ring-ring/50';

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
const notifyOptions = computed(() => {
  const options = [{
    key: 'swipe',
    label: '學生刷卡時，用 LINE 通知家長（到班／離班＋照片）',
    description: '關閉 LINE 後，刷卡仍會記錄出勤。',
  }];
  const data = notify.value;
  if (typeof data?.settings.swipe_telegram === 'boolean') {
    options.push({
      key: 'swipe_telegram',
      label: '優先用 Telegram 通知到班、離班',
      disabled: !data.telegram_ready && !data.settings.swipe_telegram,
      description: data.telegram_ready
        ? '已驗證私聊的家長只收 Telegram 文字，不另傳 LINE 或照片。其他家長依上方設定通知。'
        : '請先聯絡管理員完成本分校的 Telegram 機器人與私聊驗證設定。目前依 LINE 設定通知。',
    });
  }
  if (typeof data?.settings.billing_telegram === 'boolean') {
    options.push({
      key: 'billing_telegram',
      label: '繳費單與收據優先用 Telegram',
      disabled: !data.telegram_ready && !data.settings.billing_telegram,
      description: data.telegram_ready
        ? '只在你按下傳送時通知，不會自動催繳。已驗證私聊的家長只收 Telegram，其他符合資格的家長收 LINE。關閉後仍可手動傳 LINE。'
        : '請先完成本分校的 Telegram 機器人與私聊驗證設定。關閉後仍可手動傳 LINE。',
    });
  }
  return options;
});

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

// Use the same public availability check as the parent form. A missing route on
// an older release, a closed campus or a slow response keeps the existing paths.
const formState = ref('unavailable');
const checkingGuide = computed(() => loading.value || saving.value || formState.value === 'checking');
const selfService = computed(() => formState.value === 'available');
watch([status, loading, loadError, saving], async ([campus, busy, error, writing], _, onCleanup) => {
  formState.value = 'unavailable';
  if (busy || error || writing || !campus?.channel_configured || !campus.campus_name) return;
  const controller = new AbortController();
  formState.value = 'checking';
  const timer = setTimeout(() => {
    controller.abort();
    formState.value = 'unavailable';
  }, 5000);
  onCleanup(() => {
    clearTimeout(timer);
    controller.abort();
  });
  let available = false;
  try {
    const res = await fetch('/api/v1/parent/binding-form?campus_id=' + Number(campus.campus_id), {
      headers: { Accept: 'application/json' }, credentials: 'omit', cache: 'no-store', signal: controller.signal,
    });
    const data = res.ok && await res.json();
    available = data?.campus_name === campus.campus_name && typeof data.line_id === 'string' && !!data.line_id.trim();
  } catch {
    // The QR and registered-phone instructions work without the form.
  } finally {
    clearTimeout(timer);
    if (!controller.signal.aborted) formState.value = available ? 'available' : 'unavailable';
  }
}, { flush: 'sync' });

const guide = {
  start: '請先加入分校 LINE 官方帳號。',
  steps: [
    '在歡迎訊息點「綁定孩子」，或私訊「綁定孩子」取得連結。',
    '填寫孩子姓名、您和孩子的關係及您的手機，點「複製申請，打開 LINE」。',
    '在 LINE 核對分校，貼上文字後按「傳送」才算送出申請。',
    '等分校確認，請留意 LINE 通知。',
  ],
  qr: '收到專屬 QR Code 或連結？請用 LINE 掃碼或開啟連結，直接送出畫面上的綁定碼。請勿轉傳。',
  phone: '已登記手機但沒有綁定碼？請用登記的號碼，依下列格式私訊分校。',
  command: '綁定 學生姓名 家長手機',
  example: '例：綁定 王小明 0912345678',
  exampleHint: '請換成孩子的姓名和您登記的手機號碼。「綁定」、姓名和手機之間各空一格。',
  success: '收到「綁定成功」後，請核對孩子姓名和分校，再點「查看學習狀況」。',
  help: '還沒登記手機或不確定？請先私訊分校，勿在群組提供個人資料。',
  contact: '如果沒收到回覆，請私訊分校，勿在群組提供個人資料。',
};

function copyParentGuide(mode = 'short') {
  if (checkingGuide.value) return;
  const full = mode === 'full';
  const lines = [guide.start];
  if (full) lines.unshift('【家長 LINE 綁定說明】');
  if (selfService.value) lines.push(...guide.steps.map((step, i) => (i + 1) + '. ' + step));
  if (!selfService.value || full) {
    if (selfService.value) lines.push('', '已有綁定碼或已登記手機？也可以選以下一種方式，無須重複申請。');
    lines.push(guide.qr, guide.phone, guide.command, guide.example);
    if (full) lines.push(guide.exampleHint);
  }
  lines.push(guide.success, selfService.value ? guide.contact : guide.help);
  copy(lines.join('\n'), 'guide-' + mode);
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
  if (seq === notifySeq) {
    const sameCampus = !props.branchId || Number(data?.campus_id) === props.branchId;
    notify.value = sameCampus && data?.settings ? data : null;
  }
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
