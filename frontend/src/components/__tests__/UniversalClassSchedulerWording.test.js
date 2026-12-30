// ABOUTME: Locks the director-facing wording of the create-course form (#6884 §8.3 O1–O5).
// ABOUTME: Mounts the real form and reads the two page entries so stale developer terms cannot return.
import { readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import { flushPromises, mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';

vi.mock('../../lib/subjectsApi', () => ({
  fetchSubjectOptions: vi.fn(async () => []),
}));
vi.mock('../../lib/universalSchedulerApi', () => ({
  createUniversalClassSchedule: vi.fn(async () => ({})),
}));
vi.mock('../../lib/coursePackagesApi', () => ({
  createMultiSubjectPackage: vi.fn(async () => ({})),
}));

import UniversalClassScheduler from '../UniversalClassScheduler.vue';

const read = (relative) => readFileSync(fileURLToPath(new URL(relative, import.meta.url)), 'utf8');

async function mountScheduler(props = {}) {
  const wrapper = mount(UniversalClassScheduler, {
    props: {
      branchId: 1,
      students: [{ id: 1, name: '測試學生' }],
      teachers: [{ id: 2, name: '測試老師', branch_ids: [1] }],
      rooms: [],
      ...props,
    },
    attachTo: document.body,
  });
  await flushPromises();
  return wrapper;
}

describe('新增課程表單用語（#6884 §8.3）', () => {
  it('O1：一般課程的第一張卡片不再有「欄位設定」標題，欄位照舊', async () => {
    const wrapper = await mountScheduler();

    expect(wrapper.text()).not.toContain('欄位設定');
    const labels = wrapper.findAll('.scheduler-grid .form-group > label').map((l) => l.text());
    expect(labels).toEqual(expect.arrayContaining(['學生 *', '老師 *', '科目 *', '上課類型 *', '單堂費用 *', '繳費方式 *', '購買總堂數 *', '開課日 *']));

    wrapper.unmount();
  });

  it('O2：共用方案月結的結算日說明是白話，沒有英文開發用語', async () => {
    const wrapper = await mountScheduler({ allowPackageMode: true });
    wrapper.vm.packageMode = true;
    wrapper.vm.pkgForm.payment_type = 'monthly';
    wrapper.vm.pkgForm.settlement_day = 30;
    await flushPromises();

    expect(wrapper.text()).toContain('遇到沒有這一天的月份（例如 2 月），改用當月最後一天。');
    expect(wrapper.text()).not.toMatch(/fallback/i);

    wrapper.unmount();
  });

  it('O4：沒有另外給標題與送出鈕文字時，顯示「新增課程」「建立課程」', async () => {
    const wrapper = await mountScheduler();

    expect(wrapper.find('h3').text()).toBe('新增課程');
    const submit = wrapper.findAll('.modal-actions button').at(-1);
    expect(submit.text()).toBe('建立課程');
    expect(wrapper.text()).not.toContain('通用排課');
    expect(wrapper.text()).not.toContain('儲存排課');

    wrapper.unmount();
  });

  it('O3：學生管理與課程查找兩個入口的送出鈕都叫「建立課程」，和行事曆入口一致', () => {
    for (const page of ['../../pages/StudentsList.vue', '../../pages/CourseManagement.vue', '../../pages/SmartCalendar.vue']) {
      const source = read(page);
      const tag = source.slice(source.indexOf('<UniversalClassScheduler'));
      const usage = tag.slice(0, tag.indexOf('/>'));
      expect(usage, page).not.toContain('寫入堂次');
      expect(usage, page).toMatch(/submit-label="建立課程"/);
    }
  });

  it('O5：共用方案開關的註解說的是現況（由入口決定），不再說它是預設隱藏的舊功能', () => {
    const source = read('../UniversalClassScheduler.vue');
    const line = source.split('\n').findIndex((l) => l.includes('allowPackageMode: {'));
    const comment = source.split('\n')[line - 1];

    expect(comment).not.toMatch(/legacy/i);
    expect(comment).toContain('StudentsList');
    expect(comment).toContain('CourseManagement');
  });
});
