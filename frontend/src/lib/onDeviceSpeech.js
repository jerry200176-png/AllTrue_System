const LANG = 'zh-TW';

/**
 * The browser's speech recognition, only when it can hear Mandarin (Taiwan) on this device; otherwise null.
 * Without `processLocally` a browser may send the sound to its vendor, and a child's name can be in it.
 * Anything not confirmed counts as "cannot". This only asks: it never downloads a language pack.
 * Issue 6726. The evaluation form and the director assistant use this same file.
 */
export async function findOnDeviceRecognition() {
  // Under test automation nobody is speaking, and Chrome's headless test build crashes the page on this question.
  if (globalThis.navigator?.webdriver) return null;
  const Recognition = globalThis.SpeechRecognition || globalThis.webkitSpeechRecognition;
  // Setting an unknown property does nothing, so an older browser would still listen through its vendor.
  if (typeof Recognition?.available !== 'function' || !('processLocally' in Recognition.prototype)) return null;
  try {
    return await Recognition.available({ langs: [LANG], processLocally: true }) === 'available' ? Recognition : null;
  } catch {
    return null;
  }
}

/** A recognition that must stay on the device; the browser reports an error instead of using a server. */
export function createOnDeviceRecognition(Recognition) {
  const recognition = new Recognition();
  recognition.lang = LANG;
  recognition.processLocally = true;
  recognition.continuous = true;
  recognition.interimResults = false;
  return recognition;
}
