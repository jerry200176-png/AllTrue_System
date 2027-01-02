<template>
  <main v-if="retiredTab" class="loading-screen tw:px-5 tw:text-center" role="alert">
    <h1 class="tw:m-0 tw:text-tpl-list tw:font-semibold tw:text-foreground">登入狀態已變更</h1>
    <p class="tw:m-0 tw:max-w-sm tw:text-tpl-body tw:text-foreground">另一個分頁已登出或切換身分。<br>若剛送出操作，請先回原分校核對結果。</p>
    <a href="/" :class="buttonVariants({ class: 'tw:min-h-12 tw:text-tpl-body tw:no-underline' })">重新開啟教務系統</a>
  </main>
  <template v-else>
  <!-- Update available banner -->
  <Transition name="update-banner">
    <div v-if="updateAvailable && !updateDismissed" class="update-banner" role="alert">
      <span class="material-symbols-outlined update-banner-icon">system_update</span>
      <span class="update-banner-text">系統已更新，請重新整理頁面以取得最新版本</span>
      <button class="update-banner-btn" @click="reloadForUpdate">重新整理</button>
      <button class="update-banner-close" @click="dismissUpdate" title="稍後再說">&times;</button>
    </div>
  </Transition>

  <!-- Standalone parent portal (accessible without login via #/parent or ?parent=1) -->
  <ParentBindPage v-if="isStandaloneBind" />

  <div v-else-if="isStandaloneAdmission" class="standalone-admission-shell">
    <AdmissionInquiriesPage :standalone="true" :branch-id="publicAdmissionBranchId" />
  </div>

  <div v-else-if="isTrueFitEntryRequested" class="standalone-truefit-shell">
    <div v-if="!isTrueFitCompileEnabled()" class="standalone-truefit-disabled">
      <h1>TrueFit</h1>
      <p>TrueFit 尚未在此環境啟用。請聯絡主任或工程團隊確認功能旗標。</p>
      <button type="button" class="standalone-truefit-link" @click="returnFromTrueFitEntry">返回教務系統</button>
    </div>
    <div v-else-if="loading || showBootSpinner" class="loading-screen" role="status" aria-busy="true" aria-label="載入中">
      <template v-if="showBootSpinner">
        <div class="spinner"></div>
        <span>載入 TrueFit…</span>
      </template>
    </div>
    <Login v-else-if="!session" @login-success="handleLoginSuccess" />
    <div v-else-if="role !== 'teacher'" class="standalone-truefit-disabled">
      <h1>TrueFit</h1>
      <p>TrueFit 是教師備課工作台，目前僅開放老師帳號使用。</p>
      <button type="button" class="standalone-truefit-link" @click="returnFromTrueFitEntry">返回教務系統</button>
    </div>
    <div v-else-if="!isStandaloneTrueFit" class="standalone-truefit-disabled">
      <h1>TrueFit</h1>
      <p>您目前所屬分校尚未開放 TrueFit 試點。</p>
      <button type="button" class="standalone-truefit-link" @click="returnFromTrueFitEntry">返回教務系統</button>
    </div>
    <TrueFitApp
      v-else
      :token="session.access_token"
      :branch-id="currentBranch"
    />
  </div>

  <div v-else-if="isStandaloneParent" class="standalone-parent-shell" :inert="guideTour.isOpen.value">
    <button
      ref="parentGuideTrigger"
      class="global-guide-btn"
      type="button"
      title="開啟本頁導覽"
      aria-label="開啟本頁導覽"
      :class="{ 'is-dragging': guideFabDragging }"
      :style="guideFabStyle"
      @pointerdown="onGuideFabPointerDown"
      @pointermove="onGuideFabPointerMove"
      @pointerup="onGuideFabPointerUp"
      @pointercancel="onGuideFabPointerUp"
      @click="onGuideFabClick"
    >?</button>
    <ParentPortal :standalone="true" />
  </div>

  <div v-else-if="loading || showBootSpinner" class="loading-screen" role="status" aria-busy="true" aria-label="載入中">
    <template v-if="showBootSpinner">
      <div class="spinner"></div>
      <span>載入中…</span>
    </template>
  </div>

  <Login v-else-if="!session" @login-success="handleLoginSuccess" />

  <div v-else class="app-layout" :class="{ 'sidebar-is-collapsed': sidebarCollapsed }">
    <!-- Sidebar -->
    <aside class="sidebar" :class="{ collapsed: sidebarCollapsed }">
      <div class="sidebar-brand">
        <div class="brand-logo-container">
          <img :src="logoUrl" alt="全真一對一 Logo" class="brand-logo" @error="$event.target.style.display = 'none'" />
        </div>
        <div class="brand-text" v-show="!sidebarCollapsed">
          <h1>全真一對一</h1>
          <div class="brand-sub">教務管理系統</div>
        </div>
      </div>
      <button
        type="button"
        class="sidebar-collapse-btn"
        @click="toggleSidebarCollapsed"
        :title="sidebarCollapsed ? '展開側欄' : '收起側欄'"
        :aria-label="sidebarCollapsed ? '展開側欄' : '收起側欄'"
        :aria-expanded="String(!sidebarCollapsed)"
      >
        <span class="material-symbols-outlined">{{ sidebarCollapsed ? 'chevron_right' : 'chevron_left' }}</span>
      </button>

      <nav class="sidebar-nav" data-guide="app-sidebar-nav">
        <template v-if="sidebarNavGroups.length > 0">
          <details
            v-for="group in sidebarPrimaryGroups"
            :key="group.key"
            class="nav-group"
            :open="isSidebarGroupOpen(group)"
            @toggle="onSidebarGroupToggle(group.key, $event)"
          >
            <summary
              class="nav-group-summary"
              v-show="!sidebarCollapsed"
              :aria-controls="`sidebar-group-${group.key}`"
              :aria-expanded="String(isSidebarGroupOpen(group))"
            >
              <span class="nav-group-title">{{ group.title.replace(/^[A-Z]\s*組：\s*/i, '') }}</span>
              <span class="nav-group-chevron">▾</span>
            </summary>
            <div :id="`sidebar-group-${group.key}`" class="nav-group-list">
              <button
                v-for="item in group.items"
                :key="item.page"
                type="button"
                @click="setActivePage(item.page)"
                :class="{ active: isNavItemActive(item) }"
                :disabled="isNavItemDisabled(item.page)"
                :title="sidebarCollapsed ? item.label : ''"
                :aria-label="sidebarCollapsed ? item.label : undefined"
                :aria-current="isNavItemActive(item) ? 'page' : undefined"
              >
                <span class="material-symbols-outlined nav-icon" aria-hidden="true">{{ item.icon }}</span>
                <span class="nav-label" v-show="!sidebarCollapsed">{{ item.label }}</span>
                <span
                  v-if="getItemBadgeCount(item) > 0"
                  :class="['nav-badge', { 'nav-badge-urgent': isItemBadgeUrgent(item) }]"
                  v-show="!sidebarCollapsed"
                >{{ getItemBadgeCount(item) > 99 ? '99+' : getItemBadgeCount(item) }}</span>
              </button>
            </div>
          </details>
          <button
            type="button"
            class="sidebar-more-trigger"
            id="sidebar-more-trigger"
            :class="{ active: activeInSidebarMore || showSidebarMore }"
            :aria-expanded="String(showSidebarMore)"
            aria-controls="sidebar-more-panel"
            :aria-label="sidebarMoreTriggerInfo.label === '搜尋' ? '搜尋' : (sidebarCollapsed ? '開啟更多功能' : undefined)"
            @click="toggleSidebarMore"
          >
            <span class="material-symbols-outlined nav-icon" aria-hidden="true">{{ sidebarMoreTriggerInfo.icon }}</span>
            <span class="nav-label" v-show="!sidebarCollapsed">{{ sidebarMoreTriggerInfo.label }}</span>
            <span
              v-if="sidebarMoreBadgeCount > 0"
              class="nav-badge"
              v-show="!sidebarCollapsed"
            >{{ sidebarMoreBadgeCount > 99 ? '99+' : sidebarMoreBadgeCount }}</span>
            <span class="sidebar-more-trigger-chevron" v-show="!sidebarCollapsed" aria-hidden="true">›</span>
          </button>
        </template>
        <template v-else>
          <div class="nav-no-role-hint">無選單（身分未設定）</div>
        </template>
      </nav>

      <div class="sidebar-footer">
        <!-- 使用者名稱／身分已在右上角帳號選單顯示；側欄只留切換用的控制項。 -->
        <div
          v-if="showStaffModeSwitch"
          class="staff-mode-switch"
          data-guide="app-staff-mode-switch"
        >
          <div class="branch-switcher-label">工作身分</div>
          <div class="branch-buttons">
            <button
              type="button"
              class="branch-btn"
              :class="{ active: role === 'director' }"
              @click="switchStaffMode('director')"
            >主任</button>
            <button
              type="button"
              class="branch-btn"
              :class="{ active: role === 'teacher' }"
              @click="switchStaffMode('teacher')"
            >老師</button>
          </div>
        </div>
        <div
          v-if="sidebarBranchOptions.length > 1"
          class="branch-switcher"
          data-guide="app-branch-switcher"
          v-show="!sidebarCollapsed"
        >
          <label class="branch-switcher-label" for="sidebar-branch-select">目前分校</label>
          <select
            id="sidebar-branch-select"
            v-model="currentBranch"
            class="branch-select"
          >
            <option
              v-for="b in sidebarBranchOptions"
              :key="b.id"
              :value="b.id"
            >{{ b.name.split('(')[0].trim() }}</option>
          </select>
        </div>

      </div>
    </aside>

    <!-- Desktop low-frequency navigation: keep the daily workspace visible and reveal the rest on demand. -->
    <div
      v-if="showSidebarMore"
      class="sidebar-more-overlay"
      @click.self="closeSidebarMore()"
    >
      <section
        id="sidebar-more-panel"
        class="sidebar-more-panel"
        :style="{ '--sidebar-more-left': sidebarCollapsed ? '64px' : 'var(--sidebar-w)' }"
        role="dialog"
        aria-modal="false"
        aria-labelledby="sidebar-more-title"
        tabindex="-1"
        @keydown.esc.prevent="closeSidebarMore()"
      >
        <div class="sidebar-more-header">
          <div>
            <span class="sidebar-more-kicker">全域搜尋 · {{ globalSearchShortcutLabel }}</span>
            <h2 id="sidebar-more-title">{{ sidebarMoreTriggerInfo.label }}</h2>
          </div>
          <button
            type="button"
            class="sidebar-more-close"
            :aria-label="`關閉${sidebarMoreTriggerInfo.label}`"
            title="關閉"
            @click="closeSidebarMore()"
          >
            <span class="material-symbols-outlined" aria-hidden="true">close</span>
          </button>
        </div>
        <div class="sidebar-more-search">
          <span class="material-symbols-outlined sidebar-more-search-icon" aria-hidden="true">search</span>
          <input
            ref="sidebarMoreSearchInput"
            v-model="sidebarMoreSearchQuery"
            type="search"
            class="sidebar-more-search-input"
            placeholder="搜尋學生、老師、課程或功能…"
            aria-label="搜尋學生、老師、課程或功能"
            @keydown="onGlobalSearchKeydown"
          />
          <button
            v-if="sidebarMoreSearchQuery"
            type="button"
            class="sidebar-more-search-clear"
            aria-label="清除搜尋"
            @click="sidebarMoreSearchQuery = ''"
          >
            <span class="material-symbols-outlined" aria-hidden="true">close</span>
          </button>
        </div>
        <GlobalSearchResults
          :query="sidebarMoreSearchQuery"
          :entity-groups="globalSearchEntityGroups"
          :feature-groups="activeGlobalSearchFeatureGroups"
          :loading="globalSearchLoading"
          :error="globalSearchError"
          :active-index="globalSearchActiveIndex"
          :get-badge-count="getItemBadgeCount"
          @select="onGlobalSearchSelect"
          @retry="retryGlobalSearch"
        />
      </section>
    </div>

    <!-- Mobile Bottom Nav (5 tabs + More) -->
    <nav class="mobile-bottom-nav" v-if="session && !isStandaloneParent">
      <button
        v-for="tab in mobileTabItems"
        :key="tab.page"
        type="button"
        :id="tab.page === 'more' ? 'mobile-more-trigger' : undefined"
        :class="['mob-tab', { 'mob-tab-more': tab.page === 'more', active: tab.page === 'more' ? showMoreMenu : active === tab.page }]"
        :aria-current="tab.page !== 'more' && active === tab.page ? 'page' : undefined"
        :aria-expanded="tab.page === 'more' ? String(showMoreMenu) : undefined"
        :aria-controls="tab.page === 'more' ? 'mobile-more-sheet' : undefined"
        @click="tab.page === 'more' ? toggleMoreMenu() : (setActivePage(tab.page), closeMoreMenu(false))"
      >
        <component :is="mobileTabIcons[tab.icon]" :size="22" aria-hidden="true" />
        <span class="mob-tab-label">{{ tab.label }}</span>
        <span
          v-if="getMobileTabBadgeCount(tab) > 0"
          class="mob-tab-badge"
        >{{ getMobileTabBadgeCount(tab) > 99 ? '99+' : getMobileTabBadgeCount(tab) }}</span>
      </button>
    </nav>

    <!-- More Menu Bottom Sheet -->
    <div class="more-overlay" v-if="showMoreMenu" @click="closeMoreMenu()"></div>
    <section
      v-if="showMoreMenu"
      id="mobile-more-sheet"
      class="more-sheet open"
      data-theme="dark"
      role="dialog"
      aria-modal="true"
      aria-labelledby="mobile-more-title"
      tabindex="-1"
      @keydown.esc.prevent="closeMoreMenu()"
    >
      <div class="more-sheet-handle" aria-hidden="true"></div>
      <div class="more-sheet-header">
        <h2 id="mobile-more-title" class="more-sheet-title">更多功能</h2>
        <button type="button" class="more-sheet-close" aria-label="關閉更多功能" @click="closeMoreMenu()">
          <span class="material-symbols-outlined" aria-hidden="true">close</span>
        </button>
      </div>
      <div class="sidebar-more-search">
        <span class="material-symbols-outlined sidebar-more-search-icon" aria-hidden="true">search</span>
        <input
          ref="mobileMoreSearchInput"
          v-model="mobileMoreSearchQuery"
          type="search"
          class="sidebar-more-search-input"
          placeholder="搜尋學生、老師、課程或功能…"
          aria-label="搜尋學生、老師、課程或功能"
          @keydown="onGlobalSearchKeydown"
        />
        <button
          v-if="mobileMoreSearchQuery"
          type="button"
          class="sidebar-more-search-clear"
          aria-label="清除搜尋"
          @click="mobileMoreSearchQuery = ''"
        >
          <span class="material-symbols-outlined" aria-hidden="true">close</span>
        </button>
      </div>
      <GlobalSearchResults
        :query="mobileMoreSearchQuery"
        :entity-groups="globalSearchEntityGroups"
        :feature-groups="activeGlobalSearchFeatureGroups"
        :loading="globalSearchLoading"
        :error="globalSearchError"
        :active-index="globalSearchActiveIndex"
        :mobile="true"
        :get-badge-count="getMoreSheetItemBadgeCount"
        @select="onGlobalSearchSelect"
        @retry="retryGlobalSearch"
      />
    </section>

    <!-- Main Content -->
    <div class="main-content">
      <div class="main-topbar">
        <span
          v-if="role === 'super_admin'"
          class="build-stamp-bar"
          :title="`部署時間 ${buildTimeDisplay}`"
        >建置 {{ buildTimeDisplay }}</span>
        <button
          v-if="activeSidebarMoreLabel && !dashboardReturnContext"
          type="button"
          class="more-breadcrumb"
          :aria-label="`回到更多功能（目前：${activeSidebarMoreLabel}）`"
          @click="toggleSidebarMore"
        >更多功能 <span aria-hidden="true">›</span> <strong>{{ activeSidebarMoreLabel }}</strong></button>
        <button
          v-if="dashboardReturnContext"
          type="button"
          class="dashboard-return-button"
          :title="dashboardReturnContext.label"
          :aria-label="dashboardReturnContext.label"
          @click="returnToDashboard"
        >
          <ArrowLeft :size="20" class="tw:shrink-0" aria-hidden="true" />
          {{ dashboardReturnContext.label }}
        </button>
        <div class="main-topbar-spacer"></div>
        <div v-if="toolbarItems.length" class="topbar-icons" data-guide="app-topbar-icons">
          <button
            v-for="item in toolbarItems"
            :key="item.page"
            type="button"
            class="topbar-icon-btn"
            :class="{ active: active === item.page }"
            :title="item.label"
            :aria-label="getItemBadgeCount(item) > 0 ? `${item.label}，${getItemBadgeCount(item)} 則待處理` : item.label"
            :aria-current="active === item.page ? 'page' : undefined"
            @click="setActivePage(item.page)"
          >
            <component :is="topbarIcons[item.page]" :size="22" aria-hidden="true" />
            <span
              v-if="getItemBadgeCount(item) > 0"
              :class="['topbar-icon-badge', { 'topbar-icon-badge-urgent': isItemBadgeUrgent(item) }]"
              aria-hidden="true"
            >{{ getItemBadgeCount(item) > 99 ? '99+' : getItemBadgeCount(item) }}</span>
          </button>
        </div>
        <ActingContextChip
          v-if="showStaffModeSwitch && (role === 'director' || role === 'teacher')"
          :context="role"
          :campus-map="userProfile?.capability_campuses"
          :campus-names="branchNameById"
          @switch="switchStaffMode"
        />
        <AmbientMusicPlayer
          v-if="perfFlags.AMBIENT_MUSIC_ENABLED && (isDirector || isTeacher)"
        />
        <details class="account-menu" data-guide="app-account-menu">
          <summary class="account-menu-trigger">
            <div class="account-avatar">
              <img v-if="avatarUrl" :src="avatarUrl" alt="avatar" class="account-avatar-image" />
              <span v-else>{{ avatarLetter }}</span>
            </div>
            <div class="account-meta">
              <div class="account-name">{{ userProfile?.username || session?.user?.name || 'User' }}</div>
              <div class="account-role">{{ roleLabel }}</div>
            </div>
            <ChevronDown :size="18" class="account-menu-chevron tw:shrink-0" aria-hidden="true" />
          </summary>
          <div class="account-menu-panel">
            <div class="account-menu-textsize" data-guide="app-text-size"><span>字級</span><TextSizeToggle /></div>
            <button type="button" class="account-menu-btn" @click="setActivePage('profile')">
              <span class="material-symbols-outlined" aria-hidden="true">manage_accounts</span>
              <span>個人管理</span>
            </button>
            <button
              v-if="isDirector || isTeacher"
              type="button"
              class="account-menu-btn"
              @click="setActivePage('release-notes')"
            >
              <span class="material-symbols-outlined" aria-hidden="true">new_releases</span>
              <span>版本更新</span>
            </button>
            <button
              v-if="isDirector || isTeacher"
              type="button"
              class="account-menu-btn"
              @click="openFeatureMapModal"
            >
              <span class="material-symbols-outlined" aria-hidden="true">map</span>
              <span>功能地圖</span>
            </button>
            <button
              v-if="isDirector || isTeacher"
              type="button"
              class="account-menu-btn"
              @click="startRoleOnboarding({ force: true })"
            >
              <span class="material-symbols-outlined" aria-hidden="true">school</span>
              <span>重新觀看新手教學</span>
            </button>
            <button type="button" class="account-menu-btn account-menu-btn-danger" @click="logout">
              <span class="material-symbols-outlined" aria-hidden="true">logout</span>
              <span>登出系統</span>
            </button>
            <div class="account-menu-divider" aria-hidden="true"></div>
            <div class="account-menu-tools">
              <span class="account-menu-tools-label">顯示模式</span>
              <div class="theme-buttons">
                <button
                  v-for="opt in themeOptions"
                  :key="opt.value"
                  type="button"
                  :class="['theme-btn', { active: themePreference === opt.value }]"
                  :title="opt.label"
                  :aria-label="`切換為${opt.label}模式`"
                  @click="setTheme(opt.value)"
                >
                  <span class="material-symbols-outlined theme-btn-icon" aria-hidden="true">{{ opt.icon }}</span>
                  <span class="theme-btn-label">{{ opt.label }}</span>
                </button>
              </div>
            </div>
            <details class="account-menu-shortcuts">
              <summary><span class="material-symbols-outlined" aria-hidden="true">keyboard</span>快捷鍵提示</summary>
              <ul class="shortcut-hint__list">
                <li><kbd>Win</kbd>+<kbd>Shift</kbd>+<kbd>S</kbd> <span>截圖</span></li>
                <li><kbd>Ctrl</kbd>+<kbd>Shift</kbd>+<kbd>R</kbd> <span>更新網頁</span></li>
                <li><kbd>Ctrl</kbd>+<kbd>C</kbd> <span>複製</span></li>
                <li><kbd>Ctrl</kbd>+<kbd>V</kbd> <span>貼上</span></li>
              </ul>
            </details>
          </div>
        </details>
      </div>
      <!-- 手機版：頂部分校選擇列（小螢幕時側欄分校區塊會被隱藏，改由此選擇） -->
      <div v-if="isDirector && branches.length > 0" class="mobile-branch-bar">
        <label class="mobile-branch-label" for="mobile-branch-select">分校</label>
        <select
          id="mobile-branch-select"
          class="mobile-branch-select"
          :value="currentBranch"
          @change="(e) => { const v = (e.target).value; if (v !== '') currentBranch = Number(v); }"
        >
          <option value="">請選擇分校</option>
          <option v-for="b in branches" :key="b.id" :value="b.id">
            {{ b.name.split('(')[0].trim() }}
          </option>
        </select>
      </div>
      <div v-else-if="isTeacher && teacherBranches.length > 0" class="mobile-branch-bar">
        <label class="mobile-branch-label" for="mobile-branch-select-teacher">分校</label>
        <select
          v-if="teacherBranches.length > 1"
          id="mobile-branch-select-teacher"
          class="mobile-branch-select"
          :value="currentBranch"
          @change="(e) => { const v = (e.target).value; if (v !== '') currentBranch = Number(v); }"
        >
          <option v-for="b in teacherBranches" :key="b.id" :value="b.id">
            {{ b.name.split('(')[0].trim() }}
          </option>
        </select>
        <span v-else class="mobile-branch-label">{{ teacherBranches[0]?.name?.split('(')[0]?.trim() }}</span>
      </div>
      <!-- Bug Report Launcher (floating button, all staff pages) -->
      <BugReportLauncher
        :key="reportAttempt"
        v-if="session && !isStandaloneParent && (isDirector || isTeacher)"
        :reporter-id="getSessionUserId(session)"
        :teacher-campus-ids="teacherCampusIds"
        :teacher-scope-loading="teacherScopeLoading"
        :teacher-scope-failed="teacherScopeFailed"
        :branch-name="currentBranchName"
        :current-page-label="activeReportPageLabel"
        :branch-id="currentBranch"
        :current-page-key="active"
        @open-bugs="openSubmittedBug"
        @ready="heldReport.launcherReady"
        @gone="heldReport.launcherGone"
      />

      <div v-if="isPasswordChangeLocked" class="card password-lock-card">
        為了帳號安全，請先到「右上角帳號選單 > 個人管理 > 安全性」完成初始密碼修改後再繼續使用系統。
      </div>
      <PinLockModal
        v-if="pinModalActive"
        :token="session?.access_token ?? ''"
        @unlocked="onPinUnlocked"
        @skip="onPinSkip"
        @dismiss="onPinDismiss"
      />
      <div
        v-if="pinModalActive"
        class="pin-gate-placeholder"
        role="status"
      >
        <p class="pin-gate-placeholder-title">此頁需要 PIN 才能查看</p>
        <p class="pin-gate-placeholder-body">薪資與老師管理會先解鎖。請在中央視窗輸入 PIN，或按「暫不啟用，直接進入」。帳務中心可直接進入，不必先解 PIN。</p>
      </div>
      <div v-if="!isPasswordChangeLocked && teacherScopeFailed" class="card" role="alert">
        <p>無法確認任教分校，請檢查網路後重試。</p>
        <button type="button" data-test="retry-teacher-scope" :class="buttonVariants({ variant: 'outline', class: 'tw:mt-3 tw:min-h-11 tw:text-tpl-body' })" @click="retryTeacherScope">重新確認任教分校</button>
      </div>
      <div v-if="!isPasswordChangeLocked && isDirector && !directorBranchReady && directorBranchScopedPages.has(active)" class="card" role="status">
        <p>{{ directorBranchStatus === 'failed' ? '無法載入授權分校，請重試或聯繫管理員。' : '正在確認您的分校權限…' }}</p>
        <button v-if="directorBranchStatus === 'failed'" type="button" :class="buttonVariants({ variant: 'outline', class: 'tw:mt-3 tw:min-h-11 tw:text-tpl-body' })" @click="retryDirectorBranches">重試載入分校</button>
      </div>
      <HubTabBar
        v-if="activeHub"
        :title="activeHub.label"
        :tabs="activeHub.tabs"
        :active="active"
        :badge-count="getItemBadgeCount"
        @select="setActivePage"
      />
      <KeepAlive><DirectorDashboard v-if="!isPasswordChangeLocked && directorBranchReady && active === 'director'" :branch-id="currentBranch" :unread-feedback-count="unreadFeedbackCount" :focus-workflow-id="directorFocusWorkflowId" :focus-section="directorFocusSection" @navigate="onNavigateFromNotifications" /></KeepAlive>
      <NotificationsCenter
        v-if="!isPasswordChangeLocked && directorBranchReady && active === 'notifications'"
        :branch-id="currentBranch"
        @navigate="onNavigateFromNotifications"
        @unread-change="onUnreadChange"
      />
      <KeepAlive :key="'calendar:' + pageCacheRevision"><SmartCalendar v-if="!isPasswordChangeLocked && (!isDirector || directorBranchReady) && active === 'calendar'" :branch-id="currentBranch" :branch-name="currentBranchName" :user-role="role" :user-id="session.user.id" :initial-teacher-id="initialTeacherIdForNav" :initial-student-id="calendarInitialStudentId" :initial-course-id="calendarInitialCourseId" :initial-date="calendarInitialDate" :reset-week-token="calendarResetToken" :initial-intent="calendarInitialIntent" :initial-action="assistantAction" @clear-initial-action="assistantAction = null" @clear-initial-teacher="initialTeacherIdForNav = null" @clear-initial-intent="calendarInitialIntent = ''" @clear-initial-context="clearCalendarNavigationContext" @navigate="onNavigateFromNotifications" /></KeepAlive>
      <KeepAlive :key="'students:' + pageCacheRevision"><StudentsList v-if="!isPasswordChangeLocked && directorBranchReady && active === 'students'" :branch-id="currentBranch" :initial-student-id="studentFocusIdForNav" :initial-course-id="studentFocusCourseIdForNav" :initial-student-intent="studentFocusIntentForNav" :initial-renewals="studentRenewalsForNav" :user-role="role" :can-open-course-sessions="canOpenStudentCourseSessions" @clear-initial-student="clearStudentNavigationContext" @navigate="onNavigateFromNotifications" /></KeepAlive>
      <KeepAlive :key="'tuition-collect:' + pageCacheRevision"><TuitionCollectionPage v-if="!isPasswordChangeLocked && directorBranchReady && active === 'tuition-collect'" :branch-id="currentBranch" :initial-tab="tuitionInitialTab" :initial-student-id="tuitionInitialStudentId" :initial-course-id="tuitionInitialCourseId" @clear-initial-tab="tuitionInitialTab = ''" @clear-initial-context="clearTuitionNavigationContext" @navigate="onNavigateFromCourseManagement" /></KeepAlive>
      <ParttimePayrollPage v-if="!isPasswordChangeLocked && directorBranchReady && active === 'parttime-payroll' && !pinModalActive" :branch-id="currentBranch" :branch-name="currentBranchName" :user-role="role" />
      <TeacherEligibilityPage v-if="!isPasswordChangeLocked && directorBranchReady && active === 'teacher-eligibility' && !pinModalActive" :branch-id="currentBranch" :user-role="role" :user-id="session.user.id" />
      <TeachersList v-if="!isPasswordChangeLocked && directorBranchReady && active === 'teachers' && !pinModalActive" :branch-id="currentBranch" @navigate-to-schedule="onNavigateToSchedule" />
      <KeepAlive><CourseManagement v-if="!isPasswordChangeLocked && directorBranchReady && active === 'course-mgmt'" :branch-id="currentBranch" :user-role="role" :initial-teacher-id="initialTeacherIdForNav" :initial-student-id="courseMgmtFocusStudentId" :initial-course-id="courseMgmtFocusCourseId" :initial-session-id="courseMgmtFocusSessionId" :initial-student-name="courseMgmtFocusStudentName" :initial-course-intent="courseMgmtFocusIntent" :initial-lesson-slot="courseMgmtFocusSlot" @clear-initial-teacher="initialTeacherIdForNav = null" @clear-initial-student="clearCourseMgmtNavigationContext" @navigate="onNavigateFromCourseManagement" /></KeepAlive>
      <AdmissionInquiriesPage v-if="!isPasswordChangeLocked && directorBranchReady && active === 'admission-inquiries'" :branch-id="currentBranch" :token="session?.access_token ?? ''" />
      <main v-if="!isPasswordChangeLocked && directorBranchReady && active === 'classroom'">
        <ClassroomManagement :branch-id="currentBranch" />
      </main>
      <main v-if="!isPasswordChangeLocked && directorBranchReady && active === 'subject-settings'">
        <SubjectSettingsPage :branch-id="currentBranch" :user-role="role" />
      </main>
      <SubjectUnitsPage v-if="!isPasswordChangeLocked && (!isDirector || directorBranchReady) && (isDirector || isTeacher) && active === 'subject-units'" :branch-id="currentBranch" :user-role="role" />
      <MyPayPage v-if="!isPasswordChangeLocked && isTeacher && active === 'my-pay' && !pinModalActive" />

      <main v-if="!isPasswordChangeLocked && isTeacher && active === 'teacher-home'">
        <TeacherHomePage
          :branch-id="currentBranch"
          :user-id="session.user.id"
          :user-role="role"
          :teacher-branch-ids="teacherBranches.map(b => b.id)"
          :unread-feedback-count="unreadFeedbackCount"
          :feedback-queue-epoch="feedbackQueueEpoch"
          @navigate="setActivePage($event)"
          @navigate-learning="onNavigateLearningFromTeacherHome"
          @navigate-exam="onNavigateExamFromTeacherHome"
        />
      </main>
      <AttendancePage
        v-if="!isPasswordChangeLocked && (!isDirector || directorBranchReady) && (isDirector || isTeacher) && active === 'attendance'"
        app-shell
        :branch-id="currentBranch"
        :user-role="role"
        :user-id="session.user.id" :initial-action="assistantAction"
        @navigate="setActivePage($event)"
        @navigate-learning="onNavigateLearningFromTeacherHome"
        @navigate-context="onNavigateFromNotifications" @clear-initial-action="assistantAction = null"
      />
      <LearningRecordsPage v-if="!isPasswordChangeLocked && (!isDirector || directorBranchReady) && active === 'learning'" :branch-id="currentBranch" :user-role="role" :user-id="session.user.id" :target-record-id="learningTargetRecordId" :target-session="learningTargetSession" :target-student-id="learningTargetStudentId" :target-student-name="learningTargetStudentName" :target-unfilled="learningTargetUnfilled" :feedback-focus-token="learningFeedbackFocusToken" @feedback-read="onFeedbackQueueChanged" @clear-target-student="learningTargetStudentId = null; learningTargetStudentName = ''; learningTargetUnfilled = null" />
      <ExamGradesPage v-if="!isPasswordChangeLocked && (!isDirector || directorBranchReady) && (isDirector || isTeacher) && active === 'exam-grades'" :branch-id="currentBranch" :user-role="role" :focus-round-id="examFocusRoundId" />
      <ProfileCenterPage
        v-if="(isTeacher || isDirector) && active === 'profile'"
        :token="session?.access_token ?? ''"
        :branch-id="isDirector && directorBranchReady ? currentBranch : null"
        :branch-name="currentBranchName"
        :force-password-change="isPasswordChangeLocked"
        :initial-tab="isPasswordChangeLocked ? 'security' : (profileFocusTab || 'profile')"
        @profile-updated="onProfileUpdated"
        @password-change-complete="onPasswordChangeComplete"
      />
      <ParentPortal v-if="!isPasswordChangeLocked && active === 'parent'" />
      <main v-if="!isPasswordChangeLocked && directorBranchReady && active === 'line-integration'">
        <LineIntegration :branch-id="currentBranch" />
      </main>
      <main v-if="!isPasswordChangeLocked && directorBranchReady && active === 'binding-management'">
        <BindingManagementPage :branch-id="currentBranch" :user-role="role" :initial-student-name="bindingMgmtFocusStudentName" @clear-initial-student="bindingMgmtFocusStudentName = ''" />
      </main>
      <main v-if="!isPasswordChangeLocked && directorBranchReady && active === 'binding-conflicts'">
        <BindingConflictReviewPage :branch-id="currentBranch" :user-role="role" />
      </main>
      <main v-if="!isPasswordChangeLocked && directorBranchReady && active === 'announcements'">
        <AnnouncementsPage :user-role="role" />
      </main>
      <main v-if="!isPasswordChangeLocked && directorBranchReady && active === 'binding-health'">
        <BindingHealthDashboard :branch-id="currentBranch" :user-role="role" @navigate="onNavigateFromNotifications" />
      </main>
      <DirectorAccountsPage v-if="!isPasswordChangeLocked && role === 'super_admin' && active === 'director-accounts'" :token="session?.access_token ?? ''" />
      <BranchManagementPage v-if="!isPasswordChangeLocked && role === 'super_admin' && active === 'branch-management'" :token="session?.access_token ?? ''" />
      <BranchHealthBoard v-if="!isPasswordChangeLocked && role === 'super_admin' && active === 'branch-health-board'" :token="session?.access_token ?? ''" />
      <BillCorrectionLogPage v-if="!isPasswordChangeLocked && role === 'super_admin' && active === 'bill-corrections'" />
      <NightlyReconcilePanel v-if="!isPasswordChangeLocked && role === 'super_admin' && active === 'nightly-reconcile'" :token="session?.access_token ?? ''" />
      <ChatPage v-if="!isPasswordChangeLocked && (!isDirector || directorBranchReady) && (isDirector || isTeacher) && active === 'chat'" :branch-id="currentBranch" :user-id="session?.user?.id" :avatar-url="avatarUrl" :super-admin="role === 'super_admin'" :user-role="role" />
      <BugReportsPage v-if="!isPasswordChangeLocked && (!isDirector || directorBranchReady) && (isDirector || isTeacher) && active === 'bugs'" :branch-id="currentBranch" :user-role="role" :focus-bug-id="focusBugId" />
      <ScheduleDiscrepancyPage v-if="!isPasswordChangeLocked && directorBranchReady && active === 'schedule-discrepancy'" :branch-id="currentBranch" />
      <DuplicateSessionReviewPage v-if="!isPasswordChangeLocked && directorBranchReady && active === 'duplicate-review'" :branch-id="currentBranch" :user-role="role" />
      <SeasonPlanPage v-if="!isPasswordChangeLocked && directorBranchReady && active === 'season-plan'" :branch-id="currentBranch" @navigate="onNavigateFromNotifications" />
      <ReleaseNotesPage v-if="!isPasswordChangeLocked && (isDirector || isTeacher) && active === 'release-notes'" :user-role="role" />

      <!-- 身分無法辨識時顯示說明，避免登入後一片空白 -->
      <div v-if="!isDirector && !isTeacher" class="card" style="max-width: 480px; margin: 2rem auto; padding: 2rem; text-align: center;">
        <h2 style="margin-bottom: 1rem;">⚠️ 無法顯示功能</h2>
        <p style="color: var(--text-light); margin-bottom: 1rem;">您的帳號尚未設定為「主任」或「老師」身分，因此無法顯示操作選單。</p>
        <p style="font-size: 0.9rem; color: var(--text-light);">請聯繫系統管理員，在後台將您的帳號身分設為主任或老師後再登入。</p>
        <p style="margin-top: 1.5rem; font-size: 0.85rem;">目前辨識到的身分：<strong>{{ role || '（未取得）' }}</strong></p>
      </div>
    </div>

    <AppLoadingBar />
    <ToastStack v-if="!pinModalActive" above-mobile-nav />
  </div>

  <div
    v-if="releaseNudgeOpen"
    class="release-nudge-layer"
    @click.self="dismissReleaseNudge"
  >
    <div class="release-nudge-card">
      <div class="release-nudge-kicker">本次更新重點</div>
      <h3>系統有新功能，2 分鐘看完就上手</h3>
      <p>我們把最近更新整理成簡單說明，你可以快速知道這版多了哪些功能。</p>
      <div class="release-nudge-actions">
        <button type="button" class="release-nudge-btn release-nudge-btn-primary" @click="openReleaseNotesFromNudge">
          立即查看
        </button>
        <button type="button" class="release-nudge-btn" @click="dismissReleaseNudge">稍後再看</button>
      </div>
    </div>
  </div>

  <Transition name="brand-overlay">
    <div
      v-if="brandOverlayVisible"
      :class="['brand-idle-layer', `brand-idle-layer--${brandOverlayMode}`]"
      role="presentation"
      @click="dismissBrandOverlay"
    >
      <div class="brand-idle-card" aria-live="polite">
        <div class="brand-idle-logo-wrap">
          <span class="brand-idle-ring brand-idle-ring--outer"></span>
          <span class="brand-idle-ring brand-idle-ring--inner"></span>
          <img :src="logoUrl" alt="全真一對一 Logo" class="brand-idle-logo" @error="$event.target.style.display = 'none'" />
        </div>
        <div class="brand-idle-copy">
          <strong>{{ brandOverlayMode === 'intro' ? '歡迎回來' : '全真一對一' }}</strong>
          <span>{{ brandOverlayMode === 'intro' ? '正在進入教務管理系統' : '系統待機中，點一下即可繼續' }}</span>
        </div>
      </div>
    </div>
  </Transition>

  <Transition name="onboarding-launch">
    <div
      v-if="onboardingLaunchOpen"
      class="onboarding-launch-layer"
      role="dialog"
      aria-modal="true"
      aria-labelledby="onboarding-launch-title"
      @click.self="deferRoleOnboarding"
    >
      <div class="onboarding-launch-card" @click.stop>
        <div class="onboarding-launch-art" aria-hidden="true">
          <span class="onboarding-launch-spark onboarding-launch-spark--one">✦</span>
          <span class="onboarding-launch-spark onboarding-launch-spark--two">✦</span>
          <img :src="onboardingMissionSceneUrl" alt="" class="onboarding-launch-scene" />
        </div>
        <div class="onboarding-launch-content">
          <span class="onboarding-launch-kicker">{{ onboardingPromptIsResume ? '接續你的任務' : onboardingPromptMission.eyebrow }}</span>
          <h2 id="onboarding-launch-title">{{ onboardingPromptIsResume ? '要繼續上次的任務嗎？' : onboardingPromptMission.title }}</h2>
          <p>{{ onboardingPromptIsResume ? '你上次停在中途，現在可以從原本的位置繼續。' : onboardingPromptMission.description }}</p>
          <div class="onboarding-launch-progress" aria-label="新手任務清單">
            <div class="onboarding-launch-progress-head">
              <span>任務路線</span>
              <strong>{{ onboardingPromptSteps.length }} 個關鍵步驟</strong>
            </div>
            <ol class="onboarding-launch-checklist">
              <li
                v-for="(step, index) in onboardingPromptSteps"
                :key="step.id"
                :aria-current="index === onboardingPromptStartIndex ? 'step' : undefined"
                :class="{ 'is-current': index === onboardingPromptStartIndex, 'is-done': index < onboardingPromptStartIndex }"
              >
                <span class="onboarding-check-icon material-symbols-outlined" aria-hidden="true">
                  {{ index < onboardingPromptStartIndex ? 'check_circle' : step.icon }}
                </span>
                <span><small>第 {{ index + 1 }} 站</small>{{ step.title }}</span>
              </li>
            </ol>
          </div>
          <div class="onboarding-launch-actions">
            <button type="button" class="guide-tour-btn" @click="deferRoleOnboarding">稍後再看</button>
            <button v-if="onboardingPromptIsResume" type="button" class="guide-tour-btn" @click="restartRoleOnboarding">從頭開始</button>
            <button type="button" class="guide-tour-btn guide-tour-btn-primary" @click="beginPendingRoleOnboarding">
              {{ onboardingPromptIsResume ? '繼續導覽' : '開始導覽' }}
            </button>
          </div>
        </div>
      </div>
    </div>
  </Transition>

  <aside
    v-if="guideTour.isOpen.value && guideTour.isPracticing.value"
    class="onboarding-coach"
    :class="{ 'is-verified': guideTour.isStepVerified.value }"
    aria-label="進行中的新手任務"
  >
    <img :src="learningCompanionUrl" alt="" />
    <div>
      <span class="onboarding-launch-kicker">{{ guideTour.isStepVerified.value ? '已偵測完成 · ' : '實作中 · ' }}{{ guideTour.progressText.value }}</span>
      <strong>{{ guideTour.currentStep.value?.title }}</strong>
      <button
        type="button"
        class="guide-tour-btn"
        :class="{ 'guide-tour-btn-primary': guideTour.isStepVerified.value }"
        @click="guideTour.resumeStep"
      >
        {{ guideTour.isStepVerified.value ? '已完成！下一步' : '查看提示／繼續任務' }}
      </button>
    </div>
  </aside>

  <div v-if="guideTour.isOpen.value && !guideTour.isPracticing.value" class="guide-tour-popover-layer" @click.self="guideTour.mode.value === 'onboarding' ? guideTour.practiceStep() : guideTour.skipTour()">
    <div
      ref="guidePopoverRef"
      :class="['guide-tour-popover', `placement-${guideTour.effectivePlacement.value || 'bottom'}`, { 'guide-tour-parent tw:[&_.guide-tour-btn]:text-tpl-caption': isStandaloneParent }]"
      :style="guideTour.popoverStyle.value"
      role="dialog"
      aria-modal="true"
      aria-labelledby="guide-tour-title"
      tabindex="-1"
      @click.stop
    >
      <div class="guide-tour-popover-head">
        <div class="guide-tour-head-title">
          <span v-if="guideTour.currentStep.value?.icon" class="guide-tour-icon material-symbols-outlined" aria-hidden="true">{{ guideTour.currentStep.value.icon }}</span>
          <div>
            <span v-if="guideTour.mode.value === 'onboarding'" class="guide-tour-mission-label">任務 {{ guideTour.stepIndex.value + 1 }} / {{ guideTour.steps.value.length }}</span>
            <strong id="guide-tour-title" :class="{ 'tw:text-tpl-unit': isStandaloneParent }">{{ guideTour.currentStep.value?.title }}</strong>
          </div>
        </div>
        <button type="button" class="guide-tour-close" @click.stop="guideTour.skipTour" aria-label="關閉導覽"><span class="material-symbols-outlined">close</span></button>
      </div>
      <div v-if="guideTour.mode.value === 'onboarding'" class="guide-tour-trail" :aria-label="`已走過 ${guideTour.stepIndex.value} 個步驟，共 ${guideTour.steps.value.length} 個`">
        <span v-for="(_, index) in guideTour.steps.value" :key="index" :class="{ 'is-done': index < guideTour.stepIndex.value, 'is-current': index === guideTour.stepIndex.value }" />
      </div>
      <p class="guide-tour-popover-text" :class="{ 'tw:text-tpl-body': isStandaloneParent }" aria-live="polite">{{ guideTour.currentStep.value?.description }}</p>
      <div v-if="guideTour.mode.value === 'onboarding' && guideTour.currentStep.value?.objective" class="guide-tour-objective">
        <span class="material-symbols-outlined" aria-hidden="true">flag</span>
        <div>
          <strong>這一步的目標</strong>
          <span>{{ guideTour.currentStep.value.objective }}</span>
        </div>
      </div>
      <p v-if="guideTour.mode.value === 'onboarding' && guideTour.currentStep.value?.completionPrompt" class="guide-tour-completion-prompt">
        {{ guideTour.currentStep.value.completionPrompt }}
      </p>
      <div v-if="guideTour.mode.value === 'onboarding' && guideTour.isStepVerified.value" class="guide-tour-verified-badge">
        <span class="material-symbols-outlined" style="font-size:16px;">check_circle</span>
        <span>系統已確認您完成了此項操作！</span>
      </div>
      <button v-if="guideTour.mode.value === 'onboarding'" type="button" class="guide-tour-btn guide-tour-practice" @click="guideTour.practiceStep">
        開始這一步 · 收起提示
      </button>
      <div v-if="guideTour.mode.value === 'onboarding'" class="guide-tour-checklist">
        <div class="guide-tour-checklist-head">
          <span>任務進度</span>
          <strong>{{ guideTour.progressText.value }}</strong>
        </div>
        <ol>
          <li
            v-for="(step, index) in guideTour.steps.value"
            :key="step.id || index"
            :class="{ 'is-current': index === guideTour.stepIndex.value, 'is-done': index < guideTour.stepIndex.value }"
          >
            <span class="material-symbols-outlined" aria-hidden="true">{{ index < guideTour.stepIndex.value ? 'check_circle' : step.icon }}</span>
            <span>{{ step.title }}</span>
          </li>
        </ol>
      </div>
      <div class="guide-tour-dots">
        <span
          v-for="(_, i) in guideTour.steps.value"
          :key="i"
          :class="['guide-tour-dot', { active: i === guideTour.stepIndex.value }]"
        />
      </div>
      <div class="guide-tour-popover-foot">
        <button type="button" class="guide-tour-btn" @click="guideTour.skipTour">跳過教學</button>
        <div class="guide-tour-actions">
          <button type="button" class="guide-tour-btn" :disabled="!guideTour.hasPrev.value" @click="guideTour.prevStep">上一步</button>
          <button
            type="button"
            class="guide-tour-btn guide-tour-btn-primary"
            @click="guideTour.nextStep"
          >{{ guideTour.hasNext.value ? '我完成了，下一步' : '完成任務' }}</button>
        </div>
      </div>
    </div>
  </div>

  <Transition name="onboarding-complete">
    <div v-if="onboardingCompletionVisible" class="onboarding-complete-layer" role="status" aria-live="polite">
      <div class="onboarding-complete-card">
        <div class="onboarding-complete-burst" aria-hidden="true">✓</div>
        <img :src="learningCompanionUrl" alt="" class="onboarding-complete-art" />
        <span class="onboarding-launch-kicker">任務完成</span>
        <h2>{{ roleLabel }}新手教學完成</h2>
        <p>你已經掌握最常用的工作路線，接下來可以直接開始今天的任務，或探索下方功能地圖。</p>

        <RoleFeatureMapSection
          :role="role"
          :admissions-enabled="perfFlags.ADMISSIONS_FUNNEL_V1"
          @select-page="onFeatureMapNavigate"
        />

        <div class="onboarding-complete-actions">
          <button type="button" class="guide-tour-btn guide-tour-btn-primary" @click="dismissOnboardingCompletion">開始工作（返回工作台）</button>
        </div>
      </div>
    </div>
  </Transition>
  </template>
</template>

<script setup>
import { getActiveSpan, getRootSpan } from '@sentry/vue';
import { ArrowLeft, CalendarDays, ChevronDown, ClipboardCheck, ClipboardList, Grip, Inbox, LayoutDashboard, MessageSquareText, MessagesSquare, Users } from 'lucide-vue-next';
import { computed, nextTick, ref, shallowRef, watch, onMounted, onBeforeUnmount } from 'vue';
import { isDirectorRole } from './lib/roleCapabilities.js';
import { isBindPath, shouldForceParent } from './lib/lineEntry.js';
import TextSizeToggle from './components/TextSizeToggle.vue';
import { defineAsyncControl, defineAsyncPage } from './components/defineAsyncPage.js';
import { supabase } from './supabase';
import { useDirectorBranchAuthorization } from './lib/directorBranchAuthorization';
import {
  branches,
  loadBranches,
  loadBranchesForDirector,
  restorePublicBranchDirectory,
  getDefaultBranchId,
  resolveSavedBranchChoice,
} from './lib/useBranches';
import { usePageGuideTour } from './lib/usePageGuideTour';
import {
  ROLE_ONBOARDING_VERSION,
  getRoleOnboardingMission,
  getRoleOnboardingSteps,
  isOnboardingRole,
  onboardingStartIndex,
  readOnboardingState,
  shouldAutoStartOnboarding,
  writeOnboardingState,
} from './lib/roleOnboarding';
import { useUpdateChecker } from './composables/useUpdateChecker';
import { lockScroll, unlockScroll, forceUnlockScroll } from './lib/useScrollLock';
import logoUrl from './assets/logo.png';
import learningCompanionUrl from './assets/alltrue-learning-companion.png';
import teacherMissionSceneUrl from './assets/onboarding/teacher-daily-closeout-scene.png';
import directorMissionSceneUrl from './assets/onboarding/director-daily-control-scene.png';

// Pages — lazy-loaded per route for code splitting (reduces initial bundle size)
import Login from './pages/Login.vue';

const asyncPage = (loader) => defineAsyncPage(trackLoader(loader));
const AmbientMusicPlayer = defineAsyncControl(() => import('./components/AmbientMusicPlayer.vue'));
const reportAttempt = ref(0);
const BugReportLauncher = defineAsyncControl(() => import('./components/BugReportLauncher.vue'), { retryLabel: '回報工具', retryChunk: 'BugReportLauncher', onRetry: () => reportAttempt.value++ });
const RoleFeatureMapSection = defineAsyncControl(() => import('./components/RoleFeatureMapSection.vue'));
const ParentBindPage = asyncPage(() => import('./pages/ParentBindPage.vue'));
const ParentPortal = asyncPage(() => import('./pages/ParentPortal.vue'));
const AdmissionInquiriesPage = asyncPage(() => import('./pages/AdmissionInquiriesPage.vue'));
const TrueFitApp = asyncPage(() => import('./pages/TrueFitApp.vue'));
const StudentsList          = asyncPage(() => import('./pages/StudentsList.vue'));
const LearningRecordsPage   = asyncPage(() => import('./pages/LearningRecordsPage.vue'));
const ExamGradesPage        = asyncPage(() => import('./pages/ExamGradesPage.vue'));
const SmartCalendar         = asyncPage(() => import('./pages/SmartCalendar.vue'));
const DirectorDashboard     = asyncPage(() => import('./pages/DirectorDashboard.vue'));
const LineIntegration       = asyncPage(() => import('./pages/LineIntegration.vue'));
const BindingManagementPage = asyncPage(() => import('./pages/BindingManagementPage.vue'));
const BindingConflictReviewPage = asyncPage(() => import('./pages/BindingConflictReviewPage.vue'));
const AnnouncementsPage = asyncPage(() => import('./pages/AnnouncementsPage.vue'));
const BindingHealthDashboard = asyncPage(() => import('./pages/BindingHealthDashboard.vue'));
const CourseManagement      = asyncPage(() => import('./pages/CourseManagement.vue'));
const ClassroomManagement   = asyncPage(() => import('./pages/ClassroomManagement.vue'));
const SubjectSettingsPage   = asyncPage(() => import('./pages/SubjectSettingsPage.vue'));
const TeachersList          = asyncPage(() => import('./pages/TeachersList.vue'));
const AttendancePage        = asyncPage(() => import('./pages/AttendancePage.vue'));
const SubjectUnitsPage      = asyncPage(() => import('./pages/SubjectUnitsTimelinePage.vue'));
const MyPayPage             = asyncPage(() => import('./pages/MyPayPage.vue'));
const TuitionCollectionPage = asyncPage(() => import('./pages/TuitionCollectionPage.vue'));
const ParttimePayrollPage   = asyncPage(() => import('./pages/ParttimePayrollPage.vue'));
const TeacherEligibilityPage = asyncPage(() => import('./pages/TeacherEligibilityPage.vue'));
const DirectorAccountsPage  = asyncPage(() => import('./pages/DirectorAccountsPage.vue'));
const BranchManagementPage  = asyncPage(() => import('./pages/BranchManagementPage.vue'));
const BranchHealthBoard     = asyncPage(() => import('./pages/BranchHealthBoard.vue'));
const NotificationsCenter   = asyncPage(() => import('./pages/NotificationsCenter.vue'));
const ProfileCenterPage     = asyncPage(() => import('./pages/ProfileCenterPage.vue'));
const ChatPage              = asyncPage(() => import('./pages/ChatPage.vue'));
const BugReportsPage        = asyncPage(() => import('./pages/BugReportsPage.vue'));
const TeacherHomePage       = asyncPage(() => import('./pages/TeacherHomePage.vue'));
const ScheduleDiscrepancyPage = asyncPage(() => import('./pages/ScheduleDiscrepancyPage.vue'));
const ReleaseNotesPage      = asyncPage(() => import('./pages/ReleaseNotesPage.vue'));
const NightlyReconcilePanel  = asyncPage(() => import('./pages/NightlyReconcilePanel.vue'));
const BillCorrectionLogPage  = asyncPage(() => import('./pages/BillCorrectionLogPage.vue'));
const DuplicateSessionReviewPage = asyncPage(() => import('./pages/DuplicateSessionReviewPage.vue'));
const SeasonPlanPage = asyncPage(() => import('./pages/SeasonPlanPage.vue'));
import PinLockModal from './components/PinLockModal.vue';
import ToastStack from './components/app-overlay/ToastStack.vue';
import AppLoadingBar from './components/app-overlay/AppLoadingBar.vue';
import { trackLoader, quietly } from './lib/loadingBar';
import { useDelayedLoading } from './composables/useDelayedLoading';
import { useToast } from './composables/useToast';
import { useHeldReportRequest } from './composables/useHeldReportRequest';
import { fetchChatUnreadCount } from './lib/chatApi';
import { buildInboxDeepLinkQuery, deepLinkTargetPage, hasInboxDeepLink, inboxScopeKey, mergeInboxCountState, parseInboxCount, parseInboxDeepLinkSearch, resolveAuthorizedBranchId } from './lib/actionInboxContract.js';
import perfFlags from './lib/perfFlags';
import { installUiSfxClickListener, playUiSfx } from './lib/uiSfx';
import { recordTeacherVisitToday } from './lib/teacherLoginStreak';
import { fetchTeacherTodayAttendance } from './lib/teacherTodayAttendance';
import { clearAllDraftsByTeacher } from './lib/learningRecordDrafts';
import { clearUiBreadcrumbs } from './lib/recentApiFailures';
import { settleConfirm } from './composables/useConfirmDialog';
import { captureRequestScope, changedPageOwner, invalidateRequestScope, pageOwner, storedPageOwner } from './lib/requestScope';
import { buttonVariants } from './components/ui/button';
import { isReleaseTokenSeen, addSeenReleaseToken } from './lib/staffReleasePolicy';
import { latestStaffReleaseVersions } from './lib/staffReleaseTokens.generated';
import {
  shouldShowPinModal,
  shouldBlurLock,
  PIN_UNLOCK_TTL_MS,
  PIN_IDLE_LOCK_MS,
} from './lib/pinGate';
import { findNavItem, getMobileTabItems, getNavigationGroups, getTodoPages, getToolbarItems, MOVED_PAGES, navigationPages, requiredContextForPage, sidebarMoreTrigger } from './lib/navigationRegistry';
import HubTabBar from './components/HubTabBar.vue';
import ActingContextChip from './components/ActingContextChip.vue';
import { buildAppPageUrl, parseAppPage, parseCourseFocusSearch, COURSE_FOCUS_QUERY_KEYS } from './lib/appNavigationHistory.js';
import { resolveActiveAfterProfileLoad } from './lib/resolveActiveAfterProfileLoad';
import { createDashboardReturnContext } from './lib/dashboardReturnContext';
import GlobalSearchResults from './components/GlobalSearchResults.vue';
import { createLatestRequestGuard, fetchGlobalSearch, MIN_QUERY_LENGTH } from './lib/globalSearchApi';
import { getSessionUserId, isCurrentAuthRevision, readStoredSession, shouldClearLocalIdentity } from './lib/authSessionIdentity';
import {
  actingAsHeaders,
  readActingAs,
  resolveRouteContext,
  writeActingAs,
  writeStoredActingAs,
  canSwitchStaffMode,
  installActingAsFetchBridge,
} from './lib/staffActingContext';
import { parseTrueFitRoute, buildTrueFitWorkspaceUrl, buildAdminReturnUrl } from './lib/truefitRoute.js';
import { isTrueFitHost } from './lib/truefitHost.js';
import { unfilledTargetFromNav } from './lib/learningUnfilledTarget.js';
import { isTrueFitCompileEnabled, isTrueFitFeatureEnabled, loadTrueFitBackendFlag, resetTrueFitBackendFlag } from './lib/truefitFlags.js';

// Detect standalone parent portal access via URL hash, query param, or LIFF context
const liffParentOverride = ref(false);
const isStandaloneParent = computed(() => {
  const hash = window.location.hash;
  const params = new URLSearchParams(window.location.search);
  return hash === '#/parent' || params.get('parent') === '1' || liffParentOverride.value;
});
const isStandaloneBind = isBindPath(window.location.hash); // read once: this page never navigates
const isStandaloneAdmission = computed(() => {
  const hash = window.location.hash || '';
  const params = new URLSearchParams(window.location.search);
  const hashPath = hash.split('?')[0];
  return hashPath === '#/admissions' || params.get('admissions') === '1';
});

const truefitRouteState = ref(typeof window !== 'undefined' ? parseTrueFitRoute() : null);

function syncTrueFitRouteState() {
  truefitRouteState.value = parseTrueFitRoute();
}

if (typeof window !== 'undefined') {
  window.addEventListener('hashchange', syncTrueFitRouteState);
}

const isTrueFitEntryRequested = computed(() => {
  if (isTrueFitHost()) return true;
  return truefitRouteState.value !== null;
});

const isStandaloneTrueFit = computed(() => (
  isTrueFitFeatureEnabled() && isTrueFitEntryRequested.value
));

function openTrueFitWorkspace() {
  window.location.hash = buildTrueFitWorkspaceUrl();
  syncTrueFitRouteState();
}

function returnFromTrueFitEntry() {
  window.location.href = buildAdminReturnUrl();
}
const publicAdmissionBranchId = computed(() => {
  try {
    const hash = window.location.hash || '';
    const hashQuery = hash.includes('?') ? hash.slice(hash.indexOf('?') + 1) : '';
    const hashParams = new URLSearchParams(hashQuery);
    const searchParams = new URLSearchParams(window.location.search);
    return hashParams.get('branch') || hashParams.get('campus_id') || searchParams.get('branch') || searchParams.get('campus_id') || null;
  } catch {
    return null;
  }
});

// Auto-detect LIFF environment: only when truly opened inside LINE app via LIFF URL
(function detectLiffParent() {
  try {
    const params = new URLSearchParams(window.location.search);
    const hash = window.location.hash;
    const hasLiffParam = params.has('liff.state') || params.has('liff.id') || hash.includes('liff.state');
    const isLineInApp = /Line/i.test(navigator.userAgent);
    if (shouldForceParent({ search: window.location.search, hash, userAgent: navigator.userAgent, hasStaffSession: Boolean(localStorage.getItem('alltrue_session')) })) {
      window.location.hash = '#/parent';
      liffParentOverride.value = true;
    }
    // If hash is #/parent but NOT in LINE and no parent token saved, clear it
    // so regular browser visitors see the normal login page
    if (hash === '#/parent' && !isLineInApp && !hasLiffParam && !localStorage.getItem('parent_portal_token')) {
      window.location.hash = '';
    }
  } catch (e) { /* ignore */ }
})();

const session = ref(null);
const retiredTab = ref(false);
const initialOwner = storedPageOwner();
const userProfile = ref(null);
const staffCapabilities = ref([]);
const loading = ref(true);
const showBootSpinner = useDelayedLoading(loading);
const directorBranchAuthorization = useDirectorBranchAuthorization();
const directorBranchStatus = directorBranchAuthorization.status;
const directorContextKey = computed(() => {
  const userId = session.value?.user?.id;
  const contextRole = session.value?.user?.role ?? userProfile.value?.role;
  return userId && contextRole ? `${userId}:${contextRole}` : null;
});
const directorBranchReady = computed(() => directorBranchAuthorization.canMount(directorContextKey.value, currentBranch.value));
const directorBranchScopedPages = new Set([
  'director', 'notifications', 'calendar', 'students', 'tuition-collect', 'tuition-report',
  'parttime-payroll', 'teacher-eligibility', 'teachers', 'course-mgmt', 'admission-inquiries',
  'classroom', 'subject-settings', 'subject-units', 'attendance', 'learning',
  'exam-grades', 'line-integration', 'binding-management', 'binding-conflicts',
  'binding-health', 'announcements', 'chat', 'bugs', 'schedule-discrepancy', 'duplicate-review', 'season-plan',
]);
let authRevision = 0;
const beginAuthRevision = () => ++authRevision;
const isCurrentAuth = (revision) => isCurrentAuthRevision(revision, authRevision);

async function clearLocalIdentity(revision, { clearAuthStorage = false } = {}) {
  if (!isCurrentAuth(revision)) return;
  directorBranchAuthorization.reset();
  resetTrueFitBackendFlag();
  pendingTeacherPreference = null;
  const hadInMemorySession = session.value != null;
  session.value = null;
  userProfile.value = null;
  staffCapabilities.value = [];
  localStorage.removeItem('alltrue_session');
  writeActingAs(null);
  if (!clearAuthStorage && !hadInMemorySession) return;
  try {
    await supabase.auth.signOut({ scope: 'local' });
  } catch {
    // The in-memory identity and this app's persisted profile are already
    // cleared. A transport failure must not revive or replace another login.
  }
}
const toast = useToast();
const guideTour = usePageGuideTour();
const guidePopoverRef = ref(null);
const parentGuideTrigger = ref(null);
watch(guideTour.isOpen, (open) => {
  if (!open && isStandaloneParent.value) parentGuideTrigger.value?.focus({ preventScroll: true });
}, { flush: 'post' });
const hadAppSessionBeforeLoad = (() => {
  try {
    return Boolean(localStorage.getItem('alltrue_session'));
  } catch {
    return true;
  }
})();
let onboardingAutoStarted = false;
const onboardingLaunchOpen = ref(false);
const onboardingPromptSteps = ref([]);
const onboardingPromptState = ref(null);
const onboardingCompletionVisible = ref(false);
const focusBugId = ref(null);
const examFocusRoundId = ref(null);
const onboardingPromptIsResume = computed(() => onboardingPromptState.value?.status === 'in_progress');
const onboardingPromptStartIndex = computed(() => onboardingStartIndex(
  onboardingPromptState.value,
  onboardingPromptSteps.value.length,
));
const onboardingPromptMission = computed(() => getRoleOnboardingMission(role.value));
const onboardingMissionSceneUrl = computed(() => (
  role.value === 'teacher' ? teacherMissionSceneUrl : directorMissionSceneUrl
));
const releaseNudgeOpen = ref(false);
const releaseNudgeVersion = ref('');
const RELEASE_NOTES_SEEN_KEY = 'alltrue_release_notes_seen';
const brandOverlayMode = ref('idle');
const brandOverlayVisible = ref(false);
let brandIdleTimer = null;
let brandIntroTimer = null;
const BRAND_IDLE_DESKTOP_MS = 90 * 1000;
const BRAND_IDLE_MOBILE_MS = 180 * 1000;
const BRAND_INTRO_MS = 2400;
const BRAND_INTRO_SEEN_KEY = 'alltrue_brand_intro_seen_token';

const brandOverlayAllowed = computed(() =>
  Boolean(session.value)
  && !isStandaloneParent.value
  && !isPasswordChangeLocked.value
  && !guideTour.isOpen.value
  && !onboardingLaunchOpen.value
  && !showMoreMenu.value
  && (isDirector.value || isTeacher.value)
);

function prefersReducedMotion() {
  return typeof window !== 'undefined'
    && window.matchMedia?.('(prefers-reduced-motion: reduce)')?.matches;
}

function isCoarsePointer() {
  return typeof window !== 'undefined'
    && window.matchMedia?.('(pointer: coarse)')?.matches;
}

function activeElementIsEditing() {
  if (typeof document === 'undefined') return false;
  const el = document.activeElement;
  if (!el) return false;
  const tag = String(el.tagName || '').toLowerCase();
  return tag === 'input' || tag === 'textarea' || tag === 'select' || Boolean(el.isContentEditable);
}

function clearBrandTimers() {
  if (brandIdleTimer) {
    clearTimeout(brandIdleTimer);
    brandIdleTimer = null;
  }
  if (brandIntroTimer) {
    clearTimeout(brandIntroTimer);
    brandIntroTimer = null;
  }
}

function scheduleBrandIdleOverlay() {
  if (brandIdleTimer) {
    clearTimeout(brandIdleTimer);
    brandIdleTimer = null;
  }
  if (releaseNudgeOpen.value) return;
  if (!brandOverlayAllowed.value || prefersReducedMotion()) return;
  const delay = isCoarsePointer() ? BRAND_IDLE_MOBILE_MS : BRAND_IDLE_DESKTOP_MS;
  brandIdleTimer = window.setTimeout(() => {
    if (!brandOverlayAllowed.value || activeElementIsEditing()) {
      scheduleBrandIdleOverlay();
      return;
    }
    brandOverlayMode.value = 'idle';
    brandOverlayVisible.value = true;
  }, delay);
}

function showBrandIntroOverlay() {
  if (!brandOverlayAllowed.value) {
    scheduleBrandIdleOverlay();
    return;
  }
  brandOverlayMode.value = 'intro';
  brandOverlayVisible.value = true;
  if (brandIntroTimer) clearTimeout(brandIntroTimer);
  brandIntroTimer = window.setTimeout(() => {
    brandOverlayVisible.value = false;
    scheduleBrandIdleOverlay();
  }, BRAND_INTRO_MS);
}

function triggerBrandIntroOncePerSessionToken() {
  try {
    const token = String(session.value?.access_token || '');
    if (!token) return;
    const seenToken = sessionStorage.getItem(BRAND_INTRO_SEEN_KEY) || '';
    if (seenToken === token) return;
    sessionStorage.setItem(BRAND_INTRO_SEEN_KEY, token);
    showBrandIntroOverlay();
  } catch (_) {
    showBrandIntroOverlay();
  }
}

function dismissBrandOverlay() {
  brandOverlayVisible.value = false;
  scheduleBrandIdleOverlay();
}

function onBrandActivity() {
  if (brandOverlayMode.value === 'idle' && brandOverlayVisible.value) {
    brandOverlayVisible.value = false;
  }
  scheduleBrandIdleOverlay();
}

function markReleaseNotesSeen() {
  if (!releaseNudgeVersion.value) return;
  try {
    localStorage.setItem(
      RELEASE_NOTES_SEEN_KEY,
      addSeenReleaseToken(localStorage.getItem(RELEASE_NOTES_SEEN_KEY), role.value, releaseNudgeVersion.value),
    );
  } catch (_) { /* ignore */ }
}

function dismissReleaseNudge() {
  releaseNudgeOpen.value = false;
  markReleaseNotesSeen();
}

function openReleaseNotesFromNudge() {
  releaseNudgeOpen.value = false;
  markReleaseNotesSeen();
  setActivePage('release-notes');
}

/** Draggable “?” guide FAB — persisted in localStorage (mouse + touch via Pointer Events). */
const GUIDE_FAB_W = 46;
const GUIDE_FAB_H = 46;
const GUIDE_FAB_MARGIN = 8;
const GUIDE_FAB_STORAGE_KEY = 'alltrue_guide_fab_pos';

function clampGuideFabPos(x, y) {
  if (typeof window === 'undefined') {
    return { x, y };
  }
  const maxX = window.innerWidth - GUIDE_FAB_W - GUIDE_FAB_MARGIN;
  const maxY = window.innerHeight - GUIDE_FAB_H - GUIDE_FAB_MARGIN;
  return {
    x: Math.min(Math.max(GUIDE_FAB_MARGIN, x), Math.max(GUIDE_FAB_MARGIN, maxX)),
    y: Math.min(Math.max(GUIDE_FAB_MARGIN, y), Math.max(GUIDE_FAB_MARGIN, maxY)),
  };
}

/** Pin FAB to left / right / top / bottom by shortest distance from button center to viewport edge. */
function snapGuideFabToNearestEdge(x, y) {
  if (typeof window === 'undefined') {
    return { x, y };
  }
  const { x: cx0, y: cy0 } = clampGuideFabPos(x, y);
  const iw = window.innerWidth;
  const ih = window.innerHeight;
  const maxX = iw - GUIDE_FAB_W - GUIDE_FAB_MARGIN;
  const maxY = ih - GUIDE_FAB_H - GUIDE_FAB_MARGIN;
  const cx = cx0 + GUIDE_FAB_W / 2;
  const cy = cy0 + GUIDE_FAB_H / 2;
  const dLeft = cx;
  const dRight = iw - cx;
  const dTop = cy;
  const dBottom = ih - cy;

  let edge = 'left';
  let minD = dLeft;
  if (dRight < minD) {
    minD = dRight;
    edge = 'right';
  }
  if (dTop < minD) {
    minD = dTop;
    edge = 'top';
  }
  if (dBottom < minD) {
    edge = 'bottom';
  }

  switch (edge) {
    case 'left':
      return { x: GUIDE_FAB_MARGIN, y: Math.min(Math.max(GUIDE_FAB_MARGIN, cy0), maxY) };
    case 'right':
      return { x: maxX, y: Math.min(Math.max(GUIDE_FAB_MARGIN, cy0), maxY) };
    case 'top':
      return { x: Math.min(Math.max(GUIDE_FAB_MARGIN, cx0), maxX), y: GUIDE_FAB_MARGIN };
    case 'bottom':
      return { x: Math.min(Math.max(GUIDE_FAB_MARGIN, cx0), maxX), y: maxY };
    default:
      return { x: cx0, y: cy0 };
  }
}

function loadGuideFabPos() {
  try {
    const raw = localStorage.getItem(GUIDE_FAB_STORAGE_KEY);
    if (raw) {
      const p = JSON.parse(raw);
      if (typeof p.x === 'number' && typeof p.y === 'number') {
        return snapGuideFabToNearestEdge(p.x, p.y);
      }
    }
  } catch (_) { /* ignore */ }
  if (typeof window === 'undefined') {
    return { x: 0, y: 0 };
  }
  return snapGuideFabToNearestEdge(
    window.innerWidth - GUIDE_FAB_MARGIN - GUIDE_FAB_W,
    window.innerHeight - GUIDE_FAB_MARGIN - GUIDE_FAB_H
  );
}

function saveGuideFabPos(pos) {
  try {
    localStorage.setItem(GUIDE_FAB_STORAGE_KEY, JSON.stringify(pos));
  } catch (_) { /* ignore */ }
}

const guideFabPos = ref(typeof window !== 'undefined' ? loadGuideFabPos() : { x: 0, y: 0 });
const guideFabDragging = ref(false);
const guideFabStyle = computed(() => ({
  left: `${guideFabPos.value.x}px`,
  top: `${guideFabPos.value.y}px`,
  right: 'auto',
  bottom: 'auto',
}));

let guideFabPointerId = null;
let guideFabDragStartClient = { x: 0, y: 0 };
let guideFabDragStartPos = { x: 0, y: 0 };
let guideFabDragDidMove = false;
let guideFabSuppressClick = false;
const GUIDE_FAB_DRAG_THRESHOLD_PX = 6;

function onGuideFabPointerDown(e) {
  guideFabSuppressClick = false;
  if (window.matchMedia('(max-width: 640px)').matches || (e.pointerType === 'mouse' && e.button !== 0)) {
    return;
  }
  guideFabPointerId = e.pointerId;
  guideFabDragDidMove = false;
  guideFabDragStartClient = { x: e.clientX, y: e.clientY };
  guideFabDragStartPos = { ...guideFabPos.value };
  guideFabDragging.value = true;
  e.currentTarget.setPointerCapture?.(e.pointerId);
}

function onGuideFabPointerMove(e) {
  if (guideFabPointerId !== e.pointerId) {
    return;
  }
  const dx = e.clientX - guideFabDragStartClient.x;
  const dy = e.clientY - guideFabDragStartClient.y;
  if (Math.abs(dx) > GUIDE_FAB_DRAG_THRESHOLD_PX || Math.abs(dy) > GUIDE_FAB_DRAG_THRESHOLD_PX) {
    guideFabDragDidMove = true;
  }
  guideFabPos.value = clampGuideFabPos(guideFabDragStartPos.x + dx, guideFabDragStartPos.y + dy);
}

function onGuideFabPointerUp(e) {
  if (guideFabPointerId !== e.pointerId) {
    return;
  }
  try {
    e.currentTarget.releasePointerCapture?.(e.pointerId);
  } catch (_) { /* ignore */ }
  guideFabPointerId = null;
  guideFabDragging.value = false;
  const didDragFab = guideFabDragDidMove;
  guideFabDragDidMove = false;
  if (didDragFab) {
    guideFabSuppressClick = e.type === 'pointerup';
    guideFabPos.value = snapGuideFabToNearestEdge(guideFabPos.value.x, guideFabPos.value.y);
    saveGuideFabPos(guideFabPos.value);
  }
}

function onGuideFabClick(e) {
  const suppressReleaseClick = guideFabSuppressClick;
  guideFabSuppressClick = false;
  if (suppressReleaseClick && e.detail > 0) {
    e.preventDefault();
    e.stopPropagation();
    return;
  }
  guideTour.startTour('parent', { role: 'parent' });
}

function onWindowResizeGuideFab() {
  if (typeof window === 'undefined') {
    return;
  }
  guideFabPos.value = snapGuideFabToNearestEdge(guideFabPos.value.x, guideFabPos.value.y);
}

const active = ref('director');
const dashboardReturnContext = ref(null);
const currentBranch = ref(null); // Will be set after branches load
const currentBranchName = computed(() => {
  const branch = (branches.value || []).find((item) => Number(item?.id) === Number(currentBranch.value));
  return branch?.name?.split('(')[0]?.trim() || '';
});
const learningTargetRecordId = ref(null);
const learningTargetSession = ref(null);
const learningTargetStudentName = ref('');
const learningTargetStudentId = ref(null);
const learningTargetUnfilled = ref(null); // #4529 A: 待補評量 / 看未填評量 open 未填 on the scope their count used
const learningFeedbackFocusToken = ref(0);

// Sidebar collapse state (desktop)
const sidebarCollapsed = ref(localStorage.getItem('sidebar_collapsed') === 'true');

// ===== 主題模式（日間 / 夜間 / 系統） =====
const THEME_KEY = 'app_color_scheme';
const themeOptions = [
  { value: 'light',  icon: 'light_mode', label: '日間' },
  { value: 'dark',   icon: 'dark_mode', label: '夜間' },
  { value: 'system', icon: 'desktop_windows', label: '系統' },
];
const themePreference = ref(localStorage.getItem(THEME_KEY) || 'system');

function getSystemDark() {
  return window.matchMedia('(prefers-color-scheme: dark)').matches;
}
function applyTheme(pref) {
  const dark = pref === 'dark' || (pref === 'system' && getSystemDark());
  document.documentElement.setAttribute('data-theme', dark ? 'dark' : 'light');
}
function setTheme(pref) {
  themePreference.value = pref;
  localStorage.setItem(THEME_KEY, pref);
  applyTheme(pref);
}

// 監聽系統主題變化（當使用者選「系統」時即時跟隨）
const systemThemeMq = typeof window !== 'undefined' ? window.matchMedia('(prefers-color-scheme: dark)') : null;
function onSystemThemeChange() {
  if (themePreference.value === 'system') applyTheme('system');
}
applyTheme(themePreference.value);
function toggleSidebarCollapsed() {
  sidebarCollapsed.value = !sidebarCollapsed.value;
  localStorage.setItem('sidebar_collapsed', sidebarCollapsed.value);
}

// The bottom nav renders inline icons so its buttons stay usable if a font fails to load.
const mobileTabIcons = {
  apps: Grip,
  assignment: ClipboardList,
  calendar_today: CalendarDays,
  dashboard: LayoutDashboard,
  fact_check: ClipboardCheck,
  forum: MessagesSquare,
  groups: Users,
  space_dashboard: LayoutDashboard,
};
const topbarIcons = {
  notifications: Inbox,
  chat: MessagesSquare,
  bugs: MessageSquareText,
};
const showMoreMenu = ref(false);
const mobileMoreSearchQuery = ref('');
const mobileMoreSearchInput = ref(null);
const showSidebarMore = ref(false);
const globalSearchSurface = ref('desktop');
const globalSearchState = ref({ groups: [], loading: false, error: '' });
const globalSearchActiveIndex = ref(-1);
const globalSearchRequestGuard = createLatestRequestGuard();
let globalSearchTimer = null;
let globalSearchAbortController = null;
const mobileTabItems = computed(() => {
  return getMobileTabItems(role.value);
});
const mobileTabPages = computed(() => new Set(mobileTabItems.value.filter(t => t.page !== 'more').map(t => t.page)));
const initialTeacherIdForNav = ref(null);
const studentFocusIdForNav = ref(null);
const studentFocusCourseIdForNav = ref(null);
const studentFocusIntentForNav = ref('');
const studentRenewalsForNav = ref(null);
const calendarResetToken = ref(0);
const calendarInitialIntent = ref('');
const calendarInitialStudentId = ref(null);
const calendarInitialCourseId = ref(null);
const calendarInitialDate = ref('');
const assistantAction = shallowRef(null); // #6468: one lesson to open once, from the home-page assistant; `target` is the page it is for
const tuitionInitialTab = ref('');
const tuitionInitialStudentId = ref(null);
const tuitionInitialCourseId = ref(null);
const courseMgmtFocusStudentId = ref(null);
const courseMgmtFocusCourseId = ref(null);
const courseMgmtFocusSessionId = ref(null);
const courseMgmtFocusStudentName = ref('');
const courseMgmtFocusIntent = ref('');
const courseMgmtFocusSlot = ref(null); // 排課 or 補課 opens on this { date, startTime, endTime }
const bindingMgmtFocusStudentName = ref('');
const unreadNotificationCount = ref(0);
const urgentNotificationCount = ref(0);
const inboxNeedsAttentionCount = ref(0);
const inboxUrgentTotal = ref(0);
const inboxCountScopeKey = ref('');
const directorFocusWorkflowId = ref(null);
const directorFocusSection = ref(null);
const profileFocusTab = ref(null);
const badgeByType = ref({});
let unreadPollingTimer = null;
let _badgePollingPaused = false;

function _startBadgePolling() {
  if (retiredTab.value) return;
  _stopBadgePolling();
  _badgePollingPaused = false;

  const notifInterval = perfFlags.NOTIFICATION_POLL_INTERVAL;
  const pauseOnHidden = perfFlags.PAUSE_POLLING_ON_HIDDEN;

  // refreshUnreadNotifications refreshes every badge; separate timers for chat or feedback only asked the server twice.
  unreadPollingTimer = window.setInterval(() => {
    if (pauseOnHidden && document.visibilityState !== 'visible') return;
    if (_badgePollingPaused) return;
    quietly(refreshUnreadNotifications);
  }, notifInterval);
}

function _stopBadgePolling() {
  if (unreadPollingTimer) { clearInterval(unreadPollingTimer); unreadPollingTimer = null; }
}

function _onVisibilityChangeForPolling() {
  if (document.visibilityState === 'visible' && !_badgePollingPaused) {
    refreshUnreadNotifications();
  }
}


const unreadNotificationLabel = computed(() => {
  const n = inboxNeedsAttentionCount.value > 0 ? inboxNeedsAttentionCount.value : unreadNotificationCount.value;
  return n > 99 ? '99+' : String(n);
});
const unreadFeedbackCount = computed(() => Number(badgeByType.value.parent_feedback?.total || 0));

function getItemBadgeCount(item) {
  if (item?.page === 'notifications') {
    return inboxNeedsAttentionCount.value > 0 ? inboxNeedsAttentionCount.value : unreadNotificationCount.value;
  }
  if (!item?.badgeTypes?.length) return 0;
  return item.badgeTypes.reduce((sum, t) => sum + (badgeByType.value[t]?.total || 0), 0);
}
function isItemBadgeUrgent(item) {
  if (item?.page === 'notifications') return inboxUrgentTotal.value > 0; // red only for urgent_total
  if (!item?.badgeTypes?.length) return false;
  return item.badgeTypes.some((t) => (badgeByType.value[t]?.urgent || 0) > 0);
}

const buildTimeDisplay = computed(() => formatBuildTime(__APP_BUILD_TIME__));
const { updateAvailable, dismissed: updateDismissed, dismiss: dismissUpdate, reload: reloadForUpdate } = useUpdateChecker();

function onboardingUserId() {
  return session.value?.user?.id || userProfile.value?.id || '';
}

function saveRoleOnboardingState(status, stepIndex) {
  writeOnboardingState({
    role: role.value,
    userId: onboardingUserId(),
    status,
    stepIndex,
    version: ROLE_ONBOARDING_VERSION,
  });
}

function clearOnboardingPrompt() {
  onboardingLaunchOpen.value = false;
  onboardingPromptSteps.value = [];
  onboardingPromptState.value = null;
}

function beginPendingRoleOnboarding() {
  const steps = onboardingPromptSteps.value;
  const state = onboardingPromptState.value;
  clearOnboardingPrompt();
  return launchRoleOnboarding({ steps, state });
}

function restartRoleOnboarding() {
  const steps = onboardingPromptSteps.value;
  clearOnboardingPrompt();
  return launchRoleOnboarding({ steps, force: true });
}

function deferRoleOnboarding() {
  const state = onboardingPromptState.value;
  saveRoleOnboardingState('deferred', state?.status === 'in_progress' ? state.stepIndex : 0);
  onboardingAutoStarted = true;
  clearOnboardingPrompt();
}

function dismissOnboardingCompletion() {
  onboardingCompletionVisible.value = false;
  const homePage = isTeacher.value ? 'teacher-home' : 'director';
  if (active.value !== homePage) {
    setActivePage(homePage);
  }
}

function onFeatureMapNavigate(targetPage) {
  onboardingCompletionVisible.value = false;
  if (targetPage && active.value !== targetPage) {
    setActivePage(targetPage);
  }
}

function openFeatureMapModal() {
  document.querySelector('.account-menu')?.removeAttribute('open');
  onboardingCompletionVisible.value = true;
}

function launchRoleOnboarding({ steps = getRoleOnboardingSteps(role.value), state = null, force = false } = {}) {
  const initialIndex = force ? 0 : onboardingStartIndex(state, steps.length);
  if (active.value !== steps[initialIndex]?.page) {
    setActivePage(steps[initialIndex].page, { history: 'replace' });
  }
  const started = guideTour.startOnboarding(steps, {
    initialIndex,
    onNavigate: (page) => {
      if (active.value !== page) setActivePage(page, { history: 'replace' });
    },
    onProgress: (index) => saveRoleOnboardingState('in_progress', index),
    onComplete: (_step, index) => {
      saveRoleOnboardingState('completed', index);
      onboardingCompletionVisible.value = true;
    },
    onSkip: (_step, index) => saveRoleOnboardingState('skipped', index),
  });
  if (started) {
    onboardingAutoStarted = true;
    saveRoleOnboardingState('in_progress', guideTour.stepIndex.value);
  }
  return started;
}

function startRoleOnboarding({ force = false } = {}) {
  if (
    !session.value
    || isStandaloneParent.value
    || isPasswordChangeLocked.value
    || !isOnboardingRole(role.value)
    || guideTour.isOpen.value
  ) return false;

  const state = readOnboardingState({ role: role.value, userId: onboardingUserId() });
  if (!force && !shouldAutoStartOnboarding({
    state,
    firstLogin: !hadAppSessionBeforeLoad,
    version: ROLE_ONBOARDING_VERSION,
  })) return false;

  const steps = getRoleOnboardingSteps(role.value);
  if (!force) {
    onboardingPromptSteps.value = steps;
    onboardingPromptState.value = state;
    onboardingLaunchOpen.value = true;
    onboardingAutoStarted = true;
    return true;
  }
  document.querySelector('.account-menu')?.removeAttribute('open');
  onboardingPromptSteps.value = steps;
  onboardingPromptState.value = state;
  onboardingLaunchOpen.value = true;
  return true;
}

function isAutomatedBrowserSession() {
  return typeof navigator !== 'undefined' && Boolean(navigator.webdriver);
}

function maybeAutoStartOnboarding() {
  if (onboardingAutoStarted || onboardingLaunchOpen.value || !session.value || isPasswordChangeLocked.value) return;
  if (!isOnboardingRole(role.value) || isStandaloneParent.value) return;
  // UI Smoke hits production with WebDriver; skip auto launch so overlays do not
  // block nav/tab clicks (same rationale as release-nudge automated skip).
  if (isAutomatedBrowserSession()) return;
  nextTick(() => {
    nextTick(() => startRoleOnboarding());
  });
}

function onNavigateToSchedule({ teacherId, target }) {
  if (isPasswordChangeLocked.value) {
    active.value = 'profile';
    return;
  }
  initialTeacherIdForNav.value = teacherId ?? null;
  if (target === 'calendar') {
    setActivePage('calendar');
  } else {
    setActivePage('course-mgmt');
  }
}

const INBOX_DEEP_LINK_KEYS = ['page', 'section', 'workflow_id', 'branch_id'];

function authorizedNavigationPages() {
  const pages = new Set(['profile', 'release-notes']);
  navigationPages(sidebarNavGroups.value).forEach((page) => pages.add(page));
  [...toolbarItems.value, ...getTodoPages(role.value)].forEach((item) => pages.add(item.page));
  return pages;
}
const canOpenStudentCourseSessions = computed(() => authorizedNavigationPages().has('course-mgmt'));

function syncAppPageUrl(page, { mode = 'replace', preserveInboxContext = false, preserveCourseContext = false } = {}) {
  if (typeof window === 'undefined' || !window.history || !page) return;
  const params = new URLSearchParams(window.location.search);
  if (page !== 'tuition-collect' && ['payments', 'receipts'].includes(params.get('tab'))) {
    params.delete('tab');
  }
  if (!preserveInboxContext) {
    INBOX_DEEP_LINK_KEYS.forEach((key) => { if (key !== 'branch_id' || !preserveCourseContext) params.delete(key); });
  }
  if (!preserveCourseContext) COURSE_FOCUS_QUERY_KEYS.forEach(key => params.delete(key));
  const nextUrl = buildAppPageUrl({
    pathname: window.location.pathname,
    search: params.toString(),
    hash: window.location.hash,
    page,
  });
  const currentUrl = `${window.location.pathname}${window.location.search}${window.location.hash}`;
  if (currentUrl === nextUrl) return;
  const state = { ...(window.history.state || {}), appPage: page };
  const update = mode === 'push' ? window.history.pushState : window.history.replaceState;
  update.call(window.history, state, '', nextUrl);
}

function applyDeepLinkFromUrl() {
  try {
    const { page, section, workflowId, branchId } = parseInboxDeepLinkSearch(window.location.search);
    if (branchId) {
      const choices = isTeacher.value ? teacherBranches.value : branches.value;
    const safe = resolveAuthorizedBranchId(branchId, choices.map((b) => b.id), { allowAny: role.value === 'super_admin' });
      if (safe) currentBranch.value = safe;
    }
    const authorizedPages = authorizedNavigationPages();
    const linkedPage = deepLinkTargetPage(window.location.search);
    const requestedPage = navigationTarget(linkedPage);
    if (requestedPage && !authorizedPages.has(requestedPage)) {
      const ctx = routeContextSwitch(requestedPage);
      if (ctx.action === 'switch') {
        void autoSwitchForPage(linkedPage, ctx.context);
        return;
      }
    }
    const appPage = parseAppPage(window.location.search, authorizedPages);
    const courseFocus = appPage === 'course-mgmt' ? parseCourseFocusSearch(window.location.search) : null;
    if (appPage === 'course-mgmt') {
      clearCourseMgmtNavigationContext();
      if (courseFocus) {
        courseMgmtFocusStudentId.value = courseFocus.studentId;
        courseMgmtFocusCourseId.value = courseFocus.courseId;
        courseMgmtFocusIntent.value = 'lessons';
      }
    }
    let resolvedPage = appPage;
    if ((page === 'notifications' || page === 'director') && authorizedPages.has(page)) resolvedPage = page;
    if (authorizedPages.has('director') && (page === 'director' || workflowId)) {
      directorFocusSection.value = section || (workflowId ? 'exception-workflows' : null);
      directorFocusWorkflowId.value = workflowId;
      if (workflowId && authorizedPages.has('director')) resolvedPage = 'director';
    } else {
      directorFocusSection.value = null;
      directorFocusWorkflowId.value = null;
    }
    if (resolvedPage === 'tuition-collect') {
      const tab = new URLSearchParams(window.location.search).get('tab');
      if (tab === 'payments' || tab === 'receipts') {
        clearTuitionNavigationContext();
        tuitionInitialTab.value = tab;
      }
    }
    if (resolvedPage) active.value = retiredPageTarget(resolvedPage);
    syncAppPageUrl(active.value, {
      mode: 'replace',
      preserveCourseContext: Boolean(courseFocus),
      preserveInboxContext: authorizedPages.has('director')
        && (page === 'notifications' || page === 'director' || Boolean(workflowId)),
    });
  } catch { /* ignore */ }
}

function onPopStateDeepLink() {
  applyDeepLinkFromUrl();
}

function normalizeNavigationId(value) {
  const id = Number(value);
  return Number.isSafeInteger(id) && id > 0 ? id : null;
}

function clearCalendarNavigationContext() {
  calendarInitialStudentId.value = null;
  calendarInitialCourseId.value = null;
  calendarInitialDate.value = '';
}

// A moved page (當月學收 → 帳務中心 > 月對帳表): its menu tab, old ?app_page= links and bookmarks open the new place.
function navigationTarget(page) {
  return MOVED_PAGES[page]?.page ?? page;
}

function retiredPageTarget(page) {
  const moved = MOVED_PAGES[page];
  if (!moved) return page;
  tuitionInitialTab.value = moved.tab;
  return moved.page;
}

function clearTuitionNavigationContext() {
  tuitionInitialStudentId.value = null;
  tuitionInitialCourseId.value = null;
  tuitionInitialTab.value = '';
}

function onNavigateFromNotifications(payload = {}) {
  const {
    target,
    recordId,
    studentId,
    courseId,
    date,
    focus,
    section,
    workflowId,
    intent,
    studentName,
    teacherId,
  } = payload;
  if (isPasswordChangeLocked.value) {
    active.value = 'profile';
    return;
  }
  if (!target) return;
  const nextDashboardReturnContext = createDashboardReturnContext({
    fromPage: active.value,
    target,
    studentId,
    courseId,
  });
  assistantAction.value = payload.action ? { ...payload.action, target } : null;
  if (target === 'calendar') {
    calendarResetToken.value += 1;
    initialTeacherIdForNav.value = normalizeNavigationId(teacherId);
    calendarInitialIntent.value = intent || '';
    calendarInitialStudentId.value = normalizeNavigationId(studentId);
    calendarInitialCourseId.value = normalizeNavigationId(courseId);
    calendarInitialDate.value = typeof date === 'string' ? date.slice(0, 10) : '';
  } else {
    calendarInitialIntent.value = '';
    initialTeacherIdForNav.value = null;
    clearCalendarNavigationContext();
  }
  if (target === 'tuition-collect') {
    tuitionInitialTab.value = intent || '';
    tuitionInitialStudentId.value = normalizeNavigationId(studentId);
    tuitionInitialCourseId.value = normalizeNavigationId(courseId);
  } else {
    clearTuitionNavigationContext();
  }
  if (target === 'learning' && recordId) {
    learningTargetRecordId.value = Number(recordId);
  } else {
    learningTargetRecordId.value = null;
  }
  learningTargetStudentName.value = target === 'learning' ? String(studentName || '').trim() : '';
  learningTargetStudentId.value = target === 'learning' && !payload.onlyUnfilled ? normalizeNavigationId(studentId) : null;
  learningTargetUnfilled.value = unfilledTargetFromNav(payload, currentBranch.value);
  // An explicit 未填 request (dashboard card, student shortcut) drops a stale 家長回饋 intent (Codex #5774 P2).
  if (learningTargetUnfilled.value) learningFeedbackFocusToken.value = 0;
  studentRenewalsForNav.value = target === 'students' && active.value === 'tuition-collect'
    && intent === 'renew-selection' && payload.selection?.branchId === Number(currentBranch.value)
    ? payload.selection : null;
  if (target === 'students') {
    const normalizedStudentId = Number(studentId);
    const normalizedCourseId = Number(courseId);
    studentFocusIdForNav.value = Number.isSafeInteger(normalizedStudentId) && normalizedStudentId > 0
      ? normalizedStudentId
      : null;
    studentFocusCourseIdForNav.value = Number.isSafeInteger(normalizedCourseId) && normalizedCourseId > 0
      ? normalizedCourseId
      : null;
    studentFocusIntentForNav.value = typeof intent === 'string' ? intent : '';
  } else {
    studentFocusIdForNav.value = null;
    studentFocusCourseIdForNav.value = null;
    studentFocusIntentForNav.value = '';
  }
  if (target === 'course-mgmt') {
    courseMgmtFocusStudentId.value = normalizeNavigationId(studentId);
    courseMgmtFocusCourseId.value = normalizeNavigationId(courseId);
    courseMgmtFocusSessionId.value = intent === 'lessons' ? normalizeNavigationId(payload.sessionId) : null;
    courseMgmtFocusStudentName.value = typeof studentName === 'string' ? studentName.trim() : '';
    courseMgmtFocusIntent.value = typeof intent === 'string' ? intent : '';
    courseMgmtFocusSlot.value = ['manual-session', 'quick-add'].includes(intent) && date ? { date, startTime: payload.startTime, endTime: payload.endTime } : null;
    if (teacherId != null && teacherId !== '') {
      initialTeacherIdForNav.value = normalizeNavigationId(teacherId);
    }
  } else {
    clearCourseMgmtNavigationContext();
  }
  if (target === 'binding-management') {
    bindingMgmtFocusStudentName.value = typeof studentName === 'string'
      ? studentName.trim()
      : '';
  } else {
    bindingMgmtFocusStudentName.value = '';
  }
  if (target === 'learning' && focus === 'feedback') {
    learningFeedbackFocusToken.value += 1;
  }
  if (target === 'director') {
    directorFocusSection.value = section || 'exception-workflows';
    directorFocusWorkflowId.value = workflowId ? Number(workflowId) : null;
    try {
      const q = buildInboxDeepLinkQuery({
        page: 'director',
        section: directorFocusSection.value,
        workflowId: directorFocusWorkflowId.value,
        branchId: currentBranch.value,
      });
      // Preserve unrelated query keys.
      const cur = new URLSearchParams(window.location.search);
      for (const [k, v] of q.entries()) cur.set(k, v);
      if (!directorFocusWorkflowId.value) cur.delete('workflow_id');
      window.history.pushState({ page: 'director', workflowId: directorFocusWorkflowId.value }, '', `${window.location.pathname}?${cur}${window.location.hash || ''}`);
    } catch { /* ignore */ }
  } else {
    directorFocusSection.value = null;
    directorFocusWorkflowId.value = null;
  }
  profileFocusTab.value = (target === 'profile' && ['notifications', 'ai'].includes(section)) ? section : null;
  setActivePage(target, {
    history: target === 'director' ? 'replace' : 'push',
    preserveInboxContext: target === 'director',
  });
  dashboardReturnContext.value = nextDashboardReturnContext;
}

function onNavigateFromCourseManagement(payload) {
  if (typeof payload === 'string') {
    setActivePage(payload);
    return;
  }
  onNavigateFromNotifications(payload || {});
}

function clearStudentNavigationContext() {
  studentRenewalsForNav.value = null;
  studentFocusIdForNav.value = null;
  studentFocusCourseIdForNav.value = null;
  studentFocusIntentForNav.value = '';
}

function clearCourseMgmtNavigationContext() {
  courseMgmtFocusStudentId.value = null;
  courseMgmtFocusCourseId.value = null;
  courseMgmtFocusSessionId.value = null;
  courseMgmtFocusStudentName.value = '';
  courseMgmtFocusIntent.value = '';
  courseMgmtFocusSlot.value = null;
}

let skipNavSfxOnce = false;

function onNavigateLearningFromTeacherHome(payload = {}) {
  const targetBranchId = Number(payload?.branchId || 0);
  if (isTeacher.value && targetBranchId > 0 && !teacherBranches.value.some(b => b.id === targetBranchId)) return;
  if (targetBranchId > 0) {
    currentBranch.value = targetBranchId;
  }
  if (payload?.listOnly) {
    learningTargetRecordId.value = null;
    learningTargetSession.value = null;
  } else {
    learningTargetRecordId.value = payload?.recordId || null;
    // 帶上目標分校：補填提醒可跨分校，currentBranch 的 prop 更新與 target 的 watcher
    // 可能同 tick 競態；讓 LearningRecordsPage 用此分校查課次，避免查無該堂。(#54 / #82)
    learningTargetSession.value = payload?.classSessionId
      ? {
          classSessionId: payload.classSessionId,
          sessionDate: payload.sessionDate,
          branchId: targetBranchId > 0 ? targetBranchId : null,
        }
      : null;
  }
  if (payload?.focus === 'awaiting_reply' || payload?.focus === 'feedback') {
    learningFeedbackFocusToken.value += 1;
  }
  const isTaskJump = !payload?.listOnly
    && Boolean(payload?.classSessionId || payload?.recordId);
  if (isTaskJump) {
    playUiSfx('action');
    skipNavSfxOnce = true;
  }
  setActivePage('learning');
}

function openSubmittedBug(bugId) {
  focusBugId.value = bugId || null;
  setActivePage('bugs');
}

function clearBugNavigationContext() {
  focusBugId.value = null;
}

function onNavigateExamFromTeacherHome(payload = {}) {
  const roundId = payload?.examRoundId ?? payload?.exam_round_id ?? null;
  const campusId = Number(payload?.campusId ?? payload?.campus_id ?? 0);
  if (isTeacher.value && campusId > 0 && !teacherBranches.value.some(b => b.id === campusId)) return;
  examFocusRoundId.value = roundId || null;
  if (campusId > 0 && Number(currentBranch.value) !== campusId) {
    try { localStorage.setItem('app_branch', String(campusId)); } catch { /* ignore */ }
    currentBranch.value = campusId;
  }
  setActivePage('exam-grades');
}

function clearExamNavigationContext() {
  examFocusRoundId.value = null;
}

// Pages wrapped in <KeepAlive> in the template: their state survives a switch away and back.
const KEEP_ALIVE_PAGES = new Set(['director', 'course-mgmt', 'students', 'tuition-collect', 'calendar']);
const pageScroll = new Map();
// Remount the outer cache so a visit to A → B → A does not revive an old editor.
const pageCacheRevision = ref(0);

function setActivePage(page, { history = 'push', preserveInboxContext = false } = {}) {
  if (page === 'truefit') {
    openTrueFitWorkspace();
    return;
  }
  const routeCtx = routeContextSwitch(navigationTarget(page));
  if (routeCtx.action === 'switch') {
    void autoSwitchForPage(page, routeCtx.context);
    return;
  }
  page = retiredPageTarget(page);
  closeSidebarMore(false);
  closeMoreMenu(false);
  dashboardReturnContext.value = null;
  if (page !== 'students') clearStudentNavigationContext();
  if (page !== 'calendar') clearCalendarNavigationContext(); if (assistantAction.value?.target !== page) assistantAction.value = null;
  if (page !== 'tuition-collect') clearTuitionNavigationContext();
  if (page !== 'course-mgmt') clearCourseMgmtNavigationContext();
  if (page !== 'bugs') clearBugNavigationContext();
  if (page !== 'exam-grades') clearExamNavigationContext();
  const prev = active.value;
  if (isPasswordChangeLocked.value && page !== 'profile') {
    active.value = 'profile';
    syncAppPageUrl('profile', { mode: 'replace' });
    if (prev !== 'profile') {
      if (skipNavSfxOnce) {
        skipNavSfxOnce = false;
      } else {
        playUiSfx('nav');
      }
    }
    return;
  }
  if (page === 'calendar') {
    calendarResetToken.value += 1;
  }
  active.value = page;
  if (history !== 'none') {
    syncAppPageUrl(page, { mode: history, preserveInboxContext });
  }
  if (typeof window !== 'undefined' && typeof window.scrollTo === 'function') {
    const mainEl = document.querySelector('.main-content');
    // Kept-alive pages keep their list position: remember it on the way out, put it back on the way in.
    if (KEEP_ALIVE_PAGES.has(prev)) pageScroll.set(prev, { y: window.scrollY, main: mainEl?.scrollTop || 0 });
    try {
      window.scrollTo({ top: 0, behavior: 'instant' });
    } catch {
      // jsdom fallback
    }
    if (mainEl) mainEl.scrollTop = 0;
    const saved = page !== prev && KEEP_ALIVE_PAGES.has(page) ? pageScroll.get(page) : null;
    if (saved) {
      nextTick(() => {
        try { window.scrollTo({ top: saved.y, behavior: 'instant' }); } catch { /* jsdom */ }
        const el = document.querySelector('.main-content');
        if (el) el.scrollTop = saved.main;
      });
    }
  }
  if (page !== prev) {
    if (skipNavSfxOnce) {
      skipNavSfxOnce = false;
    } else {
      playUiSfx('nav');
    }
  } else if (skipNavSfxOnce && page === prev) {
    skipNavSfxOnce = false;
  }
  if (page === 'release-notes') {
    markReleaseNotesSeen();
  }
  if (page === 'learning') {
    mergeParentFeedbackBadge();
    mergeTeacherLearningPendingBadge();
    if (isTeacher.value) {
      window.dispatchEvent(new CustomEvent('alltrue-teacher-learning-progress-refresh'));
    }
  }
  if (page === 'teacher-home' && isTeacher.value) {
    window.dispatchEvent(new CustomEvent('alltrue-teacher-learning-progress-refresh'));
  }
}

function returnToDashboard() {
  const context = dashboardReturnContext.value;
  if (context?.page === 'course-mgmt') {
    onNavigateFromNotifications({
      target: 'course-mgmt',
      studentId: context.studentId,
      courseId: context.courseId,
    });
    return;
  }
  setActivePage('director');
}

function isNavItemDisabled(page) {
  return isPasswordChangeLocked.value && page !== 'profile';
}

function onUnreadChange(count) {
  if (typeof count === 'number') { unreadNotificationCount.value = Number(count || 0); return; }
  if (count && typeof count === 'object') {
    unreadNotificationCount.value = Number(count.unread ?? 0);
    if (count.urgentTotal != null) {
      inboxUrgentTotal.value = Number(count.urgentTotal || 0);
      urgentNotificationCount.value = inboxUrgentTotal.value;
    } else {
      urgentNotificationCount.value = Number(count.urgent ?? 0);
    }
    if (count.needsAttention != null) inboxNeedsAttentionCount.value = Number(count.needsAttention || 0);
  }
}

// Prefer role from session (set by backend at login); profile API only returns teachers, so directors/super_admin would get wrong role otherwise
const role = computed(() => session.value?.user?.role ?? userProfile.value?.role ?? 'student');
const isDirector = computed(() => isDirectorRole(role.value));
const isTeacher = computed(() => role.value === 'teacher');
const heldReport = useHeldReportRequest(() => {
  if (!session.value || isStandaloneParent.value || !(isDirector.value || isTeacher.value)) return null;
  return [getSessionUserId(session.value), role.value, currentBranch.value, active.value].join('|');
});
const showStaffModeSwitch = computed(() => canSwitchStaffMode(staffCapabilities.value));

const branchNameById = computed(() => Object.fromEntries(
  (branches.value || []).map((b) => [b.id, String(b.name || '').split('(')[0].trim()]),
));

// Route-implied context (#2908): a page that needs a held-but-inactive context switches
// automatically with a visible toast. Users without both capabilities never get here.
function routeContextSwitch(page) {
  return resolveRouteContext({
    required: requiredContextForPage(page),
    active: isDirector.value ? 'director' : role.value,
    capabilities: staffCapabilities.value,
  });
}
async function autoSwitchForPage(page, context) {
  await switchStaffMode(context, { page });
  toast.info(`已切換為${context === 'director' ? '主任' : '老師'}模式`);
}

async function switchStaffMode(nextMode, { page = null } = {}) {
  if (!canSwitchStaffMode(staffCapabilities.value) || !sessionCurrent()) return;
  const normalized = writeActingAs(nextMode);
  if (!normalized || normalized === role.value) return;
  const revision = beginAuthRevision();
  directorBranchAuthorization.reset();
  resetTrueFitBackendFlag();
  if (session.value?.user) {
    session.value.user.role = normalized;
    if (normalized === 'teacher') session.value.user.campuses = [];
    localStorage.setItem('alltrue_session', JSON.stringify(session.value));
  }
  if (userProfile.value) {
    userProfile.value = { ...userProfile.value, role: normalized, branch_ids: null };
  }
  const home = normalized === 'teacher' ? 'teacher-home' : 'director';
  // The synchronous role watcher discarded the previous visit. Resolve only the
  // authorized shortcut's static tab now, before the URL loses its original page.
  active.value = page && authorizedNavigationPages().has(navigationTarget(page)) ? retiredPageTarget(page) : home;
  // URL must match the new context before /me reload re-reads it, or the deep-link
  // handler would see a page from the old mode and switch straight back.
  syncAppPageUrl(active.value, {
    mode: page ? 'push' : 'replace',
    preserveInboxContext: Boolean(page) && hasInboxDeepLink(window.location.search),
    preserveCourseContext: page === 'course-mgmt' && Boolean(parseCourseFocusSearch(window.location.search)),
  });
  await fetchProfile(getSessionUserId(session.value), revision);
  if (!isCurrentAuth(revision) || !sessionCurrent()) return;
  if (normalized === 'director') await ensureDirectorBranches();
}

const isPasswordChangeLocked = computed(() => {
  const fromSession = session.value?.user?.must_change_password;
  const fromProfile = userProfile.value?.must_change_password;
  return Boolean(fromSession || fromProfile);
});

// ── #769 敏感頁 PIN 二次驗證（Phase B 前端 gate）─────────────────────────
// 受保護 active 頁（後端 require_pin 為真正邊界，此處為 UX gate）。
// 純判定邏輯與常數集中於 lib/pinGate.js（有單元測試）。
const pinUnlocked = ref(false);
const pinSoftSkip = ref(false);             // soft：本 session 未設 PIN 者選擇略過
let pinUnlockTimer = null;
let pinIdleTimer = null;
let pinHiddenAt = 0;

// 進受保護頁、未解鎖、未 soft 略過 → 掛 PinLockModal 並擋住內容。
const pinModalActive = computed(() => shouldShowPinModal({
  page: active.value,
  role: role.value,
  hasSession: Boolean(session.value),
  passwordLocked: isPasswordChangeLocked.value,
  unlocked: pinUnlocked.value,
  softSkip: pinSoftSkip.value,
}));

function onPinUnlocked() {
  pinUnlocked.value = true;
  pinSoftSkip.value = false;
  if (pinUnlockTimer) clearTimeout(pinUnlockTimer);
  pinUnlockTimer = window.setTimeout(() => { pinUnlocked.value = false; }, PIN_UNLOCK_TTL_MS);
  schedulePinIdleLock();
}

function onPinSkip() {
  pinSoftSkip.value = true;
}

function onPinDismiss() {
  // 不可停在受保護內容上 → 退回安全頁。
  active.value = isDirector.value ? 'director' : 'calendar';
}

async function lockPinNow() {
  const wasUnlocked = pinUnlocked.value;
  pinUnlocked.value = false;
  pinSoftSkip.value = false;
  if (pinUnlockTimer) { clearTimeout(pinUnlockTimer); pinUnlockTimer = null; }
  if (pinIdleTimer) { clearTimeout(pinIdleTimer); pinIdleTimer = null; }
  if (!wasUnlocked) return;
  // 清後端 pin_verified_until（fire-and-forget）。
  try {
    const token = session.value?.access_token;
    if (!token) return;
    const baseUrl = import.meta.env.VITE_API_BASE || '/api';
    await fetch(`${baseUrl}/v1/me/pin/lock`, {
      method: 'POST',
      headers: { Authorization: `Bearer ${token}`, Accept: 'application/json' },
      keepalive: true,
    });
  } catch (_) { /* ignore */ }
}

function schedulePinIdleLock() {
  if (pinIdleTimer) { clearTimeout(pinIdleTimer); pinIdleTimer = null; }
  if (!pinUnlocked.value) return;
  pinIdleTimer = window.setTimeout(() => { lockPinNow(); }, PIN_IDLE_LOCK_MS);
}

function onPinActivity() {
  if (pinUnlocked.value) schedulePinIdleLock();
}

function onPinVisibilityChange() {
  if (typeof document === 'undefined') return;
  if (document.visibilityState === 'hidden') {
    pinHiddenAt = Date.now();
  } else if (shouldBlurLock(pinUnlocked.value, pinHiddenAt, Date.now())) {
    lockPinNow();
    pinHiddenAt = 0;
  } else {
    pinHiddenAt = 0;
  }
}

watch(
  () => ({
    uid: session.value?.user?.id,
    teacher: isTeacher.value,
    locked: isPasswordChangeLocked.value,
  }),
  ({ uid, teacher, locked }) => {
    if (!uid || !teacher || locked) return;
    try {
      recordTeacherVisitToday();
    } catch {
      /* ignore */
    }
  },
  { immediate: true },
);
const roleLabel = computed(() => {
  if (role.value === 'super_admin') return '超級管理員 Super Admin';
  if (isDirector.value) return '主任 Director';
  if (isTeacher.value) return '老師 Teacher';
  return role.value;
});
const avatarLetter = computed(() => {
  const name = userProfile.value?.username || session.value?.user?.name || 'U';
  return name.charAt(0).toUpperCase();
});
const avatarUrl = computed(() => userProfile.value?.avatar_url || '');

const sidebarGroupOpen = ref({});
const toolbarItems = computed(() => getToolbarItems(role.value));
const sidebarNavGroups = computed(() => getNavigationGroups(role.value, {
  admissionsEnabled: perfFlags.ADMISSIONS_FUNNEL_V1,
  truefitEnabled: isTrueFitFeatureEnabled(),
  partTime: userProfile.value?.employment_type === 'part_time',
}));
const mobileMoreFilteredGroups = computed(() => {
  const q = mobileMoreSearchQuery.value.trim().toLowerCase();
  return sidebarNavGroups.value
    .map(group => ({
      ...group,
      items: group.items.filter(item => {
        if (mobileTabPages.value.has(item.page)) return false;
        if (!q) return true;
        return item.label.toLowerCase().includes(q)
          || (group.title && group.title.toLowerCase().includes(q));
      }),
    }))
    .filter(group => group.items.length > 0);
});
// Hub items (報表與薪資 / 設定 / 系統管理) show their tabs above the active page; each tab is still its own ?app_page= key.
const activeNavItem = computed(() => findNavItem(sidebarNavGroups.value, active.value));
const activeReportPageLabel = computed(() => activeNavItem.value?.tabs?.find(tab => tab.page === active.value)?.label
  || activeNavItem.value?.label
  || [...toolbarItems.value, ...getTodoPages(role.value)].find(item => item.page === active.value)?.label
  || '');
const activeHub = computed(() => (activeNavItem.value?.tabs ? activeNavItem.value : null));
const isNavItemActive = (item) => item.page === active.value || Boolean(item.tabs?.some(tab => tab.page === active.value));
const sidebarPrimaryGroups = computed(() => sidebarNavGroups.value.filter(group => group.primary !== false));
const sidebarMoreGroups = computed(() => sidebarNavGroups.value.filter(group => group.primary === false));
const sidebarMoreTriggerInfo = computed(() => sidebarMoreTrigger(sidebarNavGroups.value));
const sidebarMoreSearchQuery = ref('');
const sidebarMoreSearchInput = ref(null);
const sidebarMoreFilteredGroups = computed(() => {
  const q = sidebarMoreSearchQuery.value.trim().toLowerCase();
  if (!q) return sidebarMoreGroups.value;
  return sidebarMoreGroups.value
    .map(group => ({
      ...group,
      items: group.items.filter(item =>
        item.label.toLowerCase().includes(q) ||
        (group.title && group.title.toLowerCase().includes(q))
      ),
    }))
    .filter(group => group.items.length > 0);
});

const activeGlobalSearchQuery = computed(() => globalSearchSurface.value === 'mobile'
  ? mobileMoreSearchQuery.value
  : sidebarMoreSearchQuery.value);
const globalSearchEntityGroups = computed(() => globalSearchState.value.groups || []);
const activeGlobalSearchFeatureGroups = computed(() => {
  const query = activeGlobalSearchQuery.value.trim().toLowerCase();
  if (!query) {
    return globalSearchSurface.value === 'mobile'
      ? mobileMoreFilteredGroups.value
      : sidebarMoreFilteredGroups.value;
  }
  // Search finds a hub's tabs directly (e.g. 兼職薪資) rather than only the hub name.
  return sidebarNavGroups.value
    .map(group => ({
      ...group,
      items: group.items
        .flatMap(item => (item.tabs ? item.tabs.map(tab => ({ ...item, ...tab, tabs: undefined })) : [item]))
        .filter(item => item.label.toLowerCase().includes(query)
          || (group.title && group.title.toLowerCase().includes(query))),
    }))
    .filter(group => group.items.length > 0);
});
const globalSearchLoading = computed(() => globalSearchState.value.loading);
const globalSearchError = computed(() => globalSearchState.value.error);
const globalSearchItems = computed(() => [
  ...globalSearchEntityGroups.value.flatMap(group => (group.items || []).map(item => ({ kind: 'entity', item }))),
  ...activeGlobalSearchFeatureGroups.value.flatMap(group => (group.items || []).map(item => ({ kind: 'feature', item }))),
]);

function clearGlobalSearchRequest() {
  if (globalSearchTimer) {
    clearTimeout(globalSearchTimer);
    globalSearchTimer = null;
  }
  if (globalSearchAbortController) {
    globalSearchAbortController.abort();
    globalSearchAbortController = null;
  }
}

function scheduleGlobalSearch(query, { immediate = false } = {}) {
  clearGlobalSearchRequest();
  const requestId = globalSearchRequestGuard.next();
  const normalized = String(query || '').trim();
  globalSearchActiveIndex.value = -1;
  if (normalized.length < MIN_QUERY_LENGTH || !session.value?.access_token) {
    globalSearchState.value = { groups: [], loading: false, error: '' };
    return;
  }

  const run = async () => {
    const controller = new AbortController();
    globalSearchAbortController = controller;
    globalSearchState.value = { groups: [], loading: true, error: '' };
    try {
      const result = await fetchGlobalSearch(normalized, session.value.access_token, { signal: controller.signal });
      if (!globalSearchRequestGuard.isCurrent(requestId)) return;
      globalSearchState.value = { groups: result.groups, loading: false, error: '' };
      globalSearchActiveIndex.value = -1; // results go in above the features: a kept index would now point at a person
    } catch (error) {
      if (error?.name === 'AbortError' || !globalSearchRequestGuard.isCurrent(requestId)) return;
      globalSearchState.value = { groups: [], loading: false, error: 'search_failed' };
    } finally {
      if (globalSearchRequestGuard.isCurrent(requestId)) globalSearchAbortController = null;
    }
  };
  if (immediate) run();
  else globalSearchTimer = window.setTimeout(run, 220);
}

function retryGlobalSearch() {
  scheduleGlobalSearch(activeGlobalSearchQuery.value, { immediate: true });
}

function onGlobalSearchKeydown(event) {
  if (event.key === 'Escape') {
    if (globalSearchSurface.value === 'mobile') closeMoreMenu();
    else closeSidebarMore();
    return;
  }
  if (!['ArrowDown', 'ArrowUp', 'Enter'].includes(event.key)) return;
  const items = globalSearchItems.value;
  if (items.length === 0) return;
  event.preventDefault();
  if (event.key === 'ArrowDown') {
    globalSearchActiveIndex.value = (globalSearchActiveIndex.value + 1) % items.length;
    return;
  }
  if (event.key === 'ArrowUp') {
    globalSearchActiveIndex.value = (globalSearchActiveIndex.value - 1 + items.length) % items.length;
    return;
  }
  const index = globalSearchActiveIndex.value >= 0 ? globalSearchActiveIndex.value : (items.length === 1 ? 0 : -1);
  if (index >= 0) onGlobalSearchSelect(items[index]);
}

function onGlobalSearchSelect(selection) {
  const kind = selection?.kind;
  const item = selection?.item;
  if (!item) return;
  if (kind === 'feature') {
    setActivePage(item.page);
    return;
  }
  const calendarTarget = { target: 'calendar' };
  if (item.type === 'student') {
    onNavigateFromNotifications(isDirector.value
      ? { target: 'students', studentId: item.student_id }
      : { ...calendarTarget, studentId: item.student_id });
    return;
  }
  if (item.type === 'teacher') {
    onNavigateFromNotifications({ ...calendarTarget, teacherId: item.teacher_id });
    return;
  }
  if (item.type === 'course') {
    const payload = {
      ...calendarTarget,
      studentId: item.student_id,
      courseId: item.course_id,
      teacherId: item.teacher_id,
      date: item.session_date || '',
    };
    onNavigateFromNotifications(isDirector.value
      ? { target: 'course-mgmt', studentId: item.student_id, studentName: item.student_name, teacherId: item.teacher_id }
      : payload);
  }
}

watch(sidebarMoreSearchQuery, (query) => {
  if (globalSearchSurface.value === 'desktop') scheduleGlobalSearch(query);
});
watch(mobileMoreSearchQuery, (query) => {
  if (globalSearchSurface.value === 'mobile') scheduleGlobalSearch(query);
});
const activeInSidebarMore = computed(() => sidebarMoreGroups.value.some(
  group => group.items.some(item => item.page === active.value),
));
const activeSidebarMoreLabel = computed(() => {
  for (const group of sidebarMoreGroups.value) {
    const item = group.items.find(i => i.page === active.value);
    if (item) return item.label;
  }
  return '';
});
const globalSearchShortcutLabel = /Mac|iPhone|iPad/i.test(navigator.userAgent) ? '⌘K' : 'Ctrl+K';
const sidebarBranchOptions = computed(() => {
  if (isDirector.value) return branches.value;
  if (isTeacher.value) return teacherBranches.value;
  return [];
});
const sidebarMoreBadgeCount = computed(() => sidebarMoreGroups.value.reduce(
  (sum, group) => sum + group.items.reduce((groupSum, item) => groupSum + getItemBadgeCount(item), 0),
  0,
));

function toggleSidebarMore() {
  if (showSidebarMore.value) {
    closeSidebarMore();
    return;
  }
  globalSearchSurface.value = 'desktop';
  showSidebarMore.value = true;
  sidebarMoreSearchQuery.value = '';
  nextTick(() => {
    sidebarMoreSearchInput.value?.focus();
  });
}

function closeSidebarMore(restoreFocus = true) {
  const wasOpen = showSidebarMore.value;
  showSidebarMore.value = false;
  sidebarMoreSearchQuery.value = '';
  if (restoreFocus && wasOpen) {
    nextTick(() => document.querySelector('#sidebar-more-trigger')?.focus());
  }
}

function toggleMoreMenu() {
  if (showMoreMenu.value) {
    closeMoreMenu();
    return;
  }
  globalSearchSurface.value = 'mobile';
  mobileMoreSearchQuery.value = '';
  showMoreMenu.value = true;
}

function closeMoreMenu(restoreFocus = true) {
  const wasOpen = showMoreMenu.value;
  showMoreMenu.value = false;
  mobileMoreSearchQuery.value = '';
  if (restoreFocus && wasOpen) {
    nextTick(() => document.querySelector('#mobile-more-trigger')?.focus());
  }
}

function isSidebarGroupOpen(group) {
  return Object.prototype.hasOwnProperty.call(sidebarGroupOpen.value, group.key)
    ? sidebarGroupOpen.value[group.key]
    : group.defaultOpen !== false;
}

function onSidebarGroupToggle(key, event) {
  sidebarGroupOpen.value = { ...sidebarGroupOpen.value, [key]: event.target.open };
}

/** 底欄「更多」：加總未固定在底欄的選項之未讀（含主任收件匣）。 */
const moreMenuBadgeCount = computed(() => {
  let sum = 0;
  for (const group of sidebarNavGroups.value) {
    for (const item of group.items) {
      if (!mobileTabPages.value.has(item.page)) {
        sum += getItemBadgeCount(item);
      }
    }
  }
  return sum;
});

function getMobileTabBadgeCount(tab) {
  if (tab?.page === 'more') return moreMenuBadgeCount.value;
  return getItemBadgeCount(tab);
}

/** 「更多」抽屜內單一列的 badge（收件匣用 needs_attention，非單純未讀）。 */
function getMoreSheetItemBadgeCount(item) {
  return getItemBadgeCount(item);
}

// Only the current /me can authorize the teacher. The public directory supplies names, never membership.
const teacherScopeLoading = computed(() => isTeacher.value && !Array.isArray(userProfile.value?.branch_ids));
const teacherProfileError = ref(false);
const teacherScopeFailed = computed(() => teacherScopeLoading.value && teacherProfileError.value);
function retryTeacherScope() {
  if (!teacherScopeFailed.value || !sessionCurrent()) return;
  void fetchProfile(getSessionUserId(session.value));
}

const teacherCampusIds = computed(() => {
  if (!isTeacher.value) return null;
  const ids = userProfile.value?.branch_ids;
  if (teacherScopeLoading.value) return [];
  return ids.filter(id => typeof id === 'number' || (typeof id === 'string' && /^[1-9]\d*$/.test(id)))
    .map(Number).filter(id => Number.isSafeInteger(id) && id > 0);
});

const teacherBranches = computed(() => {
  const allowed = new Set(teacherCampusIds.value);
  return branches.value.filter(b => allowed.has(b.id));
});

function ensureTeacherBranch(preferred = currentBranch.value) {
  if (!isTeacher.value) return;
  restorePublicBranchDirectory();
  const allowed = teacherBranches.value;
  const next = allowed.find(b => b.id === preferred) ?? allowed[0];
  currentBranch.value = next?.id ?? null;
  if (next) localStorage.setItem('app_branch', String(next.id));
  else localStorage.removeItem('app_branch');
}

// When director/super_admin: load branches from authenticated /api/v1/campuses and set currentBranch
async function ensureDirectorBranches({ refresh = false } = {}) {
    const s = session.value;
    if (!s?.user || !sessionCurrent()) return;
    const r = s.user.role ?? userProfile.value?.role;
    if (!isDirectorRole(r)) return;
    const contextKey = `${s.user.id}:${r}`;
    await directorBranchAuthorization.load(contextKey, () => loadBranchesForDirector(s.access_token), (list) => {
        if (!sessionCurrent()) return;
        // A shortcut can be waiting for the director's first authorized campus.
        // The synchronous branch watcher still clears every student and course.
        const roster = MOVED_PAGES['tuition-report'];
        const openingRoster = directorBranchStatus.value === 'loading' && roster
            && active.value === roster.page && tuitionInitialTab.value === roster.tab
            && tuitionInitialStudentId.value == null && tuitionInitialCourseId.value == null;
        branches.value = list;
        const savedBranch = refresh && currentBranch.value != null
            ? String(currentBranch.value) : localStorage.getItem('app_branch');
        const resolved = resolveSavedBranchChoice(savedBranch, list);
        if (resolved != null) {
            currentBranch.value = resolved;
            if (savedBranch != null && String(resolved) !== String(savedBranch).trim()) {
                localStorage.setItem('app_branch', String(resolved));
            }
        } else {
            currentBranch.value = list[0].id;
        }
        if (openingRoster) tuitionInitialTab.value = roster.tab;
    }, { refresh, credential: () => sessionCurrent(s) ? s.access_token : null });
}

async function retryDirectorBranches() {
  await ensureDirectorBranches();
}

// Do not sign out the replacement account or reopen a deep link under it.
// During startup the Vue session is still empty, even with a stored login.
function sessionCurrent(candidate = session.value) {
  const latest = readStoredSession();
  if (!ownerCurrent(pageOwner(candidate), pageOwner(latest))) return false;
  // Password changes rotate the token before the profile events. Preserve
  // the new credential in memory and in any subsequent profile write.
  if (candidate && latest?.access_token && getSessionUserId(candidate)) {
    candidate.access_token = latest.access_token;
  }
  return true;
}

function ownerCurrent(owner, stored = storedPageOwner()) {
  if (retiredTab.value) return false;
  if (!changedPageOwner(owner, stored)) return true;
  if (isStandaloneBind || isStandaloneParent.value || isStandaloneAdmission.value || isTrueFitEntryRequested.value) return false;
  retireTab();
  return false;
}

function retireTab() {
  retiredTab.value = true;
  invalidateRequestScope();
  showMoreMenu.value = false;
  forceUnlockScroll();
  // A reload keeps sessionStorage. Drop just this tab's role so reopening
  // uses the latest choice without reverting another tab's login.
  writeStoredActingAs(null, window.sessionStorage);
  beginAuthRevision();
  directorBranchAuthorization.reset();
  badgeRefreshAgain = false;
  _stopBadgePolling();
  settleConfirm(false);
  clearUiBreadcrumbs();
  toast.clear();
}

function canSendFromTab() {
  if (retiredTab.value) return false;
  if (isStandaloneBind || isStandaloneParent.value || isStandaloneAdmission.value || isTrueFitEntryRequested.value) return true;
  if (!session.value) return ownerCurrent(loading.value ? initialOwner : pageOwner(null));
  return sessionCurrent();
}

installActingAsFetchBridge(globalThis, canSendFromTab);

function checkOtherTab(event) {
  if (event.type === 'storage' && event.key !== null && event.key !== 'alltrue_session') return;
  const previous = session.value?.access_token;
  if (!canSendFromTab()) return;
  if (!loading.value && previous && session.value?.access_token !== previous) {
    void ensureDirectorBranches({ refresh: true });
  }
}

// Auth Listener
let removeUiSfxClickListener = () => {};
onMounted(async () => {
    // 系統主題監聽
    systemThemeMq?.addEventListener('change', onSystemThemeChange);
    removeUiSfxClickListener = installUiSfxClickListener();
    window.addEventListener('popstate', onPopStateDeepLink);
    window.addEventListener('storage', checkOtherTab);
    window.addEventListener('pageshow', checkOtherTab);

    // Branches and session are independent: start both so a slow public branch
    // request does not delay auth/profile initialization.
    const branchesPromise = loadBranches();
    const bootstrapRevision = beginAuthRevision();
    const sessionPromise = supabase.auth.getSession();
    const { data, error } = await sessionPromise;
    await branchesPromise;
    if (!isCurrentAuth(bootstrapRevision) || !sessionCurrent(data?.session)) return;

    // Restore saved branch or use first branch as default
    const savedBranch = localStorage.getItem('app_branch');
    const resolved = resolveSavedBranchChoice(savedBranch, branches.value);
    if (resolved != null) {
        currentBranch.value = resolved;
        if (savedBranch != null && String(resolved) !== String(savedBranch).trim()) {
            localStorage.setItem('app_branch', String(resolved));
        }
    } else {
        currentBranch.value = getDefaultBranchId();
    }

    if (!isCurrentAuth(bootstrapRevision)) return;
    if (shouldClearLocalIdentity({ session: data?.session })) {
        await clearLocalIdentity(bootstrapRevision, { clearAuthStorage: true });
    } else if (!error && data?.session) {
        directorBranchAuthorization.reset();
        session.value = data.session;
        userProfile.value = null;
        await fetchProfile(getSessionUserId(data.session), bootstrapRevision);
        if (!sessionCurrent()) return;
        await ensureDirectorBranches();
        if (!sessionCurrent()) return;
        triggerBrandIntroOncePerSessionToken();
    }
    loading.value = false;

    supabase.auth.onAuthStateChange(async (event, nextSession) => {
        if (!sessionCurrent(nextSession)) return;
        const revision = beginAuthRevision();
        if (shouldClearLocalIdentity({ event, session: nextSession })) {
            await clearLocalIdentity(revision, { clearAuthStorage: event !== 'SIGNED_OUT' });
        } else if (nextSession) {
            const previousContext = directorContextKey.value;
            const nextRole = nextSession.user?.role ?? userProfile.value?.role;
            const nextContext = nextSession.user?.id && nextRole ? `${nextSession.user.id}:${nextRole}` : null;
            const sameContext = Boolean(previousContext && previousContext === nextContext);
            const tokenChanged = session.value?.access_token !== nextSession.access_token;
            if (!sameContext) {
                directorBranchAuthorization.reset();
                resetTrueFitBackendFlag();
            }
            session.value = nextSession;
            userProfile.value = null;
            await fetchProfile(getSessionUserId(nextSession), revision);
            if (!isCurrentAuth(revision) || !sessionCurrent()) return;
            await ensureDirectorBranches({ refresh: sameContext && tokenChanged });
            if (!isCurrentAuth(revision) || !sessionCurrent()) return;
            triggerBrandIntroOncePerSessionToken();
        } else {
            pendingTeacherPreference = null;
            resetTrueFitBackendFlag();
            userProfile.value = null;
            localStorage.removeItem('alltrue_session');
        }
    });

    _startBadgePolling();
    document.addEventListener('visibilitychange', _onVisibilityChangeForPolling);
    await refreshUnreadNotifications();
    if (!sessionCurrent()) return;
    if (session.value && (isDirector.value || isTeacher.value)) applyDeepLinkFromUrl();

    window.addEventListener('resize', onWindowResizeGuideFab);
    window.addEventListener('alltrue-refresh-badges', onRefreshBadgesEvent);
    function handleGlobalKeydown(e) {
      if ((e.metaKey || e.ctrlKey) && (e.key === 'k' || e.key === 'K')) {
        if (session.value && !isStandaloneParent.value && (isDirector.value || isTeacher.value)) {
          e.preventDefault();
          toggleSidebarMore();
        }
      }
    }
    window.addEventListener('keydown', handleGlobalKeydown);
    ['pointerdown', 'keydown', 'wheel', 'touchstart', 'scroll'].forEach((eventName) => {
      window.addEventListener(eventName, onBrandActivity, { passive: true });
      window.addEventListener(eventName, onPinActivity, { passive: true });
    });
    document.addEventListener('visibilitychange', onPinVisibilityChange);
    scheduleBrandIdleOverlay();
});

let teacherScopeRequest = 0;
let pendingTeacherPreference = null;
const fetchProfile = async (_uid, revision = authRevision, retry = true) => {
    const token = session.value?.access_token;
    if (!token) return;
    // SIGNED_IN and login-success can overlap. Keep only a preference for the same
    // teacher in memory. It never authorizes a branch before /me has confirmed it.
    const preferred = currentBranch.value ?? (pendingTeacherPreference?.user === _uid
      ? pendingTeacherPreference.branch : null);
    // A lost /me must leave a way back without letting a previous campus authorize a report.
    const scopeRequest = teacherScopeLoading.value ? ++teacherScopeRequest : null;
    pendingTeacherPreference = scopeRequest ? { user: _uid, branch: preferred } : null;
    const controller = scopeRequest ? new AbortController() : null;
    const timeout = controller && setTimeout(() => controller.abort(), 15000);
    if (scopeRequest) {
      teacherProfileError.value = false;
      currentBranch.value = null;
    }
    // A same-user credential rotation keeps edits, but the discarded /me may
    // have been the only source of the user's role, capabilities and campuses.
    const reloadIfRotated = () => {
        if (!isCurrentAuth(revision) || !sessionCurrent() || getSessionUserId(session.value) !== _uid) return;
        if (!session.value?.access_token || session.value.access_token === token) return;
        if (!retry) return retireTab();
        return fetchProfile(_uid, revision, false);
    };

    try {
        const res = await fetch('/api/v1/me', {
            ...(controller && { signal: controller.signal }),
            headers: {
                Authorization: `Bearer ${token}`,
                Accept: 'application/json',
                ...actingAsHeaders(readActingAs()),
            },
        });

        // Another tab's storage update can become visible before its event.
        if (!isCurrentAuth(revision) || !sessionCurrent()) return;
        if (readStoredSession()?.access_token !== token) return reloadIfRotated();
        if (shouldClearLocalIdentity({ responseStatus: res.status, session: session.value })) {
            await clearLocalIdentity(revision, { clearAuthStorage: true });
            return;
        }

        if (!res.ok) {
            return;
        }

        const me = await res.json();
        if (!isCurrentAuth(revision) || getSessionUserId(session.value) !== _uid) return;
        if (!sessionCurrent()) return;
        if (readStoredSession()?.access_token !== token) return reloadIfRotated();
        pendingTeacherPreference = null;
        const mustChangePassword = Boolean(me?.must_change_password);
        const caps = Array.isArray(me?.capabilities) ? me.capabilities : [];
        staffCapabilities.value = caps;
        if (me?.acting_as) {
          writeActingAs(me.acting_as);
        }
        userProfile.value = {
            id: me.id,
            username: me.name,
            email: me.email,
            phone: me.phone || '',
            avatar_url: me.avatar_url || '',
            role: me.role,
            branch_ids: Array.isArray(me.campuses) ? me.campuses : [],
            must_change_password: mustChangePassword,
            employment_type: me.employment_type || 'full_time',
            capabilities: caps,
            acting_as: me.acting_as ?? null,
            capability_campuses: me.capability_campuses ?? null,
        };

        if (session.value?.user) {
          session.value.user.must_change_password = mustChangePassword;
          session.value.user.role = me.role;
          if (me.role === 'teacher') session.value.user.campuses = teacherCampusIds.value;
          else if (Array.isArray(me.campuses)) session.value.user.campuses = me.campuses;
          localStorage.setItem('alltrue_session', JSON.stringify(session.value));
        }

        // Profile refresh must not yank the user back to role home after they
        // already navigated (login → onAuthStateChange /me race). Only seed
        // bootstrap / role-mismatch landings via resolveActiveAfterProfileLoad.
        const nextActive = resolveActiveAfterProfileLoad({
          role: me.role,
          mustChangePassword,
          currentActive: active.value,
        });
        if (nextActive !== active.value) active.value = nextActive;
        if (me.role === 'teacher') ensureTeacherBranch(preferred);
        if (mustChangePassword) {
            resetTrueFitBackendFlag();
            return;
        }
        if (me.role === 'teacher') {
            await loadTrueFitBackendFlag(token);
            if (!isCurrentAuth(revision) || !sessionCurrent()) return;
            applyDeepLinkFromUrl();
        } else if (isDirectorRole(me.role)) {
            resetTrueFitBackendFlag();
            applyDeepLinkFromUrl();
        } else {
            resetTrueFitBackendFlag();
        }
    } catch { return reloadIfRotated(); }
    finally {
        if (controller) clearTimeout(timeout);
        if (scopeRequest && scopeRequest === teacherScopeRequest && isCurrentAuth(revision)
            && teacherScopeLoading.value && sessionCurrent() && getSessionUserId(session.value) === _uid) {
            teacherProfileError.value = true;
        }
    }
};

const handleLoginSuccess = async ({ user, profile }) => {
    // Session is already set by supabase.auth (signInWithPassword stores it)
    const { data } = await supabase.auth.getSession();
    if (!sessionCurrent(data?.session)) return;
    const revision = beginAuthRevision();
    if (shouldClearLocalIdentity({ session: data?.session })) {
      await clearLocalIdentity(revision, { clearAuthStorage: true });
      return;
    }
    if (session.value?.access_token !== data.session.access_token) {
      directorBranchAuthorization.reset();
      resetTrueFitBackendFlag();
    }
    session.value = data.session;
    userProfile.value = data.session.user?.role === 'teacher' ? { ...profile, branch_ids: null } : profile ?? null;

    const mustChangePassword = Boolean(profile?.must_change_password ?? session.value?.user?.must_change_password);
    if (session.value?.user) {
      session.value.user.must_change_password = mustChangePassword;
      localStorage.setItem('alltrue_session', JSON.stringify(session.value));
    }

    // SIGNED_IN may already have started a profile request with the previous
    // revision. Refresh it under this revision so that dropping the stale
    // response cannot leave a freshly signed-in user with a partial profile.
    void fetchProfile(getSessionUserId(data.session), revision);

    if (mustChangePassword) active.value = 'profile';
    else if ((profile?.role ?? session.value?.user?.role) === 'teacher') {
      active.value = 'teacher-home';
      applyDeepLinkFromUrl();
    }
    else if ((profile?.role ?? session.value?.user?.role) === 'director' || session.value?.user?.role === 'super_admin') {
      active.value = 'director'; applyDeepLinkFromUrl();
    }
    await ensureDirectorBranches();
    if (!sessionCurrent()) return;
    ensureTeacherBranch();
    triggerBrandIntroOncePerSessionToken();
};

const onProfileUpdated = async (updated) => {
  if (!sessionCurrent()) return;
  const currentActive = active.value;
  if (session.value?.user) {
    if (updated?.name) session.value.user.name = updated.name;
    if (updated?.email) session.value.user.email = updated.email;
    if (typeof updated?.must_change_password === 'boolean') {
      session.value.user.must_change_password = updated.must_change_password;
    }
    localStorage.setItem('alltrue_session', JSON.stringify(session.value));
  }
  if (updated?.avatar_url && userProfile.value) {
    userProfile.value.avatar_url = updated.avatar_url;
  }
  await fetchProfile(session.value?.user?.id);
  if (currentActive === 'profile') {
    active.value = 'profile';
  }
};

const onPasswordChangeComplete = async () => {
  if (!sessionCurrent()) return;
  if (session.value?.user) {
    session.value.user.must_change_password = false;
    localStorage.setItem('alltrue_session', JSON.stringify(session.value));
  }
  await fetchProfile(session.value?.user?.id);
  if (!isPasswordChangeLocked.value) {
    if (isTeacher.value) active.value = 'teacher-home';
    else if (isDirector.value) active.value = 'director';
  }
};

// F15: a new report and visible messages must all belong to the same scope.
watch([() => getSessionUserId(session.value), role, () => inboxScopeKey(currentBranch.value)], () => {
  pageCacheRevision.value += 1;
  clearStudentNavigationContext();
  clearTuitionNavigationContext();
  pageScroll.delete('tuition-collect');
  pageScroll.delete('students');
  pageScroll.delete('calendar');
  settleConfirm(false); // A shared dialog may still refer to the previous page.
  clearUiBreadcrumbs();
  toast.clear();
}, { flush: 'sync' });

const logout = async () => {
    if (!sessionCurrent()) return;
    const uid = session.value?.user?.id;
    if (uid) clearAllDraftsByTeacher(uid);
    await supabase.auth.signOut();
};

watch(showMoreMenu, (open) => {
  if (open) lockScroll();
  else unlockScroll();
  if (open) {
    nextTick(() => {
      if (mobileMoreSearchInput.value) {
        mobileMoreSearchInput.value.focus();
      } else {
        document.querySelector('#mobile-more-sheet')?.focus();
      }
    });
  }
});

watch(showSidebarMore, (open) => {
  if (!open) return;
  nextTick(() => document.querySelector('#sidebar-more-panel')?.focus());
});

watch(currentBranch, (value, previous) => {
  if (!sessionCurrent()) return;
  if (value == null) localStorage.removeItem('app_branch');
  else localStorage.setItem('app_branch', value);
  if (previous != null && value !== previous) {
    unreadNotificationCount.value = 0;
    urgentNotificationCount.value = 0;
    inboxNeedsAttentionCount.value = 0;
    inboxUrgentTotal.value = 0;
    inboxCountScopeKey.value = '';

    if (value == null) return;
    const branchList = Array.isArray(branches.value) && branches.value.length ? branches.value : (teacherBranches.value || []);
    const targetBranch = branchList.find((b) => Number(b.id) === Number(value));
    const branchName = targetBranch ? targetBranch.name.split('(')[0].trim() : `分校 #${value}`;
    toast.info(`已切換分校：${branchName}`);
  }
  refreshUnreadNotifications();
});

// A teacher can already be searching while /me resolves the initial role home.
// Treat the placeholder and the teacher home as one page for navigation cleanup.
const navigationPage = computed(() => isTeacher.value
  ? resolveActiveAfterProfileLoad({ role: role.value, currentActive: active.value })
  : active.value);
watch([navigationPage, isStandaloneParent], async ([p]) => {
  const onboardingContinues = guideTour.mode.value === 'onboarding';
  guideTour.handlePageChange();
  // #143 防護：切換頁面時強制清除任何殘留的 scroll lock（body position:fixed/overflow:hidden）
  // 與行動版選單，避免某頁洩漏的鎖讓下一頁看起來被灰白遮罩蓋住、無法點選。
  showMoreMenu.value = false;
  showSidebarMore.value = false;
  if (!onboardingContinues) forceUnlockScroll();
  if (p !== 'bugs' || !session.value?.access_token || !currentBranch.value) return;
  if (role.value !== 'super_admin') return;
  try {
    const baseUrl = import.meta.env.VITE_API_BASE || '/api';
    const res = await fetch(`${baseUrl}/v1/bugs/mark-inbox-seen`, {
      method: 'POST',
      headers: {
        Authorization: `Bearer ${session.value.access_token}`,
        Accept: 'application/json',
      },
    });
    if (res.ok) {
      await refreshUnreadNotifications();
    }
  } catch { /* ignore */ }
});

watch(guidePopoverRef, (el) => {
  guideTour.setPopoverElement(el);
});

watch([session, role], () => {
  if (!session.value) {
    guideTour.closeTour();
    onboardingAutoStarted = false;
    clearOnboardingPrompt();
    dismissOnboardingCompletion();
  }
  refreshUnreadNotifications();
  maybeAutoStartOnboarding();
});

watch(directorBranchReady, (ready) => {
  if (ready) refreshUnreadNotifications();
});

watch(isPasswordChangeLocked, (locked) => {
  if (locked) {
    guideTour.closeTour();
    active.value = 'profile';
  }
});

watch([session, role, isPasswordChangeLocked], () => {
  if (!session.value || isPasswordChangeLocked.value) {
    releaseNudgeOpen.value = false;
    return;
  }
  if (!isDirector.value && !isTeacher.value) {
    releaseNudgeOpen.value = false;
    return;
  }
  const latestVersion = latestStaffReleaseVersions[role.value] || '';
  releaseNudgeVersion.value = latestVersion;
  if (!latestVersion) {
    releaseNudgeOpen.value = false;
    return;
  }
  const seenVersion = localStorage.getItem(RELEASE_NOTES_SEEN_KEY) || '';
  // Playwright / WebDriver sessions hit production UI Smoke; skip the modal so
  // pointer-event layers do not block nav/tab clicks (force-click never runs Vue).
  const automated = typeof navigator !== 'undefined' && Boolean(navigator.webdriver);
  releaseNudgeOpen.value = !automated && !isReleaseTokenSeen(seenVersion, role.value, latestVersion);
});

watch(brandOverlayAllowed, (allowed) => {
  if (!allowed) {
    brandOverlayVisible.value = false;
    if (brandIdleTimer) {
      clearTimeout(brandIdleTimer);
      brandIdleTimer = null;
    }
    return;
  }
  scheduleBrandIdleOverlay();
});

function onRefreshBadgesEvent() {
  refreshUnreadNotifications();
}

onBeforeUnmount(() => {
  systemThemeMq?.removeEventListener('change', onSystemThemeChange);
  removeUiSfxClickListener();
  window.removeEventListener('popstate', onPopStateDeepLink);
  window.removeEventListener('storage', checkOtherTab);
  window.removeEventListener('pageshow', checkOtherTab);
  guideTour.closeTour();
  clearOnboardingPrompt();
  dismissOnboardingCompletion();
  _stopBadgePolling();
  document.removeEventListener('visibilitychange', _onVisibilityChangeForPolling);
  window.removeEventListener('resize', onWindowResizeGuideFab);
  window.removeEventListener('alltrue-refresh-badges', onRefreshBadgesEvent);
  ['pointerdown', 'keydown', 'wheel', 'touchstart', 'scroll'].forEach((eventName) => {
    window.removeEventListener(eventName, onBrandActivity);
    window.removeEventListener(eventName, onPinActivity);
  });
  document.removeEventListener('visibilitychange', onPinVisibilityChange);
  if (pinUnlockTimer) clearTimeout(pinUnlockTimer);
  if (pinIdleTimer) clearTimeout(pinIdleTimer);
  clearBrandTimers();
});

function captureBadgeScope() {
  const current = captureRequestScope();
  const token = session.value?.access_token;
  return () => !retiredTab.value && current() && token === session.value?.access_token
    && token === readStoredSession()?.access_token;
}

async function mergeBugUnreadBadge() {
  if (!session.value?.access_token || (!isDirector.value && !isTeacher.value) || !currentBranch.value || isPasswordChangeLocked.value || (isDirector.value && !directorBranchReady.value)) {
    const next = { ...badgeByType.value };
    delete next.bugs;
    badgeByType.value = next;
    return;
  }
  const current = captureBadgeScope();
  try {
    const baseUrl = import.meta.env.VITE_API_BASE || '/api';
    const params = new URLSearchParams({ branch_id: String(currentBranch.value) });
    const res = await fetch(`${baseUrl}/v1/bugs/unread-badge?${params}`, {
      headers: {
        Authorization: `Bearer ${session.value.access_token}`,
        Accept: 'application/json',
      },
    });
    if (!res.ok) throw new Error('bug unread-badge failed');
    const json = await res.json();
    if (!current()) return;
    const n = Number(json.unread_count || 0);
    const next = { ...badgeByType.value };
    next.bugs = { total: n, urgent: n > 0 ? n : 0 };
    badgeByType.value = next;
  } catch {
    if (!current()) return;
    const next = { ...badgeByType.value };
    delete next.bugs;
    badgeByType.value = next;
  }
}

const feedbackQueueEpoch = ref(0);

async function onFeedbackQueueChanged() {
  feedbackQueueEpoch.value += 1;
  await refreshUnreadNotifications();
}

// Mount, branch/role watchers and the poll all call this; share one in-flight run and
// re-run once afterwards if another call arrived meanwhile (so a branch switch is not lost).
let badgeRefreshInFlight = null;
let badgeRefreshAgain = false;
function refreshUnreadNotifications() {
  if (retiredTab.value) return;
  if (badgeRefreshInFlight) {
    badgeRefreshAgain = true;
    return badgeRefreshInFlight;
  }
  badgeRefreshInFlight = (async () => {
    try {
      do {
        badgeRefreshAgain = false;
        await runBadgeRefresh();
      } while (badgeRefreshAgain);
    } finally {
      badgeRefreshInFlight = null;
    }
  })();
  return badgeRefreshInFlight;
}

async function runBadgeRefresh() {
  if (!session.value?.access_token || !currentBranch.value || (isDirector.value && !directorBranchReady.value)) {
    unreadNotificationCount.value = 0;
    urgentNotificationCount.value = 0;
    inboxNeedsAttentionCount.value = 0;
    badgeByType.value = {};
    // Each merge*Badge reads-copies-writes badgeByType synchronously after its own await,
    // so they are safe to run concurrently.
    await Promise.allSettled([mergeBugUnreadBadge(), mergeChatUnreadBadge(), mergeDirectorPendingBadge()]);
    return;
  }

  if (isDirector.value) {
    const scope = inboxScopeKey(currentBranch.value);
    const current = captureBadgeScope();
    try {
      const baseUrl = import.meta.env.VITE_API_BASE || '/api';
      const params = new URLSearchParams({ branch_id: String(currentBranch.value) });
      const hdrs = { Authorization: `Bearer ${session.value.access_token}`, Accept: 'application/json' };
      const [notifRes, inboxRes] = await Promise.all([
        fetch(`${baseUrl}/v1/notifications/unread-count?${params}`, { headers: hdrs }),
        fetch(`${baseUrl}/v1/action-inbox/count?${params}`, { headers: hdrs }),
      ]);
      if (!current()) return;
      if (notifRes.status === 401 || inboxRes.status === 401) {
        await supabase.auth.signOut();
        session.value = null;
        await Promise.allSettled([mergeBugUnreadBadge(), mergeChatUnreadBadge()]);
        return;
      }
      if (!notifRes.ok) throw new Error('unread-count request failed');
      const json = await notifRes.json();
      if (!current()) return;
      unreadNotificationCount.value = Number(json.unread_count || 0);
      urgentNotificationCount.value = Number(json.urgent_unread_count || 0);
      badgeByType.value = json.by_type || {};

      if (!inboxRes.ok) throw new Error('action-inbox count failed');
      const c = parseInboxCount(await inboxRes.json());
      if (!current()) return;
      unreadNotificationCount.value = Number(c.notificationsUnread || 0);
      inboxNeedsAttentionCount.value = Number(c.badgeTotal || 0);
      inboxUrgentTotal.value = Number(c.urgentTotal || 0);
      inboxCountScopeKey.value = scope;
    } catch {
      if (!current()) return;
      const prev = { notificationsUnread: unreadNotificationCount.value, casesUnresolved: 0, casesOverdue: 0, casesDueSoon: 0, casesCandidateReady: 0, urgentTotal: inboxUrgentTotal.value, badgeTotal: inboxNeedsAttentionCount.value };
      const merged = mergeInboxCountState(prev, null, { failed: true, scopeKey: scope, prevScopeKey: inboxCountScopeKey.value || null });
      unreadNotificationCount.value = merged.notificationsUnread;
      inboxNeedsAttentionCount.value = merged.badgeTotal;
      inboxUrgentTotal.value = merged.urgentTotal;
      if (merged.scopeInvalidated) inboxCountScopeKey.value = scope;
    }
  } else {
    unreadNotificationCount.value = 0;
    urgentNotificationCount.value = 0;
    badgeByType.value = {};
  }

  await Promise.allSettled([
    mergeBugUnreadBadge(),
    mergeChatUnreadBadge(),
    mergeDirectorPendingBadge(),
    mergeTeacherAttendanceBadge(),
    mergeScheduleDiscrepancyBadge(),
    mergeParentFeedbackBadge(),
    mergeTeacherLearningPendingBadge(),
  ]);
}

async function mergeTeacherLearningPendingBadge() {
  if (!session.value?.access_token || !isTeacher.value || !currentBranch.value || isPasswordChangeLocked.value) {
    const next = { ...badgeByType.value };
    delete next.teacher_learning_pending;
    badgeByType.value = next;
    return;
  }
  const current = captureBadgeScope();
  try {
    const baseUrl = import.meta.env.VITE_API_BASE || '/api';
    const params = new URLSearchParams({ branch_id: String(currentBranch.value) });
    const res = await fetch(`${baseUrl}/v1/me/learning-pending-summary?${params}`, {
      headers: {
        Authorization: `Bearer ${session.value.access_token}`,
        Accept: 'application/json',
      },
    });
    if (!res.ok) throw new Error('learning pending summary failed');
    const json = await res.json();
    if (!current()) return;
    const total = Number(json.total || 0);
    const next = { ...badgeByType.value };
    if (total > 0) {
      next.teacher_learning_pending = { total, urgent: total };
    } else {
      delete next.teacher_learning_pending;
    }
    badgeByType.value = next;
  } catch {
    if (!current()) return;
    const next = { ...badgeByType.value };
    delete next.teacher_learning_pending;
    badgeByType.value = next;
  }
}

async function mergeParentFeedbackBadge() {
  if (!session.value?.access_token || (!isDirector.value && !isTeacher.value) || !currentBranch.value || isPasswordChangeLocked.value || (isDirector.value && !directorBranchReady.value)) {
    const next = { ...badgeByType.value };
    delete next.parent_feedback;
    badgeByType.value = next;
    return;
  }
  const current = captureBadgeScope();
  try {
    const baseUrl = import.meta.env.VITE_API_BASE || '/api';
    const params = new URLSearchParams();
    if (isDirector.value && currentBranch.value) {
      params.set('branch_id', String(currentBranch.value));
    }
    const qs = params.toString();
    const res = await fetch(`${baseUrl}/v1/me/unread-feedback-count${qs ? `?${qs}` : ''}`, {
      headers: {
        Authorization: `Bearer ${session.value.access_token}`,
        Accept: 'application/json',
      },
    });
    if (!res.ok) throw new Error('parent feedback unread count failed');
    const json = await res.json();
    if (!current()) return;
    const n = Number(json.count || 0);
    const next = { ...badgeByType.value };
    if (n > 0) {
      next.parent_feedback = { total: n, urgent: n };
    } else {
      delete next.parent_feedback;
    }
    badgeByType.value = next;
  } catch {
    if (!current()) return;
    const next = { ...badgeByType.value };
    delete next.parent_feedback;
    badgeByType.value = next;
  }
}

async function mergeScheduleDiscrepancyBadge() {
  if (!session.value?.access_token || !isDirector.value || !currentBranch.value || isPasswordChangeLocked.value || !directorBranchReady.value) {
    const next = { ...badgeByType.value };
    delete next.schedule_discrepancy;
    badgeByType.value = next;
    return;
  }
  const current = captureBadgeScope();
  try {
    const baseUrl = import.meta.env.VITE_API_BASE || '/api';
    const params = new URLSearchParams({ branch_id: String(currentBranch.value) });
    const res = await fetch(`${baseUrl}/v1/schedule-discrepancies/summary?${params}`, {
      headers: {
        Authorization: `Bearer ${session.value.access_token}`,
        Accept: 'application/json',
      },
    });
    if (!res.ok) throw new Error('schedule-discrepancy summary failed');
    const json = await res.json();
    if (!current()) return;
    const n = Number(json.pending || 0);
    const next = { ...badgeByType.value };
    if (n > 0) {
      next.schedule_discrepancy = { total: n, urgent: n };
    } else {
      delete next.schedule_discrepancy;
    }
    badgeByType.value = next;
  } catch {
    if (!current()) return;
    const next = { ...badgeByType.value };
    delete next.schedule_discrepancy;
    badgeByType.value = next;
  }
}

let teacherAttendanceSequence = 0;
async function mergeTeacherAttendanceBadge() {
  const sequence = ++teacherAttendanceSequence;
  const token = session.value?.access_token;
  if (!token || !isTeacher.value || !currentBranch.value || isPasswordChangeLocked.value) {
    if (isTeacher.value) {
      const next = { ...badgeByType.value };
      delete next.attendance;
      badgeByType.value = next;
    }
    return;
  }
  const actingAs = readActingAs();
  const sameScope = captureBadgeScope();
  const current = () => sameScope() && sequence === teacherAttendanceSequence && token === session.value?.access_token
    && isTeacher.value && currentBranch.value && !isPasswordChangeLocked.value && actingAs === readActingAs();
  try {
    const { total } = await fetchTeacherTodayAttendance(token, actingAs);
    if (current()) badgeByType.value = { ...badgeByType.value, attendance: { total, urgent: total } };
  } catch {
    if (!current()) return;
    const next = { ...badgeByType.value };
    delete next.attendance;
    badgeByType.value = next;
  }
}

async function mergeDirectorPendingBadge() {
  if (!session.value?.access_token || role.value !== 'super_admin' || isPasswordChangeLocked.value) {
    const next = { ...badgeByType.value };
    delete next.director_pending;
    badgeByType.value = next;
    return;
  }
  const current = captureBadgeScope();
  try {
    const baseUrl = import.meta.env.VITE_API_BASE || '/api';
    const res = await fetch(`${baseUrl}/v1/directors/pending`, {
      headers: {
        Authorization: `Bearer ${session.value.access_token}`,
        Accept: 'application/json',
      },
    });
    if (!res.ok) throw new Error('directors pending failed');
    const data = await res.json();
    if (!current()) return;
    const list = Array.isArray(data) ? data : [];
    const n = list.length;
    const next = { ...badgeByType.value };
    next.director_pending = { total: n, urgent: n > 0 ? n : 0 };
    badgeByType.value = next;
  } catch {
    if (!current()) return;
    const next = { ...badgeByType.value };
    delete next.director_pending;
    badgeByType.value = next;
  }
}

async function mergeChatUnreadBadge() {
  if (!session.value?.access_token || (!isDirector.value && !isTeacher.value) || !currentBranch.value || isPasswordChangeLocked.value || (isDirector.value && !directorBranchReady.value)) {
    const next = { ...badgeByType.value };
    delete next.chat;
    badgeByType.value = next;
    return;
  }
  const current = captureBadgeScope();
  try {
    const data = await fetchChatUnreadCount(String(currentBranch.value));
    if (!current()) return;
    const n = Number(data.unread_count || 0);
    const next = { ...badgeByType.value };
    next.chat = { total: n, urgent: n > 0 ? n : 0 };
    badgeByType.value = next;
  } catch {
    if (!current()) return;
    const next = { ...badgeByType.value };
    delete next.chat;
    badgeByType.value = next;
  }
}

// Teacher task targets are one visit only, including visits ended by browser Back.
watch(active, (page, previous) => {
  if (previous === 'learning' && page !== 'learning') {
    learningTargetSession.value = null;
    learningTargetRecordId.value = null;
  }
});

// Per-page usage in Sentry: pages switch by ?app_page on one path, and Sentry's history hook starts the
// navigation span before the URL changes, so name the active root span after the page once it has switched.
watch(active, (p) => {
  const span = getActiveSpan();
  if (span) getRootSpan(span).updateName(`page:${p}`);
}, { flush: 'post', immediate: true });

watch(active, (p) => {
  if (p !== 'bugs') return;
  if (!session.value?.access_token || !currentBranch.value || isPasswordChangeLocked.value) return;
  if (!isDirector.value && !isTeacher.value) return;
  mergeBugUnreadBadge();
});

watch(active, (p) => {
  if (p !== 'director-accounts') return;
  if (!session.value?.access_token || role.value !== 'super_admin') return;
  mergeDirectorPendingBadge();
});

watch(active, (p) => {
  if (p !== 'teachers') return;
  if (!session.value?.access_token || !currentBranch.value || isPasswordChangeLocked.value) return;
  refreshUnreadNotifications();
});

function formatBuildTime(rawIso) {
  const source = String(rawIso || '').trim();
  if (!source) return 'unknown';
  // 純日期字串（YYYY-MM-DD）直接回傳，避免 new Date() 解析成 UTC 午夜
  // 再轉本地時間後偏移 +8 小時變成「早上 8:00」的問題
  if (/^\d{4}-\d{2}-\d{2}$/.test(source)) return source;
  const date = new Date(source);
  if (Number.isNaN(date.getTime())) return source;
  const y = date.getFullYear();
  const m = String(date.getMonth() + 1).padStart(2, '0');
  const d = String(date.getDate()).padStart(2, '0');
  const hh = String(date.getHours()).padStart(2, '0');
  const mm = String(date.getMinutes()).padStart(2, '0');
  return `${y}-${m}-${d} ${hh}:${mm}`;
}
</script>

<style scoped>
/* 主內容頂列左側：建置時間固定可見（桌機／手機） */
.build-stamp-bar {
  flex-shrink: 0;
  align-self: center;
  max-width: min(200px, 38vw);
  font-size: 10px;
  line-height: 1.3;
  color: #94a3b8;
  letter-spacing: 0.02em;
  user-select: none;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.nav-no-role-hint {
  padding: 12px 20px;
  font-size: 12px;
  color: #90a4ae;
  text-align: center;
}

.password-lock-card {
  margin-bottom: 12px;
  border: 1px solid #ffcc80;
  background: #fff8e1;
  color: #8d4e00;
}

.release-nudge-layer {
  position: fixed;
  inset: 0;
  z-index: 10020;
  background: rgba(15, 23, 42, 0.45);
  display: grid;
  place-items: center;
  padding: 16px;
}

.release-nudge-card {
  width: min(460px, 100%);
  border-radius: 14px;
  background: var(--modal-bg);
  border: 1px solid var(--border);
  box-shadow: 0 22px 48px rgba(15, 23, 42, 0.28);
  padding: 18px;
}

.release-nudge-kicker {
  display: inline-block;
  font-size: 11px;
  font-weight: 700;
  letter-spacing: 0.05em;
  color: var(--ds-primary-text);
  margin-bottom: 6px;
}

.release-nudge-card h3 {
  margin: 0 0 8px;
  font-size: 20px;
  color: var(--text);
}

.release-nudge-card p {
  margin: 0;
  color: var(--text-light);
  line-height: 1.6;
}

.release-nudge-actions {
  margin-top: 14px;
  display: flex;
  gap: 8px;
  justify-content: flex-end;
}

.release-nudge-btn {
  border: 1px solid var(--border);
  background: var(--card-bg);
  color: var(--text);
  border-radius: 8px;
  padding: 8px 12px;
  font-size: 13px;
  cursor: pointer;
}

.release-nudge-btn-primary {
  border-color: var(--accent);
  background: var(--accent);
  color: #fff;
}

.brand-idle-layer {
  position: fixed;
  inset: 0;
  z-index: 10040;
  display: grid;
  place-items: center;
  padding: 24px;
  background:
    radial-gradient(circle at 50% 42%, rgba(255, 179, 0, 0.16), transparent 32%),
    rgba(15, 23, 42, 0.48);
  backdrop-filter: blur(8px);
  -webkit-backdrop-filter: blur(8px);
  cursor: pointer;
}

.brand-idle-layer--intro {
  background:
    radial-gradient(circle at 50% 42%, rgba(255, 179, 0, 0.3), transparent 38%),
    rgba(15, 23, 42, 0.28);
}

.brand-idle-layer--intro .brand-idle-logo-wrap {
  width: 196px;
  height: 196px;
}

.brand-idle-layer--intro .brand-idle-logo {
  width: 132px;
  height: 132px;
  animation: brandIntroLogoPunch 2.4s cubic-bezier(0.22, 1, 0.36, 1) both;
}

.brand-idle-layer--intro .brand-idle-copy strong {
  font-size: 26px;
}

.brand-idle-card {
  display: grid;
  justify-items: center;
  gap: 16px;
  color: #fff;
  text-align: center;
  user-select: none;
}

.brand-idle-logo-wrap {
  position: relative;
  width: 168px;
  height: 168px;
  display: grid;
  place-items: center;
  isolation: isolate;
}

.brand-idle-ring {
  position: absolute;
  inset: 0;
  border-radius: 50%;
  border: 1px solid rgba(255, 255, 255, 0.42);
  box-shadow: 0 0 30px rgba(255, 179, 0, 0.18);
}

.brand-idle-ring--inner {
  inset: 16px;
  border-color: rgba(255, 179, 0, 0.42);
}

/* One moving thing at a time (in-app 670): only the logo moves here. */
.brand-idle-logo {
  position: relative;
  z-index: 1;
  width: 118px;
  height: 118px;
  border-radius: 50%;
  object-fit: cover;
  transform: scale(1.08);
  box-shadow: 0 18px 52px rgba(0, 0, 0, 0.24), 0 0 0 8px rgba(255, 255, 255, 0.88);
  animation: brandLogoBreathe 3.4s ease-in-out infinite;
}

.brand-idle-copy {
  display: grid;
  gap: 4px;
  text-shadow: 0 2px 12px rgba(0, 0, 0, 0.32);
}

.brand-idle-copy strong {
  font-size: 22px;
  letter-spacing: 0.04em;
}

.brand-idle-copy span {
  font-size: 13px;
  color: rgba(255, 255, 255, 0.82);
}

.brand-overlay-enter-active,
.brand-overlay-leave-active {
  transition: opacity 0.32s ease;
}

.brand-overlay-enter-active .brand-idle-card,
.brand-overlay-leave-active .brand-idle-card {
  transition: transform 0.32s ease, opacity 0.32s ease;
}

.brand-overlay-enter-from,
.brand-overlay-leave-to {
  opacity: 0;
}

.brand-overlay-enter-from .brand-idle-card,
.brand-overlay-leave-to .brand-idle-card {
  opacity: 0;
  transform: translateY(10px) scale(0.96);
}

@keyframes brandLogoBreathe {
  0%, 100% { transform: scale(1.06); }
  50% { transform: scale(1.12); }
}

@keyframes brandIntroLogoPunch {
  0% { transform: scale(0.42); opacity: 0; }
  14% { transform: scale(1.62); opacity: 1; }
  30% { transform: scale(0.82); }
  46% { transform: scale(1.26); }
  62% { transform: scale(1.02); }
  100% { transform: scale(1.08); opacity: 1; }
}

@media (prefers-reduced-motion: reduce) {
  .brand-idle-logo {
    animation: none;
  }
}

@media (pointer: coarse) {
  .brand-idle-logo-wrap {
    width: 142px;
    height: 142px;
  }
  .brand-idle-logo {
    width: 100px;
    height: 100px;
  }
}

.sidebar-nav button:disabled {
  opacity: 0.55;
  cursor: not-allowed;
}

.nav-group {
  border: 0;
  border-radius: 0;
  background: transparent;
  overflow: hidden;
}

.nav-group + .nav-group {
  margin-top: 14px;
}

.nav-group-summary {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 8px;
  padding: 8px 10px 5px;
  list-style: none;
  cursor: pointer;
  user-select: none;
  border-bottom: 0;
}

.nav-group-summary::-webkit-details-marker {
  display: none;
}

.nav-group-title {
  font-size: 10px;
  font-weight: 700;
  color: #94a3b8;
  text-transform: uppercase;
  letter-spacing: 0.07em;
}

.nav-group-chevron {
  font-size: 12px;
  color: #94a3b8;
  transition: transform 0.2s ease;
}

.nav-group[open] .nav-group-chevron {
  transform: rotate(180deg);
}

.nav-group-list {
  display: grid;
  gap: 3px;
  padding: 2px 0 0;
}

.nav-group-summary:focus-visible,
.sidebar-nav button:focus-visible,
.sidebar-collapse-btn:focus-visible,
.branch-btn:focus-visible,
.theme-btn:focus-visible,
.account-menu-trigger:focus-visible,
.account-menu-btn:focus-visible,
.account-menu-shortcuts summary:focus-visible {
  outline: 2px solid var(--ds-primary-soft);
  outline-offset: 2px;
}

.account-menu-divider {
  height: 1px;
  margin: 4px 4px 2px;
  background: var(--border);
}

.account-menu-tools {
  display: grid;
  gap: 6px;
  padding: 4px 4px 2px;
}

.account-menu-tools-label {
  color: var(--text-light);
  font-size: 11px;
  font-weight: 700;
}

.account-menu-tools .theme-buttons {
  grid-template-columns: repeat(3, minmax(0, 1fr));
}

.account-menu-tools .theme-btn {
  min-width: 0;
  padding: 7px 4px;
}

.theme-btn-icon {
  font-size: 17px;
  line-height: 1;
}

.account-menu-shortcuts {
  margin: 2px 4px 0;
  border-top: 0;
}

.account-menu-shortcuts summary {
  display: flex;
  align-items: center;
  gap: 6px;
  padding: 6px 4px;
  color: var(--text-light);
  font-size: 11px;
  cursor: pointer;
  list-style: none;
}

.account-menu-shortcuts summary::-webkit-details-marker { display: none; }
.account-menu-shortcuts summary .material-symbols-outlined { font-size: 16px; }
.account-menu-shortcuts[open] summary { color: var(--text); }

.nav-icon {
  width: 22px;
  min-width: 22px;
  text-align: center;
  flex-shrink: 0;
  font-size: 18px;
  line-height: 1;
}

.nav-label {
  min-width: 0;
}

.pin-gate-placeholder {
  max-width: 40rem;
  margin: 2rem auto;
  padding: 20px 18px;
  border: 1px solid var(--ds-hairline);
  border-radius: 12px;
  background: var(--ds-canvas);
  box-shadow: var(--ds-shadow-1);
}
.pin-gate-placeholder-title {
  margin: 0 0 8px;
  font-size: 16px;
  font-weight: 700;
  color: var(--ds-ink);
}
.pin-gate-placeholder-body {
  margin: 0;
  font-size: 13px;
  line-height: 1.5;
  color: var(--ds-ink-secondary);
}

.main-topbar {
  display: flex;
  justify-content: space-between;
  align-items: flex-start;
  gap: 10px;
  margin-bottom: 10px;
}

.main-topbar-spacer {
  flex: 1;
}

.topbar-icons {
  display: flex;
  align-items: center;
  gap: 6px;
}

.topbar-icon-btn {
  position: relative;
  display: inline-flex;
  align-items: center;
  justify-content: center;
  width: 44px;
  height: 44px;
  border: 1px solid var(--ds-hairline);
  border-radius: var(--ds-radius-pill);
  background: var(--ds-canvas);
  color: var(--ds-ink);
  cursor: pointer;
}

.topbar-icon-btn:hover,
.topbar-icon-btn.active {
  background: var(--ds-primary-wash);
  border-color: var(--ds-primary);
}

.topbar-icon-btn:focus-visible {
  outline: 2px solid var(--ds-primary);
  outline-offset: 2px;
}

.topbar-icon-badge {
  position: absolute;
  top: -4px;
  right: -4px;
  min-width: 18px;
  padding: 0 5px;
  border-radius: 999px;
  background: var(--ds-primary);
  color: var(--ds-on-primary);
  font-size: 11px;
  font-weight: 700;
  line-height: 18px;
  text-align: center;
}

.topbar-icon-badge-urgent {
  background: var(--ds-danger);
}

.dashboard-return-button {
  display: inline-flex;
  align-items: center;
  gap: 5px;
  min-height: 32px;
  padding: 6px 10px;
  border: 1px solid var(--ds-hairline);
  border-radius: var(--ds-radius-pill);
  background: var(--ds-canvas);
  color: var(--ds-ink);
  font-size: 12px;
  font-weight: 600;
  cursor: pointer;
}

.more-breadcrumb {
  display: inline-flex;
  align-items: center;
  gap: 4px;
  min-height: 32px;
  padding: 6px 10px;
  border: 1px solid var(--ds-hairline);
  border-radius: var(--ds-radius-pill);
  background: var(--ds-canvas);
  color: var(--ds-ink-mute);
  font-size: 12px;
  cursor: pointer;
}

.more-breadcrumb strong {
  color: var(--ds-ink);
  font-weight: 600;
}

.more-breadcrumb:hover,
.more-breadcrumb:focus-visible,
.dashboard-return-button:hover,
.dashboard-return-button:focus-visible {
  border-color: var(--ds-primary);
  color: var(--ds-primary-text);
}

.account-menu {
  position: relative;
  z-index: 20;
}

.account-menu-trigger {
  list-style: none;
  display: flex;
  align-items: center;
  gap: 10px;
  cursor: pointer;
  border: 1px solid var(--border);
  border-radius: 12px;
  background: var(--topbar-bg);
  padding: 6px 10px 6px 6px;
  box-shadow: 0 2px 10px rgba(15, 23, 42, 0.06);
}

.account-menu-trigger::-webkit-details-marker {
  display: none;
}

.account-avatar {
  width: 34px;
  height: 34px;
  border-radius: 10px;
  background: var(--ds-primary);
  display: flex;
  align-items: center;
  justify-content: center;
  color: var(--ds-on-primary);
  font-weight: 700;
  font-size: 13px;
  flex-shrink: 0;
}

.account-avatar-image {
  width: 100%;
  height: 100%;
  border-radius: inherit;
  object-fit: cover;
}

.account-meta {
  min-width: 0;
  text-align: left;
}

.account-name {
  color: var(--text);
  font-size: 13px;
  font-weight: 600;
  max-width: 140px;
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
}

.account-role {
  color: var(--ds-ink-mute);
  font-size: 11px;
  line-height: 1.25;
}

.account-menu-chevron {
  color: var(--ds-ink-mute);
  transition: transform 0.2s ease;
}

.account-menu[open] .account-menu-chevron {
  transform: rotate(180deg);
}

.account-menu-panel {
  position: absolute;
  top: calc(100% + 8px);
  right: 0;
  min-width: 188px;
  border: 1px solid var(--border);
  border-radius: 12px;
  background: var(--modal-bg);
  box-shadow: 0 10px 30px rgba(15, 23, 42, 0.16);
  padding: 6px;
  display: grid;
  gap: 4px;
}

.account-menu-textsize { display: flex; align-items: center; justify-content: space-between; gap: var(--ds-space-3); padding: var(--ds-space-2) var(--ds-space-3); }
.account-menu-btn {
  border: 0;
  background: transparent;
  display: flex;
  align-items: center;
  gap: 8px;
  width: 100%;
  border-radius: 8px;
  padding: 8px 10px;
  color: var(--text);
  font-size: 13px;
}

.account-menu-btn:hover {
  background: var(--input-bg);
}

.account-menu-btn .material-symbols-outlined {
  font-size: 18px;
}

.account-menu-btn-danger {
  color: var(--ds-danger);
}

.account-menu-btn-danger:hover {
  background: var(--ds-danger-wash);
}

.standalone-parent-shell {
  position: relative;
}

.standalone-truefit-shell {
  min-height: 100dvh;
  background: var(--ds-canvas);
}

.standalone-truefit-disabled {
  max-width: 28rem;
  margin: 0 auto;
  padding: var(--ds-space-8) var(--ds-space-4);
  text-align: center;
}

.standalone-truefit-disabled h1 {
  margin: 0 0 var(--ds-space-2);
  font-size: 1.5rem;
}

.standalone-truefit-disabled p {
  margin: 0 0 var(--ds-space-4);
  color: var(--ds-text-secondary);
  line-height: 1.5;
}

.standalone-truefit-link {
  border: 1px solid var(--ds-hairline);
  background: var(--ds-surface-0);
  color: var(--ds-text-primary);
  border-radius: var(--ds-radius-md);
  padding: 0.65rem 1rem;
  cursor: pointer;
  font: inherit;
}

.global-guide-btn {
  position: fixed;
  width: 46px;
  height: 46px;
  border-radius: 50%;
  border: none;
  background: var(--ds-primary);
  color: var(--ds-on-primary);
  font-size: 22px;
  font-weight: 700;
  cursor: grab;
  touch-action: none;
  box-shadow: var(--ds-shadow-2);
  z-index: 10010;
  will-change: transform;
  transition:
    left 0.48s cubic-bezier(0.22, 1, 0.32, 1),
    top 0.48s cubic-bezier(0.22, 1, 0.32, 1),
    transform 0.2s ease,
    box-shadow 0.2s ease;
}
@media (pointer: coarse) {
  .global-guide-btn {
    transition:
      left 0.35s cubic-bezier(0.22, 1, 0.32, 1),
      top 0.35s cubic-bezier(0.22, 1, 0.32, 1),
      box-shadow 0.2s ease;
  }
}

.global-guide-btn:hover:not(.is-dragging) {
  transform: translateY(-2px);
}

.global-guide-btn.is-dragging {
  cursor: grabbing;
  transform: none;
  transition: none;
}

/* Keep help in the parent page flow on phones so it cannot cover an action. */
@media (max-width: 640px) {
  .standalone-parent-shell {
    padding-block-start: max(var(--ds-space-2), env(safe-area-inset-top, 0px));
  }

  .global-guide-btn {
    position: static;
    display: grid;
    place-items: center;
    margin-inline-start: auto;
    margin-inline-end: max(var(--ds-space-4), env(safe-area-inset-right, 0px));
    border: 1px solid var(--ds-hairline);
    background: var(--ds-surface-0);
    color: var(--ds-text-primary);
    box-shadow: none;
    cursor: pointer;
    touch-action: manipulation;
  }
}

.guide-tour-popover-layer {
  position: fixed;
  inset: 0;
  z-index: 2147483000;
  pointer-events: auto;
}

.onboarding-coach {
  position: fixed;
  left: 20px;
  bottom: calc(76px + env(safe-area-inset-bottom, 0px));
  z-index: 900;
  display: flex;
  align-items: center;
  gap: 12px;
  width: min(320px, calc(100vw - 40px));
  padding: 12px 16px;
  border: 1px solid var(--ds-hairline);
  border-radius: 20px;
  background: var(--ds-canvas);
  box-shadow: 0 8px 24px rgba(0, 55, 112, .12);
  transition: all 0.2s ease;
}
.onboarding-coach.is-verified {
  border-color: var(--ds-success);
  box-shadow: 0 8px 24px rgba(46, 125, 50, 0.2);
}
.guide-tour-verified-badge {
  display: flex;
  align-items: center;
  gap: 6px;
  margin: 0 16px 12px;
  padding: 6px 10px;
  background: var(--ds-success-wash, rgba(46, 125, 50, 0.1));
  border: 1px solid var(--ds-success);
  border-radius: 8px;
  color: var(--ds-success);
  font-size: 13px;
  font-weight: 600;
}
.onboarding-coach img { width: 48px; height: 56px; object-fit: contain; }
.onboarding-coach > div { display: grid; gap: 6px; }
.onboarding-coach strong { font-size: 13px; color: var(--ds-ink); }
.onboarding-coach .onboarding-launch-kicker { font-size: 11px; margin: 0; }
.guide-tour-practice { margin: 0 16px 12px; border-color: var(--ds-primary); flex-shrink: 0; }
.guide-tour-trail { display: flex; gap: 5px; margin: 0 16px; }
.guide-tour-trail span { height: 5px; flex: 1; border-radius: 9px; background: var(--ds-hairline); transition: background .2s; }
.guide-tour-trail .is-done { background: var(--ds-success); }
.guide-tour-trail .is-current { background: var(--ds-primary); }
.onboarding-launch-checklist li { position: relative; }
.onboarding-launch-checklist li:not(:last-child)::after { content: ''; position: absolute; left: 23px; top: 40px; bottom: -10px; width: 2px; background: var(--ds-hairline); }
.onboarding-launch-checklist li > span:last-child { display: grid; gap: 3px; }
.onboarding-launch-checklist small { font-size: 10px; color: var(--ds-ink-mute); font-weight: 500; }

.guide-tour-popover {
  position: fixed;
  width: min(360px, calc(100vw - 24px));
  max-width: calc(100vw - 32px);
  background: var(--ds-canvas);
  border-radius: 14px;
  box-shadow: 0 14px 38px rgba(0, 0, 0, 0.35);
  border: 1px solid var(--ds-primary-wash);
  pointer-events: auto;
  overflow: auto;
  isolation: isolate;
  display: flex;
  flex-direction: column;
}

.guide-tour-popover::after {
  content: '';
  position: absolute;
  width: 10px;
  height: 10px;
  background: var(--ds-canvas);
  border-left: 1px solid var(--ds-primary-wash);
  border-top: 1px solid var(--ds-primary-wash);
  transform: rotate(45deg);
}

.guide-tour-popover.placement-bottom::after {
  top: -6px;
  left: clamp(20px, 16%, 42px);
}

.guide-tour-popover.placement-top::after {
  bottom: -6px;
  left: clamp(20px, 16%, 42px);
  transform: rotate(225deg);
}

.guide-tour-popover.placement-left::after {
  right: -6px;
  top: clamp(20px, 28%, 48px);
  transform: rotate(135deg);
}

.guide-tour-popover.placement-right::after {
  left: -6px;
  top: clamp(20px, 28%, 48px);
  transform: rotate(-45deg);
}

.guide-tour-popover.placement-center::after {
  display: none;
}

.guide-tour-popover-head {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 10px;
  padding: 12px 14px 8px;
  border-bottom: 1px solid var(--ds-canvas-soft);
}

.guide-tour-head-title {
  display: flex;
  align-items: center;
  gap: 6px;
  min-width: 0;
}

.guide-tour-head-title > div {
  display: grid;
  gap: 2px;
  min-width: 0;
}

.guide-tour-mission-label {
  color: var(--ds-primary-text);
  font-size: 10px;
  font-weight: 800;
  letter-spacing: 0.04em;
}

.guide-tour-icon {
  font-size: 18px;
  line-height: 1;
  flex-shrink: 0;
}

.guide-tour-popover-head strong {
  font-size: 14px;
  color: var(--ds-ink);
}

.guide-tour-close {
  border: 0;
  background: transparent;
  color: var(--ds-ink-mute);
  cursor: pointer;
  font-size: 14px;
  flex-shrink: 0;
}

.guide-tour-parent .guide-tour-close,
.guide-tour-parent .guide-tour-btn {
  min-inline-size: 44px;
  min-block-size: 44px;
}

.guide-tour-parent .guide-tour-btn {
  white-space: normal;
}

.guide-tour-popover-text {
  margin: 0;
  padding: 12px 14px 8px;
  font-size: 13px;
  line-height: 1.6;
  color: var(--ds-ink);
  overflow-y: auto;
}

.guide-tour-objective {
  display: flex;
  gap: 8px;
  margin: 0 14px 10px;
  padding: 10px 11px;
  border: 1px solid var(--ds-primary-wash);
  border-radius: 10px;
  background: var(--ds-primary-wash);
  color: var(--ds-ink);
  font-size: 12px;
  line-height: 1.5;
}

.guide-tour-objective > .material-symbols-outlined {
  flex: 0 0 auto;
  color: var(--ds-primary-text);
  font-size: 17px;
}

.guide-tour-objective > div {
  display: grid;
  gap: 2px;
}

.guide-tour-objective strong {
  font-size: 11px;
}

.guide-tour-completion-prompt {
  margin: 0 14px 10px;
  color: var(--ds-ink-mute);
  font-size: 11px;
  line-height: 1.5;
}

.onboarding-launch-layer,
.onboarding-complete-layer {
  position: fixed;
  inset: 0;
  z-index: 2147482990;
  display: grid;
  place-items: center;
  padding: 20px;
  background: color-mix(in srgb, var(--ds-ink) 58%, transparent);
}

.onboarding-launch-card {
  display: grid;
  grid-template-columns: minmax(240px, 1fr) minmax(0, 1.2fr);
  width: min(760px, 100%);
  max-height: min(700px, calc(100vh - 40px));
  overflow: auto;
  border: 1px solid var(--ds-primary-wash);
  border-radius: 24px;
  background: linear-gradient(135deg, var(--ds-canvas), var(--ds-surface-1, var(--ds-canvas)));
  box-shadow: 0 24px 72px color-mix(in srgb, var(--ds-ink) 32%, transparent);
}

.onboarding-launch-art {
  position: relative;
  display: grid;
  place-items: center;
  min-height: 300px;
  overflow: hidden;
  background: linear-gradient(155deg, var(--ds-primary-wash), var(--ds-canvas));
}

.onboarding-launch-art::before {
  content: '';
  position: absolute;
  width: 190px;
  height: 190px;
  border-radius: 50%;
  background: color-mix(in srgb, var(--ds-primary) 16%, transparent);
}

.onboarding-launch-art img {
  position: relative;
  z-index: 1;
  width: min(72%, 220px);
  max-height: 270px;
  object-fit: contain;
  filter: drop-shadow(0 14px 16px color-mix(in srgb, var(--ds-ink) 20%, transparent));
}

.onboarding-launch-art img.onboarding-launch-scene {
  width: 100%;
  height: 100%;
  max-height: none;
  object-fit: contain;
  object-position: center;
  filter: none;
  animation: none;
}

.onboarding-launch-spark {
  position: absolute;
  z-index: 2;
  color: var(--ds-accent, var(--ds-primary));
  font-size: 24px;
}

.onboarding-launch-spark--one { top: 22%; left: 17%; }
.onboarding-launch-spark--two { right: 15%; bottom: 25%; }

.onboarding-launch-content {
  padding: 32px 34px 28px;
}

.onboarding-launch-kicker {
  display: inline-flex;
  align-items: center;
  min-height: 24px;
  padding: 3px 9px;
  border-radius: 999px;
  background: var(--ds-primary-wash);
  color: var(--ds-primary-text);
  font-size: 11px;
  font-weight: 700;
  letter-spacing: 0.04em;
}

.onboarding-launch-content h2,
.onboarding-complete-card h2 {
  margin: 12px 0 8px;
  color: var(--ds-ink);
  font-size: clamp(22px, 3vw, 30px);
  line-height: 1.25;
}

.onboarding-launch-content > p,
.onboarding-complete-card > p {
  margin: 0;
  color: var(--ds-ink-mute);
  font-size: 14px;
  line-height: 1.7;
}


.onboarding-launch-progress {
  margin-top: 22px;
  padding: 14px;
  border: 1px solid var(--ds-canvas-soft);
  border-radius: 14px;
  background: color-mix(in srgb, var(--ds-canvas-soft) 45%, transparent);
}

.onboarding-launch-progress-head,
.guide-tour-checklist-head {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 12px;
  color: var(--ds-ink-mute);
  font-size: 11px;
}

.onboarding-launch-progress-head strong,
.guide-tour-checklist-head strong {
  color: var(--ds-primary-text);
}

.onboarding-launch-checklist,
.guide-tour-checklist ol {
  display: grid;
  gap: 8px;
  margin: 12px 0 0;
  padding: 0;
  list-style: none;
}

.onboarding-launch-checklist li,
.guide-tour-checklist li {
  display: flex;
  align-items: center;
  gap: 8px;
  min-width: 0;
  color: var(--ds-ink-mute);
  font-size: 12px;
  line-height: 1.35;
}

.onboarding-launch-checklist li.is-current,
.guide-tour-checklist li.is-current {
  color: var(--ds-ink);
  font-weight: 700;
}

.onboarding-launch-checklist li.is-done,
.guide-tour-checklist li.is-done {
  color: var(--ds-primary-text);
}

.onboarding-check-icon,
.guide-tour-checklist .material-symbols-outlined {
  flex: 0 0 auto;
  color: var(--ds-primary-text);
  font-size: 17px;
}

.onboarding-launch-actions {
  display: flex;
  justify-content: flex-end;
  gap: 10px;
  margin-top: 22px;
}

.guide-tour-checklist {
  margin: 0 14px;
  padding: 10px 12px;
  border-radius: 12px;
  background: color-mix(in srgb, var(--ds-canvas-soft) 50%, transparent);
}

.guide-tour-checklist ol { gap: 5px; margin-top: 8px; }
.guide-tour-checklist li { font-size: 11px; }

.onboarding-complete-layer {
  z-index: 2147483100;
  display: flex;
  align-items: center;
  justify-content: center;
  padding: 24px 16px;
  overflow-y: auto;
}

.onboarding-complete-card {
  position: relative;
  display: flex;
  flex-direction: column;
  align-items: center;
  width: min(880px, 100%);
  max-height: min(92vh, 940px);
  padding: 30px 28px 26px;
  overflow-y: auto;
  border: 1px solid var(--ds-primary-wash);
  border-radius: 24px;
  background: var(--ds-canvas);
  box-shadow: 0 24px 72px color-mix(in srgb, var(--ds-ink) 34%, transparent);
  text-align: center;
}

.onboarding-complete-card h2 { font-size: 24px; }
.onboarding-complete-card .guide-tour-btn { margin-top: 0; }
.onboarding-complete-actions {
  display: flex;
  justify-content: center;
  width: 100%;
  margin-top: 24px;
  padding-top: 16px;
  border-top: 1px solid var(--ds-primary-wash, rgba(0, 0, 0, 0.08));
}

.onboarding-complete-art {
  width: 120px;
  height: 120px;
  object-fit: contain;
  animation: onboarding-complete-pop 0.7s cubic-bezier(0.22, 1, 0.36, 1) both;
}

.onboarding-complete-burst {
  position: absolute;
  top: 20px;
  right: 24px;
  display: grid;
  place-items: center;
  width: 34px;
  height: 34px;
  border-radius: 50%;
  background: var(--ds-primary);
  color: var(--ds-on-primary, white);
  font-size: 20px;
  font-weight: 800;
  animation: onboarding-burst 0.6s 0.15s ease-out both;
}

.onboarding-launch-enter-active,
.onboarding-launch-leave-active,
.onboarding-complete-enter-active,
.onboarding-complete-leave-active {
  transition: opacity 0.22s ease;
}

.onboarding-launch-enter-active .onboarding-launch-card,
.onboarding-launch-leave-active .onboarding-launch-card,
.onboarding-complete-enter-active .onboarding-complete-card,
.onboarding-complete-leave-active .onboarding-complete-card {
  transition: transform 0.3s cubic-bezier(0.22, 1, 0.36, 1), opacity 0.22s ease;
}

.onboarding-launch-enter-from,
.onboarding-launch-leave-to,
.onboarding-complete-enter-from,
.onboarding-complete-leave-to { opacity: 0; }
.onboarding-launch-enter-from .onboarding-launch-card,
.onboarding-launch-leave-to .onboarding-launch-card,
.onboarding-complete-enter-from .onboarding-complete-card,
.onboarding-complete-leave-to .onboarding-complete-card { transform: translateY(14px) scale(0.98); opacity: 0; }

@keyframes onboarding-complete-pop {
  from { transform: scale(0.55) rotate(-8deg); opacity: 0; }
  to { transform: scale(1) rotate(0); opacity: 1; }
}

@keyframes onboarding-burst {
  from { transform: scale(0) rotate(-18deg); }
  to { transform: scale(1) rotate(0); }
}

@media (max-width: 640px) {
  .onboarding-launch-layer,
  .onboarding-complete-layer { align-items: end; padding: 10px; }
  .onboarding-launch-card { grid-template-columns: 1fr; max-height: calc(100vh - 20px); border-radius: 20px; }
  .onboarding-launch-art { min-height: 150px; }
  .onboarding-launch-art img { width: 110px; max-height: 150px; }
  .onboarding-launch-art img.onboarding-launch-scene { width: 100%; height: 100%; max-height: none; }
  .onboarding-launch-content { padding: 22px 20px 20px; }
  .onboarding-launch-actions { justify-content: stretch; }
  .onboarding-launch-actions .guide-tour-btn { flex: 1; }
  .onboarding-complete-card { padding: 24px 16px 20px; max-height: calc(100vh - 20px); width: 100%; }
}

@media (prefers-reduced-motion: reduce) {
  .onboarding-launch-enter-active,
  .onboarding-launch-leave-active,
  .onboarding-complete-enter-active,
  .onboarding-complete-leave-active,
  .onboarding-launch-enter-active .onboarding-launch-card,
  .onboarding-launch-leave-active .onboarding-launch-card,
  .onboarding-complete-enter-active .onboarding-complete-card,
  .onboarding-complete-leave-active .onboarding-complete-card,
  .guide-tour-trail span { transition: none; }
  .onboarding-complete-art,
  .onboarding-complete-burst { animation: none; }
}

.guide-tour-dots {
  display: flex;
  justify-content: center;
  align-items: center;
  gap: 6px;
  padding: 4px 14px 0;
}

.guide-tour-dot {
  width: 7px;
  height: 7px;
  border-radius: 50%;
  background: var(--ds-canvas-soft);
  transition: background 0.2s, transform 0.2s;
}

.guide-tour-dot.active {
  background: var(--ds-primary);
  transform: scale(1.3);
}

.guide-tour-popover-foot {
  display: flex;
  justify-content: flex-end;
  align-items: center;
  gap: 8px;
  padding: 10px 14px 14px;
}

.guide-tour-actions {
  display: flex;
  gap: 8px;
}

.guide-tour-btn {
  border: 1px solid var(--ds-canvas-soft);
  background: var(--ds-canvas);
  color: var(--ds-ink);
  border-radius: 8px;
  padding: 6px 10px;
  cursor: pointer;
  font-size: 12px;
}

.guide-tour-btn:disabled {
  opacity: 0.45;
  cursor: not-allowed;
}

.guide-tour-btn-primary {
  border-color: var(--ds-cta);
  background: var(--ds-cta);
  color: var(--ds-on-cta);
}

@media (max-width: 640px) {
  .nav-group {
    display: flex;
    gap: 0;
    border: 0;
    border-radius: 0;
    background: transparent;
  }

  .nav-group + .nav-group {
    margin-top: 0;
  }

  .nav-group-summary {
    display: none;
  }

  .nav-group-list {
    display: flex;
    gap: 0;
    padding: 0;
  }

  .main-topbar {
    flex-wrap: wrap;
    margin-bottom: 6px;
  }

  .account-menu {
    margin-left: auto;
  }

  .build-stamp-bar {
    max-width: 24vw;
  }

  .dashboard-return-button {
    max-width: 44vw;
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
  }

  .account-menu-trigger {
    padding: 5px 8px 5px 5px;
  }

  .account-menu-panel {
    max-width: calc(100vw - 20px);
    /* Leave space for a two-row header and the fixed mobile navigation. */
    max-height: max(44px, min(70dvh, calc(100dvh - 128px - 56px - env(safe-area-inset-bottom, 0px))));
    overflow-y: auto;
  }

  .account-menu-btn,
  .account-menu-tools .theme-btn,
  .account-menu-shortcuts summary {
    min-height: 44px;
  }

  .account-name {
    max-width: 102px;
  }

  .guide-tour-popover-foot {
    flex-direction: column;
    align-items: stretch;
  }

  .guide-tour-actions {
    justify-content: flex-end;
  }
}

/* ===== 快捷鍵提示 ===== */
.shortcut-hint {
  margin-top: 8px;
  padding-top: 8px;
  border-top: 1px solid rgba(148, 163, 184, 0.15);
}

.shortcut-hint__toggle {
  list-style: none;
  cursor: pointer;
  font-size: 12px;
  color: var(--text-light, #94a3b8);
  padding: 4px 2px;
  user-select: none;
  display: flex;
  align-items: center;
  gap: 4px;
}

.shortcut-hint__toggle::-webkit-details-marker { display: none; }

.shortcut-hint__toggle:hover {
  color: var(--text, #334155);
}

.shortcut-hint__list {
  list-style: none;
  padding: 6px 4px 2px;
  margin: 0;
  display: flex;
  flex-direction: column;
  gap: 5px;
}

.shortcut-hint__list li {
  display: flex;
  align-items: center;
  gap: 4px;
  font-size: 11px;
  color: var(--text-light, #94a3b8);
}

.shortcut-hint__list span {
  color: var(--text, #475569);
  margin-left: 2px;
}

.shortcut-hint__list kbd {
  display: inline-block;
  padding: 1px 5px;
  font-size: 10px;
  font-family: inherit;
  background: rgba(148, 163, 184, 0.12);
  border: 1px solid rgba(148, 163, 184, 0.3);
  border-radius: 4px;
  color: var(--text, #475569);
  line-height: 1.6;
  white-space: nowrap;
}

/* ===== 主題切換 ===== */
.theme-switcher {
  margin-top: 8px;
  padding-top: 8px;
  border-top: 1px solid rgba(148, 163, 184, 0.16);
}

.theme-switcher-label {
  font-size: 10px;
  color: #94a3b8;
  text-transform: uppercase;
  letter-spacing: 0.08em;
  margin-bottom: 6px;
  font-weight: 600;
}

.theme-buttons {
  display: grid;
  grid-template-columns: 1fr 1fr 1fr;
  gap: 4px;
}

.theme-buttons-collapsed {
  grid-template-columns: 1fr;
}

.theme-btn {
  display: flex;
  align-items: center;
  justify-content: center;
  gap: 4px;
  padding: 6px 4px;
  border-radius: 8px;
  border: 1px solid rgba(148, 163, 184, 0.2);
  background: rgba(148, 163, 184, 0.08);
  color: #94a3b8;
  font-size: 11px;
  cursor: pointer;
  transition: all 0.2s;
  font-family: inherit;
  white-space: nowrap;
}

.theme-btn:hover {
  background: rgba(148, 163, 184, 0.18);
  color: #e2e8f0;
}

.theme-btn.active {
  background: rgba(14, 165, 233, 0.22);
  border-color: rgba(125, 211, 252, 0.45);
  color: #7dd3fc;
  font-weight: 600;
}

.theme-btn-label {
  font-size: 11px;
}

/* ── Update banner ── */
.update-banner {
  position: fixed;
  top: 0;
  left: 0;
  right: 0;
  z-index: 99999;
  display: flex;
  align-items: center;
  justify-content: center;
  gap: 10px;
  padding: 10px 18px;
  background: var(--ds-primary);
  color: var(--ds-on-primary);
  font-size: 14px;
  font-weight: 500;
  box-shadow: var(--ds-shadow-1);
}

.update-banner-icon {
  font-size: 20px;
}

.update-banner-text {
  flex-shrink: 1;
}

.update-banner-btn {
  background: var(--ds-canvas);
  color: var(--ds-primary-text);
  border: none;
  border-radius: 6px;
  padding: 5px 16px;
  font-size: 13px;
  font-weight: 600;
  cursor: pointer;
  white-space: nowrap;
  transition: background 0.15s;
}

.update-banner-btn:hover {
  background: var(--ds-primary-wash);
}

.update-banner-close {
  background: none;
  border: none;
  color: rgba(255, 255, 255, 0.8);
  font-size: 20px;
  line-height: 1;
  cursor: pointer;
  padding: 0 4px;
  margin-left: 4px;
  transition: color 0.15s;
}

.update-banner-close:hover {
  color: #fff;
}

.update-banner-enter-active {
  transition: transform 0.35s ease, opacity 0.35s ease;
}
.update-banner-leave-active {
  transition: transform 0.25s ease, opacity 0.25s ease;
}
.update-banner-enter-from {
  transform: translateY(-100%);
  opacity: 0;
}
.update-banner-leave-to {
  transform: translateY(-100%);
  opacity: 0;
}
</style>
