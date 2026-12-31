# AllTrue Docs Index — Service Catalog

> **INDEX = registry only. NOT a decision or execution system.**
>
> **Single runtime spec:** [`docs/CONTROL_PLANE_CONTRACT.md`](CONTROL_PLANE_CONTRACT.md) (I1–I5) — supreme on conflict  
> **Decision (I3):** INCIDENT stack via [`INCIDENT_RUNTIME_LOOP.md`](INCIDENT_RUNTIME_LOOP.md)  
> **Execution (I1):** [`.github/workflows/deploy.yml`](../.github/workflows/deploy.yml) only  
> **Audit / conflicts:** [`CONTROL_PLANE_AUDIT.md`](CONTROL_PLANE_AUDIT.md) · [`CONTRADICTION_REGISTRY.md`](CONTRADICTION_REGISTRY.md) · [`audits/alltrue-nine-domain-engineering-audit-2026-09-17.md`](audits/alltrue-nine-domain-engineering-audit-2026-09-17.md)

> **Source of truth:** trusted applicable policy on `origin/main`; current code/config/runtime establish facts, not permission. Candidate branch policy cannot authorize itself.

---

## Start here (task navigation)

先讀本節與 `AGENTS.md` 的必讀清單（每次都要），再按任務讀下方對應節；其餘 catalog／歷史不用通讀。
`AGENTS.md` 的必讀政策、Founder standing decisions、P0 與條件分支仍完整適用。
依**任務意圖、操作、實際 diff、依賴與可能效果**選規則聯集；影響擴大時補載。
UI 名稱不排除帳務／權限效果；路徑、關鍵字或搜尋 top-k 不能單獨決定必讀規則。

| 任務效果 | 載入本 INDEX 的節 + 原文規則 |
|---|---|
| UI／文案 | §前端開發；`AGENTS.md` 條件分支仍須判斷 |
| 排課／出勤／扣堂 | §後端開發 + §前端開發；`AGENTS.md` 的排課條件分支、相關 regression 全文 |
| 帳務／繳費／收據 | §後端開發；`AGENTS.md` 的計費條件分支（含例外與引用） |
| identity／permission／PII | §資安審查 + `ROLE_PLAYBOOK.md`；相關 security／campus 規則 |
| in-app | `AGENTS.md` 指定的共用 product-loop skill → 其必要原文；再依實際修復效果加載 |
| merge／release／正式操作 | §部署 / 維運 + `governance/RISK_BASED_MERGE_POLICY.md`；核對 merge 的間接觸發效果 |
| 文件／控制面 | 受影響政策、adapter 與執行機制；純導航不用讀完整治理目錄 |

按段工具（可選；不產生索引、不摘要、不截斷）：
`node scripts/ci/docs-section.mjs --section docs/INDEX.md 'Start here (task navigation)'`。
其他節可用 `node scripts/ci/docs-section.mjs --outline docs/INDEX.md` 定位；輸出含 path、行範圍、HEAD 與內容 SHA-256。
舊摘要須對照來源版本；來源不符直接重讀。工具／章節失效時以 `rg -n '^#{1,6} ' <file>`
定位後讀完整適用章節（含子節、例外及引用），不要把缺資料當允許或自行省略規則。
搜尋含 `.agents/skills`、`.claude/skills`、`.github` 與
`governance` 的必要受信任檔案；只掃任務相關 repo，排除 `.local`、`.env*`、secrets、私人證據。
`docs/archive`、plans／proposals／舊 run 僅按需搜尋；未生效提案不能取代現行規則。

月結誤登收款／拆期的準備與執行邊界：[2026-09-29 更正計畫](plans/2026-09-29-monthly-accounting-correction.md)；核准單案已完成驗證；本修訂收尾單案資格，通用修復仍保持 planned。

| Question | Canonical answer |
|----------|------------------|
| 我要從哪裡開始？ | `AGENTS.md` → [`governance/COMPANY_CONSTITUTION.md`](governance/COMPANY_CONSTITUTION.md) → this INDEX → task-specific row below |
| 一件事從需求／回報到上線要過哪些關？ | [`sop/DELIVERY_LIFECYCLE.md`](sop/DELIVERY_LIFECYCLE.md)（九個階段、三條車道、守門角色、SLA；唯一出處） |
| 現在的工程主線是什麼？ | [`architecture/ALLTRUE_ENGINEERING_NORTH_STAR.md`](architecture/ALLTRUE_ENGINEERING_NORTH_STAR.md) → 排課根治 [`architecture/RFC_SCHEDULE_OCCURRENCE_IDENTITY.md`](architecture/RFC_SCHEDULE_OCCURRENCE_IDENTITY.md)（TD-076；**非**整包重構） |
| 這個服務誰負責？ | Machine catalog [`catalog/services.json`](catalog/services.json) → [`catalog/SERVICES_INDEX.md`](catalog/SERVICES_INDEX.md) |
| production 怎麼部署？ | [`.github/workflows/deploy.yml`](../.github/workflows/deploy.yml) only (contract I1) |
| 出事怎麼回滾？ | [`RUNBOOK_ROLLBACK.md`](RUNBOOK_ROLLBACK.md) + deploy prior SHA; data repairs use Repair Manifest rollback |
| 哪份規則是權威？ | Constitution → Control Plane Contract → product overlay → adapters (`AGENTS`/`CLAUDE`) |
| 哪些只是歷史？ | Paths under `docs/archive/` + files marked Historical; radar `runs/` = generated evidence |
| bug 如何追溯到 production？ | [`878-release-deploy-trace.md`](runbooks/878-release-deploy-trace.md) → in-app bug → PR → target SHA/deploy Actions → `deployment.json` backend/frontend identity → health/smoke → repair run/KG row ([`knowledge/KNOWLEDGE_GRAPH.md`](knowledge/KNOWLEDGE_GRAPH.md)) |
| 文件是否仍有效？ | 日期／連結僅線索。核對適用批准、權威順序與明確 supersedes；規範對照現行政策，事實對照 code/config/runtime。衝突先調查是漂移、未實作或 regression，不盲選較新、較嚴或已在 main 者 |

