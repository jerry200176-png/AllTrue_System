<!-- #6223: one row per assistant, each with the shortest way that exists today, or a plain "no".
     Vendor facts read 2026-12-25: claude.com/docs/connectors/building/directory-vs-custom (install link),
     developers.openai.com/api/docs/guides/developer-mode (menu path), support.google.com/gemini/answer/17209137 (US, English only). -->
<template>
  <SectionCard title="連接我的 AI">
    <ul class="tw:m-0 tw:list-none tw:divide-y tw:divide-border tw:border-t tw:border-border tw:p-0 tw:text-tpl-body">
      <li :class="row" data-testid="ai-row-claude">
        <div class="tw:min-w-0">
          <h4 :class="name">Claude</h4>
          <p :class="fact">付費和免費都能接。公司方案要由管理者新增。</p>
        </div>
        <Button as="a" :href="claudeLink" target="_blank" rel="noopener noreferrer" class="tw:min-h-12 tw:px-6 tw:text-tpl-body tw:no-underline tw:max-md:w-full" data-testid="ai-connect-claude">連接 Claude</Button>
      </li>

      <li :class="row" data-testid="ai-row-chatgpt">
        <div class="tw:min-w-0">
          <h4 :class="name">ChatGPT</h4>
          <p :class="fact">Business、Enterprise 可以接，由公司的管理者新增。Plus、Pro 還不確定能不能接，免費版和 Go 不行。請用電腦設定一次。</p>
        </div>
        <Button type="button" variant="outline" class="tw:min-h-12 tw:px-6 tw:text-tpl-body tw:max-md:w-full" data-testid="mcp-copy-btn" @click="$emit('copy')">
          <span role="status">{{ copied ? '已複製網址' : '複製網址' }}</span>
        </Button>
        <Input
          class="tw:h-12 tw:basis-full tw:text-tpl-body tw:md:text-tpl-body"
          :model-value="endpoint"
          readonly
          aria-label="全真的連線網址"
          data-testid="mcp-endpoint-input"
          @focus="$event.target.select()"
        />
        <ol class="tw:m-0 tw:flex tw:basis-full tw:list-decimal tw:flex-col tw:gap-2 tw:pl-6" data-testid="ai-steps-chatgpt">
          <li>打開 <a href="https://chatgpt.com/plugins" target="_blank" rel="noopener noreferrer" class="tw:font-semibold tw:text-[var(--ds-primary-text)] tw:underline" data-testid="ai-open-chatgpt">ChatGPT 的 Plugins</a>，按「＋」→「Add custom MCP server」。</li>
          <li>名稱填「{{ CONNECTOR_NAME }}」，Server URL 貼上網址，登入選「OAuth」，勾「I understand and want to continue」，按「Create as a plugin」。</li>
          <li>安裝它，跳到全真時用平常的帳號登入並允許。</li>
        </ol>
      </li>

      <li :class="row" data-testid="ai-row-gemini">
        <div class="tw:min-w-0">
          <h4 :class="name">Gemini</h4>
          <p :class="fact">Google 目前只開放美國的英文版。</p>
        </div>
        <StatusBadge tone="neutral">台灣目前無法連接</StatusBadge>
      </li>
    </ul>
  </SectionCard>
</template>

<script setup>
import { computed } from 'vue';
import { Button } from './ui/button';
import { Input } from './ui/input';
import { SectionCard, StatusBadge } from './ui/page';

const CONNECTOR_NAME = '全真';
const props = defineProps({
  endpoint: { type: String, required: true },
  copied: { type: Boolean, default: false },
});
defineEmits(['copy']);

const row = 'tw:flex tw:flex-wrap tw:items-center tw:justify-between tw:gap-3 tw:px-5 tw:py-4';
const name = 'tw:m-0 tw:text-tpl-body tw:font-semibold';
const fact = 'tw:m-0 tw:text-tpl-secondary';

// The link only fills in Claude's own form; the director still confirms there and signs in here.
const claudeLink = computed(() => 'https://claude.ai/customize/connectors?' + new URLSearchParams({
  modal: 'add-custom-connector', connectorName: CONNECTOR_NAME, connectorUrl: props.endpoint,
}));
</script>
