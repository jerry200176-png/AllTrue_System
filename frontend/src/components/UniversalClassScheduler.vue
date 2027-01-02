<template>
  <div class="modal-overlay">
    <div class="modal universal-scheduler-modal">
      <header v-if="!reviewResult" class="scheduler-header">
        <h3>{{ title }}</h3>
        <div v-if="allowPackageMode" class="usw-mode" role="group" aria-label="課程類型">
          <button type="button" :class="{ active: !packageMode }" :aria-pressed="!packageMode" :disabled="submitting" @click="packageMode = false">一般課程</button>
          <button type="button" :class="{ active: packageMode }" :aria-pressed="packageMode" :disabled="submitting" @click="packageMode = true">多科共用方案</button>
        </div>
        <p v-if="packageMode" class="scheduler-subtitle">多個科目共用同一份堂數，每上一堂扣 1 堂。</p>
      </header>

      <RecentHeldLessonReview
        v-if="canReviewHeld && mode === 'create'"
        ref="heldReview"
        :query="recentQuery"
        :subjects="subjectOptions"
        :reviewing="!!reviewResult"
        @done="finishReview"
        @dismiss="$emit('cancel')"
      />
      <template v-if="!reviewResult">
      <div v-if="packageMode" class="scheduler-layout package-layout">
        <section class="panel-stack">
          <article class="scheduler-card">
            <h4>方案基本資料</h4>
            <div class="pkg-billing-switch" role="tablist" aria-label="計費方式">
              <button
                type="button"
                role="tab"
                :aria-selected="pkgForm.payment_type === 'session'"
                :class="['pkg-billing-option', { active: pkgForm.payment_type === 'session' }]"
                @click="setPkgPaymentType('session', $event.currentTarget)"
              >
                <span class="pkg-billing-title">堂數制</span>
                <span class="pkg-billing-tag badge-gray">一次購入 N 堂共用池</span>
              </button>
              <button
                type="button"
                role="tab"
                :aria-selected="pkgForm.payment_type === 'monthly'"
                :class="['pkg-billing-option', { active: pkgForm.payment_type === 'monthly' }]"
                @click="setPkgPaymentType('monthly', $event.currentTarget)"
              >
                <span class="pkg-billing-title">月結制</span>
                <span class="pkg-billing-tag badge-blue">按實際出席堂數計費</span>
              </button>
            </div>
            <div class="scheduler-grid">
              <div class="form-group" :class="{ 'field-has-error': missingRequired.includes('學生') }">
                <label>學生 *</label>
                <SearchableSelect
                  v-model="pkgForm.student_id"
                  :options="studentOptions"
                  placeholder="輸入學生姓名搜尋..."
                />
              </div>
              <div class="form-group" :class="{ 'field-has-error': missingRequired.includes('方案名稱') }">
                <label>方案名稱 *</label>
                <input v-model="pkgForm.name" type="text" placeholder="例：王小明 24 堂多科方案" maxlength="128" />
              </div>

              <transition name="pkg-fade-slide">
                <div v-if="pkgForm.payment_type === 'session'" class="form-group">
                  <label>總堂數 *</label>
                  <AtNumberStepper v-model.number="pkgForm.total_sessions" :min="1" :max="999" aria-label="總堂數" />
                </div>
              </transition>
              <transition name="pkg-fade-slide">
                <div v-if="pkgForm.payment_type === 'session'" class="form-group">
                  <label>每堂費率 *</label>
                  <input v-model.number="pkgForm.rate" type="number" min="0" step="50" />
                </div>
              </transition>

              <transition name="pkg-fade-slide">
                <div v-if="pkgForm.payment_type === 'monthly'" class="form-group">
                  <label>每堂費率（元，月結計費用） *</label>
                  <input
                    v-model.number="pkgForm.rate"
                    type="number"
                    min="1"
                    step="50"
                    :aria-invalid="!!pkgRateError"
                  />
                  <p v-if="pkgRateError" class="field-note warning-text">{{ pkgRateError }}</p>
                  <p v-else class="field-note">月結制每月費用 = 當月實際出席堂數 × 本費率（不分科目）。</p>
                </div>
              </transition>
              <transition name="pkg-fade-slide">
                <div v-if="pkgForm.payment_type === 'monthly'" class="form-group">
                  <label>每月結算日（1–31） *</label>
                  <select v-model.number="pkgForm.settlement_day" :aria-invalid="!!pkgSettlementDayError">
                    <option :value="null">請選擇</option>
                    <option v-for="d in 31" :key="d" :value="d">每月 {{ d }} 號</option>
                  </select>
                  <p v-if="pkgSettlementDayError" class="field-note warning-text">{{ pkgSettlementDayError }}</p>
                  <p v-else class="field-note">遇到沒有這一天的月份（例如 2 月），改用當月最後一天。</p>
                </div>
              </transition>

              <div class="form-group">
                <label>上課類型 *</label>
                <select v-model="pkgForm.class_type">
                  <option value="one_on_one">一對一</option>
                  <option value="one_on_two">一對二</option>
                  <option value="one_on_three">一對三</option>
                  <option value="tutoring">輔導</option>
                </select>
              </div>

              <transition name="pkg-fade-slide">
                <div v-if="pkgForm.payment_type === 'monthly'" class="form-group">
                  <label>課程結束日</label>
                  <input v-model="pkgForm.end_date" type="date" />
                  <div class="monthly-quick-chips">
                    <button type="button" class="quick-chip" @click="pkgForm.end_date = pkgQuickEndDate(1)">+1 個月</button>
                    <button type="button" class="quick-chip" @click="pkgForm.end_date = pkgQuickEndDate(3)">+3 個月</button>
                    <button type="button" class="quick-chip" @click="pkgForm.end_date = pkgQuickEndDate(6)">+6 個月</button>
                  </div>
                  <p class="field-note">設定結束日後，系統會依各科固定星期自動排好所有課堂。未設定則不自動排課。</p>
                </div>
              </transition>
            </div>
          </article>

          <article class="scheduler-card">
            <h4>科目清單（{{ pkgForm.subjects.length }} 科）</h4>
            <div
              v-for="(subj, idx) in pkgForm.subjects"
              :key="idx"
              :class="['pkg-card', { 'pkg-card-active': pkgActiveSubjectIdx === idx }]"
              :style="{ borderLeftColor: pkgSubjectColor(idx) }"
              @click="pkgActiveSubjectIdx = idx"
            >
              <div class="pkg-card-header">
                <span class="pkg-card-dot" :style="{ background: pkgSubjectColor(idx) }"></span>
                <div class="pkg-card-fields">
                  <select v-model="subj.subject" class="pkg-inline-select" :aria-invalid="missingBySubject[idx]?.subject" @click.stop>
                    <option v-for="s in subjectOptions" :key="s.value" :value="s.value">{{ s.label }}</option>
                  </select>
                  <SearchableSelect
                    v-model="subj.teacher_id"
                    :options="teacherOptions"
                    placeholder="老師"
                    class="pkg-inline-teacher"
                    :class="{ 'field-has-error': missingBySubject[idx]?.teacher }"
                    @click.stop
                  />
                  <input v-model.number="subj.duration_hours" type="number" min="0.5" step="0.5" class="pkg-inline-dur" title="時長（小時）" @click.stop />
                  <input v-model="subj.start_date" type="date" class="pkg-inline-date" :aria-invalid="missingBySubject[idx]?.start" title="開始日期" @click.stop />
                </div>
                <button
                  v-if="pkgForm.subjects.length > 1"
                  type="button"
                  class="pkg-remove-btn"
                  title="移除此科目"
                  @click.stop="removePkgSubject(idx)"
                >✕</button>
              </div>
              <div class="pkg-card-schedule" @click.stop>
                <div v-if="pkgForm.payment_type === 'session'" role="group" :aria-label="'第 ' + (idx + 1) + ' 科排課方式'" class="tw:flex tw:flex-wrap tw:gap-1">
                  <Button v-for="fixed in [false, true]" :key="String(fixed)" type="button"
                    class="tw:min-h-11 tw:px-3" :aria-pressed="(subj.fixed_schedule === true) === fixed"
                    :variant="(subj.fixed_schedule === true) === fixed ? 'default' : 'outline'"
                    @click="(subj.fixed_schedule === true) !== fixed && togglePkgSubjectFixed(idx, fixed)">
                    {{ fixed ? '每週固定' : '逐堂選日期' }}
                  </Button>
                </div>
                <div v-if="pkgForm.payment_type === 'session' && subj.fixed_schedule !== true" class="pkg-manual-schedule-row">
                  <select v-model="subj.start_time" class="pkg-inline-time" title="逐堂預設上課時間" aria-label="逐堂預設上課時間" @click.stop>
                    <option v-for="t in halfHourTimeOptions" :key="'pkg-mt-' + idx + '-' + t" :value="t">{{ t }}</option>
                  </select>
                </div>
                <div v-if="pkgForm.payment_type === 'monthly' || subj.fixed_schedule === true" class="pkg-fixed-schedule-fields">
                  <div class="pkg-weekday-row">
                  <label
                    v-for="day in weekdayOptions"
                    :key="'pkg-wd-' + idx + '-' + day.value"
                    :class="['weekday-chip', 'weekday-chip-sm', { selected: (subj.days_of_week || []).includes(day.value) }]"
                  >
                    <input
                      type="checkbox"
                      :value="day.value"
                      :checked="(subj.days_of_week || []).includes(day.value)"
                      @change="togglePkgSubjectDay(idx, day.value)"
                    />
                    <span>{{ day.label }}</span>
                  </label>
                  </div>
                  <select v-model="subj.start_time" class="pkg-inline-time" title="上課時間" @click.stop>
                    <option v-for="t in halfHourTimeOptions" :key="'pkg-t-' + idx + '-' + t" :value="t">{{ t }}</option>
                  </select>
                </div>
                <p v-if="pkgForm.payment_type === 'session' && subj.fixed_schedule" class="field-note" aria-live="polite">
                  <template v-if="subj.days_of_week?.length">每週 {{ subj.days_of_week.length }} 堂</template>
                  <span v-else class="warning-text">請勾選固定上課的星期。</span>
                  <span v-if="offPatternStart(subj)" class="warning-text">開始日期也會排入第一堂，與固定星期不同，請確認日期。</span>
                </p>
              </div>
              <div v-if="subj.confirmed_dates.length > 0 || (subj.planned_dates && subj.planned_dates.length > 0)" class="pkg-card-dates">
                <template v-if="subj.confirmed_dates.length > 0">
                  <span class="pkg-card-count">{{ subj.confirmed_dates.length }} 堂已補登</span>
                  <span
                    v-for="(d, di) in subj.confirmed_dates"
                    :key="'c-' + d"
                    class="pkg-date-chip"
                    :style="{ borderColor: pkgSubjectColor(idx), color: pkgSubjectColor(idx) }"
                  >{{ d.slice(5) }}<button type="button" :aria-label="`移除補登 ${d}`" @click.stop="removePkgConfirmedDate(idx, di)"><X :size="14" aria-hidden="true" /></button></span>
                </template>
                <template v-if="subj.planned_dates && subj.planned_dates.length > 0">
                  <span class="pkg-card-count">{{ subj.planned_dates.length }} 堂已排課（{{ subj.start_time || '16:00' }}）</span>
                  <span
                    v-for="(d, di) in subj.planned_dates"
                    :key="'p-' + d"
                    class="pkg-date-chip"
                    :style="{ borderColor: pkgSubjectColor(idx) }"
                  >{{ d.slice(5) }}<button type="button" :aria-label="`移除預排 ${d}`" @click.stop="removePkgPlannedDate(idx, di)"><X :size="14" aria-hidden="true" /></button></span>
                </template>
              </div>
            </div>
            <button
              v-if="pkgForm.subjects.length < 10"
              type="button"
              class="pkg-add-btn"
              @click="addPkgSubject"
            >＋ 新增科目</button>
          </article>
        </section>

        <section class="panel-stack">
          <article class="scheduler-card calendar-card">
            <div class="calendar-header">
              <button class="ghost small" type="button" @click="shiftPkgMonth(-1)">上個月</button>
              <strong>{{ pkgMonthLabel }}</strong>
              <button class="ghost small" type="button" @click="shiftPkgMonth(1)">下個月</button>
            </div>
            <div class="pkg-cal-active-label">
              <template v-if="pkgAlternatingMode && pkgManualSubjectIndices.length >= 2">
                下一堂：<strong :style="{ color: pkgSubjectColor(pkgActiveSubjectIdx) }">{{ pkgSubjectLabel(pkgForm.subjects[pkgActiveSubjectIdx]?.subject) }}</strong>（點一次換一科）
              </template>
              <template v-else>
                點選日期排至：<strong :style="{ color: pkgSubjectColor(pkgActiveSubjectIdx) }">{{ pkgSubjectLabel(pkgForm.subjects[pkgActiveSubjectIdx]?.subject) }}</strong>
                <span v-if="pkgForm.payment_type === 'session' && pkgForm.subjects[pkgActiveSubjectIdx]?.fixed_schedule !== true" class="pkg-cal-mode-hint">（過去＝補登／未來＝預排）</span>
              </template>
            </div>
            <div class="pkg-cal-tabs">
              <button
                v-for="(subj, idx) in pkgForm.subjects"
                :key="idx"
                type="button"
                :class="['pkg-cal-tab', { active: pkgActiveSubjectIdx === idx }]"
                :aria-pressed="pkgActiveSubjectIdx === idx"
                :style="pkgActiveSubjectIdx === idx ? { background: pkgSubjectColor(idx), borderColor: pkgSubjectColor(idx) } : { borderColor: pkgSubjectColor(idx), color: pkgSubjectColor(idx) }"
                @click="pkgActiveSubjectIdx = idx"
              >{{ pkgSubjectLabel(subj.subject) }}<span v-if="(subj.planned_dates?.length || 0) > 0"> ({{ subj.planned_dates.length }})</span></button>
              <button
                v-if="pkgForm.payment_type === 'session' && pkgManualSubjectIndices.length >= 2"
                type="button"
                data-testid="pkg-ab-toggle"
                :class="['pkg-cal-tab', 'pkg-cal-tab--ab', { active: pkgAlternatingMode }]"
                :aria-pressed="pkgAlternatingMode"
                @click="togglePkgAlternatingMode"
              >輪流點</button>
            </div>
            <div v-if="pkgForm.payment_type === 'session' && pkgManualSubjectIndices.length >= 1" class="pkg-quick-draft" data-testid="pkg-quick-draft">
              <div class="pkg-quick-draft-row">
                <input v-model="pkgQuickFill.start_date" type="date" class="pkg-quick-date" aria-label="第一堂日期" />
                <select v-model="pkgQuickFill.pattern" class="pkg-quick-select" aria-label="怎麼排">
                  <option v-if="pkgManualSubjectIndices.length >= 2" value="alternating">每週一堂，各科輪流</option>
                  <option value="biweekly">只排這一科，隔週一堂</option>
                  <option value="weekly">只排這一科，每週一堂</option>
                </select>
                <input v-model.number="pkgQuickFill.count" type="number" min="1" :max="Math.max(1, pkgForm.total_sessions)" class="pkg-quick-count" aria-label="排幾堂" />
                <button type="button" class="ghost small" data-testid="pkg-quick-fill-btn" @click="applyPkgQuickDraft">排到月曆</button>
                <button v-if="pkgTotalPlannedCount > 0" type="button" class="ghost small" data-testid="pkg-clear-planned-btn" @click="clearPkgPlannedDates">清空</button>
              </div>
            </div>
            <div class="calendar-weekdays">
              <span v-for="wd in weekdayText" :key="wd">{{ wd }}</span>
            </div>
            <div class="calendar-grid">
              <button
                v-for="cell in pkgCalendarCells"
                :key="cell.key"
                type="button"
                :data-ymd="cell.ymd"
                :aria-label="pkgCalendarCellLabel(cell)"
                :class="['calendar-cell', { muted: !cell.inMonth || cell.disabled, 'pkg-cell-disabled': cell.disabled, 'pkg-cell-has-planned': cell.plannedIndices.length > 0 }]"
                :disabled="cell.disabled"
                @click="onPkgDateClick(cell)"
              >
                <span>{{ cell.day }}</span>
                <div v-if="cell.subjectIndices.length > 0 || cell.plannedIndices.length > 0" class="pkg-cell-dots">
                  <span
                    v-for="si in cell.subjectIndices"
                    :key="'c-' + si"
                    class="pkg-cell-dot pkg-cell-dot--past"
                    :style="{ borderColor: pkgSubjectColor(si) }"
                    :title="`${pkgSubjectLabel(pkgForm.subjects[si]?.subject)}（補登）`"
                  ></span>
                  <span
                    v-for="si in cell.plannedIndices"
                    :key="'p-' + si"
                    class="pkg-cell-dot"
                    :style="{ background: pkgSubjectColor(si) }"
                    :title="`${pkgSubjectLabel(pkgForm.subjects[si]?.subject)} ${pkgForm.subjects[si]?.start_time || '16:00'}（預排）`"
                  ></span>
                </div>
              </button>
            </div>
          </article>

          <article class="scheduler-card">
            <h4>方案摘要
              <span
                :class="['pkg-billing-badge', pkgForm.payment_type === 'monthly' ? 'badge-blue' : 'badge-gray']"
              >{{ pkgForm.payment_type === 'monthly' ? '月結制' : '堂數制' }}</span>
            </h4>
            <div v-if="pkgForm.payment_type === 'monthly'" class="pkg-summary-grid">
              <div class="pkg-summary-item pkg-summary-total">
                <div class="pkg-summary-num">{{ Number(pkgForm.rate || 0).toLocaleString('zh-TW') }}</div>
                <div class="pkg-summary-lbl">每堂費率（元）</div>
              </div>
              <div class="pkg-summary-item pkg-summary-used">
                <div class="pkg-summary-num">{{ pkgForm.settlement_day || '—' }}</div>
                <div class="pkg-summary-lbl">每月結算日</div>
              </div>
              <div class="pkg-summary-item pkg-summary-remain">
                <div class="pkg-summary-num">{{ pkgForm.subjects.length }}</div>
                <div class="pkg-summary-lbl">科目數</div>
              </div>
            </div>
            <div v-else class="pkg-summary-grid pkg-summary-grid--4">
              <div class="pkg-summary-item pkg-summary-total">
                <div class="pkg-summary-num">{{ pkgForm.total_sessions }}</div>
                <div class="pkg-summary-lbl">總堂數</div>
              </div>
              <div class="pkg-summary-item pkg-summary-used">
                <div class="pkg-summary-num">{{ pkgTotalConfirmedCount }}</div>
                <div class="pkg-summary-lbl">已補登</div>
              </div>
              <div class="pkg-summary-item pkg-summary-planned">
                <div class="pkg-summary-num">{{ pkgTotalPlannedCount }}</div>
                <div class="pkg-summary-lbl">已排未來</div>
              </div>
              <div class="pkg-summary-item pkg-summary-remain">
                <div class="pkg-summary-num">{{ Math.max(0, pkgForm.total_sessions - pkgAllocatedSlotCount) }}</div>
                <div class="pkg-summary-lbl">尚餘可排</div>
              </div>
            </div>
            <div class="pkg-summary-meta">
              <span>{{ pkgForm.subjects.length }} 科</span>
              <span>{{ Number(pkgForm.rate || 0).toLocaleString('zh-TW') }} 元/堂</span>
              <span>{{ { one_on_one: '一對一', one_on_two: '一對二', one_on_three: '一對三', tutoring: '輔導' }[pkgForm.class_type] || pkgForm.class_type }}</span>
            </div>
            <p class="hint-text">
              <template v-if="pkgForm.payment_type === 'monthly'">
                月結方案：每月收費 = 當月實際出席堂數 × 每堂費率（不分科目，共用費率），於結算日依累計堂數結算。
              </template>
              <template v-else>
                方案建立後，每個科目會產生獨立的學生課程，堂數從共用池扣除。
                補登的日期會建立「已上課」堂次並自動扣堂。
              </template>
            </p>
          </article>
        </section>
      </div>

      <div v-else class="scheduler-layout">
        <section class="panel-stack">
          <article class="scheduler-card">
            <div class="scheduler-grid">
              <div class="form-group" :class="{ 'field-has-error': missingRequired.includes('學生') }">
                <label>學生 *</label>
                <SearchableSelect
                  v-model="form.student_id"
                  :options="studentOptions"
                  placeholder="輸入學生姓名搜尋..."
                />
              </div>

              <div class="form-group" :class="{ 'field-has-error': missingRequired.includes('老師') }">
                <label>老師 *</label>
                <SearchableSelect
                  v-model="form.teacher_id"
                  :options="teacherOptions"
                  placeholder="輸入老師姓名搜尋..."
                />
              </div>

              <div class="form-group">
                <label>科目 *</label>
                <select v-model="form.subject">
                  <option v-for="s in subjectOptions" :key="s.value" :value="s.value">{{ s.label }}</option>
                </select>
              </div>

              <div v-if="scopeWarning" class="scope-warning-banner" style="grid-column: 1 / -1;">
                ⚠️ {{ scopeWarning }}（仍可儲存）
              </div>

              <div class="form-group">
                <label>上課類型 *</label>
                <select v-model="form.class_type">
                  <option value="one_on_one">一對一</option>
                  <option value="one_on_two">一對二</option>
                  <option value="one_on_three">一對三</option>
                  <option value="tutoring">輔導</option>
                  <option value="trial">試聽</option>
                </select>
              </div>

              <div v-if="form.class_type === 'trial'" class="form-group">
                <label for="ucs-trial-target">試聽班型</label>
                <select id="ucs-trial-target" v-model="form.trial_target_class_type">
                  <option :value="null">未指定（每時段最多 1 位試聽）</option>
                  <option v-for="opt in TRIAL_TARGET_CLASS_TYPE_OPTIONS" :key="opt.value" :value="opt.value">{{ opt.label }}</option>
                </select>
              </div>

              <div v-if="!isTutoring" class="form-group">
                <label>{{ hasPerDayDuration ? '每小時費用 *' : '單堂費用 *' }}</label>
                <input v-model.number="form.price_per_session" type="number" min="0" step="50" />
              </div>

              <p v-else class="field-note free-course-note">
                輔導課免費，不需填金額，也不會產生應收帳款。
              </p>

              <div v-if="form.payment_type === 'session'" class="form-group">
                <label>購買總堂數 *</label>
                <input v-model.number="form.total_classes" type="number" min="1" />
              </div>

              <template v-if="form.payment_type === 'monthly'">
                <div class="form-group" :class="{ 'field-has-error': missingRequired.includes('結算日') }">
                  <label>結算日 *</label>
                  <select v-model.number="form.settlement_day" :aria-invalid="missingRequired.includes('結算日')">
                    <option :value="null">請選擇</option>
                    <option v-for="day in settlementDayOptions" :key="day" :value="day">每月 {{ day }} 號</option>
                  </select>
                </div>

                <div class="form-group">
                  <label>課程結束日 *</label>
                  <input v-model="form.end_date" type="date" :min="form.course_start_date" />
                  <div class="monthly-quick-chips">
                    <button type="button" class="quick-chip" @click="setEndDateQuickSelect(1)">+1 個月</button>
                    <button type="button" class="quick-chip" @click="setEndDateQuickSelect(3)">+3 個月</button>
                    <button type="button" class="quick-chip" @click="setEndDateQuickSelect(6)">+6 個月</button>
                  </div>
                  <p v-if="form.end_date && form.end_date < form.course_start_date" class="field-note warning-text">結束日不可早於開課日</p>
                </div>
              </template>

              <div v-if="!isTutoring && previewPricePerSession > 0" class="fee-estimate">
              <div class="fee-estimate-head">
                <span class="fee-estimate-label">計價方式</span>
                <strong :class="['fee-estimate-unit', previewRateUnit === 'hour' ? 'is-hour' : 'is-session']">
                  {{ previewRateUnit === 'hour' ? '每小時計費' : '每堂計費' }}
                </strong>
              </div>
              <div class="fee-estimate-amount">
                預估費用 <strong>NT$ {{ feeEstimate.charge.toLocaleString() }}</strong>
              </div>
              <div class="fee-estimate-formula">
                <template v-if="previewRateUnit === 'hour'">
                  每小時 NT$ {{ previewPricePerSession.toLocaleString() }} × 約 {{ feeEstimate.totalHours }} 小時（{{ previewSessions }} 堂）
                </template>
                <template v-else>
                  每堂 NT$ {{ previewPricePerSession.toLocaleString() }} × {{ previewSessions }} 堂
                </template>
              </div>
            </div>

              <div class="form-group">
                <label>開課日 *</label>
                <input v-model="form.course_start_date" type="date" />
                <p v-if="pastCourseStartAutoAddHint && !isManual" class="field-note warning-text">{{ pastCourseStartAutoAddHint }}</p>
                <p v-if="courseStartDateFarWarning" class="field-note warning-text">{{ courseStartDateFarWarning }}</p>
              </div>

              <div class="form-group">
                <label>{{ isTutoring ? '課程期間計算方式' : '繳費方式 *' }}</label>
                <select v-model="form.payment_type">
                  <option value="session">按堂數</option>
                  <option value="monthly">月結制</option>
                </select>
              </div>
            </div>
            <details class="usw-more" data-testid="scheduler-more">
              <summary>進階設定</summary>
              <div class="scheduler-grid">
                <div v-if="form.payment_type === 'session'" class="form-group">
                  <label>排課方式 *</label>
                  <select v-model="form.scheduling_policy">
                    <option value="auto_recurrence">自動固定排課</option>
                    <option value="manual_occurrence">逐堂手動排課</option>
                  </select>
                  <p v-if="form.scheduling_policy === 'manual_occurrence'" class="field-note">
                    先不排課，之後一堂一堂加。
                  </p>
                </div>

                <div v-if="canUseActualDuration" class="form-group duration-basis-group">
                  <label>扣堂方式 *</label>
                  <div class="duration-basis-options">
                    <label class="duration-basis-option">
                      <input v-model="form.deduction_basis" type="radio" value="fixed_session" />
                      <span>每次上課扣一堂</span>
                    </label>
                    <label class="duration-basis-option">
                      <input v-model="form.deduction_basis" type="radio" value="actual_duration" />
                      <span>依實際上課時長換算</span>
                    </label>
                  </div>
                </div>

                <template v-if="isActualDuration">
                  <div class="form-group">
                    <label>這門課的標準一堂時長 *</label>
                    <input v-model.number="form.standard_lesson_minutes" type="number" min="30" max="480" step="10" />
                    <p class="hint-text">
                      這是<strong>這門課自己</strong>的定義，不是全公司的規定；不同課程可以不一樣。
                      購買 {{ form.total_classes || 0 }} 堂 =
                      {{ (Number(form.total_classes) || 0) * (courseStandardLessonMinutes || 0) }} 分鐘。
                    </p>
                  </div>

                  <div class="form-group">
                    <label>預計排課次數 *</label>
                    <input v-model.number="form.planned_occurrences" type="number" min="1" />
                  </div>
                </template>

                <div v-if="partnerCampuses.length > 0" class="form-group">
                  <label for="ucs-teaching-campus">上課分校</label>
                  <select
                    id="ucs-teaching-campus"
                    v-model="form.teaching_campus_id"
                    aria-label="上課分校"
                    data-testid="scheduler-teaching-campus"
                    :disabled="!form.student_id || partnerPickersLoading"
                  >
                    <option value="">{{ (branchName || getBranchName(props.branchId) || '原報名分校') }}（原分校）</option>
                    <option v-for="p in partnerCampuses" :key="p.id" :value="Number(p.id)">{{ p.name }}</option>
                  </select>
                  <p class="field-note">
                    {{ !form.student_id ? '請先選擇學生，再切換合作上課分校。' : (partnerPickersLoading ? '載入合作分校老師與教室中…' : '學費與帳單留在原分校；排課、老師與教室依上課分校。') }}
                  </p>
                </div>

                <div class="form-group">
                  <label>上課教室</label>
                  <select v-model="form.room_id">
                    <option value="">未指定</option>
                    <option v-for="r in activeRooms" :key="r.id" :value="r.id">{{ r.name }}</option>
                  </select>
                </div>

                <div class="form-group" style="grid-column: 1 / -1;">
                  <label for="ucs-memo">備註</label>
                  <textarea id="ucs-memo" v-model="form.memo" rows="2" :maxlength="STUDENT_CLASS_MEMO_MAX_LENGTH"></textarea>
                </div>
              </div>
            </details>
          </article>

          <article class="scheduler-card">
            <h4>{{ isManual ? '上課時長' : '固定上課星期' }}</h4>
            <div class="scheduler-grid">
              <div class="form-group">
                <label>預設上課時長（小時） *</label>
                <input v-model.number="form.duration_hours" type="number" min="0.5" step="0.5" inputmode="decimal" />
              </div>
            </div>
            <template v-if="!isManual">
            <div class="weekday-row">
              <label
                v-for="day in weekdayOptions"
                :key="day.value"
                :class="['weekday-chip', { selected: form.days_of_week.includes(day.value) }]"
              >
                <input v-model="form.days_of_week" type="checkbox" :value="day.value" />
                <span>{{ day.label }}</span>
              </label>
            </div>
            <TeacherAvailabilityPlanner
              :teacher-id="form.teacher_id"
              :teacher="selectedTeacher"
              :teacher-branch-label="selectedTeacherBranchSummary"
              :student-id="form.student_id"
              :branch-id="effectiveBranchId"
              :teaching-campus-id="form.teaching_campus_id ? Number(form.teaching_campus_id) : null"
              :class-type="form.class_type"
              :payment-type="form.payment_type"
              :start-date="form.course_start_date"
              :end-date="form.end_date"
              :days-of-week="selectedDays"
              :day-time-slots="form.day_time_slots"
              :duration-hours="form.duration_hours"
              :fetch-availability="fetchTeacherAvailability"
              @apply="applyCoordinationCandidate"
            />
            <div v-if="selectedDays.length > 0" class="weekday-slot-grid">
              <template v-for="day in selectedDays" :key="`day-${day}`">
                <div
                  v-for="(globalIdx, slotNum) in getSlotIndicesForDay(day)"
                  :key="`slot-${globalIdx}`"
                  class="weekday-slot-row per-day-row"
                >
                  <span class="weekday-slot-day">{{ slotNum === 0 ? `週${weekdayLabelMap[day]}` : '' }}</span>
                  <select
                    class="slot-subject-select"
                    :value="form.day_time_slots[globalIdx].subject || form.subject"
                    @change="updateSlotSubject(globalIdx, $event.target.value)"
                  >
                    <option v-for="s in subjectOptions" :key="`sub-${globalIdx}-${s.value}`" :value="s.value">{{ s.label }}</option>
                  </select>
                  <select
                    :value="form.day_time_slots[globalIdx].start_time"
                    @change="updateSlot(globalIdx, $event.target.value)"
                  >
                    <option v-for="t in halfHourTimeOptions" :key="`${globalIdx}-${t}`" :value="t">{{ t }}</option>
                  </select>
                  <input
                    type="number"
                    class="per-day-dur"
                    :value="form.day_time_slots[globalIdx].duration_hours"
                    min="0.5"
                    step="0.5"
                    inputmode="decimal"
                    @change="updateSlotDur(globalIdx, $event.target.value)"
                  />
                  <small class="field-note">~ {{ computeSessionEndTime(form.day_time_slots[globalIdx].start_time, form.day_time_slots[globalIdx].duration_hours) }}</small>
                  <!-- Per-slot teacher override -->
                  <div class="slot-teacher-wrap">
                    <template v-if="form.day_time_slots[globalIdx].teacher_id">
                      <span class="slot-teacher-badge">
                        {{ teacherLabelById(form.day_time_slots[globalIdx].teacher_id) }}
                        <button type="button" class="slot-teacher-clear" title="清除，改用主責老師" @click="clearSlotTeacher(globalIdx)">✕</button>
                      </span>
                    </template>
                    <template v-else>
                      <button type="button" class="slot-teacher-add-btn" @click="openSlotTeacherPicker(globalIdx)">
                        <span class="material-symbols-outlined" style="font-size:13px;vertical-align:middle">person_add</span>
                        換老師
                      </button>
                    </template>
                  </div>
                  <!-- Inline teacher picker (shown when editing) -->
                  <div v-if="slotTeacherPickerIdx === globalIdx" class="slot-teacher-picker">
                    <SearchableSelect
                      :model-value="form.day_time_slots[globalIdx].teacher_id || ''"
                      :options="teacherOptions"
                      placeholder="選擇老師..."
                      @update:model-value="setSlotTeacher(globalIdx, $event)"
                    />
                    <button type="button" class="slot-teacher-cancel" @click="slotTeacherPickerIdx = null">取消</button>
                  </div>
                  <button
                    v-if="getSlotIndicesForDay(day).length > 1"
                    type="button"
                    class="slot-remove-btn"
                    title="移除此時段"
                    @click="removeSlotAt(globalIdx)"
                  >✕</button>
                </div>
                <div class="slot-add-row">
                  <button type="button" class="slot-add-btn" @click="addSlotForDay(day)">＋ 新增時段</button>
                </div>
              </template>
            </div>
            </template>
          </article>

        </section>

        <section v-if="form.payment_type === 'monthly'" class="panel-stack">
          <article class="scheduler-card">
            <h4>排課預覽</h4>
            <div class="monthly-preview-card" :class="{ 'preview-empty': !isMonthlyRecurring }">
              <p class="monthly-preview-text">{{ monthlyPreviewText }}</p>
            </div>
          </article>
        </section>

        <section v-if="!isManual" class="panel-stack">
          <article class="scheduler-card calendar-card">
            <div class="calendar-header">
              <button class="ghost small" type="button" @click="shiftMonth(-1)">上個月</button>
              <strong>{{ monthLabel }}</strong>
              <button class="ghost small" type="button" @click="shiftMonth(1)">下個月</button>
            </div>

            <div class="calendar-weekdays">
              <span v-for="wd in weekdayText" :key="wd">{{ wd }}</span>
            </div>

            <div class="calendar-grid">
              <button
                v-for="cell in calendarCells"
                :key="cell.key"
                type="button"
                :class="[
                  'calendar-cell',
                  {
                    muted: !cell.inMonth,
                    confirmed: cell.status === 'manual-confirmed',
                    'manual-future': cell.status === 'manual-future',
                    excluded: cell.status === 'excluded',
                    future: cell.status === 'future',
                    'course-start-marker': cell.isCourseStart,
                  },
                ]"
                :aria-label="calendarCellAriaLabel(cell)"
                @click="onDateClick(cell)"
              >
                <span>{{ cell.day }}</span>
                <small v-if="cell.status === 'manual-confirmed'" class="cell-label cell-label-confirmed">補登</small>
                <small v-else-if="cell.status === 'manual-future'" class="cell-label cell-label-scheduled">預排</small>
                <small v-else-if="cell.status === 'excluded'" class="cell-label cell-label-excluded">排除</small>
                <small v-else-if="cell.status === 'future'" class="cell-label cell-label-auto">預排</small>
                <small v-if="cell.isCourseStart" class="cell-flag">開課</small>
              </button>
            </div>
          </article>

          <article class="scheduler-card">
            <h4>日曆摘要</h4>
            <div class="summary-row">
              <div v-if="confirmedDates.length > 0" class="summary-pill confirmed">
                <div class="summary-label">補登已上</div>
                <strong class="summary-count">{{ formatSessionsWithDays(confirmedSessionCount, confirmedDates.length) }}</strong>
              </div>
              <div class="summary-pill future">
                <div class="summary-label">預排未上</div>
                <strong class="summary-count">{{ formatSessionsWithDays(futureUnscheduledSessionCount, futureUnscheduledDayCount) }}</strong>
              </div>
              <div class="summary-pill total">
                <div class="summary-label">{{ plannedCountLabel }}</div>
                <strong class="summary-count">{{ plannedDisplayCount }}</strong>
              </div>
            </div>

            <div v-if="durationCoverage" class="coverage-preview">
              <div class="coverage-head">
                <span class="coverage-label">時長換算</span>
                <strong class="coverage-standard">這門課標準一堂 = {{ durationCoverage.standardLessonMinutes }} 分鐘</strong>
              </div>

              <ul class="coverage-lines">
                <li>
                  購買額度：<strong>{{ durationCoverage.purchasedStandardUnits }} 堂</strong>
                  ＝ {{ durationCoverage.entitlementMinutes }} 分鐘（{{ durationCoverage.entitlementHours }} 小時）
                </li>
                <li>
                  預計排課：<strong>{{ durationCoverage.scheduledOccurrenceCount }} 次</strong>
                  ＝ {{ durationCoverage.scheduledMinutes }} 分鐘（{{ durationCoverage.scheduledHours }} 小時）
                </li>
                <li v-for="row in perOccurrenceLessonEquivalents" :key="row.minutes">
                  每次上 {{ row.minutes }} 分鐘 → 扣 <strong>{{ row.lessons }}</strong> 堂
                </li>
                <li>可完整涵蓋：<strong>{{ durationCoverage.fullyCoveredOccurrences }}</strong> 次</li>
                <li v-if="durationCoverage.firstPartiallyCoveredOccurrence !== null">
                  第 {{ durationCoverage.firstPartiallyCoveredOccurrence }} 次只夠扣
                  {{ durationCoverage.partialCoveredMinutes }} 分鐘，尚缺
                  {{ durationCoverage.partialUncoveredMinutes }} 分鐘
                </li>
                <li v-if="durationCoverage.fullyUncoveredOccurrences > 0">
                  完全沒有額度的次數：<strong>{{ durationCoverage.fullyUncoveredOccurrences }}</strong> 次
                </li>
                <li v-if="durationCoverage.uncoveredMinutes > 0" class="coverage-shortfall">
                  尚缺 <strong>{{ durationCoverage.uncoveredMinutes }} 分鐘</strong>
                  （{{ durationCoverage.uncoveredLessonEquivalent }} 堂）
                </li>
                <li v-else class="coverage-surplus">
                  剩餘 <strong>{{ durationCoverage.remainingEntitlementMinutes }} 分鐘</strong>
                  （{{ durationCoverage.remainingLessonEquivalent }} 堂）
                </li>
              </ul>

              <label v-if="needsOverageConfirmation" class="coverage-overage">
                <input v-model="form.overage_confirmed" type="checkbox" />
                <span>
                  我確認這門課的排程超出已購額度，超額部分會另行續課或再處理。
                  不勾選無法建立課程；建立後仍可正常點名，不會擋住學生上課。
                </span>
              </label>

            </div>

            <div class="legend-row">
              <span class="legend-chip confirmed">補登已上</span>
              <span class="legend-chip manual-future">手動預排</span>
              <span class="legend-chip future">系統預排</span>
              <span v-if="form.payment_type === 'monthly'" class="legend-chip excluded">排除不建立</span>
            </div>


            <div class="calendar-actions">
              <button class="ghost small" type="button" @click="clearConfirmedDates" :disabled="manualDates.length === 0 && excludedDates.length === 0">
                清除手動調整
              </button>
            </div>

            <div v-if="confirmedDates.length > 0" class="date-list confirmed">
              <p>補登已上日期：</p>
              <div>{{ confirmedDates.join('、') }}</div>
            </div>

            <div v-if="manualScheduledDates.length > 0" class="date-list manual-future-list">
              <p>手動預排日期（未上）：</p>
              <div>{{ manualScheduledDates.join('、') }}</div>
            </div>

            <div v-if="excludedDates.length > 0" class="date-list excluded">
              <p>排除不建立日期：</p>
              <div>{{ excludedDates.join('、') }}</div>
            </div>

            <div v-if="futureSessionOccurrences.length > 0" class="date-list future">
              <p>系統預排（每列一堂）：</p>
              <div>{{ futureSessionLines.join('、') }}</div>
            </div>
          </article>
        </section>
      </div>

      <div v-if="packageMode && pkgConflict" :id="pkgConflictId" class="pkg-conflict" role="alert">
        <strong>時段衝突，方案尚未建立</strong>
        <div v-if="pkgConflict.slot" class="pkg-conflict-slot">{{ pkgConflict.slot }}</div>
        <div>{{ pkgConflict.message }}</div>
      </div>
      <div v-if="formFeedback" :id="formErrorId" class="usw-form-error" role="alert" data-testid="scheduler-form-error">{{ formFeedback }}</div>
      <p v-if="submitBlockedReason" :id="submitBlockedId" class="usw-submit-blocked tw:text-tpl-body" role="status" data-testid="scheduler-submit-blocked">{{ submitBlockedReason }}</p>
      <div class="modal-actions">
        <button class="ghost" type="button" @click="$emit('cancel')">取消</button>
        <button
          class="primary"
          type="button"
          :disabled="submitting || Boolean(submitBlockedReason)"
          ref="submitButton"
          :aria-describedby="submitDescribedBy"
          @click="packageMode ? submitPackage() : submit()"
        >
          <span v-if="submitting" class="btn-spinner material-symbols-outlined">progress_activity</span>
          {{ submitting ? '送出中...' : (packageMode ? '建立方案' : submitLabel) }}
        </button>
      </div>
      </template>
    </div>
    <ConfirmDialog
      :open="Boolean(pendingPkgPaymentType)"
      title="切換計費方式？"
      description="切換後會清空已補登與預排的日期。"
      confirm-label="切換計費方式"
      destructive
      @confirm="confirmPkgPaymentType"
      @update:open="onPkgPaymentConfirmationOpen"
      @close-auto-focus="restorePkgPaymentFocus"
    />
    <ConfirmDialog
      :key="questionVersion"
      :open="Boolean(pendingQuestion)"
      :title="pendingQuestion?.title || ''"
      :description="pendingQuestion?.description || ''"
      :confirm-label="pendingQuestion?.confirmLabel || '確認'"
      :cancel-label="pendingQuestion?.cancelLabel || '取消'"
      @confirm="answerQuestion(true)"
      @update:open="onQuestionOpenChange"
    />
    <transition name="pkg-toast">
      <div
        v-if="pkgToast.show"
        :class="['pkg-toast', pkgToast.kind === 'error' ? 'pkg-toast--error' : 'pkg-toast--success']"
        :role="pkgToast.kind === 'error' ? 'alert' : 'status'"
      >
        <span class="material-symbols-outlined">{{ pkgToast.kind === 'error' ? 'error' : 'check_circle' }}</span>
        <span>{{ pkgToast.message }}</span>
      </div>
    </transition>
  </div>
