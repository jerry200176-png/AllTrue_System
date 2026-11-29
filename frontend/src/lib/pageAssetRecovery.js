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

  // Vite must keep the import rejected so Vue can show the page's retry action.
  // Cancelling this event instead makes the failed import resolve to undefined.
  browser.addEventListener('vite:preloadError', reloadOnce);
  browser.addEventListener('error', (event) => {
    if (event.message?.includes('MIME type')) reloadOnce();
  }, true);
}
