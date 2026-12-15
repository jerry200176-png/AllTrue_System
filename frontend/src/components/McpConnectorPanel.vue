<template>
  <div v-if="mcp && mcp.eligible" class="security-block mcp-panel" data-testid="mcp-connector-panel">
    <div class="security-header">
      <div class="mcp-title-row">
        <h4>連接我的 AI 助手（MCP）</h4>
        <span class="status-tag active">僅唯讀查詢</span>
      </div>
    </div>

    <p class="muted">
      讓自己的 Claude 或 ChatGPT 透過 OAuth 授權唯讀查詢 AllTrue 資料，不會修改任何課表、點名或帳務。
    </p>

    <div class="mcp-endpoint-row">
      <label class="mcp-label" for="mcp-endpoint-input">MCP 伺服器網址</label>
      <div class="mcp-copy-group">
        <input
          id="mcp-endpoint-input"
          class="mcp-endpoint-input"
          :value="mcp.endpoint"
          readonly
          aria-label="MCP 伺服器網址"
          data-testid="mcp-endpoint-input"
          @focus="$event.target.select()"
        />
        <Button
          type="button"
          variant="outline"
          size="sm"
          data-testid="mcp-copy-btn"
          @click="copyEndpoint"
        >
          {{ copied ? '已複製' : '複製網址' }}
        </Button>
      </div>
    </div>

    <ol class="mcp-steps">
      <li>在 <strong>Claude</strong>（Settings → Connectors → Add custom connector）或 <strong>ChatGPT</strong>（設定 → Apps／連接器 → 新增 MCP）貼上上方網址，驗證選 OAuth。</li>
      <li>瀏覽器跳轉至 AllTrue 授權頁後，以你的 AllTrue 帳號密碼登入並點「允許」。</li>
      <li>授權完成後即可在對話中查詢下方核准工具；不用時可隨時在下方中斷連線。</li>
    </ol>

    <div v-if="Array.isArray(mcp.tools) && mcp.tools.length > 0" class="mcp-tools" data-testid="mcp-tools-list">
      <div class="mcp-subtitle">目前開放的唯讀工具（{{ mcp.tools.length }} 項）</div>
      <ul>
        <li v-for="tool in mcp.tools" :key="tool.id" data-testid="mcp-tool-item">
          <strong>{{ tool.title }}</strong>（<code>{{ tool.id }}</code>）：{{ tool.description }}
        </li>
      </ul>
    </div>

    <div class="mcp-sessions">
      <div class="mcp-subtitle">已授權的 AI 連線</div>
      <table v-if="aiSessions.length > 0" data-testid="mcp-sessions-table">
        <thead>
          <tr>
            <th>連線</th>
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
      <div v-else class="empty-text" data-testid="mcp-sessions-empty">目前尚無已連線的 AI 助手。</div>
    </div>
  </div>
</template>

<script setup>
import { computed, ref } from 'vue';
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
});

defineEmits(['revoke']);

const copied = ref(false);
let copyTimer = null;

const aiSessions = computed(() =>
  (Array.isArray(props.sessions) ? props.sessions : []).filter((s) => s?.scope === 'mcp')
);

async function copyEndpoint() {
  const value = props.mcp?.endpoint || '';
  if (!value) return;
  try {
    await navigator.clipboard?.writeText(value);
    copied.value = true;
    clearTimeout(copyTimer);
    copyTimer = setTimeout(() => {
      copied.value = false;
    }, 2000);
  } catch {
    copied.value = false;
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
.mcp-panel {
  display: grid;
  gap: 12px;
}

.mcp-title-row {
  display: flex;
  align-items: center;
  gap: 8px;
  flex-wrap: wrap;
}

.mcp-endpoint-row {
  display: grid;
  gap: 6px;
}

.mcp-label,
.mcp-subtitle {
  font-weight: 600;
  font-size: var(--ds-font-size-sm);
  color: var(--ds-text-primary);
}

.mcp-copy-group {
  display: flex;
  gap: 8px;
  align-items: center;
}

.mcp-endpoint-input {
  flex: 1;
  min-width: 0;
  padding: 8px 10px;
  border: 1px solid var(--ds-border);
  border-radius: var(--ds-radius-md);
  background: var(--ds-surface-muted);
  color: var(--ds-text-primary);
  font-size: var(--ds-font-size-sm);
  font-family: monospace;
}

.mcp-steps,
.mcp-tools ul {
  margin: 0;
  padding-left: 20px;
  display: grid;
  gap: 4px;
  font-size: var(--ds-font-size-sm);
  color: var(--ds-text-secondary);
}

.mcp-tools,
.mcp-sessions {
  display: grid;
  gap: 6px;
}
</style>
