/**
 * Hold loading responses until the visible state has been asserted, even on slow workers.
 * @param {(pending: Promise<void>) => Promise<void>} check
 */
export async function whileResponsesPaused(check) {
  let release;
  const pending = new Promise(resolve => { release = () => resolve(); });
  try {
    await check(pending);
  } finally {
    release();
  }
}
