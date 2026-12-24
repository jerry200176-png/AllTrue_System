import { describe, it, expect, vi, afterEach } from 'vitest'
import { mount, flushPromises } from '@vue/test-utils'
import { nextTick } from 'vue'
import { readFileSync } from 'node:fs'
import { resolve, dirname } from 'node:path'
import { fileURLToPath } from 'node:url'
import CourseManager from '../CourseManager.vue'

vi.mock('../CourseSessionCalendar.vue', () => ({
  default: {
    name: 'CourseSessionCalendar',
    template: '<div class="csc" data-testid="csc-mock" />',
    props: ['course', 'sessions', 'createEnabled'],
  },
}))

const __dirname = dirname(fileURLToPath(import.meta.url))
const pageSource = readFileSync(resolve(__dirname, '../../../pages/CourseManagement.vue'), 'utf8')

const baseCourse = () => ({
  id: 7,
  student_name: '陳湘甯',
  subject: '高中數學',
  teacher_name: '王老師',
  class_type: '一對一',
  status: 'active',
  payment_type: 'session',
  room_name: 'A',
})

it('shows separate invoice periods and never labels September paid by August', async () => {
  const wrapper = mountCm({
    isMonthlyMode: true,
    course: { ...baseCourse(), payment_type: 'monthly', monthly_payment: {
      contract_start: '2026-08-01', contract_end: '2026-09-30', review_required: false,
      periods: [
        { billing_period: '2026-08', payment_status: 'paid', period_start: '2026-08-01', period_end: '2026-08-31', outstanding_amount: 0 },
        { billing_period: '2026-09', payment_status: 'unpaid', period_start: '2026-09-01', period_end: '2026-09-30', outstanding_amount: 4000 },
      ],
    } },
  });
  expect(wrapper.get('[data-testid="monthly-payment-periods"]').text()).toContain('2026-09');
  expect(wrapper.get('[data-testid="monthly-payment-periods"]').text()).toContain('未繳');
  expect(wrapper.text()).toContain('2026-08-01');
  wrapper.unmount();
});

it('in-app #518: a real amount mismatch says what to do in one sentence and one button that opens the invoice', async () => {
  const mp = (flag) => ({ contract_start: '2026-08-01', contract_end: '2026-09-30', review_required: flag, periods: [
    { billing_period: '2026-09', payment_status: 'unpaid', period_start: '2026-09-01', period_end: '2026-09-30', outstanding_amount: 4000, amount_discrepancy: flag },
  ] });
  const wrapper = mountCm({ isMonthlyMode: true, course: { ...baseCourse(), payment_type: 'monthly', monthly_payment: mp(true) } });
  const box = wrapper.get('[data-testid="period-amount-mismatch"]');
  expect(box.text()).toContain('帳單金額和已上堂數算的不同，請到帳單更正。');
  expect(box.findAll('button')).toHaveLength(1);
  expect(wrapper.text()).not.toContain('需核對約定');
  await wrapper.get('[data-testid="period-fix-invoice"]').trigger('click');
  expect(wrapper.emitted('action').at(-1)[0]).toEqual({ name: 'invoice' });
  wrapper.unmount();
  const ok = mountCm({ isMonthlyMode: true, course: { ...baseCourse(), payment_type: 'monthly', monthly_payment: mp(false) } });
  expect(ok.find('[data-testid="period-amount-mismatch"]').exists()).toBe(false);
  ok.unmount();
});

