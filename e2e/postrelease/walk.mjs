#!/usr/bin/env node
// 上線後實際點一遍。用法與流程：docs/sop/POST_RELEASE_WALK.md
//   node e2e/postrelease/walk.mjs 6713 6755            這次上線的 PR 編號
//   node e2e/postrelease/walk.mjs --release v2026.12.27.5   或 GitHub Release 的 tag
//   加 --plan-only 只列清單、不開瀏覽器；--self-test 只檢查這支腳本自己
// 結束代碼：0 正常、1 有畫面打不開、2 腳本自己壞了或輸入不對（結果不能用）
import { execFileSync, spawnSync } from 'node:child_process';
import { existsSync, mkdirSync, rmSync, writeFileSync } from 'node:fs';
import path from 'node:path';
import { AUTO_ROLES, ROLE_LABEL, ROOT, SHARED_OVER, buildPlan, changedTexts, loadScreens, mapFile } from './map.mjs';
import { controls, openPreview, visit } from './browser.mjs';

const REPO = 'repos/jerry200176-png/AllTrue_System';
const NEAREST = 3; // 共用零件影響很多畫面時，人工只點最靠近的幾個
const gh = (...args) => JSON.parse(execFileSync('gh', ['api', ...args], { encoding: 'utf8', maxBuffer: 64 << 20 }));
const git = (...args) => spawnSync('git', ['-C', ROOT, ...args], { encoding: 'utf8' });
class Broken extends Error {}

