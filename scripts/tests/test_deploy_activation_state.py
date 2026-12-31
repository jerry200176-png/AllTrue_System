"""Executable policy decisions and regression contracts for Deploy to Pi."""

from pathlib import Path
import argparse
import io
import json
from contextlib import contextmanager, redirect_stderr, redirect_stdout
import os
import subprocess
import tempfile
import textwrap
import sys
import re
import unittest


WORKFLOW = Path(__file__).parents[2] / ".github" / "workflows" / "deploy.yml"
AUTOMERGE_WORKFLOW = WORKFLOW.parent / "auto-merge-safe.yml"
BUG_TRIAGE_WORKFLOW = WORKFLOW.parent / "bug-phase-a-triage.yml"
TIER_VALUES = {"T0": 0, "T1": 1, "T2": 2, "T3": 3}
RISK_VALUES = {"R0": 0, "R1": 1, "R2": 2, "R3": 3}
ROOT = Path(__file__).parents[2]
if str(ROOT) not in sys.path:
    sys.path.insert(0, str(ROOT))

REMOTE_DEPLOY = ROOT / "scripts" / "production-deploy" / "pi-remote-deploy.sh"
REMOTE_RENDERER = ROOT / "scripts" / "production-deploy" / "render_pi_remote_deploy.py"
SSH_LINE = '"${DEPLOY_PI_SSH_USER}@${DEPLOY_PI_SSH_HOST}" < "$remote_script" || rc=$?\n'


@contextmanager
def capture_fixture_stdout():
    """Keep expected fixture output local and replay it if the call raises."""
    output = io.StringIO()
    try:
        with redirect_stdout(output):
            yield output
    except BaseException:
        sys.stdout.write(output.getvalue())
        raise


class FixtureDiagnosticsTest(unittest.TestCase):
    def test_unexpected_exception_preserves_stdout_and_exception(self):
        outer = io.StringIO()
        error = RuntimeError("fixture crashed")
        with redirect_stdout(outer):
            with self.assertRaises(RuntimeError) as caught:
                with capture_fixture_stdout():
                    print("diagnostic before crash")
                    raise error
        self.assertIs(error, caught.exception)
        self.assertEqual("diagnostic before crash\n", outer.getvalue())


def deploy_step_env(workflow_text):
    """The Deploy step's env: entries, {name: value}."""
    step = workflow_text.split("      - name: Deploy\n", 1)[1].split("        run: |\n", 1)[0]
    env = step.split("        env:\n", 1)[1]
    return dict(re.findall(r"^          ([A-Z0-9_]+): (.+)$", env, re.M))


def read_deploy_workflow():
    """deploy.yml with pi-remote-deploy.sh inlined at the Deploy step (#4051); each placeholder is
    shown as the ${{ }} expression its step env: DEPLOY_<NAME> carries."""
    workflow = WORKFLOW.read_text(encoding="utf-8")
    env = deploy_step_env(workflow)
    script = re.sub(r"@@(DEPLOY_[A-Z0-9_]+)@@", lambda m: env[m.group(1)], REMOTE_DEPLOY.read_text(encoding="utf-8"))
    inline = "".join(("          " + line) if line.strip() else line for line in script.splitlines(True))
    assert workflow.count(SSH_LINE) == 1, "Deploy step ssh line changed"
    return workflow.replace(SSH_LINE, SSH_LINE + inline + "          ENDSSH\n")

from scripts.governance.autonomy_gate import (  # noqa: E402
    has_actionable_rollback,
    aggregate_landed_pr_effects,
    auto_environment_is_valid,
    classify_activation_scope,
    classify_activation_provenance,
    classify_production_runtime,
    wait_for_exact_successful_provenance,
    classify_scope,
    decide_activation,
    decide_manual_activation,
    environment_protection_is_valid,
    commit_effective_class,
    decide_r3_auto_activation,
    deploy_freeze_reason,
    final_head_review_evidence,
    unresolved_review_threads,
    effective_tier,
    evaluate_founder_go_range,
    founder_go_release_evidence,
    has_rollback_evidence,
    is_founder_approval_eligible,
    is_application_runtime_path,
    is_control_plane_only_paths,
    is_control_plane_path,
    is_deployable_path,
    is_production_activation_sensitive_path,
    machine_declaration,
    parse_declaration,
    reconcile_preexisting_pr_provenance,
    validate_declaration,
)


class LaravelRouteCacheTest(unittest.TestCase):
    def test_publish_replaces_live_routes_only_after_successful_validation(self):
        script = REMOTE_DEPLOY.read_text(encoding="utf-8")
        helper = script.split("rebuild_laravel_caches() (", 1)[1].split("\n)\n", 1)[0]
        harness = textwrap.dedent(r"""
            set -u
            php() {
              if [[ "$1" == -r ]]; then
                printf '%s' "$LIVE_ROUTES"
              elif [[ "$1" == -l ]]; then
                [[ "$2" == *.php && $(cat -- "$2") == next ]]
              else
                [[ "$*" == 'artisan optimize' ]] || return 2
                [[ "$APP_ROUTES_CACHE" != "$LIVE_ROUTES" ]] || return 2
                if [[ "$HAD_CACHE" == yes ]]; then
                  [[ $(cat -- "$LIVE_ROUTES") == current ]] || return 2
                fi
                case "$OUTCOME" in
                  missing) return 0 ;;
                  malformed) printf 'invalid' > "$APP_ROUTES_CACHE" ;;
                  failed) printf 'next' > "$APP_ROUTES_CACHE"; return 1 ;;
                  valid|publish_failed) printf 'next' > "$APP_ROUTES_CACHE" ;;
                  *) return 2 ;;
                esac
              fi
            }
            mv() {
              [[ "$OUTCOME" != publish_failed ]] || return 1
              command mv "$@"
            }
        """)
        for outcome, had_cache, published in (
            ("valid", True, True), ("valid", False, True),
            ("failed", True, False), ("missing", True, False), ("malformed", True, False),
            ("publish_failed", True, False),
        ):
            with self.subTest(outcome=outcome, had_cache=had_cache), tempfile.TemporaryDirectory() as tmp:
                live = Path(tmp) / "custom routes.php"
                if had_cache:
                    live.write_text("current")
                    live.chmod(0o640)
                result = subprocess.run(
                    ["bash", "-c", harness + "rebuild_laravel_caches() (" + helper
                     + "\n)\nrebuild_laravel_caches\n"],
                    env={"PATH": os.environ["PATH"], "LIVE_ROUTES": str(live), "OUTCOME": outcome,
                         "HAD_CACHE": "yes" if had_cache else "no"},
                    text=True, capture_output=True, timeout=10,
                )
                self.assertEqual(int(not published), result.returncode, result.stdout + result.stderr)
                self.assertEqual("next" if published else "current", live.read_text())
                self.assertEqual(0o640 if had_cache else 0o644, live.stat().st_mode & 0o777)
                self.assertEqual([live], list(Path(tmp).iterdir()))


class DeployActivationPolicyTest(unittest.TestCase):
    @staticmethod
    def _landed_effect(number, commit_sha, paths, patch, risk=1, tier=1):
        return {
            "number": number,
            "commit_sha": commit_sha,
            "merged_at": "2026-09-14T00:00:00Z",
            "paths": paths,
            "patch": patch,
            "patch_complete": True,
            "declared_risk": risk,
            "declared_tier": tier,
        }

    def test_merged_pr_uses_landed_effect_not_historical_branch_files(self):
        protected_workflow = ".github/workflows/deploy.yml"
        landed = aggregate_landed_pr_effects([
            self._landed_effect(
                "B", "a" * 40,
                ["frontend/src/pages/DirectorDashboard.vue"],
                "diff --git a/frontend/src/pages/DirectorDashboard.vue b/frontend/src/pages/DirectorDashboard.vue\n+@@ -1 +1 @@\n-old\n+new",
            ),
        ])
        self.assertEqual(landed[0]["paths"], ["frontend/src/pages/DirectorDashboard.vue"])
        self.assertNotIn(protected_workflow, landed[0]["paths"])
        classified = classify_activation_provenance(landed)
        self.assertFalse(classified["blocked"])
        self.assertEqual(classified["tier_name"], "T1")

    def test_multiple_landed_commits_for_one_pr_are_aggregated(self):
        landed = aggregate_landed_pr_effects([
            self._landed_effect("B", "a" * 40, ["frontend/src/pages/One.vue"], "first"),
            self._landed_effect("B", "b" * 40, ["frontend/src/pages/Two.vue"], "second"),
        ])
        self.assertEqual(len(landed), 1)
        self.assertEqual(landed[0]["paths"], ["frontend/src/pages/One.vue", "frontend/src/pages/Two.vue"])
        self.assertLess(landed[0]["patch"].index("commit " + "a" * 40), landed[0]["patch"].index("commit " + "b" * 40))

    def test_actual_landed_protected_effect_remains_t3(self):
        landed = aggregate_landed_pr_effects([
            self._landed_effect(
                "A", "a" * 40,
                [".github/workflows/deploy.yml", "frontend/src/pages/One.vue"],
                "diff --git a/.github/workflows/deploy.yml b/.github/workflows/deploy.yml\n+@@ -1 +1 @@\n-old\n+new",
                risk=3,
                tier=3,
            ),
        ])
        classified = classify_activation_provenance(landed)
        self.assertFalse(classified["blocked"])
        self.assertEqual(classified["tier_name"], "T3")
        self.assertTrue(classified["protected_activation"])

    @staticmethod
    def _provenance(number, paths, patch, risk, tier, *, patch_complete=True):
        return {
            "number": number,
            "merged_at": "2026-09-10T00:00:00Z",
            "paths": paths,
            "patch": patch,
            "patch_complete": patch_complete,
            "declared_risk": risk,
            "declared_tier": tier,
        }

    @staticmethod
    def _reconciliation_case():
        parent = "b" * 40
        tree = "c" * 40
        target = "a" * 40
        head = "d" * 40
        patch = "@@ -1,1 +1,2 @@\n-old\n+new\n"
        files = [{
            "filename": "frontend/src/pages/CourseManagement.vue",
            "status": "modified",
            "additions": 1,
            "deletions": 1,
            "changes": 2,
            "patch": patch,
        }]
        target_commit = {
            "sha": target,
            "committer_date": "2026-09-13T09:20:03Z",
            "parents": [{"sha": parent}],
            "tree": {"sha": tree},
        }
        pr = {
            "number": 2817,
            "state": "closed",
            "merged_at": None,
            "created_at": "2026-09-13T08:43:57Z",
            "closed_at": "2026-09-13T11:29:44Z",
            "head": {"sha": head},
            "base": {"ref": "main"},
            "body": "Risk-Class: R1\nAutonomy-Tier: T1",
        }
        head_commit = {
            "committer_date": "2026-09-13T08:43:52Z",
            "parents": [{"sha": parent}],
            "tree": {"sha": tree},
        }
        evidence = {
            "check_runs": [
                {"name": "Required check", "app": {"id": 15368}, "status": "completed", "conclusion": "success"},
                {"name": "Other check", "app": {"id": 15368}, "status": "completed", "conclusion": "skipped"},
            ],
            "check_runs_total": 2,
            "statuses": [],
            "statuses_total": 0,
            "required_status_checks": [
                {"context": "Required check", "integration_id": 15368},
            ],
        }
        comments = [{
            "created_at": "2026-09-13T11:29:44Z",
            "author_association": "OWNER",
            "body": (
                "Closing as already integrated: target `aaaaaaaa` contains the same "
                "change as PR head `dddddddd`."
            ),
        }]
        return {
            "target_commit": target_commit,
            "pr": pr,
            "pr_files": files,
            "target_files": list(files),
            "pr_head_commit": head_commit,
            "check_evidence": evidence,
            "closeout_comments": comments,
        }

    def _reconcile(self, **changes):
        case = self._reconciliation_case()
        case.update(changes)
        return reconcile_preexisting_pr_provenance(**case)

    def test_preexisting_exact_equivalent_closed_pr_is_reconciled(self):
        result = self._reconcile()
        self.assertTrue(result["accepted"])
        self.assertEqual(result["record"]["provenance_state"], "reconciled")
        self.assertEqual(result["record"]["reconciliation_basis"], "pre-existing-exact-equivalent")
        self.assertNotIn("merged_at", result["record"])

        classified = classify_activation_provenance([result["record"]])
        self.assertFalse(classified["blocked"])
        self.assertEqual(classified["tier_name"], "T1")
        self.assertEqual(classified["application_prs"][0]["provenance_state"], "reconciled")

    def test_reconciliation_rejects_pr_created_after_target(self):
        pr = dict(self._reconciliation_case()["pr"])
        pr["created_at"] = "2026-09-13T09:20:04Z"
        result = self._reconcile(pr=pr)
        self.assertFalse(result["accepted"])
        self.assertIn("created after", result["reason"])

    def test_reconciliation_rejects_one_line_patch_difference(self):
        target_files = list(self._reconciliation_case()["target_files"])
        target_files[0] = dict(target_files[0], patch="@@ -1,1 +1,2 @@\n-old\n+different\n")
        result = self._reconcile(target_files=target_files)
        self.assertFalse(result["accepted"])
        self.assertIn("exact-equivalent", result["reason"])

    def test_reconciliation_rejects_missing_or_failed_required_checks(self):
        evidence = dict(self._reconciliation_case()["check_evidence"])
        evidence["check_runs"] = [{"status": "completed", "conclusion": "failure"}]
        evidence["check_runs_total"] = 1
        result = self._reconcile(check_evidence=evidence)
        self.assertFalse(result["accepted"])
        self.assertIn("checks", result["reason"])
        result = self._reconcile(check_evidence={"check_runs": [], "check_runs_total": 0, "statuses": [], "statuses_total": 0})
        self.assertFalse(result["accepted"])

    def test_reconciliation_rejects_green_existing_checks_when_required_context_is_missing(self):
        evidence = dict(self._reconciliation_case()["check_evidence"])
        evidence["required_status_checks"] = [{"context": "Missing required check", "integration_id": 15368}]
        result = self._reconcile(check_evidence=evidence)
        self.assertFalse(result["accepted"])
        self.assertIn("checks", result["reason"])

    def test_reconciliation_rejects_required_context_with_wrong_integration_identity(self):
        evidence = dict(self._reconciliation_case()["check_evidence"])
        evidence["required_status_checks"] = [{"context": "Required check", "integration_id": 99999}]
        result = self._reconcile(check_evidence=evidence)
        self.assertFalse(result["accepted"])
        self.assertIn("checks", result["reason"])

    def test_reconciliation_rejects_r2_t2_declaration(self):
        pr = dict(self._reconciliation_case()["pr"])
        pr["body"] = "Risk-Class: R2\nAutonomy-Tier: T2"
        result = self._reconcile(pr=pr)
        self.assertFalse(result["accepted"])
        self.assertIn("R0/T0 or R1/T1", result["reason"])

    def test_reconciliation_rejects_protected_path(self):
        protected_files = [{
            "filename": ".github/workflows/deploy.yml",
            "status": "modified",
            "additions": 1,
            "deletions": 1,
            "changes": 2,
            "patch": "@@ -1,1 +1,1 @@\n-old\n+new\n",
        }]
        result = self._reconcile(pr_files=protected_files, target_files=protected_files)
        self.assertFalse(result["accepted"])
        self.assertIn("reversible", result["reason"])

    def test_reconciliation_rejects_review_rejection_closeout(self):
        comments = [{
            "created_at": "2026-09-13T11:29:44Z",
            "body": "Closed after review rejection; target aaaaaaaa and head dddddddd.",
        }]
        result = self._reconcile(closeout_comments=comments)
        self.assertFalse(result["accepted"])
        self.assertIn("closeout", result["reason"])

    def test_reconciliation_rejects_untrusted_already_integrated_closeout(self):
        comments = [{
            "created_at": "2026-09-13T11:29:44Z",
            "author_association": "CONTRIBUTOR",
            "body": (
                "Closing as already integrated: target `aaaaaaaa` contains the same "
                "change as PR head `dddddddd`."
            ),
        }]
        result = self._reconcile(closeout_comments=comments)
        self.assertFalse(result["accepted"])
        self.assertIn("closeout", result["reason"])

    def test_reconciliation_rejects_message_only_without_patch_proof(self):
        result = self._reconcile(target_files=[])
        self.assertFalse(result["accepted"])
        self.assertIn("exact-equivalent", result["reason"])

    def test_normal_merged_pr_provenance_path_remains_supported(self):
        result = classify_activation_provenance([
            self._provenance(
                2817,
                ["frontend/src/pages/CourseManagement.vue"],
                "+display only",
                1,
                1,
            ),
        ])
        self.assertFalse(result["blocked"])
        self.assertEqual(result["tier_name"], "T1")

    def test_control_plane_only_t3_does_not_raise_following_t2_app(self):
        result = classify_activation_provenance([
            self._provenance(2671, [".github/workflows/deploy.yml"], "", 3, 3),
            self._provenance(2678, ["backend/app/Services/ScheduleService.php"], "+schedule", 2, 2),
        ])
        self.assertEqual(result["tier_name"], "T2")
        self.assertFalse(result["blocked"])

    def test_t3_application_pr_cannot_be_overridden_by_following_t2_app(self):
        result = classify_activation_provenance([
            self._provenance(2667, ["backend/app/Http/Controllers/AuthController.php"], "+return response();", 3, 3),
            self._provenance(2678, ["backend/app/Services/ScheduleService.php"], "+schedule", 2, 2),
        ])
        self.assertEqual(result["tier_name"], "T3")
        self.assertTrue(result["founder_required"])
        self.assertFalse(result["blocked"])

    def test_t2_application_followed_by_control_plane_only_stays_t2(self):
        result = classify_activation_provenance([
            self._provenance(2678, ["backend/app/Services/ScheduleService.php"], "+schedule", 2, 2),
            self._provenance(2671, ["scripts/governance/autonomy_gate.py"], "", 3, 3),
        ])
        self.assertEqual(result["tier_name"], "T2")
        self.assertFalse(result["blocked"])

    def test_mixed_control_plane_and_application_pr_is_t3(self):
        result = classify_activation_provenance([
            self._provenance(
                2671,
                [".github/workflows/deploy.yml", "frontend/src/pages/SmartCalendar.vue"],
                "+schedule",
                3,
                3,
            ),
        ])
        self.assertEqual(result["tier_name"], "T3")
        self.assertTrue(result["founder_required"])

    def test_incomplete_application_provenance_is_blocked(self):
        result = classify_activation_provenance([
            self._provenance(
                2678,
                ["backend/app/Services/ScheduleService.php"],
                "",
                2,
                2,
                patch_complete=False,
            ),
        ])
        self.assertTrue(result["blocked"])
        self.assertEqual(result["activation_class"], "blocked")

    def test_r0_t0_normal_change_is_auto_eligible(self):
        result = decide_activation(
            event_name="workflow_run", deployable=True, classifier_available=True,
            machine_validated=True, machine_tier="T0", declared_risk="R0",
            declared_tier="T0",
        )
        self.assertEqual(result["decision"], "auto")

    def test_r1_t1_validated_normal_change_is_auto_eligible(self):
        result = decide_activation(
            event_name="workflow_run", deployable=True, classifier_available=True,
            machine_validated=True, machine_tier="T1", declared_risk="R1",
            declared_tier="T1",
        )
        self.assertEqual(result["decision"], "auto")

    def test_t2_without_ci_or_rollback_evidence_is_held(self):
        result = decide_activation(
            event_name="workflow_run", deployable=True, classifier_available=True,
            machine_validated=True, machine_tier="T2", declared_risk="R2",
            declared_tier="T2",
        )
        self.assertEqual(result["decision"], "awaiting-activation")
        self.assertIn("successful CI", result["reason"])
        self.assertIn("rollback evidence", result["reason"])

    def test_t2_incomplete_evidence_is_blocked_and_not_founder_eligible(self):
        result = decide_activation(
            event_name="workflow_run", deployable=True, classifier_available=True,
            machine_validated=True, machine_tier="T2", declared_risk="R2",
            declared_tier="T2", ci_success=True, rollback_evidence=False,
        )
        self.assertEqual(result["decision"], "awaiting-activation")
        self.assertEqual(result["effective_tier"], "T2")
        self.assertIn("activation blocked until required evidence is satisfied", result["reason"])
        self.assertNotIn("Founder approval required", result["reason"])
        self.assertFalse(is_founder_approval_eligible(result))

    def test_validated_reversible_t2_is_auto_without_second_reviewer(self):
        scope = classify_activation_scope(
            ["frontend/src/pages/SmartCalendar.vue"], "+schedule conflict"
        )
        self.assertEqual(scope["tier_name"], "T2")
        self.assertFalse(scope["protected_activation"])
        result = decide_activation(
            event_name="workflow_run", deployable=True, classifier_available=True,
            machine_validated=True, machine_tier=scope["tier_name"], declared_risk="R2",
            declared_tier="T2", ci_success=True,
            rollback_evidence=True,
        )
        self.assertEqual(result["decision"], "auto")

    def test_bounded_read_only_sensitive_change_uses_guarded_t2(self):
        patch = """diff --git a/frontend/src/pages/BillingStatus.vue b/frontend/src/pages/BillingStatus.vue
+++ b/frontend/src/pages/BillingStatus.vue
@@ -10,1 +10,1 @@
-<span>{{ oldStatus }}</span>
+<span>{{ payment_status }}</span>
"""
        scope = classify_activation_scope(["frontend/src/pages/BillingStatus.vue"], patch)
        self.assertEqual(scope["tier_name"], "T2")
        self.assertEqual(scope["activation_class"], "guarded-sensitive")
        self.assertFalse(scope["protected_activation"])
        result = decide_activation(
            event_name="workflow_run", deployable=True, classifier_available=True,
            machine_validated=True, machine_tier="T2", declared_risk="R2",
            declared_tier="T2", ci_success=True, rollback_evidence=True,
        )
        self.assertEqual(result["decision"], "auto")

    def test_billing_effect_stays_founder_required(self):
        patch = """diff --git a/backend/app/Http/Controllers/BillingController.php b/backend/app/Http/Controllers/BillingController.php
+++ b/backend/app/Http/Controllers/BillingController.php
@@ -20,1 +20,1 @@
-return response()->json(['payment_status' => $status]);
+return response()->json(['payable_amount' => calculateCharge($course)]);
"""
        scope = classify_activation_scope(["backend/app/Http/Controllers/BillingController.php"], patch)
        self.assertEqual(scope["activation_class"], "founder-required")
        self.assertTrue(scope["protected_activation"])

    def test_uninspectable_sensitive_change_fails_closed(self):
        scope = classify_activation_scope(["frontend/src/pages/BillingStatus.vue"], "")
        self.assertEqual(scope["activation_class"], "founder-required")
        self.assertIn("not inspectable", " ".join(scope["reasons"]))

    def test_generated_history_cannot_raise_a_learning_records_change(self):
        patch = """diff --git a/frontend/src/pages/LearningRecordsPage.vue b/frontend/src/pages/LearningRecordsPage.vue
+++ b/frontend/src/pages/LearningRecordsPage.vue
@@ -10,1 +10,1 @@
-<span>{{ student }}</span>
+<span>{{ instructor }}</span>
diff --git a/frontend/src/lib/staffUpdates.generated.js b/frontend/src/lib/staffUpdates.generated.js
+++ b/frontend/src/lib/staffUpdates.generated.js
@@ -1,1 +1,1 @@
-const old = 'old';
+const historical = 'payment, auth, token, billing';
"""
        scope = classify_activation_scope(
            ["frontend/src/pages/LearningRecordsPage.vue", "frontend/src/lib/staffUpdates.generated.js"],
            patch,
        )
        self.assertEqual(scope["tier_name"], "T1")
        self.assertEqual(scope["activation_class"], "routine")

    def test_generated_release_history_cannot_raise_merge_classifier_tier(self):
        patch = """diff --git a/frontend/src/lib/sessionPlanningStatus.js b/frontend/src/lib/sessionPlanningStatus.js
+++ b/frontend/src/lib/sessionPlanningStatus.js
@@ -10,1 +10,1 @@
-message: 'old'
+message: 'actual scheduled sessions only'
diff --git a/frontend/src/lib/changelogDraft.generated.js b/frontend/src/lib/changelogDraft.generated.js
+++ b/frontend/src/lib/changelogDraft.generated.js
@@ -1,1 +1,1 @@
-const old = 'old';
+const historical = 'restore, payment, token';
"""
        scope = classify_scope(
            ["frontend/src/lib/sessionPlanningStatus.js", "frontend/src/lib/changelogDraft.generated.js"],
            patch,
        )
        self.assertEqual(scope["tier_name"], "T2")
        self.assertNotIn("restore", " ".join(scope["reasons"]))

    def test_merge_classifier_keeps_real_protected_operation_at_t3(self):
        patch = """diff --git a/frontend/src/pages/ParentPortal.vue b/frontend/src/pages/ParentPortal.vue
+++ b/frontend/src/pages/ParentPortal.vue
@@ -10,1 +10,1 @@
-return true;
+await auth();
"""
        scope = classify_scope(["frontend/src/pages/ParentPortal.vue"], patch)
        self.assertEqual(scope["tier_name"], "T3")
        self.assertIn("protected semantic marker: auth", " ".join(scope["reasons"]))

    def test_ui_copy_next_to_unchanged_payment_context_stays_t1(self):
        patch = """diff --git a/frontend/src/components/CourseEditForm.vue b/frontend/src/components/CourseEditForm.vue
+++ b/frontend/src/components/CourseEditForm.vue
@@ -10,2 +10,2 @@
-<label>繳費方式</label>
+<label>課程期間計算方式</label>
 <select v-model=\"form.payment_type\">
"""
        scope = classify_scope(["frontend/src/components/CourseEditForm.vue"], patch)
        self.assertEqual(scope["tier_name"], "T1")
        self.assertNotIn("payment", " ".join(scope["reasons"]))

    def test_replaced_unchanged_marker_line_does_not_escalate_ui_change(self):
        patch = """diff --git a/frontend/src/pages/StudentsList.vue b/frontend/src/pages/StudentsList.vue
+++ b/frontend/src/pages/StudentsList.vue
@@ -10,1 +10,1 @@
-<button @click=\"openIdentityModal\">跨分校身份</button>
+<AtButton @click=\"openIdentityModal\">跨分校身份</AtButton>
diff --git a/frontend/playwright.ui-foundation.config.js b/frontend/playwright.ui-foundation.config.js
+++ b/frontend/playwright.ui-foundation.config.js
@@ -1,1 +1,1 @@
-testMatch: /(?:attendance-clarity)\\.spec\\.js$/
+testMatch: /(?:attendance-clarity|students-list-clarity)\\.spec\\.js$/
"""
        scope = classify_activation_scope(
            ["frontend/src/pages/StudentsList.vue", "frontend/playwright.ui-foundation.config.js"],
            patch,
        )
        self.assertEqual(scope["tier_name"], "T1")
        self.assertNotIn("identity", " ".join(scope["reasons"]))
        self.assertNotIn("attendance", " ".join(scope["reasons"]))

    def test_actual_protected_marker_remains_after_net_diff_filtering(self):
        patch = """diff --git a/frontend/src/pages/ParentPortal.vue b/frontend/src/pages/ParentPortal.vue
+++ b/frontend/src/pages/ParentPortal.vue
@@ -10,1 +10,1 @@
-<button>Continue</button>
+<button @click=\"await logout()\">Continue</button>
"""
        scope = classify_activation_scope(["frontend/src/pages/ParentPortal.vue"], patch)
        self.assertEqual(scope["tier_name"], "T3")
        self.assertTrue(scope["protected_activation"])

    def test_real_billing_identity_and_permission_operations_stay_t3(self):
        cases = (
            (["backend/app/Http/Controllers/BillingController.php"], "+$invoice->TotalAmount = $amount;"),
            (["frontend/src/pages/ParentPortal.vue"], "+await auth();"),
            (["frontend/src/pages/DirectorDashboard.vue"], "+await authorizePermission();"),
        )
        for paths, patch in cases:
            with self.subTest(paths=paths):
                self.assertEqual(classify_scope(paths, patch)["tier_name"], "T3")

    def test_t2_write_path_and_security_path_keep_distinct_boundaries(self):
        routine = classify_activation_scope(
            ["backend/app/Services/ScheduleService.php"],
            "+$schedule = $this->schedule; $schedule->save();",
        )
        auth = classify_activation_scope(
            ["backend/app/Http/Controllers/AuthController.php"],
            "+return response()->json($user);",
        )
        self.assertEqual(routine["tier_name"], "T2")
        self.assertEqual(routine["activation_class"], "routine")
        self.assertEqual(auth["activation_class"], "founder-required")

    def test_css_logout_selector_does_not_trigger_authentication_boundary(self):
        patch = """diff --git a/frontend/src/pages/ParentPortal.vue b/frontend/src/pages/ParentPortal.vue
+++ b/frontend/src/pages/ParentPortal.vue
@@ -20,1 +20,5 @@
+.pp-btn-logout:focus-visible,
+.pp-chip:focus-visible {
+  outline: 3px solid var(--ds-focus-ring);
+}
"""
        scope = classify_activation_scope(["frontend/src/pages/ParentPortal.vue"], patch)
        self.assertEqual(scope["tier_name"], "T1")
        self.assertEqual(scope["activation_class"], "routine")
        self.assertFalse(scope["protected_activation"])

    def test_logout_operation_remains_an_authentication_boundary(self):
        patch = """diff --git a/frontend/src/pages/ParentPortal.vue b/frontend/src/pages/ParentPortal.vue
+++ b/frontend/src/pages/ParentPortal.vue
@@ -20,1 +20,1 @@
+await logout()
"""
        scope = classify_activation_scope(["frontend/src/pages/ParentPortal.vue"], patch)
        self.assertEqual(scope["tier_name"], "T3")
        self.assertTrue(scope["protected_activation"])

    def test_sensitive_blast_radius_is_founder_required(self):
        paths = [f"frontend/src/pages/BillingStatus{i}.vue" for i in range(4)]
        patch = "\n".join(
            f"diff --git a/{path} b/{path}\n+++ b/{path}\n@@ -1,1 +1,1 @@\n+<span>{{ status }}</span>"
            for path in paths
        )
        scope = classify_activation_scope(paths, patch)
        self.assertEqual(scope["activation_class"], "founder-required")
        self.assertIn("blast radius", " ".join(scope["reasons"]))

    def test_t3_remains_protected_even_with_complete_evidence(self):
        result = decide_activation(
            event_name="workflow_run", deployable=True, classifier_available=True,
            machine_validated=True, machine_tier="T3", declared_risk="R3",
            declared_tier="T3", ci_success=True,
            rollback_evidence=True,
        )
        self.assertEqual(result["decision"], "awaiting-activation")
        self.assertTrue(is_founder_approval_eligible(result))

    def test_production_side_effect_is_held_even_when_declared_t0_or_t1(self):
        for tier, risk in (("T0", "R0"), ("T1", "R1")):
            with self.subTest(tier=tier):
                result = decide_activation(
                    event_name="workflow_run", deployable=True, classifier_available=True,
                    machine_validated=True, machine_tier=tier,
                    declared_risk=risk, declared_tier=tier, protected_activation=True,
                )
                self.assertEqual(result["decision"], "awaiting-activation")

    def test_read_only_scheduler_does_not_block_reversible_runtime_activation(self):
        scope = classify_activation_scope(
            [
                ".github/workflows/autonomous-convergence.yml",
                "frontend/src/pages/AttendancePage.vue",
                "frontend/src/pages/SmartCalendar.vue",
                "frontend/src/pages/__tests__/AttendancePageAccessibility.test.js",
                "docs/agents/handoff-notes.md",
            ]
        )
        self.assertEqual(scope["tier_name"], "T1")
        self.assertFalse(scope["protected_activation"])
        result = decide_activation(
            event_name="workflow_run", deployable=True, classifier_available=True,
            machine_validated=True, machine_tier=scope["tier_name"],
            declared_risk="R1", declared_tier="T1",
            protected_activation=scope["protected_activation"],
        )
        self.assertEqual(result["decision"], "auto")

    def test_production_executor_and_sensitive_paths_remain_protected(self):
        self.assertTrue(is_production_activation_sensitive_path(".github/workflows/deploy.yml"))
        self.assertTrue(is_production_activation_sensitive_path("backend/database/migrations/2026_01_flag.php"))
        self.assertTrue(is_production_activation_sensitive_path("frontend/src/pages/BillingStatus.vue"))
        self.assertFalse(is_production_activation_sensitive_path(
            "frontend/src/components/__tests__/AuthoritativeMutationOwnership.test.js"
        ))
        self.assertFalse(is_production_activation_sensitive_path(".github/workflows/autonomous-convergence.yml"))
        scope = classify_activation_scope(
            [".github/workflows/deploy.yml", "frontend/src/pages/StudentsList.vue"]
        )
        self.assertEqual(scope["tier_name"], "T3")
        self.assertTrue(scope["protected_activation"])

    def test_missing_metadata_or_classifier_evidence_fails_closed(self):
        missing = decide_activation(
            event_name="workflow_run", deployable=True, classifier_available=True,
            machine_validated=True, machine_tier="T1",
        )
        unavailable = decide_activation(
            event_name="workflow_run", deployable=True, classifier_available=False,
            machine_validated=False,
        )
        self.assertEqual(missing["decision"], "awaiting-activation")
        self.assertEqual(unavailable["decision"], "awaiting-activation")

    def test_classifier_keeps_test_only_changes_out_of_production(self):
        self.assertFalse(is_deployable_path("backend/tests/Feature/AuthResponseContractTest.php"))
        self.assertFalse(is_deployable_path("frontend/src/pages/__tests__/BillingPage.test.js"))
        self.assertFalse(is_deployable_path("frontend/src/components/__tests__/Widget.test.js"))
        scope = classify_scope(
            ["backend/tests/Feature/AuthResponseContractTest.php"],
            "assert the auth response envelope",
        )
        self.assertEqual(scope["tier_name"], "T0")

    def test_runtime_marker_scan_ignores_test_and_governance_diffs(self):
        paths = [
            "frontend/src/pages/Badge.vue",
            "frontend/src/pages/__tests__/Badge.test.js",
            "docs/agents/notes.md",
        ]
        patch = """diff --git a/frontend/src/pages/Badge.vue b/frontend/src/pages/Badge.vue
+++ b/frontend/src/pages/Badge.vue
<span>Display only</span>
diff --git a/frontend/src/pages/__tests__/Badge.test.js b/frontend/src/pages/__tests__/Badge.test.js
+++ b/frontend/src/pages/__tests__/Badge.test.js
+it('does not change auth, payment, or permission behavior', () => {})
"""
        scope = classify_activation_scope(paths, patch)
        self.assertEqual(scope["tier_name"], "T1")

    def test_parent_smoke_application_runtime_paths_reuse_deployability_classifier(self):
        for path in (
            ".github/workflows/deploy.yml",
            "scripts/governance/autonomy_gate.py",
            "scripts/tests/test_deploy_activation_state.py",
            "frontend/e2e/parent-portal-production.spec.js",
        ):
            with self.subTest(path=path):
                self.assertFalse(is_application_runtime_path(path))
        for path in (
            "backend/app/Http/Controllers/ParentPortalController.php",
            "backend/database/migrations/2026_09_08_120000_add_is_test_to_campus_table.php",
            "frontend/src/pages/ParentPortal.vue",
            "frontend/package-lock.json",
        ):
            with self.subTest(path=path):
                self.assertTrue(is_application_runtime_path(path))

    def test_control_plane_only_changes_do_not_require_application_deploy(self):
        self.assertTrue(is_control_plane_path(".github/workflows/deploy.yml"))
        self.assertTrue(is_control_plane_path("scripts/governance/autonomy_gate.py"))
        self.assertTrue(is_control_plane_only_paths([
            ".github/workflows/deploy.yml",
            "scripts/governance/autonomy_gate.py",
            "docs/governance/RISK_BASED_MERGE_POLICY.md",
        ]))
        self.assertFalse(is_control_plane_only_paths([
            ".github/workflows/deploy.yml",
            "backend/app/Http/Controllers/HealthController.php",
        ]))

    def test_deploy_queue_uses_runtime_manifest_and_full_undeployed_range(self):
        workflow = read_deploy_workflow()
        self.assertIn("/deployment.json", workflow)
        self.assertIn("compare/{deployed}...{head}", workflow)
        self.assertIn("runtime_base_sha", workflow)
        self.assertIn("production deployment identity unavailable; classifier must fail closed", workflow)
        self.assertNotIn('base = parents[0]["sha"]', workflow)

    def test_superseded_ci_run_skips_before_founder_approval(self):
        workflow = read_deploy_workflow()
        resolve = workflow[workflow.index("  resolve-target:"):workflow.index("  detect-deployable:")]
        detect = workflow[workflow.index("  detect-deployable:"):workflow.index("  classify-activation:")]
        self.assertIn('if [[ "$EVENT_NAME" == "workflow_run" ]]; then', resolve)
        self.assertIn('echo "superseded=true" >> "$GITHUB_OUTPUT"', resolve)
        self.assertIn("superseded: ${{ steps.resolve.outputs.superseded }}", resolve)
        self.assertLess(resolve.index("superseded=true"), resolve.index('echo "target_sha=${TARGET_SHA}"'))
        self.assertIn("needs.resolve-target.outputs.superseded != 'true'", detect)

    def test_manual_activation_holds_unknown_runtime_identity(self):
        workflow = read_deploy_workflow()
        classify = workflow[workflow.index("  classify-activation:"):]
        pop_branch = classify.index('if [[ "$EVENT_NAME" == "workflow_dispatch" && "$PHASE" == "pop-bootstrap" ]]')
        manual_branch = classify.index('if [[ "$EVENT_NAME" == "workflow_dispatch" && "$PHASE" != "release-train" ]]; then')
        identity_guard = classify.index('if [[ ! "$RUNTIME_BASE_SHA" =~ ^[0-9a-f]{40}$ ]]')
        runtime_state_guard = classify.index('if [[ "$RUNTIME_STATE" != "normal-version-lag"')
        manual_mode = classify.index('echo "mode=manual"', runtime_state_guard)
        self.assertLess(pop_branch, identity_guard)
        self.assertLess(identity_guard, manual_branch)
        self.assertLess(manual_branch, runtime_state_guard)
        self.assertLess(runtime_state_guard, manual_mode)
        self.assertIn("normal-version-lag", classify)
        self.assertIn("read-only manifest evidence must be valid before manual activation", classify)

    def test_classifier_holds_protected_paths_and_semantics(self):
        cases = [
            ([".github/workflows/deploy.yml"], "", "T3"),
            (["backend/database/migrations/2026_01_add_flag.php"], "", "T3"),
            (["backend/app/Http/Controllers/StudentsController.php"], "payment status", "T3"),
            (["frontend/src/pages/SmartCalendar.vue"], "schedule conflict", "T2"),
            (["frontend/src/components/Badge.vue"], "display only", "T1"),
        ]
        for paths, patch, expected in cases:
            with self.subTest(paths=paths):
                self.assertEqual(classify_scope(paths, patch)["tier_name"], expected)

    def test_declaration_is_validated_against_machine_minimum(self):
        risk, tier = parse_declaration("**Risk-Class:** R1\n**Autonomy-Tier:** T1")
        self.assertEqual((risk, tier), (1, 1))
        self.assertEqual(effective_tier(1, risk, tier), (1, None))
        self.assertEqual(effective_tier(3, risk, tier)[0], None)

    def test_rollback_evidence_rejects_template_placeholder(self):
        self.assertFalse(has_rollback_evidence("**Rollback:** <!-- revert SHA / prior deploy -->"))
        self.assertFalse(has_rollback_evidence("**Rollback:** n/a"))
        self.assertTrue(has_rollback_evidence("**Rollback:** revert commit abc123 and rerun deploy"))

    
    def test_blocked_understated_migration_provenance_is_founder_eligible(self):
        """Migration understatement must hold auto-deploy but open Founder Environment."""
        records = [{
            "number": 2978,
            "merged_at": "2026-09-16T11:00:00Z",
            "paths": [
                "backend/database/migrations/2026_09_16_190000_create_truefit_lesson_preps_table.php",
                "backend/app/Http/Controllers/TrueFitController.php",
            ],
            "patch": "+Schema::create",
            "patch_complete": True,
            "declared_risk": 2,
            "declared_tier": 2,
            "provenance_state": "merged",
        }]
        provenance = classify_activation_provenance(records)
        self.assertTrue(provenance["blocked"])
        self.assertTrue(provenance["protected_activation"])
        self.assertEqual(provenance["tier_name"], "T3")
        self.assertTrue(
            is_founder_approval_eligible(
                {
                    "decision": "awaiting-activation",
                    "effective_tier": provenance["tier_name"],
                    "reason": provenance["reason"],
                },
                protected_activation=bool(provenance.get("protected_activation")),
            )
        )


    def test_understated_and_mismatched_declarations_fail_closed(self):
        understated = decide_activation(
            event_name="workflow_run", deployable=True, classifier_available=True,
            machine_validated=True, machine_tier="T2", declared_risk="R1",
            declared_tier="T1",
        )
        mismatched = decide_activation(
            event_name="workflow_run", deployable=True, classifier_available=True,
            machine_validated=True, machine_tier="T1", declared_risk="R2",
            declared_tier="T1",
        )
        self.assertEqual(understated["decision"], "awaiting-activation")
        self.assertEqual(mismatched["decision"], "awaiting-activation")

    def test_manual_wrong_sha_and_non_current_main_sha_are_rejected(self):
        current = "a" * 40
        self.assertEqual(
            decide_manual_activation(
                workflow_ref="refs/heads/main", target_sha="b" * 40,
                current_main_sha=current, ci_success=True, founder_gate_reached=True,
            )["decision"],
            "rejected",
        )
        self.assertEqual(
            decide_manual_activation(
                workflow_ref="refs/heads/main", target_sha="not-a-sha",
                current_main_sha=current, ci_success=True, founder_gate_reached=True,
            )["decision"],
            "rejected",
        )

    def test_release_train_target_stays_valid_while_main_contains_it(self):
        main, approved = "a" * 40, "b" * 40
        ok = decide_manual_activation(
            workflow_ref="refs/heads/main", target_sha=approved, current_main_sha=main,
            ci_success=True, founder_gate_reached=True, release_train=True, target_in_main=True,
        )
        self.assertEqual(ok["decision"], "activation-gate-reached")
        gone = decide_manual_activation(
            workflow_ref="refs/heads/main", target_sha=approved, current_main_sha=main,
            ci_success=True, founder_gate_reached=True, release_train=True, target_in_main=False,
        )
        self.assertEqual(gone["decision"], "rejected")
        self.assertIn("no longer contained in main", gone["reason"])
        # Without the train flag the exact-main rule is unchanged, even if main contains the target.
        exact = decide_manual_activation(
            workflow_ref="refs/heads/main", target_sha=approved, current_main_sha=main,
            ci_success=True, founder_gate_reached=True, target_in_main=True,
        )
        self.assertEqual(exact["decision"], "rejected")

    def test_release_train_still_requires_ci_and_founder_gate(self):
        main = "a" * 40
        no_ci = decide_manual_activation(
            workflow_ref="refs/heads/main", target_sha=main, current_main_sha=main,
            ci_success=False, founder_gate_reached=True, release_train=True, target_in_main=True,
        )
        self.assertEqual(no_ci["decision"], "rejected")
        waiting = decide_manual_activation(
            workflow_ref="refs/heads/main", target_sha=main, current_main_sha=main,
            ci_success=True, founder_gate_reached=False, release_train=True, target_in_main=True,
        )
        self.assertEqual(waiting["decision"], "awaiting-founder-approval")

    def test_release_train_events_use_the_same_founder_environment_gate(self):
        for event_name, phase in (("schedule", "application-deploy"), ("workflow_dispatch", "release-train")):
            with self.subTest(event_name=event_name):
                self.assertTrue(environment_protection_is_valid(
                    event_name=event_name, phase=phase,
                    required_reviewers_configured=True, prevent_self_review=False,
                ))
                self.assertFalse(environment_protection_is_valid(
                    event_name=event_name, phase=phase,
                    required_reviewers_configured=False, prevent_self_review=False,
                ))
        self.assertFalse(environment_protection_is_valid(
            event_name="schedule", phase="pop-bootstrap",
            required_reviewers_configured=True, prevent_self_review=False,
        ))

    def test_manual_non_main_workflow_ref_is_rejected(self):
        current = "a" * 40
        result = decide_manual_activation(
            workflow_ref="refs/tags/release", target_sha=current,
            current_main_sha=current, ci_success=True, founder_gate_reached=True,
        )
        self.assertEqual(result["decision"], "rejected")

    def test_valid_founder_path_reaches_gate_but_does_not_bypass_it(self):
        current = "a" * 40
        result = decide_manual_activation(
            workflow_ref="refs/heads/main", target_sha=current,
            current_main_sha=current, ci_success=True, founder_gate_reached=True,
        )
        self.assertEqual(result["decision"], "activation-gate-reached")
        self.assertNotEqual(result["decision"], "auto")

    def test_verified_deployed_ancestor_is_normal_version_lag_and_retryable(self):
        production = "a" * 40
        target = "b" * 40
        result = classify_production_runtime(
            production_sha=production,
            target_sha=target,
            comparison_status="ahead",
            provenance_sha=production,
            manifest_source="github-actions:deploy.yml",
        )
        self.assertEqual(result["state"], "normal-version-lag")
        self.assertTrue(result["retry_allowed"])

    def test_unexpected_third_sha_is_blocked(self):
        production = "a" * 40
        target = "b" * 40
        result = classify_production_runtime(
            production_sha=production,
            target_sha=target,
            comparison_status="diverged",
            provenance_sha=production,
            manifest_source="github-actions:deploy.yml",
        )
        self.assertEqual(result["state"], "unexpected-production-sha")
        self.assertFalse(result["retry_allowed"])

    def test_unknown_provenance_and_invalid_evidence_are_blocked(self):
        production = "a" * 40
        target = "b" * 40
        unknown_provenance = classify_production_runtime(
            production_sha=production,
            target_sha=target,
            comparison_status="ahead",
            provenance_sha=None,
            manifest_source="github-actions:deploy.yml",
        )
        invalid_manifest = classify_production_runtime(
            production_sha=production,
            target_sha=target,
            comparison_status="ahead",
            provenance_sha=production,
            manifest_source="manual",
        )
        self.assertEqual(unknown_provenance["state"], "provenance-unknown")
        self.assertEqual(invalid_manifest["state"], "provenance-unknown")
        self.assertFalse(unknown_provenance["retry_allowed"])
        self.assertFalse(invalid_manifest["retry_allowed"])

    def test_same_sha_provenance_recheck_accepts_only_delayed_exact_success(self):
        expected = "a" * 40
        responses = iter([None, None, expected])
        sleeps = []
        result = wait_for_exact_successful_provenance(
            lookup=lambda _sha: next(responses), expected_sha=expected,
            sleep_fn=sleeps.append,
        )
        self.assertEqual(result, expected)
        self.assertEqual(sleeps, [10, 10])

    def test_same_sha_provenance_recheck_times_out_and_rejects_wrong_or_missing_sha(self):
        expected = "a" * 40
        sleeps = []
        self.assertIsNone(wait_for_exact_successful_provenance(
            lookup=lambda _sha: "b" * 40, expected_sha=expected,
            sleep_fn=sleeps.append,
        ))
        self.assertEqual(sleeps, [10, 10, 10, 10, 10, 10])
        self.assertIsNone(wait_for_exact_successful_provenance(
            lookup=lambda _sha: None, expected_sha=expected,
            sleep_fn=lambda _seconds: None,
        ))

    def test_static_environment_requires_founder_reviewer_and_allows_self_review(self):
        for event_name, phase in (
            ("workflow_run", "application-deploy"),
            ("repository_dispatch", "application-deploy"),
            ("workflow_dispatch", "application-deploy"),
            ("workflow_dispatch", "pop-bootstrap"),
            ("workflow_dispatch", "parent-portal-smoke"),
        ):
            with self.subTest(event_name=event_name, phase=phase):
                self.assertTrue(environment_protection_is_valid(
                    event_name=event_name, phase=phase,
                    required_reviewers_configured=True, prevent_self_review=False,
                ))
        self.assertFalse(environment_protection_is_valid(
            event_name="workflow_dispatch", phase="application-deploy",
            required_reviewers_configured=False, prevent_self_review=False,
        ))
        self.assertFalse(environment_protection_is_valid(
            event_name="workflow_dispatch", phase="application-deploy",
            required_reviewers_configured=True, prevent_self_review=True,
        ))
        for event_name, phase in (
            ("workflow_run", "parent-portal-smoke"),
            ("workflow_dispatch", "unknown-phase"),
        ):
            with self.subTest(event_name=event_name, phase=phase):
                self.assertFalse(environment_protection_is_valid(
                    event_name=event_name, phase=phase,
                    required_reviewers_configured=True, prevent_self_review=False,
                ))

    def test_environment_logs_match_self_review_policy(self):
        workflow = read_deploy_workflow()
        self.assertIn("review boundary verified: required reviewer, self-review allowed", workflow)
        self.assertNotIn("review boundary verified: required reviewer, prevent self-review", workflow)


