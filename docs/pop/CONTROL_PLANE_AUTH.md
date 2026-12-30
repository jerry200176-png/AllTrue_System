# POP control-plane authentication

Human director/super_admin users retain the existing Bearer-authenticated
routes. The Pi machine uses an ApiClient with Purpose=pop_control_plane and
only pop:draft/pop:dry-run scopes through dedicated routes. It is never mapped
to a human user or approval role; actor and campus are audited.

Attendance-device clients remain unable to authenticate POP. Revoke the
ApiClient to disable it. There is no HTTP execute route; approval and the
existing Pi-local scheduler remain the execution boundary. The
`course-contract-repair` catalog operation is a Founder-scoped
exception: it requires one authenticated `super_admin` approval carrying a
`founder-go-...` reference, and remains restricted by its exact
`single_student_contract`, reversible, snapshot, rollback, and verification
catalog invariants. `course-contract-chain-rebalance` (#5124) has the same approval shape (one
authenticated `super_admin`, a `founder-go-...` reference, requester and approver differ) under its own
exact catalog invariants (`single_student_subject_contract_chain`, reversible, snapshot, rollback,
verification, Pi-local); it is in no standing or automatic approval. Founder-scoped approvals elsewhere need a `founder-go-...` reference; the one exception
(Founder 2026-10-28 A) is `standing-a-auto-<workflow>-<digest12>`, accepted only for
`td076-r2-history-pins-20261006` (`PopOperationService::STANDING_A_AUTO`)
after `scripts/governance/pop_auto_approve.py` matched the cited dry-run. The proposed reviewed monthly exception below has its own exact-case boundary. All other operations retain their catalog-defined quorum;
the machine identity still cannot approve or execute.

One-time bootstrap, after deployment, remains host-local. The approved
execution path is the existing `Deploy to Pi` workflow's protected
`pop-bootstrap` phase:

    gh workflow run deploy.yml --ref main \
      -f phase=pop-bootstrap \
      -f target_sha=<exact-current-main-sha> \
      -f campus_id=<approved-id> \
      -f confirm=BOOTSTRAP_POP_MACHINE:<exact-current-main-sha>:CAMPUS:<approved-id>

The command refuses overwrite, stores only a SHA-256 hash in ApiClient, and
keeps the generated credential in restricted storage/app/private/pop-machine.key;
it is never printed, committed, or copied to the GitHub runner. The workflow
also reads it only on the Pi and sends one invalid-parameter request over the
production HTTPS endpoint; HTTP 422 proves machine authentication reached the
submit route before validation without creating a draft. The key remains
host-local, and the Pi-local scheduler remains the execution boundary.

## Cancelled plan debit (#6663)

The in-app agent may draft and preview [one cancelled plan debit](return-cancelled-plan-debit.md)
for an assigned campus. The request binds the original client, report, tracking issue,
lesson, contract and plan. An active HQ super administrator must approve the exact
request. No automatic approval, unattended rollback or client execution is permitted.
The existing local executor verifies the receipt. Restoring the original counts
requires the same unexpired approval and an explicit request ID.

## Lesson date correction (#6921)

The in-app agent may draft and preview [one lesson date correction](lesson-date-correction.md)
for an assigned campus, under the same boundary and checks as the cancelled plan
debit above: its own live client, one report and open tracking issue, one lesson
and contract, and one active HQ super administrator approving that exact request. The
lesson must be booked, unmarked and undebited, and stays so; attendance is recorded
afterwards through the ordinary path. No automatic approval, unattended rollback or
client execution is permitted.

## Package total cut drafted by the in-app agent (#6850)

The in-app agent may draft and preview a [package total cut](../incidents/RM-PACKAGE-TOTAL-SESSIONS-ADJUST.md)
for an assigned campus. Its request must cite an open report of that campus and that
report's open tracking issue, the report must not be held for a person, and the
client must still be live; all of it is checked at the preview and again before
execute. One active HQ super administrator approves each request. No automatic
approval, batch or client execution is permitted.

## Founder-scoped repair auth adapter (retired 2026-11-12)

