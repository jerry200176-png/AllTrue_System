import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { flushPromises, mount } from '@vue/test-utils';
import { useSpeechInput } from '../useSpeechInput.js';

let made;
let heard;
let view;
let answer;
class Recognition {
  static available = vi.fn(async () => answer);
  static install = vi.fn();
  constructor() { made.push(this); }
  start = vi.fn();
  stop = vi.fn();
  abort = vi.fn();
}
Recognition.prototype.processLocally = false;
const said = (...pieces) => ({ resultIndex: 0, results: pieces.map(([transcript, isFinal = true]) => Object.assign([{ transcript }], { isFinal })) });
const CHROME = { userAgentData: { mobile: false, platform: 'Windows', brands: [{ brand: 'Google Chrome' }] } }; // the one kind of browser that is asked
async function use() {
  let speech;
  view = mount({ setup() { speech = useSpeechInput((words) => heard.push(words)); return () => null; } });
  await flushPromises();
  return speech;
}

describe('useSpeechInput', () => {
  beforeEach(() => { made = []; heard = []; answer = 'available'; vi.clearAllMocks(); vi.stubGlobal('navigator', CHROME); });
  afterEach(() => { view?.unmount(); vi.unstubAllGlobals(); });

  it('does nothing in a browser that cannot listen', async () => {
    const speech = await use();
    expect(speech.supported.value).toBe(false);
    speech.toggle();
    expect(speech.listening.value).toBe(false);
  });

  it.each(['SpeechRecognition', 'webkitSpeechRecognition'])('hands over only finished words, through %s', async (name) => {
    vi.stubGlobal(name, Recognition);
    const speech = await use();
    expect(speech.supported.value).toBe(true);
    expect(Recognition.available).toHaveBeenCalledWith({ langs: ['zh-TW'], processLocally: true });
    expect(made).toHaveLength(0); // nothing listens before the button is pressed
    speech.toggle();
    expect(speech.listening.value).toBe(true);
    expect(made[0]).toMatchObject({ lang: 'zh-TW', processLocally: true, continuous: true, interimResults: false });
    made[0].onresult(said(['下週三 '], ['  '], ['請', false]));
    expect(heard).toEqual(['下週三']);
    made[0].onresult({ ...said(['下週三'], ['請假']), resultIndex: 1 });
    expect(heard).toEqual(['下週三', '請假']);
  });

  it('is not offered, and downloads nothing, unless the browser confirms it can listen on this device', async () => {
    vi.stubGlobal('SpeechRecognition', Recognition);
    for (answer of ['downloadable', 'downloading', 'unavailable', undefined]) expect((await use()).supported.value).toBe(false);
    expect(Recognition.install).not.toHaveBeenCalled();
    Recognition.available.mockClear();
    vi.stubGlobal('navigator', { ...CHROME, webdriver: true }); // a test browser is not even asked: the headless one would crash
    expect((await use()).supported.value).toBe(false);
    expect(Recognition.available).not.toHaveBeenCalled();
    vi.unstubAllGlobals();
    const throughServer = class {};
    const cannotPromise = class { static available = async () => 'available'; }; // no processLocally to set
    const refuses = class { static available = async () => { throw new Error('no'); }; };
    refuses.prototype.processLocally = false;
    for (const other of [throughServer, cannotPromise, refuses]) {
      vi.stubGlobal('SpeechRecognition', other);
      const speech = await use();
      speech.toggle();
      expect([speech.supported.value, speech.listening.value]).toEqual([false, false]);
    }
  });

  it('still hears the last words after the second press', async () => {
    vi.stubGlobal('SpeechRecognition', Recognition);
    const speech = await use();
    speech.toggle();
    speech.toggle();
    expect(made[0].stop).toHaveBeenCalledTimes(1);
    expect(speech.listening.value).toBe(false);
    made[0].onresult(said(['請假']));
    expect(heard).toEqual(['請假']);
  });

  it('drops what comes after cancel, and an old end does not stop a new start', async () => {
    vi.stubGlobal('SpeechRecognition', Recognition);
    const speech = await use();
    speech.toggle();
    speech.cancel();
    expect(made[0].abort).toHaveBeenCalledTimes(1);
    speech.toggle();
    made[0].onresult(said(['請假']));
    made[0].onend();
    expect(heard).toEqual([]);
    expect(speech.listening.value).toBe(true);
  });

  it('is off again when the browser ends it, refuses it or cannot start', async () => {
    vi.stubGlobal('SpeechRecognition', Recognition);
    const speech = await use();
    for (const event of ['onend', 'onerror']) {
      speech.toggle();
      made.at(-1)[event]();
      expect(speech.listening.value).toBe(false);
    }
    vi.stubGlobal('SpeechRecognition', class extends Recognition { start = () => { throw new Error('busy'); }; });
    const broken = await use();
    broken.toggle();
    expect(broken.listening.value).toBe(false);
  });

  it('stops listening when the page is gone', async () => {
    vi.stubGlobal('SpeechRecognition', Recognition);
    (await use()).toggle();
    view.unmount();
    expect(made[0].abort).toHaveBeenCalledTimes(1);
  });
});
