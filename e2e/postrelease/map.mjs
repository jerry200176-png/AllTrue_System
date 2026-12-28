// 「改了哪些檔案」→「影響哪些畫面、誰看得到」。
// 不另存一份對照表：畫面與角色讀 navigationRegistry.js，元件讀 App.vue，後端路徑讀 docs/REF_API_ROUTES.md。
import { existsSync, readFileSync, readdirSync } from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { MOVED_PAGES, getNavigationGroups, getTodoPages, getToolbarItems } from '../../frontend/src/lib/navigationRegistry.js';

export const ROOT = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../..');
const SRC = 'frontend/src';
const APP = `${SRC}/App.vue`;
const read = (rel) => readFileSync(path.join(ROOT, rel), 'utf8');
export const SHARED_OVER = 5; // 一個檔案影響超過這麼多畫面，就算「共用」
export const ROLE_LABEL = { director: '主任', teacher: '老師', parent: '家長', guest: '還沒登入的人', super_admin: '總部管理員', part_time: '兼職老師', truefit: '有開通 TrueFit 的老師' };
export const AUTO_ROLES = ['director', 'teacher', 'parent', 'guest']; // 假資料環境（frontend/preview）只有這幾種身分

export function walkFiles(dir, keep) {
  return readdirSync(path.join(ROOT, dir), { withFileTypes: true }).flatMap((e) => {
    const rel = `${dir}/${e.name}`;
    if (e.isDirectory()) return ['__tests__', 'node_modules'].includes(e.name) ? [] : walkFiles(rel, keep);
    return keep.test(e.name) && !/\.(test|spec)\./.test(e.name) ? [rel] : [];
  });
}

