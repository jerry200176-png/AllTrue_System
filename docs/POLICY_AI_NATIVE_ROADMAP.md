# AllTrue → AI-native SaaS — Evolution Roadmap

> **Status:** Living roadmap (2026-12-13). Owner: CEO/CTO. Companion to
> `docs/MODULE_PRODUCT_ENGINEERING_MATURITY_ROADMAP.md`.
> **Principle:** Web, App and AI share tested business services. Each interface exposes
> only its approved operations and fields.

## Original baseline (2026-07-10)
Reliability recovery is complete: canonical DB constraint (#957 D1), honest deploy
(R62/R67), scheduler heartbeat (R68), nightly reproduction gate (#1080), private repo,
rotated secrets. The original baseline covered state reporting and automated checks.

## Phase 0 — Metric surface (SHIPPED this cycle)
- `BusinessDigestService` + `ops:business-digest` (read-only, nightly 04:10): revenue-at-risk,
  retention-risk, data-quality anomalies, forward coverage. **This is the substrate** every
  later phase reads. Threshold anomalies included as the explainable seed set.

## Phase 1 — Business Intelligence dashboard (highest ROI, ~2-3 wk)
- Expose `BusinessDigestService::metrics()` via an authenticated admin endpoint
  (`GET /api/v1/admin/business-digest`, super_admin + campus scope).
- Director cockpit widget (RULE_DESIGN_SYSTEM): revenue-at-risk NT$, retention-risk count,
  data-quality health, 7-day coverage — with drill-down to the underlying courses/students.
- Persist a daily snapshot (`business_digest_snapshots`) so trends (WoW/MoM) are chartable.
- **Value:** turns the owner's "how is the business?" into one screen; makes #1062 revenue
  leakage visible in NT$, not issue threads.

## Phase 2 — Automated anomaly detection (~2-4 wk)
- Upgrade the threshold flags into trend/seasonality-aware detection on the snapshot series
  (e.g. week-over-week retention-risk spike, revenue-at-risk acceleration, attendance drop
  per campus). Start statistical (z-score / STL residual), not ML — explainable first.
- Route anomalies to the existing alert channel (Telegram/Sentry) as a daily/weekly signal.
- **Value:** the system tells the owner *what changed and why it matters* before a human notices.

## Phase 3 — Retention & revenue intelligence (~3-5 wk)
- Retention model inputs already computable: attendance cadence, gap since last session,
  remaining-sessions burn rate, leave frequency, evaluation sentiment (LearningRecord content).
- v1: rule-based churn-risk score per student (no ML) surfaced to directors with the "why".
- v2: LLM-assisted summary of at-risk students + suggested outreach (owner-approved actions only).
- **Value:** proactive retention is the highest-leverage revenue lever for a tutoring center.

## Phase 4 — Agent-ready business capabilities

**Goal (2026-12-13)** — Maintain each business decision once. A director using Web, App or a
connected assistant should get the same answer for the same scope and instant. Each client
gets the fields and actions it needs. Start with the director assistant, then reuse proven
capabilities for TrueFit, operations, multi-Agent collaboration, partner integrations and multi-tenant education SaaS.
[Track delivery and pilot decisions in #6223](https://github.com/jerry200176-png/AllTrue_System/issues/6223).

### Three everyday tasks

Use the [ADK event loop](https://adk.dev/runtime/event-loop/) as a design reference.
The **Agent** identifies intent and asks for missing facts. A **Tool** uses the product's
own service. The **Runner** checks access, applies a time and call budget, validates
results and hands back control on failure. A [**Session**](https://adk.dev/sessions/session/)
holds only the short-lived facts needed for the next turn. Scope them to the current
account, actor, assistant, location and subject. Recheck access and refresh facts on
change, expiry or withdrawal. Keep household, staff and café data in their own systems.

| Entry point | First acceptance task | Extend where it saves work |
| --- | --- | --- |
| Director's chosen MCP client | “我回報的問題處理好了嗎？接下來要做什麼？” Distinguish a recorded request, a pending check and a confirmed outcome. | Use [today's classes](../backend/app/Services/DirectorTodaySessions.php) and the [decision center](../backend/app/Http/Controllers/DirectorOperationsTrustController.php) for a campus briefing. Prioritize operational follow-up, student progress, learning analysis, scheduling, make-ups, enrollment and family communication drafts. |
| [Parent study week](../frontend/src/components/parent/ParentStudyWeek.vue) | “這週還有哪些功課沒做？上週呢？” Keep the intent across weeks. Distinguish no tasks, zero completed, partial results and a failed request. Drop the context on switching children. | Add family-visible TrueFit feedback, class schedules, leave and make-up requests. The [family session](../backend/app/Http/Controllers/ParentStudyTaskController.php) determines the child. Teacher observations and internal diagnoses stay private. |
| Café LINE Bot in its own product | “明天下午四個人有包廂嗎？” then “三點，兩小時。” Resolve the store, capacity and time against live slots. Show why the room fits. | Open a prefilled reservation for review. Recheck availability at submission. A recommendation holds no inventory. Keep the original menu, booking form and staff contact. |

Ask one focused question when a date, campus, subject or action is ambiguous. Never
report an empty result from a failed read. For a change, show a draft, require the user's
[confirmation](https://adk.dev/tools-custom/confirmation/) and let the existing system validate
and execute it. Keep original controls usable independently. [Evaluate](https://adk.dev/evaluate/)
the selected tools, final answer, actual side effects, isolation, retries and failure path.
Report local simulations, live model results, merge, deployment and enablement separately.
New exposure of sensitive data, permission changes, payments, major product decisions
and production activation require a separate Founder decision.

### Follow one real task

A director asks, “我回報的問題處理好了嗎？” Discover `my_reports`, read the caller's own
reports in their current campuses, and distinguish a suggestion recorded for later from a
fix awaiting verification. A closed case can mean a decision. Claim acceptance only with
explicit evidence. An empty or partial list cannot prove completion. If the user needs instructions, look up the relevant staff guidance with
`search_help`. Avoid an extra identity lookup when the task already has sufficient context.

The [Web controller](../backend/app/Http/Controllers/BugReportController.php) marks the
inbox as seen on `GET /api/v1/bugs`. The [read projection](../backend/app/Services/StaffReads/MyReports.php)
uses the same [read service](../backend/app/Services/BugReportService.php) without that
effect. Preserve unread counts, omit report text, and keep even a super admin's query
limited to their own reports. This example sets the test for every automatic conversion.

### One useful action in the current screen

Apply lessons from the [Taipei GenUI talk](https://yiichenhi.com/slides/genui-taipei/),
[implementation notes](https://yiichenhi.com/writing/flutter-genui-gemini/),
[component catalogs](https://a2ui.org/concepts/catalogs/) and
[action boundaries](https://a2ui.org/concepts/actions/) to the existing Web and App.
Start with fresh facts for the current person, place and time. Highlight at most one existing
action and explain why. Keep the other controls available. Use local rules for known cases.
When language help adds value, a model may select from the permitted views.
The client owns rendering, labels and navigation. The server owns facts, calculations,
permissions and execution. Clear suggestions on scope changes. Reject generated markup, URLs and arbitrary handlers.

| Moment | Useful next step | Suppress or clarify |
| --- | --- | --- |
| Director opens [today's work](../frontend/src/lib/directorDashboardTasks.js) | Surface the most important actionable exception, its reason and existing destination. | Unknown, partial or stale data must not imply a clear day. |
| Parent asks about [study week](../frontend/src/components/parent/ParentStudyWeek.vue) | Show the selected child's matching tasks and period. | Ask whether “今天完成” means due today or completed today. Discard previous answers on scope change. |
| Teacher returns to [TrueFit](../frontend/src/pages/TrueFitWorkspacePage.vue) | Emphasize at most one stage for this lesson, using confirmed records and required teacher decisions. | Missing reads, gaps or conflicting records leave manual controls intact. Saved, accepted and mastered are different facts. |

Replay the same scoped fixture through the ordinary UI and any approved tool.
Compare identity, time window, completeness, displayed answer and actual effects. Include
an empty result, a truncated list and a failed read as three different cases.
Check a slow response under a stationary pointer, a second tap, a scope switch and a failed
read. Keep controls stable, preserve the current draft and read back an uncertain result
before offering another submission. Measure correct unaided completions and wrong actions per attempt.
Count requests, time and model use per completed task, including retries. Compare the first
screen and the whole task separately. Extend the existing tests with failed cases.
[Inspect changed expectations](https://rustc-dev-guide.rust-lang.org/tests/ui.html)
in a [consistent browser environment](https://playwright.dev/docs/test-snapshots).

Record the tested revision separately from release, enablement and user acceptance.
A passing fixture establishes neither adoption nor learning. For educational tasks, check
independent transfer later with an unseen problem.
Defer an extra [browser tool surface](https://developer.chrome.com/docs/ai/webmcp) until
a user-present task benefits beyond the current authenticated path.

### From inventory to an authorized call

| Stage | Existing foundation | Next step and acceptance |
| --- | --- | --- |
| Inventory | [Generated route reference](REF_API_ROUTES.md) from Laravel, 591 entries at `b592283df` | Index by domain, version, method and path. Distinguish inventoried, contracted, approved and enabled. New routes enter the inventory with zero Agent access. |
| Contract | Tested business services and Laravel MCP tool schemas | Assign a stable OpenAPI `operationId` to a reviewed operation. Derive tool name, purpose, typed inputs, bounded output, failure meaning and reference from the same definition. Check drift in CI. Keep policy and calculations in the service. |
| Publish | [One server](../backend/app/Mcp/Servers/AllTrueServer.php), [approved reads](../backend/app/Mcp/StaffReadProduct.php) and [generated tool reference](REF_MCP_TOOLS.md) | Use the reviewed list of in-process handlers. Run `php artisan mcp:catalog --json` from `backend` to inspect the contracts without invoking a tool. Require a tailored projection for side effects or sensitive data. Unknown bindings, duplicate IDs and incompatible contracts fail validation. |
| Discover and call | `/mcp`, scoped OAuth with PKCE, account allow-list, campus checks, request throttle and audit | Compute the eligible product for `tools/list`. Recheck on every `tools/call`, including direct calls, revoked access and stale lists. Keep full schemas off unrelated tasks. |
| Measure | HTTP and service tests in the existing CI | Exercise discovery, invocation, multi-step tasks and resulting state using synthetic records. Track regressions before expanding the pilot. |

### Access, cost and reliability

- Start with one read-only API product containing `whoami`, `my_reports` and `search_help`.
  A product groups operations and limits. Effective access is the intersection of existing
  user permissions, campus, verified Agent identity, client and task, then tenant and plan when those exist.
  A purchase cannot expand a user's rights. Preserve the documented super-admin exception.
  Apply the same checks to results, pagination and retries.
- Keep `MCP_ENABLED` off by default and enforce `MCP_ALLOWED_USER_IDS`. Follow the
  [pilot and data decisions](https://github.com/jerry200176-png/AllTrue_System/issues/6223#issuecomment-7626863772).
  Reuse the route limit and audit outcomes without argument values. Separate per-actor,
  product or tenant quotas only when one caller can crowd out others or costs differ.
  Record durations, counts and sizes without report text or personal data.
- Treat returned content as data. Ask for clarification on ambiguity. Retry transient reads
  with a bound and backoff, respect retry hints, and stop on denial or invalid input.
  A read must preserve domain state, including unread markers.
- When a user changes the question, stop initiating reads for the old one. Discard late
  answers even if [cancellation](https://modelcontextprotocol.io/specification/2025-11-25/basic/utilities/cancellation)
  arrives too late. Only identical reads still pending in the same connection, task,
  actor and scope may share work. A deliberate refresh must fetch current facts.
  [Repeat the delayed-response comparison](https://github.com/jerry200176-png/AllTrue_System/issues/6223#issuecomment-7681377874)
  before assuming that a particular client saves calls or handles interruptions.
- Future actions require a human-approved preview bound to actor, tenant, campus, payload,
  version and expiry. Reauthorize at execution. Atomically deduplicate concurrent attempts,
  return the prior result for the same request, reject changed inputs and reconcile unknown
  outcomes before retrying. Test rollback and exactly one business effect under overlap.
  Keep existing approval and PCR gates. Financial writes require separate Founder approval.

### Production operations

Keep these responsibilities separate in the existing products. A channel authenticates
the caller and returns a response. The coordinator chooses a bounded next step. A model
or a rule can propose a tool and inputs. The backend [checks access](https://docs.cloud.google.com/gemini-enterprise-agent-platform/scale/runtime/manage-agent-access)
on each call and the business service owns the result. A client-supplied role or a model
decision grants no authority. A model outage must leave the original workflow available.

| State | Authority and lifetime |
| --- | --- |
| [Conversation](https://docs.cloud.google.com/gemini-enterprise-agent-platform/scale/sessions) | Keep the minimum confirmed conditions for a short time in the current account and subject. Drop or refresh them on changes. No transcript is needed for a week or time change. |
| Task | When an action spans turns, reuse the product's draft and request state. Distinguish missing details, waiting for confirmation, in progress, result unknown, verified, failed and expired. On timeout after submission, look up the existing request before trying again. |
| Business record | Only the product can confirm the effect. Reread its record or check the authoritative receipt. An assistant's memory, a successful tool response and an opened form cannot establish that a booking was made. |

Start with [request correlation](../backend/app/Http/Middleware/AssignRequestId.php) and
[existing audit events](../backend/app/Models/SecurityAuditEvent.php). Link attempts
with opaque server IDs where the runner controls the task. Distinguish retries and
stages. Group by approved operation, outcome and bounded reason. Track elapsed time
and result bytes. Exclude prompts, arguments, replies, credentials and identifiers from
metrics and trace payloads. Retain existing access and retention limits. Keep optional
telemetry failures independent of the core transaction and preserve required audit gates.

For each representative task report eligible cases, clarifications, verified completions,
failures and unknown outcomes. Track tool reliability separately. Report model, token
usage and costs only when available. External clients can leave them unknown. Record
the source and unit of each estimate. Compare the same cohort and observation window
before changing providers, adding a task store or running a tracing service.
See [monitoring](https://docs.cloud.google.com/gemini-enterprise-agent-platform/scale/runtime/monitoring),
[tracing](https://docs.cloud.google.com/gemini-enterprise-agent-platform/scale/runtime/tracing),
[agent evaluation](https://docs.cloud.google.com/gemini-enterprise-agent-platform/optimize/evaluation/evaluate-agents)
and [OpenTelemetry tool operations](https://github.com/open-telemetry/semantic-conventions-genai/blob/main/docs/gen-ai/execute-tool.md).

### Adding a second MCP source

Keep the current three public names stable. For additional servers, bind each approved
`(source, operationId)` to a unique, namespaced external name. Reject duplicate public
names at registration. Route by exact binding and never fall through to another provider.
Treat an upstream list change as inventory awaiting review. An unknown, slow or unavailable
source must leave independent local tasks usable. Check permissions again on each call.
Scope any discovery cache to identity, product, task, tenant and policy revision.

Use verified user **and** Agent identity, plus trusted task context. A delegated Agent gets
at most the originating grant. Carry task correlation and each actor through the audit.
Use independent upstream grants with minimal scope. Keep AllTrue credentials local.
Before connecting an external service, prove collision handling, direct-call denial,
revocation, partial failure and bounded retries with two synthetic providers.

| Choice | Best fit | Costs and decision trigger |
| --- | --- | --- |
| Extend Laravel MCP now | One codebase, one trusted source, three reads | Reuse deployment, policy and tests. Measure binding effort and request cost. Avoid another process for the current pilot. |
| Self-host [Envoy AI Gateway / Agent Router](https://theagentrouter.ai/docs/capabilities/mcp/) or [FastMCP composition](https://gofastmcp.com/docs/servers/composition) | Independently deployed providers need shared routing, isolation or protocol translation | Budget runtime, upgrades, on-call time and observability. Compare failure isolation and latency against the in-process baseline when a second real source is approved. |
| Managed [API Gateway](https://cloud.google.com/api-gateway/pricing) or [Apigee](https://docs.cloud.google.com/apigee/docs/api-platform/reference/pay-as-you-go-updated-overview) with API hub | Many teams or partners need an operated gateway, onboarding, products and usage controls | Price calls, environments, networking, integration and exit effort. Check hosting and data terms before any trial. |

Compare the same task mix and reliability requirements. Include engineering and incident
hours at a consistent rate, infrastructure, usage, model tokens, and migration and exit
costs over the same period. Choose a different gateway only if the measured savings or a
required control justify it. Keep business decisions, portable schemas and contract tests
in AllTrue. Run the same scenarios against any replacement before switching traffic.

### Ship evidence in small steps

1. **v1.1** — Fix the cached-route discrepancy, refusal audit and report status semantics
   before pilot activation. Cover a director, a former campus, no campus and a super admin.
2. **v1.2** — Prove the contract-to-tool path with approved reads. Compare the generated
   reference with real discovery and validate returned data against declared schemas.
   A new feature should need one reviewed binding plus its domain test wherever possible.
3. **v1.3** — Run the director task above and refusal cases. Report successes over total,
   incorrect completions, access violations, duplicate effects, calls and bytes per successful
   task. Track latency, measured tokens when available, integration effort and recurring
   deployment cost. Keep deterministic contract results separate from model evaluations.
   Any unauthorized result or duplicate mutation blocks expansion.
4. **v2–v6** — Rank the next read by staff time saved, recoverable revenue and support cost.
   Evaluate scoped collections, attendance, renewal risk and director briefings before
   leave and make-up drafts, proposed support replies and individually confirmed actions. Add personalization and continuous task evaluation using
   the same product boundaries. Expand discovery infrastructure only with measured need.

Design references — [Gateway operation selection](https://docs.cloud.google.com/api-gateway/docs/mcp-configure),
[OpenAPI operations](https://spec.openapis.org/oas/v3.1.1.html#operation-object),
[API hub inventory](https://docs.cloud.google.com/apigee/docs/apihub/operations-intro),
[Apigee discovery and product limits](https://docs.cloud.google.com/apigee/docs/api-platform/apigee-mcp/manage-mcp-tool-access),
[MCP tools](https://modelcontextprotocol.io/specification/2025-11-25/server/tools),
[FastMCP conversion trade-offs](https://gofastmcp.com/integrations/openapi),
[request identity](https://google.aip.dev/155) and [task evaluation](https://www.anthropic.com/engineering/writing-tools-for-agents).
No added hosted gateway, model subscription or separate registry service is required for v1.

## Phase 5 — Automated engineering maintenance (~ongoing)
- Extend the reproduction gate into a self-healing loop: when an owner-gated divergence has an
  approved, snapshot-backed repair (like #1130 p1-ghost), offer a one-click PCR execution.
- Dependency/security auto-triage (Dependabot + osv-scanner already run) → auto-open scoped issues.
- DORA + digest metrics into a monthly auto-generated engineering scorecard (#994/#904).

## Non-negotiable guardrails (apply to every phase)
1. **Read models first** — AI reads `*Service`/view models (#957), never god controllers (ADR-003).
2. **Draft, don't act** — AI proposes; humans approve; writes go through existing authz + PCR.
3. **Explainable before ML** — thresholds/rules with a stated "why" before any model.
4. **Campus isolation & PII** — every metric/endpoint respects campus scope; no student PII leaves the box without owner sign-off (#889 PII inventory is a prerequisite for any external LLM use).

## Sequencing by the owner's priorities (impact→value→security→reliability→leverage)
The BI sequence remains metrics → dashboard → anomaly detection → retention, using
the tested read models from #957 and forward-coverage measures from #1062. Phase 4 can ship read-only tasks on already tested services in parallel. New BI queries depend on the corresponding scoped metrics from Phases 1–3.
