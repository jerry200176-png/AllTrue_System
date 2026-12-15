<template>
  <div v-if="mcp && mcp.eligible" class="ai-assistant-panel" data-testid="mcp-connector-panel">
    <div class="ai-header">
      <div class="ai-title-row">
        <h3>我的 AI 助理</h3>
        <span :class="['status-tag', aiSessions.length > 0 ? 'active' : 'pending']" data-testid="ai-connection-status">
          {{ aiSessions.length > 0 ? `已連線 ${aiSessions.length} 台` : '尚未連線' }}
        </span>
        <span class="status-tag">僅唯讀查詢</span>
      </div>
      <p class="muted">
        把你平常在用的 ChatGPT 或 Claude 連上 AllTrue，就能直接用講話的方式查分校點名、老師排課空檔、學生現況、請假待補課與本月帳務狀態；不會修改任何課表或帳務。
      </p>
    </div>

    <div class="ai-card">
      <div class="ai-card-head">
        <strong>1. 選擇你平常在用的 AI（2 步驟接好）</strong>
        <div class="ai-client-tabs" role="tablist" aria-label="選擇 AI 應用">
          <button
            type="button"
            role="tab"
            :aria-selected="selectedClient === 'chatgpt'"
            :class="['ai-pill', { active: selectedClient === 'chatgpt' }]"
            data-testid="ai-client-chatgpt"
            @click="selectedClient = 'chatgpt'"
          >
            ChatGPT
          </button>
          <button
            type="button"
            role="tab"
            :aria-selected="selectedClient === 'claude'"
            :class="['ai-pill', { active: selectedClient === 'claude' }]"
            data-testid="ai-client-claude"
            @click="selectedClient = 'claude'"
          >
            Claude
          </button>
        </div>
      </div>

      <div class="ai-endpoint-row">
        <label class="ai-label" for="mcp-endpoint-input">專屬連線網址</label>
        <div class="ai-copy-group">
          <input
            id="mcp-endpoint-input"
            class="ai-endpoint-input"
            :value="mcp.endpoint"
            readonly
            aria-label="專屬連線網址"
            data-testid="mcp-endpoint-input"
            @focus="$event.target.select()"
          />
          <Button
            type="button"
            size="sm"
            data-testid="mcp-copy-btn"
            @click="copyEndpoint"
          >
            {{ copied ? '已複製網址' : '複製連線網址' }}
          </Button>
          <a
            class="ai-settings-link"
            :href="clientGuide.settingsUrl"
            target="_blank"
            rel="noopener noreferrer"
            data-testid="ai-open-settings-link"
          >
            前往 {{ clientGuide.name }} 設定
          </a>
        </div>
      </div>

      <ol class="ai-steps" data-testid="ai-setup-steps">
        <li v-for="(step, idx) in clientGuide.steps" :key="idx">{{ step }}</li>
      </ol>
    </div>

    <div class="ai-card">
      <div class="ai-card-head">
        <strong>2. 接好後可以這樣問（點一下就複製）</strong>
        <Button
          v-if="canCopyBriefing"
          type="button"
          variant="outline"
          size="sm"
          :disabled="loadingBriefing"
          data-testid="ai-copy-briefing-btn"
          @click="copyTodayBriefing"
        >
          {{ briefingBtnLabel }}
        </Button>
      </div>
      <div class="ai-prompt-grid">
        <button
          v-for="(item, idx) in quickPrompts"
          :key="item.text"
          type="button"
          class="ai-prompt-chip"
          data-testid="ai-prompt-chip"
          @click="copyPrompt(idx, item.text)"
        >
          <span class="ai-prompt-tag">{{ copiedPromptIdx === idx ? '已複製' : item.tag }}</span>
          <span class="ai-prompt-text">{{ item.text }}</span>
        </button>
      </div>
      <p v-if="briefingError" class="ai-error" data-testid="ai-briefing-error">{{ briefingError }}</p>
    </div>

    <div v-if="Array.isArray(mcp.tools) && mcp.tools.length > 0" class="ai-card" data-testid="mcp-tools-list">
      <strong>目前 AI 可以幫你查（{{ mcp.tools.length }} 項）</strong>
      <ul class="ai-tools-ul">
        <li v-for="tool in mcp.tools" :key="tool.id" data-testid="mcp-tool-item">
          <strong>{{ tool.title }}</strong>：{{ tool.description }}
        </li>
      </ul>
    </div>

    <div class="ai-card">
      <strong>已連線的 AI 裝置</strong>
      <table v-if="aiSessions.length > 0" class="ai-sessions-table" data-testid="mcp-sessions-table">
        <thead>
          <tr>
            <th>裝置</th>
            <th>建立時間</th>
            <th>到期時間</th>
            <th>操作</th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="session in aiSessions" :key="session.token_id" data-testid="mcp-session-row">
            <td>{{ session.device_label || 'AI 連線' }}</td>
            <td>{{ formatDateTime(session.created_at) }}</td>
            <td>{{ formatDateTime(session.expires_at) }}</td>
            <td>
              <Button
                type="button"
                variant="outline"
                size="sm"
                :disabled="revokingId === session.token_id"
                data-testid="mcp-revoke-btn"
                @click="$emit('revoke', session.token_id)"
              >
                {{ revokingId === session.token_id ? '中斷中...' : '中斷連線' }}
              </Button>
            </td>
          </tr>
        </tbody>
      </table>
      <div v-else class="empty-text" data-testid="mcp-sessions-empty">目前還沒有連上任何 AI，依上方兩步驟設定即可開始使用。</div>
    </div>
  </div>