</template>

<script setup>
import { Button } from './ui/button';
import { useToast } from '../composables/useToast';
import { computed, nextTick, onActivated, onBeforeUnmount, onDeactivated, onMounted, reactive, ref, useId, watch } from 'vue';
import { captureRequestScope, changedPageOwner, storedPageOwner } from '../lib/requestScope.js';
import { X } from '@lucide/vue';
import ConfirmDialog from './app-overlay/ConfirmDialog.vue';
import AtNumberStepper from './design-system/AtNumberStepper.vue';
import RecentHeldLessonReview from './RecentHeldLessonReview.vue';
import { readStoredSession } from '../lib/authSessionIdentity.js';
import { isDirectorRole } from '../lib/roleCapabilities.js';
import { heldQuery } from '../lib/recentHeldLessons.js';
import { createUniversalClassSchedule } from '../lib/universalSchedulerApi';
import { createMultiSubjectPackage } from '../lib/coursePackagesApi';
import { usePackageDatePainting } from '../composables/usePackageDatePainting';
import { checkTeacherScope, STUDENT_CLASS_MEMO_MAX_LENGTH } from '../lib/constants';
import { calculateCoverage, lessonEquivalent } from '../lib/lessonCoverage';
import perfFlags from '../lib/perfFlags';
import { DEFAULT_PRICE_PER_SESSION, estimateCreateCharge } from '../lib/coursePricing';
import { fetchTeacherAvailability } from '../lib/substituteApi.js';
import { getBranchName } from '../lib/useBranches.js';
import { trackedFetch } from '../lib/loadingBar';
import {
  countSessionsForDates,
  expandManualDatesToSessionPlan,
  formatSessionsWithDays,
  sessionCountForYmd as countSessionsOnYmd,
} from '../lib/schedulerSessionExpand';
import { fetchSubjectOptions } from '../lib/subjectsApi';
import { TRIAL_TARGET_CLASS_TYPE_OPTIONS, trialTargetPayload } from '../lib/trialTarget.js';
import SearchableSelect from './SearchableSelect.vue';
import TeacherAvailabilityPlanner from './TeacherAvailabilityPlanner.vue';

