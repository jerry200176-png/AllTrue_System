<template>
  <div class="truefit-shell">
    <header class="truefit-shell__header">
      <div class="truefit-shell__brand">
        <span class="truefit-shell__mark" aria-hidden="true">TF</span>
        <div>
          <p class="truefit-shell__eyebrow">Learning workspace</p>
          <h1 class="truefit-shell__title">TrueFit</h1>
        </div>
      </div>
      <div class="truefit-shell__actions">
        <AtButton
          v-if="!isTrueFitHost()"
          variant="ghost"
          shape="rect"
          icon="arrow_back"
          @click="returnToAdmin"
        >
          返回教務系統
        </AtButton>
      </div>
    </header>

    <main :key="navigation" class="truefit-shell__main">
      <template v-if="resolving">
        <AtButton variant="ghost" shape="rect" icon="arrow_back" @click="goWorkspace">返回今日課程</AtButton>
        <AtSkeleton :rows="3" height="88px" />
      </template>
      <TrueFitPaperFixturePage v-else-if="route.view === 'paper-fixture' && fixtureDemoEnabled" @back="goWorkspace" />
      <TrueFitPrepPlaceholderPage
        v-else-if="route.view === 'prep'"
        :session="selectedSession"
        :token="token"
        @back="goWorkspace"
        @continue="goObserve"
      />
      <TrueFitObservationPage
        v-else-if="route.view === 'observe'"
        :session="selectedSession"
        :token="token"
        @back="goWorkspace"
        @continue="goDiagnose"
      />
      <TrueFitDiagnosisPage
        v-else-if="route.view === 'diagnose'"
        :session="selectedSession"
        :token="token"
        @back="goWorkspace"
        @continue="goRemediate"
      />
      <TrueFitRemediationPage
        v-else-if="route.view === 'remediate'"
        :session="selectedSession"
        :token="token"
        @back="goWorkspace"
        @continue="goMastery"
      />
      <TrueFitMasteryPage
        v-else-if="route.view === 'mastery'"
        :session="selectedSession"
        :token="token"
        @back="goWorkspace"
        @continue="goWorkspace"
      />
      <TrueFitWorkspacePage
        v-else
        :token="token"
        :branch-id="branchId"
        @prepare="goPrep"
        @observe="goObserve"
        @diagnose="goDiagnose"
        @remediate="goRemediate"
        @mastery="goMastery"
      />
      <TrueFitStudentContextPanel
        v-if="!resolving && isStageView && selectedSession"
        :session="selectedSession"
        :token="token"
      />
    </main>
  </div>
</template>

<script setup>
import { computed, onBeforeUnmount, ref, watch } from 'vue';
import AtSkeleton from '../components/design-system/AtSkeleton.vue';
import AtButton from '../components/design-system/AtButton.vue';
import TrueFitStudentContextPanel from '../components/truefit/TrueFitStudentContextPanel.vue';
import TrueFitWorkspacePage from './TrueFitWorkspacePage.vue';
import TrueFitPrepPlaceholderPage from './TrueFitPrepPlaceholderPage.vue';
import TrueFitObservationPage from './TrueFitObservationPage.vue';
import TrueFitDiagnosisPage from './TrueFitDiagnosisPage.vue';
import TrueFitRemediationPage from './TrueFitRemediationPage.vue';
import TrueFitMasteryPage from './TrueFitMasteryPage.vue';
import TrueFitPaperFixturePage from './TrueFitPaperFixturePage.vue';
import {
  parseTrueFitRoute,
  buildTrueFitPrepUrl,
  buildTrueFitObserveUrl,
  buildTrueFitDiagnoseUrl,
  buildTrueFitRemediateUrl,
  buildTrueFitMasteryUrl,
  buildTrueFitWorkspaceUrl,
  buildAdminReturnUrl,
  seedSessionFromPrepRoute,
  matchTodaySession,
} from '../lib/truefitRoute.js';
import { isTrueFitHost } from '../lib/truefitHost.js';
import { fetchTrueFitTodaySessions } from '../lib/truefitApi.js';

const { token, branchId } = defineProps({
  token: { type: String, required: true },
  branchId: { type: [Number, String, null], default: null },
});

