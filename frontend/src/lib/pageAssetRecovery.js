// One automatic refresh per app build and tab, including across the refresh itself.
const reloadKey = 'alltrue_page_asset_reload';

export function installPageAssetRecovery(browser = window, buildUrl = import.meta.url) {
  function reloadOnce() {
    try {
      if (browser.sessionStorage.getItem(reloadKey) === buildUrl) return;
      browser.sessionStorage.setItem(reloadKey, buildUrl);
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