</template>

<script setup>
import { computed, ref } from 'vue';
import { trackedFetch as fetch } from '../lib/loadingBar';
import { Button } from './ui/button';

const props = defineProps({
  mcp: {
    type: Object,
    default: null,
  },
  sessions: {
    type: Array,
    default: () => [],
  },
  revokingId: {
    type: Number,
    default: null,
  },
  token: {
    type: String,
    default: '',
  },
  branchId: {
    type: Number,
    default: null,
  },
});

defineEmits(['revoke']);

const CLIENT_GUIDES = {
  chatgpt: {
    name: 'ChatGPT',
    settingsUrl: 'https://chatgpt.com/#settings/Connectors',
    steps: [
      '點右方「前往 ChatGPT 設定」→ 進到「應用程式／連接器」→ 點「新增連接器」，貼上上方專屬連線網址並儲存。',
      '畫面跳回 AllTrue 時，輸入你的 AllTrue 帳號密碼並點「允許」就完成了。',
    ],
  },
  claude: {
    name: 'Claude',
    settingsUrl: 'https://claude.ai/settings/connectors',
    steps: [
      '點右方「前往 Claude 設定」→ 點「新增自訂連接器」，貼上上方專屬連線網址並儲存。',
      '畫面跳回 AllTrue 時，輸入你的 AllTrue 帳號密碼並點「允許」就完成了。',
    ],
  },
};

const PROMPT_CATALOG = [
  { tag: '今日班務', tool: 'director_briefing', text: '幫我整理今天分校的點名進度與最需要優先處理的事項' },
  { tag: '查學生現況', tool: 'student_snapshot', text: '幫我查學生王小明的在學課程、剩餘堂數、近期請假與帳務摘要' },
  { tag: '請假與待補課', tool: 'leave_and_makeup_list', text: '這週有哪些學生請假還沒排補課？有哪些還在等老師回覆？' },
  { tag: '當月帳務對帳', tool: 'billing_status_lookup', text: '幫我列出這個月分校已確認入帳、已回報待對帳與未繳的帳單' },
  { tag: '找排課空檔', tool: 'find_available_slots', text: '幫我查這週下午 14:00 到 16:00 哪些老師有空可以排一對一？' },
  { tag: '看所有功能', tool: null, text: '目前你可以幫我查哪些 AllTrue 資料？怎麼問你最準？' },
  { tag: '查回報進度', tool: 'my_reports', text: '我最近在 AllTrue 回報的意見與建議處理得如何了？' },
];

const quickPrompts = computed(() => {
  const tools = Array.isArray(props.mcp?.tools) ? props.mcp.tools : [];
  if (tools.length === 0) {
    return PROMPT_CATALOG;
  }
  const available = new Set(tools.map((t) => t?.id).filter(Boolean));
  return PROMPT_CATALOG.filter((item) => item.tool === null || available.has(item.tool));
});

const selectedClient = ref('chatgpt');
const copied = ref(false);
const copiedPromptIdx = ref(-1);
const loadingBriefing = ref(false);
const copiedBriefing = ref(false);
const briefingError = ref('');
let copyTimer = null;
let promptTimer = null;
let briefingTimer = null;

const clientGuide = computed(() => CLIENT_GUIDES[selectedClient.value] || CLIENT_GUIDES.chatgpt);

const aiSessions = computed(() =>
  (Array.isArray(props.sessions) ? props.sessions : []).filter((s) => s?.scope === 'mcp')
);

const canCopyBriefing = computed(() => Boolean(props.token && props.branchId));

const briefingBtnLabel = computed(() => {
  if (loadingBriefing.value) return '整理今日重點中...';
  if (copiedBriefing.value) return '已複製今日重點（無個資）';
  return '免設定：複製今日分校重點';
});

async function writeClipboard(text) {
  await navigator.clipboard?.writeText(text);
}

async function copyEndpoint() {
  const value = props.mcp?.endpoint || '';
  if (!value) return;
  try {
    await writeClipboard(value);
    copied.value = true;
    clearTimeout(copyTimer);
    copyTimer = setTimeout(() => {
      copied.value = false;
    }, 2000);
  } catch {
    copied.value = false;
  }
}

async function copyPrompt(idx, text) {
  try {
    await writeClipboard(text);
    copiedPromptIdx.value = idx;
    clearTimeout(promptTimer);
    promptTimer = setTimeout(() => {
      copiedPromptIdx.value = -1;
    }, 2000);
  } catch {
    copiedPromptIdx.value = -1;
  }
}