**Worktree ban:** never edit `/home/jerry/alltrue` — [`governance/WORKTREE_POLICY.md`](governance/WORKTREE_POLICY.md).  
**Merge risk:** [`governance/RISK_BASED_MERGE_POLICY.md`](governance/RISK_BASED_MERGE_POLICY.md) (R0–R3 classify risk). **Operator:** fleet [portfolio-ops `AUTONOMY_POLICY`](https://github.com/jerry200176-png/portfolio-ops/blob/main/governance/AUTONOMY_POLICY.md) — T0–T2 follow their required checks and review; T3/protected actions require a concrete Founder decision at the protected boundary.

**九大工程面向執行計畫（2026-10-13 量測版，Refs #3115）：** [`plans/2026-10-13-nine-area-engineering-plan.md`](plans/2026-10-13-nine-area-engineering-plan.md)（10 月基準、12 月主線核對與待驗證項目。UI 依 [設計規則 §0](RULE_DESIGN_SYSTEM.md)）。

**PR 自動審核與 CI 追蹤：** [`plans/2026-10-02-codex-pr-review-automation.md`](plans/2026-10-02-codex-pr-review-automation.md)（設定、去重、停用與回復）。

**CI governance / preflight:** [`governance/CI_GOVERNANCE.md`](governance/CI_GOVERNANCE.md) · `npm run ci:preflight`  
**Autonomous Execution Harness:** [`harness/HARNESS_STATUS.md`](harness/HARNESS_STATUS.md) · `python3 -m scripts.harness status`

---

> **前人種樹，後人乘涼。** 本檔只做指標定位；runtime 不讀 INDEX。

---

## Takeover recall（問題 → 文件／issue；只放指標）

活的狀態先讀 [`RUNBOOK_HANDOFF.md`](RUNBOOK_HANDOFF.md)（SessionStart 會印；超過 7 天視為 STALE，需對 GitHub 驗證）。

| 接手問題 | 去哪看 |
|---|---|
| POP in-app 每日上限、何時重置 | `docs/pop/adr/ADR-POP-015-standing-policy-inapp-lifecycle.md`（Asia/Taipei 日） |
| 為什麼 release train 停手 | `RUNBOOK_HANDOFF.md` 「Deploy / POP 常見坑」；`.github/workflows/deploy.yml` |
| deploy 後如何 resolve in-app report | `docs/changes/2026-10-22-pop-inapp-resolve-after-deploy.md`、`docs/sop/DELIVERY_LIFECYCLE.md`、`docs/CHAT_BUG_SYSTEM.md` |
| SourceRef／issueOwnsReport 失敗 | `backend/app/Operations/Inapp/InappReportResolveEvidence.php`、`docs/changes/2026-10-07-f14-ownership-rule.md` |
| 某 issue/PR（如 #4455、#3868、#4623）現在卡在哪 | `RUNBOOK_HANDOFF.md` 「進行中」→ 該 issue 最新留言（`gh issue view <n>`） |
| #4455 package ledger 修復 | `docs/incidents/RM-PACKAGE-LEDGER-NET-REPAIR-4455.md`、`docs/changes/*-4455.md` |
| 合約編號查詢 UI 在哪 | 個人資料 → 安全性（super_admin）；`docs/changes/2026-10-28-superadmin-contract-lookup.md` |
| 合約 Charge 更正規則（#3868） | `docs/incidents/RM-CONTRACT-CHARGE-CORRECTION-3868.md`、`docs/changes/2026-10-29-pop-contract-charge-correction-3868.md`（Rate × 堂數） |
| 合約只留已上堂數單案結清（#5617） | `docs/incidents/RM-UNUSED-LESSONS-CLOSEOUT-5617.md`、`docs/changes/2026-11-25-pop-unused-lessons-closeout-5617.md` |
| 加購堂數補建的過去堂次移除（#5803） | `docs/incidents/RM-BACKFILLED-PAST-LESSONS-5803.md`、`docs/changes/2026-12-02-pop-backfilled-past-lessons-5803.md` |
| 堂次 48562 改派輔導合約 4955 單案更正 | `docs/incidents/RM-LESSON-REASSIGN-48562.md`、`docs/changes/2026-12-07-pop-lesson-reassign-48562.md` |
| 學生 2219 多科方案重建與改派單案更正 | `docs/incidents/RM-PACKAGE-REASSIGN-2219.md`、`docs/changes/2026-12-07-pop-package-reassign-2219.md` |
| Founder 要批的事／誰可 merge | `docs/governance/FOUNDER_STANDING_DECISIONS.md` |
| 找不到時 | `git grep -n '<關鍵字>' -- docs/changes docs/incidents`（changes 依日期命名） |

---

## 🗂️ Structured service catalog (registry schema)

**Schema (required fields per row):** `service name` · `role` · `execution owner` · `incident linkage` · `SLO`

**Production incident?** → [`CONTROL_PLANE_CONTRACT.md`](CONTROL_PLANE_CONTRACT.md) → [`INCIDENT_RUNTIME_LOOP.md`](INCIDENT_RUNTIME_LOOP.md)

| Service name | Role | Execution owner | Incident linkage | SLO |
|--------------|------|-----------------|------------------|-----|
| POP (Production Operations Platform) | prod | [`docs/pop/adr/README.md`](pop/adr/README.md) · [`operations/catalog.yaml`](../operations/catalog.yaml) | Architecture Freeze 2026-07-16; Phase 1 ADR + catalog | yes |
| Control plane contract | prod | [`CONTROL_PLANE_CONTRACT.md`](CONTROL_PLANE_CONTRACT.md) | supreme runtime spec | yes |
| Contradiction registry | tool | [`CONTRADICTION_REGISTRY.md`](CONTRADICTION_REGISTRY.md) | conflict resolution | no |
| Control plane enforcer | tool | [`CONTROL_PLANE_ENFORCER.md`](CONTROL_PLANE_ENFORCER.md) · `scripts/control-plane-lint.mjs` | CI gate | no |
| AllTrue production app | prod | Pi runtime + [`.github/workflows/deploy.yml`](../.github/workflows/deploy.yml) | [`INCIDENT_RUNTIME_LOOP.md`](INCIDENT_RUNTIME_LOOP.md) | yes |
| Incident policy (I3/I4 sub-layer) | incident | [`INCIDENT_POLICY_ENGINE.md`](INCIDENT_POLICY_ENGINE.md) | FINAL_ACTION per contract I4 | yes |
| Incident inference engine | prod | [`INCIDENT_INFERENCE_ENGINE.md`](INCIDENT_INFERENCE_ENGINE.md) | [`INCIDENT_RUNTIME_LOOP.md`](INCIDENT_RUNTIME_LOOP.md) step 2 | yes |
| Incident runtime loop | prod | [`INCIDENT_RUNTIME_LOOP.md`](INCIDENT_RUNTIME_LOOP.md) | self | yes |
| Incident state machine | prod | [`INCIDENT_STATE_MACHINE.md`](INCIDENT_STATE_MACHINE.md) | classification layer only | yes |
| Incident decision entry | prod | [`INCIDENT_START_HERE.md`](INCIDENT_START_HERE.md) | observe + runbook paths | yes |
| Production deploy | infra | [`.github/workflows/deploy.yml`](../.github/workflows/deploy.yml) | [`INCIDENT_START_HERE.md`](INCIDENT_START_HERE.md) § CONTAIN | yes |
| CI merge gate | infra | [`.github/workflows/ci.yml`](../.github/workflows/ci.yml) | [`INCIDENT_START_HERE.md`](INCIDENT_START_HERE.md) · [`SEVERITY_MATRIX.md`](SEVERITY_MATRIX.md) CI-* | yes |
| Rollback procedures | ref | [`RUNBOOK_ROLLBACK.md`](RUNBOOK_ROLLBACK.md) → `deploy.yml` | execution helper only | yes |
| Severity lookup | ref | [`SEVERITY_MATRIX.md`](SEVERITY_MATRIX.md) | mapping only — no decision authority | yes |
| Dangerous ops guard | infra | [`DANGEROUS_OPERATIONS.md`](DANGEROUS_OPERATIONS.md) | [`INCIDENT_START_HERE.md`](INCIDENT_START_HERE.md) | yes |
| Credential fingerprint audit | security | [`RUNBOOK_SECURITY_CREDENTIAL_FINGERPRINT_AUDIT.md`](RUNBOOK_SECURITY_CREDENTIAL_FINGERPRINT_AUDIT.md) · [workflow](../.github/workflows/credential-fingerprint-audit.yml) | #1007 credential exposure containment | no |
| Backup / restore | infra | [`OPERATIONS_RUNBOOK.md`](OPERATIONS_RUNBOOK.md) §P · [`.github/workflows/backup-restore-test.yml`](../.github/workflows/backup-restore-test.yml) | [`INCIDENT_START_HERE.md`](INCIDENT_START_HERE.md) DB path | yes |
| Operational constraints | ref | [`OPERATIONAL_CONSTRAINTS.md`](OPERATIONAL_CONSTRAINTS.md) | checklist — does not override contract | no |
| SOP drift audit | tool | [`OPERATIONAL_CONSISTENCY_CHECK.md`](OPERATIONAL_CONSISTENCY_CHECK.md) | — | no |
| MemPalace ingest | local | [`MEMPALACE_OPERATIONS_HANDBOOK.md`](MEMPALACE_OPERATIONS_HANDBOOK.md) · `scripts/mempalace-ingest.sh` | none (MP-* best-effort) | **no** |
| Shadow control plane (archived) | archive | [`archive/control-plane-shadow-v1/README.md`](archive/control-plane-shadow-v1/README.md) | non-runtime — do not execute | **no** |

**MemPalace is a non-production, best-effort local system. It has no incident authority, no SLO, and no execution impact on production.**

**Authority:** [`CONTROL_PLANE_CONTRACT.md`](CONTROL_PLANE_CONTRACT.md) · INDEX = registry only

---

## INCIDENT stack pointer (not a second authority — contract I3)

Part of the INCIDENT decision system defined in [`CONTROL_PLANE_CONTRACT.md`](CONTROL_PLANE_CONTRACT.md):

| File | Role in stack |
|------|----------------|
| [`INCIDENT_RUNTIME_LOOP.md`](INCIDENT_RUNTIME_LOOP.md) | Loop orchestration |
| [`INCIDENT_INFERENCE_ENGINE.md`](INCIDENT_INFERENCE_ENGINE.md) | SIGNAL → STATE |
| [`INCIDENT_POLICY_ENGINE.md`](INCIDENT_POLICY_ENGINE.md) | STATE → FINAL_ACTION (I4) |
| [`INCIDENT_STATE_MACHINE.md`](INCIDENT_STATE_MACHINE.md) | State transitions |
| [`INCIDENT_START_HERE.md`](INCIDENT_START_HERE.md) | Observe + runbook command paths |

Precedence within stack: POLICY > STATE > SIGNAL (contract I4).

---

## 🏢 AllTrue AI 公司治理

AllTrue 現在以 **AllTrue AI 公司** 方式治理。使用者是 CEO；AI Agents 是產品、工程、QA、資安、維運、文件等職能團隊。

**公司 slogan：前人種樹，後人乘涼。**

治理原則：
1. 做事前先查：先讀 [`docs/governance/COMPANY_CONSTITUTION.md`](governance/COMPANY_CONSTITUTION.md) 與本 INDEX，再按任務查 Docs / 對應 rules（MemPalace 僅本機，cloud session 跳過）。
2. 做完要記錄：依 `AGENTS.md` §公司治理記錄原則寫回唯一對應來源；高風險修補進 [`docs/knowledge/KNOWLEDGE_GRAPH.md`](knowledge/KNOWLEDGE_GRAPH.md)。
3. Company Core 目錄：[`docs/governance/`](governance/README.md)、[`WORKTREE_POLICY.md`](governance/WORKTREE_POLICY.md)、[`docs/sop/AGENT_PREFLIGHT.md`](sop/AGENT_PREFLIGHT.md)、[`docs/governance/EVIDENCE_CONTRACT.md`](governance/EVIDENCE_CONTRACT.md)。
4. 規則單一出處：頂層文件只導航，不複製長 SOP；避免文件互相打架。
5. 任何 AI 不靠記憶硬猜；先查資料，再動手。
6. `docs/archive/cursor-plans/**`、`*_ARCHIVE*` 與長篇歷史文件只供 `rg` / MemPalace 搜尋，不通讀；**runtime 衝突時**以 [`CONTROL_PLANE_CONTRACT.md`](CONTROL_PLANE_CONTRACT.md) 為準。

---

## 🚨 開工前必讀（每次都要）

清單唯一定義在 [`AGENTS.md`](../AGENTS.md) §必讀（含 `CLAUDE.md` §紅線／黃線、`docs/agents/token-discipline.md`）；此處不複製。`docs/AI_REGRESSION_LESSONS.md` 照舊按需讀（見 `AGENTS.md` 條件分支）。實作者 brief 的固定部分：[`agents/IMPLEMENTER_BRIEF.md`](agents/IMPLEMENTER_BRIEF.md)。外部協作者（fork PR）：[`agents/COLLABORATOR.md`](agents/COLLABORATOR.md)。

---

## 📋 任務導航（按任務類型跳）

- 月結缺帳單與收款金額待核對：[`2026-09-29 月結核對與個案修復邊界`](plans/2026-09-29-monthly-billing-review.md)（核對介面／唯讀試算；不代表個案已拆約開單）。
- 主任學生帳務對帳 IA（單一入口＋錢↔課完整上課日）：[`2026-10-06 主任學生帳務對帳 IA`](plans/2026-10-06-director-student-billing-reconciliation-ia.md)（v2 2026-10-07：帳務中心大改版——學生為主、不跳頁、去代號；實作 V1–V4；不改催繳列入條件與收款狀態機）。
  - **Worker 接手（M1 only）**：[`IMPL_HANDOFF_M1`](plans/2026-10-06-director-billing-recon-IMPL_HANDOFF_M1.md) · 貼上用 [`KICKOFF_M1`](plans/2026-10-06-director-billing-recon-KICKOFF_M1.md)（Claude Code／Codex）。

### 新功能 / Bug 修復
1. `docs/sop/DELIVERY_LIFECYCLE.md` — 需求／Bug 交付流程（修 bug 前必翻歷史 + 認領復發家族，降低復發率）
2. `docs/AI_REGRESSION_LESSONS.md` — 對應模組的已知坑（**§復發家族 F1–F6＝known-issues registry，改前先認領**）
3. **In-app Bug 回報**（分診／上線後回寫）：`docs/CHAT_BUG_SYSTEM.md` §3.6–§3.7；**各階段 workflow／觸發／cloud 能否自行完成** → [`sop/DELIVERY_LIFECYCLE.md`](sop/DELIVERY_LIFECYCLE.md) 的 In-app 自動化對照表；`AI_REGRESSION_LESSONS.md` §R51／§R53；**關閉閘門** → `docs/GUIDE_BUG_CLOSURE_GATE.md`；**內部 ID 外洩盤點** → [`docs/GUIDE_UX_INTERNAL_IDENTIFIER_AUDIT.md`](GUIDE_UX_INTERNAL_IDENTIFIER_AUDIT.md)
4. **In-app Bug 公開回覆白話範本**：`docs/GUIDE_SUPPORT_REPLY_MACROS.md`（10 個 macro，對應狀態機；送出前跑禁用詞檢查）
5. **外部工程技能包（選用）**：[`docs/GUIDE_AGENT_SKILLS.md`](GUIDE_AGENT_SKILLS.md) — addyosmani/agent-skills ＋ [Leonxlnx/taste-skill](https://github.com/Leonxlnx/taste-skill) 本地化（§taste-skill）；AllTrue 本地化技能在 `.claude/skills/alltrue-*`
6. **資料修復／事故 execution package（需核准）**：[`docs/incidents/189-191-data-repair-plan.md`](incidents/189-191-data-repair-plan.md)、[`docs/incidents/189-191-execution-package.md`](incidents/189-191-execution-package.md)、[`docs/incidents/190-historical-billing-repair-plan.md`](incidents/190-historical-billing-repair-plan.md)、[`docs/incidents/190-reconciliation-report.md`](incidents/190-reconciliation-report.md)、[`docs/incidents/190-billing-technical-options.md`](incidents/190-billing-technical-options.md)、[`docs/incidents/189-191-dryrun-report.md`](incidents/189-191-dryrun-report.md)、[#1127 scheduler output evidence](incidents/1127-scheduler-evidence-execution-package.md)、[2026-07-18 新店出缺勤雙列](incidents/2026-07-18-xindian-duplicate-attendance-slots.md)、[scheduled-cross-sc execution](incidents/2026-07-18-scheduled-cross-sc-execution-package.md)、[木柵高瑞樸 7/30 GHA containment](incidents/muzha-gaorui-2026-07-30-option1-execution-package.md)（[#1466](https://github.com/jerry200176-png/AllTrue_System/pull/1466)）
7. **Bug 關閉閘門**：[`docs/GUIDE_BUG_CLOSURE_GATE.md`](GUIDE_BUG_CLOSURE_GATE.md) — 根因/測試/驗證/回覆/文件/回滾六項必填
8. **Release Execution Package**：[`docs/GUIDE_RELEASE_EXECUTION_PACKAGE.md`](GUIDE_RELEASE_EXECUTION_PACKAGE.md) — production 變更標準模板
9. **#957 D1 Sprint**：[`docs/refactor/957-d1-sprint-design.md`](refactor/957-d1-sprint-design.md)、[`docs/runbooks/957-d1-deploy-runbook.md`](runbooks/957-d1-deploy-runbook.md)、[`docs/runbooks/957-d1-production-readiness-report.md`](runbooks/957-d1-production-readiness-report.md)、[`docs/runbooks/957-d1-pcr.md`](runbooks/957-d1-pcr.md)（SUPERSEDED，見 [`957-d1-pcr-r2.md`](runbooks/957-d1-pcr-r2.md)）
10. **Course Continuity（#1382）**：[`docs/architecture/RFC_COURSE_CONTINUITY.md`](architecture/RFC_COURSE_CONTINUITY.md) · cohort SQL [`scripts/course-continuity-cohort-discovery.sql`](../scripts/course-continuity-cohort-discovery.sql) — **≠** #1130 歷史修復；MVP API：`/api/v1/course-contract-groups`（空表 migrate；不物理 merge）
11. **任務導向 Repo 參考（按需）**：[`docs/architecture/STARRED_REPOSITORY_REFERENCE_INDEX.md`](architecture/STARRED_REPOSITORY_REFERENCE_INDEX.md) — 架構／新功能／複雜修復預設依問題選最小參考集；含自有 Repo 路由、Portfolio 過期標記、具日期的公開 Star 觀測、讀碼與授權證據。簡單修復不新增完整研究關卡；舊規劃包見 [`RFC_PLATFORM_OPTIMIZATION_FROM_STARS_2026.md`](architecture/RFC_PLATFORM_OPTIMIZATION_FROM_STARS_2026.md)
12. **非標準課程時長／分鐘制扣堂調查（規劃，Draft，Founder D1-D7 已拍板，Phase 0A/0B 工具已 merge）**：[`docs/architecture/RFC_NONSTANDARD_SESSION_DURATION_BILLING.md`](architecture/RFC_NONSTANDARD_SESSION_DURATION_BILLING.md) — 現況：`#613 A1` 分鐘制引擎僅覆蓋補課（`schedules.type='extra'`）；購買堂數與排課 occurrence 數量目前被 `EnrollmentService.php:210-222` 硬性等式驗證鎖死（§2.5，D6 拍板以既有 `session_plan` 為 canonical occurrence source）；扣堂 opt-in 採 `deduction_basis` 欄位（D2，R59 改寫提案見 §10，未套用至規則正文）；共用課程包／自動跨期拆帳／entitlement 事件溯源第一版明確排除（D3/D4/D7）；第 6 次超額採 soft block + 明確確認（D5）。**Phase 0A**（唯讀盤點 `sessions:report-nonstandard-duration`）與**Phase 0B**（純 coverage calculator + dry-run contract，`LessonEntitlementCoverageCalculator`／`NonstandardDurationCoveragePreviewContract`）已實作並通過測試，**未啟用任何 production write 或 runtime 扣堂行為變更**；Phase 1/2 詳細計畫見文件 §15；Founder 尚待拍板事項見 §14；技術債見 `TECH_DEBT.md` `TD-072`；**不含業務碼改動**
13. **現行工程主線／排課 occurrence 身分（規劃，Draft，schema DEV 需 Founder GO）**：[`docs/architecture/ALLTRUE_ENGINEERING_NORTH_STAR.md`](architecture/ALLTRUE_ENGINEERING_NORTH_STAR.md) · [`docs/architecture/RFC_SCHEDULE_OCCURRENCE_IDENTITY.md`](architecture/RFC_SCHEDULE_OCCURRENCE_IDENTITY.md) — 對齊 TD-076／R102／R103；**禁止**整包重寫前端或 Laravel；Phase 0＝盤點寫入／讀取路徑＋鎖現況 golden tests；與 Course Continuity、非標準時長 RFC **分軌**
14. **已回報 ≠ 已入帳（#1827）**：[`docs/architecture/RFC_REPORTED_PAID_ACCOUNTING_SPLIT.md`](architecture/RFC_REPORTED_PAID_ACCOUNTING_SPLIT.md) — 兩步驟狀態機、通知／批次／課程頁帳務分頁。海森無會計角色，主任 confirm。**禁止**一登就綠色已繳費。與 TD-068 法定收據 **分軌**；改繳費提醒列入條件仍受 [`DIRECTOR_PAYMENT_ALERT_RULES.md`](DIRECTOR_PAYMENT_ALERT_RULES.md) 列管
- 月結實際費用與續約期間（in-app #369）：[`已上堂次收費與期間預覽`](plans/2026-09-29-confirmed-monthly-fees.md)，準備中，未部署／更正正式帳務。
- **主任學生帳務對帳 IA（2026-10-06）**：[`plans/2026-10-06-director-student-billing-reconciliation-ia.md`](plans/2026-10-06-director-student-billing-reconciliation-ia.md) — 帳務中心唯一入口；學生帳務檔顯示帳單／收款涵蓋之完整上課日；次要頁只深連；對齊 Stripe／Shopify hub-and-spoke。
15. **混班型時段容量（#1889，in-app #238 剩餘）**：[`docs/plans/2026-08-17-mixed-class-type-occupancy.md`](plans/2026-08-17-mixed-class-type-occupancy.md) — 剩餘依即將加入／被代課班型；禁止較嚴上限蓋一對三。幽靈殘影見 §R114；本修復見 **§R116**。
16. **側欄資訊架構與 UX 重構（提案，2026-08-20）**：[`plans/2026-08-20-sidebar-ia-ux-restructure.md`](plans/2026-08-20-sidebar-ia-ux-restructure.md) · [`research/2026-08-20-sidebar-ux-research.md`](research/2026-08-20-sidebar-ux-research.md) — 導航 registry、角色／分校情境、學生／課程／行事曆責任邊界、responsive drawer、無障礙與分階段 rollout。
17. **學習檢測 MVP（#1934，Slice 1；已於 2026-11-13 退役）**：[`architecture/RFC_LEARNING_ASSESSMENT_MVP.md`](architecture/RFC_LEARNING_ASSESSMENT_MVP.md) · [`research/2026-08-learning-assessment-mvp.md`](research/2026-08-learning-assessment-mvp.md) — 獨立於點名／學習紀錄／扣堂的檢測定義、結果登錄、主任審核與 audit；先不做線上題庫與家長端。
18. **單科堂數制轉多科方案安全流程（2026-08-27，Draft，T3）**：[`plans/2026-08-27-single-course-to-package-conversion.md`](plans/2026-08-27-single-course-to-package-conversion.md) — 預檢、零歷史安全轉換、既有歷史導向新方案；不搬移付款／發票／出席／評量帳本。
19. **出勤／評量一致性與主任指標（2026-08-28，Implementation slice）**：[`architecture/RFC_ATTENDANCE_ASSESSMENT_INTEGRITY.md`](architecture/RFC_ATTENDANCE_ASSESSMENT_INTEGRITY.md) — ClassSession 單一事件來源、到課必有評量、請假／缺席／取消不產生，主任首屏分開顯示缺表與待完成。
20. **新生問班招生閉環 V1（runtime activated；E2E／retention sign-off pending）**：[`architecture/RFC_ADMISSIONS_FUNNEL_V1.md`](architecture/RFC_ADMISSIONS_FUNNEL_V1.md) · REP [`runbooks/admissions-funnel-v1-activation-execution-package.md`](runbooks/admissions-funnel-v1-activation-execution-package.md) · brief [`runbooks/admissions-funnel-v1-founder-activation-brief.md`](runbooks/admissions-funnel-v1-founder-activation-brief.md) — code default `ADMISSIONS_FUNNEL_V1` 仍為 off；production 已由 Founder-gated deploy 啟用，完整 staff／public E2E 與 retention／PII sign-off 仍需指定安全測試身份。
21. **TrueFit v0.1（學習工作台）**：產品／架構邊界 [`truefit/PRODUCT_ARCHITECTURE_BRIEF.md`](truefit/PRODUCT_ARCHITECTURE_BRIEF.md) · 紙本考卷／AI／30 天保留／免重登提案 [`truefit/PAPER_EVIDENCE_AI_SSO_PROPOSAL.md`](truefit/PAPER_EVIDENCE_AI_SSO_PROPOSAL.md) · canonical 狀態 [`truefit/PROGRAM_STATUS.md`](truefit/PROGRAM_STATUS.md) — Slice 0–5、S6-00a/b 與 S6-01 已 merge；flags OFF，尚未 runtime verified／operationally accepted；新 evidence track 尚未實作且不得略過 T3 auth、PII、版權與老師確認閘門。
22. **App shell 有界拆分（PLAN_READY / DEFERRED）**：[`plans/APP_SHELL_DECOMPOSITION_001.md`](plans/APP_SHELL_DECOMPOSITION_001.md) — 僅 badge／More+Search／Help 三切片；產品訊號驅動才 pull；不自動實作。
23. **In-app Product Loop 執行政策**：[`plans/INAPP_PRODUCT_LOOP_EXECUTION_POLICY_V1.md`](plans/INAPP_PRODUCT_LOOP_EXECUTION_POLICY_V1.md) — 訊號分類、auto-fix envelope、PLAN_REQUIRED Decision Packet；非 FIFO。常設入口 skill：[`.agents/skills/alltrue-inapp-product-loop/SKILL.md`](../.agents/skills/alltrue-inapp-product-loop/SKILL.md)。

### 後端開發
| 需要什麼 | 去哪裡找 |
|----------|---------|
| API 路由清單 | `backend/routes/api.php`（目前實作） |
| DB schema / 資料表結構 | `backend/database/migrations/` + 相關 Model；production schema 另需現行證據 |
| 高風險邏輯（繳費/堂數） | `docs/DIRECTOR_PAYMENT_ALERT_RULES.md` · 核帳拆分 [`architecture/RFC_REPORTED_PAID_ACCOUNTING_SPLIT.md`](architecture/RFC_REPORTED_PAID_ACCOUNTING_SPLIT.md) · 共用方案待收（Accepted；§5c 收尾定案，Phase 2 待實作驗證）[`architecture/RFC_SHARED_PACKAGE_COLLECTION.md`](architecture/RFC_SHARED_PACKAGE_COLLECTION.md) |
| Migration 規則 | `CLAUDE.md` 黃線 Y5／Y6 |
| 測試規則 / Factory | `CLAUDE.md` 黃線 Y1／Y2／Y7 · `.claude/skills/alltrue-testing/SKILL.md` |

### 前端開發
| 需要什麼 | 去哪裡找 |
|----------|---------|
| 頁面清單 + active key | `frontend/src/lib/navigationRegistry.js` + 相關頁面 |
| **設計系統 / 視覺規格（色票/按鈕/金額）** | `docs/RULE_DESIGN_SYSTEM.md`（色票 SSOT，改 UI 前必讀）|
| **UI Foundation（ops 結構/primitives/pilot）** | [`docs/design/ALLTRUE_UI_FOUNDATION.md`](design/ALLTRUE_UI_FOUNDATION.md) · audit [`UI_AUDIT_2026-07-26.md`](design/UI_AUDIT_2026-07-26.md) · page template [`PAGE_TEMPLATE.md`](design/PAGE_TEMPLATE.md) · sequencing [`UI_FOUNDATION_MIGRATION_SEQUENCING.md`](design/UI_FOUNDATION_MIGRATION_SEQUENCING.md) · evidence [`docs/design/evidence/`](design/evidence/) |
| **UI 文案 / 空狀態 / Loading 規範** | `docs/GUIDE_UI_COPY.md` |
| **前端 PR 設計驗收清單** | `docs/GUIDE_DESIGN_QA_SMOKE.md` |
| Deploy SOP | [`RUNBOOK_MERGE_TO_ACTIVATION.md`](RUNBOOK_MERGE_TO_ACTIVATION.md) |
| 前端禁忌（dist_build／token／品牌首屏） | `CLAUDE.md` 黃線 Y8／Y9 |
| 行事曆週檢視資料合併規則 | `CLAUDE.md §G-007`（⛔ 禁止分散 if，必走 `calendarOccurrenceMerge.js`）|
| 混班型時段容量（#1889） | [`plans/2026-08-17-mixed-class-type-occupancy.md`](plans/2026-08-17-mixed-class-type-occupancy.md) — 剩餘依班型；§R114 殘影分軌；**§R116** |
| 行事曆 ClassSession 投影完整性 | `docs/GUIDE_PROJECTION_INTEGRITY.md`（list vs projection API；CI `ClassSessionProjectionTest`）|
| **SmartCalendar 受控拆分（#740）** | `docs/GUIDE_SMARTCALENDAR_REFACTOR.md`（元件清單、API、CSS 解耦決策）|
| 行事曆回歸測試 | `npm run test:calendar`（修改任何 calendar merge 邏輯前必跑）|
| 家長入口 UX、分眾版本公告 | `docs/PARENT_UPDATES.yml`（凍結）+ `docs/parent-updates/*.yml`、`docs/ROLE_PLAYBOOK.md` §4、`docs/AI_REGRESSION_LESSONS.md` §R45；`npm run test:release-notes`（改 YAML / `releaseNotes.js` / 產生器時） |
| 主任問答（AI 操作說明查詢會讀） | `docs/director-qa/*.md`：一題一檔，格式與題號見 #6697；只有 `status: ready` 會被查到，讀取程式 `backend/app/Services/StaffReads/SearchHelp.php` |
| 教職員版本更新（Staff Updates） | `docs/STAFF_UPDATES.yml`（凍結）+ `docs/staff-updates/*.yml`、`docs/GUIDE_STAFF_UPDATES.md`、`docs/AI_REGRESSION_LESSONS.md` §R85；CHANGELOG 只產草稿不自動發布 |
| **家長帳號／學生綁定（ADR Accepted；PB-04 partial via guardians）** | Benchmark [`research/PARENT_BINDING_BENCHMARK.md`](research/PARENT_BINDING_BENCHMARK.md) · Architecture [`architecture/PARENT_IDENTITY_TARGET_ARCHITECTURE.md`](architecture/PARENT_IDENTITY_TARGET_ARCHITECTURE.md) · ADR [`adr/ADR-PARENT-STUDENT-BINDING.md`](adr/ADR-PARENT-STUDENT-BINDING.md) · UX [`product/PARENT_BINDING_UX_SPEC.md`](product/PARENT_BINDING_UX_SPEC.md) · Threat [`security/PARENT_BINDING_THREAT_MODEL.md`](security/PARENT_BINDING_THREAT_MODEL.md) · Rollout [`operations/PARENT_BINDING_ROLLOUT.md`](operations/PARENT_BINDING_ROLLOUT.md) · Issues [`product/parent-binding-implementation-issues/`](product/parent-binding-implementation-issues/) — **PB-00 hard-block lifted**（Founder GO 2026-09-03）；**`guardians`≈ParentIdentity / `student_guardians`≈GSR**；portal dual-read under `PERF_MULTI_GUARDIAN`；PB-05–09 backlog；no `parent_phone` cutover |
| `assume-unchanged` 藏檔導致 PR 漏 diff | `AI_REGRESSION_LESSONS.md` §R58 |
| **App.vue shell 有界拆分（deferred）** | [`plans/APP_SHELL_DECOMPOSITION_001.md`](plans/APP_SHELL_DECOMPOSITION_001.md) — badge／More+Search／Help only；勿自動大拆 |
| **In-app 訊號執行政策** | [`plans/INAPP_PRODUCT_LOOP_EXECUTION_POLICY_V1.md`](plans/INAPP_PRODUCT_LOOP_EXECUTION_POLICY_V1.md) · `CHAT_BUG_SYSTEM.md` §3.6 |

### 部署 / 維運
| 需要什麼 | Registry 入口 |
|----------|---------------|
| **Production 事故** | [`docs/INCIDENT_START_HERE.md`](INCIDENT_START_HERE.md) |
| **Deploy 執行** | [`.github/workflows/deploy.yml`](../.github/workflows/deploy.yml) |
| **Rollback** | [`docs/RUNBOOK_ROLLBACK.md`](RUNBOOK_ROLLBACK.md) |
| **CI** | [`.github/workflows/ci.yml`](../.github/workflows/ci.yml) · `docs/OPERATIONS_RUNBOOK.md` §B |
| **Branch protection 升級** | [`docs/BRANCH_PROTECTION_UPGRADE.md`](BRANCH_PROTECTION_UPGRADE.md) |
| **Backup** | `docs/OPERATIONS_RUNBOOK.md` §P |
| **完整 SOP** | `docs/OPERATIONS_RUNBOOK.md` |
| **危險操作** | `docs/DANGEROUS_OPERATIONS.md` |
| **Outbound readiness（真人收件）** | [`governance/OUTBOUND_READINESS_GATE.md`](governance/OUTBOUND_READINESS_GATE.md) · `scripts/outbound-readiness-gate.py` |
| **#1342 主任 CSV 交付／審核** | [`sop/LEAVE_CASCADE_DIRECTOR_CSV_REVIEW.md`](sop/LEAVE_CASCADE_DIRECTOR_CSV_REVIEW.md) · tracker `operations/closeout/leave-hc-campus-review-tracker.json` |
| **SOP 漂移檢查** | `docs/OPERATIONAL_CONSISTENCY_CHECK.md` |

### SRE / Product Ops
| 需要什麼 | 去哪裡找 |
|----------|---------|
| SLI / SLO / Error Budget / Release Freeze | `docs/SRE_POLICY.md` |
| Post-release T+7/T+14/T+30 metrics review | `docs/PRODUCT_OPS.md` |
| 採用率 / 品質指標定義 | `docs/ADOPTION_QUALITY_METRICS.md` |
| **Product → Engineering maturity roadmap** | `docs/MODULE_PRODUCT_ENGINEERING_MATURITY_ROADMAP.md`（7/1 後 AI 接手總圖） |
| **AI-native 演進路線圖（BI/異常/留存/Agent-ready 能力與 #6223）** | `docs/POLICY_AI_NATIVE_ROADMAP.md`；metric 底座＝`ops:business-digest` / `BusinessDigestService` |
| [教職員唯讀 MCP 工具](REF_MCP_TOOLS.md) | 從 `backend` 執行 `php artisan mcp:catalog` 重建，`--json` 匯出契約。 |
| **分校健康看板 V1（唯讀）** | [`architecture/RFC_BRANCH_HEALTH_V1.md`](architecture/RFC_BRANCH_HEALTH_V1.md)；總部只看可驗證訊號，不做總分排名 |
| 產品缺口審查（月度快照） | `docs/reviews/PRODUCT_GAP_REVIEW_2026-06.md` |
| Perception pulse survey 設計 | `docs/archive/PROFESSIONAL_PERCEPTION_SURVEY.md` |

### 資安審查
| 需要什麼 | 去哪裡找 |
|----------|---------|
| STRIDE 速查 | `.claude/skills/alltrue-security/SKILL.md` |
| 已知安全漏洞 | `docs/SECURITY.md` |
| 家長入口安全規則 | `docs/AI_REGRESSION_LESSONS.md §R18` |
| 家長綁定威脅模型（設計） | [`security/PARENT_BINDING_THREAT_MODEL.md`](security/PARENT_BINDING_THREAT_MODEL.md) |
| OWASP ASVS L1 自查（年度） | `docs/security/ASVS_L1_2026.md` |
| Audit log 政策（敏感 admin 行為） | `docs/security/AUDIT_LOG_POLICY.md` |
| Pi SSH secrets／`production-ssh` environment（格式、切換、拒絕驗證） | [`RUNBOOK_PRODUCTION_SSH_ENVIRONMENT.md`](RUNBOOK_PRODUCTION_SSH_ENVIRONMENT.md) |

### 技術債
| 需要什麼 | 去哪裡找 |
|----------|---------|
| Open 技術債清單 | `docs/TECH_DEBT.md` |
| 清償流程 | `docs/TECH_DEBT.md`（Minor 且本次 out of scope 才登記；Critical／Major 當下修）|
| **分層規則 + controller `DB::` ratchet** | `docs/ADR_003_layering_and_controller_db_ban.md`（新 DB:: 不得超基線；`node scripts/controller-db-ratchet.mjs`）|
| **調課原子寫入邊界** | `docs/ADR_004_atomic_reschedule_boundary.md`（schedule chain／ClassSession／評量同交易，前端 committed gate）|
| **排課多入口 × 具名 command 邊界** | `docs/ADR_005_scheduling_named_command_boundaries.md`（三 task surface；禁止 generic mutation；command 只收 intent target，不收回推導 domain truth）|
| **預付堂次 horizon × Commitment（決策包）** | `docs/ADR_006_prepaid_session_horizon_and_commitment.md`（Accepted；Phase 0–3A **工具已 merge**；production／Ensure／coverage／#1483 migration **未啟用**）|

### 測試帳號 / 登入
- `.cursor/.local/test-credentials.md` — 各角色帳密 + Browser MCP 踩坑 SOP

---

## 📝 新建 docs 命名規範（Phase C 起生效）

新建 `docs/` 檔案請加 prefix，讓 AI 從名稱判斷文件類型（對齊 Diátaxis 文件分類）：

| 前綴 | 用途 | 範例 |
|------|------|------|
| `RULE_` | 規範性，read-before-doing（不可擅改） | `RULE_PAYMENT_ALERTS.md` |
| `RUNBOOK_` | 操作 SOP（step-by-step） | `RUNBOOK_DEPLOY.md` |
| `REF_` | 純參考查表（API、schema、對照表） | `REF_API_ROUTES.md` |
| `MODULE_` | 模組深度說明（架構 + 流程） | `MODULE_CHAT_BUG.md` |
| `GUIDE_` | 教學 how-to | `GUIDE_WSL2_SETUP.md` |
| `POLICY_` | 政策決策 | `POLICY_SRE.md` |
| `ADR_` | 架構決策記錄（依明確採納／取代關係判定；在 `main` 不等於已批准或啟用） | `ADR_001_calendar_merge.md` |

舊檔按現有名稱延用（不強制改名，會破壞參照；下次大改時順手 rename）。CI（`scripts/docs-integrity-check.mjs`）會對不符合 prefix 且非既有清單的新檔發出 `warning`。

---

## 🗄️ 文件目錄（完整）

### 核心規則（每次任務按需查）
| 檔案 | 一行說明 |
|------|---------|
| `CLAUDE.md` | Claude Code 版總覽 + P0 紅黃線（自動載入）|
| `AGENTS.md` | Agent 開工順序 + Commit SOP |

### 防再犯
| 檔案 | 一行說明 |
|------|---------|
| `docs/AI_REGRESSION_LESSONS.md` | 最新防再犯規則摘要與模組索引，改前必查 |
| `docs/archive/AI_REGRESSION_LESSONS_ARCHIVE.md` | 33 條詳細事故記錄（archive，只搜尋不通讀）|
| `docs/AI_DOC_LITERACY.md` | AI 讀檔協議 stub；速讀卡已整合進本 INDEX |
| `docs/QA_GOLDEN_SCENARIOS.md` | Golden § ↔ canonical CI job `.github/scripts/golden-ci-report.sh` |

### 業務規則
| 檔案 | 一行說明 |
|------|---------|
| `docs/DIRECTOR_PAYMENT_ALERT_RULES.md` | 繳費/續課提醒規則，**禁止擅改** |
| `docs/GUIDE_NIGHTLY_SESSION_RECONCILE.md` | 夜間堂數對帳（02:00 診斷已用堂數；不是銀行／學費勾稽） |
| `docs/architecture/RFC_REPORTED_PAID_ACCOUNTING_SPLIT.md` | 行政已回報 vs 會計入帳拆分（#1827／TD-080）；Phase 1 狀態機、Phase 2 通知／批次／同畫面 |
| `docs/PRICING_CONTRACT.md` | 費率合約（每堂費用計算）|
| `docs/ROLE_PLAYBOOK.md` | 各角色權限與 UI 行為 |
| `docs/DIRECTOR_SCALING_FAQ.md` | 主任常見問題 |
| `docs/FAQ.md` | 系統常見問題 |

### 技術文件
| 檔案 | 一行說明 |
|------|---------|
| `CONTRIBUTING.md` | GitHub 協作入口：分支、PR／Issue、CI、**SECURITY 通報** |
| `docs/SYSTEM_TECH_GUIDE.md` | 架構深度文件（延伸閱讀，非必讀）|
| `docs/SOP_MATURITY.md` | SOP 成熟度、M4–M9 roadmap、Actions freeze 接手地圖 |
| `docs/MODULE_PRODUCT_ENGINEERING_MATURITY_ROADMAP.md` | Product maturity → engineering maturity 的 7/1 後 AI 接手總圖 |
| `docs/MODULE_CROSS_CAMPUS_PARENT_PORTAL.md` | 跨分校學生身份 bridge、家長 scope、pilot gate 與 rollback |
| `docs/CHANGELOG.md` | 最近上線功能記錄 |
| `docs/archive/CHANGELOG_ARCHIVE_2026-05.md` | 2026-05 CHANGELOG（滾動歸檔，只搜尋不通讀） |
| `docs/archive/CHANGELOG_ARCHIVE_2026-04.md` | 2026-04（含更早）CHANGELOG（archive，只搜尋不通讀） |
| `docs/TECH_DEBT.md` | TD-NNN 技術債清單 |
| `docs/DANGEROUS_OPERATIONS.md` | 高風險操作清單與 SOP |
| `docs/DEPLOYMENT.md` | 部署架構說明 |
| `docs/ops/DAAN_STAGING_V1.md` | staging 環境唯一說明（大安主機、rootless Docker、自動更新、Cloudflare Tunnel；issue #868） |
| `docs/DB_PERF.md` | DB 效能優化記錄 |
| `docs/SECURITY.md` | 安全設計決策 |
| `docs/RULE_DESIGN_SYSTEM.md` | **設計系統唯一真相來源**（淺色底 + navy 墨字 + 品牌橘黃主色、金額 tabular、不用 gradient mesh）；所有前端 UI 照此生成 |
| `docs/GUIDE_UI_COPY.md` | UI 文案、空狀態、loading 規範 |
| `docs/GUIDE_DESIGN_QA_SMOKE.md` | 前端設計 QA / smoke 驗收清單 |
| `docs/GUIDE_SMARTCALENDAR_REFACTOR.md` | SmartCalendar 受控拆分與元件/ composable 對照 |
| `docs/proposals/PRODUCT_LOOP_DOGFOOD_001_INAPP_290_CALENDAR_COURSE_SESSION_EDITING.md` | Product Loop dogfood：in-app #290 / GH #2800 Proposal（Phase 0+1a GO；1b/2/3 未授權） |
| `docs/proposals/PRODUCT_LOOP_DOGFOOD_001_CHALLENGE_REVIEW.md` | CubeLV independent challenge review (`5d7d05c0`) |
| `docs/proposals/PRODUCT_LOOP_DOGFOOD_001_FOUNDER_PLAN_DECISION.md` | Founder Plan Decision — Phase 0+1a GO; cancel deferred |
| `docs/proposals/PRODUCT_LOOP_DOGFOOD_001_GOAL_CONTRACT_PHASE_0_1A.json` | Implementation GoalContract (create-only; Phase 0+1a impl in progress, flag OFF) |
| `docs/proposals/PRODUCT_LOOP_DOGFOOD_001_IMPL_HANDOFF_PHASE_0_1A.md` | Implementation handoff for Phase 0+1a |
| `docs/programs/PRODUCT_LOOP_DOGFOOD_001_STATUS.md` | Program lifecycle status (do not collapse MERGED≠done) |
| `docs/plans/APP_SHELL_DECOMPOSITION_001.md` | App.vue 有界拆分計畫（PLAN_READY / IMPLEMENTATION_DEFERRED） |
| `docs/plans/INAPP_PRODUCT_LOOP_EXECUTION_POLICY_V1.md` | In-app 訊號分類與 auto-fix / Decision Packet 政策 |
| `docs/WSL2_DEV_SETUP.md` | WSL2 本地開發環境設定 |
| `docs/api-swipe-rfid.md` | RFID 刷卡端點 API 參考（請求/回應、Apache DocumentRoot 排錯）；產品意圖見 RFC |
| `docs/architecture/RFC_RFID_CAMPUS_PRESENCE_V1.md` | #2809 RFID 在校證明 v1 政策／架構合約（presence ≠ attendance）|
| `docs/programs/RFID_2809_STATUS.md` | #2809 程式進度（slice / PR / merge / runtime）|
| `docs/SUPER_ADMIN_AND_MIGRATIONS.md` | super_admin 與 migration 操作速記 |
| `docs/RULE_MIGRATION_COMPAT.md` | **Migration 向後相容守則**（Expand/Contract、down() 可逆性、PR 必填欄位）|
| `docs/AMBIENT_AUDIO_LICENSES.md` | 環境音效彩蛋的音檔授權清單 |
| `docs/REF_GITHUB_RULESET_BASELINE.md` | GitHub repository ruleset 以 live API 為準（無快照，#880）；漂移檢查見 `OPERATIONAL_CONSISTENCY_CHECK.md` Rule 8 |

### 維運 SOP
| 檔案 | 一行說明 |
|------|---------|
| `docs/OPERATIONS_RUNBOOK.md` | 完整 SOP 手冊（§A-P，按節查）|
| `docs/SRE_POLICY.md` | SLI / SLO / error budget / release freeze 政策 |
| `docs/PRODUCT_OPS.md` | Post-release metrics review 與產品營運節奏 |
| `docs/ADOPTION_QUALITY_METRICS.md` | 採用率與品質指標定義 |
| `docs/RUNBOOK_ROLLBACK.md` | 回滾 SOP 與 rollback readiness 檢查 |
| `docs/RUNBOOK_ACTUAL_DURATION_ACTIVATION.md` | 依實際時長扣堂的分校範圍、啟用、驗收與回滾 |
| `docs/RUNBOOK_STAFF_MULTI_ROLE_ACTIVATION.md` | 教職員雙角色試點、授權範圍差異與回滾（#2908）|
| `docs/RUNBOOK_PRODUCTION_SSH_ENVIRONMENT.md` | Pi SSH secrets 移入 main-only `production-ssh` environment：secret 格式、切換順序、非 main 拒絕驗證、回滾（#4143）|
| `docs/DAILY_CHECKLIST.md` | 每日例行檢查清單 |
| `docs/SMOKE_TEST_RUNBOOK.md` | 部署後 smoke test SOP（`scripts/post-merge-smoke.sh`）|
| `docs/DOCS_GOVERNANCE_SOP.md` | 文件治理節奏（已整合進本 INDEX §治理節奏；stub 供索引）|
| `docs/AI_DOC_LITERACY.md` | AI 讀檔協議（已整合進本 INDEX §速讀卡；stub 供索引）|

### 模組文件
| 檔案 | 一行說明 |
|------|---------|
| `docs/truefit/PROGRAM_STATUS.md` | **TrueFit v0.1 程式狀態 SSOT**（Slice 0–6、blocker、下一票）|
| `docs/archive/SCHEDULE_DISCREPANCY_REVIEW.md` | 課表出入差異審核流程（已移入 archive）|
| `docs/SUBSTITUTE_UX.md` | 代課 UX 設計 |
| `docs/MANUAL_SCHEDULE_DATE_SEMANTICS.md` | 排課日期語義 |
| `docs/CHAT_BUG_SYSTEM.md` | 聊天／Bug 回報；**§3.6–§3.7**＝分診 + 修完回 in-app 完整 SOP |
| `docs/GUIDE_SUPPORT_REPLY_MACROS.md` | in-app bug 公開回覆白話 macro library（#907）；對應 §3.8 禁用詞規則 |
| `docs/LINE_LIFF_CHECKLIST.md` | LINE LIFF 上線檢查清單 |
| `docs/reviews/PRODUCT_GAP_REVIEW_2026-06.md` | 2026-06 產品缺口審查 snapshot；新月份建立新 reviews 檔後再歸檔舊版 |

### 資安文件
| 檔案 | 一行說明 |
|------|---------|
| `docs/security/ASVS_L1_2026.md` | OWASP ASVS L1 年度自查 |
| `docs/security/AUDIT_LOG_POLICY.md` | 敏感 admin 行為 audit log 政策 |
| `docs/security/PII_DATA_INVENTORY.md` | PII 資料地圖／分類（#889），欄位級盤點 + 保存政策待辦 |
| `docs/security/IAM_ACCESS_REVIEW.md` | GitHub／Pi／第三方平台權限季度盤點（#888）|
| `docs/security/PRODUCTION_AGENT_EXCEPTION_HERMES_2026-08.md` | Hermes production agent 暫時例外、即時證據與 hardening follow-up（#1676）|
| `docs/security/AUDIT_LOG_COVERAGE_MATRIX.md` | 敏感操作稽核紀錄，含 PIN 變更、匯出、分校授權與待核對範圍（#890）|
| `docs/security/RUNBOOK_HOST_HARDENING_VERIFICATION.md` | 正式主機每日檢查的結果判讀、失敗通報與歷史紀錄（#887）|
| `docs/sop/PRIVACY_REQUEST_SOP.md` | 資料查詢／匯出／刪除／封存請求處理流程（#903）|

### Backend 局部參考（非主入口）
| 檔案 | 用途 |
|------|------|
| `backend/docs/import_templates.md` | 匯入 CSV/XLSX 欄位速查；主流程仍看匯入頁與測試 |
| `backend/docs/rfid_swipe_test_steps.md` | 舊 `POST /api/v1/attendance/swipe` api_key 手測參考；分校讀卡機以 `docs/api-swipe-rfid.md` 為準 |
| `backend/docs/line_setup.md` | LINE Developers console 歷史設定筆記；現行上線檢查以 `docs/LINE_LIFF_CHECKLIST.md` 為準 |

### 歷史／參考／易誤導（**勿當唯一真相；不通讀**）

| 檔案 | AI 怎麼用 |
|------|-----------|
| [`docs/archive/CHANGELOG_ARCHIVE_2026-04.md`](archive/CHANGELOG_ARCHIVE_2026-04.md) | 舊 CHANGELOG 彙整；只 `rg`；現況看 [`CHANGELOG.md`](CHANGELOG.md) |
| [`docs/archive/AI_REGRESSION_LESSONS_ARCHIVE.md`](archive/AI_REGRESSION_LESSONS_ARCHIVE.md) | 事故長文；只搜尋 §；摘要看 [`AI_REGRESSION_LESSONS.md`](AI_REGRESSION_LESSONS.md) |
| [`docs/archive/ENGINEERING_MATURITY_GAPS.md`](archive/ENGINEERING_MATURITY_GAPS.md) | 流程／CI 缺口決策短記 |
| [`docs/archive/TECH_REPORT_COURSE_SCHEDULE_SYNC_ISSUES.md`](archive/TECH_REPORT_COURSE_SCHEDULE_SYNC_ISSUES.md) | 2026-04-12 技術調查；對照現程式碼 |
| `docs/archive/更新網站前端.md` | 本機手動覆蓋 `public`；**正式 deploy 依 CI，勿用本檔** |
| `docs/archive/使用說明_主任與超級管理員.md` | Developer Bypass FAQ；角色全貌見 [`ROLE_PLAYBOOK.md`](ROLE_PLAYBOOK.md) |
| `docs/archive/PRD_*.md`、`docs/archive/CTO_SPEC_*.md` | 歷史或 Draft 規格；**實作與上線事實**以程式碼 + [`CHANGELOG.md`](CHANGELOG.md) 為準 |

---

## 🤖 GitHub（協作介面）

| 項目 | 說明 |
|------|------|
| `CONTRIBUTING.md` | 貢獻流程與與 branch protection / Dependabot 的對應 |
| `.github/pull_request_template.md` | 開 PR 預填：`Refs` / `Closes`、merge 前檢查 |
| `.github/ISSUE_TEMPLATE/` | 建立 Issue 時選擇：Bug／工程變更／Ops（`config.yml` 含導航連結）|
| `SECURITY.md`（根目錄） | GitHub **Security policy** 與漏洞通報入口；細節見 `docs/SECURITY.md` |
| `.github/CODEOWNERS` | 敏感路徑自動請求 review |
| 供應鏈安全 | PR gate＝`composer audit` + `npm audit`（ci.yml，required，不需 GHAS）；每週深掃＝`osv-scanner.yml`；GHAS 升級路徑＝`dependency-review.yml`（`ENABLE_DEPENDENCY_REVIEW=true`）。矩陣見 `OPERATIONS_RUNBOOK.md §R1c` |

## 🤖 GitHub Workflows（自動化）

| Workflow | 觸發時機 | 功能 |
|----------|---------|------|
| `ci.yml` | PR / main push | **required**：所有 PR 觸發 context；依 changed areas 跑 PHPUnit、Vite、coverage gate、composer/npm audit、Golden scenarios |
| `presubmit.yml` | 每次 PR | **required**：Branch 命名規範檢查 |
| `secret-scan.yml` | 每次 PR | **required**：`gitleaks scan` 機密外洩偵測 |
| `codeql.yml` | PR / main push / weekly | **required**：後端或 workflow 改動才跑 `PHPStan Advisory (php)` level 5（baseline-gated，只擋新增）|
| `docs-integrity.yml` | PR / 每週一 | **required**：文件連結完整性、INDEX 導航與核心文件存在性檢查 |
| **`Deploy to Pi` (`deploy.yml`)** | merge `main`（deployable diff） | → [`.github/workflows/deploy.yml`](../.github/workflows/deploy.yml) |
| `rollback-readiness.yml` | 排程 / 手動 | 非破壞性 rollback 就緒度（#733） |
| `release-publish.yml` | `Deploy to Pi` 的 `Deploy to Production` 成功 | CalVer `vYYYY.MM.DD.N` tag + GitHub Release，說明由 GitHub 內建產生（`.github/release.yml`）（見 `OPERATIONS_RUNBOOK.md §X`）|
| `ui-smoke.yml` | 每週 / 手動 | Playwright UI 煙霧測試（需 `SMOKE_*` secrets，否則 skip）|
| `dependency-review.yml` | 每次 PR | 供應鏈（選用 GHAS 升級路徑）；需 `ENABLE_DEPENDENCY_REVIEW=true`，未開僅 notice |
| `osv-scanner.yml` | 每週一 / 手動 | **OSS 供應鏈深掃**：OSV-Scanner 掃 lockfiles（不需 GHAS）；控制矩陣見 `OPERATIONS_RUNBOOK.md §R1c` |
| `pi-health.yml` | 每日 09:00 台灣 | 磁碟/溫度/備份年齡/UptimeRobot（門檻見 §Z）|
| `slow-query-report.yml` | 每週一 | MySQL 慢查詢報告 |
| `migration-dryrun.yml` | 每次 PR | migration 變更時 `migrate --pretend` 乾跑 |
| `missing-tests-warn.yml` | 每次 PR | 改 controller/service 未附測試時警告（advisory）|
| `htaccess-guard.yml` | 每次 PR | `public/.htaccess` 變更守門（事故 D 防再犯）|
| `backup-restore-test.yml` | 每月 1 日 | 驗證上個月的隔離還原證明 |
| `dora-metrics.yml` | 每週一 | DORA 指標計算（部署頻率/lead time/CFR；review SOP 見 §Y）|
| `access-review-quarterly.yml` | 每季 1 日 | **Reminder only** — 開一張「Access review YYYY-Qn」issue，照 `docs/RUNBOOK_ACCESS_REVIEW_CHECKLIST.md` 盤點（#5070 gap 8）|
| `mempalace-monthly.yml` | 每月 | **Reminder only** — comment on issue #519；ingest 須 WSL2 手動 `mempalace-maintain.sh` |
| `branch-hygiene.yml` | 週一至五 | 已合併分支 dry-run 報告 |
| `teacher-signin-diagnose.yml` / `teacher-signin-recovery.yml` | 手動 / 排程 | 老師刷卡資料診斷與回補 |

> 所有直接執行的 workflow jobs 目前使用 GitHub-hosted `ubuntu-latest`；唯一 delegated job 是固定 commit 的 Google OSV reusable workflow。PHPUnit 每個 job 使用獨立 MySQL service container。runner 邊界與 allow-list 見 [`REF_CI_RUNNER_TOPOLOGY.md`](REF_CI_RUNNER_TOPOLOGY.md)。部署以 `workflow_run.head_sha` 為準並校驗 HEAD（§R62，杜絕靜默舊版）。
> `main` branch protection 已啟用：required checks + admin enforcement + 禁止 force push/delete。備份同步會產生 Google Drive manifest（檔名 / 大小 / sha256），詳見 `OPERATIONS_RUNBOOK.md §P`。

---

## 📐 MemPalace 導航（dev tooling — NOT production）

> **MemPalace is a non-production, best-effort local system. It has no incident authority, no SLO, and no execution impact on production.**

**索引更新（唯一入口 — event-sourced DAG）：**
```bash
bash scripts/mempalace-ingest.sh              # 完整 ingest（state = events.jsonl）
bash scripts/mempalace-ingest.sh --replay     # 從 event log 重建 run 狀態
bash scripts/mempalace-ingest.sh --resume     # 跳過已有 stage_completed 的節點
bash scripts/mempalace-ingest.sh --dry-run --no-lock
bash scripts/mempalace/run-stage.sh preflight --no-lock
```

Manifest: `scripts/mempalace/engine/pipeline.manifest.json`  
Events: `~/.mempalace/palace/.ingest-run/runs/<run_id>/events.jsonl`

**讀取（不寫索引）：**
```bash
~/.local/bin/mempalace search "<關鍵字>" --wing alltrue-sessions
~/.local/bin/mempalace search "<關鍵字>" --wing alltrue-docs
~/.local/bin/mempalace wake-up --wing alltrue-sessions
```

**設定 SSOT：** `scripts/mempalace-config.sh`（wing 名稱、路徑）  
**架構：** `docs/MEMPALACE_ARCHITECTURE_HEALTH.md`  
**維運手冊（Runbook / Failure / On-call）：** `docs/MEMPALACE_OPERATIONS_HANDBOOK.md`

Wings：`alltrue-sessions`（對話）、`alltrue-docs`（文件）、`alltrue-code`（程式碼，手動 `mempalace mine . --wing alltrue-code`）

**Source of truth：** MemPalace 是召回索引，不是權威。與 markdown 衝突時以 git 內文件為準。

**觸發時機：** PR merge 後 post-merge hook 背景呼叫 `mempalace-ingest.sh`；每月手動 `mempalace-maintain.sh`。

**L0 identity（可選）：** 複製 `docs/mempalace-identity.example.txt` → `~/.mempalace/identity.txt`

**已移除：** MemPalace hooks（避免多路徑 ingest）。本機若仍設定 `~/.cursor/hooks.json` 或 `.claude/settings.local.json` MemPalace hooks，請刪除。

---

## ⚡ 省 Token 原則 + 五步讀檔法

1. **先讀 INDEX.md（本檔）** → 確定要讀哪個文件 → 只讀那個。
2. **只讀必讀錨點**；其餘章節除非 INDEX 點名否則不讀。
3. **長文用 `rg`**：`rg -n "關鍵字" docs/某檔.md`（或 MemPalace `search`），不 eyeball 掃全文。
4. **歷史 / archive**（`*ARCHIVE*`、`docs/archive/**`）→ 不通讀，只搜尋。
5. **做完寫回**：`docs/changes/` fragment（依 `GUIDE_STAFF_UPDATES.md` 判斷公告）、`AI_REGRESSION`（新紅線）、`TECH_DEBT`（欠債）。

其他 client 依 `AGENTS.md` 查核，不把文件描述當載入證據。`CLAUDE.md` 仍依其 adapter 要求載入。

---

## 📚 速讀卡（如何讀各類長文）

| 檔案 | 讀這份的目的 | 太長時怎麼讀 |
|------|------------|------------|
| `AGENTS.md` | Agent 流程、Commit、Risk tier | 讀 §開工前 + §Orchestration + §DoD |
| `AI_REGRESSION_LESSONS.md` | 防再犯紅黃線 | **先讀開頭摘要 + 模組索引表** + 相關 Rxx 全文 |
| `OPERATIONS_RUNBOOK.md` | 日常/事故 SOP | **先讀章節導航表**，再只打開對應 § |
| `DIRECTOR_PAYMENT_ALERT_RULES.md` | 繳費提醒邏輯 | **擅改前必問使用者**；用 `rg` 找條件 |
| `SYSTEM_TECH_GUIDE.md` | 架構深度 | **只讀目錄對應章節**；預設不全讀 |
| `CHANGELOG.md` | 近期上線事實 | 從最新日期往回；配合 `rg` |
| `STAFF_UPDATES.yml → 教職員公告卡` | 版本更新頁 | `npm run sync-release-notes`（改 STAFF／PARENT YAML 後必跑）|
| `CHANGELOG → changelogDraft` | AI 起草用草稿（不進 UI） | 同上；正式卡勿直接從 CHANGELOG 發布 |
| `docs/archive/*.md` | 歷史草稿（已移入 archive）| **禁止通讀**；`rg` / MemPalace |

---

## 🗓️ 治理節奏（文件保鮮）

**每日（PR/任務完成時）**
- 功能交付與公告依 [`GUIDE_STAFF_UPDATES.md`](GUIDE_STAFF_UPDATES.md)，不再維護另一套發布清單。
- 若發現 AI 新踩坑 → 更新 `docs/AI_REGRESSION_LESSONS.md`。

**每週（文件巡檢）**
- `node scripts/docs-integrity-check.mjs --strict`
- [`docs/OPERATIONAL_CONSISTENCY_CHECK.md`](OPERATIONAL_CONSISTENCY_CHECK.md)（catalog / deploy authority 漂移）
- 修正斷鏈、遺漏導航、入口與章節不一致。

**每月（本機記憶維護；cloud 無 MemPalace 可跳過）**
- 每月刷新提案（未啟用）：見[參考索引每月方案](architecture/STARRED_REPOSITORY_REFERENCE_INDEX.md#monthly-low-cost-refresh-proposal-not-activated)；方案另行採用後再納入維護節奏。
- `bash scripts/mempalace-maintain.sh`（唯一 ingest 路徑：`scripts/mempalace-ingest.sh`）
- `docs/CHANGELOG.md` 已凍結；沿用 fragment 與既有產生器，不再依舊月曆流程搬動它。

**變更守則**：政策、API contract、相關 workflow、權限或資料模型改變時，核對直接受影響的原文與導航；不要求任意 code change 更新全部文件。先改唯一權威來源再補指標；日期刷新、索引重建或連結存在不代表內容已驗證。舊 CI／review／runtime 證據依 head、target、設定與資料範圍判斷適用性，不設全域天數門檻。更名／封存保留替代指向並檢查引用。

---

## 📁 docs/archive/ — 歷史文件區

下列文件已移入 `docs/archive/`，不再主動維護。只搜尋用，禁止通讀。

| 檔案 | 說明 |
|------|------|
| `PORSCHE_VISUAL_SYSTEM.md` | ⛔ Superseded 設計系統；現行看 `RULE_DESIGN_SYSTEM.md` |
| `使用說明_主任與超級管理員.md` | Developer Bypass FAQ（歷史）；角色全貌見 `ROLE_PLAYBOOK.md` |
| `更新網站前端.md` | 本機手動覆蓋 `public`（歷史）；正式 deploy 依 CI |
| `AI_REGRESSION_LESSONS_ARCHIVE.md` | 事故長文 archive；摘要在 `AI_REGRESSION_LESSONS.md` |
| `CHANGELOG_ARCHIVE_2026-05.md` | 2026-05 changelog（滾動歸檔）|
| `CHANGELOG_ARCHIVE_2026-04.md` | 2026-04 以前的 changelog |
| `PRD_PARTTIME_PAYROLL_PER_TEACHER_OVERRIDES.md` | 已完成的分攤薪資 PRD |
| `PRD_PARTTIME_TEACHER_PAYROLL.md` | 已完成的兼職薪資 PRD |
| `PRD_SINGLE_SESSION_UX_CLARITY.md` | 已完成的單堂 UX PRD |
| `CTO_SPEC_BRANCH_MONTHLY_TUITION_REPORT.md` | 歷史 CTO spec |
| `ENGINEERING_MATURITY_GAPS.md` | 歷史工程成熟度評估 |
| `ENTERPRISE_WORKFLOW_ALIGNMENT.md` | 歷史流程對齊文件 |
| `PROFESSIONAL_PERCEPTION_SURVEY.md` | 歷史使用者調研 |
| `SCHEDULE_DISCREPANCY_REVIEW.md` | 歷史排課差異審查 |
| `TECH_REPORT_COURSE_SCHEDULE_SYNC_ISSUES.md` | 歷史技術報告 |
