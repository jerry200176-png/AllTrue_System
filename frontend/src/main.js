// Sentry integrated — DSN injected via VITE_SENTRY_DSN at build time (PR #61 #63 #64)
import { createApp } from 'vue';
import * as Sentry from '@sentry/vue';
import App from './App.vue';
import './styles.css';
import './ui.css';
import { initTextSize } from './composables/useTextSize';
import { installFetchRecorder, installUiRecorder } from './lib/recentApiFailures';
import { installPageAssetRecovery } from './lib/pageAssetRecovery';
import { installCspReports, stripCspReport } from './lib/cspReports';
import { installScheduleWarnings } from './lib/scheduleWarnings';

initTextSize();
installFetchRecorder();
installScheduleWarnings();
installUiRecorder();

installPageAssetRecovery();

const app = createApp(App);

if (import.meta.env.VITE_SENTRY_DSN) {
  Sentry.init({
    app,
    dsn: import.meta.env.VITE_SENTRY_DSN,
    environment: import.meta.env.MODE,
    integrations: [
      Sentry.browserTracingIntegration(),
    ],
    tracesSampleRate: 0.1,
    // 過濾掉不重要的錯誤
    ignoreErrors: [
      'ResizeObserver loop',
      'Network request failed',
      'Load failed',
      // Deploy 後舊 tab 嘗試載入已被新 hash 取代的 chunk，會自動 reload，無需回報
      'Failed to fetch dynamically imported module',
      'Importing a module script failed',
      // 同樣根因：瀏覽器收到 HTML 404 當 JS 執行，reload 後自動解決
      "is not a valid JavaScript MIME type",
      // 一般 fetch() 在網路層失敗（離線 / CORS / DNS / 切頁中止）才會丟 TypeError:
      // Failed to fetch — 4xx/5xx 會 resolve 成 res.ok=false，不會走到這裡。屬環境性、
      // 不可操作的瞬時噪音（Sentry #915 / PHP-LARAVEL-1T）。
      'Failed to fetch',
    ],
    beforeSend(event) {
      // 不回報本地開發的錯誤
      if (import.meta.env.DEV) return null;
      return stripCspReport(event);
    },
  });
  installCspReports({ captureMessage: Sentry.captureMessage });
}

app.mount('#app');
