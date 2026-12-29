import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { DOMWrapper, flushPromises, mount } from '@vue/test-utils';
import TeachersList from '../../pages/TeachersList.vue';

vi.mock('../../supabase', () => ({ supabase: { auth: {
  getSession: async () => ({ data: { session: { access_token: 'local-test' } } }),
} } }));

const response = (body, status = 200) => ({ ok: status === 200, status, json: async () => body });
const button = (root, label) => root.findAll('button').find((b) => b.text() === label);
const dialog = () => new DOMWrapper(document.querySelector('.teacher-editor'));

describe('teacher cards by campus (#6830)', () => {
  let wrapper, writes, owner, recipient, reply;
  beforeEach(async () => {
    writes = [];
    owner = { id: 51, username: '舊老師', account: 'former', status: 'suspended', branch_id: 1,
      branch_ids: [1, 2], rfid: 'SECOND', rfid_by_branch: { 2: 'SECOND' } };
    recipient = { id: 52, username: '新老師', account: 'next', status: 'active', branch_id: 2,
      branch_ids: [2], rfid: '', rfid_by_branch: {} };
    vi.stubGlobal('fetch', vi.fn(async (url, opts = {}) => {
      if (opts.method === 'PUT') {
        writes.push([String(url).split('/').pop(), JSON.parse(opts.body)]);
        if (reply instanceof Error) throw reply;
        return reply;
      }
      if (String(url).includes('/teachers?')) return response({ data: [owner, recipient] });
      if (String(url).includes('/branches')) return response([{ id: 1, name: '甲校' }, { id: 2, name: '乙校' }]);
      if (String(url).includes('/temp-rfid?campus_id=2')) return response({ data: { rfid: 'SECOND' } });
      return response({ data: [] });
    }));
    wrapper = mount(TeachersList, { props: { branchId: 2 }, attachTo: document.body });
    await flushPromises();
  });
  afterEach(() => {
    wrapper.unmount();
    vi.unstubAllGlobals();
  });
  const card = () => wrapper.get('.teacher-profile-card');
  async function open(label) {
    const action = button(card(), label);
    expect(action, label).toBeDefined();
    await action.trigger('click');
    await flushPromises();
  }
  async function submit() {
    await dialog().get('form').trigger('submit');
    await flushPromises();
  }

  it('does not copy a secondary campus card into an empty main campus on edit', async () => {
    await wrapper.get('[data-teacher-status="suspended"]').trigger('click');
    await open('編輯');
    expect(dialog().findAll('.rfid-bind-row input').map((el) => el.element.value)).toEqual(['', 'SECOND']);
    expect(writes).toEqual([]);
  });

  it('only releases the chosen card after save, then requires a separate scan and save to reissue', async () => {
    await wrapper.get('[data-teacher-status="suspended"]').trigger('click');
    await open('退卡');
    expect(dialog().find('#teacher-editor-account').exists()).toBe(false);
    expect(dialog().findAll('.rfid-bind-row')).toHaveLength(1);
    expect(button(dialog(), '讀取暫存')).toBeUndefined();
    await button(dialog(), '解除綁定').trigger('click');
    await button(dialog(), '取消').trigger('click');
    await flushPromises();
    expect(writes).toEqual([]);
    await open('退卡');
    await button(dialog(), '解除綁定').trigger('click');
    expect(writes).toEqual([]);
    reply = response({ id: 51, rfid_by_branch: [] });
    await submit();
    expect(writes).toEqual([['51', { rfid_by_branch: { 2: '' } }]]);
    await wrapper.get('[data-teacher-status="active"]').trigger('click');
    await open('綁定');
    await button(dialog(), '讀取暫存').trigger('click');
    await flushPromises();
    expect(writes).toHaveLength(1);
    reply = response({ id: 52, rfid_by_branch: { 2: 'SECOND' } });
    await submit();
    expect(writes[1]).toEqual(['52', { rfid_by_branch: { 2: 'SECOND' } }]);
  });

  it('leaves a conflicting binding in place, with a route to the original teacher and no retry', async () => {
    await open('綁定');
    await button(dialog(), '讀取暫存').trigger('click');
    await flushPromises();
    reply = response({ message: 'RFID「SECOND」在乙校已被其他老師使用' }, 422);
    await submit();
    expect(dialog().text()).toMatch(/停用.*退卡/);
    expect(dialog().text()).not.toContain('SECOND');
    expect(writes).toEqual([['52', { rfid_by_branch: { 2: 'SECOND' } }]]);
  });

  it('does not assume an ignored or unconfirmed release succeeded', async () => {
    await wrapper.get('[data-teacher-status="suspended"]').trigger('click');
    await open('退卡');
    await button(dialog(), '解除綁定').trigger('click');
    reply = response({ id: 51, rfid_by_branch: { 2: 'SECOND' } });
    await submit();
    expect(dialog().text()).toContain('先不要配發');
    expect(writes).toEqual([['51', { rfid_by_branch: { 2: '' } }]]);
  });

  it('asks for verification when the card save response is lost and never retries automatically', async () => {
    await wrapper.get('[data-teacher-status="suspended"]').trigger('click');
    await open('退卡');
    await button(dialog(), '解除綁定').trigger('click');
    reply = new TypeError('Failed to fetch');
    await submit();
    expect(dialog().text()).toContain('請重新整理後核對，先不要配發');
    expect(dialog().text()).not.toContain('Failed to fetch');
    expect(writes).toEqual([['51', { rfid_by_branch: { 2: '' } }]]);
  });

  it('drops a pending card change on a campus switch without saving', async () => {
    await wrapper.get('[data-teacher-status="suspended"]').trigger('click');
    await open('退卡');
    await button(dialog(), '解除綁定').trigger('click');
    await wrapper.setProps({ branchId: 1 });
    await flushPromises();
    expect(document.querySelector('.teacher-editor')).toBeNull();
    expect(writes).toEqual([]);
  });

  it('does not offer a card read on the teacher creation form, which stores no card', async () => {
    await wrapper.get('#teacher-create-action').trigger('click');
    await flushPromises();
    expect(dialog().find('.rfid-bind-row').exists()).toBe(false);
    expect(dialog().text()).toContain('綁定');
    expect(writes).toEqual([]);
  });
});