function mountCm(extra = {}) {
  return mount(CourseManager, {
    props: {
      course: baseCourse(),
      tab: 'overview',
      studentName: '陳湘甯',
      subjectLabel: '高中數學',
      classTypeLabel: '一對一',
      statusLabel: '進行中',
      scheduleSummary: '週三 18:30',
      remainingLabel: '剩餘 5 / 12 堂',
      nextSessionLabel: '9/23',
      paymentLabel: '已繳',
      overviewNeeds: [],
      sessionUnits: [
        { id: 1, date: '2026-09-23', isProjected: false },
        { id: null, date: '2026-09-30', isProjected: true },
      ],
      cancelledUnits: [],
      pendingMakeups: [],
      calendarEnabled: true,
      createEnabled: true,
      canQuickAdd: true,
      isSessionMode: true,
      isMonthlyMode: false,
      isManualOccurrence: false,
      purchaseLabel: '續報 / 加購',
      paymentNoticeAvailable: true,
      canPackagePreview: true,
      formatSessionChipDate: (u) => String(u?.date || '').slice(0, 10),
      getSessionStateClass: () => '',
      getSessionStateLabel: () => '已建立',
      getSessionNumber: (_c, _d, id) => (id === 1 ? 8 : null),
      sessionRowKey: (u) => String(u?.id || u?.date || ''),
      isUserNote: () => false,
      formatMakeupDate: () => '',
      ...extra,
    },
    slots: {
      settings: `
        <div class="cef">settings</div>
        <button type="button">返回總覽</button>
        <button type="button">儲存課程設定</button>
        <button type="button">複製為雙師課程（原課程保留）</button>
      `,
    },
    attachTo: document.body,
  })
}

describe('#6189 course report entry', () => {
  it.each(['overview', 'sessions', 'settings', 'billing'])('keeps %s open and supplies the actual trigger', async (tab) => {
    const wrapper = mountCm({ canReport: true, tab })
    try {
      const button = wrapper.get('button[data-testid="course-manager-report"]')
      expect(button.text()).toBe('回報問題')
      expect(button.attributes('type')).toBe('button')
      await button.trigger('click')
      expect(wrapper.emitted('report')).toEqual([[button.element]])
      expect(wrapper.emitted('close')).toBeUndefined()
      expect(wrapper.emitted('action')).toBeUndefined()
    } finally { wrapper.unmount() }
  })

  it('offers no action without an available reporter', () => {
    const wrapper = mountCm()
    try { expect(wrapper.find('[data-testid="course-manager-report"]').exists()).toBe(false) }
    finally { wrapper.unmount() }
  })
})

describe('CourseManager cancelled-lesson restore', () => {
  afterEach(() => { document.body.innerHTML = '' })

  it('emits restore-cancelled only for units the page allows', async () => {
    const w = mountCm({
      tab: 'sessions', showCancelled: true,
      cancelledUnits: [{ id: 11, date: '2026-09-02', status: 'cancelled' }, { id: 12, date: '2026-09-09', status: 'rescheduled' }],
      canRestoreCancelled: (u) => u.status === 'cancelled',
    })
    await flushPromises()
    const btns = w.findAll('[data-testid="drawer-restore-cancelled"]')
    expect(btns).toHaveLength(1)
    await btns[0].trigger('click')
    expect(w.emitted('restore-cancelled')[0][0].id).toBe(11)
    w.unmount()
  })
})