const weekdayOptions = [
  { value: 1, label: '週一' },
  { value: 2, label: '週二' },
  { value: 3, label: '週三' },
  { value: 4, label: '週四' },
  { value: 5, label: '週五' },
  { value: 6, label: '週六' },
  { value: 7, label: '週日' },
];
const weekdayLabelMap = { 1: '一', 2: '二', 3: '三', 4: '四', 5: '五', 6: '六', 7: '日' };

const weekdayText = ['一', '二', '三', '四', '五', '六', '日'];
const halfHourTimeOptions = buildHalfHourTimeOptions();
const settlementDayOptions = Array.from({ length: 31 }, (_, index) => index + 1);

const subjectOptions = ref([
  { value: 'Chinese', label: '國文' },
  { value: 'English', label: '英文' },
  { value: 'Math', label: '數學' },
  { value: 'Science', label: '理化' },
  { value: 'Chemistry', label: '化學' },
  { value: 'Physics', label: '物理' },
  { value: 'Biology', label: '生物' },
  { value: 'Social', label: '社會' },
]);

const props = defineProps({
  title: { type: String, default: '新增課程' },
  submitLabel: { type: String, default: '建立課程' },
  branchId: { type: [Number, String], default: null },
  branchName: { type: String, default: '' },
  partnerCampuses: { type: Array, default: () => [] },
  students: { type: Array, default: () => [] },
  teachers: { type: Array, default: () => [] },
  rooms: { type: Array, default: () => [] },
  initialStudentId: { type: [Number, String], default: '' },
  initialTeacherId: { type: [Number, String], default: '' },
  /** 從智慧排課格子點選時帶入，例如 '11:00' */
  initialStartTime: { type: String, default: '' },
  /** 從日／週檢視格子點選時帶入的星期 1–7 */
  initialDaysOfWeek: { type: Array, default: () => [] },
  /** 打開時月曆預設顯示此日所在月份 YYYY-MM-DD */
  initialCalendarYmd: { type: String, default: '' },
  /** 開課日 YYYY-MM-DD，第一堂從這天起排；沒給就是今天（#6468） */
  initialCourseStartDate: { type: String, default: '' },
  /** 主任在助理打的科目（form.subject 的值）；沒給就是數學（#6468） */
  initialSubject: { type: String, default: '' },
  /** 多科共用方案的切換鈕，由入口決定要不要給：StudentsList 與 CourseManagement 有開，SmartCalendar 沒開。 */
  allowPackageMode: { type: Boolean, default: false },
  mode: { type: String, default: 'create' },
  /** Reloads the page's course list and leaves this form open. A prop, not an emit: an emit is lost once the form is closed. */
  reloadCourses: { type: Function, default: null },
});

const emit = defineEmits(['success', 'cancel', 'duplicate-course']);

const nowAtOpen = new Date();

function parseYmdToMonthDate(ymd) {
  if (!ymd || typeof ymd !== 'string') return null;
  const m = String(ymd).slice(0, 10).match(/^(\d{4})-(\d{2})-(\d{2})/);
  if (!m) return null;
  const y = Number(m[1]);
  const mo = Number(m[2]);
  if (!Number.isFinite(y) || !Number.isFinite(mo) || mo < 1 || mo > 12) return null;
  return new Date(y, mo - 1, 1);
}

function normalizeInitialDaysOfWeek(raw) {
  if (!Array.isArray(raw) || raw.length === 0) return [];
  return [...new Set(raw.map((d) => Number(d)).filter((d) => d >= 1 && d <= 7))].sort((a, b) => a - b);
}

function normalizeHalfHourTime(raw) {
  const [hRaw, mRaw] = String(raw || '00:00').split(':');
  const hour = Math.max(0, Math.min(23, Number(hRaw) || 0));
  const minute = Number(mRaw) || 0;
  const rounded = minute < 15 ? 0 : (minute < 45 ? 30 : 0);
  const carryHour = minute >= 45 ? 1 : 0;
  const finalHour = (hour + carryHour) % 24;
  return `${String(finalHour).padStart(2, '0')}:${String(rounded).padStart(2, '0')}`;
}

const bootMonth = parseYmdToMonthDate(props.initialCalendarYmd);
const currentMonth = ref(bootMonth || new Date(nowAtOpen.getFullYear(), nowAtOpen.getMonth(), 1));
const submitting = ref(false);

const seededStart = normalizeHalfHourTime(props.initialStartTime || '16:00');

const form = reactive({
  student_id: props.initialStudentId ? Number(props.initialStudentId) : '',
  teacher_id: props.initialTeacherId ? Number(props.initialTeacherId) : '',
  subject: props.initialSubject || 'Math',
  class_type: 'one_on_one',
  trial_target_class_type: null,
  confirmed_dates: [],
  excluded_dates: [],
  total_classes: 8,
  // RFC 非標準時長：扣堂方式與「這門課的」標準一堂時長。
  // 120 只是表單預填，不是公司規則 —— 老師／主任可依這門課實際情況改成 90、180…
  // 後端沒有任何 fallback 到 120 的行為；未選 actual_duration 的課完全不受影響。
  deduction_basis: 'fixed_session',
  standard_lesson_minutes: 120,
  // actual_duration 時，排幾次課與買了幾個標準單位是兩件事（D6），要能分開填。
  planned_occurrences: 8,
  overage_confirmed: false,
  settlement_day: null,
  monthly_sessions: 4,
  days_of_week: normalizeInitialDaysOfWeek(props.initialDaysOfWeek),
  day_time_slots: [],
  start_time: seededStart,
  duration_hours: 2,
  price_per_session: DEFAULT_PRICE_PER_SESSION,
  payment_type: 'session',
  scheduling_policy: 'auto_recurrence',
  teaching_campus_id: '',
  room_id: '',
  memo: '',
  course_start_date: props.initialCourseStartDate || toYmd(new Date()),
  end_date: '',
});

const isMonthlyRecurring = computed(() => {
  return form.payment_type === 'monthly' && form.days_of_week.length > 0 && !!form.end_date;
});

function countWeekdayOccurrences(startStr, endStr, isoWeekdays) {
  if (!startStr || !endStr || isoWeekdays.length === 0) return 0;
  const start = new Date(startStr + 'T00:00:00');
  const end = new Date(endStr + 'T00:00:00');
  if (end < start) return 0;
  const openingDow = weekdayOneToSeven(start);
  // A non-fixed opening date is still the first lesson; a fixed-weekday opening
  // date is counted by the loop below (it must not be skipped).
  let count = isoWeekdays.includes(openingDow) ? 0 : 1;
  for (let d = new Date(start); d <= end; d.setDate(d.getDate() + 1)) {
    const jsDay = d.getDay();
    const isoDay = jsDay === 0 ? 7 : jsDay;
    if (isoWeekdays.includes(isoDay)) count++;
  }
  return count;
}

const monthlyPreviewText = computed(() => {
  if (form.payment_type !== 'monthly') return '';
  const daysArr = (form.days_of_week || []).map(Number).filter((d) => d >= 1 && d <= 7);
  if (daysArr.length === 0) return '請先選擇上課星期';
  const startDate = form.course_start_date || '';
  const endDate = form.end_date || '';
  if (!endDate) return '請設定課程結束日';
  if (endDate < startDate) return '結束日不可早於開課日';
  const dayNames = ['', '一', '二', '三', '四', '五', '六', '日'];
  const dayLabels = daysArr.map((d) => `週${dayNames[d]}`).join('、');
  const n = countWeekdayOccurrences(startDate, endDate, daysArr);
  if (n === 0) return '此期間無符合的課堂日期，請調整';
  const slot = (form.day_time_slots || []).find(Boolean);
  const timeStr = slot?.start_time || form.start_time || '16:00';
  const openingDow = weekdayOneToSeven(new Date(`${startDate}T12:00:00`));
  const openingHint = daysArr.includes(openingDow) ? '' : '，含開課日首堂';
  return `每${dayLabels} ${timeStr}，共 ${n} 堂${openingHint}（${startDate} ～ ${endDate}）`;
});

function setEndDateQuickSelect(months) {
  const base = form.course_start_date || toYmd(new Date());
  const d = new Date(base + 'T00:00:00');
  d.setMonth(d.getMonth() + months);
  form.end_date = toYmd(d);
}

const packageMode = ref(false);

const pkgForm = reactive({
  student_id: props.initialStudentId ? Number(props.initialStudentId) : '',
  name: '',
  payment_type: 'session',
  total_sessions: 24,
  rate: DEFAULT_PRICE_PER_SESSION,
  settlement_day: 5,
  class_type: 'one_on_one',
  end_date: '',
  subjects: [
    { subject: 'Math', teacher_id: '', duration_hours: 2, start_date: '', confirmed_dates: [], planned_dates: [], days_of_week: [], start_time: '16:00' },
  ],
});

function offPatternStart(subj) {
  if (!subj.start_date || !subj.days_of_week?.length) return false;
  const start = new Date(`${subj.start_date}T12:00:00`);
  return !subj.days_of_week.includes(weekdayOneToSeven(start));
}

function togglePkgSubjectDay(subjectIdx, dayValue) {
  const subj = pkgForm.subjects[subjectIdx];
  if (!subj) return;
  if (!Array.isArray(subj.days_of_week)) subj.days_of_week = [];
  const idx = subj.days_of_week.indexOf(dayValue);
  if (idx >= 0) {
    subj.days_of_week.splice(idx, 1);
  } else {
    subj.days_of_week.push(dayValue);
    subj.days_of_week.sort((a, b) => a - b);
  }
}

function togglePkgSubjectFixed(subjectIdx, enabled) {
  const subj = pkgForm.subjects[subjectIdx];
  if (!subj) return;
  subj.fixed_schedule = Boolean(enabled);
  if (subj.fixed_schedule) {
    subj.planned_dates = [];
    if (!Array.isArray(subj.days_of_week) || subj.days_of_week.length === 0) {
      const anchor = subj.start_date ? new Date(`${subj.start_date}T12:00:00`) : new Date();
      subj.days_of_week = [weekdayOneToSeven(anchor)];
    }
  }
  if (!subj.fixed_schedule) {
    subj.days_of_week = [];
  }
}

function pkgQuickEndDate(months) {
  const base = pkgForm.subjects.reduce((earliest, s) => {
    if (s.start_date && (!earliest || s.start_date < earliest)) return s.start_date;
    return earliest;
  }, '') || toYmd(new Date());
  const d = new Date(base + 'T00:00:00');
  d.setMonth(d.getMonth() + months);
  return toYmd(d);
}

/** The last refusal for a schedule conflict, { message, slot }. It stays until the form or campus changes. */
const pkgConflict = ref(null);
const pkgConflictId = useId();
const submitButton = ref(null);

// Why the last 建立 was refused. It shows above the buttons and the next attempt clears it.
const formError = ref('');
const formErrorId = useId();
const submitBlockedId = useId();
const submitAttempted = ref(false);
// A planned date supplies the start date. Fixed weekdays keep their own inline warning.
const missingBySubject = computed(() => {
  if (!submitAttempted.value || !packageMode.value) return [];
  return pkgForm.subjects.map((s) => ({
    subject: !s.subject,
    teacher: !s.teacher_id,
    start: !s.start_date && !s.planned_dates?.length,
  }));
});
/** Required fields still empty after the director pressed 建立; the list shrinks as they are filled. */
const missingRequired = computed(() => {
  if (!submitAttempted.value) return [];
  const missing = packageMode.value
    ? [!pkgForm.student_id && '學生', !pkgForm.name.trim() && '方案名稱']
    : [!form.student_id && '學生', !form.teacher_id && '老師'];
  if (!packageMode.value && form.payment_type === 'monthly' && !form.settlement_day) missing.push('結算日');
  missingBySubject.value.forEach((fields, index) => {
    const prefix = `第 ${index + 1} 科`;
    if (fields.subject) missing.push(prefix + '科目');
    if (fields.teacher) missing.push(prefix + '老師');
    if (fields.start) missing.push(prefix + '開始日期');
  });
  return missing.filter(Boolean);
});
const formFeedback = computed(() => (missingRequired.value.length ? `還沒填：${missingRequired.value.join('、')}` : formError.value));
/** Why the 建立 button is disabled, in words the director can read on a phone (no hover). */
const submitBlockedReason = computed(() => {
  if (packageMode.value && pkgForm.subjects.length < 2) return '多科共用方案至少需要 2 個科目';
  if (overageBlocksSubmit.value) return '排課時數超出已購額度，請先勾選超額確認';
  return '';
});
/** Every message the button is explained by: schedule conflict, last refusal, and why it is disabled now. */
const submitDescribedBy = computed(() => [
  packageMode.value && pkgConflict.value ? pkgConflictId : '',
  formFeedback.value ? formErrorId : '',
  submitBlockedReason.value ? submitBlockedId : '',
].filter(Boolean).join(' ') || undefined);
function beginSubmitAttempt() {
  submitAttempted.value = true;
  formError.value = '';
}
// The message sits right above the buttons; keep both on screen after it appears.
async function revealFeedback() {
  await nextTick();
  const button = submitButton.value;
  if (!button || !formActive) return;
  button.scrollIntoView?.({ block: 'nearest' });
  const panel = button.closest('.universal-scheduler-modal');
  if (panel) panel.scrollLeft = 0;
}
function refuse(message) {
  formError.value = message;
  revealFeedback();
}
/** True when a required field is still empty; the list is already on the form. */
function stoppedByMissingRequired() {
  if (!missingRequired.value.length) return false;
  revealFeedback();
  return true;
}

// One in-app question at a time; it resolves true only when the director presses the confirm button.
const pendingQuestion = ref(null);
const questionVersion = ref(0);
function ask(question) {
  if (pendingQuestion.value) return Promise.resolve(false);
  // Reopen with the safe cancel focus even when the last dialog is still animating out.
  questionVersion.value += 1;
  return new Promise((resolve) => { pendingQuestion.value = { ...question, resolve }; });
}
function answerQuestion(yes) {
  const question = pendingQuestion.value;
  pendingQuestion.value = null;
  question?.resolve(yes);
}
function onQuestionOpenChange(open) {
  // The shared dialog can emit its close event before emitting confirm; let confirm answer first.
  const closing = pendingQuestion.value;
  if (!open && closing) queueMicrotask(() => {
    if (pendingQuestion.value === closing) answerQuestion(false);
  });
}
// Counts every change, so an answer to a request sent before A → B → A is still an old one.
let pkgRevision = 0;
watch([packageMode, () => props.branchId], () => {
  submitAttempted.value = false;
  formError.value = '';
});
watch([packageMode, () => props.branchId, pkgForm], () => {
  pkgRevision += 1;
  if (packageMode.value) formError.value = '';
  pkgConflict.value = null;
}, { deep: true, flush: 'sync' });
let dateRevision = 0;
watch([packageMode, () => props.branchId, form, submitting], () => {
  dateRevision += 1;
  if (pendingQuestion.value?.checksDates) answerQuestion(false);
}, { deep: true, flush: 'sync' });
// Leaving a cached page is neither consent to an action nor acknowledgement of a notice.
let formActive = true;
let ownerRevision = 0;
let resumeCreation;
function suspendQuestions() {
  formActive = false;
  pkgRevision += 1;
  dateRevision += 1;
  answerQuestion(null);
}
function resumePendingCreation() {
  resumeCreation?.();
  resumeCreation = null;
}
function retireOwner() {
  ownerRevision += 1;
  answerQuestion(null);
  resumePendingCreation();
}
watch(() => props.branchId, retireOwner, { flush: 'sync' });
onBeforeUnmount(() => { suspendQuestions(); retireOwner(); });
onDeactivated(suspendQuestions);
onActivated(() => { formActive = true; resumePendingCreation(); });

