// 用 repo 既有的假資料預覽版（frontend/preview/）把畫面真的打開、截圖。不連正式站，也不需要帳號。
import { execFileSync } from 'node:child_process';
import { existsSync } from 'node:fs';
import { createRequire } from 'node:module';
import path from 'node:path';
import { pathToFileURL } from 'node:url';
import { ROOT } from './map.mjs';

const FRONTEND = path.join(ROOT, 'frontend');
const PORT = 5193;
const ORIGIN = `http://127.0.0.1:${PORT}`;
const PHONE = { width: 390, height: 844 }; // 老師和家長多半用手機
const DESKTOP = { width: 1280, height: 1000 };
const EXE = '/opt/pw-browsers/chromium';
// 上方列的紅點數字，每個登入後的畫面都會問；只有在看外框（shell）時才算少了東西
const BADGES = ['/api/v1/bugs/unread-badge', '/api/v1/chat/unread-count', '/api/v1/me/unread-feedback-count'];

// 在預覽版把 window.fetch 換成假 API 時再包一層，記下哪些資料沒有假資料可用。
function recordMissingMocks() {
  const missing = new Set();
  window.__walkMissing = missing;
  let current = window.fetch;
  Object.defineProperty(window, 'fetch', { configurable: true, get: () => current,
    set(next) {
      current = async (...args) => {
        const res = await next(...args);
        if (res.status === 503) missing.add(new URL(args[0]?.url || args[0], location.href).pathname);
        return res;
      };
    } });
}

export async function openPreview() {
  if (!existsSync(path.join(FRONTEND, 'node_modules'))) throw new Error('frontend/node_modules 不存在，先跑：cd frontend && npm ci');
  const load = async (name) => { const m = await import(pathToFileURL(createRequire(path.join(FRONTEND, 'package.json')).resolve(name))); return m.default?.chromium ? m.default : m; };
  execFileSync('npm', ['run', 'sync-release-notes'], { cwd: FRONTEND, stdio: ['ignore', 'ignore', 'pipe'] }); // 版本更新內容（不進版控）
  // 新生問班預設關閉；打開才有這一頁可看
  execFileSync('npm', ['run', 'build:preview'], { cwd: FRONTEND, stdio: ['ignore', 'ignore', 'pipe'], env: { ...process.env, VITE_ADMISSIONS_FUNNEL_V1: 'true' } });
  const { preview } = await load('vite');
  const { chromium } = await load('playwright');
  const server = await preview({ configFile: path.join(FRONTEND, 'vite.preview.config.js'), logLevel: 'error', preview: { host: '127.0.0.1', port: PORT, strictPort: true } });
  // 瀏覽器開不起來時要先關掉預覽伺服器，否則指令會一直掛著不結束
  const browser = await chromium.launch(existsSync(EXE) ? { executablePath: EXE } : {}).catch(async (e) => { await server.close(); throw e; });
  return { browser, close: async () => { await browser.close(); await server.close(); } };
}

const visibleText = (page) => page.evaluate(() => [document.body.innerText,
  ...[...document.querySelectorAll('[aria-label],[placeholder],[title]')].filter((e) => e.offsetParent).flatMap((e) => ['aria-label', 'placeholder', 'title'].map((a) => e.getAttribute(a) || ''))].join('\n'));

/**
 * 打開一個畫面，能按的分頁也各按一次。
 * @returns {{problems:string[], partial:boolean, missing:string[], seen:string[], shots:string[]}} problems 空的才算打得開
 */