describe('CourseManager polish', () => {
  afterEach(() => {
    document.body.innerHTML = ''
  })

  it('opens with four tabs and no Records tab', async () => {
    const w = mountCm()
    await flushPromises()
    expect(w.findAll('.cmw__tab').map((x) => x.text())).toEqual(['總覽', '堂次', '設定', '帳務'])
    expect(w.find('[data-testid="course-manager-tab-records"]').exists()).toBe(false)
    expect(w.find('[data-testid="course-manager-status"]').classes()).toContain('cmw__badge--ok')
    expect(w.text()).not.toContain('這門課')
    expect(w.find('.cmw__card--needs').exists()).toBe(false)
    w.unmount()
  })

  it('status badge tone reflects pause / closed', async () => {
    const paused = mountCm({ course: { ...baseCourse(), status: 'inactive' }, statusLabel: '暫停' })
    expect(paused.find('[data-testid="course-manager-status"]').classes()).toContain('cmw__badge--warn')
    paused.unmount()
    const closed = mountCm({ statusLabel: '已結案' })
    expect(closed.find('[data-testid="course-manager-status"]').classes()).toContain('cmw__badge--neutral')
    closed.unmount()
  })

  it('monthly courses expose a single schedule CTA', async () => {
    const w = mountCm({
      tab: 'sessions',
      isSessionMode: false,
      isMonthlyMode: true,
      canQuickAdd: false,
      payment_type: 'monthly',
    })
    const ctas = w.findAll('[data-testid="course-manager-schedule-cta"]')
    expect(ctas).toHaveLength(1)
    expect(ctas[0].text()).toBe('排課')
    expect(w.text()).not.toContain('排月結')
    expect(w.findAll('button').filter((b) => b.text() === '排課')).toHaveLength(1)
    await ctas[0].trigger('click')
    expect(w.emitted('action')?.at(-1)?.[0]).toEqual({ name: 'manual-session' })
    w.unmount()
  })

  it('暫停／結束課程 live only in the ⋯ menu and quick-add only in the sessions toolbar (#6126)', async () => {
    const overview = mountCm({ tab: 'overview' })
    expect(overview.findAll('button').filter((b) => /^(暫停|恢復|結束)課程/.test(b.text()))).toHaveLength(0)
    overview.unmount()
    const w = mountCm({ tab: 'sessions' })
    expect(w.findAll('button').filter((b) => /補課|補登/.test(b.text()))).toHaveLength(1)
    await w.find('[data-testid="course-manager-view-calendar"]').trigger('click')
    await nextTick()
    expect(w.findAll('button').filter((b) => /補課|補登/.test(b.text()))).toHaveLength(1)
    const settingsSlot = pageSource.slice(pageSource.indexOf('<template #settings>'), pageSource.indexOf('</template>', pageSource.indexOf('<template #settings>')) + 11)
    expect(settingsSlot).toContain('@click="leaveCourseManagerSettings"')
    expect(settingsSlot).toContain('返回總覽')
    expect(settingsSlot).toContain('{{ DUAL_TEACHER_COPY_DRAWER_LABEL }}')
    expect(settingsSlot).not.toContain('補課')
    expect(settingsSlot).not.toContain('>取消<')
    expect(pageSource).toContain("title: '放棄未儲存的變更？'")
    w.unmount()
  })

  it('billing has one 在這裡看帳務 action that opens in place (no 前往帳務中心 page jump)', async () => {
    const w = mountCm({ tab: 'billing' })
    expect(w.findAll('[data-testid="course-manager-tuition"]')).toHaveLength(0)
    expect(w.text()).not.toContain('前往帳務中心')
    const invoice = w.findAll('[data-testid="course-manager-invoice"]')
    expect(invoice).toHaveLength(1)
    expect(invoice[0].text()).toBe('在這裡看帳務')
    await invoice[0].trigger('click')
    expect(w.emitted('action').at(-1)).toEqual([{ name: 'invoice' }])
    expect(w.text()).toContain('產生繳費單')
    w.unmount()
  })

  it('routes the usage review action from billing to the lesson list', async () => {
    const w = mountCm({ tab: 'billing', course: { ...baseCourse(), usage_balance_status: 'review_required' } })
    const review = w.findAll('button').find((button) => button.text() === '查看上課紀錄')
    await review.trigger('click')
    expect(w.emitted('action').at(-1)).toEqual([{ name: 'review-usage-sessions' }])
    w.unmount()
  })

  it('sessions tab opens on the list (第N堂 + status), calendar is opt-in', async () => {
    const w = mountCm({ tab: 'sessions' })
    expect(w.find('[data-testid="course-manager-session-list"]').exists()).toBe(true)
    expect(w.find('.csc').exists()).toBe(false)
    w.unmount()
  })

  it('calendar/list switch shares the same session units', async () => {
    vi.useFakeTimers({ now: new Date('2026-09-23T10:00:00+08:00'), toFake: ['Date'] })
    const w = mountCm({ tab: 'sessions' })
    await w.find('[data-testid="course-manager-view-calendar"]').trigger('click')
    await nextTick()
    expect(w.find('.csc').exists()).toBe(true)
    await w.find('[data-testid="course-manager-view-list"]').trigger('click')
    await nextTick()
    expect(w.find('[data-testid="course-manager-session-list"]').exists()).toBe(true)
    expect(w.text()).toContain('2026-09-23')
    expect(w.text()).toContain('2026-09-30')
    expect(w.text()).toContain('預排')
    expect(w.html()).not.toMatch(/取消此堂|改老師|改時間|this and future|this-and-future/i)
    w.unmount()
    vi.useRealTimers()
  })

  it('lists a passed projected date as 未點名, by the Taipei day, and still opens it (#6582)', async () => {
    vi.useFakeTimers({ now: new Date('2026-09-23T17:00:00Z'), toFake: ['Date'] }) // 09-24 01:00 in Taipei
    try {
      const unit = (date) => ({ id: null, date, isProjected: true })
      const w = mountCm({ tab: 'sessions', sessionUnits: [unit('2026-09-23'), unit('2026-09-24')] })
      const rows = w.findAll('.cmw__session-row')
      expect(rows.map((r) => r.get('.cmw__session-state').text())).toEqual(['未點名', '預排'])
      await rows[0].trigger('click')
      expect(w.emitted('open-session')[0][0]).toMatchObject({ date: '2026-09-23' })
      w.unmount()
    } finally {
      vi.useRealTimers()
    }
  })

  it('keeps the director focused on the edit form while on the settings tab', async () => {
    const w = mountCm({ tab: 'settings', actionModel: { primary: { id: 'purchase', label: '續課' }, groups: [] } })
    expect(w.find('[data-testid="course-manager-primary"]').exists()).toBe(false)
    expect(w.find('[data-testid="course-manager-tab-overview"]').exists()).toBe(true)
    await w.setProps({ tab: 'overview' })
    expect(w.get('[data-testid="course-manager-primary"]').text()).toBe('續課')
    w.unmount()
  })

  it('settings host copy is truthful and danger zone is demoted', () => {
    expect(pageSource).toContain('data-testid="course-manager-danger"')
    expect(pageSource).toContain("title: '放棄未儲存的變更？'")
    expect(pageSource).not.toContain("courseManagerTab = 'overview'\">取消")
  })

  it('keeps course identity across tabs', async () => {
    const w = mountCm()
    await w.find('[data-testid="course-manager-tab-settings"]').trigger('click')
    expect(w.emitted('update:tab')?.at(-1)).toEqual(['settings'])
    await w.setProps({
      course: { ...baseCourse(), id: 99 },
      studentName: '乙生',
      subjectLabel: '英文',
      tab: 'overview',
    })
    await nextTick()
    expect(w.text()).toContain('乙生')
    expect(w.text()).not.toContain('陳湘甯')
    w.unmount()
  })
})