const pkgToast = reactive({ show: false, message: '', kind: 'success' });
let pkgToastTimer = null;
function showPkgToast(message, kind = 'success') {
  pkgToast.message = message;
  pkgToast.kind = kind;
  pkgToast.show = true;
  if (pkgToastTimer) clearTimeout(pkgToastTimer);
  pkgToastTimer = setTimeout(() => { pkgToast.show = false; }, kind === 'error' ? 5000 : 3000);
}

const pkgRateError = computed(() => {
  if (pkgForm.payment_type !== 'monthly') return '';
  const v = Number(pkgForm.rate);
  if (!Number.isFinite(v) || v <= 0) return '請輸入大於 0 的每堂費率';
  return '';
});
const pkgSettlementDayError = computed(() => {
  if (pkgForm.payment_type !== 'monthly') return '';
  const v = Number(pkgForm.settlement_day);
  if (!Number.isFinite(v) || v < 1 || v > 31) return '請輸入 1 到 31 之間的日期';
  return '';
});

const pendingPkgPaymentType = ref(null);
let pkgPaymentTrigger;

watch(() => form.payment_type, (type) => { // 逐堂手動排課 is for lesson-count courses only
  if (type === 'monthly') form.scheduling_policy = 'auto_recurrence';
});

watch(packageMode, (on) => { // both forms keep what was typed; the chosen student follows
  if (on) pkgForm.student_id ||= form.student_id;
  else form.student_id ||= pkgForm.student_id;
});

function setPkgPaymentType(mode, trigger) {
  if (mode !== 'session' && mode !== 'monthly') return;
  if (pkgForm.payment_type === mode) return;
  if (pkgForm.subjects.some((s) => s.confirmed_dates.length || s.planned_dates?.length)) {
    pendingPkgPaymentType.value = mode;
    pkgPaymentTrigger = trigger;
    return;
  }
  pkgForm.payment_type = mode;
}

function confirmPkgPaymentType() {
  if (!pendingPkgPaymentType.value) return;
  pkgForm.subjects.forEach((s) => { s.confirmed_dates = []; s.planned_dates = []; });
  pkgForm.payment_type = pendingPkgPaymentType.value;
  pendingPkgPaymentType.value = null;
}

function onPkgPaymentConfirmationOpen(open) {
  // The shared dialog can emit its close event before emitting confirm.
  if (!open) queueMicrotask(() => { pendingPkgPaymentType.value = null; });
}

function restorePkgPaymentFocus(event) {
  if (pkgPaymentTrigger?.isConnected) {
    event.preventDefault();
    pkgPaymentTrigger.focus();
  }
  pkgPaymentTrigger = undefined;
}

const PKG_SUBJECT_COLORS = [
  '#3b82f6', '#10b981', '#f59e0b', '#ef4444', '#8b5cf6',
  '#ec4899', '#06b6d4', '#84cc16', '#f97316', '#6366f1',
];

const {
  pkgActiveSubjectIdx, pkgAlternatingMode, pkgQuickFill, pkgManualSubjectIndices, pkgTotalConfirmedCount,
  pkgTotalPlannedCount, pkgAllocatedSlotCount, pkgCalendarCells, pkgMonthLabel, shiftPkgMonth, togglePkgAlternatingMode,
  onPkgDateClick, pkgCalendarCellLabel, removePkgConfirmedDate, removePkgPlannedDate, clearPkgPlannedDates, applyPkgQuickDraft,
  removePkgSubject,
} = usePackageDatePainting({ pkgForm, toYmd, showPkgToast, pkgSubjectLabel });

function addPkgSubject() {
  if (pkgForm.subjects.length >= 10) return;
  const existing = pkgForm.subjects.map((s) => s.subject);
  const next = ['English', 'Science', 'Chinese', 'Physics', 'Chemistry', 'Biology', 'Social'].find((s) => !existing.includes(s)) || 'English';
  pkgForm.subjects.push({ subject: next, teacher_id: '', duration_hours: 2, start_date: '', fixed_schedule: false, confirmed_dates: [], planned_dates: [], days_of_week: [], start_time: '16:00' });
}

function pkgSubjectColor(idx) {
  return PKG_SUBJECT_COLORS[idx % PKG_SUBJECT_COLORS.length];
}

const canReviewHeld = isDirectorRole(readStoredSession()?.user?.role);
const heldReview = ref(null);
const reviewResult = ref(null);
const recentQuery = computed(() => {
  const names = packageMode.value
    ? pkgForm.subjects.map(s => s.subject)
    : [form.subject, ...form.day_time_slots.map(s => s.subject || form.subject)];
  return heldQuery(props.branchId, packageMode.value ? pkgForm.student_id : form.student_id, names, subjectOptions.value);
});

function completeCreation(result, offer) {
  if (offer?.(result)) reviewResult.value = result;
  else emit('success', result);
}

function finishReview() {
  if (!reviewResult.value) return;
  const result = reviewResult.value;
  reviewResult.value = null;
  emit('success', result);
}

function pkgSubjectLabel(subjectKey) {
  const opt = subjectOptions.value.find((s) => s.value === subjectKey);
  return opt ? opt.label : subjectKey;
}

const studentOptions = computed(() => (
  (props.students || []).map((student) => ({
    value: Number(student?.id ?? 0),
    label: student?.name || `#${student?.id ?? ''}`,
  })).filter((student) => Number.isFinite(student.value) && student.value > 0)
));
const partnerTeachers = ref([]);
const partnerRooms = ref([]);
const partnerPickersLoading = ref(false);
let partnerFetchSeq = 0;

const effectiveBranchId = computed(() => (form.teaching_campus_id ? Number(form.teaching_campus_id) : props.branchId));
// 多科共用方案 has no teaching campus: it always uses the home campus's teachers.
const activeTeachers = computed(() => (form.teaching_campus_id && !packageMode.value ? partnerTeachers.value : (props.teachers || [])));
const activeRooms = computed(() => (form.teaching_campus_id ? partnerRooms.value : (props.rooms || [])));

watch(
  () => [form.teaching_campus_id, form.student_id],
  async ([tcId, studentId], [prevTcId] = []) => {
    const seq = ++partnerFetchSeq;
    const numericTc = tcId ? Number(tcId) : 0;
    const reconcileSlots = (validIds) => {
      for (const slot of form.day_time_slots || []) {
        if (slot.teacher_id && !validIds.has(String(slot.teacher_id))) slot.teacher_id = null;
      }
    };
    if (!numericTc || numericTc === Number(props.branchId) || !studentId) {
      partnerTeachers.value = [];
      partnerRooms.value = [];
      partnerPickersLoading.value = false;
      if (prevTcId && !numericTc) {
        const homeTeachers = new Set((props.teachers || []).map((t) => String(t.id)));
        if (form.room_id && !(props.rooms || []).some((r) => Number(r.id) === Number(form.room_id))) form.room_id = '';
        if (form.teacher_id && !homeTeachers.has(String(form.teacher_id))) form.teacher_id = '';
        reconcileSlots(homeTeachers);
      }
      return;
    }
    partnerPickersLoading.value = true;
    try {
      const token = JSON.parse(localStorage.getItem('alltrue_session') || 'null')?.access_token;
      if (!token || seq !== partnerFetchSeq) {
        if (seq === partnerFetchSeq) { partnerTeachers.value = []; partnerRooms.value = []; }
        return;
      }
      const qs = `teaching_campus_id=${numericTc}&student_id=${Number(studentId)}`;
      const headers = { Authorization: `Bearer ${token}`, Accept: 'application/json' };
      const [tRes, rRes] = await Promise.all([
        trackedFetch(`/api/v1/teachers?${qs}`, { credentials: 'include', headers }),
        trackedFetch(`/api/v1/rooms?${qs}`, { credentials: 'include', headers }),
      ]);
      if (seq !== partnerFetchSeq) return;
      const tList = tRes.ok ? await tRes.json().catch(() => []) : [];
      const rList = rRes.ok ? await rRes.json().catch(() => []) : [];
      partnerTeachers.value = (Array.isArray(tList) ? tList : []).map((t) => ({
        id: t.id, name: t.name || t.username || `老師#${t.id}`, branch_ids: [numericTc],
      }));
      partnerRooms.value = Array.isArray(rList) ? rList : [];
      if (rRes.ok && form.room_id && !partnerRooms.value.some((r) => Number(r.id) === Number(form.room_id))) form.room_id = '';
      if (tRes.ok) {
        const partnerIds = new Set(partnerTeachers.value.map((t) => String(t.id)));
        if (form.teacher_id && !partnerIds.has(String(form.teacher_id))) form.teacher_id = '';
        reconcileSlots(partnerIds);
      }
    } catch {
      if (seq === partnerFetchSeq) { partnerTeachers.value = []; partnerRooms.value = []; }
    } finally {
      if (seq === partnerFetchSeq) partnerPickersLoading.value = false;
    }
  }
);

const teacherOptions = computed(() => (
  activeTeachers.value.map((teacher) => {
    const id = Number(teacher?.id ?? 0);
    const label = String(
      teacher?.name
      || teacher?.Name
      || teacher?.T_Name
      || teacher?.username
      || teacher?.LoginName
      || `老師#${id || ''}`
    ).trim();
    const branchSummary = teacherBranchSummary(teacher);
    return { value: id, label: branchSummary ? `${label} · ${branchSummary}` : label };
  }).filter((teacher) => Number.isFinite(teacher.value) && teacher.value > 0 && teacher.label)
));

watch(() => props.teachers, (teachers) => {
  const available = new Set((teachers || []).map((teacher) => String(teacher.id)));
  if (!form.teaching_campus_id) {
    if (form.teacher_id && !available.has(String(form.teacher_id))) form.teacher_id = '';
    for (const slot of form.day_time_slots || []) {
      if (slot.teacher_id && !available.has(String(slot.teacher_id))) slot.teacher_id = null;
    }
  }
  for (const subject of pkgForm.subjects || []) {
    if (subject.teacher_id && !available.has(String(subject.teacher_id))) subject.teacher_id = '';
  }
});

function teacherBranchIds(teacher) {
  const ids = Array.isArray(teacher?.branch_ids)
    ? teacher.branch_ids.map((id) => Number(id)).filter((id) => Number.isFinite(id) && id > 0)
    : [];
  const primary = Number(teacher?.branch_id || 0);
  return [...new Set([...ids, ...(primary > 0 ? [primary] : [])])];
}

function teacherBranchSummary(teacher) {
  return teacherBranchIds(teacher).map((id) => getBranchName(id)).join('、');
}

const selectedTeacher = computed(() => {
  const tid = Number(form.teacher_id);
  return tid > 0 ? activeTeachers.value.find((t) => Number(t.id) === tid) : null;
});

// Keep the existing exposed summary for integrations/tests; the shared planner
// renders the same branch context next to its availability query.
const selectedTeacherBranchSummary = computed(() => {
  const summary = teacherBranchSummary(selectedTeacher.value);
  return summary ? `可服務：${summary}` : '分校資料待確認';
});

const selectedStudent = computed(() => {
  const sid = Number(form.student_id);
  return sid > 0 ? (props.students || []).find((s) => Number(s.id) === sid) : null;
});

const scopeWarning = computed(() => {
  const teacher = selectedTeacher.value;
  if (!teacher) return null;
  const studentGrade = selectedStudent.value?.grade || selectedStudent.value?.ClassID || null;
  const subs = new Set();
  for (const slot of form.day_time_slots || []) {
    subs.add(String(slot?.subject || form.subject || '').trim() || String(form.subject));
  }
  if (subs.size === 0) subs.add(String(form.subject || ''));
  const parts = [];
  for (const subj of subs) {
    if (!subj) continue;
    const w = checkTeacherScope(teacher, subj, studentGrade, subjectOptions.value);
    if (w) parts.push(`${subj}: ${w}`);
  }
  return parts.length ? parts.join('；') : null;
});

const apiScopeWarning = ref('');

const safePlannedSessions = computed(() => (
  form.payment_type === 'monthly'
    ? Math.max(1, Number(form.monthly_sessions) || 1)
    : Math.max(1, Number(form.total_classes) || 1)
));
const selectedDays = computed(() => (
  [...new Set((form.days_of_week || []).map((d) => Number(d)).filter((d) => d >= 1 && d <= 7))].sort((a, b) => a - b)
));

function applyCoordinationCandidate(candidate) {
  if (!candidate) return;
  const [startHour, startMinute] = candidate.start_time.split(':').map(Number);
  const [endHour, endMinute] = candidate.end_time.split(':').map(Number);
  const candidateDurationHours = ((endHour * 60 + endMinute) - (startHour * 60 + startMinute)) / 60;
  form.days_of_week = [Number(candidate.weekday)];
  form.day_time_slots = [{
    day: Number(candidate.weekday),
    start_time: candidate.start_time,
    duration_hours: candidateDurationHours > 0 ? candidateDurationHours : form.duration_hours,
    subject: String(form.subject || ''),
  }];
  form.start_time = candidate.start_time;
  currentMonth.value = parseYmdToMonthDate(candidate.date) || currentMonth.value;
}

// ── RFC 非標準時長扣堂 ────────────────────────────────────────────────────────
// 只在堂數制、非課程包時提供。未開啟時，以下全部不影響原有流程。
const canUseActualDuration = computed(() => (
  perfFlags.ACTUAL_DURATION_DEDUCTION_ENABLED
  && !packageMode.value
  && form.payment_type === 'session'
));
const isActualDuration = computed(() => (
  canUseActualDuration.value && form.deduction_basis === 'actual_duration'
));
/** 這門課自己的標準一堂時長。沒有全公司統一值。 */
const courseStandardLessonMinutes = computed(() => {
  const n = Number(form.standard_lesson_minutes);
  return Number.isFinite(n) && n >= 30 && n <= 480 ? Math.round(n) : null;
});
/**
 * 要排幾次課。
 * fixed_session：仍然等於購買堂數（維持原有規則，一個字都沒改）。
 * actual_duration：由使用者另外指定，與購買的標準單位數脫鉤（D6）。
 */
const occurrenceTarget = computed(() => {
  if (!isActualDuration.value) return safePlannedSessions.value;
  return Math.max(1, Number(form.planned_occurrences) || 1);
});
/** 每個星期幾的時段列表（依開始時間排序），用於多堂／同日多時段 */
function orderedSlotsForWeekday(day) {
  const d = Number(day);
  if (d < 1 || d > 7) return [];
  const out = [];
  for (let i = 0; i < (form.day_time_slots || []).length; i += 1) {
    if (Number(form.day_time_slots[i]?.day || 0) === d) {
      const start = normalizeHalfHourTime(form.day_time_slots[i]?.start_time || '16:00');
      const durH = Number(form.day_time_slots[i]?.duration_hours || 0) || form.duration_hours;
      out.push({
        index: i,
        start_time: start,
        duration_hours: durH,
        duration_minutes: durationHoursToMinutes(durH),
        subject: String(form.day_time_slots[i]?.subject || form.subject || ''),
      });
    }
  }
  out.sort((a, b) => a.start_time.localeCompare(b.start_time));
  return out;
}

function sessionCountForWeekday(day) {
  const d = Number(day);
  if (d < 1 || d > 7 || !selectedDays.value.includes(d)) {
    return 0;
  }
  const n = orderedSlotsForWeekday(day).length;
  return n > 0 ? n : 1;
}

/** 與 submit session_plan 同源（schedulerSessionExpand） */
function schedulerExpandCtx() {
  return {
    dayTimeSlots: form.day_time_slots || [],
    defaultStartTime: form.start_time || '16:00',
    defaultSubject: String(form.subject || ''),
  };
}

function sessionCountForYmd(ymd) {
  return countSessionsOnYmd(ymd, schedulerExpandCtx());
}

function slotEndDateTimeFromParts(ymd, startTimeStr, durHours) {
  const durationMinutes = durationHoursToMinutes(durHours);
  if (durationMinutes < 30) return null;
  const [year, month, day] = String(ymd || '').split('-').map(Number);
  const normalizedStart = normalizeHalfHourTime(startTimeStr || '00:00');
  const [hour, minute] = normalizedStart.split(':').map(Number);
  if (!year || !month || !day || !Number.isFinite(hour) || !Number.isFinite(minute)) return null;
  const endAt = new Date(year, month - 1, day, hour, minute, 0, 0);
  endAt.setMinutes(endAt.getMinutes() + durationMinutes);
  return endAt;
}

/** 該日上課時段中最晚的下課時間（同日多時段用於「今天是否算已上完」） */
function getLatestSlotEndDateTime(ymd) {
  const dow = weekdayOneToSeven(new Date(`${ymd}T12:00:00`));
  const slots = orderedSlotsForWeekday(dow);
  let latest = null;
  for (const s of slots) {
    const endAt = slotEndDateTimeFromParts(ymd, s.start_time, s.duration_hours);
    if (endAt && (!latest || endAt > latest)) latest = endAt;
  }
  return latest;
}

const slotStartTimeByDay = computed(() => {
  const map = {};
  for (const day of selectedDays.value) {
    const slots = orderedSlotsForWeekday(day);
    if (slots[0]) map[day] = String(slots[0].start_time || '').slice(0, 5);
  }
  return map;
});
const slotDurationByDay = computed(() => {
  const map = {};
  for (const day of selectedDays.value) {
    const slots = orderedSlotsForWeekday(day);
    if (slots[0]) map[day] = slots[0].duration_hours;
  }
  return map;
});
const hasPerDayDuration = computed(() => {
  if (isManual.value) return false; // manual is always priced per lesson
  const vals = (form.day_time_slots || []).map((s) => Number(s.duration_hours) || form.duration_hours);
  if (vals.length < 2) return false;
  return new Set(vals.map((v) => v.toFixed(1))).size > 1;
});
const plannedCountLabel = computed(() => (
  form.payment_type === 'monthly' ? '本月預排堂數' : '購買總堂數'
));
const isTutoring = computed(() => form.class_type === 'tutoring');
// #6126: 逐堂手動排課 sends no weekdays, slots or plan, so those controls are not shown.
const isManual = computed(() => form.scheduling_policy === 'manual_occurrence');
/** 排課次數的說法。actual_duration 時「次數」與「購買堂數」是兩個不同的數字。 */
const occurrenceCountLabel = computed(() => (
  isActualDuration.value ? '預計排課次數' : plannedCountLabel.value
));

// 費用試算（預估）：建課當下提示「每堂／每小時 + 預估總額」，防 rate_unit 單位混淆造成 ×2 錯帳。
// rate_unit 與送出 payload（hasPerDayDuration）同源，故預覽的計價方式必與實際入帳一致。
const previewPricePerSession = computed(() => Math.max(0, Number(form.price_per_session) || 0));
const previewRateUnit = computed(() => (hasPerDayDuration.value ? 'hour' : 'session'));
const previewSessions = computed(() => safePlannedSessions.value);
const previewAvgSlotMinutes = computed(() => {
  let mins = 0;
  let n = 0;
  for (const day of selectedDays.value) {
    for (const slot of orderedSlotsForWeekday(day)) {
      mins += slot.duration_minutes;
      n += 1;
    }
  }
  if (n === 0) return durationHoursToMinutes(Number(form.duration_hours) || 0);
  return mins / n;
});
const feeEstimate = computed(() => estimateCreateCharge({
  pricePerSession: previewPricePerSession.value,
  rateUnit: previewRateUnit.value,
  sessions: previewSessions.value,
  avgSessionMinutes: previewAvgSlotMinutes.value,
}));

const courseStartDateFarWarning = computed(() => {
  if (!form.course_start_date) return '';
  const startMs = new Date(`${form.course_start_date}T00:00:00`).getTime();
  const todayMs = new Date(getCurrentTodayYmd() + 'T00:00:00').getTime();
  const diffDays = Math.round((startMs - todayMs) / 86400000);
  if (diffDays > 180) return `開課日距今 ${diffDays} 天（約 ${Math.round(diffDays / 30)} 個月），請確認是否正確。`;
  return '';
});

watch(() => form.course_start_date, (val) => {
  if (!val) return;
  const monthDate = parseYmdToMonthDate(val);
  if (monthDate) {
    currentMonth.value = monthDate;
  }
});

