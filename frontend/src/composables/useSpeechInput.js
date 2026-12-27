import { getCurrentInstance, onBeforeUnmount, onDeactivated, ref } from 'vue';

/**
 * Speech to text by the browser itself (#6726, #6468). `onText` hears each finished piece of what was said.
 * Our code neither keeps nor sends any sound. `cancel` stops and drops words that are not finished yet.
 */
export function useSpeechInput(onText) {
  const Recognition = globalThis.SpeechRecognition || globalThis.webkitSpeechRecognition;
  const listening = ref(false);
  let current = null; // a stopped one may still answer or end after the next one has started

  function cancel() {
    const last = current;
    current = null;
    listening.value = false;
    last?.abort();
  }

  function toggle() {
    if (!Recognition) return;
    if (listening.value) {
      listening.value = false;
      current.stop(); // the last words still arrive
      return;
    }
    cancel();
    const mine = new Recognition();
    mine.lang = 'zh-TW';
    mine.continuous = true;
    mine.interimResults = false;
    mine.onresult = (event) => {
      if (mine !== current) return;
      for (let i = event.resultIndex; i < event.results.length; i += 1) {
        const words = event.results[i].isFinal ? event.results[i][0].transcript.trim() : '';
        if (words) onText(words);
      }
    };
    mine.onend = () => { if (mine === current) { current = null; listening.value = false; } };
    mine.onerror = () => { if (mine === current) listening.value = false; }; // `end` always follows
    current = mine;
    try {
      mine.start();
      listening.value = true;
    } catch {
      current = null;
    }
  }

  if (getCurrentInstance()) {
    onBeforeUnmount(cancel);
    onDeactivated(cancel); // a kept-alive page is left without being unmounted
  }

  return { supported: Boolean(Recognition), listening, toggle, cancel };
}
