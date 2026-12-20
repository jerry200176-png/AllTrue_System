// Use the staging proxy only when its health check passes; otherwise the preview falls back to mocks (#5609).
export const proxyUsable = async (cfg, fetchFn) =>
  cfg?.proxy === true && (await fetchFn('/api/v1/health').then((r) => r.ok).catch(() => false));