const manualDates = computed(() => sortDates(form.confirmed_dates || []));
const manualDateSet = computed(() => new Set(manualDates.value));
const excludedDates = computed(() => sortDates(form.excluded_dates || []));
const excludedDateSet = computed(() => new Set(excludedDates.value));
const confirmedDates = computed(() => manualDates.value.filter((date) => isManualDateConfirmed(date)));
const manualScheduledDates = computed(() => manualDates.value.filter((date) => !isManualDateConfirmed(date)));

// Keep the meaning at selection time even if the director edits the start date afterwards.
const pickedForLater = new Set();
watch(manualDates, (dates, previous) => {
  for (const date of previous) if (!dates.includes(date)) pickedForLater.delete(date);
  for (const date of dates) {
    if (!previous.includes(date) && !isManualDateConfirmed(date)) pickedForLater.add(date);
  }
}, { flush: 'sync' });

const confirmedSessionCount = computed(() => (
  countSessionsForDates(confirmedDates.value, schedulerExpandCtx())
));
const manualFutureSessionCount = computed(() => (
  countSessionsForDates(manualScheduledDates.value, schedulerExpandCtx())
));

const manualSessionCount = computed(() => (
  countSessionsForDates(manualDates.value, schedulerExpandCtx())
));

// 若開課日為過去日、且落在合約星期，自動加入 confirmed_dates（視為補登已上課）。
// 背景：後端 EnrollmentService 拒絕 kind='future' 的過去日期，故過去開課日必須走 confirmed；
// 原本 futureSessionOccurrences 的 effectiveToday 會使用 max(開課日, 今天)，導致開課日為過去時第一堂被推遲到下一個合約星期。
// 見 docs/AI_REGRESSION_LESSONS.md 與 docs/MANUAL_SCHEDULE_DATE_SEMANTICS.md。
function maybeAutoAddCourseStartDate() {
  const ymd = String(form.course_start_date || '').slice(0, 10);
  if (!ymd) return;
  const todayYmd = getCurrentTodayYmd();
  if (ymd >= todayYmd) return;
  if (!selectedDays.value.length) return;
  const dow = weekdayOneToSeven(new Date(`${ymd}T12:00:00`));
  if (!selectedDays.value.includes(dow)) return;
  const current = Array.isArray(form.confirmed_dates) ? form.confirmed_dates : [];
  if (current.includes(ymd)) return;
  const addCount = sessionCountForYmd(ymd);
  if (manualSessionCount.value + addCount > safePlannedSessions.value) return;
  form.confirmed_dates = sortDates([ymd, ...current]);
}

watch(
  [() => form.course_start_date, () => selectedDays.value],
  () => maybeAutoAddCourseStartDate(),
  { immediate: true }
);

const pastCourseStartAutoAddHint = computed(() => {
  const ymd = String(form.course_start_date || '').slice(0, 10);
  if (!ymd) return '';
  const todayYmd = getCurrentTodayYmd();
  if (ymd >= todayYmd) return '';
  const dayNames = ['', '一', '二', '三', '四', '五', '六', '日'];
  if (!selectedDays.value.length) {
    return `開課日 ${ymd} 已過，請先勾選「固定上課星期」，再於下方日曆點選各已上課日期。`;
  }
  const dow = weekdayOneToSeven(new Date(`${ymd}T12:00:00`));
  if (!selectedDays.value.includes(dow)) {
    return `開課日 ${ymd}（週${dayNames[dow] || dow}）不在已勾選的固定上課星期內，請在下方日曆手動點選已上課日期，或調整「固定上課星期」。`;
  }
  if ((form.confirmed_dates || []).includes(ymd)) {
    return `開課日 ${ymd} 已過，已自動標記為已上課日期，請確認下方日曆是否正確。`;
  }
  return `開課日 ${ymd} 已過且本次無法自動加入（可能超出預排堂數），請在下方日曆手動調整。`;
});

const futureSessionOccurrences = computed(() => {
  if (form.payment_type === 'monthly') {
    return monthlySystemOccurrences.value;
  }

  // occurrenceTarget 對 fixed_session 就是 safePlannedSessions（行為不變）；
  // actual_duration 才會與購買的標準單位數分開。
  const remaining = occurrenceTarget.value - manualSessionCount.value;
  if (remaining <= 0) return [];

  const daySet = new Set((form.days_of_week || []).map((d) => Number(d)).filter((d) => d >= 1 && d <= 7));
  if (daySet.size === 0) return [];

  const todayYmd = getCurrentTodayYmd();
  const courseStart = form.course_start_date || '';
  const effectiveToday = (courseStart > todayYmd) ? courseStart : todayYmd;
  const manual = manualDates.value;
  const lastManual = manual.length > 0 ? manual[manual.length - 1] : null;
  const effectiveAnchor = (lastManual && lastManual >= effectiveToday) ? lastManual : effectiveToday;
  const targetMonthYm = form.payment_type === 'monthly' ? effectiveAnchor.slice(0, 7) : '';
  const selected = [];
  const seenDay = new Set(manual);
  const cursor = new Date(`${effectiveAnchor}T00:00:00`);
  let guard = 0;
  while (selected.length < remaining && guard < 3660) {
    guard += 1;
    const candidate = new Date(cursor);
    const ymd = toYmd(candidate);
    const dow = weekdayOneToSeven(candidate);
    const canUseDay = (!lastManual || ymd > lastManual)
      && daySet.has(dow)
      && ymd >= effectiveToday
      && (form.payment_type !== 'monthly' || ymd.slice(0, 7) === targetMonthYm)
      && !seenDay.has(ymd);
    if (canUseDay) {
      seenDay.add(ymd);
      const slots = orderedSlotsForWeekday(dow);
      const slotList = slots.length ? slots : [{
        start_time: normalizeHalfHourTime(form.start_time || '16:00'),
        duration_minutes: durationHoursToMinutes(form.duration_hours),
        subject: form.subject,
      }];
      for (const slot of slotList) {
        if (selected.length >= remaining) break;
        const entry = {
          ymd,
          start_time: slot.start_time,
          duration_minutes: slot.duration_minutes,
          subject: slot.subject || form.subject,
        };
        const slotObj = slot.index != null ? (form.day_time_slots[slot.index] || {}) : {};
        if (slotObj.teacher_id) entry.teacher_id = Number(slotObj.teacher_id);
        selected.push(entry);
      }
    }
    cursor.setDate(cursor.getDate() + 1);
  }
  return selected;
});

function buildSessionEntriesForDate(ymd, fallbackMinutes = durationHoursToMinutes(form.duration_hours)) {
  if (!ymd) return [];
  const dow = weekdayOneToSeven(new Date(`${ymd}T12:00:00`));
  const slots = orderedSlotsForWeekday(dow);
  const slotList = slots.length ? slots : [{
    start_time: normalizeHalfHourTime(form.start_time || '16:00'),
    duration_minutes: fallbackMinutes,
    subject: form.subject,
  }];
  return slotList.map((slot) => {
    const entry = {
      ymd,
      start_time: slot.start_time,
      duration_minutes: slot.duration_minutes,
      subject: slot.subject || form.subject,
    };
    const slotObj = slot.index != null ? (form.day_time_slots[slot.index] || {}) : {};
    if (slotObj.teacher_id) entry.teacher_id = Number(slotObj.teacher_id);
    return entry;
  });
}

const monthlySystemOccurrences = computed(() => {
  if (form.payment_type !== 'monthly') return [];
  const startStr = form.course_start_date || '';
  const endStr = form.end_date || '';
  const daySet = new Set((form.days_of_week || []).map((d) => Number(d)).filter((d) => d >= 1 && d <= 7));
  if (!startStr || !endStr || daySet.size === 0 || endStr < startStr) return [];

  const entries = [];
  const openingDow = weekdayOneToSeven(new Date(`${startStr}T12:00:00`));
  if (
    !daySet.has(openingDow)
    && !excludedDateSet.value.has(startStr)
    && !manualDateSet.value.has(startStr)
  ) {
    entries.push(...buildSessionEntriesForDate(startStr));
  }

  // The loop starts on the opening date itself: a fixed-weekday opening date is
  // the first lesson; a non-fixed opening date was added above and is skipped
  // here because its weekday is not in daySet.
  const cursor = new Date(`${startStr}T00:00:00`);
  const end = new Date(`${endStr}T00:00:00`);
  let guard = 0;
  while (cursor <= end && guard < 731) {
    guard += 1;
    const ymd = toYmd(cursor);
    const dow = weekdayOneToSeven(cursor);
    if (
      daySet.has(dow)
      && !excludedDateSet.value.has(ymd)
      && !manualDateSet.value.has(ymd)
    ) {
      entries.push(...buildSessionEntriesForDate(ymd));
    }
    cursor.setDate(cursor.getDate() + 1);
  }
  return entries;
});

const finalMonthlySessionPlan = computed(() => {
  if (form.payment_type !== 'monthly') return [];
  const manualEntries = manualDates.value.flatMap((ymd) => buildSessionEntriesForDate(ymd));
  return [...monthlySystemOccurrences.value, ...manualEntries]
    .sort((a, b) => {
      const dateCmp = a.ymd.localeCompare(b.ymd);
      if (dateCmp !== 0) return dateCmp;
      return a.start_time.localeCompare(b.start_time);
    });
});

/**
 * 依實際排課順序列出每一次的時長，供涵蓋預覽使用。
 * 與送出的 session_plan 同一份來源（手動已上課日期 + 系統預排），順序也一致，
 * 所以預覽算出的「第幾次會不夠扣」跟後端重算的結果會對得起來。
 */
const coverageOccurrences = computed(() => {
  if (!isActualDuration.value) return [];
  const manual = manualDates.value.flatMap((ymd) => buildSessionEntriesForDate(ymd));
  return [...manual, ...futureSessionOccurrences.value]
    .sort((a, b) => {
      const dateCmp = String(a.ymd).localeCompare(String(b.ymd));
      if (dateCmp !== 0) return dateCmp;
      return String(a.start_time).localeCompare(String(b.start_time));
    })
    .map((entry) => ({ duration_minutes: Number(entry.duration_minutes) || 0 }));
});

const durationCoverage = computed(() => {
  if (!isActualDuration.value) return null;
  return calculateCoverage({
    purchasedStandardUnits: safePlannedSessions.value,
    standardLessonMinutes: courseStandardLessonMinutes.value,
    occurrences: coverageOccurrences.value,
  });
});

/** 超額時必須明確勾選確認才能送出（D5）。後端會再驗一次，前端只是提早講清楚。 */
const needsOverageConfirmation = computed(() => Boolean(durationCoverage.value?.requiresOverageConfirmation));
const overageBlocksSubmit = computed(() => !isManual.value && needsOverageConfirmation.value && !form.overage_confirmed); // manual sends no plan
watch(overageBlocksSubmit, () => { if (!packageMode.value) formError.value = ''; });

/** 單次上課換算成「這門課的」幾堂，用來說明扣堂比例。 */
const perOccurrenceLessonEquivalents = computed(() => {
  const standard = courseStandardLessonMinutes.value;
  if (!standard) return [];
  const seen = new Map();
  for (const o of coverageOccurrences.value) {
    if (o.duration_minutes > 0 && !seen.has(o.duration_minutes)) {
      seen.set(o.duration_minutes, lessonEquivalent(o.duration_minutes, standard));
    }
  }
  return [...seen.entries()].map(([minutes, lessons]) => ({ minutes, lessons }));
});

const monthlyHasCalendarAdjustments = computed(() => (
  form.payment_type === 'monthly' && (manualDates.value.length > 0 || excludedDates.value.length > 0)
));

const plannedDisplayCount = computed(() => (
  form.payment_type === 'monthly' ? finalMonthlySessionPlan.value.length : safePlannedSessions.value
));

const futureUnscheduledSessionCount = computed(() => (
  manualFutureSessionCount.value + futureSessionOccurrences.value.length
));
const futureUnscheduledDayCount = computed(() => {
  const days = new Set(manualScheduledDates.value);
  for (const o of futureSessionOccurrences.value) {
    if (o?.ymd) days.add(o.ymd);
  }
  return days.size;
});

const futureSessionLines = computed(() => (
  futureSessionOccurrences.value.map((o) => `${o.ymd} ${o.start_time}`)
));

const monthlyAvailableTotal = computed(() => manualSessionCount.value + futureSessionOccurrences.value.length);
const monthlyCapacityHint = computed(() => {
  if (form.payment_type !== 'monthly') return '';
  if ((form.days_of_week || []).length === 0) return '';
  return `本月依目前星期設定最多可排 ${monthlyAvailableTotal.value} 堂（含手動指定）。`;
});
const monthlyCapacityWarning = computed(() => {
  if (form.payment_type !== 'monthly') return '';
  const requested = Number(safePlannedSessions.value || 0);
  if (requested <= 0) return '';
  if (requested <= monthlyAvailableTotal.value) return '';
  return `目前設定超出本月可排上限，請降低本月預排堂數或調整固定星期。`;
});

const monthLabel = computed(() => {
  const y = currentMonth.value.getFullYear();
  const m = String(currentMonth.value.getMonth() + 1).padStart(2, '0');
  return `${y}-${m}`;
});

watch(
  () => form.days_of_week,
  () => {
    syncDaySlotsFromSelection();
  },
  { deep: true, immediate: true }
);

watch(
  () => form.day_time_slots,
  (slots) => {
    if (Array.isArray(slots) && slots.length > 0 && slots[0]?.start_time) {
      form.start_time = normalizeHalfHourTime(slots[0].start_time);
    }
  },
  { deep: true }
);

/** 預設科目變更時：仍跟著舊預設的時段一併更新；已手動選成其他科目的時段不動 */
watch(
  () => form.subject,
  (newSub, oldSub) => {
    if (oldSub === undefined || oldSub === null || String(oldSub).trim() === '') {
      return;
    }
    if (String(newSub) === String(oldSub)) {
      return;
    }
    const slots = [...(form.day_time_slots || [])];
    if (slots.length === 0) {
      return;
    }
    let changed = false;
    const next = String(newSub);
    const prev = String(oldSub);
    for (let i = 0; i < slots.length; i += 1) {
      const s = slots[i];
      const cur = s?.subject;
      const curStr = cur != null && String(cur).trim() !== '' ? String(cur) : '';
      if (!curStr || curStr === prev) {
        slots[i] = { ...s, subject: next };
        changed = true;
      }
    }
    if (changed) {
      form.day_time_slots = slots;
    }
  }
);

watch(() => form.student_id, (val) => {
  if (val !== pkgForm.student_id) pkgForm.student_id = val;
});
watch(() => pkgForm.student_id, (val) => {
  if (val !== form.student_id) form.student_id = val;
});

const futureDateSet = computed(() => (
  new Set(futureSessionOccurrences.value.map((o) => o.ymd))
));

const manualConfirmedSet = computed(() => new Set(confirmedDates.value));
const manualFutureSet = computed(() => new Set(manualScheduledDates.value));

const calendarCells = computed(() => {
  const first = new Date(currentMonth.value.getFullYear(), currentMonth.value.getMonth(), 1);
  const firstWeekday = ((first.getDay() + 6) % 7); // Mon=0
  const start = new Date(first);
  start.setDate(first.getDate() - firstWeekday);
  const courseStart = form.course_start_date || '';

  const cells = [];
  for (let i = 0; i < 42; i += 1) {
    const d = new Date(start);
    d.setDate(start.getDate() + i);
    const ymd = toYmd(d);

    let status = '';
    if (manualConfirmedSet.value.has(ymd)) status = 'manual-confirmed';
    else if (manualFutureSet.value.has(ymd)) status = 'manual-future';
    else if (excludedDateSet.value.has(ymd)) status = 'excluded';
    else if (futureDateSet.value.has(ymd)) status = 'future';

    cells.push({
      key: ymd,
      ymd,
      day: d.getDate(),
      inMonth: d.getMonth() === currentMonth.value.getMonth(),
      status,
      isCourseStart: courseStart === ymd,
    });
  }
  return cells;
});

function calendarCellAriaLabel(cell) {
  if (!cell?.ymd) return '日期';
  const statusLabel = {
    'manual-confirmed': '補登已上',
    'manual-future': '手動預排',
    excluded: '排除不建立',
    future: '系統預排',
  }[cell.status] || '未選取';
  return `${cell.ymd}，${statusLabel}`;
}

onMounted(async () => {
  try {
    const opts = await fetchSubjectOptions({ branchId: props.branchId });
    if (opts.length > 0) subjectOptions.value = opts;
  } catch { /* keep defaults */ }
});

function toYmd(date) {
  const y = date.getFullYear();
  const m = String(date.getMonth() + 1).padStart(2, '0');
  const d = String(date.getDate()).padStart(2, '0');
  return `${y}-${m}-${d}`;
}

function getCurrentTodayYmd() {
  return toYmd(new Date());
}

function weekdayOneToSeven(date) {
  const jsDay = date.getDay();
  return jsDay === 0 ? 7 : jsDay;
}

function shiftMonth(delta) {
  const base = currentMonth.value;
  currentMonth.value = new Date(base.getFullYear(), base.getMonth() + delta, 1);
}

function sortDates(arr) {
  return [...new Set(arr)].sort((a, b) => a.localeCompare(b));
}

function buildHalfHourTimeOptions() {
  const slots = [];
  for (let hour = 0; hour < 24; hour += 1) {
    for (const minute of [0, 30]) {
      slots.push(`${String(hour).padStart(2, '0')}:${String(minute).padStart(2, '0')}`);
    }
  }
  return slots;
}

function durationHoursToMinutes(rawHours) {
  const hours = Number(rawHours);
  if (!Number.isFinite(hours) || hours <= 0) return 0;
  return Math.round(hours * 60);
}

function getSessionEndDateTime(ymd) {
  return getLatestSlotEndDateTime(ymd);
}

function computeSessionEndTime(startTimeRaw, durHours) {
  const normalizedStart = normalizeHalfHourTime(startTimeRaw || '00:00');
  const durationMinutes = durationHoursToMinutes(durHours != null ? durHours : form.duration_hours);
  if (durationMinutes < 30) return '--:--';
  const [hour, minute] = normalizedStart.split(':').map(Number);
  if (!Number.isFinite(hour) || !Number.isFinite(minute)) return '--:--';
  const endAt = new Date(2000, 0, 1, hour, minute, 0, 0);
  endAt.setMinutes(endAt.getMinutes() + durationMinutes);
  return `${String(endAt.getHours()).padStart(2, '0')}:${String(endAt.getMinutes()).padStart(2, '0')}`;
}

function syncDaySlotsFromSelection() {
  const grouped = new Map();
  for (const slot of (form.day_time_slots || [])) {
    const day = Number(slot?.day || 0);
    if (day < 1 || day > 7) continue;
    if (!grouped.has(day)) grouped.set(day, []);
    grouped.get(day).push({
      day,
      start_time: normalizeHalfHourTime(slot?.start_time || '16:00'),
      duration_hours: Number(slot?.duration_hours || 0) || form.duration_hours,
      subject: String(slot?.subject || form.subject || ''),
    });
  }

  const firstBucket = grouped.values().next().value || [];
  const firstSlot = firstBucket[0] || null;
  const baseTime = firstSlot
    ? normalizeHalfHourTime(firstSlot.start_time || '16:00')
    : normalizeHalfHourTime(form.start_time || '16:00');
  const baseDuration = Number(firstSlot?.duration_hours || 0) || form.duration_hours;

  const rebuilt = [];
  for (const day of selectedDays.value) {
    const slots = grouped.get(day);
    if (Array.isArray(slots) && slots.length > 0) {
      for (const slot of slots) {
        rebuilt.push({
          day,
          start_time: normalizeHalfHourTime(slot.start_time || baseTime),
          duration_hours: Number(slot.duration_hours || 0) || baseDuration,
          subject: String(slot.subject || form.subject || ''),
        });
      }
      continue;
    }
    rebuilt.push({
      day,
      start_time: baseTime,
      duration_hours: baseDuration,
      subject: String(form.subject || ''),
    });
  }
  form.day_time_slots = rebuilt;
}