export async function visit(browser, { page: key, url, role, texts = [], tabs = true, shot, inject }) {
  const ctx = await browser.newContext({ viewport: ['teacher', 'parent'].includes(role) ? PHONE : DESKTOP, timezoneId: 'Asia/Taipei', locale: 'zh-TW' });
  const problems = [];
  const missing = new Set();
  const seen = new Set();
  const shots = [];
  let partial = false; // 有區塊沒有假資料：畫面寫了載入失敗，或安靜地少一塊（看 missing）
  try {
    const page = await ctx.newPage();
    await page.addInitScript(recordMissingMocks);
    page.on('pageerror', (e) => problems.push(`程式錯誤：${e.message.split('\n')[0]}`));
    page.on('request', (r) => { if (/^(http|ws)/.test(r.url()) && !r.url().startsWith(ORIGIN)) problems.push(`連到外面：${new URL(r.url()).host}`); });
    if (role !== 'guest') {
      await page.goto(`${ORIGIN}/?demo=${role}`);
      await page.waitForFunction(() => localStorage.getItem('alltrue_session') || localStorage.getItem('parent_portal_token'));
    }
    if (inject) await page.addInitScript(inject);
    await page.goto(ORIGIN + url);
    const settle = async () => {
      // 歡迎畫面會晚一點才蓋上來，所以要連續幾次都沒看到才算
      const cover = page.locator('.brand-idle-layer, .loading-screen');
      for (let clear = 0, i = 0; clear < 4; i += 1) {
        if (i > 60) throw new Error('歡迎或載入畫面一直沒有消失');
        await page.waitForTimeout(300);
        clear = await cover.count() ? 0 : clear + 1;
      }
    };
    await settle();
    const skipPin = page.getByRole('button', { name: /暫不啟用|暫時略過/ });
    if (await skipPin.isVisible()) { await skipPin.click({ timeout: 5000 }); await settle(); }
    const look = async (name) => {
      if (await page.locator('.brand-idle-layer').count()) problems.push('截圖時被歡迎畫面蓋住');
      const text = await visibleText(page);
      for (const t of texts) if (text.includes(t)) seen.add(t);
      if (/preview: no mock|載入失敗|無法載入|載入不了|尚未載入|無法更新/.test(text)) partial = true;
      for (const p of await page.evaluate(() => [...window.__walkMissing])) missing.add(p);
      const file = `${shot}${name}.png`;
      await page.screenshot({ path: file });
      shots.push(path.basename(file));
    };
    const wanted = new URLSearchParams(url.split('?')[1]).get('app_page');
    const now = () => new URL(page.url()).searchParams.get('app_page');
    if (wanted && now() !== wanted) problems.push(`打不開：要去「${wanted}」，系統停在「${now() || '首頁'}」`);
    if (await page.getByTestId('page-load-error').count()) problems.push('畫面顯示「頁面載入失敗」');
    const body = page.locator(role === 'guest' ? '.login-card' : role === 'parent' ? '.standalone-parent-shell' : '.main-content');
    if ((await body.innerText({ timeout: 5000 }).catch(() => '')).trim().length < 20) problems.push('畫面是空白的');
    await look('');
    if (tabs && !problems.length) {
      const list = page.locator('[role=tab]:visible:not([aria-selected=true]):not([disabled])');
      const names = [...new Set((await list.allInnerTexts()).map((t) => t.trim()))].filter(Boolean).slice(0, 6);
      for (const [i, name] of names.entries()) {
        const tab = page.locator('[role=tab]:visible').filter({ hasText: name }).first();
        if (!await tab.click({ timeout: 3000 }).then(() => true, () => false)) continue; // 被視窗蓋住的分頁留給人工
        await page.waitForTimeout(500);
        if (wanted && now() !== wanted) break;
        await look(`-tab${i + 1}`);
      }
    }
  } catch (e) {
    problems.push(`走不完：${e.message.split('\n')[0]}`);
  } finally {
    await ctx.close();
  }
  return { page: key, role, problems: [...new Set(problems)], partial: partial || [...missing].some((p) => key === 'shell' || !BADGES.includes(p)), missing: [...missing], seen: [...seen], shots };
}

/** 對照組：已知壞掉的三種情況一定要抓得到，已知正常的一定要過。抓不到就代表這支腳本不能信。 */
export async function controls(browser, dir) {
  const director = { page: 'control', role: 'director', tabs: false };
  const [good, nowhere, broken, silent] = await Promise.all([
    visit(browser, { ...director, url: '/?app_page=director', texts: ['今日工作台', '這行字不存在'], shot: `${dir}/control-good` }),
    visit(browser, { ...director, url: '/?app_page=no-such-screen', shot: `${dir}/control-nowhere` }),
    visit(browser, { ...director, url: '/?app_page=director', shot: `${dir}/control-broken`,
      inject: () => { new Image().src = 'http://outside.invalid/x.png'; setTimeout(() => { throw new Error('control'); }, 0); } }),
    visit(browser, { ...director, url: '/?app_page=director', shot: `${dir}/control-silent`,
      inject: () => { setTimeout(() => window.fetch('/api/v1/walk-control-no-mock'), 500); } }),
  ]);
  const has = (r, word) => r.problems.some((p) => p.startsWith(word));
  return [
    ['正常畫面要判定打得開', good.problems.length === 0, good.problems.join('；')],
    ['畫面上有的字要看得到、沒有的字不能說看到', good.seen.join() === '今日工作台', good.seen.join()],
    ['不存在的畫面要判定打不開', has(nowhere, '打不開'), nowhere.problems.join('；')],
    ['畫面上的程式錯誤要抓到', has(broken, '程式錯誤'), broken.problems.join('；')],
    ['沒有假資料的請求，畫面沒寫也要記下來', !good.partial === good.missing.every((p) => BADGES.includes(p)) && silent.partial && silent.missing.includes('/api/v1/walk-control-no-mock') && !silent.problems.length, [...silent.missing, ...silent.problems].join('；')],
    ['連到外面的請求要抓到', has(broken, '連到外面'), broken.problems.join('；')],
  ];
}