async function copyTodayBriefing() {
  if (!canCopyBriefing.value || loadingBriefing.value) return;
  loadingBriefing.value = true;
  briefingError.value = '';
  try {
    const res = await fetch(`/api/v1/director/today-sessions?branch_id=${encodeURIComponent(props.branchId)}`, {
      headers: { Authorization: `Bearer ${props.token}`, Accept: 'application/json' },
    });
    if (!res.ok) throw new Error('暫時無法讀取今日分校資料');
    const json = await res.json();
    const rows = Array.isArray(json?.data) ? json.data : [];
    let pending = 0;
    let unmarked = 0;
    let leaveRequested = 0;
    for (const r of rows) {
      if (r?.ended_unmarked) unmarked += 1;
      if (r?.status === 'scheduled' || r?.ended_unmarked) pending += 1;
      if (r?.status === 'leave_requested') leaveRequested += 1;
    }
    // Zero student PII: aggregate counts only, safe to paste into any free AI.
    const summary = [
      `AllTrue 分校今日重點（${json?.date || '今日'}，不含學生個資）：`,
      `- 今日課堂總數：${rows.length} 堂`,
      `- 待點名：${pending} 堂（其中已下課待補登：${unmarked} 堂）`,
      `- 請假申請中：${leaveRequested} 堂`,
      '請幫我排一下今天處理這些班務的優先順序與提醒清單。',
    ].join('\n');
    await writeClipboard(summary);
    copiedBriefing.value = true;
    clearTimeout(briefingTimer);
    briefingTimer = setTimeout(() => {
      copiedBriefing.value = false;
    }, 2500);
  } catch {
    briefingError.value = '暫時無法整理今日重點，請稍後再試。';
  } finally {
    loadingBriefing.value = false;
  }
}

function formatDateTime(value) {
  if (!value) return '-';
  const date = new Date(value);
  if (Number.isNaN(date.getTime())) return String(value);
  return date.toLocaleString('zh-TW', { hour12: false });
}
</script>

<style scoped>
.ai-assistant-panel {
  display: grid;
  gap: 16px;
}

.ai-header {
  display: grid;
  gap: 6px;
}

.ai-title-row {
  display: flex;
  align-items: center;
  gap: 8px;
  flex-wrap: wrap;
}

.ai-title-row h3 {
  margin: 0;
}

.ai-card {
  display: grid;
  gap: 12px;
  padding: 16px;
  border: 1px solid var(--ds-border);
  border-radius: var(--ds-radius-lg);
  background: var(--ds-surface);
}

.ai-card-head {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 10px;
  flex-wrap: wrap;
}

.ai-client-tabs {
  display: inline-flex;
  gap: 6px;
  padding: 3px;
  border-radius: var(--ds-radius-md);
  background: var(--ds-surface-muted);
}

.ai-pill {
  border: none;
  background: transparent;
  color: var(--ds-text-secondary);
  padding: 5px 12px;
  border-radius: var(--ds-radius-sm);
  font-size: var(--ds-font-size-sm);
  font-weight: 600;
  cursor: pointer;
}

.ai-pill.active {
  background: var(--ds-surface);
  color: var(--ds-text-primary);
  box-shadow: var(--ds-shadow-sm);
}

.ai-endpoint-row {
  display: grid;
  gap: 6px;
}

.ai-label {
  font-size: var(--ds-font-size-sm);
  font-weight: 600;
  color: var(--ds-text-primary);
}

.ai-copy-group {
  display: flex;
  gap: 8px;
  align-items: center;
  flex-wrap: wrap;
}

.ai-endpoint-input {
  flex: 1;
  min-width: 220px;
  padding: 8px 10px;
  border: 1px solid var(--ds-border);
  border-radius: var(--ds-radius-md);
  background: var(--ds-surface-muted);
  color: var(--ds-text-primary);
  font-size: var(--ds-font-size-sm);
  font-family: monospace;
}

.ai-settings-link {
  font-size: var(--ds-font-size-sm);
  font-weight: 600;
  color: var(--ds-primary);
  text-decoration: underline;
  white-space: nowrap;
}

.ai-steps,
.ai-tools-ul {
  margin: 0;
  padding-left: 20px;
  display: grid;
  gap: 6px;
  font-size: var(--ds-font-size-sm);
  color: var(--ds-text-secondary);
  line-height: 1.5;
}

.ai-prompt-grid {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(230px, 1fr));
  gap: 8px;
}

.ai-prompt-chip {
  display: grid;
  gap: 4px;
  text-align: left;
  padding: 10px 12px;
  border: 1px solid var(--ds-border);
  border-radius: var(--ds-radius-md);
  background: var(--ds-surface-muted);
  cursor: pointer;
  transition: border-color 0.15s ease;
}

.ai-prompt-chip:hover {
  border-color: var(--ds-primary);
}

.ai-prompt-tag {
  font-size: var(--ds-font-size-xs);
  font-weight: 600;
  color: var(--ds-primary);
}

.ai-prompt-text {
  font-size: var(--ds-font-size-sm);
  color: var(--ds-text-primary);
  line-height: 1.4;
}

.ai-error {
  margin: 0;
  font-size: var(--ds-font-size-sm);
  color: var(--ds-danger);
}
</style>