function fetchPr(number) {
  const pr = gh(`${REPO}/pulls/${number}`);
  const files = gh('--paginate', '--slurp', `${REPO}/pulls/${number}/files?per_page=100`).flat();
  if (files.length !== pr.changed_files) throw new Broken(`#${number} 應有 ${pr.changed_files} 個檔案，只讀到 ${files.length} 個`);
  return { number, merged: pr.merge_commit_sha && pr.merged_at ? pr.merge_commit_sha : null, title: pr.title.replace(/^\w+(\([^)]*\))?!?:\s*/, '').replace(/\s*[（(][^（()）]*#\d+[^（()）]*[)）]/g, ''),
    files: files.map(({ filename, patch }) => ({ filename, patch })) };
}

/** 眼前這份程式一定要包含這些 PR，否則走的是舊畫面。 */
function requireMerged(prs) {
  const head = git('rev-parse', 'HEAD').stdout.trim();
  for (const pr of prs) {
    if (!pr.merged) throw new Broken(`#${pr.number} 還沒合併，不是已上線的版本`);
    if (git('merge-base', '--is-ancestor', pr.merged, head).status === 0) continue;
    const status = (() => { try { return gh(`${REPO}/compare/${pr.merged}...${head}`).status; } catch { return 'unknown'; } })();
    if (!['ahead', 'identical'].includes(status)) throw new Broken(`這份程式碼沒有包含 #${pr.number}，請先更新到最新的 main`);
  }
  return head;
}

// ---- 自檢 ----
function mapChecks() {
  const screens = loadScreens();
  const kind = (f, patch) => mapFile(f, screens, patch);
  const pages = (f, patch) => [...kind(f, patch).hits.keys()];
  const plan = buildPlan([{ number: 1, files: [{ filename: 'frontend/src/pages/SmartCalendar.vue', patch: "+  <b>新的提示文字</b>\n-  <b>舊的提示文字</b>\n+  // 這是註解不要列" },
    { filename: 'backend/app/Console/Commands/NoSuch.php' }, { filename: 'who/knows.bin' }, { filename: 'docs/INDEX.md' }] }], screens);
  const noFile = [...screens.values()].filter((s) => !s.file || !existsSync(path.join(ROOT, s.file))).map((s) => s.page);
  return [
    ['選單上每個畫面都找得到程式檔', screens.size > 20 && !noFile.length, `${screens.size} 個畫面；找不到：${noFile.join('、') || '無'}`],
    ['改行事曆頁 → 主任和老師的行事曆', pages('frontend/src/pages/SmartCalendar.vue').join() === 'calendar' && screens.get('calendar').roles.filter((r) => !r.named).map((r) => r.role).join() === 'director,teacher', pages('frontend/src/pages/SmartCalendar.vue').join()],
    ['改共用按鈕 → 算共用零件', pages('frontend/src/components/ui/button/Button.vue').length > SHARED_OVER, `${pages('frontend/src/components/ui/button/Button.vue').length} 個畫面`],
    ['改後端 → 找得到用它的畫面', kind('backend/app/Http/Controllers/StudentController.php').via === 'back' && pages('backend/app/Http/Controllers/StudentController.php').includes('students'), pages('backend/app/Http/Controllers/StudentController.php').join()],
    ['只有總部看得到的區塊 → 不叫主任去找', kind('frontend/src/components/AiActivityCard.vue').open.size === 0 && kind('frontend/src/pages/SmartCalendar.vue').open.size === 1, 'AiActivityCard'],
    ['對不到畫面的檔案會列出來', plan.unmapped.length === 2 && plan.none.length === 1 && plan.total === 4, `列出 ${plan.unmapped.length} 個`],
    ['改掉的字挑得出來', changedTexts("+  <b>新的提示文字</b>\n-  <b>舊的提示文字</b>\n+  // 這是註解不要列\n+  <p>舊的提示文字</p>").join() === '新的提示文字', changedTexts('+  <b>新的提示文字</b>').join()],
  ];
}
function requirePass(title, checks) {
  console.error(`自檢：${title}`);
  for (const [name, ok, detail] of checks) console.error(`  ${ok ? '通過' : '失敗'}  ${name}${ok ? '' : `（實際：${detail || '沒有抓到'}）`}`);
  const bad = checks.filter(([, ok]) => !ok).length;
  if (bad) throw new Broken(`自檢有 ${bad} 項失敗`);
}

// ---- 決定哪些自動、哪些人工 ----
function split(plan) {
  const all = [...plan.screens.values()];
  const focus = (s) => s.changes.some((c) => !c.shared);
  const nearest = new Set();
  for (const key of new Set(all.flatMap((s) => s.changes.filter((c) => c.shared).map((c) => `${c.pr} ${c.via}`)))) {
    const dist = (s) => Math.min(...s.changes.filter((c) => c.shared && `${c.pr} ${c.via}` === key).map((c) => c.dist));
    all.filter((s) => s.page !== 'shell' && Number.isFinite(dist(s))).sort((a, b) => dist(a) - dist(b)).slice(0, NEAREST).forEach((s) => nearest.add(s.page));
  }
  // 有些改動只有特定角色看得到（總部區塊、版本更新卡的對象）；每個角色只列自己看得到的改動
  const forRole = (s, r) => s.changes.filter((c) => (c.roles ? c.roles.includes(r.role) : !r.named));
  const closest = (s) => (s.page === 'release-notes' ? 90 : 0) + Math.min(...s.changes.map((c) => c.dist + (c.shared ? 50 : 0)));
  const label = (t) => (/[。，…]/.test(t) ? 100 : 0) + t.length; // 按鈕、標題比整句提示好找
  const stops = all.sort((a, b) => closest(a) - closest(b)).flatMap((s) => s.roles.map((r) => ({ ...s, ...r, roles: undefined, changes: forRole(s, r) }))).filter((s) => s.changes.length)
    .map((s) => ({ ...s, manual: focus(s) || nearest.has(s.page), back: s.changes.some((c) => c.via === 'back'), front: s.changes.some((c) => c.via === 'front'),
      texts: [false, true].flatMap((shared) => [...new Set(s.changes.filter((c) => c.shared === shared).flatMap((c) => c.texts))].sort((a, b) => label(a) - label(b))) }))
    .map((s) => ({ ...s, auto: AUTO_ROLES.includes(s.role) && s.front }));
  const kept = new Set(stops.flatMap((s) => s.changes));
  if (all.some((s) => s.changes.some((c) => !kept.has(c)))) throw new Broken('有改動分不到任何角色');
  return stops;
}

async function runAll(browser, stops, dir) {
  const queue = stops.filter((s) => s.auto);
  await Promise.all([1, 2, 3, 4].map(async () => {
    for (let s = queue.shift(); s; s = queue.shift()) s.result = await visit(browser, { ...s, shot: `${dir}/${s.page}-${s.role}` });
  }));
}

/** 只有「打得開、資料齊、改的字全看到、沒動到後端」才算不用人再點。 */
const confirmed = (s) => s.result && !s.result.problems.length && !s.result.partial && !s.back && s.texts.length > 0
  && s.texts.every((t) => s.result.seen.includes(t)) && !s.changes.some((c) => c.noPatch);

// ---- 報告（貼到上線單） ----
function report({ prs, plan, stops, head, name, planOnly }) {
  const title = new Map(prs.map((p) => [p.number, p.title]));
  const out = [`# 上線後點一遍：${name}`, '', `程式版本 ${head.slice(0, 9)}。自動的部分用假資料，沒有連正式站；截圖不含真實資料。`, ''];
  for (const p of prs) out.push(`- #${p.number} ${p.title}`);
  const id = (s) => `【${ROLE_LABEL[s.role]}】${s.label}`;
  const bad = stops.filter((s) => s.result?.problems.length);
  if (bad.length) out.push('', `## 打不開，先處理（${bad.length}）`, '', ...bad.map((s) => `- ${id(s)}：${s.result.problems.join('；')}（截圖 ${s.result.shots.join('、') || '無'}）`));

  const todo = stops.filter((s) => s.manual && !confirmed(s));
  out.push('', `## 請人點（${todo.length}）`, '', '用平常的帳號打開正式站，只看，不要按儲存或送出。沒找到某句字不一定是壞掉：可能要點進去、出錯時、或別的角色才看得到。', '');
  for (const s of todo) {
    const left = s.texts.filter((t) => !s.result?.seen.includes(t));
    out.push(`- [ ] ${id(s)}：打開${s.where}`);
    const why = new Map(); // PR → 是否只是連帶影響
    for (const c of s.changes) why.set(c.pr, (why.get(c.pr) ?? true) && c.shared);
    const direct = [...why.values()].includes(false);
    for (const [pr, onlyShared] of why) if (!direct || !onlyShared) out.push(`  - 這次改了：${title.get(pr)}（#${pr}${onlyShared ? '，改的是共用零件' : ''}）`);
    const indirect = direct ? [...why].filter(([, shared]) => shared).map(([pr]) => `#${pr}`) : [];
    if (indirect.length) out.push(`  - 也用到 ${indirect.join('、')} 改的共用零件`);
    if (left.length) out.push(`  - 找找看這些字：${left.slice(0, 5).map((t) => `「${t}」`).join('')}${left.length > 5 ? `，另有 ${left.length - 5} 句在 plan.json` : ''}`);
    if (s.back) out.push('  - 後端有改，假資料看不出來：看數字和名單對不對（這個畫面是從程式推測的）');
    if (s.changes.some((c) => c.noPatch)) out.push('  - 改動太大，GitHub 沒給內容，請整頁看過');
    if (s.result && !s.result.problems.length) out.push(`  - 假資料環境：打得開${s.result.partial ? '，但有區塊沒有假資料、沒看到內容' : ''}（截圖 ${s.result.shots.join('、')}）`);
    else if (!s.auto && !planOnly) out.push(`  - 沒有自動看：${s.front ? '假資料環境沒有這個身分' : '只改到後端'}`);
  }
  if (!todo.length) out.push('- 無');

  if (!planOnly) {
    const done = stops.filter((s) => s.result && !s.result.problems.length);
    const line = (s) => `- ${id(s)}${s.result.partial ? '（有區塊沒有假資料）' : ''}：${s.result.shots.join('、')}`;
    const sure = done.filter(confirmed);
    out.push('', `## 自動看過、改的字都有出現，不用再點（${sure.length}）`, '', ...(sure.length ? sure.map(line) : ['- 無']));
    const rest = done.filter((s) => !s.manual && !confirmed(s));
    if (rest.length) out.push('', `## 用到同一個共用零件，自動打開過、沒有壞（${rest.length}）`, '', '只確認打得開，沒有確認改的地方。', '', ...rest.map(line));
  }
  const skipped = stops.filter((s) => !s.manual && !s.result);
  if (skipped.length) out.push('', `## 可能受影響，但這次沒有看（${skipped.length}）`, '', skipped.map(id).join('、'));

  out.push('', `## 對不到畫面的改動（${plan.unmapped.length}）`, '');
  out.push(...(plan.unmapped.length ? plan.unmapped.map((f) => `- #${f.pr} \`${f.file}\`：${f.why}`) : ['- 無']));
  const kinds = Object.entries(Object.groupBy(plan.none, (f) => f.why)).map(([k, v]) => `${k} ${v.length} 個`);
  out.push('', `共 ${plan.total} 個改動檔案，全部有交代。不影響畫面的：${kinds.join('、') || '無'}。`);
  return `${out.join('\n')}\n`;
}

async function main(argv) {
  const flags = new Set(argv.filter((a) => a.startsWith('--')));
  const unknown = [...flags].find((f) => !['--self-test', '--plan-only', '--release'].includes(f));
  if (unknown) throw new Broken(`不認得 ${unknown}`);
  const values = argv.filter((a) => !a.startsWith('--'));
  const selfTest = flags.has('--self-test');
  const planOnly = flags.has('--plan-only');
  let numbers = values.map((v) => v.replace(/^#/, ''));
  if (flags.has('--release')) {
    if (values.length !== 1 || !/^v[\d.]+$/.test(values[0])) throw new Broken('--release 後面要一個 tag，例如 v2026.12.27.5');
    numbers = [...gh(`${REPO}/releases/tags/${values[0]}`).body.matchAll(/\/pull\/(\d+)/g)].map((m) => m[1]);
  }
  numbers = [...new Set(numbers)];
  if (!selfTest && (!numbers.length || numbers.some((n) => !/^\d+$/.test(n)))) throw new Broken('要給這次上線的 PR 編號，例如：node e2e/postrelease/walk.mjs 6713 6755');

  requirePass('找畫面', mapChecks()); // 每次都先檢查自己
  const name = selfTest ? 'self-test' : flags.has('--release') ? values[0] : numbers.map((n) => `#${n}`).join(' ');
  const dir = path.join(ROOT, 'e2e/postrelease/out', name.replace(/#/g, '').replace(/ /g, '-').slice(0, 80));
  rmSync(dir, { recursive: true, force: true });
  mkdirSync(dir, { recursive: true });
  const prs = selfTest ? [] : numbers.map((n) => fetchPr(Number(n)));
  const head = selfTest ? '' : requireMerged(prs);
  const plan = buildPlan(prs);
  const stops = split(plan);
  if (selfTest || (!planOnly && stops.some((s) => s.auto))) {
    if (git('status', '--porcelain', '--', 'frontend').stdout.trim()) console.error('注意：frontend/ 有還沒 commit 的改動，截圖會包含它們');
    const preview = await openPreview();
    try {
      requirePass('開畫面', await controls(preview.browser, dir));
      await runAll(preview.browser, stops, dir);
    } finally { await preview.close(); }
  }
  if (selfTest) { console.error('自檢全部通過'); return 0; }
  const text = report({ prs, plan, stops, head, name, planOnly });
  writeFileSync(path.join(dir, 'report.md'), text);
  writeFileSync(path.join(dir, 'plan.json'), JSON.stringify({ prs: prs.map(({ files, ...p }) => p), stops, unmapped: plan.unmapped, none: plan.none }, null, 1));
  console.log(text);
  console.error(`報告與截圖：${dir}`);
  return stops.some((s) => s.result?.problems.length) ? 1 : 0;
}

main(process.argv.slice(2)).then((code) => { process.exitCode = code; }, (e) => {
  console.error(`\n這次結果不能用：${e instanceof Broken ? e.message : e.stack}`);
  process.exitCode = 2;
});
