import { defineAsyncComponent, defineComponent, h, onScopeDispose, ref, watch } from 'vue';
import { LOADING_DELAY_MS, useDelayedLoading } from '../composables/useDelayedLoading.js';
import { markOptionalAssetFailure } from '../lib/pageAssetRecovery.js';
import AtSkeleton from './design-system/AtSkeleton.vue';
import { Button } from './ui/button';

// A chunk that fails for a reason other than a stale deploy (main.js reloads those) used to leave the page area empty.
const errorComponent = () => h('div', { role: 'alert', 'data-testid': 'page-load-error', class: 'tw:flex tw:flex-col tw:items-center tw:gap-3 tw:p-8 tw:text-center' }, [
  h('p', { class: 'tw:m-0 tw:text-tpl-body' }, '頁面載入失敗，請檢查網路後重新整理。'),
  h(Button, { size: 'lg', class: 'tw:min-h-11', onClick: () => window.location.reload() }, () => '重新整理'),
]);

// Vite remembers a stylesheet even after its request fails. A second import alone
// would open an unstyled dialog. Retry only the link already inserted by Vite,
// in the same cascade position, before allowing the control to mount.
function retryPreload(error) {
  const link = Array.from(document.head.querySelectorAll('link[rel="stylesheet"]'))
    .find(item => `Unable to preload CSS for ${item.href}` === error.message);
  if (!link) throw error;
  const next = link.cloneNode();
  if (link.nonce) next.nonce = link.nonce;
  return new Promise((resolve, reject) => {
    next.addEventListener('load', resolve, { once: true });
    next.addEventListener('error', () => reject(error), { once: true });
    link.replaceWith(next);
  });
}

// Some browsers remember a failed import for the lifetime of the tab. Only
// retry the hashed chunk Vite preloaded next to this module. Never import a
// URL from an error message, a different origin or an ambiguous set of links.
function retryUrl(chunk, attempt) {
  const base = new URL(/* @vite-ignore */ '.', import.meta.url).href;
  const links = document.head.querySelectorAll('link[rel="modulepreload"], link[rel="preload"][as="script"]');
  const matches = Array.from(links, link => link.href)
    .filter(url => url.startsWith(base + chunk + '-') && /^[\w-]+\.js$/.test(url.slice(base.length + chunk.length + 1)));
  if (matches.length === 1) return matches[0] + '?retry=' + attempt;
}

// Several optional controls can share a page. They should not each replace
// their space with a full-page skeleton while the user is already working.
export function defineAsyncControl(loader, { panel = false, retryLabel, onRetry, retryChunk } = {}) {
  let styleError;
  let failures = 0;
  const load = async () => {
    try {
      if (styleError) {
        await retryPreload(styleError);
        styleError = null;
      }
      const url = failures && retryChunk && retryUrl(retryChunk, failures);
      const module = await (url ? import(/* @vite-ignore */ url) : loader());
      failures = 0;
      return module.default ?? module;
    } catch (error) {
      // Keep the current page and any drafts. Only a failed page navigation
      // should automatically reload the application after a deploy.
      markOptionalAssetFailure(error);
      failures++;
      if (onRetry && error?.message?.startsWith('Unable to preload CSS for ')) styleError = error;
      throw error;
    }
  };
  if (panel) return defineAsyncPage(load);
  if (!retryLabel || !onRetry) return defineAsyncComponent({ loader: load, errorComponent });

  // Let the parent remount only this control. A page reload would lose unsaved work.
  return defineAsyncComponent({
    loader: load,
    errorComponent: () => h('div', {
      role: 'alert',
      class: 'tw:mb-4 tw:flex tw:flex-wrap tw:items-center tw:justify-between tw:gap-3 tw:rounded-2xl tw:bg-card tw:p-4 tw:text-tpl-body tw:text-foreground tw:shadow-tpl-card',
    }, [
      h('span', `${retryLabel}載入失敗，請檢查網路。` + (failures > 1 ? '若持續失敗，請先儲存工作再重新整理頁面。' : '')),
      h(Button, { size: 'lg', class: 'tw:min-h-11', onClick: onRetry }, () => '重新載入工具'),
    ]),
  });
}

export function defineAsyncPage(loader) {
  const visibleSkeletons = new Set();
  const loadingComponent = defineComponent({
    inheritAttrs: false,
    setup() {
      const show = useDelayedLoading(ref(true));
      let finish;
      watch(show, (visible) => {
        if (!visible) return;
        const minimum = new Promise((resolve) => {
          const timer = setTimeout(resolve, LOADING_DELAY_MS);
          finish = () => {
            clearTimeout(timer);
            resolve();
          };
        });
        visibleSkeletons.add(minimum);
        minimum.then(() => visibleSkeletons.delete(minimum));
      }, { flush: 'sync' });
      onScopeDispose(() => finish?.());
      return () => show.value ? h(AtSkeleton, { revealImmediately: true }) : null;
    },
  });

  return defineAsyncComponent({
    delay: 0,
    loadingComponent,
    errorComponent,
    async loader() {
      try {
        const module = await loader();
        return module.default ?? module;
      } finally {
        // Wait for visible skeletons on success and failure, including any shown while waiting.
        while (visibleSkeletons.size) await Promise.all(visibleSkeletons);
      }
    },
  });
}
