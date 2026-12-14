/**
 * Start the next read as soon as a slot opens. Preserve the previous
 * allSettled result shape and order even when a loader throws synchronously.
 */
export async function runDashboardLoaders(loaders = {}) {
  const tasks = Object.values(loaders).filter((item) => typeof item === 'function');
  const results = [];
  let next = 0;
  const worker = async () => {
    while (next < tasks.length) {
      const index = next++;
      try {
        const load = tasks[index];
        results[index] = { status: 'fulfilled', value: await load() };
      } catch (reason) {
        results[index] = { status: 'rejected', reason };
      }
    }
  };
  await Promise.all(Array.from({ length: Math.min(5, tasks.length) }, worker));
  return results;
}
