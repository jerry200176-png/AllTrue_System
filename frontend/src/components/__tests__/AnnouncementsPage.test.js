import { afterEach, describe, expect, it, vi } from 'vitest';
import { flushPromises, mount } from '@vue/test-utils';
import AnnouncementsPage from '../../pages/AnnouncementsPage.vue';
import { announcementPayload, validateAnnouncement } from '../../lib/announcementsApi';
import { branches } from '../../lib/useBranches';

const json = (body, status = 200) => Promise.resolve({ ok: status < 400, status, json: () => Promise.resolve(body) });

afterEach(() => vi.unstubAllGlobals());

describe('announcement form rules', () => {
  it('asks for a title, content and (for a director) a campus, in plain words', () => {
    expect(validateAnnouncement({ title: ' ', content: '', campusId: '' })).toEqual({
      title: '請填標題。', content: '請填內容。', campusId: '請選擇分校。',
    });
    expect(validateAnnouncement({ title: 'a', content: 'b', campusId: '' }, { canAllCampuses: true })).toEqual({});
    expect(validateAnnouncement({ title: 'a'.repeat(101), content: 'b'.repeat(2001), campusId: '1' })).toEqual({
      title: '標題最多 100 字。', content: '內容最多 2000 字。',
    });
  });

  it('builds the payload the API expects', () => {
    expect(announcementPayload({ title: ' 停課 ', content: ' 週六 ', campusId: '3', studentId: 9 }))
      .toEqual({ title: '停課', content: '週六', campus_id: 3, student_id: 9 });
    expect(announcementPayload({ title: 'a', content: 'b', campusId: '', studentId: '' }))
      .toEqual({ title: 'a', content: 'b', campus_id: null, student_id: null });
  });
});