function getSlotIndicesForDay(day) {
  const d = Number(day);
  if (d < 1 || d > 7) return [];
  const indices = [];
  for (let i = 0; i < (form.day_time_slots || []).length; i += 1) {
    if (Number(form.day_time_slots[i]?.day || 0) === d) indices.push(i);
  }
  return indices;
}

function updateSlot(index, nextTime) {
  const idx = Number(index);
  if (!Number.isInteger(idx) || idx < 0) return;
  const slots = [...(form.day_time_slots || [])];
  if (!slots[idx]) return;
  slots[idx] = { ...slots[idx], start_time: normalizeHalfHourTime(nextTime) };
  form.day_time_slots = slots;
}

function updateSlotDur(index, rawValue) {
  const idx = Number(index);
  if (!Number.isInteger(idx) || idx < 0) return;
  const slots = [...(form.day_time_slots || [])];
  if (!slots[idx]) return;
  const dur = Math.max(0.5, Math.round(Number(rawValue) * 2) / 2);
  slots[idx] = { ...slots[idx], duration_hours: dur };
  form.day_time_slots = slots;
}

function updateSlotSubject(index, nextSubject) {
  const idx = Number(index);
  if (!Number.isInteger(idx) || idx < 0) return;
  const slots = [...(form.day_time_slots || [])];
  if (!slots[idx]) return;
  slots[idx] = { ...slots[idx], subject: String(nextSubject || form.subject) };
  form.day_time_slots = slots;
}

function addSlotForDay(day) {
  const d = Number(day);
  if (d < 1 || d > 7) return;
  if (!selectedDays.value.includes(d)) return;
  const indices = getSlotIndicesForDay(d);
  const lastIdx = indices.length ? indices[indices.length - 1] : -1;
  const base = lastIdx >= 0 ? form.day_time_slots[lastIdx] : null;
  const slot = {
    day: d,
    start_time: normalizeHalfHourTime(base?.start_time || form.start_time || '16:00'),
    duration_hours: Number(base?.duration_hours || 0) || form.duration_hours,
    subject: String(base?.subject || form.subject || ''),
  };
  form.day_time_slots = [...(form.day_time_slots || []), slot];
}

// ── Per-slot teacher override ──
const slotTeacherPickerIdx = ref(null);

function teacherLabelById(id) {
  const t = teacherOptions.value.find((o) => o.value === Number(id));
  return t ? t.label : `老師#${id}`;
}

function openSlotTeacherPicker(idx) {
  slotTeacherPickerIdx.value = slotTeacherPickerIdx.value === idx ? null : idx;
}

function setSlotTeacher(idx, teacherId) {
  const slots = [...(form.day_time_slots || [])];
  if (!slots[idx]) return;
  slots[idx] = { ...slots[idx], teacher_id: Number(teacherId) || null };
  form.day_time_slots = slots;
  slotTeacherPickerIdx.value = null;
}

function clearSlotTeacher(idx) {
  const slots = [...(form.day_time_slots || [])];
  if (!slots[idx]) return;
  slots[idx] = { ...slots[idx], teacher_id: null };
  form.day_time_slots = slots;
}

function removeSlotAt(index) {
  const idx = Number(index);
  if (!Number.isInteger(idx) || idx < 0) return;
  const slots = [...(form.day_time_slots || [])];
  const target = slots[idx];
  if (!target) return;
  const sameDayCount = slots.filter((slot) => Number(slot?.day || 0) === Number(target.day || 0)).length;
  if (sameDayCount <= 1) return;
  slots.splice(idx, 1);
  form.day_time_slots = slots;
}

function isTodaySessionEnded() {
  const latestEnd = getLatestSlotEndDateTime(getCurrentTodayYmd());
  return Boolean(latestEnd && new Date() >= latestEnd);
}

function clearConfirmedDates() {
  form.confirmed_dates = [];
  form.excluded_dates = [];
}

function isManualDateConfirmed(ymd, now = new Date()) {
  const todayYmd = toYmd(now);
  // 產品規則（勿擅自改動）：手動點選「今天以前」＝已上完／補登；「今天」則依是否已過該日「最晚」下課時間（同日多時段）。
  // 詳見 docs/MANUAL_SCHEDULE_DATE_SEMANTICS.md
  if (ymd < todayYmd) return true;
  if (ymd > todayYmd) return false;
  const latestEnd = getLatestSlotEndDateTime(ymd);
  return Boolean(latestEnd && now >= latestEnd);
}

// For a non-fixed weekday EnrollmentService uses the payload's global duration.
function endedPlannedSlots(now, durationMinutes) {
  return manualDates.value.filter(date => pickedForLater.has(date) && date <= toYmd(now))
    .flatMap(date => buildSessionEntriesForDate(date, durationMinutes))
    .filter(slot => {
      const end = slotEndDateTimeFromParts(slot.ymd, slot.start_time, slot.duration_minutes / 60);
      return isManualDateConfirmed(slot.ymd, now) || (end && end <= now);
    })
    .map(slot => `${slot.ymd} ${slot.start_time}`).join('、');
}

// EnrollmentService pairs the end time with the start date. Midnight would
// otherwise be interpreted as the start of the same day and trigger backfill.
function crossesMidnight(slot) {
  const [hour, minute] = slot.start_time.split(':').map(Number);
  return hour * 60 + minute + slot.duration_minutes >= 24 * 60;
}

async function onDateClick(cell) {
  if (!cell?.ymd || pendingQuestion.value || submitting.value || packageMode.value) return;
  const ymd = cell.ymd;
  const todayYmd = getCurrentTodayYmd();
  if (form.payment_type !== 'monthly' && selectedDays.value.length > 0 && ymd >= todayYmd) {
    const dow = weekdayOneToSeven(new Date(`${ymd}T12:00:00`));
    if (!selectedDays.value.includes(dow)) {
      const names = ['', '一', '二', '三', '四', '五', '六', '日'];
      useToast().warning(`此日為週${names[dow] || dow}，不在已勾選的固定上課星期內；請只選固定排課日，或先調整「固定上課星期」。`);
      return;
    }
  }
  const courseStart = form.course_start_date || '';
  if (courseStart && ymd < courseStart && ymd >= todayYmd && !manualDateSet.value.has(ymd)) {
    const askedAt = dateRevision;
    const isCurrentPage = captureRequestScope();
    // The last class can end (or midnight can pass) while the question is open.
    // A choice about a future lesson cannot authorize a completed lesson.
    let asCompleted;
    do {
      asCompleted = isManualDateConfirmed(ymd);
      const accepted = await ask({
        checksDates: true,
        title: asCompleted ? '這天早於開課日，要當成已上過的課補登嗎？' : '要預排早於開課日的課嗎？',
        description: `${ymd} 早於開課日 ${courseStart}。` + (asCompleted
          ? '補登後會記為已上課。'
          : '建立時已下課的時段會補登，其餘預排。請先把開課日調到這天或更早。'),
        confirmLabel: asCompleted ? '補登這一天' : '預排這一天',
      });
      if (!accepted) return;
      await nextTick(); // Let a pending KeepAlive navigation deactivate this form first.
      if (askedAt !== dateRevision || !isCurrentPage()) return;
    } while (asCompleted !== isManualDateConfirmed(ymd));
  }
  if (form.payment_type === 'monthly') {
    const manual = new Set(manualDateSet.value);
    const excluded = new Set(excludedDateSet.value);
    if (manual.has(ymd)) {
      manual.delete(ymd);
      form.confirmed_dates = sortDates([...manual]);
      return;
    }
    if (excluded.has(ymd)) {
      excluded.delete(ymd);
      form.excluded_dates = sortDates([...excluded]);
      return;
    }
    if (futureDateSet.value.has(ymd)) {
      excluded.add(ymd);
      form.excluded_dates = sortDates([...excluded]);
      return;
    }
    manual.add(ymd);
    form.confirmed_dates = sortDates([...manual]);
    return;
  }
  const current = new Set(manualDateSet.value);
  if (current.has(ymd)) {
    current.delete(ymd);
    form.confirmed_dates = sortDates([...current]);
    return;
  }

  const addCount = sessionCountForYmd(ymd);
  if (manualSessionCount.value + addCount > occurrenceTarget.value) {
    useToast().warning(`手動指定不可超過${occurrenceCountLabel.value}（${occurrenceTarget.value} 次）；此日會佔 ${addCount} 次。`);
    return;
  }

  current.add(ymd);
  form.confirmed_dates = sortDates([...current]);
}

async function submitPackage() {
  if (!formActive || submitting.value || pendingQuestion.value) return;
  const branchId = Number(props.branchId || 0);
  beginSubmitAttempt();
  if (branchId <= 0) { refuse('請先選擇分校後再建立課程'); return; }
  if (stoppedByMissingRequired()) return;

  const isMonthly = pkgForm.payment_type === 'monthly';

  if (isMonthly) {
    if (pkgForm.subjects.length < 2) { refuse('多科月結方案至少需要 2 個科目'); return; }
    if (pkgRateError.value) { refuse(pkgRateError.value); return; }
    if (pkgSettlementDayError.value) { refuse(pkgSettlementDayError.value); return; }
  } else {
    if (!pkgForm.total_sessions || pkgForm.total_sessions < 1) { refuse('總堂數至少為 1'); return; }
    if (pkgForm.subjects.length < 2) { refuse('多科共用方案至少需要 2 個科目'); return; }
  }
  for (let i = 0; i < pkgForm.subjects.length; i++) {
    const s = pkgForm.subjects[i];
    if (!isMonthly && s.fixed_schedule && !s.days_of_week?.length) {
      showPkgToast(`第 ${i + 1} 科請勾選固定上課的星期，或改為逐堂排課。`, 'error');
      return;
    }
  }
  const subjectNames = pkgForm.subjects.map((s) => s.subject);
  const dupes = subjectNames.filter((v, i) => subjectNames.indexOf(v) !== i);
  if (dupes.length > 0) {
    const askedAt = pkgRevision;
    const isCurrentPage = captureRequestScope();
    if (!(await ask({
      title: '科目重複了，還是要建立嗎？',
      description: `「${[...new Set(dupes)].join('、')}」出現不只一次。`,
      confirmLabel: '繼續建立',
    }))) return;
    await nextTick();
    if (askedAt !== pkgRevision || !isCurrentPage() || submitting.value) return;
  }
  if (!isMonthly && pkgAllocatedSlotCount.value > pkgForm.total_sessions) {
    showPkgToast(`補登與逐堂預排堂數合計（${pkgAllocatedSlotCount.value}）超過總堂數（${pkgForm.total_sessions}）`, 'error');
    return;
  }

  const owner = storedPageOwner();
  const otherAccount = () => changedPageOwner(owner, storedPageOwner());
  const revision = pkgRevision;
  pkgConflict.value = null;
  submitting.value = true;
  try {
    const payload = {
      student_id: Number(pkgForm.student_id),
      branch_id: branchId,
      name: pkgForm.name.trim(),
      payment_type: isMonthly ? 'monthly' : 'session',
      class_type: pkgForm.class_type || 'one_on_one',
      paid_at: null, // collected in 帳務中心, not here (#6884 Q6)
      subjects: pkgForm.subjects.map((s) => ({
        subject_name: s.subject,
        teacher_id: Number(s.teacher_id),
        duration_hours: Number(s.duration_hours) || 2,
        start_date: [s.start_date, s.planned_dates?.[0]].filter(Boolean).sort()[0] || null, // a picked lesson may be earlier
        start_time: s.start_time || '16:00',
        confirmed_dates: (s.confirmed_dates || []).filter(Boolean),
        ...((isMonthly || s.fixed_schedule === true) && (s.days_of_week || []).length > 0
          ? { days_of_week: s.days_of_week.map(Number).filter((d) => d >= 1 && d <= 7) }
          : (!isMonthly && !s.fixed_schedule
            ? { scheduling_policy: 'manual_occurrence', planned_dates: (s.planned_dates || []).filter(Boolean).map((d) => ({ date: d, start_time: s.start_time || '16:00' })) }
            : {})
        ),
      })),
    };
    if (isMonthly) {
      payload.rate = Number(pkgForm.rate) || 0;
      payload.rate_unit = 'session';
      payload.settlement_day = Number(pkgForm.settlement_day);
      if (pkgForm.end_date) {
        payload.end_date = pkgForm.end_date;
      }
    } else {
      payload.total_sessions = Number(pkgForm.total_sessions);
      payload.rate = Number(pkgForm.rate) || 0;
      payload.rate_unit = 'session';
    }
    const offer = heldReview.value?.captureOffer();
    const result = await createMultiSubjectPackage(payload);
    if (otherAccount()) return;
    if (revision !== pkgRevision) {
      // The plan exists. Say so and reload the list, but keep the form: it is no longer the one that was sent.
      useToast().success('剛才送出的方案已建立，請勿重複建立。');
      props.reloadCourses?.();
      return;
    }
    const memberCount = result?.members?.length ?? pkgForm.subjects.length;
    if (isMonthly) {
      const scheduled = (result?.members_scheduled || []);
      const totalScheduled = scheduled.reduce((sum, m) => sum + (m.scheduled_count || 0), 0);
      const schedulePart = totalScheduled > 0 ? `，已預排 ${totalScheduled} 堂` : '';
      showPkgToast(`方案「${pkgForm.name}」已建立，每月 ${pkgForm.settlement_day} 日結算，按 $${Number(pkgForm.rate).toLocaleString('zh-TW')} 元/堂計費（含 ${memberCount} 科${schedulePart}）。`);
    } else {
      const planningMessage = result?.planning?.renewal_warning
        ? `\n⚠️ ${result.planning.renewal_message}`
        : '';
      showPkgToast(`方案「${pkgForm.name}」已建立，包含 ${memberCount} 個科目，共 ${pkgForm.total_sessions} 堂。${planningMessage}`);
    }
    completeCreation(result, offer);
  } catch (err) {
    if (otherAccount()) return;
    const stale = revision !== pkgRevision;
    if (err?.scheduleConflict) {
      if (stale) return;
      pkgConflict.value = { message: err.message, slot: err.scheduleConflict.slot };
      await revealFeedback();
      return;
    }
    const message = err?.message || '建立方案失敗，請稍後再試';
    // The form's own toast is gone with a closed form, and would read as an answer to the changed one.
    if (stale) useToast().error(message, { title: '剛才送出的方案沒有確認建立，請先查看方案清單' });
    else showPkgToast(message, 'error');
  } finally {
    submitting.value = false;
  }
}