it('explains missing invoices, recorded cash, and boundary lessons before offering review', async () => {
  const w = mountCm({ tab: 'billing', course: { ...baseCourse(), monthly_payment: {
    review_required: true, review_reasons: ['month_double_counted'], contract_start: '2026-07-27', contract_end: '2026-09-10', registered_paid_amount: 7500,
    periods: [{ billing_period: '2026-09', source: 'unattributed', payment_status: 'unknown', outstanding_amount: null }],
    session_review: [{ calendar_month: '2026-09', completed_sessions: 4, estimated_charge: 6000, uncovered_sessions: 4, outside_contract_sessions: 2,
      sessions: [{ session_id: 1, date: '2026-09-16', rate: 1500, rate_unit: 'session', estimated_charge: 1500 }] }],
  } } });
  const review = w.get('[data-testid="monthly-payment-periods"]');
  expect(review.text()).toContain('系統登錄收款：NT$ 7,500');
  expect(review.text()).toContain('4 堂 · NT$ 6,000');
  expect(review.text()).toContain('4 堂沒有對應帳單服務期間');
  expect(review.text()).toContain('2 堂超出合約日期');
  expect(review.text()).toContain('尚無對應帳單');
  // in-app #510: no instruction block; only the real gap rows and the button remain
  expect(review.text()).not.toContain('怎麼處理');
  expect(w.find('[data-testid="monthly-review-fixes"]').exists()).toBe(false);
  expect(review.findAll('button').some(b => b.text() === '預覽分期更正')).toBe(false);
  await review.findAll('button').find(b => b.text() === '查看登錄帳單與收款').trigger('click');
  expect(w.emitted('action').at(-1)[0]).toEqual({ name: 'invoice' });
  await w.setProps({ tab: 'sessions' });
  expect(w.find('[data-testid="monthly-payment-periods"]').exists()).toBe(false);
  w.unmount();
});