describe('AnnouncementsPage', () => {
  it('does not post an invalid form, and posts the payload once it is valid', async () => {
    branches.value = [{ id: 3, name: '板橋' }];
    const calls = [];
    vi.stubGlobal('fetch', vi.fn((url, opts = {}) => {
      calls.push({ url, method: opts.method || 'GET', body: opts.body });
      return json(opts.method === 'POST' ? { data: { id: 1 } } : { data: [] }, opts.method === 'POST' ? 201 : 200);
    }));
    const w = mount(AnnouncementsPage, { props: { userRole: 'director' }, attachTo: document.body });
    await flushPromises();
    expect(w.find('[data-testid="announcement-empty"]').exists()).toBe(true);

    await w.find('[data-testid="announcement-new"]').trigger('click');
    await w.find('form').trigger('submit');
    expect(calls.filter((c) => c.method === 'POST')).toHaveLength(0);
    expect(w.text()).toContain('請填標題。');

    await w.find('#ann-title').setValue('停課通知');
    await w.find('#ann-content').setValue('週六停課');
    await w.find('form').trigger('submit');
    await flushPromises();
    const post = calls.find((c) => c.method === 'POST');
    expect(post.url).toBe('/api/v1/announcements');
    expect(JSON.parse(post.body)).toEqual({ title: '停課通知', content: '週六停課', campus_id: 3, student_id: null });
    w.unmount();
  });

  it('focuses the edited title and returns to the same announcement on cancel', async () => {
    const data = [{ id: 9, title: '測試公告', content: '週六上課', campus_id: 3, is_active: true }];
    const fetchMock = vi.fn(() => json({ data }));
    vi.stubGlobal('fetch', fetchMock);
    const w = mount(AnnouncementsPage, { attachTo: document.body });
    await flushPromises();

    const edit = w.get('[data-testid="announcement-row"] button');
    await edit.trigger('click');
    await flushPromises();
    expect(document.activeElement).toBe(w.get('#ann-title').element);
    expect(w.get('#ann-title').element.value).toBe('測試公告');
    await w.get('[data-testid="announcement-form"] button[type="button"]').trigger('click');
    await flushPromises();
    expect(document.activeElement).toBe(edit.element);
    expect(fetchMock.mock.calls.map(([, options]) => options.method)).toEqual(['GET']);
    w.unmount();
  });

  it('keeps the announcement visible and allows a retry when deactivation fails', async () => {
    const data = [{ id: 9, title: '測試公告', content: '週六上課', campus_id: 3, is_active: true }];
    let attempts = 0;
    vi.stubGlobal('fetch', vi.fn((url, options) => {
      if (options.method !== 'POST') return json({ data });
      expect(url).toBe('/api/v1/announcements/9/deactivate');
      if (++attempts === 1) return json({ message: '目前無法停用' }, 503);
      data[0].is_active = false;
      return json({ data: data[0] });
    }));
    const w = mount(AnnouncementsPage, { attachTo: document.body });
    await flushPromises();

    const row = w.get('[data-testid="announcement-row"]');
    const deactivate = () => row.findAll('button').find((button) => button.text() === '停用');
    await deactivate().trigger('click');
    await flushPromises();
    expect(row.get('[role="alert"]').text()).toBe('目前無法停用');
    expect(deactivate().attributes('disabled')).toBeUndefined();

    await deactivate().trigger('click');
    await flushPromises();
    expect(row.get('button').text()).toBe('重新啟用');
    expect(row.find('[role="alert"]').exists()).toBe(false);
    expect(attempts).toBe(2);
    w.unmount();
  });

  it('keeps both new statuses when two announcements refresh at the same time', async () => {
    const data = [1, 2].map((id) => ({
      id, title: `測試公告 ${id}`, content: '週六上課', campus_id: 3, is_active: true,
    }));
    const releaseReads = [];
    const writes = [];
    vi.stubGlobal('fetch', vi.fn((url, options) => {
      if (options.method === 'POST') {
        writes.push(url);
        const row = data[url.includes('/1/') ? 0 : 1];
        row.is_active = false;
        return json({ data: { ...row } });
      }
      const response = json({ data: data.map((row) => ({ ...row })) });
      if (writes.length === 0) return response;
      return new Promise((resolve) => { releaseReads.push(() => resolve(response)); });
    }));
    const w = mount(AnnouncementsPage, { attachTo: document.body });
    await flushPromises();
    const rowButtons = (index) => w.findAll('[data-testid="announcement-row"]')[index].findAll('button');

    await rowButtons(0).find((button) => button.text() === '停用').trigger('click');
    await flushPromises();
    await rowButtons(1).find((button) => button.text() === '停用').trigger('click');
    await flushPromises();
    releaseReads[0]();
    await flushPromises();
    expect(rowButtons(0).map((button) => button.text())).toEqual(['重新啟用']);
    expect(rowButtons(1).map((button) => button.text())).toEqual(['重新啟用']);

    releaseReads[1]();
    await flushPromises();
    for (const index of [0, 1]) {
      expect(rowButtons(index).map((button) => button.text())).toEqual(['重新啟用']);
      expect(rowButtons(index)[0].attributes('disabled')).toBeUndefined();
    }
    expect(writes).toEqual(['/api/v1/announcements/1/deactivate', '/api/v1/announcements/2/deactivate']);
    w.unmount();
  });

  it('searches with the character just typed, not the one before', async () => {
    branches.value = [{ id: 3, name: '板橋' }];
    const urls = [];
    vi.stubGlobal('fetch', vi.fn((url) => { urls.push(url); return json({ data: [] }); }));
    const w = mount(AnnouncementsPage, { props: { userRole: 'director' }, attachTo: document.body });
    await flushPromises();
    await w.find('[data-testid="announcement-new"]').trigger('click');
    await w.find('#ann-student').setValue('王');
    await flushPromises();
    expect(urls.some((u) => u.includes('/announcements/students?q=' + encodeURIComponent('王')))).toBe(true);
    w.unmount();
  });

  it('drops a student search still in flight when the campus changes', async () => {
    branches.value = [{ id: 3, name: '板橋' }, { id: 4, name: '新店' }];
    let release;
    vi.stubGlobal('fetch', vi.fn((url) => {
      if (String(url).includes('/announcements/students')) {
        return new Promise((resolve) => { release = () => resolve({ ok: true, status: 200, json: () => Promise.resolve({ data: [{ id: 9, name: '王小明', campus_id: 3 }] }) }); });
      }
      return json({ data: [] });
    }));
    const w = mount(AnnouncementsPage, { props: { userRole: 'director' }, attachTo: document.body });
    await flushPromises();
    await w.find('[data-testid="announcement-new"]').trigger('click');
    await w.find('#ann-student').setValue('王');
    await w.find('#ann-campus').setValue('4');
    release();
    await flushPromises();
    expect(w.text()).not.toContain('王小明');
    w.unmount();
  });
});
