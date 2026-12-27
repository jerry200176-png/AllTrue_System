import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { mount } from '@vue/test-utils';
import { useSpeechInput } from '../useSpeechInput.js';

let made;
let heard;
let view;
class Recognition {
  constructor() { made.push(this); }
  start = vi.fn();
  stop = vi.fn();
  abort = vi.fn();
}
const said = (...pieces) => ({ resultIndex: 0, results: pieces.map(([transcript, isFinal = true]) => Object.assign([{ transcript }], { isFinal })) });
function use() {
  let speech;
  view = mount({ setup() { speech = useSpeechInput((words) => heard.push(words)); return () => null; } });
  return speech;
}

describe('useSpeechInput', () => {
  beforeEach(() => { made = []; heard = []; });
  afterEach(() => { view?.unmount(); vi.unstubAllGlobals(); });

  it('does nothing in a browser that cannot listen', () => {
    const speech = use();
    expect(speech.supported).toBe(false);
    speech.toggle();
    expect(speech.listening.value).toBe(false);
  });

  it.each(['SpeechRecognition', 'webkitSpeechRecognition'])('hands over only finished words, through %s', (name) => {
    vi.stubGlobal(name, Recognition);
    const speech = use();
    expect(speech.supported).toBe(true);
    expect(made).toHaveLength(0); // nothing listens before the button is pressed
    speech.toggle();
    expect(speech.listening.value).toBe(true);
    expect(made[0]).toMatchObject({ lang: 'zh-TW', continuous: true, interimResults: false });
    made[0].onresult(said(['下週三 '], ['  '], ['請', false]));
    expect(heard).toEqual(['下週三']);
    made[0].onresult({ ...said(['下週三'], ['請假']), resultIndex: 1 });
    expect(heard).toEqual(['下週三', '請假']);
  });

  it('still hears the last words after the second press', () => {
    vi.stubGlobal('SpeechRecognition', Recognition);
    const speech = use();
    speech.toggle();
    speech.toggle();
    expect(made[0].stop).toHaveBeenCalledTimes(1);
    expect(speech.listening.value).toBe(false);
    made[0].onresult(said(['請假']));
    expect(heard).toEqual(['請假']);
  });

  it('drops what comes after cancel, and an old end does not stop a new start', () => {
    vi.stubGlobal('SpeechRecognition', Recognition);
    const speech = use();
    speech.toggle();
    speech.cancel();
    expect(made[0].abort).toHaveBeenCalledTimes(1);
    speech.toggle();
    made[0].onresult(said(['請假']));
    made[0].onend();
    expect(heard).toEqual([]);
    expect(speech.listening.value).toBe(true);
  });

  it('is off again when the browser ends it, refuses it or cannot start', () => {
    vi.stubGlobal('SpeechRecognition', Recognition);
    const speech = use();
    for (const event of ['onend', 'onerror']) {
      speech.toggle();
      made.at(-1)[event]();
      expect(speech.listening.value).toBe(false);
    }
    vi.stubGlobal('SpeechRecognition', class extends Recognition { start = () => { throw new Error('busy'); }; });
    const broken = use();
    broken.toggle();
    expect(broken.listening.value).toBe(false);
  });

  it('stops listening when the page is gone', () => {
    vi.stubGlobal('SpeechRecognition', Recognition);
    use().toggle();
    view.unmount();
    expect(made[0].abort).toHaveBeenCalledTimes(1);
  });
});