it('hides the 上課日期核對 table when no month has a gap, and never prints 已有帳單服務期間 (in-app #510)', async () => {
  const w = mountCm({ tab: 'billing', course: { ...baseCourse(), monthly_payment: {
    review_required: true, review_reasons: [], contract_start: '2026-07-27', contract_end: '2026-09-10', registered_paid_amount: 7500,
    periods: [{ billing_period: '2026-09', source: 'invoice', payment_status: 'paid', outstanding_amount: 0 }],
    session_review: [{ calendar_month: '2026-09', completed_sessions: 4, estimated_charge: 6000, uncovered_sessions: 0, outside_contract_sessions: 0, sessions: [] }],
  } } });
  const review = w.get('[data-testid="monthly-payment-periods"]');
  expect(review.find('table[aria-label="依上課日期核對費用"]').exists()).toBe(false);
  expect(review.text()).not.toContain('已有帳單服務期間');
  expect(review.text()).not.toContain('怎麼處理');
  expect(review.findAll('button').some(b => b.text() === '查看登錄帳單與收款')).toBe(true);
  w.unmount();
});

describe('CourseManager header actions + lesson moves (C-PR3)', () => {
  afterEach(() => { document.body.innerHTML = '' })
  const model = {
    primary: { id: 'purchase', label: '續報加購' },
    groups: [
      { id: 'move', label: '調動', items: [{ id: 'reschedule', label: '調課' }, { id: 'substitute', label: '代課' }, { id: 'transfer', label: '轉課' }] },
      { id: 'danger', label: '', items: [{ id: 'delete', label: '刪除課程', danger: true }] },
    ],
  }

  it('header has the primary + ⋯; 調課／代課／轉課 are 2 clicks and emit the action name', async () => {
    const w = mountCm({ actionModel: model })
    await w.get('[data-testid="course-manager-primary"]').trigger('click')
    expect(w.emitted('action')[0]).toEqual([{ name: 'purchase' }])
    for (const [action, n] of [['reschedule', 1], ['substitute', 2], ['transfer', 3]]) {
      await w.get('.am__trigger').trigger('click') // click 1
      await flushPromises()
      document.body.querySelector(`[data-action="${action}"]`).click() // click 2
      await flushPromises()
      expect(w.emitted('action')[n]).toEqual([{ name: action }])
    }
    w.unmount()
  })

  it('no primary button when the model has none (already managing); no ⋯ without a model', () => {
    const w = mountCm({ actionModel: { primary: null, groups: model.groups } })
    expect(w.find('[data-testid="course-manager-primary"]').exists()).toBe(false)
    expect(w.find('.am__trigger').exists()).toBe(true)
    expect(mountCm().find('.am__trigger').exists()).toBe(false)
    w.unmount()
  })

  it('upcoming lessons get 1-click 調課／代課 that name the date; others do not', async () => {
    const w = mountCm({ tab: 'sessions', canMoveLesson: (u) => u.id === 1 })
    const unit = w.findAll('.cmw__session-item')
    expect(unit).toHaveLength(2)
    expect(unit[1].find('[data-testid="lesson-reschedule"]').exists()).toBe(false)
    const btn = unit[0].get('[data-testid="lesson-reschedule"]')
    expect(btn.attributes('aria-label')).toBe('調課 2026-09-23')
    await btn.trigger('click')
    await unit[0].get('[data-testid="lesson-substitute"]').trigger('click')
    expect(w.emitted('move-lesson').map(([e]) => [e.mode, e.unit.id])).toEqual([['reschedule', 1], ['substitute', 1]])
    expect(w.emitted('open-session')).toBeUndefined()
    w.unmount()
  })
})