// ---- 前端：誰 import 誰 ----
function resolveImport(from, spec) {
  const base = spec.startsWith('@/') ? `${SRC}/${spec.slice(2)}` : spec.startsWith('.') ? path.posix.join(path.posix.dirname(from), spec) : null;
  if (!base) return null;
  return [base, `${base}.js`, `${base}.vue`, `${base}/index.js`].find((p) => /\.\w+$/.test(p) && existsSync(path.join(ROOT, p))) || null;
}
const IMPORT_RE = /(?:\bfrom\s*|\bimport\s*\(?\s*|@import\s+(?:url\()?\s*)['"]([^'"\n]+)['"]/g;
const importCache = new Map();
function importsOf(file) {
  if (!importCache.has(file)) {
    const found = /\.(vue|js|css)$/.test(file) ? [...read(file).matchAll(IMPORT_RE)].map((m) => resolveImport(file, m[1])).filter(Boolean) : [];
    importCache.set(file, [...new Set(found)]);
  }
  return importCache.get(file);
}
/** @returns {Map<string, number>} 檔案 → 離起點幾層 */
function closure(start, skip = new Set()) {
  const dist = new Map([[start, 0]]);
  for (const f of dist.keys()) for (const n of importsOf(f)) if (!dist.has(n) && !skip.has(n)) dist.set(n, dist.get(f) + 1);
  return dist;
}

// ---- 畫面清單 ----
function navEntries(role, options) {
  const menu = getNavigationGroups(role, options).flatMap((g) => g.items).flatMap((i) => (i.tabs
    ? i.tabs.map((t) => ({ page: t.page, label: t.label, where: `選單「${i.label}」→ 分頁「${t.label}」` }))
    : [{ page: i.page, label: i.label, where: `選單「${i.label}」` }]));
  return [...menu,
    ...getToolbarItems(role).map((i) => ({ page: i.page, label: i.label, where: `右上角圖示「${i.label}」` })),
    ...getTodoPages(role).map((i) => ({ page: i.page, label: i.label, where: `今日工作台的待辦「${i.label}」（有事才會出現）` }))];
}

/** App.vue 裡每個 active === 'key' 對到哪個元件檔案。 */
export function pageComponents(app = read(APP)) {
  const files = new Map([...app.matchAll(/(?:const|import)\s+(\w+)\s*(?:=\s*\w+\(\(\)\s*=>\s*import\(|from\s+)'(\.\/pages\/[^']+\.vue)'/g)].map((m) => [m[1], `${SRC}/${m[2].slice(2)}`]));
  const template = app.slice(0, app.search(/^<\/template>/m));
  const pages = new Map();
  for (const m of template.matchAll(/<([A-Za-z]\w*)\b[^<]*?\bactive === '([\w-]+)'/g)) {
    const component = files.has(m[1]) ? m[1] : (/<([A-Z]\w+)/.exec(template.slice(m.index + 1)) || [])[1];
    if (files.has(component)) pages.set(m[2], files.get(component));
  }
  return { files, pages };
}

export function loadScreens() {
  const { files, pages } = pageComponents();
  const screens = new Map();
  const add = (page, role, label, where, file, url = `/?app_page=${page}`) => {
    if (MOVED_PAGES[page]) return; // 舊網址，會轉到新畫面
    const s = screens.get(page) || { page, file, url, roles: [] };
    if (!s.roles.some((r) => r.role === role)) s.roles.push({ role, label, where });
    screens.set(page, s);
  };
  const addAll = (role, nav, seen = []) => navEntries(...nav).filter((e) => !seen.includes(e.page)).forEach((e) => add(e.page, role, e.label, e.where, pages.get(e.page)));
  const keys = (...nav) => navEntries(...nav).map((e) => e.page);
  addAll('director', ['director']);
  addAll('super_admin', ['super_admin'], keys('director'));
  addAll('teacher', ['teacher']);
  addAll('part_time', ['teacher', { partTime: true }], keys('teacher'));
  add('truefit', 'truefit', 'TrueFit', '選單「TrueFit」', files.get('TrueFitApp'));
  for (const role of ['director', 'teacher']) {
    add('profile', role, '個人管理', '右上角帳號選單「個人管理」', pages.get('profile'));
    add('release-notes', role, '版本更新', '右上角帳號選單「版本更新」', pages.get('release-notes'));
  }
  add('parent', 'parent', '家長入口', '家長入口網址', files.get('ParentPortal'), '/?parent=1');
  add('login', 'guest', '登入頁', '登出後的第一個畫面', files.get('Login'), '/');
  const pageFiles = new Set([...screens.values()].map((s) => s.file));
  for (const s of screens.values()) s.closure = s.file ? closure(s.file) : new Map();
  const gated = superOnlyFiles();
  for (const s of screens.values()) s.open = s.file ? closure(s.file, gated) : new Map(); // 不經過總部專用區塊就碰得到的檔案
  // 主任的畫面總部管理員也看得到；只有改到「總部才看得到的區塊」時才另外列（named）
  for (const s of screens.values()) {
    const d = s.roles.find((x) => x.role === 'director');
    if (d && !s.roles.some((x) => x.role === 'super_admin')) s.roles.push({ ...d, role: 'super_admin', named: true });
  }
  // 外框＝選單、上方列、登入流程：App.vue 自己用到、不經過任何畫面的零件
  screens.set('shell', { page: 'shell', file: APP, url: '/', closure: closure(APP, pageFiles), open: closure(APP, pageFiles),
    roles: ['director', 'teacher'].map((role) => ({ role, label: '外框（選單、上方列）', where: '登入後任何畫面的選單與上方列' })) });
  return screens;
}

/** 每次使用都限定總部管理員（v-if="isSuperAdmin…"）的元件檔案。 */
function superOnlyFiles() {
  const vue = walkFiles(SRC, /\.vue$/);
  const texts = vue.map(read);
  return new Set(vue.filter((file) => {
    const uses = texts.flatMap((t) => t.match(new RegExp(`<${path.basename(file, '.vue')}\\b[^>]*`, 'g')) || []);
    return uses.length > 0 && uses.every((u) => /v-if="(isSuperAdmin|role === 'super_admin')( &&[^"|]*)?"/.test(u));
  }));
}

// ---- 後端：類別 → Controller → API 路徑 → 呼叫它的前端檔案 ----
let backendIndex;
function backend() {
  if (backendIndex) return backendIndex;
  const php = walkFiles('backend/app', /\.php$/).map((f) => ({ f, cls: path.basename(f, '.php'), words: new Set(read(f).match(/\b[A-Z]\w+/g)) }));
  const routes = [...read('docs/REF_API_ROUTES.md').matchAll(/^\| [\w|\\ ]+ \| `api\/v1\/([^`]+)` \| `(\w+)@/gm)].map((m) => ({ cls: m[2], seg: m[1].split('/') }));
  const calls = walkFiles(SRC, /\.(vue|js)$/).flatMap((f) => [...read(f).matchAll(/['"`]((?:\$\{[^}]*\})?\/[\w\-/${}.()?=&]+)/g)]
    .map((m) => ({ f, seg: m[1].split('?')[0].replace(/^\$\{[^}]*\}/, '').replace(/^\/api\/v1/, '').split('/').filter(Boolean) })));
  backendIndex = { php, routes, calls };
  return backendIndex;
}
const wild = (s) => /[{$]/.test(s);
// 前端的變數（${id}）先只對路由的參數（{id}）；一個都沒有才放寬成可對固定字
const sameRoute = (a, b, loose) => a.length === b.length && a.every((s, i) => wild(s) || s === b[i] || (loose && wild(b[i]))) && a.some((s, i) => !wild(s) && s === b[i]);

/** @returns {Map<string, number>} 前端檔案 → 離被改的類別幾層（推測） */
export function frontendCallers(cls) {
  const { php, routes, calls } = backend();
  const dist = new Map([[cls, 0]]);
  const out = new Map();
  for (const [c, d] of dist) {
    const uris = routes.filter((r) => r.cls === c);
    for (const { seg: uri } of uris) {
      const exact = calls.filter((x) => sameRoute(uri, x.seg, false));
      for (const { f } of exact.length ? exact : calls.filter((x) => sameRoute(uri, x.seg, true))) if (!out.has(f)) out.set(f, d);
    }
    if (uris.length || d >= 3) continue; // 到 Controller 為止，最多往上找三層
    for (const p of php) if (p.words.has(c) && !dist.has(p.cls) && !/\/Providers\//.test(p.f)) dist.set(p.cls, d + 1);
  }
  return out;
}

// ---- 一個檔案 → 畫面 ----
const NO_SCREEN = [
  [/(^|\/)__tests__\/|\.(test|spec)\.\w+(\/|$|-snapshots)|^backend\/tests\/|^frontend\/e2e\/|^scripts\/tests\/|^e2e\//, '測試'],
  [/^docs\/(?!staff-updates\/|parent-updates\/|PARENT_UPDATES)|^[^/]+\.md$|\/README\.md$/, '說明文件'],
  [/^(\.github|\.claude|\.agents|\.cursor|scripts|governance|operations|ops|infra|docker)\//, '工程工具'],
];
const UNMAPPED = [
  [/^backend\/database\//, '資料庫欄位或資料：畫面上看不出來'],
  [/^backend\/app\/(Console|Operations)\//, '背景排程或維護指令：沒有畫面'],
  [/^backend\/(config|bootstrap)\/|composer\.(json|lock)$/, '系統設定或套件：可能影響全部，指不出畫面'],
  [/^backend\//, '後端程式：找不到哪個畫面在用（可能是通知、排程或對外串接）'],
  [/^frontend\/public\//, '圖示或靜態檔：指不出畫面'],
  [/^frontend\/src\//, '前端程式：沒有任何畫面用到，或檔案已刪除／改名'],
];
const EVERYWHERE = /^frontend\/(package(-lock)?\.json|vite\.config\.js|index\.html|src\/main\.js)$/;

/** @returns {{kind:'screen'|'unmapped'|'none', via?:'front'|'back', hits:Map<string,number>, why?:string}} */
export function mapFile(file, screens, patch = '') {
  const none = NO_SCREEN.find(([re]) => re.test(file));
  if (none) return { kind: 'none', hits: new Map(), why: none[1] };
  const hits = new Map();
  const open = new Set(); // 不限總部管理員也看得到的畫面
  let via = 'front';
  const all = EVERYWHERE.test(file) || (file.startsWith(SRC) && closure(`${SRC}/main.js`, new Set([APP])).has(file));
  if (all) for (const s of screens.values()) hits.set(s.page, 1);
  else if (/^docs\/staff-updates\//.test(file)) hits.set('release-notes', 0);
  else if (/^docs\/(parent-updates\/|PARENT_UPDATES)/.test(file)) hits.set('parent', 0);
  else if (file.startsWith(SRC)) for (const s of screens.values()) { if (s.closure.has(file)) hits.set(s.page, s.closure.get(file)); }
  else if (/^backend\/(app|routes)\//.test(file)) {
    via = 'back';
    const classes = file.startsWith('backend/routes/') ? [...patch.matchAll(/^[+-].*?(\w+)::class/gm)].map((m) => m[1]) : [path.basename(file, '.php')];
    for (const cls of new Set(classes)) for (const [f, d] of frontendCallers(cls)) for (const s of screens.values()) {
      if (!s.closure.has(f)) continue;
      hits.set(s.page, Math.min(hits.get(s.page) ?? 99, d * 10 + s.closure.get(f)));
      if (s.open.has(f)) open.add(s.page);
    }
  }
  if (via === 'front') for (const p of hits.keys()) if (!file.startsWith(SRC) || all || screens.get(p).open.has(file)) open.add(p);
  if (hits.size) return { kind: 'screen', via, hits, open };
  return { kind: 'unmapped', hits, why: (UNMAPPED.find(([re]) => re.test(file)) || [0, '不認得的檔案類型'])[1] };
}

// ---- 這次改了哪些看得到的字 ----
export function changedTexts(patch = '') {
  const pick = (sign) => patch.split('\n').filter((l) => l.startsWith(sign)).map((l) => l.slice(1).trim())
    .filter((l) => !/^(\/\/|\*|\/\*|<!--)/.test(l)).flatMap((l) => {
      const code = l.replace(/<!--.*?-->|(^|\s)\/\/.*$/g, '');
      const quoted = [...code.matchAll(/'([^'\n]*)'|"([^"\n]*)"|`([^`\n]*)`|>([^<>\n]*)(?=<)/g)].flatMap((m) => m.slice(1)).filter(Boolean);
      const bare = /[<>='"`;(){}]/.test(code) ? [] : [code];
      return [...quoted, ...bare].filter((t) => !/['"`]/.test(t)).flatMap((t) => t.split(/\$\{[^}]*\}|\{\{.*?\}\}|\\n/)).map((t) => t.trim());
    }).filter((t) => (t.match(/\p{Script=Han}/gu) || []).length >= 3 && t.length <= 60);
  const before = new Set(pick('-'));
  return [...new Set(pick('+'))].filter((t) => !before.has(t));
}

/** 所有 PR 的所有檔案 → 報告要用的計畫。每個檔案一定落在一格，少一個就丟錯。 */
export function buildPlan(prs, screens = loadScreens()) {
  const plan = { screens: new Map(), unmapped: [], none: [], total: 0 };
  for (const pr of prs) for (const f of pr.files) {
    plan.total += 1;
    const r = mapFile(f.filename, screens, f.patch);
    const row = { pr: pr.number, file: f.filename, why: r.why };
    if (r.kind === 'none') { plan.none.push(row); continue; }
    if (r.kind === 'unmapped') { plan.unmapped.push(row); continue; }
    const shared = r.hits.size > SHARED_OVER;
    const texts = r.via === 'front' && f.filename.startsWith(SRC) ? changedTexts(f.patch) : [];
    const card = /^docs\/staff-updates\//.test(f.filename) && f.patch; // 版本更新卡：標題是要找的字，audiences 是看得到的角色
    if (card) texts.push(...[...card.matchAll(/^\+\s+title: *["']?(.+?)["']?$/gm)].map((m) => m[1]));
    const roles = card ? [...card.matchAll(/^[+ ]\s+- (director|teacher|super_admin)$/gm)].map((m) => m[1]) : null;
    const noPatch = r.via === 'front' && f.filename.startsWith(SRC) && !f.patch;
    for (const [page, dist] of r.hits) {
      if (!plan.screens.has(page)) plan.screens.set(page, { ...screens.get(page), closure: undefined, open: undefined, changes: [] });
      plan.screens.get(page).changes.push({ ...row, via: r.via, shared, dist, texts, noPatch,
        roles: roles?.length ? roles : r.open.has(page) ? null : ['super_admin'] });
    }
  }
  const mapped = new Set([...plan.screens.values()].flatMap((s) => s.changes.map((c) => `${c.pr} ${c.file}`))).size;
  if (mapped + plan.unmapped.length + plan.none.length !== plan.total) throw new Error(`有檔案不見了：共 ${plan.total} 個，只交代了 ${mapped + plan.unmapped.length + plan.none.length} 個`);
  return plan;
}
