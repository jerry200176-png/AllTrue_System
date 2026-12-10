import { afterEach, describe, expect, it, vi } from 'vitest';
import { DOMWrapper, flushPromises, mount } from '@vue/test-utils';
import ToastStack from '../app-overlay/ToastStack.vue';
import { useToast } from '../../composables/useToast';

const toast = useToast();
const body = new DOMWrapper(document.body);
const notices = () => body.findAll('[data-slot="app-toast"]');
let wrapper;

afterEach(() => {
  for (const item of [...toast.toasts]) toast.dismiss(item.id);
  wrapper?.unmount();
  document.body.innerHTML = '';
  vi.useRealTimers();
});

describe('shared operation notifications', () => {
  it('closes only the chosen message or action and preserves other notices', async () => {
    wrapper = mount(ToastStack, { attachTo: document.body });
    const onClick = vi.fn();
    toast.info('目前查看乙分校', { title: '切換分校', duration: 0 });
    toast.success('已確認入帳', { action: { label: '看收據', onClick }, duration: 0 });
    await flushPromises();
    expect(notices()).toHaveLength(2);

    await notices()[0].get('button[aria-label="關閉通知"]').trigger('click');
    await flushPromises();
    expect(notices()).toHaveLength(1);
    expect(notices()[0].text()).toContain('已確認入帳');

    await notices()[0].findAll('button').find(button => button.text() === '看收據').trigger('click');
    await flushPromises();
    expect(onClick).toHaveBeenCalledOnce();
    expect(notices()).toHaveLength(0);
  });

  it('keeps the undo action disabled while it is running and closes it on completion', async () => {
    wrapper = mount(ToastStack, { attachTo: document.body });
    const pending = Promise.withResolvers();
    const onUndo = vi.fn(() => pending.promise);
    toast.undo({ title: '已更新設定', onUndo, duration: 0 });
    await flushPromises();
    const undo = notices()[0].findAll('button').find(button => button.text() === '復原');
    await undo.trigger('click');
    expect(undo.text()).toBe('處理中…');
    expect(undo.element.disabled).toBe(true);
    await undo.trigger('click');
    expect(onUndo).toHaveBeenCalledOnce();
    pending.resolve();
    await flushPromises();
    expect(notices()).toHaveLength(0);
  });

  it('expires a timed store message while leaving a persistent one visible', async () => {
    wrapper = mount(ToastStack, { attachTo: document.body });
    vi.useFakeTimers();
    toast.error('持續顯示', { duration: 0 });
    toast.info('到期隱藏', { duration: 200 });
    await vi.advanceTimersByTimeAsync(0);
    expect(notices()).toHaveLength(2);
    await vi.advanceTimersByTimeAsync(200);
    expect(notices()).toHaveLength(1);
    expect(notices()[0].text()).toContain('持續顯示');
  });
});