async function submit() {
  if (!formActive || submitting.value || pendingQuestion.value) return;
  const branchId = Number(props.branchId || 0);
  beginSubmitAttempt();
  if (branchId <= 0) {
    refuse('請先選擇分校後再建立課程');
    return;
  }
  const todayYmd = getCurrentTodayYmd();
  if (stoppedByMissingRequired()) return;
  const effectiveCampusId = form.teaching_campus_id ? Number(form.teaching_campus_id) : branchId;
  const selectedTeacher = activeTeachers.value.find((teacher) => String(teacher.id) === String(form.teacher_id || ''));
  if (!selectedTeacher) {
    refuse('所選老師已無法指派，請重新選擇');
    return;
  }
  const branchIds = Array.isArray(selectedTeacher.branch_ids)
    ? selectedTeacher.branch_ids.map((id) => Number(id)).filter((id) => Number.isFinite(id) && id > 0)
    : [];
  const teacherBranch = Number(selectedTeacher.branch_id || 0);
  if (branchIds.length > 0 && !branchIds.includes(effectiveCampusId) && teacherBranch !== effectiveCampusId) {
    refuse('所選老師未綁定目前分校，請改選其他老師');
    return;
  }
  const activeSlots = isManual.value ? [] : (form.day_time_slots || []);
  const slotDurList = activeSlots.length
    ? activeSlots.map((s) => durationHoursToMinutes(Number(s.duration_hours) || form.duration_hours))
    : [durationHoursToMinutes(form.duration_hours)];
  const minSlotM = Math.min(...slotDurList);
  const maxSlotM = Math.max(...slotDurList);
  if (minSlotM < 30) {
    refuse('上課時長至少為 0.5 小時');
    return;
  }
  if (maxSlotM > 480) {
    refuse('上課時長不可超過 8 小時');
    return;
  }
  const durationMinutes = maxSlotM;
  const isCurrentPage = captureRequestScope();
  const ownerAtSubmit = ownerRevision;
  const ownsRequest = () => ownerAtSubmit === ownerRevision && isCurrentPage();

  if (isManual.value) {
    if (form.payment_type !== 'session') {
      refuse('逐堂手動排課目前只支援獨立堂數課程。');
      return;
    }
    const manualTotal = Number(form.total_classes || 0);
    if (!Number.isInteger(manualTotal) || manualTotal < 1) {
      refuse('請輸入至少 1 堂的購買堂數。');
      return;
    }
    submitting.value = true;
    const submittedRevision = dateRevision;
    try {
      const payload = {
        branch_id: branchId,
        student_id: Number(form.student_id),
        teacher_id: Number(form.teacher_id),
        subject: form.subject,
        class_type: form.class_type,
        ...trialTargetPayload(form),
        confirmed_dates: [],
        future_dates: [],
        session_plan: [],
        days_of_week: [],
        day_time_slots: [],
        start_time: normalizeHalfHourTime(form.start_time || '16:00'),
        duration_minutes: durationMinutes,
        rate_unit: 'session',
        ...(!isTutoring.value ? { price_per_session: Math.max(0, Number(form.price_per_session) || 0) } : {}),
        payment_type: 'session',
        scheduling_policy: 'manual_occurrence',
        total_classes: manualTotal,
        ...(form.teaching_campus_id ? { teaching_campus_id: Number(form.teaching_campus_id) } : {}),
        room_id: form.room_id ? Number(form.room_id) : null,
        memo: form.memo || null,
        ...(!isTutoring.value ? { paid_at: null } : {}), // collected in 帳務中心, not here (#6884 Q6)
        course_start_date: form.course_start_date || null,
        ...(form.end_date ? { end_date: form.end_date } : {}),
        mode: props.mode,
      };
      const offer = heldReview.value?.captureOffer();
      const result = await createUniversalClassSchedule(payload);
      if (!ownsRequest()) return;
      // in-app #382: the calendar has no course card, so it opens 新增下一堂 for this course itself.
      useToast().success(`課程已建立（共 ${manualTotal} 堂）`);
      completeCreation({ ...result, scheduling_policy: 'manual_occurrence' }, offer);
    } catch (err) {
      if (!ownsRequest() || submittedRevision !== dateRevision) return;
      if (err?.isDuplicateCourse) {
        emit('duplicate-course', {
          conflicts: err.conflicts,
          originalPayload: err.originalPayload,
          message: err.message,
        });
        return;
      }
      refuse(err?.message || '建立逐堂手動排課課程失敗');
    } finally {
      submitting.value = false;
    }
    return;
  }

  if (selectedDays.value.some(day => orderedSlotsForWeekday(day).some(crossesMidnight))
    || manualDates.value.some(date => buildSessionEntriesForDate(date, durationMinutes).some(crossesMidnight))) {
    refuse('下課時間跨日，可能誤扣堂數。請把上課時間或時長調整到當天結束。');
    return;
  }

  const monthlyHasPastGeneratedSessions = form.payment_type === 'monthly'
    && monthlySystemOccurrences.value.some((entry) => entry.ymd < todayYmd);
  const useMonthlyExplicitPlan = form.payment_type === 'monthly'
    && (monthlyHasCalendarAdjustments.value || monthlyHasPastGeneratedSessions);
  const useMonthlyRecurringPath = form.payment_type === 'monthly'
    && !useMonthlyExplicitPlan
    && form.end_date
    && (form.days_of_week || []).length > 0;

  if (form.payment_type === 'monthly' && form.end_date) {
    if (form.end_date < form.course_start_date) {
      refuse('結束日不可早於開課日');
      return;
    }
  }

  if (useMonthlyExplicitPlan) {
    if (finalMonthlySessionPlan.value.length <= 0) {
      refuse('月結日曆沒有任何要建立的堂次，請保留至少一個預排日期或手動加入日期');
      return;
    }
  } else if (useMonthlyRecurringPath) {
    const previewCount = countWeekdayOccurrences(
      form.course_start_date, form.end_date,
      (form.days_of_week || []).map(Number).filter((d) => d >= 1 && d <= 7)
    );
    if (previewCount === 0) {
      refuse('選擇的期間內沒有符合固定星期的上課日，請調整結束日或上課星期。');
      return;
    }
  }

  if (!useMonthlyRecurringPath && !useMonthlyExplicitPlan) {
    if (manualSessionCount.value > occurrenceTarget.value) {
      refuse(`手動指定堂數不可超過${occurrenceCountLabel.value}`);
      return;
    }
    if (form.payment_type === 'monthly') {
      const projectedFutureYmds = [...new Set(futureSessionOccurrences.value.map((o) => o.ymd))];
      const targetYm = toYmd(currentMonth.value).slice(0, 7);
      const allDates = sortDates([...manualDates.value, ...projectedFutureYmds]);
      const hasCrossMonth = allDates.some((date) => String(date).slice(0, 7) !== targetYm);
      if (hasCrossMonth) {
        refuse('月結課程僅能建立在同一月份，請調整手動日期或月份。');
        return;
      }
    }
  }

  if (!useMonthlyRecurringPath && !useMonthlyExplicitPlan) {
    const remainingSessions = occurrenceTarget.value - manualSessionCount.value;
    if (remainingSessions > 0 && (form.days_of_week || []).length === 0) {
      refuse(`尚有 ${remainingSessions} 堂未排。請設定固定上課星期讓系統自動推算未來日期；若上課日期不固定，也可以不勾選星期，改在下方日曆逐一點選每次上課日期，直到補滿為止。`);
      return;
    }
    if (selectedDays.value.length > 0) {
      const missing = selectedDays.value.find((day) => !slotStartTimeByDay.value[day]);
      if (missing) {
        refuse(`請設定週${weekdayLabelMap[missing]}的上課時間`);
        return;
      }
    }
    if (futureSessionOccurrences.value.some((o) => o.ymd < todayYmd)) {
      refuse('系統預排日期不可早於今天，請調整固定上課星期');
      return;
    }
    if ((manualSessionCount.value + futureSessionOccurrences.value.length) !== occurrenceTarget.value) {
      refuse(`系統無法補齊至${occurrenceCountLabel.value}，請調整固定上課星期或手動指定日期`);
      return;
    }
  }

  // D5：超出已購額度時，必須先確認才能建立。後端會用同一套規則再驗一次。
  if (overageBlocksSubmit.value) {
    refuse('目前排課時數超出已購額度，請先勾選下方的超額確認，再建立課程。');
    return;
  }
  if (isActualDuration.value && !courseStandardLessonMinutes.value) {
    refuse('依實際上課時長換算的課程，請先設定這門課的標準一堂時長（30–480 分鐘）。');
    return;
  }
  if (useMonthlyExplicitPlan && finalMonthlySessionPlan.value.some((o) => o.ymd < todayYmd && !isManualDateConfirmed(o.ymd))) {
    refuse('月結日曆含有過去但尚未標記為補登的日期，請重新點選該日期');
    return;
  }

  // A confirmation covers exactly the slots shown. Recheck if another class ends while asking.
  let decisionTime = new Date();
  let ended = endedPlannedSlots(decisionTime, durationMinutes);
  while (ended) {
    const askedAt = dateRevision;
    if (!(await ask({
      checksDates: true,
      title: '預排的時段已下課，要補登並建立課程嗎？',
      description: `${ended} 已下課，建立後會記為已上課，可能扣堂。`,
      confirmLabel: '補登並建立',
    }))) return;
    await nextTick();
    if (askedAt !== dateRevision || !ownsRequest()) return;
    decisionTime = new Date();
    const updated = endedPlannedSlots(decisionTime, durationMinutes);
    if (updated === ended) break;
    ended = updated;
  }

  // 摘要堂數與 session_plan 共用 expand（見 schedulerSessionExpand.js）
  let sessionPlan = expandManualDatesToSessionPlan(
    manualDates.value,
    (ymd) => isManualDateConfirmed(ymd, decisionTime),
    schedulerExpandCtx()
  );
  for (const fs of futureSessionOccurrences.value) {
    const fsEntry = {
      session_date: fs.ymd,
      start_time: fs.start_time,
      kind: 'future',
      subject: String(fs.subject || form.subject),
    };
    if (fs.teacher_id) fsEntry.teacher_id = Number(fs.teacher_id);
    sessionPlan.push(fsEntry);
  }
  sessionPlan.sort((a, b) => {
    const c = a.session_date.localeCompare(b.session_date);
    if (c !== 0) return c;
    return a.start_time.localeCompare(b.start_time);
  });
  if (useMonthlyExplicitPlan) {
    sessionPlan = finalMonthlySessionPlan.value.map((entry) => ({
      session_date: entry.ymd,
      start_time: entry.start_time,
      kind: isManualDateConfirmed(entry.ymd, decisionTime) ? 'confirmed' : 'future',
      subject: String(entry.subject || form.subject),
      ...(entry.teacher_id ? { teacher_id: Number(entry.teacher_id) } : {}),
    }));
  }

  submitting.value = true;
  const submittedRevision = dateRevision;
  try {
    const normalizedStartTime = normalizeHalfHourTime(form.start_time);
    const globalTeacherId = Number(form.teacher_id);
    const normalizedDaySlots = [];
    for (const day of selectedDays.value) {
      for (const slot of orderedSlotsForWeekday(day)) {
        const slotObj = form.day_time_slots[slot.index] || {};
        const slotTeacherId = slotObj.teacher_id ? Number(slotObj.teacher_id) : null;
        normalizedDaySlots.push({
          day,
          start_time: slot.start_time,
          duration_minutes: slot.duration_minutes,
          subject: String(slot.subject || form.subject),
          ...(slotTeacherId ? { teacher_id: slotTeacherId } : {}),
        });
      }
    }
    const hasMultiTeacher = normalizedDaySlots.some(
      (s) => s.teacher_id && s.teacher_id !== globalTeacherId
    );
    const useMonthlyRecurring = form.payment_type === 'monthly'
      && !useMonthlyExplicitPlan
      && form.end_date
      && (form.days_of_week || []).length > 0;
    const payload = {
      branch_id: branchId,
      student_id: Number(form.student_id),
      teacher_id: globalTeacherId,
      subject: form.subject,
      class_type: form.class_type,
      ...trialTargetPayload(form),
      confirmed_dates: [],
      future_dates: [],
      session_plan: useMonthlyRecurring ? [] : sessionPlan,
      days_of_week: [...(form.days_of_week || [])].map((d) => Number(d)).filter((d) => d >= 1 && d <= 7),
      day_time_slots: normalizedDaySlots,
      start_time: normalizedStartTime,
      duration_minutes: durationMinutes,
      rate_unit: hasPerDayDuration.value ? 'hour' : 'session',
      ...(!isTutoring.value ? { price_per_session: Math.max(0, Number(form.price_per_session) || 0) } : {}),
      payment_type: form.payment_type || 'session',
      scheduling_policy: form.scheduling_policy || 'auto_recurrence',
      settlement_day: form.payment_type === 'monthly' ? Number(form.settlement_day) || null : null,
      monthly_sessions: form.payment_type === 'monthly'
        ? (useMonthlyExplicitPlan ? sessionPlan.length : safePlannedSessions.value)
        : null,
      ...(form.teaching_campus_id ? { teaching_campus_id: Number(form.teaching_campus_id) } : {}),
      room_id: form.room_id ? Number(form.room_id) : null,
      memo: form.memo || null,
      ...(!isTutoring.value ? { paid_at: null } : {}), // collected in 帳務中心, not here (#6884 Q6)
      course_start_date: form.course_start_date || null,
      mode: props.mode,
      ...(hasMultiTeacher ? { allow_multi_teacher: true } : {}),
      ...((useMonthlyRecurringPath || (form.payment_type === 'monthly' && form.end_date)) ? { end_date: form.end_date } : {}),
    };

    if (form.payment_type === 'session') {
      payload.total_classes = safePlannedSessions.value;
    }

    // 只有明確選了「依實際上課時長換算」才送這三個欄位。
    // 沒選的課完全不帶，後端就走原本的 fixed_session 路徑（行為零變化）。
    if (isActualDuration.value) {
      payload.deduction_basis = 'actual_duration';
      payload.standard_lesson_minutes = courseStandardLessonMinutes.value;
      if (needsOverageConfirmation.value) {
        payload.overage_confirmed = true;
      }
    }

    const offer = heldReview.value?.captureOffer();
    const result = await createUniversalClassSchedule(payload);
    const createdConfirmed = Number(result?.created_confirmed_sessions ?? sessionPlan.filter((r) => r.kind === 'confirmed').length);
    const createdFuture = Number(result?.created_future_sessions ?? sessionPlan.filter((r) => r.kind === 'future').length);
    const total = createdConfirmed + createdFuture;
    const autoBackfilled = Number(result?.auto_backfilled_sessions ?? 0);
    const autoBackfillSuffix = autoBackfilled > 0
      ? `，其中 ${autoBackfilled} 堂因新增時已過下課時間，系統已自動補登核准`
      : '';
    let msg;
    if (useMonthlyRecurringPath) {
      const firstDate = result?.first_session_date || form.course_start_date || '';
      msg = `已排 ${total} 堂（首堂 ${firstDate}）`;
    } else {
      msg = `已建立 ${total} 堂課（已上課 ${createdConfirmed}、未來預排 ${createdFuture}）${autoBackfillSuffix}`;
    }
    if (result?.dual_teacher_warning) {
      msg += `\n\n⚠️ ${result.dual_teacher_warning}`;
    }
    if (result?.scope_warning) {
      msg += `\n\n⚠️ 學段提示：${result.scope_warning}`;
    }
    // #6126: a plain success is a toast; only a warning the director must read still stops the screen.
    const warned = Boolean(result?.dual_teacher_warning || result?.scope_warning);
    let needsRead = warned;
    while (ownsRequest()) {
      if (!formActive) {
        // Keep the completed request and the submit lock until this exact form returns.
        await new Promise(resolve => { resumeCreation = resolve; });
      } else if (needsRead) {
        const read = await ask({ title: '課程已建立，請看一下這個提醒', description: msg, confirmLabel: '知道了', cancelLabel: '關閉' });
        needsRead = read === null;
        await nextTick();
      } else {
        if (!warned) useToast().success(msg);
        completeCreation(result, offer);
        break;
      }
    }
  } catch (err) {
    if (!ownsRequest() || submittedRevision !== dateRevision) return;
    if (err?.isDuplicateCourse) {
      emit('duplicate-course', {
        conflicts: err.conflicts,
        originalPayload: err.originalPayload,
        message: err.message,
      });
      return;
    }
    refuse(err?.message || '排課失敗，請稍後再試');
  } finally {
    submitting.value = false;
  }
}
</script>

<style scoped>
.universal-scheduler-modal {
  width: min(1180px, 96vw);
  max-height: 94vh;
  overflow-y: auto;
  padding: 0;
  border-radius: 20px;
  background: var(--ds-canvas-soft);
  position: relative;
}

.scheduler-header {
  padding: 22px 24px 14px;
  border-bottom: 1px solid var(--ds-canvas-soft);
  background: var(--ds-canvas-soft);
}

.scheduler-subtitle {
  margin-top: 6px;
  color: var(--text-light);
  font-size: 13px;
}

.scheduler-layout {
  display: grid;
  grid-template-columns: minmax(0, 1.15fr) minmax(0, 1fr);
  gap: 16px;
  padding: 18px 20px;
  background: var(--ds-canvas-soft);
}

.panel-stack {
  display: flex;
  flex-direction: column;
  gap: 14px;
}

.scheduler-card {
  border: 1px solid var(--ds-canvas-soft);
  border-radius: 20px;
  padding: 16px;
  background: var(--ds-canvas);
  box-shadow: 0 1px 2px rgba(15, 23, 42, 0.08);
}

.scheduler-card h4 {
  margin-bottom: 12px;
  font-size: 14px;
  color: var(--text);
}

.scheduler-grid {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: 12px;
}

.form-group {
  display: flex;
  flex-direction: column;
  gap: 6px;
}

.form-group-full {
  grid-column: 1 / -1;
}

.field-note {
  font-size: 12px;
  color: var(--text-light);
}

.warning-text {
  color: var(--ds-warning);
  font-weight: 600;
}

.weekday-row {
  display: flex;
  gap: 8px;
  flex-wrap: wrap;
}

.weekday-chip {
  position: relative;
  display: inline-flex;
  align-items: center;
  justify-content: center;
  min-width: 58px;
  padding: 7px 11px;
  border-radius: 999px;
  border: 1px solid var(--ds-canvas-soft);
  background: var(--ds-canvas);
  cursor: pointer;
  text-align: center;
}

.weekday-chip.selected {
  background: var(--ds-canvas-soft);
  border-color: var(--ds-ink-mute);
}

.weekday-chip input[type='checkbox'] {
  position: absolute;
  width: 0;
  height: 0;
  opacity: 0;
  pointer-events: none;
}

.weekday-chip span {
  display: inline-block;
  white-space: nowrap;
  line-height: 1;
}

.weekday-slot-grid {
  margin-top: 12px;
  display: grid;
  gap: 8px;
}

.weekday-slot-row {
  display: grid;
  grid-template-columns: 56px minmax(120px, 170px) auto;
  gap: 8px;
  align-items: center;
}
.weekday-slot-row.per-day-row {
  grid-template-columns: 56px minmax(88px, 120px) minmax(88px, 130px) 70px auto minmax(28px, 32px);
  align-items: start;
}

/* Teacher override section — auto-flows to second row in the per-day grid */
.slot-teacher-wrap {
  grid-column: 2 / -1;
  display: flex;
  align-items: center;
  gap: 6px;
  padding-top: 2px;
}
.slot-teacher-badge {
  display: inline-flex;
  align-items: center;
  gap: 4px;
  background: var(--ds-canvas-soft);
  color: var(--ds-ink);
  border-radius: 6px;
  padding: 2px 8px;
  font-size: 12px;
  font-weight: 500;
}
.slot-teacher-clear {
  background: none;
  border: none;
  cursor: pointer;
  color: var(--ds-ink);
  font-size: 11px;
  padding: 0 2px;
  line-height: 1;
}
.slot-teacher-add-btn {
  background: none;
  border: 1px dashed var(--ds-ink-mute);
  border-radius: 6px;
  padding: 2px 8px;
  font-size: 12px;
  color: var(--ds-ink-mute);
  cursor: pointer;
  display: flex;
  align-items: center;
  gap: 3px;
}
.slot-teacher-add-btn:hover { border-color: var(--primary); color: var(--ds-primary-text); }
.slot-teacher-picker {
  grid-column: 2 / -1;
  display: flex;
  align-items: center;
  gap: 8px;
  padding-bottom: 4px;
}
.slot-teacher-cancel {
  background: none;
  border: 1px solid var(--ds-canvas-soft);
  border-radius: 6px;
  padding: 4px 10px;
  font-size: 12px;
  cursor: pointer;
  white-space: nowrap;
}
.slot-subject-select {
  min-width: 0;
  padding: 6px 8px;
  border: 1px solid var(--ds-canvas-soft);
  border-radius: 8px;
  font-size: 13px;
  background: var(--ds-canvas);
}
.per-day-dur {
  width: 70px;
  text-align: center;
  padding: 5px 4px;
  border: 1px solid var(--ds-canvas-soft);
  border-radius: 8px;
  font-size: 13px;
}

.weekday-slot-day {
  font-size: 12px;
  color: var(--text-light);
}

.calendar-card {
  padding-bottom: 12px;
}

.calendar-header {
  display: flex;
  align-items: center;
  justify-content: space-between;
  margin-bottom: 10px;
}

.calendar-weekdays {
  display: grid;
  grid-template-columns: repeat(7, 1fr);
  gap: 6px;
  text-align: center;
  font-size: 12px;
  color: var(--ds-ink-mute);
  margin-bottom: 6px;
}

.calendar-grid {
  display: grid;
  grid-template-columns: repeat(7, 1fr);
  gap: 6px;
}

.calendar-cell {
  border: 1px solid var(--ds-canvas-soft);
  background: var(--ds-canvas);
  border-radius: 10px;
  min-height: 44px;
  cursor: pointer;
  display: flex;
  flex-direction: column;
  align-items: center;
  justify-content: center;
  gap: 2px;
  font-size: 13px;
}

.calendar-cell small {
  font-size: 10px;
  font-weight: 600;
}

.calendar-cell.muted {
  opacity: 0.45;
}

.calendar-cell.confirmed {
  border-color: var(--ds-success);
  background: var(--ds-success-wash);
  color: var(--ds-success);
  font-weight: 700;
}

.calendar-cell.manual-future {
  border-color: var(--ds-ink-mute);
  background: var(--ds-canvas-soft);
  color: var(--ds-ink-mute);
  font-weight: 700;
}

.calendar-cell.future {
  border-color: var(--ds-ink-mute);
  background: var(--ds-canvas-soft);
  color: var(--ds-ink-mute);
  font-weight: 700;
}

.calendar-cell.excluded {
  border-color: var(--ds-warning);
  background: var(--ds-warning-wash);
  color: var(--ds-warning);
  font-weight: 700;
  text-decoration: line-through;
}

.calendar-cell.course-start-marker {
  box-shadow: inset 0 -3px 0 0 var(--ds-warning);
}

.cell-label {
  font-size: 9px;
  font-weight: 700;
  letter-spacing: 0.02em;
  line-height: 1;
}
.cell-label-confirmed { color: var(--ds-success); }
.cell-label-scheduled { color: var(--ds-ink-mute); }
.cell-label-auto { color: var(--ds-ink-mute); }
.cell-label-excluded { color: var(--ds-warning); }
.cell-flag {
  font-size: 8px;
  font-weight: 700;
  color: var(--ds-warning);
  background: var(--ds-warning-wash);
  border-radius: 3px;
  padding: 0 3px;
  line-height: 1.3;
}

.summary-row {
  display: grid;
  grid-template-columns: repeat(3, minmax(0, 1fr));
  gap: 8px;
  margin-bottom: 10px;
}

.summary-pill {
  border-radius: 10px;
  padding: 10px;
  border: 1px solid var(--ds-canvas-soft);
  background: var(--ds-canvas-soft);
}

.summary-pill .summary-label {
  font-size: 11px;
  color: var(--ds-ink-mute);
}

.summary-pill strong,
.summary-pill .summary-count {
  font-size: 15px;
  font-variant-numeric: tabular-nums;
  line-height: 1.25;
}

.summary-pill.confirmed {
  background: var(--ds-success-wash);
  border-color: var(--ds-success);
  color: var(--ds-success);
}

.summary-pill.future {
  background: var(--ds-canvas-soft);
  border-color: var(--ds-canvas-soft);
  color: var(--ds-ink-mute);
}

.duration-basis-options {
  display: flex;
  flex-wrap: wrap;
  gap: 12px;
}
.duration-basis-option {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  font-size: 13px;
  color: var(--ds-ink);
  cursor: pointer;
}

.coverage-preview {
  margin: 4px 0 12px;
  padding: 10px 12px;
  background: var(--ds-canvas-soft);
  border: 1px solid var(--ds-canvas-soft);
  border-radius: 8px;
}
.coverage-head {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 8px;
  flex-wrap: wrap;
}
.coverage-label {
  font-size: 12px;
  color: var(--ds-ink-mute);
}
.coverage-standard {
  font-size: 13px;
  padding: 2px 10px;
  border-radius: 999px;
  background: var(--ds-success-wash);
  color: var(--ds-success);
}
.coverage-lines {
  margin: 8px 0 0;
  padding-left: 18px;
  font-size: 13px;
  line-height: 1.6;
  color: var(--ds-ink);
  font-variant-numeric: tabular-nums;
}
.coverage-lines .coverage-shortfall {
  color: var(--ds-warning);
}
.coverage-lines .coverage-surplus {
  color: var(--ds-success);
}
.coverage-overage {
  display: flex;
  align-items: flex-start;
  gap: 8px;
  margin-top: 10px;
  padding: 8px 10px;
  border-radius: 8px;
  background: var(--ds-warning-wash);
  color: var(--ds-warning);
  font-size: 12px;
  line-height: 1.5;
  cursor: pointer;
}

