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
