import { authedFetch } from './authedFetch';

// The timeline and chart can share a plan read across tab changes. Bound the whole request,
// including session resolution and the response body. A timed-out write may have arrived.
export async function studentProfileApi(path, options = {}) {
  const controller = new AbortController();
  const request = async () => {
    const res = await authedFetch(`/api/v1${path}`, {
      ...options, signal: controller.signal,
      headers: { Accept: 'application/json', ...(options.body && { 'Content-Type': 'application/json' }) },
    });
    const body = await res.json().catch(() => ({}));
    if (!res.ok) {
      const error = new Error(res.status === 403 ? '你沒有這位學生學習計畫的權限' : body?.message || `HTTP ${res.status}`);
      error.status = res.status;
      throw error;
    }
    return body;
  };
  let timer;
  const timeout = new Promise((_, reject) => {
    timer = setTimeout(() => {
      reject(new Error('連線逾時，請重新載入'));
      controller.abort();
    }, options.method ? 30_000 : 15_000);
  });
  try { return await Promise.race([request(), timeout]); }
  finally { clearTimeout(timer); }
}
