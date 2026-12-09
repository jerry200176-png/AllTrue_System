const optionalAssetFailures = new WeakSet();

export function markOptionalAssetFailure(error) {
  if (error instanceof Error) optionalAssetFailures.add(error);
}

// One automatic refresh per app build and tab, including across the refresh itself.
export function installPageAssetRecovery(browser = window, buildUrl = import.meta.url) {
  const reloadKey = 'alltrue_page_asset_reload:' + buildUrl;

  function reloadOnce() {
    try {
      if (browser.sessionStorage.getItem(reloadKey) === '1') return;
      browser.sessionStorage.setItem(reloadKey, '1');
    } catch {
      // Without tab storage we cannot prevent a reload loop. Keep the manual retry.
      return;
    }
    browser.location.reload();
  }

  browser.addEventListener('vite:preloadError', (event) => {
    // Vite emits this before the import rejects. Let the caller handle optional assets first.
    const error = event.payload;
    setTimeout(() => {
      if (!optionalAssetFailures.has(error)) reloadOnce();
    }, 0);
  });
  browser.addEventListener('error', (event) => {
    if (event.message?.includes('MIME type')) reloadOnce();
  }, true);
}