/* Full width under the fee and count fields, so the amount is read next to what produced it. */
.scheduler-grid > .fee-estimate {
  grid-column: 1 / -1;
  margin: 0;
}
.fee-estimate {
  margin: 4px 0 12px;
  padding: 10px 12px;
  background: var(--ds-canvas-soft);
  border: 1px solid var(--ds-canvas-soft);
  border-radius: 8px;
}
.fee-estimate-head {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 8px;
}
.fee-estimate-label {
  font-size: 12px;
  color: var(--ds-ink-mute);
}
.fee-estimate-unit {
  font-size: 13px;
  padding: 2px 10px;
  border-radius: 999px;
}
.fee-estimate-unit.is-session {
  background: var(--ds-success-wash);
  color: var(--ds-success);
}
.fee-estimate-unit.is-hour {
  background: var(--ds-warning-wash);
  color: var(--ds-warning);
}
.fee-estimate-amount {
  margin-top: 6px;
  font-size: 14px;
  color: var(--ds-ink);
}
.fee-estimate-amount strong {
  font-size: 18px;
  color: var(--ds-ink-mute);
}
.fee-estimate-formula {
  margin-top: 2px;
  font-size: 12px;
  color: var(--ds-ink);
}

.legend-row {
  display: flex;
  flex-wrap: wrap;
  gap: 8px;
  margin-bottom: 8px;
}

.legend-chip {
  border-radius: 999px;
  padding: 5px 10px;
  font-size: 12px;
}

.legend-chip.confirmed {
  background: var(--ds-success-wash);
  color: var(--ds-success);
}

.legend-chip.manual-future {
  background: var(--ds-canvas-soft);
  color: var(--ds-ink-mute);
}

.legend-chip.future {
  background: var(--ds-canvas-soft);
  color: var(--ds-ink-mute);
}

.legend-chip.excluded {
  background: var(--ds-warning-wash);
  color: var(--ds-warning);
}

.hint-text {
  color: var(--text-light);
  font-size: 12px;
  line-height: 1.55;
}

.calendar-actions {
  margin-top: 10px;
}

.date-list {
  margin-top: 10px;
  padding: 10px;
  border-radius: 10px;
  border: 1px solid var(--ds-canvas-soft);
  font-size: 12px;
}

.date-list p {
  margin-bottom: 6px;
  font-weight: 700;
}

.date-list.confirmed {
  background: var(--ds-success-wash);
  border-color: var(--ds-success-wash);
}

.date-list.manual-future-list {
  background: var(--ds-canvas-soft);
  border-color: var(--ds-canvas-soft);
}

.date-list.future {
  background: var(--ds-canvas-soft);
  border-color: var(--ds-canvas-soft);
}

.date-list.excluded {
  background: var(--ds-warning-wash);
  border-color: var(--ds-warning-wash);
}

.pkg-conflict,
.usw-form-error {
  margin: 0 20px 12px;
  padding: 12px 16px;
  background: var(--ds-danger-wash);
  color: var(--ds-danger-text);
  border: 1px solid var(--ds-danger);
  border-radius: var(--ds-radius-lg);
  line-height: 1.6;
  overflow-wrap: anywhere;
}

.pkg-conflict-slot { font-variant-numeric: tabular-nums; }

.usw-submit-blocked {
  margin: 0 20px 12px;
  color: var(--ds-ink-secondary);
  text-align: right;
}

.form-group.field-has-error > label { color: var(--ds-danger-text); }
.form-group.field-has-error :is(input, select),
.field-has-error :deep(.ss-input),
.pkg-inline-select[aria-invalid="true"],
.pkg-inline-date[aria-invalid="true"] {
  border-color: var(--ds-danger);
}

.modal-actions {
  display: flex;
  justify-content: flex-end;
  gap: 8px;
  padding: 0 20px 18px;
}

@media (max-width: 980px) {
  .scheduler-layout {
    grid-template-columns: minmax(0, 1fr);
  }
}

@media (max-width: 520px) {
  .weekday-slot-row.per-day-row {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
  }

  .weekday-slot-row select { width: auto; min-width: 0; }
  .slot-teacher-picker { max-width: 100%; }
}

@media (max-width: 760px) {
  .scheduler-grid {
    grid-template-columns: 1fr;
  }

  .summary-row {
    grid-template-columns: 1fr;
  }
}

.scope-warning-banner {
  background: var(--ds-warning-wash);
  border: 1px solid var(--ds-warning);
  border-radius: 8px;
  padding: 10px 14px;
  font-size: 13px;
  color: var(--ds-warning);
  line-height: 1.5;
}

.usw-mode {
  display: inline-flex;
  gap: 4px;
  margin-top: 8px;
  padding: 4px;
  border-radius: var(--ds-radius-lg);
  background: var(--ds-canvas-soft);
}
.usw-mode button {
  min-height: var(--ds-control-height-touch);
  padding: 0 16px;
  border: 0;
  border-radius: var(--ds-radius-md);
  background: transparent;
  color: var(--ds-ink-secondary);
  font-size: var(--ds-font-size-sm);
  cursor: pointer;
}
.usw-mode button.active {
  background: var(--ds-canvas);
  color: var(--ds-ink);
  font-weight: 600;
}

.usw-more {
  margin-top: 12px;
  border-top: 1px solid var(--ds-border);
}
.usw-more summary {
  min-height: var(--ds-control-height-touch);
  line-height: var(--ds-control-height-touch);
  font-weight: 600;
  cursor: pointer;
}

.package-layout {
  grid-template-columns: minmax(0, 1.2fr) minmax(0, 0.8fr);
}

/* --- Subject cards --- */
.pkg-card {
  border: 1px solid var(--ds-canvas-soft);
  border-left: 4px solid var(--ds-primary, var(--ds-primary));
  border-radius: 10px;
  padding: 12px 14px;
  margin-bottom: 10px;
  background: var(--ds-canvas);
  cursor: pointer;
  transition: box-shadow .15s, border-color .15s;
}
.pkg-card:hover {
  box-shadow: 0 2px 8px rgba(0,0,0,.06);
}
.pkg-card-active {
  box-shadow: 0 2px 12px rgba(245,124,0,.12);
  border-color: var(--ds-primary, var(--ds-primary));
  background: var(--ds-primary-wash, var(--ds-primary-wash));
}
.pkg-card-header {
  display: flex;
  align-items: center;
  gap: 8px;
}
.pkg-card-dot {
  width: 10px;
  height: 10px;
  border-radius: 50%;
  flex-shrink: 0;
}
.pkg-card-fields {
  display: flex;
  flex-wrap: wrap;
  gap: 6px;
  flex: 1;
  align-items: center;
}
.pkg-inline-select {
  padding: 4px 8px;
  border-radius: 6px;
  border: 1px solid var(--ds-canvas-soft);
  font-size: 13px;
  max-width: 110px;
}
.pkg-inline-teacher {
  max-width: 140px;
  font-size: 13px;
}
.pkg-inline-dur {
  width: 52px;
  padding: 4px 6px;
  border-radius: 6px;
  border: 1px solid var(--ds-canvas-soft);
  font-size: 13px;
  text-align: center;
}
.pkg-inline-date {
  padding: 4px 6px;
  border-radius: 6px;
  border: 1px solid var(--ds-canvas-soft);
  font-size: 12px;
  max-width: 130px;
}
.pkg-remove-btn {
  width: 26px;
  height: 26px;
  border: 1px solid var(--ds-danger);
  border-radius: 8px;
  background: var(--ds-canvas);
  color: var(--ds-danger);
  cursor: pointer;
  font-size: 13px;
  display: flex;
  align-items: center;
  justify-content: center;
  flex-shrink: 0;
}
.pkg-remove-btn:hover {
  background: var(--ds-danger-wash);
}
.pkg-card-dates {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 6px;
  margin-top: 8px;
  min-height: 22px;
}
.pkg-card-count {
  font-size: 12px;
  font-weight: 600;
  color: var(--ds-ink);
  margin-right: 4px;
}
.pkg-date-chip {
  display: inline-flex;
  align-items: center;
  gap: 3px;
  padding: 2px 8px;
  background: var(--ds-canvas);
  border: 1px solid var(--ds-success);
  border-radius: 999px;
  font-size: 11px;
  font-weight: 500;
}
.pkg-date-chip button {
  border: none;
  background: none;
  color: var(--ds-danger);
  cursor: pointer;
  font-size: 11px;
  padding: 0 2px;
  line-height: 1;
  display: inline-grid;
  place-items: center;
}
.pkg-add-btn {
  margin-top: 8px;
  width: 100%;
  padding: 8px;
  border: 1px dashed var(--ds-canvas-soft);
  border-radius: 8px;
  background: transparent;
  color: var(--ds-ink-mute);
  font-size: 13px;
  cursor: pointer;
  transition: border-color .15s, color .15s;
}
.pkg-add-btn:hover {
  border-color: var(--ds-primary, var(--ds-primary));
  color: var(--ds-primary-text);
}

/* --- Package calendar --- */
.calendar-card { padding-bottom: 14px; }

.pkg-cal-active-label {
  text-align: center;
  font-size: 13px;
  color: var(--ds-ink);
  margin: 6px 0 2px;
}
.pkg-cal-tabs {
  display: flex;
  flex-wrap: wrap;
  gap: 6px;
  justify-content: center;
  margin: 8px 0 10px;
}
.pkg-cal-tab {
  padding: 3px 12px;
  border: 1.5px solid var(--ds-canvas-soft);
  border-radius: 999px;
  background: var(--ds-canvas);
  font-size: 12px;
  font-weight: 500;
  cursor: pointer;
  transition: all .15s;
}
.pkg-cal-tab.active {
  color: var(--ds-canvas) !important;
}
.pkg-cal-tab--ab {
  border-color: var(--ds-ink-mute);
  color: var(--ds-ink-secondary);
}
.pkg-cal-tab--ab.active {
  background: var(--ds-accent);
  border-color: var(--ds-accent);
}
.pkg-cal-mode-hint {
  font-weight: 400;
  color: var(--ds-ink-mute);
  font-size: var(--ds-font-size-xs);
}
.pkg-manual-schedule-row {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 8px;
  margin-top: 4px;
}
.pkg-quick-draft {
  background: var(--ds-canvas-soft);
  border: 1px solid var(--ds-border);
  border-radius: var(--ds-radius-lg);
  padding: 6px 8px;
  margin-bottom: 8px;
}
.pkg-quick-draft-row {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 6px;
}
.pkg-quick-date,
.pkg-quick-select,
.pkg-quick-count {
  min-width: 0;
  max-width: 100%;
  font-size: var(--ds-font-size-sm);
  padding: 3px 6px;
  border: 1px solid var(--ds-border);
  border-radius: var(--ds-radius-md);
  background: var(--ds-canvas);
}
.pkg-quick-count {
  width: 54px;
  text-align: center;
}
.pkg-cell-disabled {
  opacity: .35;
  cursor: default !important;
}
.pkg-cell-has-planned {
  border-color: var(--ds-accent);
}
.pkg-cell-dots {
  display: flex;
  gap: 2px;
  justify-content: center;
  margin-top: 2px;
}
.pkg-cell-dot {
  width: 6px;
  height: 6px;
  border-radius: 50%;
}
.pkg-cell-dot--past {
  background: transparent;
  border: 1.5px solid;
  box-sizing: border-box;
}

/* --- Package summary --- */
.pkg-summary-grid {
  display: grid;
  grid-template-columns: 1fr 1fr 1fr;
  gap: 8px;
  margin-bottom: 10px;
}
.pkg-summary-grid--4 {
  grid-template-columns: repeat(4, 1fr);
}
.pkg-summary-item {
  text-align: center;
  padding: 10px 6px;
  border-radius: 10px;
}
.pkg-summary-num {
  font-size: 22px;
  font-weight: 700;
  line-height: 1.2;
}
.pkg-summary-lbl {
  font-size: 11px;
  color: var(--ds-ink-mute);
  margin-top: 2px;
}
.pkg-summary-total {
  background: var(--ds-primary-wash, var(--ds-primary-wash));
  color: var(--ds-primary-text);
}
.pkg-summary-total .pkg-summary-num { color: var(--ds-primary-text); }
.pkg-summary-used {
  background: var(--ds-success-wash);
  color: var(--ds-success);
}
.pkg-summary-used .pkg-summary-num { color: var(--ds-success); }
.pkg-summary-remain {
  background: var(--ds-warning-wash);
  color: var(--ds-warning);
}
.pkg-summary-remain .pkg-summary-num { color: var(--ds-warning); }

.pkg-summary-meta {
  display: flex;
  gap: 12px;
  justify-content: center;
  font-size: 12px;
  color: var(--ds-ink-mute);
  margin-bottom: 8px;
}
.pkg-summary-meta span {
  padding: 2px 10px;
  background: var(--ds-canvas-soft);
  border-radius: 999px;
}

/* 計費方式切換 (堂數制 / 月結制) */
.pkg-billing-switch {
  display: grid;
  grid-template-columns: 1fr 1fr;
  gap: 12px;
  margin-bottom: 16px;
}
.pkg-billing-option {
  display: flex;
  flex-direction: column;
  align-items: flex-start;
  gap: 6px;
  padding: 14px 16px;
  border: 2px solid var(--ds-canvas-soft);
  border-radius: 10px;
  background: var(--ds-canvas-soft);
  cursor: pointer;
  transition: border-color 150ms ease, background-color 150ms ease, transform 120ms ease;
  text-align: left;
  font-family: inherit;
}
.pkg-billing-option:hover {
  border-color: var(--ds-canvas-soft);
  background: var(--ds-canvas-soft);
}
.pkg-billing-option.active {
  border-color: var(--ds-primary, var(--ds-primary));
  background: var(--ds-primary-wash, var(--ds-primary-wash));
  box-shadow: 0 0 0 3px rgba(245, 124, 0, 0.12);
}
.pkg-billing-title {
  font-size: 15px;
  font-weight: 600;
  color: var(--ds-ink);
}
.pkg-billing-tag {
  display: inline-block;
  padding: 2px 8px;
  border-radius: 999px;
  font-size: 11px;
  font-weight: 600;
}
.badge-blue { background: var(--ds-canvas-soft); color: var(--ds-ink-mute); }
.badge-gray { background: var(--ds-canvas-soft); color: var(--ds-ink); }

.pkg-billing-badge {
  display: inline-block;
  margin-left: 8px;
  padding: 2px 8px;
  border-radius: 999px;
  font-size: 11px;
  font-weight: 600;
  vertical-align: middle;
}

.warning-text { color: var(--ds-warning); }

/* 計費方式切換時欄位切換動畫 */
.pkg-fade-slide-enter-active,
.pkg-fade-slide-leave-active {
  transition: opacity 180ms ease, transform 180ms ease, max-height 200ms ease;
  overflow: hidden;
}
.pkg-fade-slide-enter-from {
  opacity: 0;
  transform: translateY(-4px);
  max-height: 0;
}
.pkg-fade-slide-enter-to {
  opacity: 1;
  transform: translateY(0);
  max-height: 200px;
}
.pkg-fade-slide-leave-from {
  opacity: 1;
  transform: translateY(0);
  max-height: 200px;
}
.pkg-fade-slide-leave-to {
  opacity: 0;
  transform: translateY(-4px);
  max-height: 0;
}

/* 送出中 spinner */
.btn-spinner {
  display: inline-block;
  font-size: 16px;
  vertical-align: middle;
  margin-right: 4px;
  animation: pkg-spin 1s linear infinite;
}
@keyframes pkg-spin {
  from { transform: rotate(0deg); }
  to   { transform: rotate(360deg); }
}

/* Toast（右上角，成功／錯誤） */
.pkg-toast {
  position: fixed;
  top: 24px;
  right: 24px;
  z-index: var(--ds-z-toast);
  display: inline-flex;
  align-items: center;
  gap: 8px;
  padding: 10px 14px;
  border-radius: 8px;
  font-size: 14px;
  font-weight: 500;
  box-shadow: 0 6px 18px rgba(15, 23, 42, 0.18);
  max-width: min(420px, calc(100% - 48px));
  overflow-wrap: anywhere;
  line-height: 1.5;
}
.pkg-toast .material-symbols-outlined { font-size: 20px; }
.pkg-toast--success { background: var(--ds-success-wash); color: var(--ds-success); }
.pkg-toast--error   { background: var(--ds-danger-wash); color: var(--ds-danger-text); }
.pkg-toast-enter-active,
.pkg-toast-leave-active { transition: opacity 200ms ease, transform 200ms ease; }
.pkg-toast-enter-from,
.pkg-toast-leave-to { opacity: 0; transform: translateY(-8px); }
.pkg-toast-enter-to,
.pkg-toast-leave-from { opacity: 1; transform: translateY(0); }

/* ── Monthly recurring preview card ── */
.monthly-preview-card {
  background: var(--ds-canvas-soft);
  border-radius: 10px;
  padding: 14px 16px;
  min-height: 48px;
  display: flex;
  align-items: center;
}
.monthly-preview-card.preview-empty {
  color: var(--ds-ink-mute);
}
.monthly-preview-text {
  margin: 0;
  font-size: 15px;
  color: var(--ds-ink);
  line-height: 1.5;
}
.preview-empty .monthly-preview-text {
  color: var(--ds-ink-mute);
}

/* ── Quick-select chips ── */
.monthly-quick-chips {
  display: flex;
  gap: 6px;
  margin-top: 6px;
  flex-wrap: wrap;
}
.quick-chip {
  padding: 4px 12px;
  border: 1px solid var(--ds-canvas-soft);
  border-radius: 16px;
  background: var(--ds-canvas-soft);
  font-size: 13px;
  color: var(--ds-ink);
  cursor: pointer;
  transition: background 150ms, color 150ms, border-color 150ms;
}
.quick-chip:hover {
  background: var(--primary, var(--ds-ink-mute));
  color: var(--ds-canvas);
  border-color: var(--primary, var(--ds-ink-mute));
}

/* ── Package monthly: per-subject weekday row ── */
.pkg-card-schedule {
  display: flex;
  align-items: center;
  gap: 8px;
  padding: 6px 0;
  flex-wrap: wrap;
}
.pkg-card-schedule > .field-note {
  flex-basis: 100%;
}
.pkg-fixed-schedule-fields {
  display: inline-flex;
  align-items: center;
  gap: 8px;
  flex-wrap: wrap;
}
.pkg-weekday-row {
  display: flex;
  gap: 4px;
  flex-wrap: wrap;
}
.weekday-chip-sm {
  min-width: 28px;
  min-height: 28px;
  font-size: 12px;
  padding: 2px 4px;
}
.pkg-inline-time {
  min-width: 80px;
  font-size: 13px;
  border-radius: 6px;
  border: 1px solid var(--ds-canvas-soft);
  padding: 2px 6px;
}

@media (max-width: 760px) {
  .package-layout {
    grid-template-columns: minmax(0, 1fr);
  }
  .pkg-card-fields {
    flex-direction: column;
    align-items: stretch;
  }
  .pkg-inline-select,
  .pkg-inline-teacher,
  .pkg-inline-dur,
  .pkg-inline-date {
    max-width: 100%;
    width: 100%;
  }
  .pkg-billing-switch {
    grid-template-columns: 1fr;
  }
  .pkg-quick-date,
  .pkg-quick-select,
  .pkg-quick-count,
  .pkg-manual-schedule-row .pkg-inline-time {
    min-height: var(--ds-control-height-touch);
    font-size: var(--ds-font-size-lg);
  }
  .pkg-quick-draft-row button,
  .pkg-cal-tab,
  .pkg-date-chip button {
    min-height: var(--ds-control-height-touch);
  }
  .pkg-date-chip button {
    min-width: var(--ds-control-height-touch);
  }
}

@media (max-width: 480px) {
  .monthly-quick-chips {
    flex-wrap: wrap;
  }
  .quick-chip {
    flex: 0 0 auto;
  }
}
</style>
