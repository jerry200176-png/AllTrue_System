// Only the parent portal starts a page tour (App.vue). Staff pages use role onboarding (lib/roleOnboarding.js).
const pageGuideConfig = {
  parent: [
    {
      target: '[data-guide="parent-portal-root"]',
      icon: 'groups',
      title: '家長查詢入口',
      description: '家長可在這裡查詢孩子的課程堂數、學習評量內容與近期出缺勤紀錄，不需要帳號直接用手機號碼驗證。',
      placement: 'bottom',
    },
    {
      target: '[data-guide="parent-login-card"], [data-guide="parent-student-card"]',
      icon: 'key',
      title: '驗證身份',
      description: '請輸入學生姓名與家長手機號碼進行驗證；若有多位孩子，登入後可切換不同學生查看各自的資料。',
      placement: 'bottom',
    },
    {
      target: '[data-guide="parent-learning-card"], [data-guide="parent-classes-card"]',
      icon: 'bar_chart',
      title: '課程與評量摘要',
      description: '可查看孩子的在修課程剩餘堂數、已核准的學習評量回饋，以及繳費狀態提醒。',
      placement: 'top',
    },
  ],
};

export const pageGuideKeys = Object.keys(pageGuideConfig);

export function resolvePageGuideSteps(pageKey, context = {}) {
  if (!pageKey) return [];
  const config = pageGuideConfig[pageKey];
  if (!config) return [];
  if (typeof config === 'function') {
    const result = config(context);
    return Array.isArray(result) ? result : [];
  }
  return Array.isArray(config) ? config : [];
}