describe('CourseManager drawer a11y (C-PR4)', () => {
  afterEach(() => { document.body.innerHTML = '' })

  it('is labelled by its title, focuses the title on open and returns focus to the opener on close', async () => {
    const opener = document.createElement('button')
    document.body.appendChild(opener)
    opener.focus()
    const w = mountCm()
    await flushPromises()
    expect(w.get('[role="dialog"]').attributes('aria-labelledby')).toBe('cm-title')
    expect(document.activeElement).toBe(w.get('#cm-title').element)
    w.unmount()
    expect(document.activeElement).toBe(opener)
  })

  // #4178: closing under 「進行中」 removes the course row, and with it the 管理課程 button that opened the drawer.
  it('hands focus to focusFallback when the opener left the page, and not when focus went back to it', async () => {
    const opener = document.createElement('button')
    document.body.appendChild(opener)
    opener.focus()
    const focusFallback = vi.fn()
    const w = mountCm({ focusFallback })
    await flushPromises()
    opener.remove()
    w.unmount()
    await nextTick()
    expect(focusFallback).toHaveBeenCalledTimes(1)
    expect(focusFallback.mock.calls[0][0]).toMatchObject({ id: 7 })

    const kept = document.createElement('button')
    document.body.appendChild(kept)
    kept.focus()
    const again = vi.fn()
    const w2 = mountCm({ focusFallback: again })
    await flushPromises()
    w2.unmount()
    await nextTick()
    expect(document.activeElement).toBe(kept)
    expect(again).not.toHaveBeenCalled()
  })

  it('the page falls back to the student group toggle, else the course list card', () => {
    expect(pageSource).toContain(':focus-fallback="focusCourseListAfterDrawerClose"')
    expect(pageSource).toMatch(/function focusCourseListAfterDrawerClose\(course\) \{[\s\S]{0,300}studentGroupToggleId\(`sid:\$\{sid\}`\)[\s\S]{0,120}\(toggle \|\| courseTableCard\.value\)\?\.focus\(\)/)
    expect(pageSource).toContain('<div ref="courseTableCard" class="table-card course-list-surface" data-guide="course-mgmt-table" tabindex="-1">')
  })

  it('traps Tab inside the drawer (wraps last → first, first → last on Shift+Tab)', async () => {
    const w = mountCm()
    await flushPromises()
    const focusable = [...w.get('.cmw__panel').element.querySelectorAll('a[href],button:not([disabled]),input:not([disabled]),select:not([disabled]),textarea:not([disabled]),[tabindex]:not([tabindex="-1"])')]
    focusable.at(-1).focus()
    const ev = new KeyboardEvent('keydown', { key: 'Tab', bubbles: true, cancelable: true })
    focusable.at(-1).dispatchEvent(ev)
    expect(ev.defaultPrevented).toBe(true)
    expect(document.activeElement).toBe(focusable[0])
    const back = new KeyboardEvent('keydown', { key: 'Tab', shiftKey: true, bubbles: true, cancelable: true })
    focusable[0].dispatchEvent(back)
    expect(document.activeElement).toBe(focusable.at(-1))
    w.unmount()
  })

  it('tabs use roving tabindex and ←/→/Home/End', async () => {
    const w = mountCm({ tab: 'sessions' })
    await flushPromises()
    const tabs = w.findAll('[role="tab"]')
    expect(tabs.map((t) => t.attributes('tabindex'))).toEqual(['-1', '0', '-1', '-1'])
    await tabs[1].trigger('keydown', { key: 'ArrowRight' })
    await tabs[1].trigger('keydown', { key: 'ArrowLeft' })
    await tabs[1].trigger('keydown', { key: 'Home' })
    await tabs[1].trigger('keydown', { key: 'End' })
    await tabs[1].trigger('keydown', { key: 'x' })
    expect(w.emitted('update:tab').map(([t]) => t)).toEqual(['settings', 'overview', 'overview', 'billing'])
    w.unmount()
  })
})


// in-app #486: the POP-only 預覽分期更正 form is offered to super admins only.
it('hides the headquarters-only correction preview from directors', async () => {
  const course = { ...baseCourse(), payment_type: 'monthly', ScheduleMode: 'date', monthly_payment: { review_required: false, periods: [] } };
  const director = mountCm({ tab: 'billing', course, isMonthlyMode: true });
  expect(director.findAll('button').some(b => b.text() === '預覽分期更正')).toBe(false);
  const admin = mountCm({ tab: 'billing', course, isMonthlyMode: true, canPreviewCorrection: true });
  expect(admin.findAll('button').some(b => b.text() === '預覽分期更正')).toBe(true);
});