The one-case adapter for student 30 (contracts 2531 and 3379, decision
reference `issue-2318`) was removed from `.github/workflows/` on 2026-11-12
(#5201 row 26). The record of that adapter is PR #2362 and PR #2409, and its
entry under `retired_workflows` in
`docs/governance/PRODUCTION_WORKFLOW_INVENTORY.json`. The pattern it set is
still the one every POP case adapter follows: hard-coded scope, typed Founder
confirmation plus the `production-activation` environment, the host-local
draft/dry-run-only POP machine key for the first two phases, then one
short-lived `User.type=S` session read on the Pi for approval only. Both
secrets stay in the Pi shell and are unset; the runner receives only IDs,
phase results, and PII-free audit and snapshot evidence. No adapter calls an
HTTP execute endpoint; the Pi-local scheduler performs execute and verify.

OIDC is not introduced because the application has no OIDC verifier. A
future OIDC identity-model change must be separately designed and Founder
approved; the adapters deliberately reuse the existing protected SSH path and
short-lived human session without expanding production authority.

## Naming: IDs, never names

Approval references (`founder-go-...`), idempotency keys, decision references
and `pop-*.yml` file names are built from IDs (student, contract, invoice,
GitHub issue, in-app report) and operation words, never from a person's name:
for example `founder-go-issue-<n>-<yyyymmdd>` or `founder-go-inapp-<n>-<yyyymmdd>`.
The repository is public. `scripts/ci/workflow-id-only-references.mjs`
(control-plane-lint rule P3) rejects an approval reference or a `pop-*` file
name with a word outside its structural vocabulary; a new operation word is
added to that list in a reviewed PR.

## Reviewed monthly case-owner exception

`reviewed-monthly-accounting-correction` reuses the monthly correction strategy,
existing authenticated human routes and Pi-local executor. Its dedicated
`founder-exact-monthly-manifest` policy permits at most one exact, expiring
eligibility tuple. Eligibility does not approve financial execution.
The original `monthly-accounting-correction` remains planned and dual-role.

Eligibility is read from the catalog's JSON policy. It may contain exactly one
case: canonical parameter digest (including the signed source/target snapshot),
unique idempotency-key digest, identical requester/approver human actor digests,
exact Founder reference and UTC expiry. No student identifiers, bearer tokens,
or operational approval state go in Git. Empty, missing, malformed, multiple,
expired or nonmatching eligibility denies creation and every later phase.

Only that authenticated `super_admin` can create and approve the bound request,
including their own draft; no machine identity or borrowed human session is
accepted. Database approval after a successful dry-run remains mandatory. TTL
cannot extend beyond eligibility. Execution rechecks the policy, authentic DB
approval identity, parameter integrity, deployed SHA, snapshot and existing
transaction/verification boundaries. Source changes require a fresh review;
old catalog-version drafts cannot be reused. Git merge never approves a request.

`reversible=false` is intentional: rollback restores contract ownership and
preserves the independently verified cash correction. Automatic financial
rollback is disabled. Founder GO must explicitly cover policy activation
and the immutable case result; the actual authenticated DB approval is still required. Remove the
eligibility tuple after the completed audit to retire this one-case allowance.

## Reviewed financial repair case binding

The three reviewed single-record billing operations use a separate one-case
authorization manifest mounted outside the repository at
`POP_REVIEWED_FINANCIAL_CASES_PATH` (default:
`backend/storage/app/private/pop/reviewed-financial-cases.json`). A missing or
empty file denies draft creation. The file is owned by the deploy account and
read by the app-serving PHP-FPM worker through one named ACL entry, exactly
`user::rw-`, `user:<worker uid>:r--`, `group::---`, `mask::r--`,
`other::---` (shown as mode `0640`; `0600` without an ACL only when the worker
itself owns the file). `pop-mount-reviewed-financial-once.yml` sets and
verifies this, adds only `u:<worker uid>:--x` on `storage/app/private` and its
`pop` directory, and is the only supported way to install the file; do not
`chmod`/`chgrp` it by hand (a group change widens the ACL mask). Until the
deploy stops running a recursive `chmod` over `storage` (companion change
#4332), a deploy would widen this file, so the mount workflow refuses to run
(`check-pop-mount-remote-guards.py --require-deploy-safe`). Remove the
tuple after its short UTC expiry and audit closeout.
Never commit the file or put private case payloads, identifiers, tokens or
keys in GitHub.

The single tuple binds `operation_id`, canonical `parameters_sha256` (including
the fresh `expected_state_hash`), `idempotency_sha256`, requester and approver
actor digests, the exact `founder-go-{operation_id}-{parameter_hash_prefix}`
reference, and `valid_until`. The application checks that tuple at draft,
approval, and execution; approval also recomputes the strategy preview against
live evidence, and execution repeats the authorization and strategy guards.
The approval TTL must fit inside `valid_until`. Once a successful execute exists,
the recorded exact approval remains sufficient to renew verify/rollback access
after expiry; those proof-bound continuation phases do not depend on a still-live
eligibility tuple.
Any catalog version change invalidates old requests and previews. The database
super_admin approval, deployed SHA, Pi-local executor, atomic proof, verification
and rollback guards remain mandatory. A release approval or merge is not a
case-specific financial authorization.