const route = ref({ view: 'workspace' });
const isStageView = computed(() =>
  ['prep', 'observe', 'diagnose', 'remediate', 'mastery'].includes(route.value?.view)
);
const selectedSession = ref(null);
const resolving = ref(false);
const navigation = ref(0);
const fixtureDemoEnabled = import.meta.env.DEV;
let activeHash;

// A selected card already contains the lesson. Only an incoming link needs labels.
async function openRoute(session = null) {
  activeHash = window.location.hash;
  const turn = ++navigation.value;
  const next = parseTrueFitRoute() || { view: 'workspace' };
  route.value = next;
  selectedSession.value = session;
  const seed = session ? null : seedSessionFromPrepRoute(next);
  resolving.value = Boolean(seed);
  if (!seed) return;

  let match = null;
  try {
    const payload = await fetchTrueFitTodaySessions({ token, branchId });
    match = matchTodaySession(seed, payload?.data);
  } catch {
    // The stage API still checks the authenticated teacher and lesson.
  }
  if (turn !== navigation.value) return;
  selectedSession.value = match ? { ...seed, ...match } : seed;
  resolving.value = false;
}

function syncRouteFromHash() {
  if (window.location.hash !== activeHash) openRoute();
}

function goWorkspace() {
  window.location.hash = buildTrueFitWorkspaceUrl();
  openRoute();
}

function select(session, buildUrl) {
  window.location.hash = buildUrl(session);
  openRoute(session);
}

const goPrep = (session) => select(session, buildTrueFitPrepUrl);
const goObserve = (session) => select(session, buildTrueFitObserveUrl);
const goDiagnose = (session) => select(session, buildTrueFitDiagnoseUrl);
const goRemediate = (session) => select(session, buildTrueFitRemediateUrl);
const goMastery = (session) => select(session, buildTrueFitMasteryUrl);

function returnToAdmin() {
  window.location.href = buildAdminReturnUrl();
}

if (typeof window !== 'undefined') {
  window.addEventListener('hashchange', syncRouteFromHash);
  openRoute();
}
watch(() => [token, branchId], goWorkspace);
onBeforeUnmount(() => {
  navigation.value++;
  window.removeEventListener('hashchange', syncRouteFromHash);
});
</script>

<style scoped>
.truefit-shell {
  min-height: 100dvh;
  display: flex;
  flex-direction: column;
  background:
    radial-gradient(1200px 420px at 10% -10%, color-mix(in srgb, var(--ds-primary) 8%, transparent), transparent 60%),
    var(--ds-canvas);
  color: var(--ds-text-primary);
}

.truefit-shell__header {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: var(--ds-space-3);
  padding: var(--ds-space-4) var(--ds-space-4) var(--ds-space-3);
  border-bottom: 1px solid var(--ds-hairline);
  background: color-mix(in srgb, var(--ds-surface-0) 92%, transparent);
  backdrop-filter: blur(8px);
  position: sticky;
  top: 0;
  z-index: 10;
}

.truefit-shell__brand {
  display: flex;
  align-items: center;
  gap: var(--ds-space-3);
  min-width: 0;
}

.truefit-shell__mark {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  width: 40px;
  height: 40px;
  border-radius: 12px;
  background: linear-gradient(145deg, var(--ds-primary-deep), var(--ds-primary) 55%, var(--ds-primary-soft));
  color: var(--ds-on-primary);
  font-weight: 800;
  letter-spacing: -0.04em;
  box-shadow: var(--ds-shadow-md);
}

.truefit-shell__eyebrow {
  margin: 0;
  font-size: var(--ds-font-size-xs);
  text-transform: uppercase;
  letter-spacing: 0.08em;
  color: var(--ds-text-tertiary);
}

.truefit-shell__title {
  margin: 0;
  font-size: 1.35rem;
  line-height: 1.1;
  letter-spacing: -0.03em;
}

.truefit-shell__main {
  flex: 1;
  padding: var(--ds-space-4);
  padding-bottom: calc(var(--ds-space-6) + env(safe-area-inset-bottom, 0px));
}

@media (max-width: 560px) {
  .truefit-shell__header {
    padding-inline: var(--ds-space-3);
  }

  .truefit-shell__main {
    padding-inline: var(--ds-space-3);
  }
}
</style>