class DeployActivationWorkflowContractTest(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        cls.workflow = read_deploy_workflow()

    def test_release_train_schedule_and_dispatch_are_wired(self):
        # Founder 2026-10-14 (batch approvals, 1-2 trains a day): windows at 12:17 and 18:17
        # Asia/Taipei = 04:17 and 10:17 UTC, off minute zero.
        crons = re.findall(r"^    - cron: '([^']+)'$", self.workflow, re.M)
        self.assertEqual(crons, ["17 4 * * *", "17 10 * * *"])
        self.assertIn("「好，照你建議做 go」", self.workflow)
        self.assertIn("「批次核准：一天集中 1–2 班」", self.workflow)
        # The kick's window list is the same set of times as the crons.
        windows = re.search(r'TRAIN_WINDOWS_UTC: "([^"]+)"', self.workflow).group(1).split()
        self.assertEqual(
            windows, [f"{int(c.split()[1]):02d}:{int(c.split()[0]):02d}" for c in crons]
        )
        # A schedule run never deploys by itself; only the dispatched train resolves a target.
        resolve_if = self.workflow[self.workflow.index("  resolve-target:\n"):].split("\n")[3]
        self.assertTrue(resolve_if.lstrip().startswith("if:"), resolve_if)
        self.assertNotIn("schedule", resolve_if)
        self.assertIn('if [[ "$EVENT_NAME" == "workflow_dispatch" && "$PHASE" == "release-train" ]]; then', self.workflow)
        self.assertIn("run-name: ${{ inputs.phase == 'release-train' && 'Release train' || 'Deploy to Pi' }}", self.workflow)
        # A run stands down for another run awaiting approval, except a stale train (#3992).
        self.assertIn("another deploy run is already waiting for approval; standing down", self.workflow)
        self.assertIn("- release-train", self.workflow)
        self.assertIn('release-train) EXPECTED="RELEASE_TRAIN" ;;', self.workflow)
        self.assertIn("release_train: ${{ steps.resolve.outputs.release_train }}", self.workflow)
        # Every gate that used to demand exact main accepts a train target only while main contains it.
        self.assertEqual(self.workflow.count('/compare/${TARGET_SHA}...${MAIN_SHA}'), 2)
        self.assertIn('git merge-base --is-ancestor "$TARGET_SHA" "$REMOTE_MAIN_SHA"', self.workflow)
        # Never downgrade: production must be in the approved train target's history.
        self.assertIn('git merge-base --is-ancestor "$PREV_COMMIT" "$TARGET_SHA"', self.workflow)
        # The approver sees the exact target and the merged changes before approving.
        self.assertIn("Release train: approving exactly", self.workflow)
        self.assertIn("state=queued-for-release-train", self.workflow)
        # Trains offer only the main tip, never an older commit, and never change flags.
        self.assertIn('TIP="$RUN_HEAD_SHA"', self.workflow)
        self.assertIn("RUN_HEAD_SHA: ${{ github.sha }}", self.workflow)
        self.assertIn("A release train never changes feature flags", self.workflow)
        # A dispatched train is classified like a scheduled one (no manual shortcut).
        self.assertIn('classify_event = "schedule" if os.environ.get("PHASE") == "release-train"', self.workflow)
        self.assertIn("target_in_main=os.environ.get(\"IN_MAIN\") in {\"ahead\", \"identical\"}", self.workflow)

    def test_release_train_reads_successful_main_ci_from_the_exact_sha_listing(self):
        out, log, _ = self._resolve("workflow_dispatch", "")
        self.assertEqual(out.get("target_sha"), self.TIP)
        self.assertEqual(out.get("release_train"), "true")
        self.assertIn(f"ci.yml/runs?branch=main&head_sha={self.TIP}&per_page=100\n", log)

    def test_exact_main_ci_checks_filter_completion_locally(self):
        queries = re.findall(r'actions/workflows/ci\.yml/runs\?branch=main&head_sha=[^"\n]+', self.workflow)
        self.assertTrue(queries)
        for query in queries:
            with self.subTest(query=query):
                self.assertNotIn("status=", query)

    def _kick_job(self):
        start = self.workflow.index("  release-train-kick:\n")
        return self.workflow[start:self.workflow.index("  production-activation:\n")]

    def test_release_train_kick_dispatches_once_per_window_without_touching_the_gate(self):
        job = self._kick_job()
        job_if = job.split("\n")[3]
        self.assertTrue(job_if.lstrip().startswith("if:"), job_if)
        # The schedule run kicks; a merge run kicks only when its range waits for a train.
        # A train (workflow_dispatch) never kicks, so there is no dispatch loop.
        self.assertIn("github.event_name == 'schedule' || ((github.event_name == 'workflow_run' || github.event_name == 'repository_dispatch')", job_if)
        self.assertNotIn("'workflow_dispatch'", job_if)
        self.assertIn("needs.resolve-target.outputs.release_train != 'true'", job_if)
        self.assertIn("needs.release-state.result == 'success' && needs.classify-activation.outputs.mode == 'awaiting-activation'", job_if)
        self.assertNotIn("superseded", job_if)
        # It dispatches an ordinary train on main with the train's own confirmation phrase.
        dispatch = job.index("/dispatches")
        self.assertIn("-f ref=main -f 'inputs[phase]=release-train' -f 'inputs[confirm]=RELEASE_TRAIN'", job)
        # Debounce before dispatch: a queued/running train or any run waiting for approval.
        # Server-side status filters, so an old waiting run beyond the newest 100 is still seen.
        for q in ('"status=waiting"', '"event=workflow_dispatch&status=queued"', '"event=workflow_dispatch&status=in_progress"',
                  '"event=workflow_dispatch&status=requested"', '"event=workflow_dispatch&status=pending"'):
            self.assertIn(q, job)
        self.assertIn('runs?${q}&per_page=100', job)
        # Only trains count as queued/running; any waiting run counts. A smoke or manual deploy
        # dispatch must not make the window's kick stand down (nothing re-kicks after it ends).
        # #3992: a train still waiting from before this window is stale and does not count.
        self.assertIn('select(.id != ${RUN_ID} and ((.status == \\"waiting\\" and (.display_title != \\"Release train\\" or .created_at >= \\"${SINCE}\\")) or (.status != \\"waiting\\" and .display_title == \\"Release train\\")))] | length', job)
        self.assertIn('select(.status != \\"completed\\" and .display_title == \\"Release train\\" and .created_at >= \\"${SINCE}\\")] | length', job)
        self.assertIn("PENDING=$((PENDING + n))", job)
        self.assertLess(job.index('if [[ "$PENDING" -ge 1 ]]'), dispatch)
        # One train per window: a train since the window that reached approval or deploy used it.
        # Tip-ahead supplemental: compare served head...tip; stand down only if identical/behind.
        self.assertIn("created=%3E%3D${SINCE}", job)
        self.assertIn('select(.display_title == "Release train")', job)
        self.assertIn('(.name == "Founder production approval (same run)" or .name == "Deploy to Production") and .conclusion != "skipped"', job)
        self.assertIn('commits/main', job)
        self.assertIn("/compare/${head}...${TIP}", job)
        self.assertIn('"identical" || "$CMP" == "behind"', job)
        self.assertIn("supplemental dispatch", job)
        self.assertLess(job.index('if [[ "$USED" -ge 1 ]]'), dispatch)
        for name in ("Founder production approval (same run)", "Deploy to Production"):
            self.assertIn(f"    name: {name}\n", self.workflow)
        self.assertIn("group: alltrue-release-train-kick", job)
        # Only dispatch is a write. The kick has no protected environment of its own.
        self.assertIn("permissions:\n      actions: write", job)
        self.assertIn("contents: read", job)
        self.assertIn("deployments: read", job)
        self.assertNotRegex(job, r"(?m)^\s+environment:")
        self.assertEqual(re.findall(r'(?m)^\s*gh api -X .*$', job), [
            '          gh api -X POST "/repos/${REPO}/actions/workflows/deploy.yml/dispatches" \\',
        ])
        for forbidden in ("contents: write", "deployments: write", "secrets."):
            self.assertNotIn(forbidden, job)

    def test_release_train_kick_picks_the_latest_passed_window(self):
        job = self._kick_job()
        script = textwrap.dedent(job.split("        run: |\n", 1)[1])
        window = script[script.index("NOW="):script.index("# Debounce")]
        cases = {
            "2026-10-14T03:00:00Z": "2026-10-13T10:17:00Z",
            "2026-10-14T04:17:00Z": "2026-10-14T04:17:00Z",
            "2026-10-14T09:59:00Z": "2026-10-14T04:17:00Z",
            "2026-10-14T23:00:00Z": "2026-10-14T10:17:00Z",
        }
        for now, expected in cases.items():
            with self.subTest(now=now):
                fake_date = textwrap.dedent(f"""
                    date() {{
                      case "$*" in
                        "-u +%s") command date -u -d "{now}" +%s ;;
                        "-u +%F") command date -u -d "{now}" +%F ;;
                        "-u -d yesterday +%F") command date -u -d "{now} -1 day" +%F ;;
                        *) command date "$@" ;;
                      esac
                    }}
                """)
                out = subprocess.run(
                    ["bash", "-c", "set -euo pipefail\nTRAIN_WINDOWS_UTC='04:17 10:17'\n"
                     + fake_date + window + 'echo "$SINCE"'],
                    capture_output=True, text=True, check=True,
                )
                self.assertEqual(out.stdout.strip(), expected)

    # #3992: run the real resolve / kick shell against a fake `gh` (jq does the --jq filters).
    TIP, OLD = "a" * 40, "b" * 40
    ROUTED_GH = textwrap.dedent("""
        import json, os, re, subprocess, sys
        method, jq, url, args = "GET", None, None, sys.argv[2:]
        while args:
            arg = args.pop(0)
            if arg == "-X":
                method = args.pop(0)
            elif arg == "--jq":
                jq = args.pop(0)
            elif arg.startswith("/"):
                url = arg
        with open(os.environ["FAKE_GH_LOG"], "a") as log:
            log.write(f"{method} {url}\\n")
        if method != "GET":
            sys.exit(0)
        for pattern, body in json.loads(os.environ["FAKE_GH_ROUTES"]):
            if re.search(pattern, url):
                text = json.dumps(body)
                sys.exit(subprocess.run(["jq", "-r", jq], input=text, text=True).returncode if jq else print(text))
        sys.exit(f"unrouted {url}")
    """)

    def _run_fake_gh(self, script, routes, env):
        with tempfile.TemporaryDirectory() as tmp:
            bindir = Path(tmp)
            (bindir / "gh").write_text(f"#!{sys.executable}\n{self.ROUTED_GH}")
            (bindir / "sleep").write_text("#!/bin/sh\nexit 0\n")
            for name in ("gh", "sleep"):
                (bindir / name).chmod(0o755)
            (bindir / "out").write_text("")
            (bindir / "log").write_text("")
            proc = subprocess.run(
                ["bash", "-c", "set -euo pipefail\n" + script], capture_output=True, text=True,
                env={**os.environ, **env, "PATH": f"{tmp}:{os.environ['PATH']}", "GITHUB_OUTPUT": f"{tmp}/out",
                     "FAKE_GH_LOG": f"{tmp}/log", "FAKE_GH_ROUTES": json.dumps(routes), "REPO": "o/r"},
            )
            self.assertEqual(proc.returncode, 0, proc.stdout + proc.stderr)
            out = dict(line.split("=", 1) for line in (bindir / "out").read_text().splitlines())
            return out, (bindir / "log").read_text(), proc.stdout

    def _resolve(self, event, trigger_sha, waiting=(), tip_ci=True, own_runs=(), trigger_event="push"):
        script = self._step_script("Validate target SHA and CI evidence")
        green = [{"name": "CI — PHPUnit Tests", "conclusion": "success", "event": "push", "status": "completed",
                  "updated_at": "2026-10-28T19:00:00Z"}] if tip_ci else []
        routes = [
            # The exact-SHA list returns the completed run even when a status query does not.
            [rf"ci\.yml/runs\?branch=main&head_sha={self.TIP}&status=", {"workflow_runs": []}],
            [rf"ci\.yml/runs\?branch=main&head_sha={self.TIP}&per_page", {"workflow_runs": green}],
            [r"deploy\.yml/runs\?status=waiting", {"workflow_runs": list(waiting)}],
            [rf"deploy\.yml/runs\?event=workflow_run&head_sha={self.TIP}", {"workflow_runs": list(own_runs)}],
            [rf"/compare/{self.OLD}\.\.\.{self.TIP}$", {"status": "ahead"}],
            [rf"/compare/{self.TIP}\.\.\.{self.TIP}$", {"status": "identical"}],
            [r"/commits/[0-9a-f]{40}$", {}],
        ]
        env = {"EVENT_NAME": event, "PHASE": "release-train" if event == "workflow_dispatch" else "",
               "RUN_HEAD_SHA": self.TIP, "RUN_ID": "100", "WORKFLOW_REF": "refs/heads/main",
               "TARGET_SHA_INPUT": trigger_sha, "TRIGGER_EVENT": trigger_event, **dict.fromkeys(("FLAG_ADMISSIONS", "FLAG_CALENDAR", "FLAG_MANAGER", "FLAG_POP_INAPP"), "")}
        return self._run_fake_gh(script, routes, env)

    def test_merge_run_deploys_its_own_head_while_main_contains_it(self):
        # Its own CI: no exact-main lookup, the executor gates use train semantics.
        out, log, _ = self._resolve("workflow_run", self.TIP)
        self.assertEqual((out["target_sha"], out["may_trail_main"], out["release_train"]), (self.TIP, "true", "false"))
        self.assertNotIn("superseded", out)
        self.assertNotIn("git/ref/heads/main", log)
        # A late CI for a commit main had left: wait for the run head's CI and deploy the head.
        out, log, _ = self._resolve("workflow_run", self.OLD, own_runs=[{"id": 50, "created_at": "2026-10-28T18:40:00Z"}])
        self.assertEqual((out["target_sha"], out["may_trail_main"]), (self.TIP, "true"))
        self.assertNotIn("POST", log)
        # The run the head's own green CI started takes it; the head without green CI waits for a later run.
        for kwargs in ({"own_runs": [{"id": 200, "created_at": "2026-10-28T19:00:05Z"}]}, {"tip_ci": False},
                       {"trigger_event": "pull_request"}):
            with self.subTest(**kwargs):
                out, _, _ = self._resolve("workflow_run", self.OLD, **kwargs)
                self.assertEqual(out.get("superseded"), "true")
                self.assertNotIn("target_sha", out)

    def test_release_train_cancels_only_a_stale_waiting_train(self):
        stale = {"id": 7, "head_sha": self.OLD, "display_title": "Release train"}
        out, log, stdout = self._resolve("workflow_dispatch", "", waiting=[stale])
        self.assertEqual((out["target_sha"], out["release_train"], out["may_trail_main"]), (self.TIP, "true", "true"))
        self.assertIn("POST /repos/o/r/actions/runs/7/cancel\n", log)
        self.assertIn("cancelled run 7", stdout)
        # Never approves, never touches environments.
        self.assertEqual([line for line in log.splitlines() if line.startswith("POST")], ["POST /repos/o/r/actions/runs/7/cancel"])
        for waiting in ([{"id": 8, "head_sha": self.TIP, "display_title": "Release train"}],
                        [{"id": 9, "head_sha": self.OLD, "display_title": "Deploy to Pi"}],
                        [stale, {"id": 9, "head_sha": self.OLD, "display_title": "Deploy to Pi"}]):
            with self.subTest(waiting=waiting):
                out, log, _ = self._resolve("workflow_dispatch", "", waiting=waiting)
                self.assertEqual(out.get("superseded"), "true")
                self.assertNotIn("POST", log)
        # No green tip: stand down before looking at (or cancelling) anything.
        out, log, _ = self._resolve("workflow_dispatch", "", waiting=[stale], tip_ci=False)
        self.assertEqual(out.get("superseded"), "true")
        self.assertNotIn("POST", log)
        job = self.workflow[self.workflow.index("  resolve-target:\n"):self.workflow.index("  detect-deployable:\n")]
        self.assertIn("permissions:\n      contents: read\n      actions: write", job)
        for forbidden in ("environment", "pending_deployments", "reviews", "contents: write"):
            self.assertNotIn(forbidden, job)

    def test_executor_gates_take_train_semantics_from_may_trail_main(self):
        gate = self.workflow[self.workflow.index("      - name: Final exact-main gate before production executor"):]
        self.assertIn("RELEASE_TRAIN: ${{ needs.resolve-target.outputs.may_trail_main }}", gate[:400])
        self.assertIn("may_trail_main: ${{ steps.resolve.outputs.may_trail_main }}", self.workflow)
        # Approval routing still keys on release_train only: a merge run never opens the Founder gate.
        for job in ("  production-activation:\n", "  production-auto:\n", "  deploy:\n", "  release-train-kick:\n"):
            job_if = self.workflow[self.workflow.index(job):].split("\n")[3]
            self.assertNotIn("may_trail_main", job_if)

    def test_release_train_kick_ignores_a_train_waiting_from_an_earlier_window(self):
        script = self._step_script("Dispatch the window's release train unless one already ran")
        script = script[script.index("PENDING=0"):script.index('if [[ "$PENDING" -ge 1 ]]')] + 'echo "PENDING=$PENDING"'
        cases = [("Release train", "2026-10-28T13:14:43Z", "0"), ("Release train", "2026-10-28T10:17:00Z", "1"),
                 ("Deploy to Pi", "2026-10-28T09:00:00Z", "1")]
        for title, created, expected in cases:
            with self.subTest(title=title, created=created):
                routes = [[r"status=waiting", {"workflow_runs": [{"id": 7, "status": "waiting", "display_title": title, "created_at": created}]}],
                          [r"status=", {"workflow_runs": []}]]
                # The window SINCE is 10:17 that day, so the 13:14 train is current; move SINCE past it.
                since = "2026-10-29T04:17:00Z" if created.startswith("2026-10-28T13") else "2026-10-28T10:17:00Z"
                _, _, stdout = self._run_fake_gh(script, routes, {"RUN_ID": "100", "SINCE": since})
                self.assertIn(f"PENDING={expected}", stdout)

    def test_release_train_kick_ignores_only_a_proven_stale_queued_approval(self):
        script = self._step_script("Dispatch the window's release train unless one already ran")
        script = script[script.index("PENDING=0"):script.index('if [[ "$PENDING" -ge 1 ]]')] + 'echo "PENDING=$PENDING"'
        created = "2026-12-07T16:58:47Z"
        window = "2026-12-08T04:17:00Z"
        job_url = "https://github.com/o/r/actions/runs/7/job/42"
        train = {"id": 7, "status": "queued", "display_title": "Release train",
                 "head_branch": "main", "head_sha": self.OLD, "created_at": created}
        approval = {"id": 42, "name": "Founder production approval (same run)", "status": "queued",
                    "conclusion": None, "runner_id": None, "steps": [], "html_url": job_url}
        deployment = {"id": 9, "ref": "main", "sha": self.OLD, "environment": "production-activation"}
        waiting = {"state": "waiting", "log_url": job_url, "creator": {"login": "github-actions[bot]"}}
        for name, run, jobs, reviews, statuses, expect_pending in (
            ("stale", train, [approval], [], [waiting], 0),
            ("current", {**train, "created_at": window}, [approval], [], [waiting], 1),
            ("invalid date", {**train, "created_at": ""}, [approval], [], [waiting], 1),
            ("runner assigned", train, [{**approval, "runner_id": 8}], [], [waiting], 1),
            ("deploy active", train, [approval, {"name": "Deploy to Production", "status": "in_progress"}],
             [], [waiting], 1),
            ("approved", train, [approval], [{"state": "approved"}], [waiting], 1),
            ("other deployment", train, [approval], [], [{**waiting, "log_url": job_url + "0"}], 1),
            ("other creator", train, [approval], [], [{**waiting, "creator": {"login": "octocat"}}], 1),
            ("statuses unreadable", train, [approval], [], None, 1),
        ):
            with self.subTest(name=name):
                routes = [
                    [r"status=queued", {"workflow_runs": [run]}],
                    [r"status=", {"workflow_runs": []}],
                    [r"runs/7/jobs\?", {"total_count": len(jobs), "jobs": jobs}],
                    [r"runs/7/approvals$", reviews],
                    [r"runs/7/pending_deployments$", []],
                    [r"deployments\?", [deployment]],
                    [r"/commits/main$", {"sha": self.TIP}],
                    [rf"/compare/{self.OLD}\.\.\.{self.TIP}$", {"status": "ahead"}],
                ]
                if statuses is not None:
                    routes.append([r"deployments/9/statuses\?", statuses])
                _, log, stdout = self._run_fake_gh(
                    script, routes, {"RUN_ID": "100", "SINCE": window, "GITHUB_SERVER_URL": "https://github.com"},
                )
                self.assertIn(f"PENDING={expect_pending}", stdout)
                self.assertNotIn("POST", log)
        # Each remaining piece of evidence, when it disagrees, keeps the run counted.
        for name, run, override in (
            ("approvable", train, {r"runs/7/pending_deployments$": [{"environment": {"name": "production-activation"}}]}),
            ("main not ahead", train, {rf"/compare/{self.OLD}\.\.\.{self.TIP}$": {"status": "identical"}}),
            ("main behind", train, {rf"/compare/{self.OLD}\.\.\.{self.TIP}$": {"status": "behind"}}),
            ("two deployments", train, {r"deployments\?": [deployment, {**deployment, "id": 10}]}),
            ("more jobs than listed", train, {r"runs/7/jobs\?": {"total_count": 2, "jobs": [approval]}}),
            ("other branch", {**train, "head_branch": "other"}, {}),
        ):
            with self.subTest(name=name):
                routes = [
                    [r"status=queued", {"workflow_runs": [run]}],
                    [r"status=", {"workflow_runs": []}],
                    [r"runs/7/jobs\?", {"total_count": 1, "jobs": [approval]}],
                    [r"runs/7/approvals$", []],
                    [r"runs/7/pending_deployments$", []],
                    [r"deployments\?", [deployment]],
                    [r"/commits/main$", {"sha": self.TIP}],
                    [rf"/compare/{self.OLD}\.\.\.{self.TIP}$", {"status": "ahead"}],
                    [r"deployments/9/statuses\?", [waiting]],
                ]
                routes = [[pattern, override.get(pattern, body)] for pattern, body in routes]
                _, log, stdout = self._run_fake_gh(
                    script, routes, {"RUN_ID": "100", "SINCE": window, "GITHUB_SERVER_URL": "https://github.com"},
                )
                self.assertIn("PENDING=1", stdout)
                self.assertNotIn("POST", log)

    def test_release_train_wait_counts_only_this_windows_runs(self):
        script = self._step_script("Dispatch the window's release train unless one already ran")
        self.assertIn('.display_title == \\"Release train\\" and .created_at >= \\"${SINCE}\\")] | length', script)

    def test_existing_ci_completion_trigger_is_preserved(self):
        self.assertIn('workflows: ["CI — PHPUnit Tests"]', self.workflow)
        self.assertIn("types: [completed]", self.workflow)
        self.assertIn("branches: [main]", self.workflow)

    def test_calendar_course_acceptance_listens_for_deploy_run_identities(self):
        """#4207: couple acceptance workflow_run names to deploy.yml identities.

        deploy.yml keeps workflow name "Deploy to Pi" and sets run-name to
        "Release train" for phase=release-train. Successful Release train runs
        (e.g. 38905001544, 39241462999) did not start calendar-course-acceptance
        while merge "Deploy to Pi" runs did. Docs say workflow_run.workflows
        matches the workflow file name; observed API run.name follows run-name.
        Listing both identities (and locking them here) prevents a silent
        rename disconnect. Does not change acceptance assertions or gates.
        """
        name_line = re.search(r"^name:\s*(.+)$", self.workflow, re.M)
        self.assertIsNotNone(name_line)
        self.assertEqual(name_line.group(1).strip().strip("'\""), "Deploy to Pi")
        self.assertIn(
            "run-name: ${{ inputs.phase == 'release-train' && 'Release train' || 'Deploy to Pi' }}",
            self.workflow,
        )
        # Every production-deploy listener must list both identities (release-publish too, or trains never publish).
        for listener in ("calendar-course-acceptance.yml", "release-publish.yml"):
            text = (WORKFLOW.parent / listener).read_text(encoding="utf-8")
            wr_start = text.index("\n  workflow_run:")
            wr_block = text[wr_start : text.index("\npermissions:", wr_start)]
            for identity in ("Deploy to Pi", "Release train"):
                self.assertRegex(
                    wr_block,
                    rf"(?m)^(?:\s+-\s+{re.escape(identity)}\s*$|\s+workflows:.*['\"]{re.escape(identity)}['\"])",
                    msg=f"{listener} workflow_run must list {identity!r}",
                )

    def test_calendar_course_acceptance_checks_actual_deploy_before_auth_setup(self):
        workflow = (WORKFLOW.parent / "calendar-course-acceptance.yml").read_text(encoding="utf-8")
        evidence, acceptance = workflow.split("\n  deployment_evidence:\n", 1)[1].split("\n  acceptance:\n", 1)
        self.assertIn("github.event_name == 'workflow_run' && github.event.workflow_run.conclusion == 'success'", evidence)
        self.assertIn("RUN_ATTEMPT: ${{ github.event.workflow_run.run_attempt }}", evidence)
        self.assertIn("      actions: read\n", evidence)
        self.assertNotIn("environment:", evidence)
        self.assertNotIn("secrets.", evidence)
        self.assertIn("    needs: deployment_evidence\n", acceptance)
        gate = next(line for line in acceptance.splitlines() if line.startswith("    if:"))
        self.assertIn("!cancelled() && (github.event_name == 'workflow_dispatch' ||", gate)
        self.assertIn("needs.deployment_evidence.result == 'success' && needs.deployment_evidence.outputs.deployed == 'true'", gate)
        self.assertIn("    environment: production-ssh\n", acceptance)

        # Run the workflow's real shell with a local, credential-free fixture for GitHub's attempt API.
        probe = textwrap.dedent(evidence.split("\n        run: |\n", 1)[1])
        stub = textwrap.dedent('''\
            gh() {
              if [[ "$#" != 2 || "$1" != 'api' ||
                    "$2" != '/repos/owner/project/actions/runs/42/attempts/2/jobs?per_page=100' ]]; then
                echo 'Unexpected deployment evidence request.' >&2
                return 71
              fi
              if [[ "$FIXTURE" == 'api-failure' ]]; then return 72; fi
              printf '%s\\n' "$FIXTURE"
            }
            sleeps=0
            sleep() {
              [[ "$*" == 30 ]] || return 73
              sleeps=$((sleeps + 1))
              if [[ -n "${FINAL_FIXTURE:-}" ]]; then FIXTURE="$FINAL_FIXTURE"; fi
            }
            trap 'echo "Evidence waits: $sleeps" >&2' EXIT
        ''')
        deploy_step = dict(name="Deploy", status="completed", conclusion="success")
        actual = dict(name="Deploy to Production", status="completed", conclusion="success", steps=[deploy_step])
        skipped = dict(actual, conclusion="skipped", steps=[])
        scenarios = [
            ("actual deployment", [actual], 1, "true"),
            ("stand-down wrapper", [skipped], 1, "false"),
            ("no deploy job in this attempt", [], 0, "false"),
            ("different successful job", [dict(actual, name="Release state")], 1, "false"),
            ("executor skipped", [dict(actual, steps=[dict(deploy_step, conclusion="skipped")])], 1, "false"),
            ("duplicate deploy jobs", [actual, skipped], 2, None),
            ("incomplete API listing", [actual], 2, None),
            ("jobs object", {"unexpected": actual}, 1, None),
            ("non-final job", [dict(actual, status="in_progress")], 1, None),
            ("missing deploy job conclusion", [dict(actual, conclusion=None)], 1, None),
            ("missing deploy step", [dict(actual, steps=[])], 1, None),
            ("different successful step", [dict(actual, steps=[dict(deploy_step, name="Prepare")])], 1, None),
            ("non-final deploy step", [dict(actual, steps=[dict(deploy_step, status="in_progress")])], 1, None),
            ("missing deploy step conclusion", [dict(actual, steps=[dict(deploy_step, conclusion=None)])], 1, None),
            ("duplicate deploy steps", [dict(actual, steps=[deploy_step, deploy_step])], 1, None),
            ("steps object", [dict(actual, steps={"unexpected": deploy_step})], 1, None),
        ]
        with tempfile.TemporaryDirectory() as folder:
            output = Path(folder) / "github-output"
            env = {
                "PATH": os.environ["PATH"], "REPO": "owner/project", "RUN_ID": "42", "RUN_ATTEMPT": "2",
                "WORKFLOW_PATH": ".github/workflows/deploy.yml", "GITHUB_OUTPUT": str(output),
            }
            for label, jobs, total, expected in scenarios:
                with self.subTest(label=label):
                    output.write_text("")
                    result = subprocess.run(["bash", "-c", stub + probe], env={
                        **env, "FIXTURE": json.dumps({"jobs": jobs, "total_count": total}),
                    }, capture_output=True, text=True, check=False)
                    self.assertEqual(expected is not None, result.returncode == 0, result.stderr)
                    self.assertIn("Evidence waits: 0\n", result.stderr)
                    self.assertEqual(f"deployed={expected}\n" if expected is not None else "", output.read_text())
            valid_response = json.dumps({"jobs": [actual], "total_count": 1})
            pending = dict(actual, steps=[dict(deploy_step, status="in_progress", conclusion=None)])
            pending_response = json.dumps({"jobs": [pending], "total_count": 1})
            no_deployment = dict(actual, steps=[dict(deploy_step, conclusion="skipped")])
            for final_fixture, expected, waits in (
                (valid_response, "true", 1),
                (json.dumps({"jobs": [no_deployment], "total_count": 1}), "false", 1),
                ("", None, 20),
            ):
                with self.subTest(expected=expected, waits=waits):
                    output.write_text("")
                    result = subprocess.run(["bash", "-c", stub + probe], env={
                        **env, "FIXTURE": pending_response, "FINAL_FIXTURE": final_fixture,
                    }, capture_output=True, text=True, check=False)
                    self.assertEqual(expected is not None, result.returncode == 0, result.stderr)
                    self.assertIn(f"Evidence waits: {waits}\n", result.stderr)
                    self.assertEqual(f"deployed={expected}\n" if expected is not None else "", output.read_text())
            for extra, error in (
                ({"FIXTURE": "api-failure"}, 72),
                ({"WORKFLOW_PATH": ".github/workflows/other.yml"}, 1),
                ({"RUN_ID": ""}, 1),
                ({"RUN_ATTEMPT": "0"}, 1),
            ):
                with self.subTest(extra=extra):
                    output.write_text("")
                    result = subprocess.run(["bash", "-c", stub + probe], env={**env, "FIXTURE": valid_response, **extra},
                                            capture_output=True, text=True, check=False)
                    self.assertEqual(error, result.returncode, result.stderr)
                    self.assertEqual("", output.read_text())

    def test_manual_activation_is_existing_workflow_dispatch_and_environment_gate(self):
        self.assertIn("repository_dispatch:", self.workflow)
        self.assertIn("autonomous-production-deploy", self.workflow)
        self.assertIn("github.event.client_payload.target_sha", self.workflow)
        self.assertIn("- application-deploy", self.workflow)
        self.assertIn("- pop-bootstrap", self.workflow)
        self.assertIn("campus_id:", self.workflow)
        self.assertIn("BOOTSTRAP_POP_MACHINE:<target_sha>:CAMPUS:<campus_id>", self.workflow)
        self.assertIn("target_sha:", self.workflow)
        self.assertIn("ACTIVATE_PRODUCTION:<target_sha>", self.workflow)
        self.assertIn("environment:", self.workflow)
        self.assertIn("name: production-activation", self.workflow)
        self.assertIn("Checkout target revision for gate policy", self.workflow)
        self.assertIn("production environment protection is not configured", self.workflow)
        self.assertIn("required_reviewers_configured", self.workflow)
        self.assertIn("protected activation events require the Founder required-reviewer gate", self.workflow)
        self.assertIn("environment_protection_is_valid", self.workflow)
        self.assertIn('EVENT_NAME: ${{ github.event_name }}', self.workflow)
        self.assertIn('PHASE: ${{ inputs.phase }}', self.workflow)

    def test_all_activation_events_share_one_static_environment_gate(self):
        gate_start = self.workflow.index("  production-activation:\n")
        deploy_start = self.workflow.index("  deploy:\n")
        gate = self.workflow[gate_start:deploy_start]
        for event_name in ("repository_dispatch", "workflow_dispatch", "schedule"):
            with self.subTest(event_name=event_name):
                self.assertIn(f"github.event_name == '{event_name}'", gate)
        # Release train: neither a merge's own CI nor the bot-merge follow-up opens a
        # Founder approval; only a train (classifier-approved) or an explicit manual phase.
        gate_if = gate.split("\n")[3]
        self.assertTrue(gate_if.lstrip().startswith("if:"), gate_if)
        self.assertNotIn("workflow_run", gate_if)
        self.assertNotIn("repository_dispatch", gate_if)
        self.assertIn("(needs.classify-activation.outputs.mode == 'awaiting-activation' && needs.classify-activation.outputs.approval_eligible == 'true')", gate_if)
        self.assertIn("inputs.phase != 'release-train'", gate_if)
        # Founder 1A: a train reaches the Founder gate only without verified GO evidence.
        self.assertIn("needs.resolve-target.outputs.release_train == 'true' && ((needs.classify-activation.outputs.mode == 'auto' && needs.classify-activation.outputs.go_evidence != 'verified') ||", gate_if)
        deploy_if = self.workflow[self.workflow.index("  deploy:\n"):].split("\n")[3]
        self.assertIn("(needs.classify-activation.outputs.mode == 'auto' && needs.resolve-target.outputs.release_train != 'true')", deploy_if)
        self.assertIn("(needs.classify-activation.outputs.mode == 'auto' && needs.resolve-target.outputs.release_train == 'true')", deploy_if)
        self.assertEqual(gate.count("environment:\n      name: production-activation"), 1)
        self.assertIn("required_reviewers_configured", gate)
        self.assertIn("prevent_self_review", gate)
        self.assertIn("environment.get(\"can_admins_bypass\") is not False", gate)
        self.assertIn('names != ["main"]', gate)

    def test_only_t3_reaches_founder_environment(self):
        self.assertIn("is_founder_approval_eligible", self.workflow)
        self.assertIn('protected_activation=bool(provenance.get("protected_activation"))', self.workflow)
        self.assertNotIn('decision["effective_tier"] in {"T2", "T3"}', self.workflow)

    def test_control_plane_merge_is_verified_without_application_deploy(self):
        self.assertIn("is_control_plane_only_paths", self.workflow)
        self.assertIn('"$RUNTIME_STATE" == "control-plane-only"', self.workflow)
        self.assertIn('mode=control-plane-verified', self.workflow)
        self.assertIn("state=control-plane-verified", self.workflow)
        self.assertIn("no application runtime deployment required", self.workflow)

    def test_validated_t2_does_not_reference_founder_environment(self):
        self.assertIn("rollback_evidence", self.workflow)
        self.assertIn("ci_success=True", self.workflow)
        self.assertNotIn("has_independent_review", self.workflow)
        self.assertNotIn("has_trusted_verifier_evidence", self.workflow)
        self.assertNotIn("/pulls/{pr_number}/reviews", self.workflow)
        self.assertIn("/check-runs?per_page=100", self.workflow)
        self.assertIn("is_founder_approval_eligible", self.workflow)
        self.assertIn("if provenance.get(\"blocked\"):", self.workflow)
        self.assertIn("protected_activation=bool(provenance.get(\"protected_activation\"))", self.workflow)
        # blocked provenance must not emit without computing approval_eligible
        blocked_idx = self.workflow.index("if provenance.get(\"blocked\"):")
        emit_idx = self.workflow.index("emit(", blocked_idx)
        self.assertLess(blocked_idx, emit_idx)
        self.assertIn("approval_eligible", self.workflow[blocked_idx:emit_idx+200])

        self.assertIn("bool(provenance.get(\"protected_activation\"))", self.workflow)

    def test_manual_workflow_revision_is_canonical_main(self):
        self.assertIn('WORKFLOW_REF: ${{ github.ref }}', self.workflow)
        self.assertIn('"$WORKFLOW_REF" != "refs/heads/main"', self.workflow)
        self.assertIn("Manual application activation must be dispatched from refs/heads/main", self.workflow)

    def test_classifier_is_authoritative_and_fail_closed_when_missing(self):
        self.assertIn("scripts/governance/autonomy_gate.py", self.workflow)
        self.assertIn("authoritative classifier unavailable; fail closed", self.workflow)
        self.assertIn("classify_activation_scope", self.workflow)
        self.assertIn("comparison.get(\"commits\")", self.workflow)
        self.assertIn("is_deployable_path(path)", self.workflow)
        self.assertIn("is_production_activation_sensitive_path(path)", self.workflow)
        self.assertIn("read-only GitHub API metadata", self.workflow)
        self.assertIn("decide_activation", self.workflow)
        self.assertIn("parse_declaration", self.workflow)
        self.assertIn("effective_tier", self.workflow)
        self.assertIn("classify_activation_provenance", self.workflow)
        self.assertNotIn("re.search(r\"(?m)^\\*\\*Risk-Class", self.workflow)

    def test_preexisting_reconciliation_is_explicit_and_message_is_only_a_locator(self):
        self.assertIn("reconcile_preexisting_pr_provenance", self.workflow)
        self.assertIn('recovered.append(reconciliation["record"])', self.workflow)
        self.assertIn("referenced_prs", self.workflow)
        self.assertIn("Commit-message PR references are only candidate locators", (ROOT / "scripts" / "governance" / "autonomy_gate.py").read_text(encoding="utf-8"))
        self.assertIn("active_main_required_status_checks", self.workflow)
        self.assertIn('"required_status_checks"', self.workflow)
        self.assertIn('"author_association"', (ROOT / "scripts" / "governance" / "autonomy_gate.py").read_text(encoding="utf-8"))

    def test_message_issue_reference_404_is_skipped_not_fatal(self):
        """run 38408201108: '(#3908) (#3939)' cited an issue; /pulls/3908 404 must not abort the classifier."""
        block = self.workflow[self.workflow.index("for pr_number in referenced_prs:"):]
        block = block[:block.index("reconcile_preexisting_pr_provenance(")]
        self.assertIn('if "HTTP 404" in str(error):', block)
        self.assertIn("continue", block[block.index('if "HTTP 404"'):block.index("raise")])
        self.assertIn("raise", block)  # any other API failure still fails closed

    def test_message_reference_to_the_merged_pr_of_this_commit_is_provenance(self):
        """run 38466259165: /commits/dfcde48/pulls was empty for #3939's own squash commit; only an exact merge_commit_sha match counts."""
        block = self.workflow[self.workflow.index("for pr_number in referenced_prs:"):]
        block = block[:block.index("                  for candidate in candidates:")]
        self.assertIn('candidate_pr.get("merge_commit_sha") == commit_sha', block)
        self.assertIn('candidate_pr.get("merged_at")', block)
        self.assertLess(block.index("merged_matches.append("), block.index("reconcile_preexisting_pr_provenance("))
        self.assertIn("if not recovered and len(merged_matches) == 1:", block)
        # A message that yields both kinds (merged PR + reconciled closed PR) is ambiguous: fail closed (#4023 review).
        self.assertIn("if len(recovered) == 1 and not merged_matches:", block)
        self.assertIn("candidates = merged_matches", block)
        self.assertIn("provenance_complete = False", block[block.index("candidates = merged_matches"):])

    def test_classifier_gh_api_rejects_empty_or_invalid_json(self):
        """GOV-ACTIVATE-CLASSIFIER-JSON-EOF: empty/truncated gh bodies must fail closed with path context."""
        lookup = self.workflow[self.workflow.index("          def gh_api(path, *extra):"):]
        lookup = lookup[:lookup.index("          def pages(value):")]
        self.assertIn("from scripts.governance.gh_api_retry import gh_api_json", lookup)
        self.assertIn("return gh_api_json(path, *extra)", lookup)
        self.assertNotIn("subprocess.check_output", lookup)
        helper = (ROOT / "scripts" / "governance" / "gh_api_retry.py").read_text(encoding="utf-8")
        self.assertIn("capture_output=True", helper)
        self.assertIn("gh api empty JSON body", helper)
        self.assertIn("gh api invalid JSON", helper)
        self.assertIn("json.JSONDecodeError", helper)
        self.assertNotIn("subprocess.check_output", helper)

    def test_classifier_exception_emits_awaiting_activation_with_exception_class(self):
        except_block = self.workflow[self.workflow.index("          except Exception as exc:"):]
        except_block = except_block[:except_block.index("          PY")]
        self.assertIn('emit(', except_block)
        self.assertIn('"awaiting-activation"', except_block)
        self.assertIn("activation policy evaluation failed; fail closed", except_block)
        self.assertIn("type(exc).__name__", except_block)
        # Must not flip approval_eligible true on generic parse failure
        self.assertNotIn("approval_eligible=True", except_block)

    def test_release_state_treats_empty_mode_as_fail_closed_blocked(self):
        release = self.workflow[self.workflow.index("  release-state:"):]
        release = release[:release.index("  production-activation:")]
        self.assertIn('""|*', release)
        self.assertIn("Classify produced empty or unknown release mode; fail closed", release)
        self.assertIn("No production SSH, migration, frontend build, or data mutation was executed", release)

        attribution = self.workflow[self.workflow.index("              for commit in comparison.get(\"commits\") or []:"):]
        attribution = attribution[:attribution.index("              if not provenance_complete or not attributed:")]
        self.assertIn('commit_detail = gh_api(f"/repos/{repo}/commits/{commit_sha}")', attribution)
        self.assertIn('actual_files = commit_detail.get("files")', attribution)
        self.assertIn('landed_effects.append({', attribution)
        self.assertIn('attributed.extend(aggregate_landed_pr_effects(landed_effects))', attribution)
        self.assertNotIn('pr_pages = gh_api', attribution)

    def test_ruleset_branch_condition_is_verified_from_detail_response(self):
        lookup = self.workflow[self.workflow.index("          def active_main_required_status_checks(repo):"):]
        list_lookup = lookup[:lookup.index("              detail = gh_api")]
        detail_lookup = lookup[lookup.index("              detail = gh_api"):]
        self.assertIn('and ruleset.get("id")', list_lookup)
        self.assertNotIn('ruleset.get("conditions")', list_lookup)
        self.assertIn('detail.get("conditions", {}).get("ref_name", {})', detail_lookup)
        self.assertIn('"~DEFAULT_BRANCH"', detail_lookup)
        self.assertIn('raise ValueError("active main-protection default-branch evidence is unavailable or invalid")', detail_lookup)

    def test_state_machine_has_fail_closed_modes(self):
        policy = (ROOT / "scripts" / "governance" / "autonomy_gate.py").read_text(encoding="utf-8")
        for mode in ("no-op", "manual", "auto", "awaiting-activation"):
            self.assertIn(f'"decision": "{mode}"', policy)
        self.assertIn("No production SSH, migration, frontend build, or data mutation was executed", self.workflow)

    def test_deploy_job_requires_auto_or_successful_manual_gate(self):
        self.assertIn("needs: [resolve-target, detect-deployable, classify-activation, production-activation, production-auto]", self.workflow)
        self.assertIn("needs.classify-activation.outputs.mode == 'auto'", self.workflow)
        self.assertIn("needs.production-activation.result == 'success'", self.workflow)
        self.assertIn('TARGET_SHA="${{ needs.resolve-target.outputs.target_sha }}"', self.workflow)

    def test_protected_deploy_has_no_production_side_effect_before_same_run_approval(self):
        gate_start = self.workflow.index("  production-activation:\n")
        deploy_start = self.workflow.index("  deploy:\n")
        gate = self.workflow[gate_start:deploy_start]
        deploy = self.workflow[deploy_start:]
        self.assertIn("environment:\n      name: production-activation", gate)
        self.assertIn("needs.production-activation.result == 'success'", deploy)
        self.assertIn("mode == 'awaiting-activation'", deploy)
        self.assertLess(deploy.index("needs.production-activation.result == 'success'"), deploy.index("- name: Setup SSH"))

    def test_protected_activation_queue_cancels_stale_waiting_targets(self):
        gate_start = self.workflow.index("  production-activation:\n")
        deploy_start = self.workflow.index("  deploy:\n")
        gate = self.workflow[gate_start:deploy_start]
        self.assertIn("concurrency:\n      group: alltrue-production-activation-gate", gate)
        self.assertIn("cancel-in-progress: true", gate)
        self.assertIn("newer exact-main target supersedes an older approval request", gate)
        # The gate remains an environment-protected reviewer boundary; queue
        # coalescing must not turn it into an auto-approval path.
        self.assertIn("environment:\n      name: production-activation", gate)
        self.assertNotIn("approved", gate.split("concurrency:", 1)[1].split("environment:", 1)[0])

    def test_production_executor_has_bounded_runner_and_ssh_keepalive(self):
        deploy_start = self.workflow.index("  deploy:\n")
        parent_smoke_start = self.workflow.index("  parent-portal-smoke:\n")
        deploy = self.workflow[deploy_start:parent_smoke_start]
        self.assertIn("timeout-minutes: 80", deploy)  # deploy + verify + 20-min post-deploy watch
        for option in (
            "-o BatchMode=yes",
            "-o ConnectTimeout=20",
            "-o ServerAliveInterval=15",
            "-o ServerAliveCountMax=4",
            "-o IdentitiesOnly=yes",
        ):
            with self.subTest(option=option):
                self.assertIn(option, deploy)

    def test_pop_bootstrap_is_a_protected_host_local_executor(self):
        self.assertIn("  pop-bootstrap:", self.workflow)
        self.assertIn("name: Bootstrap POP machine on Pi", self.workflow)
        self.assertIn("inputs.phase == 'pop-bootstrap'", self.workflow)
        self.assertIn("group: alltrue-production-side-effects-v2", self.workflow)
        self.assertIn("php artisan pop:bootstrap-machine", self.workflow)
        self.assertIn("--confirm=POP_BOOTSTRAP_MACHINE", self.workflow)
        self.assertIn("existing POP machine identity verified", self.workflow)
        self.assertIn("never regenerate or overwrite it", self.workflow)
        self.assertIn("-H 'Accept: application/json'", self.workflow)
        self.assertIn("Authenticated POP submit boundary expected HTTP 422", self.workflow)
        self.assertIn("neither its content nor the request body is emitted", self.workflow)
        self.assertIn("[[ \"$(stat -c '%a' \"$KEY_FILE\")\" == \"600\" ]]", self.workflow)
        self.assertIn("if: ${{ always() && inputs.phase != 'pop-bootstrap'", self.workflow)

    def test_staged_principal_rotation_requires_a_green_contract_test(self):
        # #4160: the rotation job writes production credentials, so it must not run
        # in parallel with, or after a failure of, the transformer/preflight contract.
        rotation_start = self.workflow.index("  staged_principal_rotation:")
        header = self.workflow[rotation_start:self.workflow.index("    steps:", rotation_start)]
        self.assertRegex(header, r"(?m)^    needs: contract-test$")
        self.assertRegex(header, r"(?m)^    if: needs\.contract-test\.result == 'success' && ")
        self.assertNotIn("always()", header)
        contract = self.workflow[self.workflow.index("  contract-test:"):self.workflow.index("  resolve-target:")]
        self.assertNotIn("\n    if:", contract)
        self.assertIn("python3 scripts/tests/test_principal_rotation_grant_replay.py", contract)

    def test_production_concurrency_is_scoped_to_side_effecting_jobs(self):
        top_level = self.workflow.split("permissions:", 1)[0]
        self.assertNotIn("concurrency:", top_level)
        deploy_start = self.workflow.index("  deploy:\n")
        rotation_start = self.workflow.index("  staged_principal_rotation:")
        deploy_job = self.workflow[deploy_start:rotation_start]
        rotation_job = self.workflow[rotation_start:]
        for job in (deploy_job, rotation_job):
            self.assertIn("group: alltrue-production-side-effects-v2", job)
            self.assertIn("cancel-in-progress: false", job)

    def test_all_guarded_production_side_effects_share_rotated_queue_namespace(self):
        for filename in (
            "deploy.yml",
            "1387-db-password-rotation.yml",
        ):
            workflow = (WORKFLOW.parent / filename).read_text(encoding="utf-8")
            self.assertIn("group: alltrue-production-side-effects-v2", workflow)
            self.assertNotIn("group: production-deploy", workflow)
            self.assertIn("cancel-in-progress: false", workflow)

    def test_every_shared_production_lock_queues_instead_of_replacing_pending_runs(self):
        # Default `queue: single` cancels an already-pending run when another workflow joins the
        # shared group; every member must opt into the same FIFO queue (GitHub: up to 100 pending).
        block = re.compile(r"^(\s*)group: alltrue-production-side-effects-v2\n((?:\1\S.*\n)*)", re.M)
        members = 0
        for path in sorted(WORKFLOW.parent.glob("*.y*ml")):
            for match in block.finditer(path.read_text(encoding="utf-8")):
                members += 1
                keys = match.group(2)
                with self.subTest(workflow=path.name):
                    self.assertIn(match.group(1) + "cancel-in-progress: false\n", keys)
                    self.assertIn(match.group(1) + "queue: max\n", keys)
        self.assertGreaterEqual(members, 2)
        lint = (ROOT / "scripts" / "ci" / "actionlint.sh").read_text(encoding="utf-8")
        self.assertIn("'-ignore' 'unexpected key \"queue\" for \"concurrency\" section'", lint)

    def test_test_only_changes_are_not_deployable(self):
        self.assertIn("is_deployable_path", self.workflow)
        classifier = (ROOT / "scripts" / "governance" / "autonomy_gate.py").read_text(encoding="utf-8")
        self.assertIn('"backend/tests/**"', classifier)
        self.assertIn('"scripts/ci/**"', classifier)

    def test_manual_target_requires_current_main_and_successful_ci(self):
        self.assertIn("Manual activation must target the current main SHA", self.workflow)
        self.assertIn("actions/workflows/ci.yml/runs?branch=main&head_sha=", self.workflow)
        self.assertIn('run.get("name") == "CI — PHPUnit Tests"', self.workflow)
        self.assertIn('run.get("conclusion") == "success"', self.workflow)
        self.assertIn("Final exact-main gate before production executor", self.workflow)
        self.assertIn("REMOTE_MAIN_SHA=$(git rev-parse refs/remotes/origin/main)", self.workflow)

    def test_runtime_gate_distinguishes_version_lag_from_unexpected_drift(self):
        self.assertIn("runtime_state", self.workflow)
        self.assertIn("classify_production_runtime", self.workflow)
        self.assertIn("normal-version-lag", self.workflow)
        self.assertIn("Deploy to Production", self.workflow)
        self.assertIn("actions/runs/", self.workflow)
        self.assertIn("/jobs?per_page=100", self.workflow)
        policy = (ROOT / "scripts" / "governance" / "autonomy_gate.py").read_text(encoding="utf-8")
        self.assertIn("unexpected-production-sha", policy)
        self.assertIn("provenance-unknown", policy)
        self.assertIn("is_application_runtime_path", policy)
        self.assertIn("expected_deployed_application_sha", self.workflow)
        self.assertIn("parent-portal-safe", self.workflow)
        self.assertIn("application-runtime-delta", self.workflow)
        self.assertIn("deployed == head", self.workflow)
        self.assertIn("attempts=7", self.workflow)
        self.assertIn("interval_seconds=10", self.workflow)

    def test_admissions_flag_requires_explicit_manual_mode_and_preserves_auto_value(self):
        self.assertIn("admissions_funnel_v1:", self.workflow)
        self.assertIn("default: unchanged", self.workflow)
        self.assertIn('ADMISSIONS_FLAG_MODE="${{ inputs.admissions_funnel_v1 }}"', self.workflow)
        self.assertIn('apply_bool_feature_flag "$ADMISSIONS_FLAG_MODE" ADMISSIONS_FUNNEL_V1', self.workflow)
        self.assertIn("ADMISSIONS_FUNNEL_V1", self.workflow)
        self.assertIn("VITE_ADMISSIONS_FUNNEL_V1", self.workflow)
        self.assertIn("ADMISSIONS_FLAG_CHANGED=0", self.workflow)
        self.assertIn("admissions flag restored during rollback", self.workflow)
        self.assertIn('[ "$ADMISSIONS_FLAG_CHANGED" -eq 1 ]', self.workflow)
        self.assertIn("ADMISSIONS_FUNNEL_V1: ${{ inputs.admissions_funnel_v1 }}", self.workflow)


    def test_course_session_calendar_flag_requires_explicit_manual_mode_and_preserves_auto_value(self):
        self.assertIn("course_session_calendar_v1:", self.workflow)
        self.assertIn('CALENDAR_FLAG_MODE="${{ inputs.course_session_calendar_v1 }}"', self.workflow)
        self.assertIn('apply_bool_feature_flag "$CALENDAR_FLAG_MODE" COURSE_SESSION_CALENDAR_V1', self.workflow)
        self.assertIn("COURSE_SESSION_CALENDAR_V1=", self.workflow)
        self.assertIn("VITE_COURSE_SESSION_CALENDAR_V1", self.workflow)
        self.assertIn("CALENDAR_FLAG_CHANGED=0", self.workflow)
        self.assertIn("course session calendar flag restored during rollback", self.workflow)
        self.assertIn('[ "$CALENDAR_FLAG_CHANGED" -eq 1 ]', self.workflow)
        self.assertIn("explicit Founder feature-flag activation on current tip", self.workflow)
        self.assertIn("COURSE_SESSION_CALENDAR_V1: ${{ inputs.course_session_calendar_v1 }}", self.workflow)
        self.assertIn("Does not authorize Phase 1b/2/3", self.workflow)


    def test_course_manager_flag_requires_explicit_manual_mode_and_preserves_auto_value(self):
        self.assertIn("course_manager_v1:", self.workflow)
        self.assertIn('MANAGER_FLAG_MODE="${{ inputs.course_manager_v1 }}"', self.workflow)
        self.assertIn('apply_bool_feature_flag "$MANAGER_FLAG_MODE" COURSE_MANAGER_V1', self.workflow)
        self.assertIn("COURSE_MANAGER_V1=", self.workflow)
        self.assertIn("VITE_COURSE_MANAGER_V1", self.workflow)
        self.assertIn("MANAGER_FLAG_CHANGED=0", self.workflow)
        self.assertIn("course manager flag restored during rollback", self.workflow)
        self.assertIn('[ "$MANAGER_FLAG_CHANGED" -eq 1 ]', self.workflow)
        self.assertIn("COURSE_MANAGER_V1: ${{ inputs.course_manager_v1 }}", self.workflow)
        self.assertIn("Does not authorize Phase 1b/2/3", self.workflow)


    def test_pop_inapp_standing_policy_flag_requires_explicit_manual_mode_and_preserves_auto_value(self):
        self.assertIn("pop_inapp_standing_policy:", self.workflow)
        self.assertIn('STANDING_POLICY_FLAG_MODE="${{ inputs.pop_inapp_standing_policy }}"', self.workflow)
        self.assertIn('apply_bool_feature_flag "$STANDING_POLICY_FLAG_MODE" POP_INAPP_STANDING_POLICY ""', self.workflow)
        self.assertIn("STANDING_POLICY_FLAG_CHANGED=0", self.workflow)
        self.assertIn("POP in-app standing policy flag restored during rollback", self.workflow)
        self.assertIn('restore_bool_feature_flag POP_INAPP_STANDING_POLICY= "${STANDING_POLICY_FLAG_CHANGED:-0}"', self.workflow)
        self.assertIn("POP_INAPP_STANDING_POLICY: ${{ inputs.pop_inapp_standing_policy }}", self.workflow)
        self.assertIn('"$FLAG_MANAGER" "$FLAG_POP_INAPP"; do', self.workflow)
        self.assertIn("ADR-POP-015: the Founder turns it on only after the dry-run phase", self.workflow)
        # The key written is the one backend/config/pop_inapp.php reads.
        config = (ROOT / "backend" / "config" / "pop_inapp.php").read_text(encoding="utf-8")
        key = re.search(r"'standing_policy_enabled' => \(bool\) env\('([A-Z0-9_]+)', false\)", config).group(1)
        self.assertIn(f"apply_bool_feature_flag \"$STANDING_POLICY_FLAG_MODE\" {key} \"\"", self.workflow)
        # Backend only: no Vite key, and a change does not force a frontend rebuild.
        self.assertNotIn(f"VITE_{key}", self.workflow)
        rebuild = next(line for line in self.workflow.splitlines() if 'if [ "$FRONTEND_CHANGED" -gt 0 ]' in line)
        self.assertNotIn("STANDING_POLICY", rebuild)

    def test_pop_inapp_standing_policy_modes_write_backend_env_and_rollback_restores_it(self):
        # Run the committed flag function, call line and rollback against a sandbox .env.
        sys.path.insert(0, str(REMOTE_RENDERER.parent))
        try:
            import render_pi_remote_deploy as renderer
        finally:
            sys.path.pop(0)
        harness = textwrap.dedent(r"""
            set -u
            PREV_COMMIT=old; FRONTEND_CHANGED=0; PDV=/tmp/pdv
            ADMISSIONS_FLAG_CHANGED=0; CALENDAR_FLAG_CHANGED=0; MANAGER_FLAG_CHANGED=0
            cd() { :; }; git() { :; }; composer() { :; }; write_deployment_manifest() { :; }; php() { :; }
            rebuild_laravel_caches() { :; }
            grep() { if [ "$1" = '^DEPLOY_SECRET=' ]; then echo s; else command grep "$@"; fi; }
            curl() { printf '{"status":"ok","opcache_cleared":true}'; }
            python3() { if [ "$2" = /tmp/pdv ]; then return 0; fi; command python3 "$@"; }
        """)
        cases = (
            ("on", "A=1\n", "A=1\n\nPOP_INAPP_STANDING_POLICY=true\n"),
            ("on", "A=1\nPOP_INAPP_STANDING_POLICY=0\n", "A=1\nPOP_INAPP_STANDING_POLICY=true\n"),
            ("off", "A=1\nPOP_INAPP_STANDING_POLICY=true\n", "A=1\nPOP_INAPP_STANDING_POLICY=false\n"),
            ("unchanged", "A=1\nPOP_INAPP_STANDING_POLICY=1\n", "A=1\nPOP_INAPP_STANDING_POLICY=1\n"),
            ("", "A=1\n", "A=1\n"),  # workflow_run / repository_dispatch: no input
        )
        for mode, before, applied in cases:
            rendered = renderer.render(REMOTE_DEPLOY.read_text(encoding="utf-8"),
                                       {"DEPLOY_POP_INAPP_STANDING_POLICY": mode})
            lines = rendered.splitlines()
            state = "\n".join(line for line in lines if line.startswith("STANDING_POLICY_FLAG_"))
            call = next(line for line in lines if line.startswith('apply_bool_feature_flag "$STANDING_POLICY_FLAG_MODE"'))
            apply = "apply_bool_feature_flag() {" + rendered.split("apply_bool_feature_flag() {", 1)[1].split("\n}\n", 1)[0]
            rollback = "refresh_web_workers() {" + rendered.split("refresh_web_workers() {", 1)[1].split("abort_deploy() {", 1)[0]
            with tempfile.TemporaryDirectory() as tmp:
                backend, frontend, snapshot = Path(tmp) / "backend.env", Path(tmp) / "frontend.env", Path(tmp) / "applied"
                backend.write_text(before, encoding="utf-8")
                body = (apply + "\n}\n" + rollback).replace("/home/admin/backend/.env", str(backend))
                body = body.replace("/home/admin/frontend/.env.production.local", str(frontend))
                script = (harness + state + "\n" + body + "\n" + call
                          + f'\ncp "{backend}" "{snapshot}"\nrollback_deploy\n')
                result = subprocess.run(["bash", "-c", script], text=True, capture_output=True,
                                        env={"PATH": os.environ["PATH"]})
                self.assertEqual(0, result.returncode, mode + result.stdout + result.stderr)
                self.assertEqual(applied, snapshot.read_text(encoding="utf-8"), mode)
                self.assertFalse(frontend.exists(), mode)  # backend only: nothing for Vite
                restored = backend.read_text(encoding="utf-8")
                # A requested off is a kill switch: the rollback keeps it off; everything else restores.
                expected = applied if mode == "off" else before
                self.assertEqual([x for x in expected.splitlines() if x], [x for x in restored.splitlines() if x], mode)
                self.assertEqual(mode == "on", "standing policy flag restored during rollback" in result.stdout, mode)
                self.assertEqual(mode == "off", "standing policy kept off" in result.stdout, mode)

    FLAG_ENVS = ("ADMISSIONS_FUNNEL_V1", "COURSE_SESSION_CALENDAR_V1", "COURSE_MANAGER_V1", "POP_INAPP_STANDING_POLICY")
    FAKE_GH = textwrap.dedent("""
        import json, os, sys
        state = json.load(open(os.environ["FAKE_STATE"]))
        path = sys.argv[2] if len(sys.argv) > 2 else ""
        if "/compare/" in path:
            print(json.dumps(state["compare"]))
        elif "/actions/workflows/deploy.yml/runs" in path:
            hit = "head_sha=" + state["deployed"] in path
            run = {"id": 7, "conclusion": "success", "head_sha": state["deployed"], "created_at": "t"}
            print(json.dumps({"workflow_runs": [run] if hit else []}))
        elif path.endswith("/runs/7/jobs?per_page=100"):
            print(json.dumps({"jobs": [{"name": "Deploy to Production", "conclusion": "success"}]}))
        else:
            sys.exit(f"unexpected gh call {sys.argv[1:]}")
    """)

    @staticmethod
    def _step_script(name):
        """The committed run: block of a deploy.yml step, as GitHub hands it to bash."""
        run = WORKFLOW.read_text(encoding="utf-8").split(f"      - name: {name}\n", 1)[1].split("        run: |\n", 1)[1]
        block = []
        for line in run.splitlines(True):
            if line.strip() and not line.startswith("          "):
                break
            block.append(line)
        return textwrap.dedent("".join(block))

    def _detect_then_classify(self, files, flags, current):
        import json
        deployed = "a" * 40
        head = deployed if current else "b" * 40
        with tempfile.TemporaryDirectory() as tmp:
            tmp = Path(tmp)
            (tmp / "bin").mkdir()
            (tmp / "state.json").write_text(json.dumps({"deployed": deployed, "compare": {
                "status": "identical" if current else "ahead", "files": [{"filename": f} for f in files]}}))
            (tmp / "manifest.json").write_text(json.dumps({"backend_sha": deployed, "source": "github-actions:deploy.yml"}))
            (tmp / "bin" / "gh").write_text(f"#!{sys.executable}\n{self.FAKE_GH}")
            (tmp / "bin" / "curl").write_text('#!/bin/sh\ncat "$FAKE_MANIFEST"\n')
            for fake in ("gh", "curl"):
                (tmp / "bin" / fake).chmod(0o755)
            base = {"PATH": f"{tmp / 'bin'}:{os.environ['PATH']}", "FAKE_STATE": str(tmp / "state.json"),
                    "FAKE_MANIFEST": str(tmp / "manifest.json"), "REPO": "o/r", "GH_TOKEN": "x"}
            outputs = {}
            for step, env in (
                ("Check changed files", {"HEAD_SHA": head, "PHASE": "application-deploy",
                                         "PRODUCTION_URL": "https://prod.test", **flags}),
                ("Classify activation policy", {"EVENT_NAME": "workflow_dispatch", "PHASE": "application-deploy",
                                                "TARGET_SHA": head}),
            ):
                if step.startswith("Classify"):
                    env.update(DEPLOYABLE=outputs["deployable"], RUNTIME_BASE_SHA=outputs["runtime_base_sha"],
                               RUNTIME_STATE=outputs["runtime_state"])
                out = tmp / "out"
                out.write_text("")
                result = subprocess.run(["bash", "-e", "-c", self._step_script(step)], cwd=ROOT, text=True,
                                        capture_output=True, env={**base, **env, "GITHUB_OUTPUT": str(out)})
                self.assertEqual(0, result.returncode, step + result.stdout + result.stderr)
                outputs.update(line.split("=", 1) for line in out.read_text().splitlines())
            return outputs

    def test_manual_flag_dispatch_always_reaches_the_deploy_step(self):
        # A flag on/off reaches .env only in the Deploy step: on a current tip and on a lag with no
        # application files, a manual dispatch must classify as manual (Founder gate, then Deploy).
        for label, files, current, idle_mode in (
            ("current tip", [], True, "no-op"),
            ("control-plane-only lag", [".github/workflows/ci.yml"], False, "control-plane-verified"),
            ("docs-only lag", ["docs/x.md"], False, "no-op"),
        ):
            idle = self._detect_then_classify(files, {}, current)
            self.assertEqual(("false", idle_mode), (idle["deployable"], idle["mode"]), label)
            for flag, mode in [(name, "off") for name in self.FLAG_ENVS] + [("POP_INAPP_STANDING_POLICY", "on")]:
                got = self._detect_then_classify(files, {flag: mode}, current)
                self.assertEqual("true", got["deployable"], (label, flag, mode, got))
                self.assertEqual("manual", got["mode"], (label, flag, mode, got))
                self.assertEqual("current" if current else "normal-version-lag", got["runtime_state"], label)
        self.assertEqual("true", self._detect_then_classify(["backend/app/X.php"], {}, False)["deployable"])

    def test_resolve_target_accepts_only_unchanged_on_off_and_reports_requested_flags(self):
        run = self._step_script("Validate target SHA and CI evidence")
        with tempfile.TemporaryDirectory() as tmp:
            out = Path(tmp) / "out"
            env = {"PATH": os.environ["PATH"], "GITHUB_OUTPUT": str(out), "EVENT_NAME": "workflow_dispatch",
                   "PHASE": "application-deploy", "TARGET_SHA_INPUT": "not-a-sha", "WORKFLOW_REF": "refs/heads/main",
                   "FLAG_ADMISSIONS": "unchanged", "FLAG_CALENDAR": "", "FLAG_MANAGER": "off", "FLAG_POP_INAPP": "on"}
            result = subprocess.run(["bash", "-e", "-c", run], env=env, text=True, capture_output=True)
            self.assertIn("Activation requires a full 40-character commit SHA", result.stdout)  # got past the flags
            self.assertIn("flag_changes=course_manager_v1=off, pop_inapp_standing_policy=on\n", out.read_text())
            self.assertIn("::warning title=Feature-flag change requested::course_manager_v1=off, pop_inapp_standing_policy=on",
                          result.stdout)
            out.write_text("")
            idle = {**env, "FLAG_ADMISSIONS": "", "FLAG_MANAGER": "", "FLAG_POP_INAPP": ""}  # automatic runs
            result = subprocess.run(["bash", "-e", "-c", run], env=idle, text=True, capture_output=True)
            self.assertIn("flag_changes=none\n", out.read_text())
            self.assertNotIn("::warning", result.stdout)
            for name, var in (("admissions_funnel_v1", "FLAG_ADMISSIONS"), ("course_session_calendar_v1", "FLAG_CALENDAR"),
                              ("course_manager_v1", "FLAG_MANAGER"), ("pop_inapp_standing_policy", "FLAG_POP_INAPP")):
                for bad in ("ON", "true", "1", 'on"; touch x; "'):
                    out.write_text("")
                    result = subprocess.run(["bash", "-e", "-c", run], env={**env, var: bad}, text=True, capture_output=True)
                    self.assertEqual(1, result.returncode, bad)
                    self.assertIn(f"::error::{name} accepts only unchanged, on or off", result.stdout)
                    self.assertEqual("", out.read_text())
        self.assertIn("FLAG_CHANGES: ${{ needs.resolve-target.outputs.flag_changes }}", self.workflow)
        self.assertIn('echo "Requested feature-flag changes: ${FLAG_CHANGES:-none}"', self.workflow)

    def test_renderer_refuses_any_flag_value_other_than_unchanged_on_off(self):
        sys.path.insert(0, str(REMOTE_RENDERER.parent))
        try:
            import render_pi_remote_deploy as renderer
        finally:
            sys.path.pop(0)
        script = REMOTE_DEPLOY.read_text(encoding="utf-8")
        modes = set(re.findall(r'^[A-Z_]+_FLAG_MODE="@@DEPLOY_([A-Z0-9_]+)@@"$', script, re.M))
        self.assertEqual(modes, set(renderer.FLAG_PLACEHOLDERS))
        for name in renderer.FLAG_PLACEHOLDERS:
            for good in ("", "unchanged", "on", "off"):
                self.assertIn(f'_FLAG_MODE="{good}"', renderer.render(script, {f"DEPLOY_{name}": good}))
            for bad in ("ON", "true", "1", " on", "off\n", 'on"; touch x; "'):
                with self.assertRaises(ValueError):
                    renderer.render(script, {f"DEPLOY_{name}": bad})
        # #4560 review F9/N3: SENTRY_WATCH lands in a double-quoted shell string on the Pi; a value that could
        # break out is dropped (Sentry skipped), base64 '+'/'=' are kept, and the deploy is never blocked.
        good = "https://de.sentry.io acme sntrys_abc+def="
        self.assertIn(f'SENTRY_WATCH="{good}"', renderer.render(script, {"DEPLOY_SENTRY_WATCH": good}))
        for bad in ('tok"; touch x; "', "tok$(id)", "tok`id`", "tok\\", "tok\nx"):
            with redirect_stderr(io.StringIO()):
                rendered = renderer.render(script, {"DEPLOY_SENTRY_WATCH": bad})
            self.assertIn('SENTRY_WATCH=""', rendered)
            self.assertNotIn(bad, rendered)
        out = subprocess.run([sys.executable, str(REMOTE_RENDERER), str(REMOTE_DEPLOY)], capture_output=True,
                             env={**os.environ, "DEPLOY_POP_INAPP_STANDING_POLICY": "ON"})
        self.assertEqual(1, out.returncode)
        self.assertEqual(b"", out.stdout)

    FLAG_STATE = {
        "ADMISSIONS_FLAG_CHANGED": "1", "ADMISSIONS_FLAG_WAS_PRESENT": "1", "ADMISSIONS_FLAG_BACKUP": "ADMISSIONS_FUNNEL_V1=x/y&z",
        "CALENDAR_FLAG_CHANGED": "1", "CALENDAR_FLAG_WAS_PRESENT": "1", "CALENDAR_FLAG_BACKUP": "COURSE_SESSION_CALENDAR_V1=\\1|.*",
        "MANAGER_FLAG_CHANGED": "1", "MANAGER_FLAG_WAS_PRESENT": "0", "MANAGER_FLAG_BACKUP": "",
        "STANDING_POLICY_FLAG_CHANGED": "1", "STANDING_POLICY_FLAG_WAS_PRESENT": "1",
        "STANDING_POLICY_FLAG_BACKUP": "POP_INAPP_STANDING_POLICY=1",
    }
    APPLIED_ENV = ("X=1\nADMISSIONS_FUNNEL_V1=true\nCOURSE_SESSION_CALENDAR_V1=false\nCOURSE_MANAGER_V1=true\n"
                   "POP_INAPP_STANDING_POLICY=false\n")
    RESTORED_LINES = ["X=1", "ADMISSIONS_FUNNEL_V1=x/y&z", "COURSE_SESSION_CALENDAR_V1=\\1|.*", "POP_INAPP_STANDING_POLICY=1"]

    def _run_flag_restore(self, tail, git_exit=0, composer_exit=0, extra="", state=(), env_text=None):
        import shlex
        script = REMOTE_DEPLOY.read_text(encoding="utf-8")
        functions = ("refresh_web_workers() {" + script.split("refresh_web_workers() {", 1)[1].split("abort_deploy() {", 1)[0]
                     + "abort_deploy() {" + script.split("abort_deploy() {", 1)[1].split("\n}\n", 1)[0] + "\n}\n")
        # The rebuild itself runs in _run_frontend_rollback; these cases are about the backend flag lines.
        functions += "rebuild_previous_frontend() { :; }\n"
        harness = textwrap.dedent(r"""
            set -u
            PREV_COMMIT=old; TARGET_SHA=new; FRONTEND_CHANGED=0; PDV=/tmp/pdv; MIG_HARD=hard; MIGRATION_RAN=0
            cd() { :; }; git() { echo GIT_CALLED; return "$GIT_EXIT"; }; composer() { return "$COMPOSER_EXIT"; }
            write_deployment_manifest() { :; }; php() { :; }; rebuild_laravel_caches() { :; }
            grep() { if [ "$1" = '^DEPLOY_SECRET=' ]; then echo s; else command grep "$@"; fi; }
            curl() { printf '{"status":"ok","opcache_cleared":true}'; }
            python3() { if [ "$2" = /tmp/pdv ]; then return 0; fi; command python3 "$@"; }
        """) + extra + "".join(f"{k}={shlex.quote(v)}\n" for k, v in {**self.FLAG_STATE, **dict(state)}.items())
        with tempfile.TemporaryDirectory() as tmp:
            env_file = Path(tmp) / "backend.env"
            env_file.write_text(self.APPLIED_ENV if env_text is None else env_text)
            result = subprocess.run(
                ["bash", "-c", harness + functions.replace("/home/admin/backend/.env", str(env_file)) + tail],
                text=True, capture_output=True, cwd=tmp,
                env={"PATH": os.environ["PATH"], "GIT_EXIT": str(git_exit), "COMPOSER_EXIT": str(composer_exit)})
            return result, [line for line in env_file.read_text().splitlines() if line]

    def test_flag_restore_is_literal_and_runs_on_every_failure_path(self):
        # Previous lines with / & \1 survive literally, for all four flags, even when the code rollback
        # stops early (git reset or composer failure) and on the migration hold (exit 13, no rollback).
        for label, tail, git_exit, composer_exit, rc in (
            ("rollback succeeds", "rollback_deploy\n", 0, 0, 0),
            ("git reset fails", "rollback_deploy\n", 1, 0, 1),
            ("composer fails", "rollback_deploy\n", 0, 1, 1),
            ("migration hold", "MIGRATION_RAN=1\nabort_deploy x\n", 0, 0, 13),
        ):
            result, lines = self._run_flag_restore(tail, git_exit, composer_exit)
            self.assertEqual(rc, result.returncode, label + result.stdout + result.stderr)
            self.assertEqual(self.RESTORED_LINES, lines, label)
            for message in ("admissions flag", "course session calendar flag", "course manager flag",
                            "POP in-app standing policy flag"):
                self.assertIn(f"✅ {message} restored during rollback", result.stdout, label)
            self.assertEqual(label != "migration hold", "GIT_CALLED" in result.stdout, label)
        # A restore that cannot be verified is loud and fails the rollback, never a silent ✅.
        result, lines = self._run_flag_restore("rollback_deploy\n", extra="sed() { return 1; }\n")
        self.assertEqual(1, result.returncode, result.stdout + result.stderr)
        self.assertNotIn("restored during rollback", result.stdout)
        for key in self.FLAG_ENVS:
            self.assertIn(f"❌ {key} restore failed", result.stdout)
        self.assertIn("Rollback 未完成", result.stdout)
        result, _ = self._run_flag_restore("MIGRATION_RAN=1\nabort_deploy x\n", extra="sed() { return 1; }\n")
        self.assertEqual(13, result.returncode)
        self.assertIn("::error::Feature-flag .env restore failed; fix it by hand.", result.stdout)
        # The grep -Fx check, not the write's exit code, decides: a silently lost append still fails.
        result, lines = self._run_flag_restore('restore_feature_flags; echo "rc=$?"\n', extra="printf() { :; }\n")
        self.assertIn("rc=1", result.stdout)
        for key in ("ADMISSIONS_FUNNEL_V1", "COURSE_SESSION_CALENDAR_V1", "POP_INAPP_STANDING_POLICY"):
            self.assertIn(f"❌ {key} restore failed", result.stdout)
        self.assertIn("✅ course manager flag restored during rollback", result.stdout)  # absent: delete verified
        result, _ = self._run_flag_restore('restore_feature_flags; echo "rc=$?"\n', extra="sed() { :; }\n")  # no-op "success"
        self.assertIn("rc=1", result.stdout)
        for key in self.FLAG_ENVS:
            self.assertIn(f"❌ {key} restore failed", result.stdout)

    def test_requested_pop_off_is_never_rolled_back_but_a_requested_on_is(self):
        # Kill switch (LaunchDarkly/Unleash style): a requested off stays off on every failure path,
        # also when the deploy failed before writing it; a requested on is restored like any flag.
        others = ["X=1", "ADMISSIONS_FUNNEL_V1=x/y&z", "COURSE_SESSION_CALENDAR_V1=\\1|.*"]
        off_after = {"STANDING_POLICY_FLAG_MODE": "off", "STANDING_POLICY_FLAG_BACKUP": "POP_INAPP_STANDING_POLICY=true"}
        off_before = {**off_after, "STANDING_POLICY_FLAG_CHANGED": "0"}
        applied_on = self.APPLIED_ENV.replace("POP_INAPP_STANDING_POLICY=false", "POP_INAPP_STANDING_POLICY=true")
        for label, state, env_text, tail, git_exit, rc, line in (
            ("off, git reset fails", off_after, None, "rollback_deploy\n", 1, 1, "POP_INAPP_STANDING_POLICY=false"),
            ("off, rollback succeeds", off_after, None, "rollback_deploy\n", 0, 0, "POP_INAPP_STANDING_POLICY=false"),
            ("off, migration hold", off_after, None, "MIGRATION_RAN=1\nabort_deploy x\n", 0, 13, "POP_INAPP_STANDING_POLICY=false"),
            ("off, failed before the write", off_before, applied_on, "rollback_deploy\n", 1, 1, "POP_INAPP_STANDING_POLICY=false"),
            ("on, git reset fails", {"STANDING_POLICY_FLAG_MODE": "on", "STANDING_POLICY_FLAG_BACKUP": "POP_INAPP_STANDING_POLICY=false"},
             applied_on, "rollback_deploy\n", 1, 1, "POP_INAPP_STANDING_POLICY=false"),
            ("on, migration hold", {"STANDING_POLICY_FLAG_MODE": "on", "STANDING_POLICY_FLAG_BACKUP": "POP_INAPP_STANDING_POLICY=false"},
             applied_on, "MIGRATION_RAN=1\nabort_deploy x\n", 0, 13, "POP_INAPP_STANDING_POLICY=false"),
        ):
            result, lines = self._run_flag_restore(tail, git_exit, state=state, env_text=env_text)
            self.assertEqual(rc, result.returncode, label + result.stdout + result.stderr)
            self.assertEqual(others + [line], lines, label)  # the other flags still restore all-or-nothing
            kept = "POP in-app standing policy kept off: a requested off is never rolled back"
            self.assertEqual(label.startswith("off"), kept in result.stdout, label)
            self.assertEqual(label.startswith("on"), "POP in-app standing policy flag restored during rollback" in result.stdout, label)

    def test_migration_hold_rebuilds_the_config_cache_after_the_flag_restore(self):
        caches = 'rebuild_laravel_caches() { echo REBUILD_LARAVEL_CACHES; return "$PHP_EXIT"; }\n'
        hold = "MIGRATION_RAN=1\nabort_deploy x\n"
        result, lines = self._run_flag_restore(hold, extra=caches + "PHP_EXIT=0\n")
        self.assertEqual(13, result.returncode, result.stdout + result.stderr)
        self.assertEqual(self.RESTORED_LINES, lines)
        out = result.stdout
        self.assertLess(out.index("✅ POP in-app standing policy flag restored during rollback"), out.index("REBUILD_LARAVEL_CACHES"))
        self.assertLess(out.index("REBUILD_LARAVEL_CACHES"), out.index("✅ config cache rebuilt from the restored .env"))
        self.assertNotIn("GIT_CALLED", out)  # still no code rollback on the hold
        # The hold uses the same cache rebuild as deploy, with worker refresh gated on success.
        hold_fn = REMOTE_DEPLOY.read_text(encoding="utf-8").split("hold_feature_flags() {", 1)[1].split("\n}\n", 1)[0]
        self.assertEqual(1, hold_fn.count("rebuild_laravel_caches"))
        self.assertNotIn("php artisan", hold_fn)
        failed, _ = self._run_flag_restore(hold, extra=caches + "PHP_EXIT=1\n")
        self.assertEqual(13, failed.returncode)
        self.assertIn("::error::Config cache rebuild after the flag restore failed", failed.stdout)
        self.assertNotIn("✅ config cache rebuilt", failed.stdout)
        # Nothing restored (no flag requested): the hold leaves the cache alone, as before.
        idle = {k: "0" for k in self.FLAG_STATE if k.endswith("_CHANGED")}
        untouched, lines = self._run_flag_restore(hold, extra=caches + "PHP_EXIT=0\n", state=idle)
        self.assertEqual(13, untouched.returncode)
        self.assertNotIn("REBUILD_LARAVEL_CACHES", untouched.stdout)
        self.assertEqual([x for x in self.APPLIED_ENV.splitlines() if x], lines)

    def test_flag_hold_refreshes_web_workers_and_the_verification_hold_uses_it(self):
        # #4478: both holds (exit 13 here, exit 12 in the final stage) restore flags, rebuild, then refresh FPM.
        php = 'php() { echo "PHP $*"; return 0; }\n'
        curl = 'curl() { echo CURL; printf \'{"status":"ok","opcache_cleared":true}\'; }\n'
        for label, tail, rc in (("migration hold", "MIGRATION_RAN=1\nabort_deploy x\n", 13),
                                ("verification hold", "HOLD_KEEP_FRONTEND_FLAGS=1; hold_feature_flags; exit 12\n", 12)):
            result, lines = self._run_flag_restore(tail, extra=php)
            out = result.stdout
            self.assertEqual(rc, result.returncode, label + out + result.stderr)
            # exit 12 keeps the three frontend-coupled flags as built; only the backend-only flag is restored.
            kept = [x for x in self.APPLIED_ENV.splitlines() if x and not x.startswith("POP_")] + ["POP_INAPP_STANDING_POLICY=1"]
            self.assertEqual(self.RESTORED_LINES if rc == 13 else kept, lines, label)
            self.assertEqual(rc == 13, "✅ admissions flag restored during rollback" in out, label)
            self.assertLess(out.index("✅ config cache rebuilt from the restored .env"), out.index("PHP artisan opcache:reset"), label)
            self.assertIn("✅ web workers refreshed after the flag restore", out, label)
            self.assertNotIn("GIT_CALLED", out, label)
        failed, _ = self._run_flag_restore("HOLD_KEEP_FRONTEND_FLAGS=1; hold_feature_flags; exit 12\n", extra=php + "curl() { return 22; }\n")
        self.assertEqual(12, failed.returncode)
        self.assertIn("::error::FPM refresh after the flag restore failed", failed.stdout)
        self.assertNotIn("✅ web workers refreshed", failed.stdout)
        # Nothing restored: no refresh either. A requested off stays off on the verification hold too.
        idle = {k: "0" for k in self.FLAG_STATE if k.endswith("_CHANGED")}
        untouched, _ = self._run_flag_restore("HOLD_KEEP_FRONTEND_FLAGS=1; hold_feature_flags; exit 12\n", extra=php + curl, state=idle)
        self.assertNotIn("CURL", untouched.stdout)
        self.assertNotIn("PHP artisan", untouched.stdout)
        off = {"STANDING_POLICY_FLAG_MODE": "off", "STANDING_POLICY_FLAG_BACKUP": "POP_INAPP_STANDING_POLICY=true"}
        kept, lines = self._run_flag_restore("HOLD_KEEP_FRONTEND_FLAGS=1; hold_feature_flags; exit 12\n", extra=php, state=off)
        self.assertEqual("POP_INAPP_STANDING_POLICY=false", lines[-1])
        self.assertIn("kept off: a requested off is never rolled back", kept.stdout)

    def test_pop_standing_policy_effective_config_is_read_back_before_fpm_refresh(self):
        script = REMOTE_DEPLOY.read_text(encoding="utf-8")
        start = script.index('if [ "$STANDING_POLICY_FLAG_MODE" = "on" ] || [ "$STANDING_POLICY_FLAG_MODE" = "off" ]; then')
        self.assertLess(script.index("if ! rebuild_laravel_caches; then"), start)
        self.assertLess(start, script.index("for attempt in $(seq 1 16); do"))
        block = script[start:].split("\nfi\n", 1)[0] + "\nfi\n"
        harness = ('php() { echo "$*" >> "$TRACE"; printf "noise\\n%s" "$EFFECTIVE"; }\n'
                   'abort_deploy() { echo "ABORT $1"; exit 1; }\n')
        for mode, effective, aborts, reads in (
            ("on", "true", False, True), ("on", "false", True, True), ("on", "", True, True),
            ("off", "false", False, True), ("off", "true", True, True), ("unchanged", "x", False, False), ("", "x", False, False),
        ):
            with tempfile.TemporaryDirectory() as tmp:
                trace = Path(tmp) / "trace"
                trace.write_text("")
                result = subprocess.run(["bash", "-c", harness + block], text=True, capture_output=True,
                                        env={"PATH": os.environ["PATH"], "TRACE": str(trace), "EFFECTIVE": effective,
                                             "STANDING_POLICY_FLAG_MODE": mode})
                self.assertEqual(aborts, "ABORT POP_INAPP_STANDING_POLICY effective config" in result.stdout, (mode, effective))
                self.assertEqual(int(aborts), result.returncode, (mode, effective))
                self.assertEqual(reads, 'pop_inapp.standing_policy_enabled' in trace.read_text(), mode)


    def test_deploy_failures_are_fail_closed_and_share_rollback(self):
        self.assertIn("rollback_deploy()", self.workflow)
        self.assertIn("abort_deploy()", self.workflow)
        self.assertIn('if ! (cd /home/admin/backend && composer install', self.workflow)
        # A source-installed vendor package with local changes must not block composer (run 41066600125).
        self.assertIn('          export COMPOSER_DISCARD_CHANGES=true\n', self.workflow)
        self.assertLess(self.workflow.index('export COMPOSER_DISCARD_CHANGES=true'),
                        self.workflow.index('cd /home/admin/backend && composer install'))
        self.assertIn('if ! (cd /home/admin/frontend && npm install', self.workflow)
        self.assertIn('if ! write_deployment_manifest "$TARGET_SHA"', self.workflow)
        self.assertIn('if ! rebuild_laravel_caches; then', self.workflow)
        self.assertIn('if ! (cd /home/admin/backend && rebuild_laravel_caches); then', self.workflow)
        self.assertIn('if ! rm -f /home/admin/frontend/.env.production.local; then', self.workflow)
        self.assertIn('if ! OPCACHE_RESPONSE=$(curl -skf -X POST', self.workflow)
        # A failed web refresh must name its HTTP status (curl writes 000 when it cannot connect).
        self.assertIn("-w '\\n%{http_code}'", self.workflow)
        self.assertIn("http=${OPCACHE_RESPONSE##*$'\\n'}", self.workflow)
        self.assertIn('abort_deploy "health check 或 smoke test 失敗"', self.workflow)
        self.assertIn('rollback_failed=1', self.workflow)
        self.assertIn('health=$health2 rollback_failed=$rollback_failed', self.workflow)
        self.assertNotIn('git reset --hard "$PREV_COMMIT" || echo', self.workflow)

    def test_contract_test_runs_before_target_resolution(self):
        self.assertIn("contract-test:", self.workflow)
        self.assertIn("needs: contract-test", self.workflow)
        self.assertIn("python3 scripts/tests/test_deploy_activation_state.py", self.workflow)
        self.assertEqual(self.workflow.count("  detect-deployable:"), 1)


    def _execute_isolated_rollback(self, git_exit=0, composer_exit=0):
        # Execute the actual committed shell function with bounded interceptors.
        # Composer dependency restoration itself is separately proved using real
        # locked installs; these cases verify failure ordering, not production.
        function = "refresh_web_workers() {" + self.workflow.split("refresh_web_workers() {", 1)[1].split("abort_deploy() {", 1)[0]
        with tempfile.TemporaryDirectory(prefix="alltrue-rollback-contract-") as sandbox:
            trace = Path(sandbox) / "trace"
            harness = textwrap.dedent(r"""
                set -u
                PREV_COMMIT=isolated-old-source
                FRONTEND_CHANGED=0
                ADMISSIONS_FLAG_CHANGED=0
                CALENDAR_FLAG_CHANGED=0
                MANAGER_FLAG_CHANGED=0
                STANDING_POLICY_FLAG_CHANGED=0
                MIGRATION_RAN=0
                cd() { builtin cd "$SANDBOX"; }
                git() { echo git >> "$TRACE"; return "$GIT_EXIT"; }
                composer() { echo composer >> "$TRACE"; return "$COMPOSER_EXIT"; }
                rebuild_laravel_caches() { echo cache >> "$TRACE"; }
                php() { echo php >> "$TRACE"; return 0; }
                write_deployment_manifest() { echo manifest >> "$TRACE"; return 0; }
                grep() { if [ "$1" = '^DEPLOY_SECRET=' ]; then echo DEPLOY_SECRET=isolated; else command grep "$@"; fi; }
                curl() { echo curl >> "$TRACE"; printf '{"status":"ok","ok":true,"opcache_cleared":true}'; }
                PDV=/tmp/isolated-pdv
                python3() { if [ "$2" = /tmp/isolated-pdv ]; then return 0; fi; command python3 "$@"; }
            """)
            result = subprocess.run(
                ["bash", "-c", harness + function + "\nrollback_deploy\n"],
                cwd=sandbox, text=True, capture_output=True,
                env={"PATH": os.environ["PATH"], "SANDBOX": sandbox, "TRACE": str(trace),
                     "GIT_EXIT": str(git_exit), "COMPOSER_EXIT": str(composer_exit)},
            )
            return result, trace.read_text().splitlines()

    def test_rollback_source_failure_stops_before_dependency_or_runtime_changes(self):
        result, calls = self._execute_isolated_rollback(git_exit=1)
        self.assertNotEqual(0, result.returncode)
        self.assertEqual(["git"], calls)
        self.assertNotIn("Rollback 成功", result.stdout)

    def test_rollback_dependency_failure_stops_before_manifest_and_old_source_php(self):
        result, calls = self._execute_isolated_rollback(composer_exit=1)
        self.assertNotEqual(0, result.returncode)
        self.assertEqual(["git", "composer"], calls)
        self.assertNotIn("Rollback 成功", result.stdout)

    def test_rollback_restores_locked_dependencies_before_manifest_and_php(self):
        result, calls = self._execute_isolated_rollback()
        self.assertEqual(0, result.returncode, result.stderr)
        # optimize, then the FPM refresh (CLI opcache:reset + 16 web-process requests), then health.
        self.assertEqual(["git", "composer", "manifest", "cache", "php"] + ["curl"] * 17, calls)
        self.assertIn("Rollback 成功", result.stdout)

    FRONTEND_FLAGS = ("ADMISSIONS_FUNNEL_V1", "COURSE_SESSION_CALENDAR_V1", "COURSE_MANAGER_V1")

    def _run_frontend_rollback(self, env_text, state, *, frontend_changed=1, build_drops_flags=False, build_exit=0):
        """The committed rollback against a sandbox tree of synthetic files. The fake frontend build reads
        frontend/.env.production.local like Vite does (a missing key builds as off) and writes a bundle."""
        import shlex
        script = REMOTE_DEPLOY.read_text(encoding="utf-8")
        functions = "refresh_web_workers() {" + script.split("refresh_web_workers() {", 1)[1].split("abort_deploy() {", 1)[0]
        with tempfile.TemporaryDirectory(prefix="alltrue-rollback-flags-") as tmp:
            home = Path(tmp) / "home"
            assets = home / "backend" / "public" / "assets"
            assets.mkdir(parents=True)
            (home / "frontend").mkdir()
            (home / "backend" / ".env").write_text("DEPLOY_SECRET=synthetic\n" + env_text)
            harness = textwrap.dedent(r"""
                set -u
                PREV_COMMIT=old; PDV="$VERIFIER"
                git() { :; }; composer() { :; }; write_deployment_manifest() { :; }; php() { :; }
                rebuild_laravel_caches() { :; }
                curl() { printf '{"status":"ok","opcache_cleared":true}'; }
                python3() {
                  if [ "${3:-}" = verify ]; then echo "VERIFY $*"; return 0; fi
                  command python3 "$@"
                }
                npm() {
                  local env_file=.env.production.local key value bundle=""
                  if [ -f "$env_file" ]; then cp "$env_file" "$SEEN"; else : > "$SEEN"; fi
                  [ "$BUILD_EXIT" -eq 0 ] || return "$BUILD_EXIT"
                  for key in ADMISSIONS_FUNNEL_V1 COURSE_SESSION_CALENDAR_V1 COURSE_MANAGER_V1; do
                    value='!1'
                    if [ "$DROP_FLAGS" -eq 0 ] && command grep -qx "VITE_$key=true" "$SEEN"; then value='!0'; fi
                    bundle="$bundle$key:$value,"
                  done
                  echo "const f={$bundle};" > ../backend/public/assets/index-new.js
                }
            """)
            harness += f"FRONTEND_CHANGED={frontend_changed}\n"
            harness += "".join(f"{k}={shlex.quote(v)}\n" for k, v in state.items())
            seen = Path(tmp) / "seen"
            result = subprocess.run(
                ["bash", "-c", harness + functions.replace("/home/admin", str(home)) + "\nrollback_deploy\n"],
                text=True, capture_output=True, cwd=tmp,
                env={"PATH": os.environ["PATH"], "SEEN": str(seen), "BUILD_EXIT": str(build_exit),
                     "DROP_FLAGS": str(int(build_drops_flags)),
                     "VERIFIER": str(ROOT / "scripts" / "post-deploy-verify.py")})
            built = seen.read_text().splitlines() if seen.exists() else None
            leftover = (home / "frontend" / ".env.production.local").exists()
            return result, built, leftover

    ROLLBACK_FLAG_STATE = {
        **{f"{name}_FLAG_{part}": value for name in ("ADMISSIONS", "CALENDAR", "MANAGER", "STANDING_POLICY")
           for part, value in (("MODE", "unchanged"), ("CHANGED", "0"), ("WAS_PRESENT", "0"), ("BACKUP", ""))},
    }

    def test_rollback_rebuilds_the_frontend_with_the_backend_flag_values(self):
        # in-app #704 / #6912: a failed frontend build removed the temporary Vite settings, the rollback
        # rebuilt without them, and three production features were off for 23 hours.
        env_text = "X=1\nADMISSIONS_FUNNEL_V1=true\nCOURSE_SESSION_CALENDAR_V1=false\nCOURSE_MANAGER_V1=true\n"
        result, built, leftover = self._run_frontend_rollback(env_text, self.ROLLBACK_FLAG_STATE)
        self.assertEqual(0, result.returncode, result.stdout + result.stderr)
        self.assertIsNotNone(built)
        for line in ("VITE_ADMISSIONS_FUNNEL_V1=true", "VITE_COURSE_SESSION_CALENDAR_V1=false", "VITE_COURSE_MANAGER_V1=true"):
            self.assertEqual(1, built.count(line), line)
        self.assertEqual(1, len([line for line in built if line.startswith("VITE_SENTRY_DSN=")]))
        self.assertFalse(leftover, "the temporary settings must not stay behind")
        self.assertIn("Rollback 成功", result.stdout)

    def test_flag_only_deploy_rollback_rebuilds_with_the_restored_value(self):
        # The failed run only changed a flag: no frontend file differs, but the bundle carries the requested value.
        state = {**self.ROLLBACK_FLAG_STATE, "MANAGER_FLAG_MODE": "off", "MANAGER_FLAG_CHANGED": "1",
                 "MANAGER_FLAG_WAS_PRESENT": "1", "MANAGER_FLAG_BACKUP": "COURSE_MANAGER_V1=true"}
        env_text = "ADMISSIONS_FUNNEL_V1=true\nCOURSE_SESSION_CALENDAR_V1=true\nCOURSE_MANAGER_V1=false\n"
        result, built, _ = self._run_frontend_rollback(env_text, state, frontend_changed=0)
        self.assertEqual(0, result.returncode, result.stdout + result.stderr)
        self.assertIsNotNone(built, "a changed flag must rebuild the frontend")
        self.assertIn("VITE_COURSE_MANAGER_V1=true", built)
        self.assertIn("--expect-frontend-sha old", result.stdout)
        # Nothing that reaches the bundle changed: the live frontend is left alone.
        _, untouched, _ = self._run_frontend_rollback(env_text, self.ROLLBACK_FLAG_STATE, frontend_changed=0)
        self.assertIsNone(untouched)

    def test_rollback_is_incomplete_when_the_bundle_flags_differ_from_the_backend(self):
        env_text = "ADMISSIONS_FUNNEL_V1=true\nCOURSE_SESSION_CALENDAR_V1=true\nCOURSE_MANAGER_V1=true\nSECRET_X=hidden-value\n"
        result, _, leftover = self._run_frontend_rollback(env_text, self.ROLLBACK_FLAG_STATE, build_drops_flags=True)
        self.assertEqual(1, result.returncode, result.stdout + result.stderr)
        self.assertIn("COURSE_MANAGER_V1: frontend bundle=false, backend=true", result.stdout)
        self.assertIn("Rollback 未完成", result.stdout)
        self.assertNotIn("Rollback 成功", result.stdout)
        self.assertNotIn("hidden-value", result.stdout + result.stderr)
        self.assertFalse(leftover)
        failed, _, leftover = self._run_frontend_rollback(env_text, self.ROLLBACK_FLAG_STATE, build_exit=1)
        self.assertEqual(1, failed.returncode)
        self.assertFalse(leftover, "a failed rebuild must not leave the temporary settings either")

    def test_frontend_flags_check_reads_the_bundle_and_only_the_flag_lines(self):
        with tempfile.TemporaryDirectory() as tmp:
            env_file, public = Path(tmp) / "backend.env", Path(tmp) / "public"
            (public / "assets").mkdir(parents=True)
            bundle = public / "assets" / "index-x.js"

            def check(env_text, js):
                env_file.write_text(env_text)
                bundle.write_text(js)
                return subprocess.run(
                    [sys.executable, "-I", str(ROOT / "scripts" / "post-deploy-verify.py"), "frontend-flags",
                     "--backend-env", str(env_file), "--public-dir", str(public)], text=True, capture_output=True)

            on = "x={ADMISSIONS_FUNNEL_V1:!0,COURSE_SESSION_CALENDAR_V1:!0,COURSE_MANAGER_V1:!0}"
            all_true = "".join(f"{key}=true\n" for key in self.FRONTEND_FLAGS)
            self.assertEqual(0, check(all_true, on).returncode)
            # The deploy script's own reading: last line wins, case and spaces ignored, anything else is off.
            self.assertEqual(0, check("COURSE_MANAGER_V1=false\n" + all_true.replace("true", " TRUE "), on).returncode)
            self.assertEqual(1, check(all_true + "COURSE_MANAGER_V1=1\n", on).returncode)
            self.assertEqual(0, check("", on.replace("!0", "!1")).returncode)
            missing = check(all_true, on.replace("COURSE_MANAGER_V1:!0", ""))
            self.assertEqual(1, missing.returncode)
            self.assertIn("COURSE_MANAGER_V1: not found in the frontend bundle", missing.stdout)
            mixed = check(all_true, on + ";y={COURSE_MANAGER_V1:!1}")
            self.assertEqual(1, mixed.returncode)
            env_file.unlink()
            unreadable = subprocess.run(
                [sys.executable, "-I", str(ROOT / "scripts" / "post-deploy-verify.py"), "frontend-flags",
                 "--backend-env", str(env_file), "--public-dir", str(public)], text=True, capture_output=True)
            self.assertEqual(1, unreadable.returncode)

    def test_frontend_flag_lists_stay_in_step(self):
        script = REMOTE_DEPLOY.read_text(encoding="utf-8")
        applied = re.findall(r'^\s*apply_bool_feature_flag "\$\w+" (\w+) VITE_(\w+) ', script, re.M)
        self.assertEqual([(key, key) for key in self.FRONTEND_FLAGS], applied)
        self.assertEqual(self.FRONTEND_FLAGS, _load_post_deploy_verify().FRONTEND_FLAGS)
        flags_js = (ROOT / "frontend" / "src" / "lib" / "perfFlags.js").read_text(encoding="utf-8")
        for key in self.FRONTEND_FLAGS:
            self.assertRegex(flags_js, rf"\b{key}: import\.meta\.env\.VITE_{key} === 'true'")

    def test_smoke_compares_the_bundle_flags_and_blocks_only_a_fresh_build(self):
        # A backend-only deploy cannot repair an older bundle, so there the difference warns instead of failing.
        smoke = ROOT / "scripts" / "post-merge-smoke.sh"
        self.assertIn('\n  check_frontend_flags "$ver_hash" "$pi_commit"\n', smoke.read_text(encoding="utf-8"))
        for rc, built, expected in ((0, "abcdef12", "0 ✅"), (1, "abcdef12", "1 ❌"), (1, "1234567a", "0 ⚠️")):
            result = subprocess.run(
                ["bash", "-c", f'source "{smoke}"; pi_sh() {{ echo "CMD $1" >&2; echo detail; return {rc}; }}\n'
                               f'out="$(mktemp)"; check_frontend_flags {built} abcdef12 > "$out"; echo "$failures $(cat "$out")"; rm -f "$out"'],
                text=True, capture_output=True,
                env={**os.environ, "SMOKE_SOURCE_ONLY": "1", "SMOKE_PI_BACKEND": "/srv/x/backend"})
            self.assertTrue(result.stdout.startswith(expected), result.stdout + result.stderr)
            self.assertIn("/srv/x/scripts/post-deploy-verify.py frontend-flags --backend-env /srv/x/backend/.env "
                          "--public-dir /srv/x/backend/public", result.stderr)

    def test_expression_bearing_run_scripts_stay_under_the_github_limit(self):
        # GitHub evaluates a run script that contains ${{ }} as one expression and rejects the whole
        # workflow (a 0-job failed run) above 21,000 UTF-8 bytes. The guard also runs on every PR in
        # Control Plane Contract Lint; stdlib only, because the contract-test job installs nothing.
        from scripts.ci import workflow_expression_size as guard

        self.assertEqual(18_000, guard.DEFAULT_LIMIT)
        self.assertEqual(0, guard.main([]))
        workflow = WORKFLOW.read_text(encoding="utf-8")
        self.assertGreater(len(guard.run_blocks(workflow)), 20)
        sizes = guard.run_block_expression_sizes(workflow)
        self.assertLess(max([size for _, size in sizes] or [0]), guard.DEFAULT_LIMIT)
        # Pin the measurement: format('<template>', expr...) doubles ' { } and numbers each ${{ }}.
        text = "    steps:\n      - run: |\n          echo '{x}' ${{ a }}\n          b ${{ c }}\n"
        expected = "format('echo ''{{x}}'' {0}\nb {1}\n', a, c)"
        self.assertEqual([(2, len(expected))], guard.run_block_expression_sizes(text))
        self.assertEqual([], guard.run_block_expression_sizes("      - run: echo plain\n"))

    def test_expression_size_guard_fails_over_the_limit_and_on_unmeasurable_forms(self):
        from scripts.ci import workflow_expression_size as guard

        def assert_fixture_result(argv, expected, context=""):
            # Expected fixture rejections must not publish real Actions errors.
            with capture_fixture_stdout() as output:
                result = guard.main(argv)
            self.assertEqual(expected, result, f"{context}\n{output.getvalue()}")
            if expected == 1:
                self.assertIn("::error::", output.getvalue())

        with tempfile.TemporaryDirectory() as tmp:
            big = Path(tmp) / "big.yml"
            for key in ("run:", "run :", " run:"):
                big.write_text(f"      - {key} |\n" + "          echo ${{ x }}\n" * 1500, encoding="utf-8")
                assert_fixture_result([str(big)], 1, key)
            assert_fixture_result(["--limit", "100000", str(big)], 0)
            # A plain block (no ${{ }}) is not an expression; it is reported but never fails.
            plain = Path(tmp) / "plain.yml"
            plain.write_text("      - run: |\n" + "          echo x\n" * 5000, encoding="utf-8")
            assert_fixture_result([str(plain)], 0)
            # #4085 and #4066 review: anchors, aliases, tags and |N cannot be sized line by line: fail closed.
            for head in ("run: &script |", "run: *script", "run: !!str |", "run: |2", "run: >-4", "run: |2-",
                         '"run": |', "'run': |", "{name: x, run: echo}"):
                odd = Path(tmp) / "odd.yml"
                odd.write_text(f"      - {head}\n          echo ${{{{ x }}}}\n", encoding="utf-8")
                assert_fixture_result([str(odd)], 1, head)
                with self.assertRaises(guard.UnmeasurableRunBlock):
                    guard.run_blocks(odd.read_text(encoding="utf-8"))

    def test_deploy_step_sends_the_checked_in_remote_script_without_expressions(self):
        workflow = WORKFLOW.read_text(encoding="utf-8")
        step = workflow.split("      - name: Deploy\n", 1)[1].split("\n      - name: ", 1)[0]
        run = step.split("        run: |\n", 1)[1]
        self.assertNotIn("${{", run)
        self.assertNotIn("ENDSSH", workflow)
        self.assertIn("python3 -I scripts/production-deploy/render_pi_remote_deploy.py", run)
        self.assertIn("      - 'scripts/production-deploy/**'\n",
                      (WORKFLOW.parent / "rollback-readiness.yml").read_text(encoding="utf-8"))
        # Same commit as this workflow file: the job's default-ref checkout carries both files.
        checkout = workflow.split("  deploy:\n", 1)[1].split("      - name: Checkout pinned SSH trust helper\n", 1)[1]
        checkout = checkout.split("\n      - name: ", 1)[0]
        self.assertNotIn("ref:", checkout)
        self.assertIn("            scripts/production-deploy/pi-remote-deploy.sh\n", checkout)
        self.assertIn("            scripts/production-deploy/render_pi_remote_deploy.py\n", checkout)
        # Every placeholder is fed by exactly one step env value, and the renderer allows exactly these.
        sys.path.insert(0, str(REMOTE_RENDERER.parent))
        try:
            import render_pi_remote_deploy as renderer
        finally:
            sys.path.pop(0)
        env = deploy_step_env(workflow)
        placeholders = set(re.findall(r"@@DEPLOY_([A-Z0-9_]+)@@", REMOTE_DEPLOY.read_text(encoding="utf-8")))
        self.assertEqual(placeholders, set(renderer.PLACEHOLDERS))
        self.assertEqual({f"DEPLOY_{n}" for n in placeholders} | {"DEPLOY_PI_SSH_USER", "DEPLOY_PI_SSH_HOST"}, set(env))
        expr = lambda source, names: {f"DEPLOY_{n.upper()}": f"${{{{ {source}.{n} }}}}" for n in names}
        self.assertEqual(expr("secrets", ("PI_SSH_USER", "PI_SSH_HOST", "SENTRY_DSN", "SMOKE_TEACHER_LOGIN",
                                          "SMOKE_TEACHER_PASSWORD", "SMOKE_BRANCH_ID", "SENTRY_WATCH"))
                         | expr("inputs", ("admissions_funnel_v1", "course_session_calendar_v1", "course_manager_v1",
                                           "pop_inapp_standing_policy"))
                         | expr("needs.resolve-target.outputs", ("target_sha",))
                         # #3992: a train or a merge run may trail main; the Pi then never downgrades.
                         | {"DEPLOY_RELEASE_TRAIN": "${{ needs.resolve-target.outputs.may_trail_main }}"}
                         # #3503: the run that activates the target goes into the public manifest.
                         | expr("github", ("run_id", "run_attempt")), env)

    def test_run_identity_reaches_the_manifest_writer_only_as_digits(self):
        # #3503: pasted into double-quoted strings on the Pi; a non-digit value renders empty (unknown), never as text.
        sys.path.insert(0, str(REMOTE_RENDERER.parent))
        try:
            import render_pi_remote_deploy as renderer
        finally:
            sys.path.pop(0)
        script = REMOTE_DEPLOY.read_text(encoding="utf-8")
        good = renderer.render(script, {"DEPLOY_RUN_ID": "45891497284", "DEPLOY_RUN_ATTEMPT": "2"})
        self.assertIn('DEPLOY_RUN_ID="45891497284"\nDEPLOY_RUN_ATTEMPT="2"\n', good)
        for bad in ('1"; rm -rf /; "', "$(id)", "12a", "1\n2", "12\n", "１２", "9" * 21):
            rendered = renderer.render(script, {"DEPLOY_RUN_ID": bad, "DEPLOY_RUN_ATTEMPT": bad})
            self.assertIn('DEPLOY_RUN_ID=""\nDEPLOY_RUN_ATTEMPT=""\n', rendered)
        # The writer on the Pi belongs to the checked-out commit: the flags are passed only when it knows them.
        body = script.split("write_deployment_manifest() {", 1)[1].split("\n}\n", 1)[0]
        self.assertIn("grep -q -- '--run-attempt' /home/admin/scripts/write-deployment-manifest.py", body)
        self.assertIn('${run_args[@]+"${run_args[@]}"}', body)

    def test_remote_script_renders_like_github_text_substitution(self):
        sys.path.insert(0, str(REMOTE_RENDERER.parent))
        try:
            import render_pi_remote_deploy as renderer
        finally:
            sys.path.pop(0)
        template = 'A="@@DEPLOY_TARGET_SHA@@"\nB="@@DEPLOY_SENTRY_DSN@@" @@DEPLOY_SMOKE_BRANCH_ID@@\n'
        tricky = 'x$y"`z`\\ 中 @@DEPLOY_TARGET_SHA@@'
        environ = {"DEPLOY_TARGET_SHA": "abc", "DEPLOY_SENTRY_DSN": tricky}
        # Plain text, one pass (a value that looks like a placeholder stays literal), unset renders "".
        self.assertEqual(f'A="abc"\nB="{tricky}" \n', renderer.render(template, environ))
        with self.assertRaises(ValueError):
            renderer.render("@@DEPLOY_NOT_ALLOWED@@", environ)
        with tempfile.TemporaryDirectory() as tmp:
            path = Path(tmp) / "t.sh"
            path.write_bytes(template.encode("utf-8"))
            cmd = [sys.executable, str(REMOTE_RENDERER), str(path)]
            out = subprocess.run(cmd, capture_output=True, env={**os.environ, **environ})
            self.assertEqual(0, out.returncode)
            self.assertEqual(renderer.render(template, environ).encode("utf-8"), out.stdout)
            missing = subprocess.run([sys.executable, str(REMOTE_RENDERER), str(Path(tmp) / "none")], capture_output=True)
            self.assertEqual(1, missing.returncode)
            self.assertEqual(b"", missing.stdout)

    def test_rollback_refreshes_fpm_workers_before_health(self):
        function = self.workflow.split("refresh_web_workers() {", 1)[1].split("abort_deploy() {", 1)[0]
        self.assertLess(function.index("rollback_failed=1; }"), function.index('echo "Rollback health check..."'))
        self.assertIn('refresh_web_workers || { echo "❌ rollback FPM refresh failed"; rollback_failed=1; }', function)
        refresh = function.index("https://daan.lifenet.com.tw/api/internal/opcache-reset")
        self.assertLess(function.index("php artisan opcache:reset"), refresh)
        self.assertLess(refresh, function.index('echo "Rollback health check..."'))
        self.assertNotIn("abort_deploy", function)  # no recursion from inside the rollback
        # `ok` is true even when opcache_reset() failed; only opcache_cleared proves the refresh.
        self.assertIn("""grep -q '"opcache_cleared":true'""", function)

    # D1 (Founder 2026-10-13): a failed migration aborts the deploy through the
    # shared rollback path; it must never fall through to build/health/success.
    MIGRATION_START = 'echo "=== [3/7] Migration'
    MIGRATION_END = 'echo "=== [3b/7]'

    def _migration_block(self):
        self.assertEqual(1, self.workflow.count(self.MIGRATION_START))
        return self.MIGRATION_START + self.workflow.split(self.MIGRATION_START, 1)[1].split(self.MIGRATION_END, 1)[0]

    def _execute_isolated_migration(self, status_output, status_exit=0, migrate_exit=0, backup_output=None):
        with tempfile.TemporaryDirectory(prefix="alltrue-migration-contract-") as sandbox:
            (Path(sandbox) / "backend").mkdir()
            (Path(sandbox) / "backend" / ".env").write_text("DB_USERNAME=u\nDB_PASSWORD=p\n")
            (Path(sandbox) / "scripts").mkdir()
            (Path(sandbox) / "scripts" / "verify-db-backup.sh").write_text(
                (ROOT / "scripts" / "verify-db-backup.sh").read_text()
            )
            if backup_output is None:
                backup_output = "CREATE TABLE `fixture` (id int);\n-- Dump completed on 2026-10-22 04:30:00"
            trace = Path(sandbox) / "trace"
            block = self._migration_block().replace("/home/admin", sandbox)
            harness = textwrap.dedent(r"""
                set -uo pipefail
                MIGRATION_RAN=0
                PDV=fixture PREV_COMMIT=fixture TARGET_SHA=fixture
                # This legacy harness tests backup/migrate outcomes, not range parsing.
                # The new focused sandbox exercises the real parser against real Git ranges.
                python3() { printf '1\n'; }
                abort_deploy() { echo "abort" >> "$TRACE"; exit 1; }
                mysqldump() { printf '%s\n' "$BACKUP_OUTPUT"; }
                php() {
                    case "$2" in
                        migrate:status) printf '%s\n' "$STATUS_OUTPUT"; return "$STATUS_EXIT" ;;
                        migrate) echo migrate >> "$TRACE"; return "$MIGRATE_EXIT" ;;
                    esac
                    return 99
                }
            """)
            tail = '\necho "ran=$MIGRATION_RAN" >> "$TRACE"\necho continued >> "$TRACE"\n'
            result = subprocess.run(
                ["bash", "-c", harness + block + tail],
                cwd=sandbox, text=True, capture_output=True,
                env={"PATH": os.environ["PATH"], "TRACE": str(trace), "STATUS_OUTPUT": status_output,
                     "STATUS_EXIT": str(status_exit), "MIGRATE_EXIT": str(migrate_exit),
                     "BACKUP_OUTPUT": backup_output},
            )
            calls = trace.read_text().splitlines() if trace.exists() else []
            return result, calls

    def test_failed_migration_aborts_before_any_later_deploy_step(self):
        result, calls = self._execute_isolated_migration("| No | 2026_10_13_x |", migrate_exit=1)
        self.assertNotEqual(0, result.returncode)
        self.assertEqual(["migrate", "abort"], calls)

    def test_backup_completion_failure_aborts_before_migration(self):
        result, calls = self._execute_isolated_migration(
            "| No | 2026_10_13_x |", backup_output="CREATE TABLE `fixture` (id int);"
        )
        self.assertNotEqual(0, result.returncode)
        self.assertEqual(["abort"], calls)

    def test_failed_migration_status_aborts_instead_of_skipping(self):
        result, calls = self._execute_isolated_migration("", status_exit=1)
        self.assertNotEqual(0, result.returncode)
        self.assertEqual(["abort"], calls)

    def test_successful_migration_marks_ran_and_continues(self):
        result, calls = self._execute_isolated_migration("2026_10_13_x .... Pending", migrate_exit=0)
        self.assertEqual(0, result.returncode, result.stderr)
        self.assertEqual(["migrate", "ran=1", "continued"], calls)

    def test_no_pending_migration_skips_and_continues(self):
        result, calls = self._execute_isolated_migration("| Yes | 2026_10_13_x | 1 |")
        self.assertEqual(0, result.returncode, result.stderr)
        self.assertEqual(["ran=0", "continued"], calls)

    def test_migration_step_has_no_failure_swallowing_construct(self):
        block = self._migration_block()
        for construct in ("set +e", "MIGRATION_FAILED", "--force ||", "--force) ||", "migrate:status 2>/dev/null"):
            self.assertNotIn(construct, block)
        self.assertNotIn("MIGRATION_FAILED", self.workflow)
        self.assertIn("abort_deploy \"Migration 失敗", block)

    def test_success_markers_depend_on_the_deploy_step(self):
        deploy = self.workflow.split("      - name: Deploy\n", 1)[1].split("      - name: ", 1)[0]
        self.assertIn(self.MIGRATION_START, deploy)
        self.assertNotIn("continue-on-error", deploy)
        self.assertNotIn("set +e", deploy)
        after = self.workflow.split("      - name: Deploy\n", 1)[1].split("\n  deploy-incident:", 1)[0]
        steps = after.split("      - name: ")[1:]
        names = [step.split("\n", 1)[0] for step in steps]
        self.assertEqual(
            ["Checkout post-deploy verifier", "Verify production independently from the runner",
             "Record deployed and production-verified state", "Install the POP GitHub read token",
             "Summarize production verification failure"],
            names,
        )
        # No `if:` override: the runner verification and the success marker run only when
        # Deploy (and so migration, executor verification and smoke) succeeded.
        for step in steps[1:3]:
            self.assertNotRegex(step, r"(?m)^        if:")
            self.assertNotIn("continue-on-error", step)
        self.assertNotRegex(steps[3], r"(?m)^        if:")  # the read token is installed only after verification
        self.assertIn("if: ${{ failure() && steps.deploy.outcome != 'skipped' }}", steps[4])


class R3AutoActivationTest(unittest.TestCase):
    """Founder 2026-10-21（二）之二: an R3-only range activates through production-auto."""

    BILLING = "backend/app/Http/Controllers/BillingController.php"
    MIGRATION = "backend/database/migrations/2026_10_21_000000_add_note_to_invoices.php"

    @staticmethod
    def _diff(path, removed, added):
        return f"diff --git a/{path} b/{path}\n+++ b/{path}\n@@ -20,1 +20,1 @@\n-{removed}\n+{added}\n"

    def _record(self, number, path, patch=None, risk=3, tier=3):
        if patch is None:
            patch = self._diff(path, "return response()->json(['payment_status' => $status]);",
                               "return response()->json(['payable_amount' => calculateCharge($course)]);")
        return {"number": number, "merged_at": "2026-10-21T01:00:00Z", "paths": [path], "patch": patch,
                "patch_complete": True, "declared_risk": risk, "declared_tier": tier}

    REVIEW_OK = {"ok": True, "reason": "final-head Codex review with no open threads on #4400"}

    def _decide(self, records, rollback_evidence=True, range_paths=None, event_name="workflow_run",
                review=REVIEW_OK, freeze_reason=None, renamed=False):
        if range_paths is None:
            range_paths = [path for record in records for path in record["paths"]]
        return decide_r3_auto_activation(records, event_name=event_name,
                                         rollback_evidence=rollback_evidence, range_paths=range_paths,
                                         review=review, freeze_reason=freeze_reason, renamed=renamed)

    def test_a_rename_out_of_a_protected_path_keeps_the_founder_gate(self):
        # #4359 review: the rename source is classified, not only the destination.
        moved = "backend/app/Services/BillingGuard.php"
        for source, label in (("backend/app/Http/Middleware/BillingGuard.php", "identity/credential"),
                              ("backend/app/Console/Commands/RepairBilling.php", "production data repair"),
                              (self.MIGRATION, "migration")):
            with self.subTest(source=source):
                record = self._record(4410, moved, self._diff(moved, "$a = 1;", "$a = 2;"))
                record["paths"] = [moved, source]
                result = self._decide([record], range_paths=[moved, source])
                self.assertFalse(result["ok"])
                self.assertIn(label, result["reason"])

    def test_an_application_pr_that_also_changes_the_control_plane_keeps_the_founder_gate(self):
        # #4359 review: e.g. the production SSH trust action rides an application PR.
        record = self._record(4411, self.BILLING)
        record["paths"] = [self.BILLING, ".github/actions/production-ssh-trust/action.yml"]
        result = self._decide([record], range_paths=record["paths"])
        self.assertFalse(result["ok"])
        self.assertIn("deploy execution", result["reason"])

    def test_deploy_execution_paths_anywhere_in_the_range_keep_the_founder_gate(self):
        # Adversarial review on #4359: a separate control-plane PR can change what the deploy runs or trusts.
        billing = self._record(4400, self.BILLING)
        for path in ("scripts/governance/gh_api_retry.py", ".github/actions/production-ssh-trust/action.yml",
                     "scripts/production-deploy/write_manifest.py", "scripts/post-deploy-verify.py",
                     "scripts/post-merge-smoke.sh", "scripts/write-deployment-manifest.py",
                     "scripts/verify-db-backup.sh", "scripts/deploy-storage-perms.sh",
                     "scripts/smoke-api.sh", "scripts/smoke-auth-lib.sh"):
            with self.subTest(path=path):
                result = self._decide([billing], range_paths=[self.BILLING, path])
                self.assertFalse(result["ok"])
                # post-deploy-verify.py is gate policy itself since #4560 (review F5), held even earlier.
                self.assertRegex(result["reason"], r"deploy execution|gate policy or deploy workflow")
        # Other workflows do not hold by path; the caller requires final-head review of every PR instead.
        self.assertTrue(self._decide([billing], range_paths=[self.BILLING, ".github/workflows/ci.yml"])["ok"])

    def test_every_script_the_remote_deploy_runs_is_a_deploy_execution_path(self):
        # Drift guard: a new script called by pi-remote-deploy.sh must join _R3_EXECUTION_*.
        remote = "".join((ROOT / f).read_text(encoding="utf-8") for f in (
            "scripts/production-deploy/pi-remote-deploy.sh", "scripts/post-merge-smoke.sh", "scripts/post-deploy-verify.py"))
        called = {m.removeprefix("/home/admin/") for m in re.findall(r"(?:/home/admin/)?scripts/[A-Za-z0-9_./-]+", remote)}
        called |= {f"scripts/{name}" for name in re.findall(r"\$SCRIPT_DIR/([A-Za-z0-9_.-]+)", remote)}
        self.assertTrue(called)
        for path in sorted(called):
            with self.subTest(path=path):
                result = self._decide([self._record(4400, self.BILLING)], range_paths=[self.BILLING, path])
                self.assertFalse(result["ok"])

    def test_test_files_are_not_identity_paths(self):
        # Codex on #4359: a regression test named after a guard is not a production identity boundary.
        billing = self._record(4400, self.BILLING)
        for path in ("backend/tests/Unit/ScheduleGuardSummaryTest.php", "frontend/src/lib/__tests__/authRole.test.js",
                     "frontend/e2e/login.spec.js"):
            with self.subTest(path=path):
                self.assertTrue(self._decide([billing], range_paths=[self.BILLING, path])["ok"])

    def test_guardian_paths_still_match_the_other_identity_terms(self):
        for path in ("backend/app/Services/GuardianAuthService.php", "backend/app/Http/Controllers/guardian_login.php"):
            with self.subTest(path=path):
                result = self._decide([self._record(4417, path, self._diff(path, "$a = 1;", "$a = 2;"))])
                self.assertIn("identity/credential", result["reason"])

    def test_identity_paths_and_effects_outside_the_reviewer_list_keep_the_founder_gate(self):
        # Adversarial review on #4359 (F1): nested Auth controllers, role services, role sync / forceFill.
        for path in ("backend/app/Http/Controllers/Api/AuthController.php", "backend/app/Services/AuthSessionService.php",
                     "backend/app/Services/RoleAssignment.php", "frontend/src/pages/LoginPage.vue",
                     "backend/app/Http/Controllers/UserAuthController.php", "backend/app/Services/StaffRoleSyncService.php"):
            with self.subTest(path=path):
                result = self._decide([self._record(4413, path, self._diff(path, "$a = 1;", "$a = 2;"))])
                self.assertFalse(result["ok"])
                self.assertIn("identity/credential", result["reason"])
        for code in ("$user->roles()->sync($ids);", "$user->forceFill(['role' => 'director'])->save();",
                     "$token = $user->createToken('x');", "Gate::define('x', fn () => true);"):
            with self.subTest(code=code):
                result = self._decide([self._record(4414, self.BILLING, self._diff(self.BILLING, "$a = 1;", code))])
                self.assertFalse(result["ok"])
                self.assertIn("authentication/privilege", result["reason"])

    def test_controller_local_authorization_changes_keep_the_founder_gate(self):
        # #4359 review: e.g. PaymentReportController::studentCampusRefusal widened to every campus.
        path = "backend/app/Http/Controllers/PaymentReportController.php"
        for removed, added in (
            ("if (!in_array($campusId, $request->attributes->get('auth_campus_ids', []), true)) {", "if (false) {"),
            ("return response()->json(['message' => 'Forbidden'], 403);", "// allowed"),
            ("if ($role !== 'super_admin') {", "if (true) {"),
        ):
            with self.subTest(removed=removed):
                result = self._decide([self._record(4416, path, self._diff(path, removed, added))])
                self.assertFalse(result["ok"])
                self.assertIn("authorization check changed", result["reason"])

    def test_a_range_with_a_rename_keeps_the_founder_gate(self):
        result = self._decide([self._record(4400, self.BILLING)], renamed=True)
        self.assertFalse(result["ok"])
        self.assertIn("rename", result["reason"])
        # Unknown rename state fails closed (adversarial review R3).
        unknown = decide_r3_auto_activation([self._record(4400, self.BILLING)], event_name="workflow_run",
                                            rollback_evidence=True, range_paths=[self.BILLING],
                                            review=self.REVIEW_OK, freeze_reason=None)
        self.assertFalse(unknown["ok"])
        self.assertIn("rename", unknown["reason"])

    def test_guardian_is_not_an_identity_path(self):
        path = "backend/app/Models/Guardian.php"
        self.assertTrue(self._decide([self._record(4415, path, self._diff(path, "$a = 1;", "$a = 2;"))])["ok"])

    def test_route_file_changes_keep_the_founder_gate(self):
        # #4359 review: authorization middleware changes in api.php cannot be ruled out by the classifier.
        route = "backend/routes/api.php"
        patch = self._diff(route, "Route::get('x', [A::class, 'x'])->middleware('role:director');",
                           "Route::get('x', [A::class, 'x']);")
        self.assertFalse(self._decide([self._record(4412, route, patch)])["ok"])

    def test_actionable_rollback(self):
        self.assertTrue(has_actionable_rollback("**Rollback:** revert this PR"))
        self.assertTrue(has_actionable_rollback("Rollback: 正常 revert 後重新部署"))
        for body in ("Rollback: impossible; manual data repair required", "Rollback: cannot be undone",
                     "Rollback: 無法回復", "Rollback: n/a", "Rollback: tbd", "no rollback line",
                     "Rollback: keep the new data", "Rollback: can’t be undone", "Rollback: not undoable",
                     "<!-- Rollback: revert this PR -->\nRollback: n/a", "```\nRollback: revert this PR\n```"):
            with self.subTest(body=body):
                self.assertFalse(has_actionable_rollback(body))

    def test_missing_final_head_review_or_a_freeze_keeps_the_founder_gate(self):
        records = [self._record(4400, self.BILLING)]
        self.assertTrue(self._decide(records)["ok"])
        for review in (None, {"ok": False, "reason": "PR #4400: open review threads 1"}, {"ok": "yes"}):
            with self.subTest(review=review):
                self.assertFalse(self._decide(records, review=review)["ok"])
        frozen = self._decide(records, freeze_reason="main CI is red (run 1: failure)")
        self.assertFalse(frozen["ok"])
        self.assertIn("deploy freeze", frozen["reason"])
        # Defaults fail closed: a caller that evaluates neither control gets a hold.
        self.assertFalse(decide_r3_auto_activation(records, event_name="workflow_run", rollback_evidence=True,
                                                   range_paths=[self.BILLING])["ok"])

    def test_unresolved_threads_match_the_land_queue_rule(self):
        page = lambda nodes, more=False: {"nodes": nodes, "pageInfo": {"hasNextPage": more}}
        thread = lambda resolved, replies: {"isResolved": resolved, "comments": {"totalCount": replies}}
        self.assertEqual(unresolved_review_threads(page([])), 0)
        self.assertEqual(unresolved_review_threads(page([thread(True, 2)])), 0)
        self.assertEqual(unresolved_review_threads(page([thread(True, 1), thread(False, 3)])), 2)
        self.assertIsNone(unresolved_review_threads(page([], more=True)))
        self.assertIsNone(unresolved_review_threads(page([{"isResolved": True}])))
        self.assertIsNone(unresolved_review_threads(None))

    def test_final_head_review_requires_codex_on_the_merged_head_and_no_open_threads(self):
        head = "a" * 40
        summary = ("<!-- codex-pull-request-review-summary -->\n"
                   f"✅ **Completed** <relative-time datetime=\"2026-10-21T01:00:00Z\">x</relative-time> | `{head[:7]}`")
        codex = {"login": "chatgpt-codex-connector[bot]"}
        threads = {"nodes": [], "pageInfo": {"hasNextPage": False}}

        def run(reactions, conn=threads):
            def api(path, *extra):
                if path.endswith("/pulls/4400"):
                    return {"head": {"sha": head}}
                if "/issues/4400/comments" in path:
                    return [[{"user": codex, "body": summary}]]
                if "/reactions" in path:
                    return [reactions]
                return [[]]
            graphql = lambda query: {"data": {"repository": {"pullRequest": {"reviewThreads": conn}}}}
            return final_head_review_evidence(repo="o/r", pr_numbers=["4400"], api=api, graphql=graphql)

        thumbs = [{"user": codex, "content": "+1", "created_at": "2026-10-21T02:00:00Z"}]
        self.assertTrue(run(thumbs)["ok"])
        self.assertFalse(run([])["ok"])
        self.assertFalse(run(thumbs, {"nodes": [{"isResolved": False, "comments": {"totalCount": 1}}],
                                      "pageInfo": {"hasNextPage": False}})["ok"])
        self.assertFalse(run(thumbs, None)["ok"])

    def test_deploy_freeze_stops_the_line_on_red_ci_or_a_failed_deploy(self):
        def api_for(ci, deploy_job):
            def api(path, *extra):
                if "/workflows/ci.yml/runs" in path:
                    return {"workflow_runs": [{"id": 9, "name": "CI — PHPUnit Tests", "conclusion": "cancelled", "event": "push"}]
                            + [{"id": 8, "name": "CI — PHPUnit Tests", "conclusion": c, "event": "workflow_dispatch"} for c in ci]}
                if "/workflows/deploy.yml/runs" in path:
                    return {"workflow_runs": [{"id": 2}, {"id": 1}]}
                if path.endswith("/runs/2/jobs?per_page=100"):
                    return {"jobs": [{"name": "Deploy to Production", "conclusion": "skipped"}]}
                return {"jobs": [{"name": "Deploy to Production", "conclusion": deploy_job,
                                  "completed_at": "2026-10-28T01:00:00Z", "steps": [{"name": "Deploy", "conclusion": deploy_job}]}]}
            return api
        self.assertIsNone(deploy_freeze_reason(repo="o/r", api=api_for(["success"], "success")))
        self.assertIn("main CI is red", deploy_freeze_reason(repo="o/r", api=api_for(["failure"], "success")))
        self.assertIn("unknown", deploy_freeze_reason(repo="o/r", api=api_for([], "success")))
        self.assertIn("stop the line", deploy_freeze_reason(repo="o/r", api=api_for(["success"], "failure")))
        self.assertIn("unknown", deploy_freeze_reason(repo="o/r", api=api_for(["success"], "skipped")))
        # A pull_request run on a branch named main must not mask a red main run (adversarial review F7).
        def masked(path, *extra):
            if "/workflows/ci.yml/runs" in path:
                return {"workflow_runs": [{"id": 10, "name": "CI — PHPUnit Tests", "conclusion": "success", "event": "pull_request"},
                                          {"id": 8, "name": "CI — PHPUnit Tests", "conclusion": "failure", "event": "push"}]}
            return api_for(["success"], "success")(path, *extra)
        self.assertIn("main CI is red", deploy_freeze_reason(repo="o/r", api=masked))

    def test_deploy_freeze_uses_the_newest_deploy_job_by_completion_time(self):
        # Codex on #4359: an older run re-run after a newer successful deploy must still freeze.
        def api(path, *extra):
            if "/workflows/ci.yml/runs" in path:
                return {"workflow_runs": [{"id": 8, "name": "CI — PHPUnit Tests", "conclusion": "success", "event": "push"}]}
            if "/workflows/deploy.yml/runs" in path:
                return {"workflow_runs": [{"id": 20}, {"id": 10}]}  # newest run first
            if "/runs/20/" in path:
                return {"jobs": [{"name": "Deploy to Production", "conclusion": "success", "completed_at": "2026-10-28T01:00:00Z",
                                  "steps": [{"name": "Deploy", "conclusion": "success"}]}]}
            return {"jobs": [{"name": "Deploy to Production", "conclusion": "failure", "completed_at": "2026-10-28T02:00:00Z",
                              "steps": [{"name": "Deploy", "conclusion": "failure"}]}]}
        self.assertIn("run 10", deploy_freeze_reason(repo="o/r", api=api))

    def test_a_failed_deploy_freezes_while_its_run_is_still_open(self):
        # #4560 review: the incident job keeps the failed run in progress after the executor slot is released.
        def api(path, *extra):
            if "/workflows/ci.yml/runs" in path:
                return {"workflow_runs": [{"id": 8, "name": "CI — PHPUnit Tests", "conclusion": "success", "event": "push"}]}
            if "/workflows/deploy.yml/runs" in path:
                if "status=completed" in path:
                    return {"workflow_runs": [{"id": 10}]}
                return {"workflow_runs": [{"id": 30, "status": "in_progress"}, {"id": 10}]}
            if "/runs/30/" in path:
                return {"jobs": [{"name": "Deploy to Production", "conclusion": "failure", "completed_at": "2026-10-28T02:00:00Z",
                                  "steps": [{"name": "Deploy", "conclusion": "failure"}]},
                                 {"name": "Record failed deploy", "status": "queued", "conclusion": None}]}
            return {"jobs": [{"name": "Deploy to Production", "conclusion": "success", "completed_at": "2026-10-28T01:00:00Z",
                              "steps": [{"name": "Deploy", "conclusion": "success"}]}]}
        self.assertIn("run 30", deploy_freeze_reason(repo="o/r", api=api))

    def test_a_job_that_failed_before_the_executor_step_does_not_freeze(self):
        # #4560 review F1: a stale-target refusal or GO recheck fails the job with the Deploy step skipped.
        def api(path, *extra):
            if "/workflows/ci.yml/runs" in path:
                return {"workflow_runs": [{"id": 8, "name": "CI — PHPUnit Tests", "conclusion": "success", "event": "push"}]}
            if "/workflows/deploy.yml/runs" in path:
                return {"workflow_runs": [{"id": 20}, {"id": 10}]}
            if "/runs/20/" in path:
                return {"jobs": [{"name": "Deploy to Production", "conclusion": "failure", "completed_at": "2026-10-28T02:00:00Z",
                                  "steps": [{"name": "Production executor refused stale target", "conclusion": "failure"},
                                            {"name": "Deploy", "conclusion": "skipped"}]}]}
            return {"jobs": [{"name": "Deploy to Production", "conclusion": "success", "completed_at": "2026-10-28T01:00:00Z",
                              "steps": [{"name": "Deploy", "conclusion": "success"}]}]}
        self.assertIsNone(deploy_freeze_reason(repo="o/r", api=api))

    def test_a_train_superseded_at_founder_approval_does_not_freeze(self):
        # #4775: a newer train cancels the waiting one; its deploy job never got a runner and ran no step.
        def api(path, *extra):
            if "/workflows/ci.yml/runs" in path:
                return {"workflow_runs": [{"id": 8, "name": "CI — PHPUnit Tests", "conclusion": "success", "event": "push"}]}
            if "/workflows/deploy.yml/runs" in path:
                return {"workflow_runs": [{"id": 20}, {"id": 10}]}
            if "/runs/20/" in path:
                return {"jobs": [{"name": "Deploy to Production", "conclusion": "cancelled", "completed_at": "2026-10-28T02:00:00Z",
                                  "steps": [], "runner_name": None}]}
            return {"jobs": [{"name": "Deploy to Production", "conclusion": "success", "completed_at": "2026-10-28T01:00:00Z",
                              "steps": [{"name": "Deploy", "conclusion": "success"}], "runner_name": "r1"}]}
        self.assertIsNone(deploy_freeze_reason(repo="o/r", api=api))

    def test_a_cancelled_deploy_that_had_a_runner_still_freezes(self):
        # Only the empty-steps + no-runner shape is proof; a job that started may have reached the Pi.
        for job in ({"steps": [], "runner_name": "r2"}, {"steps": [{"name": "Set up job", "conclusion": "success"}], "runner_name": None},
                    {"steps": []}):
            def api(path, *extra, job=job):
                if "/workflows/ci.yml/runs" in path:
                    return {"workflow_runs": [{"id": 8, "name": "CI — PHPUnit Tests", "conclusion": "success", "event": "push"}]}
                if "/workflows/deploy.yml/runs" in path:
                    return {"workflow_runs": [{"id": 20}]}
                return {"jobs": [{"name": "Deploy to Production", "conclusion": "cancelled", "completed_at": "2026-10-28T02:00:00Z", **job}]}
            self.assertIn("run 20", deploy_freeze_reason(repo="o/r", api=api), job)

    def test_freeze_reads_only_runs_updated_after_the_newest_deploy_but_catches_a_later_rerun(self):
        # #4560 review N5/N6: skip runs that cannot hold a newer deploy; an old run re-run later is still read.
        read = []
        def api(path, *extra):
            if "/workflows/ci.yml/runs" in path:
                return {"workflow_runs": [{"id": 8, "name": "CI — PHPUnit Tests", "conclusion": "success", "event": "push"}]}
            if "/workflows/deploy.yml/runs" in path:
                return {"workflow_runs": [{"id": 30, "updated_at": "2026-10-28T03:00:00Z"},
                                          {"id": 20, "updated_at": "2026-10-28T00:30:00Z"},
                                          {"id": 10, "updated_at": "2026-10-28T05:00:00Z"}]}  # an old run re-run later
            run = int(path.split("/runs/")[1].split("/")[0])
            read.append(run)
            ok = {30: ("success", "2026-10-28T03:00:00Z"), 10: ("failure", "2026-10-28T05:00:00Z")}.get(run, ("failure", "2026-10-28T00:30:00Z"))
            return {"jobs": [{"name": "Deploy to Production", "conclusion": ok[0], "completed_at": ok[1],
                              "steps": [{"name": "Deploy", "conclusion": ok[0]}]}]}
        self.assertIn("run 10", deploy_freeze_reason(repo="o/r", api=api))
        self.assertEqual([30, 10], read)  # run 20 last changed before the 03:00 deploy: not read

    def test_a_failed_job_without_step_data_still_freezes(self):
        # Security review on #4560: no positive proof that the executor was skipped = it may have run.
        def api(path, *extra):
            if "/workflows/ci.yml/runs" in path:
                return {"workflow_runs": [{"id": 8, "name": "CI — PHPUnit Tests", "conclusion": "success", "event": "push"}]}
            if "/workflows/deploy.yml/runs" in path:
                return {"workflow_runs": [{"id": 20}]}
            return {"jobs": [{"name": "Deploy to Production", "conclusion": "failure", "completed_at": "2026-10-28T02:00:00Z"}]}
        self.assertIn("stop the line", deploy_freeze_reason(repo="o/r", api=api))

    def test_deploy_freeze_looks_past_skipped_runs_within_a_bounded_window(self):
        # #4359 review: most deploy.yml runs skip the deploy job; look past them, but bounded (job deadline).
        def api(path, *extra):
            if "/workflows/ci.yml/runs" in path:
                return {"workflow_runs": [{"id": 8, "name": "CI — PHPUnit Tests", "conclusion": "success", "event": "push"}]}
            if "/workflows/deploy.yml/runs" in path:
                page = int(path.rsplit("page=", 1)[1])
                return {"workflow_runs": [{"id": page * 1000 + i} for i in range(100)]}
            run = int(path.split("/runs/")[1].split("/")[0])
            ran = run == real_run
            return {"jobs": [{"name": "Deploy to Production", "conclusion": "success" if ran else "skipped",
                              "completed_at": "2026-10-28T01:00:00Z",
                              "steps": [{"name": "Deploy", "conclusion": "success" if ran else "skipped"}]}]}
        real_run = 1000 + 97  # the 98th run back, after 97 skipped ones
        self.assertIsNone(deploy_freeze_reason(repo="o/r", api=api))
        real_run = 3000 + 3  # a quiet stretch (#4560 review F8): later pages are read when page 1 has no deploy
        self.assertIsNone(deploy_freeze_reason(repo="o/r", api=api))
        real_run = 4000 + 3  # beyond the window: unknown, so frozen
        self.assertIn("state unknown", deploy_freeze_reason(repo="o/r", api=api))

    def test_all_r3_billing_range_with_green_ci_activates_automatically(self):
        records = [self._record(4400, self.BILLING),
                   self._record(4401, "backend/app/Services/SessionDeduction/Deducter.php")]
        # Today this range waits for the Founder reviewer...
        provenance = classify_activation_provenance(records)
        decision = decide_activation(
            event_name="workflow_run", deployable=True, classifier_available=True, machine_validated=True,
            machine_tier=provenance["tier_name"], declared_risk="R3", declared_tier="T3",
            protected_activation=provenance["protected_activation"], ci_success=True, rollback_evidence=True)
        self.assertEqual(decision["decision"], "awaiting-activation")
        # ...and now activates with no click, on a merge run and on a release train alike.
        for event in ("workflow_run", "repository_dispatch", "schedule"):
            with self.subTest(event=event):
                result = self._decide(records, event_name=event)
                self.assertTrue(result["ok"], result["reason"])
        self.assertFalse(self._decide(records, event_name="workflow_dispatch")["ok"])
        self.assertTrue(auto_environment_is_valid(event_name="workflow_run", phase="", mode="auto-r3",
                                                  go_evidence="verified", branch_names=["main"]))
        self.assertFalse(auto_environment_is_valid(event_name="workflow_run", phase="", mode="auto-r3",
                                                   go_evidence="missing", branch_names=["main"]))

    def test_declared_r3_on_t2_code_activates_automatically(self):
        patch = self._diff("frontend/src/pages/Home.vue", "<p>a</p>", "<p>b</p>")
        self.assertTrue(self._decide([self._record(4402, "frontend/src/pages/Home.vue", patch)])["ok"])

    def test_range_with_a_migration_still_waits_for_the_founder(self):
        migration = self._record(4403, self.MIGRATION, "diff --git a/x b/x\n+Schema::table('invoices', fn () => null);\n")
        for records in ([migration], [self._record(4400, self.BILLING), migration]):
            with self.subTest(n=len(records)):
                result = self._decide(records)
                self.assertFalse(result["ok"])
                self.assertIn("migration", result["reason"])

    def test_data_repair_identity_and_control_plane_effects_still_wait(self):
        cases = {
            "backend/app/Console/Commands/RepairInvoices.php": "production data repair",
            "backend/app/Http/Controllers/Auth/LoginController.php": "identity/credential",
            "backend/app/Http/Middleware/CheckRole.php": "identity/credential",
            "backend/app/Services/PasswordResetService.php": "identity/credential",
        }
        for path, label in cases.items():
            with self.subTest(path=path):
                result = self._decide([self._record(4404, path, self._diff(path, "$a = 1;", "$a = 2;"))])
                self.assertFalse(result["ok"])
                self.assertIn(label, result["reason"])
        auth = self._diff(self.BILLING, "$a = 1;", "$user->assignRole($role);")
        self.assertIn("authentication/privilege", self._decide([self._record(4405, self.BILLING, auth)])["reason"])

    def test_incomplete_or_invalid_evidence_still_waits(self):
        billing = self._record(4400, self.BILLING)
        self.assertFalse(self._decide([billing], rollback_evidence=False)["ok"])
        self.assertFalse(decide_r3_auto_activation([billing], event_name="workflow_run",
                                                   rollback_evidence=True, range_paths=None)["ok"])
        self.assertFalse(self._decide([billing], range_paths=[self.BILLING, "scripts/governance/autonomy_gate.py"])["ok"])
        self.assertFalse(self._decide([billing], range_paths=[self.BILLING, ".github/workflows/deploy.yml"])["ok"])
        self.assertFalse(self._decide([self._record(4400, self.BILLING, risk=2, tier=2)])["ok"])  # understated
        self.assertFalse(self._decide([dict(billing, patch_complete=False)])["ok"])
        self.assertFalse(self._decide([])["ok"])
        uninspectable = self._record(4406, "frontend/src/pages/BillingStatus.vue", "")
        self.assertFalse(self._decide([uninspectable])["ok"])

    def test_r0_r2_ranges_are_not_turned_into_auto_r3(self):
        patch = self._diff("frontend/src/pages/Home.vue", "<p>a</p>", "<p>b</p>")
        result = self._decide([self._record(4407, "frontend/src/pages/Home.vue", patch, risk=1, tier=1)])
        self.assertFalse(result["ok"])

    def test_workflow_wiring_fails_closed_and_keeps_founder_gate_for_held_ranges(self):
        workflow = WORKFLOW.read_text(encoding="utf-8")
        classify = workflow[workflow.index("  classify-activation:\n"):workflow.index("  release-state:\n")]
        r3 = classify[classify.index('r3 = {"ok": False, "reason": "not evaluated"}'):]
        self.assertIn('if mode == "awaiting-activation" and approval_eligible and freeze_now is None:', r3)
        self.assertIn("for gate in (trusted_r3_gate, target_r3_gate)", r3)
        self.assertIn('r3 = next((result for result in r3_results if not result["ok"]), r3_results[0])', r3)
        self.assertIn('r3 = {"ok": False, "reason": f"R3 auto evidence unavailable ({type(exc).__name__})"}', r3)
        self.assertIn('mode, reason, approval_eligible = "auto-r3", r3["reason"], False', r3)
        self.assertIn("review=review, freeze_reason=freeze,", r3)
        self.assertIn("rollback_evidence=r3_rollback,", r3)
        self.assertIn("renamed=range_renamed,", r3)
        # Final-head review covers every PR in the range, and the recheck re-reads that same list.
        self.assertIn('r3_review_prs = sorted(range_prs | {str(pr["number"]) for pr in provenance["application_prs"]}, key=int)', r3)
        self.assertIn("range_prs.add(str(pr_number))", classify)
        self.assertLess(classify.index("range_prs.add(str(pr_number))"), classify.index("if pr_number in seen_reconciled_prs:"))
        self.assertIn("PR_NUMBERS: ${{ needs.classify-activation.outputs.r3_review_prs }}", workflow)
        self.assertIn("    timeout-minutes: 10 #", classify)
        self.assertLess(r3.index("has_actionable_rollback("), r3.index("r3_results = ["))
        # A capped compare (more than 250 commits) never reaches classification.
        self.assertIn('if comparison.get("total_commits") != len(comparison.get("commits") or []):', classify)
        self.assertIn('item.get("previous_filename")) if p]', classify)
        self.assertLess(r3.index("final_head_review_evidence("), r3.index("r3_results = ["))
        self.assertLess(r3.index("deploy_freeze_reason("), r3.index("r3_results = ["))
        self.assertLess(r3.index('"auto-r3"'), r3.index("emit(mode,"))
        # A classifier exception emits awaiting-activation before any R3 evaluation.
        except_block = classify[classify.index("          except Exception as exc:\n              # Keep fail-closed"):]
        self.assertNotIn("auto-r3", except_block)
        self.assertIn('"awaiting-activation"', except_block)
        auto = workflow[workflow.index("  production-auto:\n"):workflow.index("  deploy:\n")]
        self.assertIn("(needs.classify-activation.outputs.mode == 'auto-r3' && needs.classify-activation.outputs.r3_evidence == 'verified')", auto)
        deploy = workflow[workflow.index("  deploy:\n"):]
        self.assertIn("(needs.classify-activation.outputs.mode == 'auto-r3' && needs.classify-activation.outputs.r3_evidence == 'verified' && needs.production-auto.result == 'success')", deploy.split("\n")[3])
        self.assertEqual(deploy.count("needs.production-auto.result == 'success' && needs.classify-activation.outputs.mode != 'auto-r3'"), 1)
        # Freeze and final-head review are re-checked after the executor slot is held, before side effects.
        recheck = deploy[deploy.index("      - name: Recheck R3 auto controls before production side effects"):]
        self.assertIn("needs.classify-activation.outputs.mode == 'auto-r3'", recheck.split("\n")[1])
        self.assertIn("gate.deploy_freeze_reason(", recheck)
        self.assertIn("gate.final_head_review_evidence(", recheck)
        self.assertLess(deploy.index("Recheck R3 auto controls"), deploy.index("Checkout pinned SSH trust helper"))
        # Held ranges still go to the reviewer and the release train; auto-r3 never does.
        gate = workflow[workflow.index("  production-activation:\n"):workflow.index("  production-auto:\n")]
        self.assertNotIn("auto-r3", gate)
        kick = workflow[workflow.index("  release-train-kick:\n"):workflow.index("  production-activation:\n")]
        self.assertIn("needs.classify-activation.outputs.mode == 'awaiting-activation'", kick)
        self.assertNotIn("auto-r3", kick)


class FounderGoAutoActivationTest(unittest.TestCase):
    """Founder 1A (2026-10-07): no manual approve when every merged PR is R0-R2 or GO'd."""

    REPO = "jerry200176-png/AllTrue_System"
    DECL3 = "\nRisk-Class: R3\nAutonomy-Tier: T3"
    HEAD = "e" * 40

    def go(self, n=11, head=HEAD):
        return f"Founder GO: Jerry 2026-10-07 approves #{n} at {head}"

    def body3(self, go=None, rest=""):
        return (self.go() if go is None else go) + "\nRollback: revert this PR" + self.DECL3 + rest

    def _range(self, *numbers):
        commits = [{"sha": f"{n:040x}", "commit": {"message": f"feat: change (#{n})\n\nbody (#1)"}} for n in numbers]
        return {"total_commits": len(commits), "commits": commits}

    def _pr(self, n, body="Rollback: revert this PR\nRisk-Class: R1\nAutonomy-Tier: T1", **overrides):
        pr = {
            "number": n, "merge_commit_sha": f"{n:040x}", "merged_at": "2026-10-07T01:00:00Z",
            "last_edited_at": "2026-10-07T00:00:00Z", "last_editor": "jerry200176-png", "base": {"ref": "main"},
            "head": {"repo": {"full_name": self.REPO}}, "author_association": "OWNER", "body": body,
        }
        pr.update(overrides)
        return pr

    def _evidence(self, comparison, pulls, tiers, scope=lambda approved, sha: True):
        return founder_go_release_evidence(
            repo=self.REPO, comparison=comparison, fetch_pr=lambda n: pulls[n],
            effective_class=lambda sha, body: tiers.get(int(sha, 16)), scope_matches=scope,
        )

    def _one(self, body, tier=3, **overrides):
        return self._evidence(self._range(11), {11: self._pr(11, body, **overrides)}, {11: tier})

    def test_all_r0_r2_or_founder_go_activates_automatically(self):
        result = self._evidence(
            self._range(10, 11, 12),
            {10: self._pr(10, "no declaration needed at class 0"), 11: self._pr(11, self.body3()),
             12: self._pr(12, "Rollback: revert this PR\nRisk-Class: R2\nAutonomy-Tier: T2")},
            {10: 0, 11: 3, 12: 2},
        )
        self.assertTrue(result["ok"], result)
        # Codex P1/P2: R1 and R2 PRs in the range need the strict rollback line too.
        for tier in (1, 2):
            for body in ("Risk-Class: R2", "Rollback: impossible", "Rollback: revert this PR\nRollback: impossible",
                         "Rollback: revert", "Risk-Class: R2\nRollback: revert this PR",
                         "Rollback: revert this PR\nThe migration is irreversible."):
                with self.subTest(tier=tier, body=body):
                    result = self._evidence(self._range(11, 12), {11: self._pr(11, self.body3()), 12: self._pr(12, body)},
                                            {11: 3, 12: tier})
                    self.assertIn(f"R{tier} without rollback evidence", result["reason"])

    def test_go_is_only_the_exact_first_line_for_this_pr_and_head(self):
        bad = {
            "free text": "Founder GO: Jerry 2026-10-07 \"GO 11\"", "negated": self.go() + " (not approved)",
            "rejects": "Founder GO: Jerry 2026-10-07 rejects #11 at " + self.HEAD, "other PR": self.go(12),
            "impossible date": self.go().replace("2026-10-07", "2026-19-39"),
            "zero date": self.go().replace("2026-10-07", "2026-00-00"),
            "dated after the merge": self.go().replace("2026-10-07", "2026-10-08"),
            "bold": "**Founder GO:**" + self.go()[11:], "list item": "- " + self.go(), "quote": "> " + self.go(),
            "indented": "    " + self.go(), "leading blank line": "\n" + self.go(),
        }
        for name, first in bad.items():
            with self.subTest(name=name):
                self.assertEqual(self._one(self.body3(go=first))["missing"], [11])
        # Anywhere but line 1 (fences, comments, lazy blockquote continuation, raw HTML) never counts.
        for prefix in ("```\n", "<!--\n", "> quoted approval\n", "<pre>\n", "Risk-Class: R3\n"):
            with self.subTest(prefix=prefix):
                self.assertEqual(self._one(prefix + self.body3())["missing"], [11])
        self.assertTrue(self._one(self.body3(rest="\n```\ncode\n```"))["ok"])

    def test_go_needs_rollback_line_two_only_and_the_approved_scope(self):
        for body in (self.go() + self.DECL3, self.go() + "\nRollback: impossible" + self.DECL3,
                     self.go() + "\nRollback: revert this PR (impossible)" + self.DECL3,
                     self.body3(rest="\nRollback: impossible"), self.body3(rest="\nThe migration is irreversible."),
                     self.body3(rest="\n<!-- rollback: none -->")):
            with self.subTest(body=body):
                self.assertEqual(self._one(body)["missing"], [11])
        seen = []
        result = self._evidence(self._range(11), {11: self._pr(11, self.body3())}, {11: 3},
                                scope=lambda approved, sha: seen.append((approved, sha)) or False)
        self.assertEqual(result["missing"], [11])
        self.assertEqual(seen, [(self.HEAD, f"{11:040x}")])

    def test_effective_class_is_presubmits_validate_declaration_on_the_merged_diff(self):
        protected = [{"filename": ".github/workflows/deploy.yml", "patch": "@@ -1 +1 @@\n+x"}]
        docs = [{"filename": "docs/a.md", "patch": "@@ -1 +1 @@\n+x"}]
        paths, patch = [".github/workflows/deploy.yml"], "diff --git a/.github/workflows/deploy.yml b/.github/workflows/deploy.yml\n@@ -1 +1 @@\n+x"
        self.assertEqual(commit_effective_class(self.DECL3, protected), int(validate_declaration(self.DECL3, paths, patch)["effective_tier"][1]))
        self.assertEqual(commit_effective_class(self.DECL3, protected), 3)
        # A declaration below the machine class is presubmit-invalid: unknown, never lower.
        for body in ("Risk-Class: R0\nAutonomy-Tier: T0", "**Risk-Class:** R1\n**Autonomy-Tier:** T1", "", "Risk-Class: R1"):
            with self.subTest(body=body):
                self.assertIsNone(commit_effective_class(body, protected))
        # A declared R3 raises a low machine class (bold / odd spacing parsed like presubmit).
        for body in ("**Risk-Class:** R3  \n**Autonomy-Tier:** T3", "- Risk-Class :   R3\n- Autonomy-Tier:T3"):
            with self.subTest(body=body):
                self.assertEqual(commit_effective_class(body, docs), 3)
        renamed = [{"filename": "docs/moved.yml", "previous_filename": ".github/workflows/deploy.yml", "patch": "+x"}]
        self.assertIsNone(commit_effective_class("Risk-Class: R1\nAutonomy-Tier: T1", renamed))
        for files in (None, [], [{"filename": "backend/app/X.php"}], [{"filename": f"docs/{i}.md", "patch": "+x"} for i in range(300)]):
            with self.subTest(files=files):
                self.assertIsNone(commit_effective_class(self.DECL3, files))
        # Uncomputable class counts as R3 without a GO, even with a GO token.
        for tier in (None, "3", True, 7):
            with self.subTest(tier=tier):
                self.assertIn("counts as R3 without a GO", self._one(self.body3(), tier=tier)["reason"])

    def test_untrusted_mapping_or_post_merge_edit_fails_closed(self):
        cases = {
            "fork": {"head": {"repo": {"full_name": "someone/AllTrue_System"}}},
            "non-owner": {"author_association": "CONTRIBUTOR"}, "not merged": {"merged_at": None},
            "other base": {"base": {"ref": "release"}}, "other merge commit": {"merge_commit_sha": "f" * 40},
            "other number": {"number": 99}, "edited after merge": {"last_edited_at": "2026-10-07T02:00:00Z"},
            "edit time unknown": {"last_edited_at": "garbage"},
            "last edited by a bot": {"last_editor": "cursor"}, "last editor unknown": {"last_editor": None},
        }
        for name, overrides in cases.items():
            with self.subTest(name=name):
                self.assertEqual(self._one(self.body3(), **overrides)["missing"], [])
                self.assertFalse(self._one(self.body3(), **overrides)["ok"])
        pr = self._pr(11, self.body3())
        del pr["last_edited_at"]
        self.assertFalse(self._evidence(self._range(11), {11: pr}, {11: 3})["ok"])
        self.assertTrue(self._one(self.body3(), last_edited_at=None)["ok"])
        no_number = {"total_commits": 1, "commits": [{"sha": "a" * 40, "commit": {"message": "direct push"}}]}
        for comparison in (no_number, {"total_commits": 0, "commits": []}, dict(self._range(11), total_commits=300)):
            with self.subTest(comparison=comparison):
                self.assertFalse(self._evidence(comparison, {11: self._pr(11)}, {11: 1})["ok"])

    def _api(self, comparison, detail, pr, approved_files=None, edited=None, merged_mode=33188):
        sha = f"{11:040x}"

        def api(path):
            if path.endswith(f"/compare/{'1' * 40}...{'2' * 40}"):
                return comparison
            if "/compare/" in path:
                return {"files": approved_files if approved_files is not None else detail.get("files")}
            if path.endswith(f"/commits/{sha}"):
                return dict(detail, parents=[{"sha": "9" * 40}])
            return pr

        def graphql(query):
            if "entries" in query:
                mode = merged_mode if f'"{sha}:' in query else 33188
                return {"data": {"repository": {"p0": {"entries": [{"name": "run.sh", "mode": mode}]}}}}
            return {"data": {"repository": {"pullRequest": {
                "lastEditedAt": edited, "editor": {"login": "jerry200176-png"} if edited else None}}}}
        return dict(repo=self.REPO, base_sha="1" * 40, target_sha="2" * 40, api=api, graphql=graphql)

    def test_range_evaluation_fetches_its_own_evidence_and_fails_closed(self):
        comparison = dict(self._range(11), status="ahead")
        protected = {"files": [{"filename": "scripts/run.sh", "status": "modified", "sha": "b" * 40, "patch": "@@ -1 +1 @@\n+x"}]}
        renamed = {"files": [{"filename": "docs/moved.yml", "patch": "+x", "previous_filename": ".github/workflows/production-case-dump.yml"}]}
        migration = {"files": [{"filename": "backend/database/migrations/2026_x.php", "status": "added", "patch": "+x"}]}
        policy = {"files": [{"filename": "scripts/governance/autonomy_gate.py", "status": "modified", "patch": "+x"}]}
        good = self._pr(11, self.body3())
        self.assertTrue(evaluate_founder_go_range(**self._api(comparison, protected, good))["ok"])
        for name, kwargs in {
            "no GO": dict(comparison=comparison, detail=protected, pr=self._pr(11, "Risk-Class: R1\nAutonomy-Tier: T1")),
            "rename keeps protected source": dict(comparison=comparison, detail=renamed, pr=self._pr(11, "Risk-Class: R1\nAutonomy-Tier: T1")),
            "approved head had another effect": dict(comparison=comparison, detail=protected, pr=good,
                                                     approved_files=[{"filename": "scripts/run.sh", "status": "modified", "sha": "b" * 40, "patch": "@@ -1 +1 @@\n+y"}]),
            "same line at another hunk": dict(comparison=comparison, detail=protected, pr=good,
                                              approved_files=[{"filename": "scripts/run.sh", "status": "modified", "sha": "b" * 40, "patch": "@@ -9 +9 @@\n+x"}]),
            "behind (downgrade)": dict(comparison=dict(comparison, status="behind"), detail=protected, pr=good),
            "identical": dict(comparison=dict(comparison, status="identical"), detail=protected, pr=good),
            "no file list": dict(comparison=comparison, detail={}, pr=good),
            "missing patch": dict(comparison=comparison, detail={"files": [{"filename": "backend/app/X.php"}]}, pr=good),
            "300-file cap": dict(comparison=comparison, pr=good,
                                 detail={"files": [{"filename": f"docs/{i}.md", "patch": "+x"} for i in range(300)]}),
            "same patch, different blob (API-truncated patch)": dict(comparison=comparison, detail=protected, pr=good,
                approved_files=[dict(protected["files"][0], sha="c" * 40)]),
            "migration under a GO": dict(comparison=comparison, detail=migration, pr=good),
            "range changes the gate policy": dict(comparison=comparison, detail=policy, pr=good),
            "file mode changed after approval": dict(comparison=comparison, detail=protected, pr=good, merged_mode=33261),
            "body edited after merge": dict(comparison=comparison, detail=protected, pr=good, edited="2026-10-07T03:00:00Z"),
        }.items():
            with self.subTest(name=name):
                self.assertFalse(evaluate_founder_go_range(**self._api(**kwargs))["ok"])
        self.assertFalse(evaluate_founder_go_range(**dict(self._api(comparison, protected, good), base_sha="unknown"))["ok"])

        def boom(_path):
            raise RuntimeError("gh api failed")
        with self.assertRaises(RuntimeError):
            evaluate_founder_go_range(**dict(self._api(comparison, protected, good), api=boom))

    def test_deploy_executor_change_is_classified_exactly_like_a_deploy_yml_change(self):
        # #4051 moved the Pi executor out of deploy.yml. A change touching only it must keep every
        # protection a deploy.yml change has, including the reviewer-required Founder GO range check.
        import scripts.governance.autonomy_gate as gate

        executor = sorted(gate._DEPLOY_EXECUTOR_PATHS)
        self.assertEqual({"scripts/production-deploy/pi-remote-deploy.sh",
                          "scripts/production-deploy/render_pi_remote_deploy.py",
                          "scripts/post-deploy-verify.py"}, set(executor))  # #4560 review F5
        deploy = ".github/workflows/deploy.yml"
        patch = lambda path: f"diff --git a/{path} b/{path}\n@@ -1 +1 @@\n-echo old\n+echo new\n"
        for path in executor:
            with self.subTest(path=path):
                self.assertTrue((ROOT / path).is_file())
                self.assertIn(path, gate._GATE_POLICY_PATHS)
                for check in (is_control_plane_path, is_deployable_path, is_application_runtime_path,
                              is_production_activation_sensitive_path):
                    self.assertEqual(check(deploy), check(path), check.__name__)
                self.assertEqual(is_control_plane_only_paths([deploy]), is_control_plane_only_paths([path]))
                for classify in (classify_scope, classify_activation_scope):
                    expected = json.dumps(classify([deploy], patch(deploy)), sort_keys=True, default=str)
                    actual = json.dumps(classify([path], patch(path)), sort_keys=True, default=str)
                    self.assertEqual(expected, actual.replace(path, deploy), classify.__name__)
                self.assertEqual({k: v for k, v in machine_declaration([deploy]).items() if k != "reasons"},
                                 {k: v for k, v in machine_declaration([path]).items() if k != "reasons"})
                comparison = dict(self._range(11), status="ahead")
                good = self._pr(11, self.body3())
                for changed in (deploy, path):
                    detail = {"files": [{"filename": changed, "status": "modified", "sha": "b" * 40, "patch": "@@ -1 +1 @@\n+x"}]}
                    result = evaluate_founder_go_range(**self._api(comparison, detail, good))
                    self.assertFalse(result["ok"], changed)
                    self.assertIn("reviewer required", result["reason"], changed)

    def test_auto_environment_requires_verified_evidence_and_main_only(self):
        ok = dict(event_name="workflow_run", phase="", mode="auto-founder-go", go_evidence="verified", branch_names=["main"])
        self.assertTrue(auto_environment_is_valid(**ok))
        self.assertTrue(auto_environment_is_valid(**dict(ok, event_name="workflow_dispatch", phase="release-train", mode="auto")))
        for bad in (
            {"go_evidence": "missing"}, {"go_evidence": ""}, {"mode": "awaiting-activation"}, {"mode": "manual"},
            {"branch_names": []}, {"branch_names": ["main", "release"]},
            {"event_name": "workflow_dispatch", "phase": "application-deploy"}, {"event_name": "push"},
        ):
            with self.subTest(bad=bad):
                self.assertFalse(auto_environment_is_valid(**dict(ok, **bad)))

    def test_workflow_wiring_fails_closed_and_rechecks_before_side_effects(self):
        workflow = read_deploy_workflow()
        classify = workflow[workflow.index("  classify-activation:\n"):workflow.index("  release-state:\n")]
        self.assertIn("ref: ${{ needs.detect-deployable.outputs.runtime_base_sha }}\n          path: trusted-policy", classify)
        self.assertIn("for gate in (trusted, target_gate)", classify)
        self.assertIn('go = next((result for result in results if not result["ok"]), results[0])', classify)
        self.assertIn('go = {"ok": False, "missing": [], "reason": f"Founder GO evidence unavailable ({type(exc).__name__})"}', classify)
        # Founder Q1 A: a GO line never turns an R3 (awaiting-activation) range into auto.
        self.assertNotIn('mode, reason = "auto-founder-go"', classify)
        job = workflow[workflow.index("  production-auto:\n"):workflow.index("  deploy:\n")]
        self.assertIn("needs.classify-activation.outputs.go_evidence == 'verified'", job.split("\n")[6])
        self.assertIn("environment:\n      name: production-auto", job)
        self.assertNotIn("from scripts.governance.autonomy_gate import", job)
        deploy = workflow[workflow.index("  deploy:\n"):]
        self.assertIn("needs.classify-activation.outputs.go_evidence == 'verified' && needs.production-auto.result == 'success'",
                      deploy.split("\n")[3])
        # The GO is re-fetched under both policies before the first production side effect.
        self.assertLess(deploy.index('for root in ("gate-trusted", "gate-target"):'), deploy.index("- name: Setup SSH"))
        self.assertIn("Founder GO evidence no longer holds", deploy)
        self.assertEqual(workflow.count("environment:\n      name: production-activation"), 2)


class AutonomousMergeWorkflowContractTest(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        cls.workflow = AUTOMERGE_WORKFLOW.read_text(encoding="utf-8")

    def test_uses_pull_request_target_and_base_revision(self):
        self.assertIn("pull_request_target:", self.workflow)
        self.assertIn("pull_request.base.sha", self.workflow)
        self.assertIn("head.repo.full_name == github.repository", self.workflow)

    def test_only_machine_eligible_prs_get_server_side_auto_merge(self):
        self.assertIn("classify_scope", self.workflow)
        self.assertIn("gh pr merge \"$PR_NUMBER\" --repo \"$REPO\" --auto --squash --delete-branch", self.workflow)
        self.assertIn("decision=hold", self.workflow)
        self.assertIn("outputs.decision == 'auto'", self.workflow)
        self.assertIn("contents: write", self.workflow)
        self.assertIn("pull-requests: write", self.workflow)

    def test_auto_merge_workflow_does_not_reference_protected_environment(self):
        self.assertNotIn("production-activation", self.workflow)

    def test_auto_merge_rechecks_head_sha_before_side_effect(self):
        self.assertIn("CURRENT_HEAD_SHA", self.workflow)
        self.assertIn("PR head changed before auto-merge; fail closed", self.workflow)


class BugPhaseATriageWorkflowContractTest(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        cls.workflow = BUG_TRIAGE_WORKFLOW.read_text(encoding="utf-8")

    def test_accepts_persisted_comment_model_and_idempotent_result(self):
        self.assertIn("$commentSucceeded = ($comment[\"ok\"] ?? false) || isset($comment[\"id\"]) || ($comment[\"skipped\"] ?? false);", self.workflow)
        self.assertIn("if (!$commentSucceeded)", self.workflow)
        self.assertNotIn('if (!($comment["ok"] ?? false))', self.workflow)


def _load_post_deploy_verify():
    import importlib.util

    spec = importlib.util.spec_from_file_location("post_deploy_verify", ROOT / "scripts" / "post-deploy-verify.py")
    module = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(module)
    return module


class PostDeployVerifyRollbackTest(unittest.TestCase):
    """Founder 2026-10-14: verify after activation, roll back automatically, never under a migration."""

    TARGET = "a" * 40
    PREV = "b" * 40
    START = 'echo "=== [6/7]'

    @classmethod
    def setUpClass(cls):
        cls.pdv = _load_post_deploy_verify()
        cls.workflow = read_deploy_workflow()

    def fake_fetch(self, responses):
        calls = []

        def fetch(url, timeout, insecure):
            calls.append(url)
            path = url.split("daan.test", 1)[1].split("?", 1)[0]
            value = responses[path]
            if isinstance(value, Exception):
                raise value
            return value

        return fetch, calls

    def args(self, **overrides):
        values = dict(base_url="https://daan.test", health_path=None, expect_backend_sha=self.TARGET,
                      expect_frontend_sha=None, attempts=3, interval=0, timeout=1, insecure=False, deadline=150)
        values.update(overrides)
        return type("Args", (), values)

    def healthy(self, backend=None, frontend=None):
        manifest = {"backend_sha": backend or self.TARGET, "frontend_sha": frontend}
        return {
            "/api/health": (200, b'{"ok":true}'),
            "/api/v1/health": (200, b'{"status":"ok"}'),
            "/deployment.json": (200, json_bytes(manifest)),
        }

    def test_verify_passes_on_health_and_exact_backend_identity(self):
        fetch, calls = self.fake_fetch(self.healthy())
        self.assertEqual(0, self.pdv.verify(self.args(), fetch=fetch, sleep=lambda _: None))
        self.assertEqual(3, len(calls))  # one attempt: two health paths + manifest

    def test_verify_retries_are_bounded_and_fail_on_identity_mismatch(self):
        fetch, calls = self.fake_fetch(self.healthy(backend=self.PREV))
        sleeps = []
        self.assertEqual(1, self.pdv.verify(self.args(), fetch=fetch, sleep=sleeps.append))
        self.assertEqual(9, len(calls))
        self.assertEqual(2, len(sleeps))  # no sleep after the last attempt

    def test_verify_stops_at_the_total_deadline(self):
        fetch, calls = self.fake_fetch(self.healthy(backend=self.PREV))
        now = {"t": 0.0}
        sleeps = []

        def sleep(seconds):
            sleeps.append(seconds)
            now["t"] += seconds

        args = self.args(attempts=100, interval=10, deadline=35)
        self.assertEqual(1, self.pdv.verify(args, fetch=fetch, sleep=sleep, clock=lambda: now["t"]))
        self.assertEqual(3, len(sleeps))  # 0, 10, 20, 30 -> the next sleep would cross 35
        self.assertEqual(12, len(calls))

    def test_verify_recovers_when_a_later_attempt_is_healthy(self):
        state = {"n": 0}
        healthy = self.healthy()

        def fetch(url, timeout, insecure):
            path = url.split("daan.test", 1)[1].split("?", 1)[0]
            if path == "/api/health":
                state["n"] += 1
                if state["n"] == 1:
                    raise OSError("connection refused")
            return healthy[path]

        self.assertEqual(0, self.pdv.verify(self.args(), fetch=fetch, sleep=lambda _: None))
        self.assertEqual(2, state["n"])

    def test_check_once_reports_each_failure_mode(self):
        cases = [
            ({"/api/health": (502, b"")}, "/api/health returned HTTP 502"),
            ({"/api/v1/health": (200, b'{"status":"degraded"}')}, "status='degraded'"),
            ({"/api/health": (200, b'{"ok":false}')}, "ok=False"),
            ({"/api/v1/health": OSError("down")}, "/api/v1/health unreachable"),
            ({"/deployment.json": (404, b"")}, "deployment.json missing or invalid"),
            ({"/deployment.json": (200, b"not json")}, "deployment.json unreachable or invalid"),
            ({"/api/health": (200, b"<html>login</html>")}, "/api/health returned a non-JSON body"),
            ({"/api/health": (200, b"<?php echo 1;")}, "/api/health returned a non-JSON body"),
            ({"/api/v1/health": (200, b"[]")}, "non-object JSON"),
            ({"/api/v1/health": (200, b"{}")}, "has no status/ok field"),
            ({"/api/health": __import__("http.client").client.IncompleteRead(b"")}, "/api/health unreachable: IncompleteRead"),
            ({"/deployment.json": __import__("http.client").client.BadStatusLine("x")}, "deployment.json unreachable or invalid"),
        ]
        for override, expected in cases:
            responses = {**self.healthy(), **override}
            fetch, _ = self.fake_fetch(responses)
            problems = self.pdv.check_once("https://daan.test", self.pdv.DEFAULT_HEALTH_PATHS, self.TARGET, None, 1, False, fetch)
            self.assertTrue(any(expected in p for p in problems), (expected, problems))

    def test_runtime_build_identity_must_match_when_the_release_reports_it(self):
        # #4056: deployment.json is a static file; `build` is what the PHP workers loaded.
        def check(body):
            fetch, _ = self.fake_fetch({**self.healthy(), "/api/v1/health": (200, body)})
            return self.pdv.check_once("https://daan.test", self.pdv.DEFAULT_HEALTH_PATHS, self.TARGET, None, 1, False, fetch)

        ok = json.dumps({"status": "ok", "build": self.TARGET}).encode()
        stale = json.dumps({"status": "ok", "build": self.PREV}).encode()
        self.assertEqual([], check(ok))
        self.assertEqual([f"/api/v1/health build={self.PREV} expected {self.TARGET} (PHP workers still serve another release)"],
                         check(stale))
        # A release from before the field (a rollback target) or a null value: only the manifest decides.
        self.assertEqual([], check(b'{"status":"ok"}'))
        self.assertEqual([], check(b'{"status":"ok","build":null}'))

    def test_frontend_identity_is_checked_only_when_expected(self):
        fetch, _ = self.fake_fetch(self.healthy(frontend=self.PREV))
        self.assertEqual([], self.pdv.check_once("https://daan.test", ["/api/health"], self.TARGET, None, 1, False, fetch))
        problems = self.pdv.check_once("https://daan.test", ["/api/health"], self.TARGET, self.TARGET, 1, False, fetch)
        self.assertEqual([f"deployment.json frontend_sha={self.PREV} expected {self.TARGET}"], problems)

    def test_verify_against_a_real_local_http_server(self):
        import http.server
        import threading

        manifest = json_bytes({"backend_sha": self.TARGET, "frontend_sha": None})

        class Handler(http.server.BaseHTTPRequestHandler):
            def do_GET(self):  # noqa: N802
                body = {"/api/health": b'{"ok":true}', "/api/v1/health": b'{"status":"ok"}',
                        "/deployment.json": manifest}.get(self.path.split("?", 1)[0])
                self.send_response(200 if body else 404)
                self.end_headers()
                self.wfile.write(body or b"")

            def log_message(self, *args):
                pass

        server = http.server.HTTPServer(("127.0.0.1", 0), Handler)
        threading.Thread(target=server.serve_forever, daemon=True).start()
        try:
            base = f"http://127.0.0.1:{server.server_port}"
            self.assertEqual(0, self.pdv.main(["verify", "--base-url", base, "--expect-backend-sha", self.TARGET,
                                               "--attempts", "1"]))
            self.assertEqual(1, self.pdv.main(["verify", "--base-url", base, "--expect-backend-sha", self.PREV,
                                               "--attempts", "2", "--interval", "0"]))
        finally:
            server.shutdown()
            server.server_close()

    def test_verify_sends_a_user_agent_the_production_waf_accepts(self):
        import http.server
        import threading

        manifest = json_bytes({"backend_sha": self.TARGET, "frontend_sha": None})

        class Handler(http.server.BaseHTTPRequestHandler):
            def do_GET(self):  # noqa: N802
                if self.headers.get("User-Agent", "").startswith("Python-urllib"):
                    self.send_response(403)  # mirrors the production WAF
                    self.end_headers()
                    return
                body = {"/api/health": b'{"ok":true}', "/api/v1/health": b'{"status":"ok"}',
                        "/deployment.json": manifest}.get(self.path.split("?", 1)[0])
                self.send_response(200 if body else 404)
                self.end_headers()
                self.wfile.write(body or b"")

            def log_message(self, *args):
                pass

        server = http.server.HTTPServer(("127.0.0.1", 0), Handler)
        threading.Thread(target=server.serve_forever, daemon=True).start()
        try:
            base = f"http://127.0.0.1:{server.server_port}"
            self.assertEqual(0, self.pdv.main(["verify", "--base-url", base, "--expect-backend-sha", self.TARGET,
                                               "--attempts", "1"]))
        finally:
            server.shutdown()
            server.server_close()

    def test_decide_rolls_back_only_when_the_range_provably_has_no_migration(self):
        self.assertEqual("rollback", self.pdv.decide("0", "0"))
        self.assertEqual("rollback", self.pdv.decide("  0\n", "0"))
        for files, ran in (("1", "0"), ("0", "1"), ("3", "1"), ("unknown", "0"), ("", "0"), ("0", "")):
            self.assertEqual("hold", self.pdv.decide(files, ran), (files, ran))

    def test_summary_names_the_outcome_for_each_executor_exit_code(self):
        expected = {
            10: "Automatic rollback ran",
            11: "Manual intervention is required now",
            12: "never invoked",
            13: "Runtime state is UNKNOWN",
            255: "SSH session",
            1: "exited with code `1`",
        }
        for rc, text in expected.items():
            self.assertIn(text, self.pdv.summarize(rc, self.TARGET, self.PREV, "skipped"), rc)
        self.assertIn("independent runner check failed", self.pdv.summarize(0, self.TARGET, self.PREV, "failure"))

    # --- gate: verify -> smoke -> rollback decision (the executor's final stage) ---

    def _gate(self, verify_rc=0, smoke_rc=0, migrations="0", migration_ran="0", frontend_changed="0",
              migrations_additive="0"):
        seen = {}

        def verify_fn(args):
            seen["verify"] = args
            return verify_rc

        def run(cmd, env=None):
            seen["smoke"] = (cmd, env.get("SMOKE_STRICT_VERSION"))
            return type("R", (), {"returncode": smoke_rc})

        args = argparse.Namespace(
            base_url="https://daan.test", attempts=2, interval=0, timeout=1, insecure=True,
            target_sha=self.TARGET, previous_sha=self.PREV, frontend_changed=frontend_changed,
            migration_ran=migration_ran, smoke="/x/post-merge-smoke.sh", deadline=150,
        )
        with capture_fixture_stdout() as output:
            rc = self.pdv.gate(args, verify_fn=verify_fn, run=run, migrations_fn=lambda prev, target: migrations,
                               additive_fn=lambda prev, target: migrations_additive)
        seen["diagnostics"] = output.getvalue()
        return rc, seen

    def test_gate_passes_only_after_verify_and_smoke(self):
        rc, seen = self._gate()
        self.assertEqual(0, rc, seen)
        self.assertEqual(self.TARGET, seen["verify"].expect_backend_sha)
        self.assertIsNone(seen["verify"].expect_frontend_sha)
        self.assertEqual((["bash", "/x/post-merge-smoke.sh"], None), seen["smoke"])

    def test_gate_requires_frontend_identity_and_strict_smoke_when_frontend_changed(self):
        rc, seen = self._gate(frontend_changed="2")
        self.assertEqual(0, rc, seen)
        self.assertEqual(self.TARGET, seen["verify"].expect_frontend_sha)
        self.assertEqual("1", seen["smoke"][1])

    def test_gate_failure_without_migration_asks_for_the_reviewed_rollback(self):
        rc, seen = self._gate(verify_rc=1)
        self.assertEqual(self.pdv.RC_GATE_ROLLBACK, rc, seen)
        self.assertNotEqual(1, self.pdv.RC_GATE_ROLLBACK)  # a Python traceback exits 1: must never mean rollback
        self.assertNotIn("smoke", seen)  # smoke never runs against an unverified target
        rc, seen = self._gate(smoke_rc=1)
        self.assertEqual(self.pdv.RC_GATE_ROLLBACK, rc, seen)

    def test_gate_holds_without_rollback_when_a_migration_is_in_range(self):
        for kwargs in ({"migrations": "2"}, {"migration_ran": "1"}, {"migrations": "unknown"}):
            for failure in ({"verify_rc": 1}, {"smoke_rc": 1}):
                rc, seen = self._gate(**kwargs, **failure)
                self.assertEqual(self.pdv.RC_HELD_MIGRATION, rc, (kwargs, failure, seen))
                self.assertIn("::error::", seen["diagnostics"])

    def test_gate_rolls_back_when_every_range_migration_is_additive(self):
        for failure in ({"verify_rc": 1}, {"smoke_rc": 1}):
            rc, seen = self._gate(migrations="2", migration_ran="1", migrations_additive="1", **failure)
            self.assertEqual(self.pdv.RC_GATE_ROLLBACK, rc, (failure, seen))
        self.assertEqual("rollback", self.pdv.decide("2", "1", "1"))
        for additive in ("0", "", "unknown", "true"):
            self.assertEqual("hold", self.pdv.decide("2", "1", additive), additive)

    def _range_repo(self, repo, prev_classifier, migration, target_classifier=None, edit_existing=False):
        def git(*args):
            return subprocess.run(["git", "-C", repo, "-c", "user.name=t", "-c", "user.email=t@t", *args],
                                  check=True, capture_output=True, text=True).stdout.strip()

        root = Path(repo)
        (root / "backend" / "database" / "migrations").mkdir(parents=True)
        (root / "scripts" / "governance").mkdir(parents=True)
        old = root / "backend" / "database" / "migrations" / "2026_01_01_000000_old.php"
        old.write_text("<?php\n")
        if prev_classifier is not None:
            (root / "scripts" / "governance" / "autonomy_gate.py").write_text(prev_classifier)
        git("init", "-q")
        git("add", ".")
        git("commit", "-qm", "base")
        prev = git("rev-parse", "HEAD")
        if migration is not None:
            target = old if edit_existing else root / "backend" / "database" / "migrations" / "2026_10_14_000000_x.php"
            target.write_text(migration)
        (root / "a.txt").write_text("code")
        if target_classifier is not None:
            (root / "scripts" / "governance" / "autonomy_gate.py").write_text(target_classifier)
        git("add", ".")
        git("commit", "-qm", "target")
        return prev, git("rev-parse", "HEAD")

    def test_range_additive_uses_the_previous_commits_classifier_and_fails_closed(self):
        real = (ROOT / "scripts" / "governance" / "autonomy_gate.py").read_text()
        additive = textwrap.dedent("""\
            <?php
            use Illuminate\\Database\\Migrations\\Migration;
            use Illuminate\\Database\\Schema\\Blueprint;
            use Illuminate\\Support\\Facades\\Schema;
            return new class extends Migration {
                public function up(): void {
                    Schema::table('t', function (Blueprint $t) { $t->string('c')->nullable(); });
                }
                public function down(): void { Schema::table('t', fn (Blueprint $t) => $t->dropColumn('c')); }
            };
            """)
        destructive = additive.replace("$t->string('c')->nullable();", "$t->dropColumn('c');")
        always = "def additive_migration_paths(paths, patch):\n    return set(paths)\n"
        cases = (
            ("additive, trusted classifier", dict(prev_classifier=real, migration=additive), "1"),
            ("destructive", dict(prev_classifier=real, migration=destructive), "0"),
            ("edits an existing migration", dict(prev_classifier=real, migration=additive, edit_existing=True), "0"),
            ("no migration in range", dict(prev_classifier=real, migration=None), "0"),
            ("previous commit has no classifier", dict(prev_classifier=None, migration=additive), "0"),
            ("classifier without the function", dict(prev_classifier="X = 1\n", migration=additive), "0"),
            ("classifier crashes", dict(prev_classifier="raise SystemExit(3)\n", migration=additive), "0"),
            # A range must not judge itself: only the previous commit's classifier counts.
            ("target swaps in a permissive classifier", dict(prev_classifier=None, migration=destructive,
                                                             target_classifier=always), "0"),
        )
        for name, kwargs, expected in cases:
            with tempfile.TemporaryDirectory(prefix="alltrue-range-additive-") as repo:
                prev, target = self._range_repo(repo, **kwargs)
                run = lambda cmd, **kw: subprocess.run(cmd, cwd=Path(repo) / "backend", **kw)  # noqa: E731
                self.assertEqual(expected, self.pdv.range_additive(prev, target, run=run), name)
                if name == "additive, trusted classifier":
                    self.assertEqual("0", self.pdv.range_additive(prev, "f" * 40, run=run))

    def test_pending_migrations_from_outside_the_range_block_the_additive_rollback(self):
        status = ("  2026_10_14_000000_x ........................ Pending\n"
                  "  2026_01_01_000000_old ...................... Ran\n")
        def run_with(stdout, code=0):
            return lambda cmd, **kw: subprocess.CompletedProcess(cmd, code, stdout=stdout, stderr="")
        added = "backend/database/migrations/2026_10_14_000000_x.php\n"
        self.assertEqual("1", self.pdv.pending_in_range(status, "p", "t", run=run_with(added)))
        leftover = status + "  2026_09_01_000000_left ..................... Pending\n"
        self.assertEqual("0", self.pdv.pending_in_range(leftover, "p", "t", run=run_with(added)))
        self.assertEqual("0", self.pdv.pending_in_range(status, "p", "t", run=run_with(added, 1)))
        self.assertEqual("0", self.pdv.pending_in_range("Pending but no name\n", "p", "t", run=run_with(added)))
        self.assertEqual("0", self.pdv.pending_in_range("", "p", "t", run=run_with(added)))
        # The gate never takes the additive rollback once a pending migration from outside the range ran.
        rc, seen = self._gate(migrations="1", migration_ran="hard1", migrations_additive="1", verify_rc=1)
        self.assertEqual(self.pdv.RC_HELD_MIGRATION, rc, seen)
        self.assertIn('--migration-ran "$MIG_HARD$MIGRATION_RAN"', self.workflow)
        self.assertIn('[ -n "$MIG_HARD" ]', self.workflow)
        rejection = self.workflow.split('pending-in-range "$PREV_COMMIT" "$TARGET_SHA" <<<"$MIGRATE_STATUS")" != 1 ]; then', 1)[1].split('  fi', 1)[0]
        self.assertIn('abort_deploy "Pending migration is outside the reviewed range', rejection)
        self.assertLess(self.workflow.index(rejection), self.workflow.index('BACKUP_FILE="/home/admin/backups/emergency/db_pre_migration_'))

    def test_abort_asks_the_captured_verifier_whether_the_range_is_additive(self):
        abort = self.workflow.split("abort_deploy() {", 1)[1].split("\n          }", 1)[0]
        self.assertIn('[ -n "$MIG_HARD" ] || [ "$(python3 -I "$PDV" range-additive '
                      '"$PREV_COMMIT" "$TARGET_SHA")" != 1 ] || MIGRATION_RAN=0\n', abort)
        # The #4053 hold line stays verbatim right after it.
        self.assertIn('MIGRATION_RAN=0\n            [ "${MIGRATION_RAN:-0}" -eq 0 ] || { echo "::error::', abort)
        self.assertNotIn("--migrations-additive", self.workflow)

    def test_range_migrations_counts_from_any_repo_subdirectory_and_fails_closed(self):
        with tempfile.TemporaryDirectory(prefix="alltrue-range-migrations-") as repo:
            def git(*args):
                return subprocess.run(["git", "-C", repo, *args], check=True, capture_output=True, text=True).stdout.strip()

            git("init", "-q")
            git("config", "user.email", "t@example.invalid")
            git("config", "user.name", "t")
            (Path(repo) / "backend" / "app").mkdir(parents=True)
            (Path(repo) / "backend" / "app" / "a.php").write_text("a")
            git("add", "-A")
            git("commit", "-qm", "base")
            base = git("rev-parse", "HEAD")
            (Path(repo) / "backend" / "app" / "a.php").write_text("b")
            git("commit", "-qam", "code only")
            code_only = git("rev-parse", "HEAD")
            (Path(repo) / "backend" / "database" / "migrations").mkdir(parents=True)
            (Path(repo) / "backend" / "database" / "migrations" / "2026_10_14_x.php").write_text("m")
            git("add", "-A")
            git("commit", "-qm", "migration")
            with_migration = git("rev-parse", "HEAD")

            def run_in(subdir):
                return lambda cmd, **kw: subprocess.run(cmd, cwd=Path(repo) / subdir, **kw)

            # The executor reaches [6/7] after `cd /home/admin/backend`: count from a subdirectory.
            for subdir in ("", "backend"):
                self.assertEqual("0", self.pdv.range_migrations(base, code_only, run=run_in(subdir)))
                self.assertEqual("1", self.pdv.range_migrations(base, with_migration, run=run_in(subdir)))
            self.assertEqual("unknown", self.pdv.range_migrations(base, "f" * 40, run=run_in("")))

    # --- executor contract: the committed workflow text ---

    def _deploy_step(self):
        return self.workflow.split("      - name: Deploy\n", 1)[1].split("      - name: ", 1)[0]

    def test_executor_final_stage_maps_gate_exit_codes(self):
        deploy = self._deploy_step()
        stage = deploy.split(self.START, 1)[1].split("\n          ENDSSH", 1)[0]
        gate = stage.index('python3 -I "$PDV" gate -k --target-sha "$TARGET_SHA" --previous-sha "$PREV_COMMIT"')
        self.assertLess(stage.index('export SMOKE_EXPECTED_BACKEND_SHA="$TARGET_SHA"'), gate)
        self.assertIn('--frontend-changed "$FRONTEND_CHANGED" --migration-ran "$MIG_HARD$MIGRATION_RAN"', stage)
        # #4478: the hold restores the requested flag lines before it exits; it never rolls code back.
        self.assertLess(gate, stage.index("case $? in 0) exit 0 ;; 20) ;; 21) exit 12 ;; *) HOLD_KEEP_FRONTEND_FLAGS=1; hold_feature_flags; exit 12 ;; esac"))
        self.assertTrue(stage.rstrip().endswith('abort_deploy "health check 或 smoke test 失敗"'))
        self.assertNotIn("migrate:rollback", stage)
        self.assertNotIn("post-merge-smoke.sh", stage)  # the gate runs smoke only after verify passes

    def test_executor_final_stage_runs_rollback_only_on_the_gate_rollback_code(self):
        stage = self._deploy_step().split(self.START, 1)[1].split("\n          ENDSSH", 1)[0]
        stage = "echo start" + stage.split("\n", 1)[1].replace("${{", "PLACEHOLDER{{")
        harness = 'python3() { return "$GATE_RC"; }\nabort_deploy() { echo abort; exit 10; }\n'
        # Only 20 rolls back; a crash (1), argparse (2), missing file/python (2/127) or a kill (137) holds.
        cases = ((0, 0, False), (12, 12, False), (20, 10, True), (1, 12, False), (2, 12, False),
                 (127, 12, False), (137, 12, False))
        for gate_rc, expected_rc, aborted in cases:
            result = subprocess.run(
                ["bash", "-c", harness + stage], text=True, capture_output=True,
                env={"PATH": os.environ["PATH"], "GATE_RC": str(gate_rc), "PDV": "x", "TARGET_SHA": "t",
                     "PREV_COMMIT": "p", "FRONTEND_CHANGED": "0", "MIGRATION_RAN": "0"},
            )
            self.assertEqual(expected_rc, result.returncode, (gate_rc, result.stderr))
            self.assertEqual(aborted, "abort" in result.stdout, gate_rc)

    def test_verifier_is_captured_before_any_runtime_change(self):
        deploy = self._deploy_step()
        # Private mktemp -d directory + `python3 -I`: no module planted in /tmp can shadow the stdlib.
        capture = deploy.index('PDV=$(mktemp -d)/v.py && cp scripts/post-deploy-verify.py "$PDV" || PDV=""')
        self.assertNotRegex(deploy, r'python3 "\$PDV"')
        self.assertLess(deploy.index('echo "✅ production HEAD == CI 驗證版本'), capture)
        self.assertLess(capture, deploy.index('echo "=== [2/7] Composer'))

    def test_rollback_reverifies_the_previous_identity(self):
        function = self.workflow.split("rollback_deploy() {", 1)[1].split("abort_deploy() {", 1)[0]
        reverify = function.index('python3 -I "${PDV:-/missing}" verify -k --expect-backend-sha "$PREV_COMMIT"')
        self.assertIn('echo --expect-frontend-sha "$PREV_COMMIT") || rollback_failed=1', function)
        self.assertLess(function.index('write_deployment_manifest "$PREV_COMMIT"'), reverify)
        self.assertLess(reverify, function.index('if [ "$rollback_failed" -ne 0 ]'))
        abort = self.workflow.split("abort_deploy() {", 1)[1].split("\n          }", 1)[0]
        self.assertIn("exit 11", abort)
        self.assertIn("exit 10", abort)

    def test_deploy_never_runs_migrate_rollback_and_holds_after_a_migration_ran(self):
        self.assertNotIn("php artisan migrate:rollback", self.workflow)
        abort = "abort_deploy() {" + self.workflow.split("abort_deploy() {", 1)[1].split("\n          }", 1)[0] + "\n}\n"
        harness = 'rollback_deploy() { echo ROLLBACK_CALLED; return 0; }\n'
        harness += 'python3() { [ "$3" = range-additive ] && [ "$4$5" = pt ] && printf "$ADDITIVE"; }\n'
        for migration_ran, additive, hard, expected_rc, rolled_back in (
            ("0", "0", "", 10, True), ("1", "0", "", 13, False), ("1", "1", "", 10, True), ("1", "", "", 13, False),
            ("1", "1\\n1", "", 13, False), ("1", "1", "hard", 13, False),
        ):
            result = subprocess.run(
                ["bash", "-c", harness + abort + "set -u\nPREV_COMMIT=p\nTARGET_SHA=t\nPDV=v\nMIG_HARD=" + hard
                 + "\nMIGRATION_RAN=" + migration_ran + "\nADDITIVE='" + additive + "'\nabort_deploy x\n"],
                text=True, capture_output=True, env={"PATH": os.environ["PATH"]},
            )
            self.assertEqual(expected_rc, result.returncode, result.stdout + result.stderr)
            self.assertEqual(rolled_back, "ROLLBACK_CALLED" in result.stdout)

    def test_steps_after_migration_hold_when_the_range_has_a_migration(self):
        # A range migration whose schema was already applied (0 pending) must still hold later
        # failures; a failed migrate keeps D1 (rollback) because the guard comes after [3/7].
        line = next(x.strip() for x in self.workflow.split("\n") if "|| MIGRATION_RAN=1" in x)
        self.assertLess(self.workflow.index('echo "=== [3b/7]'), self.workflow.index(line))
        self.assertLess(self.workflow.index(line), self.workflow.index('abort_deploy "frontend build/deploy 失敗"'))
        with tempfile.TemporaryDirectory(prefix="alltrue-range-migration-") as repo:
            def git(*a):
                return subprocess.run(["git", "-C", repo, "-c", "user.name=t", "-c", "user.email=t@t", *a],
                                      check=True, capture_output=True, text=True).stdout.strip()
            git("init", "-q")
            (Path(repo) / "backend" / "database" / "migrations").mkdir(parents=True)
            (Path(repo) / "a.txt").write_text("a")
            git("add", ".")
            git("commit", "-qm", "base")
            base = git("rev-parse", "HEAD")
            (Path(repo) / "a.txt").write_text("b")
            git("commit", "-qam", "code")
            code = git("rev-parse", "HEAD")
            (Path(repo) / "backend" / "database" / "migrations" / "m.php").write_text("<?php")
            git("add", ".")
            git("commit", "-qm", "mig")
            mig = git("rev-parse", "HEAD")
            for target, expected in ((code, "0"), (mig, "1"), ("0" * 40, "1")):
                result = subprocess.run(
                    ["bash", "-c", f"cd backend; MIGRATION_RAN=0; PREV_COMMIT={base}; TARGET_SHA={target}\n"
                                   + line + '\necho "$MIGRATION_RAN"'],
                    cwd=repo, text=True, capture_output=True, env={"PATH": os.environ["PATH"]},
                )
                self.assertEqual(expected, result.stdout.strip().splitlines()[-1], result.stderr)

    def test_rollback_reverify_failure_fails_the_rollback(self):
        function = "refresh_web_workers() {" + self.workflow.split("refresh_web_workers() {", 1)[1].split("abort_deploy() {", 1)[0]
        harness = textwrap.dedent(r"""
            set -u
            PREV_COMMIT=old; FRONTEND_CHANGED=0; MIGRATION_RAN=0; PDV=/tmp/pdv
            ADMISSIONS_FLAG_CHANGED=0; CALENDAR_FLAG_CHANGED=0; MANAGER_FLAG_CHANGED=0; STANDING_POLICY_FLAG_CHANGED=0
            cd() { :; }; git() { :; }; composer() { :; }; write_deployment_manifest() { :; }
            php() { :; }; rebuild_laravel_caches() { :; }
            grep() { if [ "$1" = '^DEPLOY_SECRET=' ]; then echo s; else command grep "$@"; fi; }
            curl() { printf '{"status":"ok","opcache_cleared":true}'; }
            python3() { if [ "$2" = /tmp/pdv ]; then echo "reverify $*"; return "$VERIFY_RC"; fi; command python3 "$@"; }
        """)
        for verify_rc, expected in ((0, 0), (1, 1)):
            result = subprocess.run(["bash", "-c", harness + function + "\nrollback_deploy\n"], text=True,
                                    capture_output=True, env={"PATH": os.environ["PATH"], "VERIFY_RC": str(verify_rc)})
            self.assertEqual(expected, result.returncode, result.stdout + result.stderr)
            self.assertIn("reverify -I /tmp/pdv verify -k --expect-backend-sha old", result.stdout)
        # A verifier that was never captured fails the rollback instead of skipping the re-verify.
        missing = harness.replace("PDV=/tmp/pdv", "PDV=")
        result = subprocess.run(["bash", "-c", missing + function + "\nrollback_deploy\n"], text=True,
                                capture_output=True, env={"PATH": os.environ["PATH"], "VERIFY_RC": "0"})
        self.assertEqual(1, result.returncode, result.stdout + result.stderr)
        # A frontend-changing rollback must also prove the previous frontend identity.
        frontend = harness.replace("FRONTEND_CHANGED=0", "FRONTEND_CHANGED=3")
        result = subprocess.run(["bash", "-c", frontend + function + "\nrebuild_previous_frontend() { :; }\nrollback_deploy\n"], text=True,
                                capture_output=True, env={"PATH": os.environ["PATH"], "VERIFY_RC": "0"})
        self.assertIn("--expect-backend-sha old --expect-frontend-sha old", result.stdout)
        # After a gate-requested rollback (smoke context exported), the same smoke must pass on the old commit.
        smoke = harness + 'SMOKE_ON_PI=1\nbash() { echo "smoke $1 expect=$SMOKE_EXPECTED_BACKEND_SHA strict=${SMOKE_STRICT_VERSION:-}"; return "$SMOKE_RC"; }\n'
        for smoke_rc, expected in ((0, 0), (1, 1)):
            result = subprocess.run(["bash", "-c", smoke + function + "\nrollback_deploy\n"], text=True, capture_output=True,
                                    env={"PATH": os.environ["PATH"], "VERIFY_RC": "0", "SMOKE_RC": str(smoke_rc),
                                         "SMOKE_STRICT_VERSION": "1"})
            self.assertEqual(expected, result.returncode, result.stdout + result.stderr)
            self.assertIn("smoke scripts/post-merge-smoke.sh expect=old strict=", result.stdout)

    def test_runner_step_records_rc_and_summarizes_failures(self):
        self.assertIn('"${DEPLOY_PI_SSH_USER}@${DEPLOY_PI_SSH_HOST}" < "$remote_script" || rc=$?', self.workflow)
        self.assertIn('echo "rc=$rc" >> "$GITHUB_OUTPUT"\n          exit "$rc"', self.workflow)
        self._run_runner_step()
        self.assertIn("RC: ${{ steps.deploy.outputs.rc }}", self.workflow)
        self.assertIn('--rc "${RC:-1}"', self.workflow)
        self.assertIn('--expect-backend-sha "$TARGET_SHA" --attempts 12 --interval 5', self.workflow)
        self.assertNotIn("artisan", (ROOT / "scripts" / "post-deploy-verify.py").read_text())  # never migrate:rollback

    def _run_runner_step(self):
        # Run the real runner block under GitHub's `bash -e` with ssh stubbed: the Pi receives the
        # rendered script on stdin, ssh's exit code is the step's rc output and exit code, and a
        # render failure stops before ssh.
        workflow = WORKFLOW.read_text(encoding="utf-8")
        run = workflow.split("      - name: Deploy\n", 1)[1].split("        run: |\n", 1)[1].split("\n      - name: ", 1)[0]
        run = textwrap.dedent(run)
        for ssh_rc in (0, 10, 12, 255):
            with tempfile.TemporaryDirectory() as tmp:
                out, received = Path(tmp) / "out", Path(tmp) / "received"
                stub = f'ssh() {{ cat > "{received}"; echo "$@" > "{received}.args"; return {ssh_rc}; }}\n'
                env = {"PATH": os.environ["PATH"], "RUNNER_TEMP": tmp, "GITHUB_OUTPUT": str(out),
                       "DEPLOY_PI_SSH_USER": "admin", "DEPLOY_PI_SSH_HOST": "pi.test", "DEPLOY_TARGET_SHA": self.TARGET}
                result = subprocess.run(["bash", "-e", "-c", stub + run], cwd=ROOT, env=env, text=True, capture_output=True)
                self.assertEqual(ssh_rc, result.returncode, result.stderr)
                self.assertEqual(f"rc={ssh_rc}\n", out.read_text())
                sent = received.read_text(encoding="utf-8")
                self.assertIn(f'TARGET_SHA="{self.TARGET}"', sent)
                self.assertNotIn("@@DEPLOY_", sent)
                self.assertTrue(received.with_suffix(".args").read_text().rstrip().endswith("admin@pi.test"))
                self.assertEqual([], list(Path(tmp).glob("pi-remote-deploy.*")))  # removed on exit
        broken = run.replace("scripts/production-deploy/pi-remote-deploy.sh >", "scripts/production-deploy/missing.sh >")
        with tempfile.TemporaryDirectory() as tmp:
            stub = 'ssh() { echo SSH_CALLED; }\n'
            env = {"PATH": os.environ["PATH"], "RUNNER_TEMP": tmp, "GITHUB_OUTPUT": str(Path(tmp) / "out")}
            result = subprocess.run(["bash", "-e", "-c", stub + broken], cwd=ROOT, env=env, text=True, capture_output=True)
            self.assertNotEqual(0, result.returncode)
            self.assertNotIn("SSH_CALLED", result.stdout)



def json_bytes(value):
    import json

    return json.dumps(value).encode("utf-8")


class GhApiRetryTest(unittest.TestCase):
    """Run 38610137074: one empty /commits/{sha}/pulls body must not block, but a persistent one must."""

    PATH = "/repos/o/r/commits/abc/pulls"
    EMPTY = ("", "unexpected end of JSON input", 1)

    def _call(self, responses, attempts=3):
        from scripts.governance.gh_api_retry import gh_api_json

        queue = list(responses)
        calls, sleeps, logs = [], [], []

        def runner(args, **kwargs):
            calls.append(args)
            stdout, stderr, code = queue.pop(0)
            return subprocess.CompletedProcess(args, code, stdout, stderr)

        try:
            result = gh_api_json(
                self.PATH, "--header", "Accept: application/vnd.github+json",
                attempts=attempts, runner=runner, sleep=sleeps.append, log=logs.append,
            )
        except RuntimeError as exc:
            return exc, calls, sleeps, logs
        return result, calls, sleeps, logs

    def test_empty_then_ok_proceeds(self):
        result, calls, sleeps, logs = self._call([self.EMPTY, ('[{"number": 7}]', "", 0)])
        self.assertEqual(result, [{"number": 7}])
        self.assertEqual(len(calls), 2)
        self.assertEqual(calls[0], ["gh", "api", self.PATH, "--header", "Accept: application/vnd.github+json"])
        self.assertEqual(len(sleeps), 1)
        self.assertIn("attempt 1/3", logs[0])

    def test_empty_body_with_success_code_then_ok_proceeds(self):
        result, calls, _, _ = self._call([("  \n", "", 0), ("[]", "", 0)])
        self.assertEqual(result, [])
        self.assertEqual(len(calls), 2)

    def test_empty_three_times_blocks(self):
        error, calls, sleeps, logs = self._call([self.EMPTY] * 3)
        self.assertIsInstance(error, RuntimeError)
        self.assertIn(f"path={self.PATH}", str(error))
        self.assertIn("unexpected end of JSON input", str(error))
        self.assertEqual(len(calls), 3)
        self.assertEqual(len(sleeps), 2)
        self.assertGreater(sleeps[1], sleeps[0])
        self.assertIn("persisted after 3 attempts", logs[-1])
        self.assertIn("failing closed", logs[-1])

    def test_server_error_is_retried_and_bounded(self):
        error, calls, _, _ = self._call([("", "gh: Bad Gateway (HTTP 502)", 1)] * 3)
        self.assertIsInstance(error, RuntimeError)
        self.assertEqual(len(calls), 3)
        result, calls, _, _ = self._call([("", "gh: Server Error (HTTP 500)", 1), ('{"ok": true}', "", 0)])
        self.assertEqual(result, {"ok": True})
        self.assertEqual(len(calls), 2)

    def test_client_error_is_not_retried_and_keeps_404_marker(self):
        error, calls, sleeps, _ = self._call([("", "gh: Not Found (HTTP 404)", 1)])
        self.assertIsInstance(error, RuntimeError)
        self.assertIn("HTTP 404", str(error))
        self.assertEqual(len(calls), 1)
        self.assertEqual(sleeps, [])

    def test_invalid_json_is_not_treated_as_success(self):
        error, calls, _, _ = self._call([('{"trunc', "", 0)])
        self.assertIsInstance(error, RuntimeError)
        self.assertIn("gh api invalid JSON", str(error))
        self.assertEqual(len(calls), 1)

    def test_server_error_text_on_stdout_only_is_not_retried(self):
        body = '[{"message": "upstream said HTTP 502 earlier"}]'
        error, calls, sleeps, _ = self._call([(body, "gh: Not Found (HTTP 404)", 1)])
        self.assertIsInstance(error, RuntimeError)
        self.assertIn("HTTP 404", str(error))
        self.assertEqual(len(calls), 1)
        self.assertEqual(sleeps, [])

    def test_attempts_below_one_fails_closed_without_calling(self):
        from scripts.governance.gh_api_retry import gh_api_json

        calls = []
        with self.assertRaises(ValueError):
            gh_api_json(self.PATH, attempts=0, runner=lambda *a, **k: calls.append(a), sleep=lambda _: None)
        self.assertEqual(calls, [])

    def test_attempt_count_follows_argument(self):
        error, calls, _, _ = self._call([self.EMPTY] * 5, attempts=5)
        self.assertIsInstance(error, RuntimeError)
        self.assertEqual(len(calls), 5)


class PopGithubReadTokenInstallTest(unittest.TestCase):
    """The deploy installs the POP_INAPP_GITHUB_TOKEN secret on the Pi over stdin (#4565), with a fake ssh."""

    def _run(self, token):
        script = DeployActivationWorkflowContractTest._step_script("Install the POP GitHub read token")
        with tempfile.TemporaryDirectory() as tmp:
            tmp = Path(tmp)
            private = tmp / "backend" / "storage" / "app" / "private"
            private.mkdir(parents=True)
            (tmp / "bin").mkdir()
            # fake ssh: runs the remote command locally under tmp; records argv so the token never rides in it
            (tmp / "bin" / "ssh").write_text(textwrap.dedent(f"""\
                #!/usr/bin/env bash
                printf '%s\\n' "$*" >> {tmp}/argv
                cmd="${{@: -1}}"
                exec bash -c "${{cmd//\\/home\\/admin/{tmp}}}"
            """))
            (tmp / "bin" / "ssh").chmod(0o755)
            env = {**os.environ, "PATH": f"{tmp}/bin:{os.environ['PATH']}", "POP_GITHUB_READ_TOKEN": token,
                   "DEPLOY_PI_SSH_USER": "admin", "DEPLOY_PI_SSH_HOST": "pi"}
            done = subprocess.run(["bash", "-e", "-c", script], env=env, capture_output=True, text=True)
            file = private / "pop-github-read-token"
            content = file.read_text() if file.exists() else None
            mode = oct(file.stat().st_mode & 0o777) if file.exists() else None
            argv = (tmp / "argv").read_text() if (tmp / "argv").exists() else ""
            return done.returncode, content, mode, argv, sorted(p.name for p in private.iterdir())

    def test_installs_owner_and_group_readable_without_putting_the_token_in_argv(self):
        token = "github_pat_ABCdef0123456789_xyz"
        rc, content, mode, argv, files = self._run(token)
        self.assertEqual((rc, content, mode, files), (0, token, "0o640", ["pop-github-read-token"]))
        self.assertNotIn(token, argv)

    def test_no_secret_removes_the_file_and_a_malformed_one_fails_without_writing(self):
        self.assertEqual(self._run("")[:3], (0, None, None))
        rc, content, _, argv, files = self._run("x; rm -rf /")
        self.assertEqual((rc, content, argv, files), (1, None, "", []))

    def test_never_fails_the_deploy_job(self):
        step = WORKFLOW.read_text(encoding="utf-8").split("      - name: Install the POP GitHub read token\n", 1)[1]
        self.assertIn("        continue-on-error: true\n", step.split("        run: |", 1)[0])


if __name__ == "__main__":
    unittest.main()
