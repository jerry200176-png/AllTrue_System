---
owner: jerry (CEO)
review_cycle: quarterly
last_reviewed: 2026-11-06
---

# AllTrue Design System

> **Template decision 2026-11-06 (#4659, Founder)：shadcn-vue（MIT；Reka UI + Tailwind v4）是 AllTrue 永久的元件模板。**
> 新 UI 一律用 `frontend/src/components/ui/`（shadcn-vue）＋本文件 token；`At*`（`components/design-system`）為 **legacy**，隨頁面逐頁遷移退場。
> 本文件較早段落中「ops 頁不用 gradient／hero／pill-everything」等限制，凡與下方 §0 衝突者，以 §0 為準。

## 0. 模板規則（binding）

**每個新頁面、以及任何 agent 實質修改的頁面，一律使用 `components/ui`（shadcn-vue）與下列模板；未動到的頁面逐頁遷移，不一次全改。**

- 模板：大標題 page header、bento 卡片格、大號 tabular 數字、黑色藥丸主按鈕（`--ui-primary` = `--ds-ink`）、藥丸 tabs、柔陰影圓角卡片；每頁最多 **一張** hero 卡，使用 `--ui-hero-gradient`（暖桃→奶油，由品牌色 token 組成）。
- 色彩單一來源仍是 `styles.css` 的 `--ds-*`；shadcn 變數（`--ui-background`、`--ui-primary`、`--ui-ring`…，以 `--ui-` 前綴避免與 `styles.css` 既有 `--primary`/`--accent` 衝突）定義於 `frontend/src/ui.css`，只引用 `--ds-*`，**不複製 hex**。品牌橘是 accent。
- 只有淺色主題；dark 之後再做（在 `ui.css` 加 `.dark` 區塊重新映射）。
- 圖表用 shadcn-vue Chart（Unovis）、圖示用 `lucide-vue-next`，**頁面真的需要時才加**，不預先安裝。
- Tailwind utilities 一律帶 **`tw:` 前綴**（`tw:grid`、`tw:flex`、`tw:hover:bg-accent`），避免與 `styles.css` 既有全域 class（`.grid`、`.card`、`.badge`、`.hidden`…）衝突；legacy CSS 退場後才移除前綴。`cn()` 已設定前綴。
- Tailwind 以 `@tailwindcss/vite` 載入，**無 preflight**，且 utilities 只掃 `components/ui`（見 `ui.css` 註解）；頁面遷移時再擴大 `@source`。
- 新增元件：`npx shadcn-vue@latest add <name>`（`components.json` 已設 `typescript: false`），並釘死版本。

> **單一真相來源（Single Source of Truth）。** 所有前端頁面、元件、新功能 UI 一律照本文件生成，確保介面統一協調。
> 取代 `docs/archive/PORSCHE_VISUAL_SYSTEM.md`（已 superseded，移入 archive）。
> 風格來源：`VoltAgent/awesome-design-md` 的 Stripe `DESIGN.md`，改寫為 AllTrue 補習班管理系統可落地的版本。
> 品味閘門：`CLAUDE.md` 黃線 Y9（#1386 教訓 → #1412 還原）。
> Ops 結構／primitives／pilot：[`docs/design/ALLTRUE_UI_FOUNDATION.md`](design/ALLTRUE_UI_FOUNDATION.md)（Pajamas-led；本檔仍是色票 SSOT）。

## 1. Intent（設計意圖）

AllTrue 的視覺方向是 **淺色優先、專業可信、為「資料與金流」而生**。

補習班管理系統的本質是後台操作工具：主任看儀表板、老師點名/填評量、家長查繳費。所以視覺語言要：

- 淺色為底（白／冷調近白），長時間在明亮辦公室看不刺眼；
- 海軍藍墨（navy ink）取代純黑，沉穩專業；
- **品牌主色採 logo 的橘黃暖色（amber→orange，與登入頁一致）**，作為唯一主行動色，克制使用；
- **金額／堂數／日期一律等寬數字（tabular）**，這是金流產品的隱性信任訊號；
- 圓角藥丸按鈕、細邊框卡片、輕陰影；
- 行銷頁那種彩色 gradient mesh **不採用於後台 ops 頁**；唯一例外是 §0 的 `--ui-hero-gradient`（每頁至多一張 hero 卡）。

### 1.1 Brand / Auth 例外（登入首屏）

`Login.vue`、忘記密碼、公開 landing 是 **品牌表面**，不是 denser ops 頁。

- **允許**（且應保留）：暖橘品牌漸層／輕 mesh、glassmorphism 卡片、克制入場 motion。
- **Token 化**＝色值進 `--ds-*`；**不是**拆掉氣氛換成扁平後台框。
- **禁止**：以 hex KPI、「去 AI 化」、或本文件 §7「禁 mesh」字面理由，未獲 Founder 視覺 GO 就重寫 Login look。
- 反例：PR #1386（Agent 拆光 → Founder 退回 #1412）。正向參考與每頁 design QA 步驟、動態規則：見 `docs/design/UI_FOUNDATION_MIGRATION_SEQUENCING.md`（技能已 vendor 於 `.claude/skills/`；另見 `CLAUDE.md` 黃線 Y9）。

## 2. Design Principles（設計原則）

1. **淺色優先**：預設底色白／冷調近白；深色只用於側欄與夜間模式。
2. **主色要稀有**：`--ds-primary`（橘黃暖色）只給主 CTA 填色、邊框、焦點環；連結與任何橘色文字用 `--ds-primary-text`。一個區塊只放一顆實心主按鈕。
3. **navy 取代黑**：所有內文用 `--ds-ink`（#0d253d），不用純黑 #000。
4. **色彩克制**：黑/白/灰/navy 撐起整頁；橘黃是行動/品牌，semantic 顏色只表達狀態。
5. **金額必 tabular**：任何金額、堂數、人數、百分比用 `font-variant-numeric: tabular-nums`，避免跳動。
6. **品牌一致勝於單頁花俏**：新頁面用 `components/ui` 模板（§0），不自創。

## 3. Color Tokens（色票，定義於 `frontend/src/styles.css`）

落地時對應到既有 CSS 變數，**改 token 值即可全站換膚**（不需逐檔改色）。

| DS Token | 值（light） | 用途 | 對應既有變數 |
|---|---|---|---|
| `--ds-primary` | `#EF6C00` | 填色、邊框、焦點、選中強調（logo 橘黃）；**不可當文字色**（含連結，用 `--ds-primary-text`）；**不可**單獨當白字 CTA 底 | `--primary` `--accent` |
| `--ds-primary-deep` | `#E65100` | hover 加深、次要強調 | `--accent-hover` |
| `--ds-primary-press` | `#D84315` | press（非白字大段文字） | — |
| `--ds-primary-soft` | `#FFB300` | 圖表/UI 點綴（amber）| `--primary-light` |
| `--ds-primary-wash` | `#FFF8E1` | 淡奶油暖底（tag/選中底）| `--primary-bg` |
| `--ds-primary-text` | `#C2410C` | **橘色文字一律用此 token**（白底 5.18:1 AA）；`--ds-primary` 只用於填色／邊框／焦點，不可當文字色（3.08:1）。暗色主題為 `#FFB74D`。`frontend/src/lib/tokenContrast.test.js` 會讀 styles.css 驗證文字配對 ≥4.5:1 | — |
| `--ds-cta` | `#C2410C` | **實心主 CTA 底**（白字 ≥4.5:1 AA） | — |
| `--ds-cta-hover` | `#9A3412` | CTA hover | — |
| `--ds-cta-press` | `#7C2D12` | CTA press | — |
| `--ds-on-cta` | `#ffffff` | CTA 上的字／圖示 | — |
| `--ds-on-brand` | `#0d253d` | 暖色品牌底（amber/orange/wash）上的字 | — |
| `--ds-on-primary` | `#ffffff` | 僅用於大色塊圖示等；**文字 CTA 請用 `--ds-on-cta`** | — |
| `--ds-brand-amber` | `#FFB300` | 品牌 amber（hero／頂條，非文字 CTA）| — |
| `--ds-brand-orange` | `#F57C00` | 品牌 orange（kicker/強調）| — |
| `--ds-brand-gradient` | `linear-gradient(135deg,#FFB300,#F57C00)` | **裝飾**頂條／header；禁止白字疊在此上當 CTA | — |
| `--ds-ink` | `#0d253d` | 內文主色（navy，非純黑）| `--text` `--porsche-ink` |
| `--ds-ink-secondary` | `#273951` | 次要文字 | — |
| `--ds-ink-mute` | `#5b6b84` | 輔助文字、表頭、說明 | `--text-light` `--porsche-ink-soft` |
| `--ds-canvas` | `#ffffff` | 主白面 | `--card-bg` `--modal-bg` |
| `--ds-canvas-soft` | `#f6f9fc` | 冷調頁底、輸入底 | `--bg` `--input-bg` |
| `--ds-hairline` | `#e3e8ee` | 卡片/表格 1px 邊框 | `--border` `--porsche-border` |
| `--ds-hairline-input` | `#a8c3de` | 表單邊框 | — |
| `--ds-success` | `#1a8245` | 完成/健康/已繳 | `--success` `--porsche-green` |
| `--ds-warning` | `#b54708` | 繳費/期限/注意 | `--warning` `--porsche-amber` |
| `--ds-danger` | `#e11d48` | 破壞性/緊急（Stripe ruby 系）| `--danger` `--porsche-red` |
| `--ds-info` | `#C2410C` | 資訊狀態（文字、圖示、框線）；AA：淡黃 wash 上 4.87:1。暗色主題 `#FFB74D` | `--porsche-blue` |

> Semantic 顏色**只**用於狀態（出缺勤、繳費、審核），不可拿來當裝飾或第二主色。

## 4. Typography（字級）

- 字體沿用既有 `Inter` + `Noto Sans TC`（Stripe 的 Söhne 是商用字，Inter 是官方推薦的開源替代）。
- 中文為主的後台，標題不用 Stripe 行銷頁的 thin 300；採 **600/700** 確保中文清晰。
- 英數標題可加負字距 `-0.02em ~ -0.04em` 取得 Stripe 編輯感。
- **金額/數字**：`font-variant-numeric: tabular-nums; letter-spacing: -0.01em;`

| 角色 | size | weight | 用途 |
|---|---|---|---|
| display | clamp(28px,4vw,44px) | 700 | 頁面 hero 標題 |
| h2 / 區塊標題 | 20–22px | 700 | 卡片/區塊標題 |
| h3 | 16–18px | 600 | 小區塊 |
| body | 14–15px | 400 | 內文 |
| caption | 12–13px | 500 | 表頭、說明、meta |
| money | 依情境 | 600 | 金額（必 tabular）|

## 5. Shape & Spacing（形狀與間距）

- 圓角：input/卡片內元件 `8px`、卡片 `12px`、大面板 `16px`、按鈕/標籤 `pill 9999px`。
- 間距基準 4px：`4 / 8 / 12 / 16 / 24 / 32 / 64`。
- 卡片內距 24–32px；表格 cell 10–12px。
- 陰影輕：`0 1px 3px rgba(0,55,112,.08)`（卡片）、`0 8px 24px rgba(0,55,112,.08)`（浮層）。

## 6. Component Language（元件語言）

| 元件 | 規格 |
|---|---|
| **Button / Primary** | （legacy `At*`；新 UI 用 `components/ui` Button＝黑色 `--ds-ink` 藥丸，見 §0）藥丸；底 `--ds-cta`，字 `--ds-on-cta`（AA ≥4.5:1）；hover→`--ds-cta-hover`，press→`--ds-cta-press`。一區塊一顆。**禁止**白字疊 `--ds-brand-gradient`／`--ds-primary-soft`。 |
| **Button / Secondary** | 藥丸；白底、`--ds-primary-text` 字（AA）與 `--ds-primary` 1px 邊。 |
| **Button / Ghost** | 透明底、`--ds-ink` 字、`--ds-hairline` 邊。 |
| **Button / Danger** | 藥丸；底 `--ds-danger`，字白。 |
| **Input** | 白底、`--ds-hairline-input` 1px 邊、圓角 6–8；focus 邊框換 `--ds-primary` + 3px wash 外環。 |
| **Card** | 白底、`--ds-hairline` 1px 邊、圓角 12、Level-1 陰影；hover 邊框加深。 |
| **Metric tile** | 白底；大號 tabular 數字 + 小寫 uppercase 標籤；底部可 2–3px 類別線。 |
| **Badge / Pill** | 藥丸；semantic 色只用於狀態（warning 繳費/期限、success 完成、danger 緊急、info 資訊）。多態功能色（出缺勤 scheduled/reschedule 等）token 不足，見 `TECH_DEBT.md` TD-064。 |
| **Table** | 表頭 `--ds-ink-mute` uppercase；金額欄靠右 + tabular；row hover `--ds-canvas-soft`。 |
| **Dashboard mockup/panel** | 白底細邊框面板，內含表格/圖；陰影 Level-2。 |

### 6.1 狀態、動作、被擋（2026-11-28 起，先用在帳務）

一列資料「現在是什麼狀態、能做什麼、不能做時為什麼」由後端決定，畫面照著顯示。來源：in-app #601–#611 有一半是「畫面說能做、送出被擋」。

1. **能不能做，由後端說。** 畫面不自己組條件決定按鈕。後端在讀取時就回答，用的必須是送出時同一個檢查函式（範例：`Billing/RecordGate` → 帳務抽屜 `record_block`；`Billing/WaiveGate` → 帳務中心 `waive_block`）。新增或修改一個動作時，加一條測試：「讀取時說被擋 ⇔ 送出時用同一個代碼和句子拒絕」。
2. **被擋要說原因，並給下一步。** 不藏起來、不默默變灰。選單項目用 `disabled` + `reason`（`ActionMenu` 已支援）；單獨的按鈕改成一行原因。原因用後端回傳的句子，不在前端另寫一份。
3. **狀態用文字＋顏色。** 用 `StatusBadge`（`components/ui/page/StatusBadge.vue` + `tones.js`），不能只靠顏色或圖示。
4. **細節按需展開，最多收一層。** 金額、主要動作、錯誤和被擋原因不收起來。
5. **圖示只用 lucide；只有圖示的按鈕要有 `aria-label`，點擊區 ≥44px。**

## 7. Forbidden Patterns（禁止）

- 純黑 `#000` 內文（用 navy `--ds-ink`）。
- 用 navy/indigo 等冷色當主 CTA（主 CTA 用 `--ds-cta` 暖色深橘）。
- 白字疊在 `--ds-brand-gradient`／`--ds-primary`／`--ds-primary-soft` 當可讀 CTA（對比不足 AA）。
- 行銷頁彩色 gradient mesh **灌進後台 ops／表格／儀表板**（Login / Auth 品牌首屏除外，見 §1.1；§0 的單張 `--ui-hero-gradient` hero 卡除外）。
- 為 hex baseline 下降而刪除既有品牌氣氛（glass / mesh / motion），導致視覺變醜。
- 一個元件超過兩個 accent 色。
- 金額/數字不套 tabular。
- 硬寫新色票（已有 `--ds-*` token 就用 token）。
- 頁面自創、無法對回本文件的視覺實驗（Brand/Auth refinement 須 Founder GO）。
- 畫面顯示一個送出後會被後端拒絕的按鈕（見 §6.1）；或灰掉的按鈕沒有寫原因。
- 用加說明文字來修「看不懂」（Founder 2026-12-09 減法）：改規則或拿掉步驟，讓問題不會出現。`smallprint` 計數（`text-tpl-caption`、`role="note"`）只能變少，見 `scripts/check-ui-ratchet.mjs`。

## 8. Token-level Rebrand 策略（為何能全站統一）

全站既有頁面都消費 `--primary` / `--accent` / `--text` / `--porsche-*` 等 CSS 變數。本系統把這些變數**重新指向 `--ds-*` Stripe 值**，因此：

1. **地基 PR** 改 token 值 → 全站立即換成 Stripe 觀感（最高槓桿、低風險、純 CSS）。
2. **逐頁 PR** 再精修：按鈕改藥丸、金額套 tabular、hero/metric 對齊規格。

這是 Stripe / Shopify Polaris / GitHub Primer 做品牌改版的標準路徑：先換 token，再逐面精修，絕不一次改 62 檔。

## 9. Rollout Order（逐頁順序）

順序、每頁做到哪、完成定義只看 [`docs/design/UI_FOUNDATION_MIGRATION_SEQUENCING.md`](design/UI_FOUNDATION_MIGRATION_SEQUENCING.md)。這裡原本的 2026-06 順序已停用。

## 10. Rollout Tracker（2026-06-06 的 hex 清理，已結束；現行進度見 §9 的連結）

Epic：[#687](https://github.com/jerry200176-png/AllTrue_System/issues/687)

| 層級 | 主題 | Issue | 狀態 |
|---|---|---|---|
| 基礎建設 | 共用元件 AtButton/AtCard/AtEmpty/AtMetric | [#688](https://github.com/jerry200176-png/AllTrue_System/issues/688) | **Done** 2026-06-06 |
| 基礎建設 | CI lint：擋新增 raw hex | [#689](https://github.com/jerry200176-png/AllTrue_System/issues/689) | **Done** |
| 基礎建設 | UI 文案規範 `GUIDE_UI_COPY.md` | [#690](https://github.com/jerry200176-png/AllTrue_System/issues/690) | **Done** |
| 基礎建設 | 表單欄位標準化 AtInput/Select/Textarea | [#702](https://github.com/jerry200176-png/AllTrue_System/issues/702) | **Done** 2026-06-14 |
| 基礎建設 | Toast / 通知樣式統一 | [#708](https://github.com/jerry200176-png/AllTrue_System/issues/708) | **Done** 2026-06-14 |
| 外殼 | App 側欄 / Topbar / FAB / loading | [#698](https://github.com/jerry200176-png/AllTrue_System/issues/698) | **Done** |
| Wave 1 輕量 | DirectorDashboard/TeacherHome/LearningRecords/SmartCalendar | PR [#686](https://github.com/jerry200176-png/AllTrue_System/pull/686) | **Done** |
| Wave 1 補完 | DirectorDashboard / TeacherHome / LearningRecords 深度 | [#699](https://github.com/jerry200176-png/AllTrue_System/issues/699) | **Done** 2026-06-13 |
| Wave 1 補完 | SmartCalendar 深度（G-007 回歸必測）| [#700](https://github.com/jerry200176-png/AllTrue_System/issues/700) | **Done** 2026-06-13 |
| Wave 2 頁面 | CourseManagement + modals | [#691](https://github.com/jerry200176-png/AllTrue_System/issues/691) | **Done** |
| Wave 2 頁面 | StudentsList | [#692](https://github.com/jerry200176-png/AllTrue_System/issues/692) | **Done** |
| Wave 2 頁面 | TeachersList | [#693](https://github.com/jerry200176-png/AllTrue_System/issues/693) | **Done** 2026-06-13 |
| Wave 2 頁面 | 金流三頁（TuitionCollection/Report/PayReport）| [#694](https://github.com/jerry200176-png/AllTrue_System/issues/694) | **Done** 2026-06-13 |
| Wave 2 頁面 | AttendancePage | [#695](https://github.com/jerry200176-png/AllTrue_System/issues/695) | **Done** 2026-06-13 |
| Wave 3 頁面 | ParentPortal / ParttimePayroll / BugReports 等 | [#696](https://github.com/jerry200176-png/AllTrue_System/issues/696) | **Done** 2026-06-13 |
| Wave 3 頁面 | Login.vue DS polish（pilot） | [#1386](https://github.com/jerry200176-png/AllTrue_System/pull/1386) | **Reverted** by [#1412](https://github.com/jerry200176-png/AllTrue_System/pull/1412)（氣氛不可為 hex 犧牲） |
| 流程 | 品牌表面品味閘門（Login/Auth） | `CLAUDE.md` 黃線 Y9 | **Done** 2026-07-24 |
| 元件 | 橫切 components（modal/Select/排課器）母單 | [#701](https://github.com/jerry200176-png/AllTrue_System/issues/701) | **Done** 2026-06-14 |
| UX | 導覽教學去 emoji + Popover DS | [#703](https://github.com/jerry200176-png/AllTrue_System/issues/703) | **Done** 2026-06-13 |
| 產品決策 | EngagementRank/SystemTrust/AmbientMusic 收斂 | [#704](https://github.com/jerry200176-png/AllTrue_System/issues/704) | **Closed** 2026-06-14 |
| 流程 | PR Design Review Gate（PR template checklist）| [#697](https://github.com/jerry200176-png/AllTrue_System/issues/697) | **Done** |
| 流程 | QA smoke 手冊 `GUIDE_DESIGN_QA_SMOKE.md` | [#705](https://github.com/jerry200176-png/AllTrue_System/issues/705) | **Done** |
| 流程 | hex baseline KPI 腳本 | [#706](https://github.com/jerry200176-png/AllTrue_System/issues/706) | **Done** |
| 流程 | in-app #154 回報者驗收結案流程 | [#707](https://github.com/jerry200176-png/AllTrue_System/issues/707) | **Done** 2026-06-06 |
| 文件 | RULE_DESIGN_SYSTEM rollout tracker | [#709](https://github.com/jerry200176-png/AllTrue_System/issues/709) | **Done** |

> **Baseline（2026-06-06）**：pages 2966 hex、components 834 hex、grand total 3800。  
> 目標：高曝光 10 頁完成後 pages hex 降 ≥80%。  
> 執行 `npm run metrics:design-hex` 可隨時更新計數。

---

## 11. Design Hex Guard（CI 防回歸，#689）

為避免「越治理越亂」，CI 以 **blocking lint** 擋住**新增**的 raw hex 色票。

**機制**：`docs/design-hex-baseline.json`（由 `scripts/design-hex-count.sh` 產生的每檔 hex 快照）為基準；`scripts/check-no-raw-hex.sh` 重算當前每檔數量，任何 `.vue` 檔**高於 baseline** 即報違規。計數器會排除 Vue HTML、JS/CSS 註解，但字串與 style 內容中的合法 3/4/6/8 位 hex 仍計入。

**本機檢查**：

```bash
cd frontend && npm run lint:design
```

**如何修一筆違規**：

1. 找到違規檔與行（lint 輸出 `path: base → cur`）。
2. 把 raw `#hex` 改成對應 design token：`var(--ds-ink)`、`var(--ds-primary)`、`var(--ds-canvas-soft)` 等（見 §3）。
3. 功能語意色 token 不足時（出缺勤多態等），暫保留並登記 `TECH_DEBT.md` TD-064。

**治理既有頁面使 hex 下降後**（baseline 需同步下修，才能鎖住新成果）：

```bash
bash scripts/design-hex-count.sh > docs/design-hex-baseline.json
```

> Phase 2b 已完成（#737）：guard 在 `ci.yml`「Design raw-hex guard (blocking)」為 blocking；只有 PR 的 hex 計數註記仍是 `continue-on-error`。
