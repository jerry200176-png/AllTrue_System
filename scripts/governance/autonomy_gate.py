"""Deterministic risk and deployability classification for autonomous delivery.

The classifier is intentionally conservative.  It derives a minimum tier from
the changed paths and patch text; a PR declaration may raise that tier but can
never lower it.  The caller is responsible for treating missing or invalid
evidence as a hold.
"""

from __future__ import annotations

import fnmatch
import json
import re
from collections import Counter
from datetime import date, datetime, timedelta, timezone
from pathlib import Path
from typing import Callable, Iterable, Mapping


TIER_VALUES = {"T0": 0, "T1": 1, "T2": 2, "T3": 3}
RISK_VALUES = {"R0": 0, "R1": 1, "R2": 2, "R3": 3}

_RISK_RE = re.compile(r"(?im)^\s*(?:[-*]\s*)?\*?\*?Risk-Class\*?\*?\s*:\s*\*?\*?\s*(R[0-3])\b")
_TIER_RE = re.compile(r"(?im)^\s*(?:[-*]\s*)?\*?\*?Autonomy-Tier\*?\*?\s*:\s*\*?\*?\s*(T[0-3])\b")
_ROLLBACK_RE = re.compile(r"(?im)^\s*(?:[-*]\s+)?(?:\*\*)?Rollback(?:\*\*)?\s*:\s*(?:\*\*)?\s*(.+)$")
_FULL_SHA_RE = re.compile(r"^[0-9a-f]{40}$")

_T3_PREFIXES = (
    ".github/workflows/",
    # What those workflows execute (review gate, land queue, autoland, SSH trust action): same
    # control plane as the workflow file, effective at merge. Never "docs" (#5201 row 16).
    ".github/scripts/",
    ".github/actions/",
    ".github/CODEOWNERS",
    ".github/dependabot.yml",
    # Files that relax a required scanner or guard (#5201 row 16b): an exemption is a security-boundary
    # change, never "docs". Enumerated from the workflows that read them (secret-scan, presubmit CHECK 12,
    # pii-log-purge); the policy doc lists the same entries and a test compares the two.
    ".github/zizmor.yml",
    ".github/pii-log-workflows.exempt.txt",
    ".gitleaks.toml",
    ".gitleaksignore",
    # Security controls whose weakening needs the R3 review: the list of workflows whose production logs
    # are purged, and the agent permission deny list, hook wiring and the hooks that enforce machine bans.
    ".github/pii-log-workflows.txt",
    ".claude/hooks/",
    ".claude/settings.json",
    # Agent definitions (role, tools, model of each subagent) and the local settings file that is merged
    # over settings.json: the same agent control plane as the two entries above (#5201 row 20).
    ".claude/agents/",
    ".claude/settings.local.json",
    "backend/database/migrations/",
    "backend/app/Console/Commands/Repair",
    "backend/app/Services/Repair",
    "backend/app/Services/SessionDeduction",
    "backend/app/Services/SessionEntitlement",
    "backend/app/Services/ApprovalSessionSync",
    "backend/app/Http/Controllers/Alert",
    "backend/app/Http/Controllers/PaymentReport",
    "backend/app/Http/Controllers/Billing",
    "backend/app/Http/Controllers/SwipeRfid",
    "backend/app/Http/Controllers/StudentIdentity",
    "backend/app/Http/Controllers/Auth",
    "backend/app/Http/Middleware/",
    "backend/routes/",
    # The classifier and everything else the review gate, Presubmit and deploy.yml load to decide a
    # tier, an approval or an activation (#5201 row 16a). It must not be able to clear a change to itself.
    "scripts/governance/",
    "scripts/ops/",
    "scripts/production",
    "governance/",
    "docs/governance/",
    "AGENTS.md",
    "CLAUDE.md",
    "codex.md",
)

# T3 at merge only: these run from main in Actions and are never deployed to the app host, so they are
# not a production-activation signal (activation behaviour is unchanged by listing a path here).
_MERGE_ONLY_T3_PREFIXES = (
    ".github/scripts/",
    ".github/actions/",
    ".github/zizmor.yml",
    ".github/pii-log-workflows.exempt.txt",
    ".gitleaks.toml",
    ".gitleaksignore",
    ".github/pii-log-workflows.txt",
    ".claude/hooks/",
    ".claude/settings.json",
    ".claude/agents/",
    ".claude/settings.local.json",
    "scripts/governance/",
)

# Sensitive at activation, but a bounded read-only change may use the guarded path (not always-Founder).
_GUARDED_ACTIVATION_T3_PREFIXES = (
    "backend/app/Http/Controllers/Alert",
    "backend/app/Http/Controllers/PaymentReport",
    "backend/app/Http/Controllers/Billing",
    "backend/app/Http/Controllers/SwipeRfid",
)

# Unknown-path fallback (#5201 row 16c). Only what is listed here is documentation or evidence (T0);
# tests and CI fixtures stay T0 through _is_non_runtime_path. Any other path that matches no rule is
# "unclassified" and gets _UNCLASSIFIED_PATH_TIER instead of silently becoming docs.
_DOCS_T0_PATTERNS = (
    "docs/**",
    "operations/closeout/**",
    "*.md",
    "**/README.md",
    ".github/pull_request_template.md",
    ".github/ISSUE_TEMPLATE/**",
)
_UNCLASSIFIED_PATH_TIER = 1

# Skills are procedures agents execute, not documentation (#5201 row 20): T2, so a change gets the
# exact-head review. Not T3: a procedure wording fix must not need the R3 security review each time.
_AGENT_PROCEDURE_T2_PREFIXES = (
    ".agents/skills/",
    ".claude/skills/",
)

# Files under docs/ that the product shows to users (#5201 row 20): the frontend build bundles them into
# the staff 版本更新 page and the parent portal update card (scripts/staff-updates-to-js.mjs,
# scripts/parent-updates-to-js.mjs; gotcha G-008). User-visible content, so at least T1, never "docs".
# docs/CHANGELOG.md and docs/changes/ (read by SystemTrustController for the trust panel) are not listed:
# an existing test keeps a changelog-only change at R0, and changing that rule is a separate decision.
_RUNTIME_CONTENT_T1_PATTERNS = (
    "docs/PARENT_UPDATES.yml",
    "docs/parent-updates/**",
    "docs/STAFF_UPDATES.yml",
    "docs/staff-updates/**",
)

_T2_PREFIXES = (
    "backend/",
    "composer.json",
    "composer.lock",
    "frontend/package.json",
    "frontend/package-lock.json",
    "scripts/",
)

_NON_DEPLOYABLE_PATTERNS = (
    "backend/tests/**",
    "frontend/e2e/**",
    "frontend/e2e-fullstack/**",
    "frontend/playwright*.config.js",
    "frontend/**/__tests__/**",
    "frontend/**/*.test.js",
    "frontend/**/*.test.ts",
    "frontend/**/*.test.tsx",
    "scripts/tests/**",
    "scripts/ci/**",
    "docs/**",
    "operations/closeout/**",
)

_DEPLOYABLE_EXACT = {
    "composer.json",
    "composer.lock",
    ".github/workflows/deploy.yml",
}

# The Deploy step's executor, moved out of deploy.yml verbatim (#4051). It runs from the
# workflow's own checkout, not from the Pi's app tree, so it is classified exactly like
# deploy.yml everywhere below: control plane, never application runtime, gate policy.
_DEPLOY_EXECUTOR_PATHS = frozenset({
    "scripts/production-deploy/pi-remote-deploy.sh",
    "scripts/production-deploy/render_pi_remote_deploy.py",
    # The gate and 20-minute watch that judge a release (#4560 review): never self-judged by an auto range.
    "scripts/post-deploy-verify.py",
})

# Request files that start production-SSH dump workflows (#3964): never docs-only.
_WORKFLOW_TRIGGER_PATHS = frozenset({
    "operations/closeout/bug-queue-dump.request.md",
    "operations/closeout/bug-detail-dump.request.md",
})

_WORKFLOW_ONLY_PREFIXES = (
    ".github/",
    "scripts/governance/",
    "scripts/tests/",
)

_CONTROL_PLANE_PREFIXES = (
    ".github/",
    "scripts/governance/",
    "governance/",
    "docs/governance/",
)

_CONTROL_PLANE_EXACT = {
    "AGENTS.md",
    "CLAUDE.md",
    "codex.md",
}

# These definitions are exercised against production by ui-smoke.yml via
# frontend/playwright.config.js. Changing their skip/assertion behavior changes
# release evidence even though none of these files is deployed to the app.
# Keep local-only e2e fixtures and ordinary unit tests on their normal path.
_PRODUCTION_SMOKE_CONTROL_EXACT = {
    "frontend/playwright.config.js",
}

# Which frontend/e2e files really run against production (#5201). Derived, never hand-listed: the
# workflows that are not PR-only name specs and npm scripts; the scripts name Playwright configs; the
# configs say which specs they match and ignore; the specs import fixtures. Everything else under
# frontend/e2e (clarity specs, ui-foundation specs, visual baselines, fixtures only those import) runs
# in PR CI against a fake-data Vite fixture and is a test like any other. Whatever cannot be derived
# (no workflows or config on disk, unparsable config, unknown file kind) counts as production.
_E2E_PR_ONLY_WORKFLOWS = (
    "ci.yml",
    "presubmit.yml",
    "ui-preview.yml",
)
_E2E_DERIVED_PATTERNS = ("frontend/e2e/**", "frontend/e2e-fullstack/**")
# Directories the derivation reads, as git cone-mode sparse-checkout entries. A checkout that loads this module
# from `scripts/governance` alone (the release train's trusted-policy / gate-target / gate-trusted checkouts in
# deploy.yml) must carry all of them, or every e2e path falls back to T3 there and a declaration made in a full
# checkout is judged invalid. Cone mode also brings the files directly under `frontend/` (package.json and the
# Playwright configs) with `frontend/e2e`. A test pins every sparse checkout of scripts/governance to this list.
E2E_DERIVATION_INPUT_PATHS = (
    ".github/actions",
    ".github/scripts",
    ".github/workflows",
    "frontend/e2e",
    "frontend/scripts",
    "scripts",
)
_E2E_PREFIX = "frontend/e2e/"
_E2E_FULLSTACK_PREFIX = "frontend/e2e-fullstack/"
_E2E_NON_PRODUCTION_KINDS = (
    "fixtures/ui-foundation/",
    "__screenshots__/",
)
_E2E_REF_RE = re.compile(r"\b(e2e(?:-fullstack)?/[\w./-]+?\.(?:spec|test|fullstack)\.[cm]?js)\b")
_E2E_FULLSTACK_CMD_RE = re.compile(r"playwright\s+test[^\n]*\be2e-fullstack\b")
_E2E_CONFIG_ARG_RE = re.compile(r"(?:-c|--config)[ =]+(\S+\.config\.[cm]?js)")
_E2E_NPM_RUN_RE = re.compile(r"npm run ([\w:.-]+)")
_JS_REGEX_RE = re.compile(r"/((?:\\.|\[(?:\\.|[^\]\\\n])*\]|[^/\\\n\[])+)/([a-z]*)")
_E2E_IMPORT_RE = re.compile(r"""(?:\bfrom\s*|\bimport\s*\(?\s*|\brequire\s*\(\s*)['"](\.{1,2}/[^'"]+)['"]""")
_E2E_FIXTURE_SUFFIXES = (".js", ".mjs", ".cjs", ".html", ".vue")
_E2E_SPEC_SUFFIXES = (".spec.js", ".test.js", ".spec.mjs", ".test.mjs", ".spec.cjs", ".test.cjs")
_E2E_DEFAULT_MATCH = re.compile(r"(?:test|spec)\.[cm]?[jt]s$")


def _e2e_resolve_import(root: Path, origin: Path, spec: str) -> Path | None:
    base = (origin.parent / spec)
    for candidate in (base, *(base.with_name(base.name + ext) for ext in (".js", ".mjs", ".cjs")), base / "index.js"):
        if candidate.is_file():
            return candidate.resolve()
    return None


class _Underivable(Exception):
    """The production e2e set cannot be derived exactly; every e2e file then counts as production."""


# Any path-like token naming a script, whatever runs it (bash/sh/zsh/node/python, source, ". x", bare, ./x), written
# relative to the repo root, to frontend/ (working-directory) or via ../ or an env prefix.
_E2E_SCRIPT_CALL_RE = re.compile(
    r"(?<![\w./$-])(?:\$\{?\w+\}?/|(?:\.{1,2}/)*)((?:frontend/)?(?:\.github/)?scripts/[\w./-]+\.(?:sh|mjs|cjs|js|py|ts)(?![\w.-]))")
_E2E_ACTION_USE_RE = re.compile(r"(?m)^\s*(?:-\s*)?uses:\s*\./(\.github/actions/[\w./-]+?)/?\s*$")
_E2E_RUNS_PLAYWRIGHT_RE = re.compile(r"playwright\s+test|['\"]playwright['\"]|\btest:e2e")
_E2E_PLAYWRIGHT_CONFIG_ARG_RE = re.compile(r"playwright\s+test[^\n]*?(?:\s-c|\s--config)[ =]+(\S+)")
_E2E_SCREENSHOT_RE = re.compile(r"toHaveScreenshot|toMatchSnapshot|toMatchAriaSnapshot")
_E2E_ALLOWED_IMPORTS = frozenset({"@playwright/test", "node:fs", "node:os", "node:path", "node:url", "fs", "os", "path"})


def _e2e_read(file: Path) -> str:
    if not file.is_file():
        raise _Underivable(f"cannot read {file}")
    return file.read_text(encoding="utf-8", errors="replace")


def _e2e_sources(root: Path) -> list[tuple[str, bool]]:
    """(text, is_workflow) of every production workflow plus the scripts and actions it calls (one level)."""

    folder = root / ".github" / "workflows"
    if not folder.is_dir():
        raise _Underivable("no workflows")
    sources: list[tuple[str, bool]] = []
    seen: set[str] = set()
    for item in sorted(folder.glob("*.yml")):
        if item.name in _E2E_PR_ONLY_WORKFLOWS:
            continue
        text = item.read_text(encoding="utf-8", errors="replace")
        sources.append((text, True))
        called = [m.group(1) for m in _E2E_SCRIPT_CALL_RE.finditer(text)]
        called += [f"{m.group(1)}/action.yml" for m in _E2E_ACTION_USE_RE.finditer(text)]
        for rel in called:
            if rel in seen:
                continue
            seen.add(rel)
            # A step may run in the repo root or in frontend/ (working-directory); read whichever exists.
            found = [root / base / rel for base in ("", "frontend") if (root / base / rel).is_file()]
            if not found:
                raise _Underivable(f"workflow calls {rel}, which cannot be read")
            sources.extend((item.read_text(encoding="utf-8", errors="replace"), False) for item in found)
    return sources


def _e2e_parse_regex_list(text: str, start: int) -> list[re.Pattern]:
    """Parse ``[/re/, /re/]`` or one ``/re/`` at ``start``; any other token is not understood exactly."""

    patterns: list[re.Pattern] = []
    pos = start
    bracket = text[pos:pos + 1] == "["
    if bracket:
        pos += 1
    while True:
        while pos < len(text) and text[pos] in " \t\r\n,":
            pos += 1
        if bracket and text[pos:pos + 1] == "]":
            return patterns
        found = _JS_REGEX_RE.match(text, pos)
        if found is None or found.group(2):
            raise _Underivable("pattern is not a plain regex literal")
        try:
            patterns.append(re.compile(found.group(1)))
        except re.error as exc:
            raise _Underivable(f"regex not translatable: {exc}") from exc
        pos = found.end()
        if not bracket:
            return patterns


def _e2e_config_rules(root: Path, config: str, depth: int = 0) -> tuple[list[re.Pattern], list[re.Pattern]]:
    """Read (match, ignore) from a Playwright config, or raise _Underivable when it is not understood exactly."""

    file = root / "frontend" / config
    text = re.sub(r"/\*.*?\*/", "", _e2e_read(file), flags=re.DOTALL)
    text = re.sub(r"(?m)^\s*//.*$|(?<=[,;{\[])[ \t]*//.*$", "", text)
    imported = False
    for module in re.findall(r"""(?:\bfrom\s*|\bimport\s*\(?\s*|\brequire\s*\(\s*)['"]([^'"]+)['"]""", text):
        if module in _E2E_ALLOWED_IMPORTS:
            continue
        if module.startswith("./") and module.endswith(".config.js") and depth == 0:
            _e2e_config_rules(root, (Path(config).parent / module[2:]).as_posix(), depth + 1)  # parent must be exact too
            imported = True
        else:
            raise _Underivable(f"config imports {module}")
    projects = text.find("projects:")
    for key in ("testMatch", "testIgnore", "testDir"):
        spots = [m.start() for m in re.finditer(rf"\b{key}\b", text)]
        if len(spots) > 1 or (projects >= 0 and any(spot > projects for spot in spots)):
            raise _Underivable(f"{key} is set more than once or per project")
    allowed_dirs = {".", "./"} if Path(config).parent.name == "e2e" else {"./e2e", "e2e", "./e2e/"}
    test_dir = re.search(r"""\btestDir:\s*['"]([^'"]*)['"]""", text)
    if test_dir is None and re.search(r"\btestDir\b", text):
        raise _Underivable("testDir is not a literal")
    if test_dir is not None and test_dir.group(1) not in allowed_dirs:
        raise _Underivable("non-default testDir")
    if test_dir is None and not imported:
        raise _Underivable("no testDir")
    ignore: list[re.Pattern] = []
    match: list[re.Pattern] = [_E2E_DEFAULT_MATCH]
    has_ignore = re.search(r"\btestIgnore:\s*", text)
    has_match = re.search(r"\btestMatch:\s*", text)
    if has_ignore:
        ignore = _e2e_parse_regex_list(text, has_ignore.end())
    if has_match:
        match = _e2e_parse_regex_list(text, has_match.end())
    if imported and not (has_ignore and has_match):
        raise _Underivable("config inherits match rules from another config")
    return match, ignore


def _e2e_scan_source(text: str, is_workflow: bool, scripts: dict, explicit: set, configs: set) -> None:
    if not is_workflow and not _E2E_RUNS_PLAYWRIGHT_RE.search(text):
        return
    before = (len(explicit), len(configs))
    resolved = False

    def check_args(where: str) -> None:
        for arg in _E2E_PLAYWRIGHT_CONFIG_ARG_RE.findall(where):
            if "$" in arg or not re.fullmatch(r"\S+\.config\.[cm]?js", arg.strip("\"'")):
                raise _Underivable("playwright config argument is not a literal path")

    check_args(text)
    if _E2E_FULLSTACK_CMD_RE.search(text):
        raise _Underivable("production source targets fullstack acceptance suite")
    explicit.update(f"frontend/{ref}" for ref in _E2E_REF_RE.findall(text))
    configs.update(arg.removeprefix("./") for arg in _E2E_CONFIG_ARG_RE.findall(text))
    for name in _E2E_NPM_RUN_RE.findall(text):
        script = scripts.get(name, "")
        if _E2E_FULLSTACK_CMD_RE.search(script):
            raise _Underivable("production workflow calls npm script targeting fullstack acceptance suite")
        explicit.update(f"frontend/{ref}" for ref in _E2E_REF_RE.findall(script))
        if "playwright test" in script:
            check_args(script)
            arg = _E2E_CONFIG_ARG_RE.search(script)
            configs.add(arg.group(1).removeprefix("./") if arg else "playwright.config.js")
            resolved = True
    if re.search(r"playwright test(?![^\n]*(?:-c|--config))", text):
        configs.add("playwright.config.js")
        resolved = True
    if not is_workflow and not resolved and (len(explicit), len(configs)) == before:
        raise _Underivable("a script runs Playwright without a resolvable config or spec")


def _derive_production_e2e(root: Path):
    """(paths, rules, screenshots) for what production workflows run, or None if underivable.

    ``paths`` are the frontend/e2e files and Playwright configs reached today; ``rules`` are the
    (match, ignore) regexes of every production config, so a spec that is new in a PR is judged by
    name the same way whichever commit the classifier runs from; ``screenshots`` is true when a
    production file asserts on a stored baseline (then every baseline is release evidence).
    """

    try:
        return _derive_or_raise(root)
    except (_Underivable, OSError, ValueError, re.error):
        return None


def _derive_or_raise(root: Path):
    scripts = json.loads(_e2e_read(root / "frontend" / "package.json")).get("scripts", {})
    explicit: set[str] = set()
    configs: set[str] = set()
    for text, is_workflow in _e2e_sources(root):
        _e2e_scan_source(text, is_workflow, scripts, explicit, configs)
    e2e_dir = root / "frontend" / "e2e"
    on_disk = sorted(
        item for item in e2e_dir.rglob("*")
        if item.is_file() and item.name.endswith(_E2E_SPEC_SUFFIXES)
    ) if e2e_dir.is_dir() else []
    production: set[str] = set(explicit)
    rule_sets: list[tuple[list[re.Pattern], list[re.Pattern]]] = []
    for config in sorted(configs):
        rules = _e2e_config_rules(root, config)
        production.add(f"frontend/{config}")
        rule_sets.append(rules)
        match, ignore = rules
        for item in on_disk:
            rel = item.relative_to(root).as_posix()
            if any(rx.search(rel) for rx in match) and not any(rx.search(rel) for rx in ignore):
                production.add(rel)
    # Fixtures and helpers that a production spec imports (transitively) are part of what it asserts.
    queue = [root / path for path in sorted(production) if path.startswith(_E2E_PREFIX) and (root / path).is_file()]
    seen = {item.resolve() for item in queue}
    screenshots = False
    while queue:
        origin = queue.pop()
        source = origin.read_text(encoding="utf-8", errors="replace")
        screenshots = screenshots or bool(_E2E_SCREENSHOT_RE.search(source))
        for spec in _E2E_IMPORT_RE.findall(source):
            target = _e2e_resolve_import(root, origin, spec)
            if target is not None and target not in seen:
                seen.add(target)
                try:
                    relative = target.relative_to(e2e_dir.resolve()).as_posix()
                except ValueError:
                    continue  # imports of frontend/src are runtime files, classified on their own
                queue.append(target)
                production.add(_E2E_PREFIX + relative)
    return frozenset(production), tuple(rule_sets), screenshots


_E2E_ROOT = Path(globals()["__file__"]).resolve().parents[2] if "__file__" in globals() else None
_E2E_CACHE: dict[Path, tuple | None] = {}


def _production_e2e(root: Path | None):
    root = root or _E2E_ROOT
    if root is None:
        return None
    if root not in _E2E_CACHE:
        _E2E_CACHE[root] = _derive_production_e2e(root)
    return _E2E_CACHE[root]


def production_e2e_paths(root: Path | None = None) -> frozenset[str] | None:
    """Derived production e2e set for a checkout (cached); None when it cannot be derived."""

    derived = _production_e2e(root)
    return None if derived is None else derived[0]


def is_production_e2e_path(path: str, root: Path | None = None) -> bool:
    """Whether a frontend/e2e path (or a production Playwright config) is release evidence for production."""

    derived = _production_e2e(root)
    if derived is None:
        return True
    paths, rules, screenshots = derived
    if path in paths:
        return True  # what a production workflow reaches always wins over any path-kind carve-out below
    if path.startswith(_E2E_FULLSTACK_PREFIX):
        return False  # derived succeeded without any production workflow/config referencing e2e-fullstack
    if not path.startswith(_E2E_PREFIX):
        return False
    relative = path[len(_E2E_PREFIX):]
    if relative.startswith("__screenshots__/"):
        return screenshots  # baselines have no owner in their name: all lowered, or all kept
    if relative.startswith("fixtures/ui-foundation/") or path.endswith(("-playwright.config.js", ".md")):
        return False
    if relative.startswith("fixtures/") and path.endswith(_E2E_SPEC_SUFFIXES):
        return True  # unit tests of the production guards (read-only app guard, export guard...) keep their tier
    if path.endswith(_E2E_SPEC_SUFFIXES):
        return any(
            any(rx.search(path) for rx in match) and not any(rx.search(path) for rx in ignore)
            for match, ignore in rules
        )
    if path.endswith(_E2E_FIXTURE_SUFFIXES):
        # Decided by this tree's own import graph, never by whether the file exists here (a file-existence test made
        # the same PR T0 in the PR checkout and T3 in the deployed-policy checkout). A fixture is production iff a
        # production spec in THIS tree imports it, and that was checked above (`path in paths`). A file this tree
        # lacks cannot be imported by this tree's specs, so it is not production here. The tree that has both the
        # file and its importing spec (the target side, which deploy.yml also requires to accept the range) still
        # raises it to T3, so a new fixture a production spec imports is T3 overall.
        return False
    return True


_T3_MARKERS = (
    "billing",
    "payment",
    "invoice",
    "entitlement",
    "session deduction",
    "auth",
    "authorization",
    "permission",
    "identity",
    "credential",
    "password",
    "secret",
    "token",
    "migration",
    "repair",
    "restore",
    "drop table",
    "delete from",
    "production-activation",
)

_T2_MARKERS = (
    "schedule",
    "attendance",
    "classsession",
    "cross-campus",
    "webhook",
    "cron",
)

_ACTIVATION_T3_PREFIXES = tuple(
    prefix for prefix in _T3_PREFIXES
    # Merge-effective control plane: not deployed to the app host, so not an activation signal.
    if prefix not in {".github/workflows/", "governance/", "docs/governance/", *_MERGE_ONLY_T3_PREFIXES}
)
_ACTIVATION_T3_PATH_TERMS = (
    "auth", "billing", "payment", "identity", "credential", "password",
    "secret", "token", "permission",
)
_SAFE_NON_PRODUCTION_WORKFLOWS = {
    ".github/workflows/autonomous-convergence.yml",
}

# A sensitive path is an input signal, not a decision by itself. These paths
# remain Founder-required because they are the release/control plane, an
# irreversible data boundary, or a service whose public contract is an
# entitlement/ledger mutation even when the changed lines look small.
# Single source (#5201 row 16e): every T3 prefix except the merge-only control plane and the
# guarded-activation controllers. A test pins the derived tuple to the pre-change literal.
_ALWAYS_FOUNDER_ACTIVATION_PREFIXES = tuple(
    prefix for prefix in _T3_PREFIXES
    if prefix not in _MERGE_ONLY_T3_PREFIXES and prefix not in _GUARDED_ACTIVATION_T3_PREFIXES
)
_ALWAYS_FOUNDER_ACTIVATION_PATH_TERMS = (
    "credential", "password", "secret", "token", "permission",
)

# Generated release-note bundles are deployable frontend assets, but their
# historical text must not be treated as the effect of the current change.
_SEMANTIC_SCAN_EXCLUDED_PATHS = {
    "frontend/src/lib/changelogDraft.generated.js",
    "frontend/src/lib/staffUpdates.generated.js",
}

_FOUNDER_EFFECT_PATTERNS = (
    ("irreversible/data operation", re.compile(
        r"\b(?:migration|repair|restore|drop\s+table|truncate|delete\s+from|backfill|reconcile)\b",
    )),
    ("billing/ledger semantics", re.compile(
        r"\b(?:refund|ledger|writeoff|write-off|settle|capture|charge|payable|deduct|"
        r"session\s+deduction|invoice\s+total|payment\s+amount|contract\s+price|"
        r"countmodecharge|calculate(?:charge|amount|total)|recalculate)\b",
    )),
    ("authentication/privilege boundary", re.compile(
        r"(?:\bauth\s*\(|\b(?:authenticate|authentication|authorize|authorization|login|logout|password|"
        r"credential|oauth|sso|sanctum|bearer|access[_-]?token|refresh[_-]?token|"
        r"privilege|grant|revoke|assign[_-]?role|permission|"
        r"(?:link|unlink|bind|unbind|associate|merge|split)[_-]?(?:identity|guardian)|"
        r"(?:identity|guardian)[_-]?(?:link|unlink|bind|unbind|associate|merge|split))\b)",
    )),
    ("authentication/privilege boundary", re.compile(
        r"createtoken|forcefill\s*\(|hash::make|gate::|->\s*roles\s*\(\s*\)|syncroles|givepermission", re.I,
    )),
    ("privacy/legal boundary", re.compile(
        r"\b(?:pii|personal\s+data|privacy|gdpr|legal|consent|retention)\b",
    )),
    ("runtime write", re.compile(
        r"(?:->|::)\s*(?:create(?:many)?|update(?:orcreate)?|save|delete|destroy|"
        r"forcedelete|insert|upsert|attach|detach|sync|increment|decrement)\s*\(",
    )),
)
_BROAD_MUTATION_RE = re.compile(r"\b(?:foreach|chunk(?:byid)?|each(?:byid)?|bulk|mass)\b")
_MAX_GUARDED_SENSITIVE_FILES = 3
_MAX_GUARDED_SENSITIVE_LINES = 240


_MIGRATION_PREFIX = "backend/database/migrations/"
# Founder 2026-10-14（三）補充 #1: identity/authz tables never take the additive
# path, whatever the change (matched on every table the file names). Founder
# 2026-10-28 A removed the billing tables (invoice, payment, ledger, package,
# contract/StudentClass, ...) from this list; identity, auth, permission,
# credential, token, security, PII and control tables stay excluded.
# The author's `Additive-Migration: yes` declaration and Codex's confirmation on
# the final head carry the rest of the judgement; this list is not meant to be
# a complete vocabulary of sensitive data.
_ADDITIVE_EXCLUDED_TABLE_RE = re.compile(
    r"user|role|permission|capabilit|auth|token|password|login|guardian|identity|parent|binding|"
    r"apiclient|api_client|security|grant|teacher|credential|secret|bank|"
    r"^student$|singin|rfid|swipe|pop_|system_setting|_members|"
    r"pii|legal|medical|national|personal|consent|export",
    re.IGNORECASE,
)
_SCHEMA_TABLE_ARG_RE = re.compile(r"Schema\s*::\s*\w+\s*\(\s*S(\d+)", re.IGNORECASE)
_ADDITIVE_DECLARATION_RE = re.compile(r"^Additive-Migration:[ \t]*yes[ \t]*\r?$", re.IGNORECASE | re.MULTILINE)
# Markup that hides a line from the rendered PR body does not carry a declaration.
_HIDDEN_MARKUP_RE = re.compile(r"<!--.*?(?:-->|\Z)|^[ \t]*(```|~~~).*?(?:^[ \t]*\1|\Z)", re.DOTALL | re.MULTILINE)


def declares_additive_migration(body: str) -> bool:
    """The PR author's explicit opt-in (Founder 2026-10-14（三）補充 #1)."""

    return bool(_ADDITIVE_DECLARATION_RE.search(_HIDDEN_MARKUP_RE.sub("", body or "")))


# Founder 2026-10-14 (三)④: a migration that only adds tables/columns/plain
# indexes deploys like other reversible T2 work (expand/contract). This is an
# allowlist: the file is lexed (strings become S, comments vanish), down() is
# cut out (deploy.yml never runs migrate:rollback), and what is left must
# reduce to the bare Laravel skeleton using only the statements below.
# Anything else (raw SQL, facades, data writes, unique/foreign keys, change(),
# drop/rename, loops, dynamic calls) keeps the Founder gate. A false negative
# only costs a Founder approval.
_MIGRATION_ALLOWED_USES = (
    r"use\s+\\?Illuminate\\Database\\Migrations\\Migration\s*;",
    r"use\s+\\?Illuminate\\Database\\Schema\\Blueprint\s*;",
    r"use\s+\\?Illuminate\\Support\\Facades\\Schema\s*;",
)
_BLUEPRINT_METHODS = (
    "id|increments|bigincrements|string|char|text|tinytext|mediumtext|longtext|integer|tinyinteger|"
    "smallinteger|mediuminteger|biginteger|unsignedinteger|unsignedtinyinteger|unsignedsmallinteger|"
    "unsignedmediuminteger|unsignedbiginteger|decimal|unsigneddecimal|float|double|boolean|date|datetime|"
    "datetimetz|time|timetz|timestamp|timestamptz|timestamps|timestampstz|nullabletimestamps|softdeletes|"
    "softdeletestz|json|jsonb|enum|set|uuid|ulid|year|binary|ipaddress|macaddress|remembertoken|"
    "nullable|default|after|first|comment|unsigned|usecurrent|usecurrentonupdate|index"
)
_LITERAL_ARGS = r"(?:S\d+|-?\d+(?:\.\d+)?|true|false|null|\[|\]|,|\s)*"
_COLUMN_CHAIN = (
    rf"\$\w+\s*->\s*(?:{_BLUEPRINT_METHODS})\s*\({_LITERAL_ARGS}\)"
    rf"(?:\s*->\s*(?:{_BLUEPRINT_METHODS})\s*\({_LITERAL_ARGS}\))*"
)
_SCHEMA_BLOCK_RE = re.compile(
    r"Schema\s*::\s*(?P<kind>create|table)\s*\(\s*S(?P<table>\d+)\s*,\s*(?:static\s+)?(?:"
    r"function\s*\(\s*Blueprint\s+\$\w+\s*\)\s*(?::\s*void\s*)?\{(?P<body>[^{}]*)\}"
    r"|fn\s*\(\s*Blueprint\s+\$\w+\s*\)\s*=>(?P<arrow>[^;{}]*)"
    r")\s*\)\s*;",
    re.IGNORECASE,
)
_CHAIN_RE = re.compile(rf"\s*{_COLUMN_CHAIN}\s*", re.IGNORECASE)
_METHOD_CALL_RE = re.compile(r"->\s*(\w+)\s*\(([^()]*)\)")
# On an existing table only nullable columns without a default are
# expand-safe: the previous release must keep inserting rows after a code
# rollback, and a default would silently fill every historical row (the
# module-migration rule M2 then requires a backfill, i.e. a data write).
_KEY_METHODS = {"id", "increments", "bigincrements"}
_INTEGER_HELPERS = {
    f"{prefix}{size}integer" for prefix in ("", "unsigned") for size in ("", "tiny", "small", "medium", "big")
}
_NULLABLE_HELPERS = {"timestamps", "timestampstz", "nullabletimestamps", "softdeletes", "softdeletestz",
                     "remembertoken", "index"}


def _table_column_is_expand_safe(calls: list[tuple[str, str]]) -> bool:
    """A column added to an existing table: no new key, nullable, no default."""

    first, first_args = calls[0]
    if first in _KEY_METHODS or re.search(r"\btrue\b", first_args, re.IGNORECASE):
        return False
    # integer('x', $autoIncrement, ...): PHP coerces 1, 'yes' etc. to true, so
    # every argument after the column name must be omitted or literally false.
    if first in _INTEGER_HELPERS and any(
        arg.strip().lower() != "false" for arg in first_args.split(",")[1:]
    ):
        return False
    if first == "index":
        return len(calls) == 1
    # timestamps()/softDeletes()/rememberToken() start nullable but return a
    # mutable definition: their chained modifiers are evaluated like any column.
    nullable, defaulted, current = first in _NULLABLE_HELPERS, False, False
    for name, args in calls[1:]:  # the last call of each modifier wins
        value = args.strip().lower()
        if name == "nullable":
            nullable = value in {"", "true"}
        elif name == "default":
            defaulted = value not in {"", "null"}
        elif name in {"usecurrent", "usecurrentonupdate"}:
            current = True  # its own flag: a later default(null) does not clear it
    return nullable and not defaulted and not current


def _schema_block_is_additive(kind: str, statements: list[str]) -> bool:
    for statement in statements:
        if not _CHAIN_RE.fullmatch(statement):
            return False
        calls = [(name.lower(), args) for name, args in _METHOD_CALL_RE.findall(statement)]
        if kind == "table" and not _table_column_is_expand_safe(calls):
            return False
    return True


def _reduce_schema_block(match: re.Match) -> str:
    statements = _block_statements(match)
    return " " if statements and _schema_block_is_additive(match.group("kind").lower(), statements) else match.group(0)


_SCHEMA_COND = r"!?\s*Schema\s*::\s*has(?:table|column)\s*\(\s*S\d+\s*(?:,\s*S\d+\s*)?\)"
_SCHEMA_GUARD_RE = re.compile(
    rf"if\s*\(\s*{_SCHEMA_COND}(?:\s*(?:&&|\|\|)\s*{_SCHEMA_COND})*\s*\)\s*"
    r"(?:\{\s*(?:return\s*;\s*)?\}|return\s*;)",
    re.IGNORECASE,
)
_MIGRATION_SKELETON_RE = re.compile(
    r"<\?php\s*(?:(?:" + "|".join(_MIGRATION_ALLOWED_USES) + r")\s*)*"
    r"(?:return\s+new\s+class\s+extends\s+Migration|class\s+\w+\s+extends\s+Migration)\s*\{\s*"
    r"public\s+function\s+up\s*\(\s*\)\s*(?::\s*void\s*)?\{\s*\}\s*(?:DOWN\s*)?\}\s*;?\s*",
    re.IGNORECASE,
)
_DOWN_HEAD_RE = re.compile(r"public\s+function\s+down\s*\(\s*\)\s*(?::\s*void\s*)?\{", re.IGNORECASE)


def _lex_php(source: str, literals: list[str] | None = None) -> str | None:
    """Replace string literals with S<n> and drop comments; None if unsure.

    ``literals`` receives the n-th literal's text (a literal with a backslash
    gets a value no table or column name can equal).
    """

    out: list[str] = []
    i, n, count = 0, len(source), 0
    while i < n:
        c = source[i]
        if c in "'\"":
            j = i + 1
            while j < n and source[j] != c:
                if c == '"' and source[j] in "${":
                    return None  # interpolation can run code
                j += 2 if source[j] == "\\" else 1
            if j >= n:
                return None
            if literals is not None:
                text = source[i + 1:j]
                literals.append("\0" if "\\" in text else text)
            out.append(f" S{count} ")
            count += 1
            i = j + 1
        elif source.startswith("#[", i):
            return None  # PHP 8 attribute, not a comment
        elif source.startswith(("//", "#"), i):
            # PHP ends a line comment at \n, \r or ?>; be stricter and refuse ?>.
            j = i
            while j < n and source[j] not in "\r\n":
                if source.startswith("?>", j):
                    return None
                j += 1
            i = j
        elif source.startswith("/*", i):
            j = source.find("*/", i + 2)
            if j < 0:
                return None
            out.append(" ")
            i = j + 2
        elif c == "`" or source.startswith(("<<<", "?>"), i):
            return None
        else:
            out.append(c)
            i += 1
    return "".join(out)


_HELPER_DROPS = {
    "droptimestamps": {"timestamps", "nullabletimestamps"},
    "droptimestampstz": {"timestampstz"},
    "dropsoftdeletes": {"softdeletes"},
    "dropsoftdeletestz": {"softdeletestz"},
    "dropremembertoken": {"remembertoken"},
}
# Columns each helper adds; a string argument (softDeletes('archived_at')) replaces the default.
_HELPER_COLUMNS = {
    "timestamps": ["created_at", "updated_at"], "timestampstz": ["created_at", "updated_at"],
    "nullabletimestamps": ["created_at", "updated_at"], "softdeletes": ["deleted_at"],
    "softdeletestz": ["deleted_at"], "remembertoken": ["remember_token"],
}
_DROP_TABLE_RE = re.compile(r"Schema\s*::\s*(?:dropIfExists|drop)\s*\(\s*S(\d+)\s*\)\s*;", re.IGNORECASE)
_DROP_ARGS_RE = re.compile(r"(?:S\d+|\[|\]|,|\s)*")


def _block_statements(match: re.Match) -> list[str]:
    if match.group("arrow") is not None:
        return [match.group("arrow")]
    return [part for part in match.group("body").split(";") if part.strip()]


def _index_name(table: str, columns: list[str]) -> str:
    return re.sub(r"[-.]", "_", f"{table}_{'_'.join(columns)}_index".lower())


def _add_index(entry: dict[str, set], table: str, columns: list[str], explicit: list[str]) -> None:
    # dropIndex(['a', 'b']) derives the conventional name, so the column form
    # only drops an implicitly named index on exactly those columns, in order.
    if explicit:
        entry["index_names"].add(explicit[0])
    else:
        entry["index_names"].add(_index_name(table, columns))
        entry["index_columns"].add(tuple(columns))


def _up_additions(code: str, literals: list[str]) -> dict[str, dict[str, set]]:
    """Tables created and, per table, the columns, helpers and indexes up() adds."""

    added: dict[str, dict[str, set]] = {}
    for match in _SCHEMA_BLOCK_RE.finditer(code):
        table = literals[int(match.group("table"))]
        entry = added.setdefault(table, {"created": set(), "columns": set(), "helpers": set(),
                                         "index_names": set(), "index_columns": set()})
        if match.group("kind").lower() == "create":
            entry["created"].add(table)
        for statement in _block_statements(match):
            calls = [(name.lower(), args) for name, args in _METHOD_CALL_RE.findall(statement)]
            if not calls:
                continue
            first, args = calls[0]
            names = [literals[int(i)] for i in re.findall(r"S(\d+)", args)]
            if first == "index":
                inside = re.search(r"\[(.*?)\]", args)
                columns = [literals[int(i)] for i in re.findall(r"S(\d+)", inside.group(1))] if inside else names[:1]
                rest = [literals[int(i)] for i in re.findall(r"S(\d+)", args[inside.end():] if inside else "")]
                _add_index(entry, table, columns, rest[:1] if inside else names[1:2])
            elif first in _NULLABLE_HELPERS:
                # helper name + its column arguments, so the drop must name the same columns
                entry["helpers"].add((first, tuple(names)))
                entry["columns"].update(names or _HELPER_COLUMNS.get(first, []))
            elif names:
                entry["columns"].add(names[0])
                for name, chained in calls[1:]:
                    if name == "index":
                        explicit = [literals[int(i)] for i in re.findall(r"S(\d+)", chained)]
                        _add_index(entry, table, names[:1], explicit[:1])
    return added


def _down_is_inverse(down: str, literals: list[str], added: dict[str, dict[str, set]]) -> bool:
    """down() may only drop what up() added: its tables, columns, indexes and helpers."""

    def drop_table(match: re.Match) -> str:
        table = literals[int(match.group(1))]
        return " " if table in added.get(table, {}).get("created", set()) else match.group(0)

    def drop_block(match: re.Match) -> str:
        entry = added.get(literals[int(match.group("table"))])
        if match.group("kind").lower() != "table" or entry is None:
            return match.group(0)
        for statement in _block_statements(match):
            call = re.fullmatch(r"\s*\$\w+\s*->\s*(\w+)\s*\(([^()]*)\)\s*", statement)
            if not call or not _DROP_ARGS_RE.fullmatch(call.group(2)):
                return match.group(0)
            name, args = call.group(1).lower(), call.group(2)
            ordered = [literals[int(i)] for i in re.findall(r"S(\d+)", args)]
            values = set(ordered)
            if name == "dropcolumn":
                ok = bool(values) and values <= entry["columns"]
            elif name == "dropindex":
                ok = (tuple(ordered) in entry["index_columns"]) if "[" in args else (
                    len(values) == 1 and values <= entry["index_names"])
            else:
                ok = any(helper in _HELPER_DROPS.get(name, set()) and tuple(ordered) == helper_args
                         for helper, helper_args in entry["helpers"])
            if not ok:
                return match.group(0)
        return " "

    for _ in range(4):
        down = _SCHEMA_GUARD_RE.sub(" ", _SCHEMA_BLOCK_RE.sub(drop_block, _DROP_TABLE_RE.sub(drop_table, down)))
    return not down.strip()


def _migration_body_is_additive(source: str) -> bool:
    literals: list[str] = []
    code = _lex_php(source, literals)
    if code is None:
        return False
    # A bare identifier such as S3 would shadow a literal token: fail closed.
    # Case-insensitive, like the block regexes: a bare s0 must not pass as a literal.
    if re.findall(r"\bS(\d+)\b", code, re.IGNORECASE) != [str(i) for i in range(len(literals))]:
        return False
    downs = list(_DOWN_HEAD_RE.finditer(code))
    if len(downs) > 1 or len(re.findall(r"\bfunction\s+down\b", code, re.IGNORECASE)) != len(downs):
        return False
    down = ""
    if downs:
        depth, i = 1, downs[0].end()
        while i < len(code) and depth:
            depth += {"{": 1, "}": -1}.get(code[i], 0)
            i += 1
        if depth:
            return False
        down = code[downs[0].end():i - 1]
        code = code[:downs[0].start()] + " DOWN " + code[i:]
    # An escaped literal may decode to any name: refuse instead of guessing.
    if "\0" in literals:
        return False
    tables = [literals[int(i)] for i in _SCHEMA_TABLE_ARG_RE.findall(code)]
    if any(_ADDITIVE_EXCLUDED_TABLE_RE.search(table) for table in tables):
        return False
    # Any guard in up() can skip an addition it does not name, so a guarded
    # up() may not be rolled back by dropping anything (down() must be empty).
    guarded = re.search(_SCHEMA_COND, code, re.IGNORECASE) is not None
    added = {} if guarded else _up_additions(code, literals)
    if not _down_is_inverse(down, literals, added):
        return False
    for _ in range(4):  # guards may wrap blocks; a few passes cover real nesting
        code = _SCHEMA_GUARD_RE.sub(" ", _SCHEMA_BLOCK_RE.sub(_reduce_schema_block, code))
    return bool(_MIGRATION_SKELETON_RE.fullmatch(code))


# Founder 2026-10-28 A: a declared additive-only migration also activates without
# the click when ``additive_activation_confirmed`` holds (final-head review, and the
# deployed policy's classifier agrees, so the automatic code rollback of
# post-deploy-verify.py range-additive and #4560's watch can act); any other
# migration still holds with exit 12/13.
ADDITIVE_MIGRATION_AUTO_ACTIVATION = True


CODEX_REVIEWER = "chatgpt-codex-connector[bot]"
_CODEX_SUMMARY_MARKER = "<!-- codex-pull-request-review-summary -->"
_CODEX_SUMMARY_ROW_RE = re.compile(
    r"✅ \*\*Completed\*\*\s*<relative-time datetime=\"([^\"]+)\">[^|]*\|\s*`([0-9a-f]{7,40})`"
)


def _iso(value: object) -> datetime | None:
    try:
        parsed = datetime.fromisoformat(str(value).replace("Z", "+00:00"))
    except ValueError:
        return None
    return parsed if parsed.tzinfo else parsed.replace(tzinfo=timezone.utc)


def codex_confirms_head(
    head_sha: str, comments: object, reviews: object, reactions: object
) -> bool:
    """Codex's explicit "no findings" on the exact final head (Founder 2026-10-14（三）補充 #1).

    All of: Codex's review summary marks a review of ``head_sha`` completed; Codex
    posted no review on that commit (a review means findings); and Codex reacted 👍
    on the PR after that completion. Anything missing or malformed is False.
    """

    if not re.fullmatch(r"[0-9a-f]{40}", str(head_sha or "")):
        return False
    if not all(isinstance(value, list) for value in (comments, reviews, reactions)):
        return False

    def by_codex(item: object) -> bool:
        return isinstance(item, Mapping) and (item.get("user") or {}).get("login") == CODEX_REVIEWER

    completed = [
        when for item in comments if by_codex(item) and _CODEX_SUMMARY_MARKER in str(item.get("body") or "")
        for raw, sha in _CODEX_SUMMARY_ROW_RE.findall(str(item.get("body") or ""))
        if head_sha.startswith(sha) and (when := _iso(raw)) is not None
    ]
    if not completed:
        return False
    if any(by_codex(item) and item.get("commit_id") == head_sha for item in reviews):
        return False
    # GitHub keeps one 👍 per user per PR: an older 👍 (an earlier head) fails closed.
    done = max(completed)
    return any(
        by_codex(item) and item.get("content") == "+1" and (_iso(item.get("created_at")) or done) > done
        for item in reactions
    )


def additive_migration_paths(paths: Iterable[str], patch: str) -> set[str]:
    """Return newly added migration files that only add structure.

    Fail closed: if any changed migration is not in the diff, is edited rather
    than added, has a removed line, or fails ``_migration_body_is_additive``,
    none of them count as additive.
    """

    candidates = {
        str(path).replace("\\", "/") for path in paths
        if str(path).replace("\\", "/").startswith(_MIGRATION_PREFIX) and str(path).endswith(".php")
    }
    if not candidates or "diff --git " not in (patch or ""):
        return set()
    additive: set[str] = set()
    for chunk in re.split(r"(?=^diff --git )", patch, flags=re.MULTILINE):
        head, _, body = chunk.partition("\n")
        path = next((c for c in candidates if head.strip() == f"diff --git a/{c} b/{c}"), None)
        if path is None:
            continue
        # A second chunk for the same path (e.g. committed + working-tree
        # diffs) means the classifier can't see one final file: fail closed.
        if path in additive:
            return set()
        # Split on \n only: str.splitlines() also splits on \r, \x0b, \u2028...
        # which PHP treats as whitespace inside one line.
        lines = [line[:-1] if line.endswith("\r") else line for line in body.split("\n")]
        hunks = [index for index, line in enumerate(lines) if line.startswith("@@")]
        # A new file has exactly one "@@ -0,0 +1,N @@" hunk in both git and
        # GitHub API patches; anything else edits an existing migration.
        header = re.match(r"@@ -0,0 \+1(?:,(\d+))? @@", lines[hunks[0]]) if len(hunks) == 1 else None
        if header is None:
            return set()
        content = [line for line in lines[hunks[0] + 1:] if line and not line.startswith("\\ ")]
        if any(not line.startswith("+") for line in content):
            return set()
        # A truncated patch (the GitHub API can cut long ones) could hide the
        # tail of the file: the received lines must match the declared count.
        if len(content) != int(header.group(1) or 1):
            return set()
        source = "\n".join(line[1:] for line in content)
        if not _migration_body_is_additive(source):
            return set()
        additive.add(path)
    return additive if additive == candidates else set()

def _path_matches(path: str, pattern: str) -> bool:
    return fnmatch.fnmatchcase(path, pattern)


def _is_non_runtime_path(path: str) -> bool:
    """Match test/evidence paths explicitly; fnmatch's ** is not recursive."""

    normalized = path.replace("\\", "/")
    parts = normalized.split("/")
    return (
        any(_path_matches(normalized, pattern) for pattern in _NON_DEPLOYABLE_PATTERNS)
        or
        normalized.startswith(("backend/tests/", "frontend/e2e/", "frontend/e2e-fullstack/", "scripts/tests/", "scripts/ci/"))
        or "__tests__" in parts
        or any(part.endswith((".test.js", ".test.ts", ".test.tsx")) for part in parts)
        or normalized.startswith(("docs/", "operations/closeout/"))
    )


def _is_docs_t0_path(path: str) -> bool:
    """Documentation/evidence allowlist for the unknown-path fallback. ``*.md`` means repo root only."""

    normalized = path.replace("\\", "/")
    for pattern in _DOCS_T0_PATTERNS:
        if pattern.endswith("/**"):
            if normalized.startswith(pattern[:-2]):
                return True
        elif pattern.startswith("**/"):
            if normalized == pattern[3:] or normalized.endswith(pattern[2:]):
                return True
        elif normalized.count("/") == pattern.count("/") and _path_matches(normalized, pattern):
            return True
    return False


def _is_runtime_content_path(path: str) -> bool:
    """Docs-tree files the product shows to users; an entry is an exact path or a ``dir/**`` prefix."""

    normalized = path.replace("\\", "/")
    return any(
        normalized.startswith(pattern[:-2]) if pattern.endswith("/**") else normalized == pattern
        for pattern in _RUNTIME_CONTENT_T1_PATTERNS
    )


def _runtime_patch(paths: list[str], patch: str) -> str:
    """Keep semantic-marker scans scoped to deployable file diffs."""

    if not patch or "diff --git " not in patch:
        return patch or ""
    allowed = set(paths)
    chunks = re.split(r"(?=^diff --git )", patch, flags=re.MULTILINE)
    return "\n".join(
        chunk for chunk in chunks
        if any(f"diff --git a/{path} b/{path}" in chunk.split("\n", 1)[0] for path in allowed)
    )


def _semantic_runtime_patch(paths: list[str], patch: str) -> str:
    """Exclude generated historical bundles from current-effect analysis."""

    semantic_paths = [path for path in paths if path not in _SEMANTIC_SCAN_EXCLUDED_PATHS]
    return _runtime_patch(semantic_paths, patch)


def _changed_code_lines(patch: str) -> str:
    """Return the net semantic lines of a unified diff.

    A line which is present on both sides of a hunk is context moved by a
    neighbouring edit, not an effect of the change.  Keeping both copies made
    unrelated markers (for example an existing attendance matcher) escalate a
    display-only change.  Only cancel exact added/removed pairs; unmatched
    additions and removals remain conservative classification evidence.
    """

    changes: list[tuple[str, str]] = []
    for line in (patch or "").splitlines():
        if not line.startswith(("+", "-")) or line.startswith(("+++", "---")):
            continue
        code = line[1:].lstrip()
        if code.startswith(("#", "//", "/*", "*", "<!--", "-->", "<!--")):
            continue
        changes.append((line[0], code.lower()))

    additions = Counter(code for sign, code in changes if sign == "+")
    removals = Counter(code for sign, code in changes if sign == "-")
    cancelled = {code: min(additions[code], removals[code]) for code in additions.keys() & removals.keys()}
    seen: Counter[tuple[str, str]] = Counter()
    lines: list[str] = []
    for sign, code in changes:
        if seen[(sign, code)] < cancelled.get(code, 0):
            seen[(sign, code)] += 1
            continue
        seen[(sign, code)] += 1
        lines.append(code)
    return "\n".join(lines)


_CSS_SELECTOR_LINE_RE = re.compile(r"^\s*[.#][a-z_][a-z0-9_-]*(?:::[a-z-]+|:[a-z-]+)?(?:[\s,>{].*)?$", re.IGNORECASE)


def _semantic_changed_code_lines(patch: str) -> str:
    """Exclude standalone CSS selectors from behavioral-effect detection.

    A selector such as ``.pp-btn-logout:focus-visible`` names a control but
    cannot change the logout/authentication operation. Keep every non-selector
    line, especially JavaScript calls such as ``logout()``, in the conservative
    semantic scan.
    """

    return "\n".join(
        line for line in _changed_code_lines(patch).splitlines()
        if not _CSS_SELECTOR_LINE_RE.fullmatch(line)
    )


def _patch_is_inspectable(paths: list[str], patch: str) -> bool:
    """Return false when a sensitive diff cannot be deterministically inspected."""

    if not patch:
        return False
    if "diff --git " not in patch:
        return bool(_changed_code_lines(patch))
    chunks = re.split(r"(?=^diff --git )", patch, flags=re.MULTILINE)
    for path in paths:
        matching = [
            chunk for chunk in chunks
            if f"diff --git a/{path} b/{path}" in chunk.split("\n", 1)[0]
        ]
        if len(matching) != 1 or not _changed_code_lines(matching[0]):
            return False
    return True


def _founder_effects(changed_code: str, *, include_runtime_write: bool = True) -> list[str]:
    effects = list(dict.fromkeys(label for label, pattern in _FOUNDER_EFFECT_PATTERNS if pattern.search(changed_code)))
    if not include_runtime_write:
        effects = [effect for effect in effects if effect != "runtime write"]
    if effects and _BROAD_MUTATION_RE.search(changed_code):
        effects.append("unbounded or mass mutation")
    return effects


_PROBE_WORKFLOW = ".github/workflows/production-case-dump.yml"
_PROBE_INVENTORY = "docs/governance/PRODUCTION_WORKFLOW_INVENTORY.json"
_PROBE_COMPANION_PATHS = {".agent-session/manifest.json"}
# Anything here in a probe diff (added or removed) means it is no longer a pure
# read-only case edit. Fail closed: a false positive only costs a Founder GO.
_PROBE_UNSAFE_RE = re.compile(
    r"(?:->|::)\s*(?:create(?:many)?|update(?:orcreate)?|save|delete|destroy|forcedelete|insert|upsert|"
    r"attach|detach|sync|increment|decrement|truncate|statement|unprepared|raw|affectingstatement)\b"
    r"|\b(?:update|insert|delete|drop|alter|truncate|replace|grant|revoke|create\s+table|migrate|migration|"
    r"artisan|db:|shell_exec|exec|system|passthru|proc_open|popen|file_put_contents|unlink|rename|curl|"
    r"scp|rsync|ssh|sudo|eval)\b"
    r"|\$\{\{|secrets\.|^env\s*:|^(?:-\s*)?(?:on|permissions|environment|concurrency|inputs|schedule|push|"
    r"pull_request\w*|workflow_\w+|repository_dispatch|cron|uses|run)\s*:|\bcron\b"
)


def is_readonly_probe_only(paths: Iterable[str], patch: str) -> bool:
    """True when the PR only touches the read-only production-case-dump probe.

    Fail closed: needs an inspectable diff for the workflow, no companion path
    outside the session manifest / this workflow's own inventory entry, and no
    write/trigger/secret/ssh/env marker in any changed line.
    """

    files = {str(p).replace("\\", "/") for p in paths if p}
    if _PROBE_WORKFLOW not in files or "diff --git " not in (patch or ""):
        return False
    if files - {_PROBE_WORKFLOW, _PROBE_INVENTORY} - _PROBE_COMPANION_PATHS:
        return False
    for chunk in re.split(r"(?=^diff --git )", patch, flags=re.MULTILINE):
        if not chunk.strip():
            continue
        head = chunk.split("\n", 1)[0]
        if f"diff --git a/{_PROBE_WORKFLOW} b/{_PROBE_WORKFLOW}" in head:
            code = _changed_code_lines(chunk)
            if not code or any(_PROBE_UNSAFE_RE.search(line) for line in code.splitlines()):
                return False
        elif f"diff --git a/{_PROBE_INVENTORY} b/{_PROBE_INVENTORY}" in head:
            if any("production-case-dump.yml" not in line for line in _changed_code_lines(chunk).splitlines()):
                return False
    return True


def is_deployable_path(path: str) -> bool:
    """Return whether a changed path can alter the deployed runtime."""

    if _is_non_runtime_path(path):
        return False
    return path in _DEPLOYABLE_EXACT or path.startswith(("backend/", "frontend/", "scripts/"))


def is_application_runtime_path(path: str) -> bool:
    """Identify paths that require the deployed application revision to move.

    This reuses the deployability classifier while treating workflow and
    governance-only changes as control-plane revisions. It is intentionally
    narrower than ``is_deployable_path`` for the protected Parent Portal
    smoke provenance check.
    """

    normalized = path.replace("\\", "/")
    if normalized.startswith(_WORKFLOW_ONLY_PREFIXES) or normalized in _DEPLOY_EXECUTOR_PATHS:
        return False
    return is_deployable_path(normalized)


def is_control_plane_path(path: str) -> bool:
    """Identify changes effective in the delivery/control plane, not the app."""

    normalized = path.replace("\\", "/")
    return (
        normalized in _CONTROL_PLANE_EXACT
        or normalized in _DEPLOY_EXECUTOR_PATHS
        or normalized.startswith(_CONTROL_PLANE_PREFIXES)
    )


def is_control_plane_only_paths(paths: Iterable[str]) -> bool:
    """Return whether a non-empty change has no application runtime files."""

    normalized = [str(path).replace("\\", "/") for path in paths if path]
    return bool(normalized) and any(is_control_plane_path(path) for path in normalized) and not any(
        is_application_runtime_path(path) for path in normalized
    )


def is_production_activation_sensitive_path(path: str) -> bool:
    """Return whether a path needs the protected production activation boundary."""

    normalized = path.replace("\\", "/")
    # Test and evidence files never run in production.  Their filenames may
    # legitimately contain domain words (for example ``Authoritative...``)
    # that share a prefix with a protected path term such as ``auth``.  They
    # are regression evidence, not an activation effect.
    if _is_non_runtime_path(normalized):
        return False
    if normalized.startswith(".github/workflows/"):
        return normalized not in _SAFE_NON_PRODUCTION_WORKFLOWS
    if normalized in _DEPLOY_EXECUTOR_PATHS or any(normalized.startswith(prefix) for prefix in _ACTIVATION_T3_PREFIXES):
        return True
    lowered = normalized.lower()
    path_parts = re.split(r"[/_.-]+", lowered)
    return any(
        part.startswith(term)
        for part in path_parts
        for term in _ACTIVATION_T3_PATH_TERMS
        if part
    )


def parse_declaration(body: str) -> tuple[int | None, int | None]:
    """Read the PR's explicit risk/tier declaration without trusting it."""

    risk_match = _RISK_RE.search(body or "")
    tier_match = _TIER_RE.search(body or "")
    risk = RISK_VALUES[risk_match.group(1)] if risk_match else None
    tier = TIER_VALUES[tier_match.group(1)] if tier_match else None
    return risk, tier


_ROLLBACK_ACTION_RE = re.compile(r"\b(?:revert|redeploy|roll\s*back)\b|還原|回滾|回復", re.I)
_ROLLBACK_NEGATIVE_RE = re.compile(
    r"\b(?:impossible|irreversible|not\s+(?:possible|reversible|revertable|undoable)|cannot|can't|no\s+rollback|"
    r"manual(?:ly)?\s+(?:data\s+)?(?:repair|fix|cleanup))\b|無法|不可逆|不能|手動(?:修|處理|回復)|資料修復",
    re.I,
)


def has_actionable_rollback(body: str) -> bool:
    """auto-r3 (#4359 review): the Rollback line names a reversal and does not say it cannot be undone."""

    # Hygiene, not a security control: the line is author text. Ignore commented-out or fenced lines.
    text = re.sub(r"<!--.*?-->|```.*?```", "", (body or "").replace("’", "'"), flags=re.DOTALL)
    match = _ROLLBACK_RE.search(text)
    if not match or not has_rollback_evidence(text):
        return False
    value = match.group(1)
    return bool(_ROLLBACK_ACTION_RE.search(value)) and not _ROLLBACK_NEGATIVE_RE.search(value)


def has_rollback_evidence(body: str) -> bool:
    """Require a concrete rollback value rather than a template placeholder."""

    match = _ROLLBACK_RE.search(body or "")
    if not match:
        return False
    value = re.sub(r"<!--.*?-->", "", match.group(1), flags=re.DOTALL).strip().lower()
    return value not in {"", "n/a", "na", "none", "tbd", "todo", "___", "..."}


def classify_scope(
    paths: Iterable[str], patch: str = "", additive_declared: bool = False
) -> dict[str, object]:
    """Derive the minimum safe tier from paths and diff text, including production UI smoke controls.

    New migrations count as additive only when the PR body opts in
    (``declares_additive_migration``); otherwise they stay T3.
    """

    normalized = [str(path).replace("\\", "/") for path in paths if path]
    additive = additive_migration_paths(normalized, patch) if additive_declared else set()
    if is_readonly_probe_only(normalized, patch):
        return {
            "machine_minimum_tier": 2,
            "tier_name": "T2",
            "reasons": ["read-only production-case-dump probe change (no write markers)"],
        }
    # Tests, fixtures, and documentation cannot alter the deployed runtime.
    # Keep them eligible for the lightest path even when their assertions
    # mention a protected domain such as auth or billing.
    non_runtime_only = normalized and not any(is_deployable_path(path) for path in normalized)
    runtime_paths = [path for path in normalized if is_deployable_path(path) and path not in additive]
    # With an exempted additive migration the test/doc paths must not re-raise the tier (#4082).
    marker_paths = runtime_paths or ([] if additive else normalized)
    # Release-note bundles are deployable assets, but their historical copy is
    # not evidence of the current change's runtime effect. Use the same
    # narrowed semantic input as activation classification; paths themselves
    # remain classified and executable runtime files are never excluded.
    # A unified diff contains unchanged context lines.  Those lines explain a
    # nearby edit but are not an effect of this PR; classifying them as one can
    # incorrectly turn a copy-only UI change next to a payment field into T3.
    # Paths remain an independent conservative signal, while semantic markers
    # are limited to added/removed executable lines in deployable files.
    semantic_patch = _semantic_runtime_patch(runtime_paths, patch)
    semantic_effect = (
        _semantic_changed_code_lines(semantic_patch)
        if "diff --git " in semantic_patch
        else semantic_patch
    )
    haystack = ("\n".join(marker_paths) + "\n" + semantic_effect).lower()
    minimum = 0
    reasons: list[str] = []

    for path in normalized:
        if path in additive:
            minimum = max(minimum, 2)
            reasons.append(f"additive-only migration: {path}")
        elif path in _WORKFLOW_TRIGGER_PATHS:
            minimum = max(minimum, 1)
            reasons.append(f"workflow trigger request file: {path}")
        elif path in _PRODUCTION_SMOKE_CONTROL_EXACT or (
            (
                path.startswith((_E2E_PREFIX, _E2E_FULLSTACK_PREFIX))
                or re.fullmatch(r"frontend/(?:e2e(?:-fullstack)?/)?[\w.-]*playwright[\w.-]*\.config\.[cm]?js", path)
            )
            and is_production_e2e_path(path)
        ) or (path == "frontend/package.json" and "test:e2e" in patch):
            minimum = max(minimum, 3)
            reasons.append(f"production smoke control path: {path}")
        elif path in _DEPLOY_EXECUTOR_PATHS or any(path.startswith(prefix) for prefix in _T3_PREFIXES):
            minimum = max(minimum, 3)
            reasons.append(f"protected path: {path}")
        elif any(path.startswith(prefix) for prefix in _AGENT_PROCEDURE_T2_PREFIXES):
            minimum = max(minimum, 2)
            reasons.append(f"agent procedure path: {path}")
        elif _is_runtime_content_path(path):
            minimum = max(minimum, 1)
            reasons.append(f"user-visible content path: {path}")
        elif not non_runtime_only and path.startswith("frontend/src/"):
            minimum = max(minimum, 1)
            reasons.append(f"frontend runtime path: {path}")
        elif not non_runtime_only and any(path.startswith(prefix) for prefix in _T2_PREFIXES):
            minimum = max(minimum, 2)
            reasons.append(f"product/runtime path: {path}")
        elif path.startswith("frontend/") and is_deployable_path(path) and not _is_docs_t0_path(path):
            # Build config, public assets and vendored modules ship with the bundle: never "docs".
            minimum = max(minimum, 1)
            reasons.append(f"frontend runtime path: {path}")
        elif not _is_non_runtime_path(path) and not _is_docs_t0_path(path):
            # No rule knows this path. It is not on the docs allowlist, so it is not "documentation".
            minimum = max(minimum, _UNCLASSIFIED_PATH_TIER)
            reasons.append(f"unclassified path: {path}")

    if not non_runtime_only and marker_paths:
        matched_t3 = [marker for marker in _T3_MARKERS if marker in haystack]
        if matched_t3:
            minimum = max(minimum, 3)
            reasons.append("protected semantic marker: " + ", ".join(sorted(set(matched_t3))))
        else:
            matched_t2 = [marker for marker in _T2_MARKERS if marker in haystack]
            if matched_t2:
                minimum = max(minimum, 2)
                reasons.append("product semantic marker: " + ", ".join(sorted(set(matched_t2))))

    if not normalized:
        minimum = 3
        reasons.append("empty scope")

    return {
        "machine_minimum_tier": minimum,
        "tier_name": f"T{minimum}",
        "reasons": reasons or ["documentation or generated evidence only"],
    }


def classify_activation_scope(
    paths: Iterable[str], patch: str = "", additive_confirmed: bool = False
) -> dict[str, object]:
    """Classify activation by effect, boundedness, and reversible evidence.

    ``classify_scope`` remains the conservative merge classifier. This
    activation view distinguishes routine T0/T1/T2 work from a bounded,
    read-only sensitive change that can use the existing exact-SHA, rollback,
    health, smoke, and production-verification path. Uninspectable or
    business/security/control-plane effects stay Founder-required.
    """

    normalized = [str(path).replace("\\", "/") for path in paths if path]
    # additive_confirmed: the PR declared Additive-Migration: yes and Codex
    # confirmed the final head (checked by the caller, Founder 2026-10-14（三）補充 #1).
    additive = (
        additive_migration_paths(normalized, patch)
        if ADDITIVE_MIGRATION_AUTO_ACTIVATION and additive_confirmed else set()
    )
    runtime_paths = [path for path in normalized if is_deployable_path(path)]
    sensitive_paths = [
        path for path in normalized
        if is_production_activation_sensitive_path(path) and path not in additive
    ]
    always_founder_paths = [
        path for path in sensitive_paths
        if path in _DEPLOY_EXECUTOR_PATHS
        or any(path.startswith(prefix) for prefix in _ALWAYS_FOUNDER_ACTIVATION_PREFIXES)
        or any(
            part.startswith(term)
            for part in re.split(r"[/_.-]+", path.lower())
            for term in _ALWAYS_FOUNDER_ACTIVATION_PATH_TERMS
            if part
        )
    ]
    minimum = 0
    reasons: list[str] = []
    activation_class = "routine"

    semantic_patch = _semantic_runtime_patch([path for path in runtime_paths if path not in additive], patch)
    changed_code = _semantic_changed_code_lines(semantic_patch)
    founder_effects = _founder_effects(
        changed_code, include_runtime_write=bool(sensitive_paths)
    )

    if always_founder_paths:
        minimum = 3
        activation_class = "founder-required"
        reasons.extend(f"Founder-required production boundary: {path}" for path in always_founder_paths)
    elif sensitive_paths:
        inspectable = _patch_is_inspectable(
            [path for path in sensitive_paths if is_deployable_path(path)], patch
        )
        changed_lines = len(changed_code.splitlines()) if changed_code else 0
        if founder_effects:
            minimum = 3
            activation_class = "founder-required"
            reasons.append("Founder-required effect: " + ", ".join(founder_effects))
        elif not inspectable:
            minimum = 3
            activation_class = "founder-required"
            reasons.append("Founder-required: sensitive diff is not inspectable; fail closed")
        elif len(sensitive_paths) > _MAX_GUARDED_SENSITIVE_FILES:
            minimum = 3
            activation_class = "founder-required"
            reasons.append(
                f"Founder-required: sensitive blast radius exceeds {_MAX_GUARDED_SENSITIVE_FILES} files"
            )
        elif changed_lines > _MAX_GUARDED_SENSITIVE_LINES:
            minimum = 3
            activation_class = "founder-required"
            reasons.append(
                f"Founder-required: sensitive diff exceeds {_MAX_GUARDED_SENSITIVE_LINES} changed lines"
            )
        else:
            minimum = 2
            activation_class = "guarded-sensitive"
            reasons.extend(
                f"bounded sensitive path eligible for guarded activation: {path}"
                for path in sensitive_paths
            )
    elif runtime_paths:
        minimum = 1
        reasons.extend(f"reversible runtime path: {path}" for path in runtime_paths)
    if additive and activation_class != "founder-required":
        minimum = max(minimum, 2)
        reasons.extend(f"additive-only migration (expand/contract): {path}" for path in sorted(additive))

    if not sensitive_paths and founder_effects:
        minimum = max(minimum, 3)
        activation_class = "founder-required"
        reasons.append("Founder-required effect in runtime diff: " + ", ".join(founder_effects))
    elif not sensitive_paths and runtime_paths:
        matched_t2 = [marker for marker in _T2_MARKERS if marker in changed_code]
        if matched_t2:
            minimum = max(minimum, 2)
            reasons.append("product semantic marker in runtime diff: " + ", ".join(sorted(set(matched_t2))))

    # Founder 2026-10-21（二）之二: what an R3 range may NOT auto-activate with (migration, data
    # repair, identity/credential, control plane, uninspectable). Machine-derived, never from text.
    auto_activation_holds = [
        f"{_r3_hold_label(path)}: {path}" for path in always_founder_paths
        if not any(path.startswith(prefix) for prefix in _R3_AUTO_ACTIVATION_PREFIXES)
    ]
    auto_activation_holds.extend(
        f"effect: {effect}" for effect in founder_effects if effect not in _R3_AUTO_ACTIVATION_EFFECTS
    )
    if any("not inspectable" in reason for reason in reasons):
        auto_activation_holds.append("sensitive diff is not inspectable")
    # Controller-local authorization (campus scoping, role checks, 403 refusals) is the permission boundary too
    # (#4359 review). Only R3 auto-activation holds on it; the R0-R2 tier is unchanged.
    if runtime_paths and _R3_AUTHZ_CHANGE_RE.search(changed_code):
        auto_activation_holds.append("authorization check changed")

    return {
        "machine_minimum_tier": minimum,
        "tier_name": f"T{minimum}",
        "activation_class": activation_class,
        "guarded_sensitive": activation_class == "guarded-sensitive",
        "founder_required": activation_class == "founder-required",
        "protected_activation": activation_class == "founder-required",
        "runtime_paths": runtime_paths,
        "reasons": reasons or ["non-deployable or read-only change"],
        "auto_activation_holds": auto_activation_holds,
    }


# Founder 2026-10-21（二）之二「不要一直要我批准 很煩 反正我都按同意」: an application range that is
# held only because it is R3 activates through production-auto. These Founder-required paths and
# effects may ride that path; every other one (migration, data repair, identity/credential,
# release/control plane) keeps the production-activation reviewer.
R3_APPLICATION_AUTO_ACTIVATION = True
_R3_AUTO_ACTIVATION_PREFIXES = (
    "backend/app/Services/SessionDeduction",
    "backend/app/Services/SessionEntitlement",
    "backend/app/Services/ApprovalSessionSync",
)
_R3_AUTO_ACTIVATION_EFFECTS = {"billing/ledger semantics", "privacy/legal boundary", "runtime write"}
_R3_AUTHZ_CHANGE_RE = re.compile(
    r"auth_(?:campus_ids|role|user|user_id|teacher_id)|campus_?refusal|\bforbidden\b|\b40[13]\b|isdirectorrole|"
    r"super_admin|->\s*can\s*\(|\bauthorize\s*\(|\bpolic(?:y|ies)\b|gate::|middleware\s*\(",
    re.I,
)
_R3_FOUNDER_ONLY_REASONS = {
    "effective tier T3 requires Founder activation",
    "production-side-effect boundary requires protected activation",
}


# What the deploy itself executes or trusts with production credentials: a change here could forge the
# evidence or the verification of the very range it rides in (adversarial review on #4359).
_R3_EXECUTION_PREFIXES = (
    ".github/actions/", "scripts/governance/", "scripts/production-deploy/", "scripts/production-operations/",
)
_R3_EXECUTION_EXACT = {
    "scripts/post-deploy-verify.py", "scripts/post-merge-smoke.sh",
    # post-merge-smoke.sh sources/runs these from the deployed tree during verification.
    "scripts/smoke-api.sh", "scripts/smoke-auth-lib.sh",
    # pi-remote-deploy.sh resets /home/admin to the target and runs these from the range's own tree.
    "scripts/write-deployment-manifest.py", "scripts/verify-db-backup.sh", "scripts/deploy-storage-perms.sh",
}
# Identity/privilege paths beyond the reviewer-only list: nested Auth controllers, role/guard services.
_R3_IDENTITY_PATH_TERMS = (*_ALWAYS_FOUNDER_ACTIVATION_PATH_TERMS, "auth", "identity", "role", "guard", "login")


def _r3_protected_path(path: str) -> str | None:
    """Label of a path no R3 auto range may carry, current or rename source (#4359 review); else None."""

    if path.startswith(_MIGRATION_PREFIX):
        return "migration"
    if path.startswith(("backend/app/Console/Commands/Repair", "backend/app/Services/Repair")):
        return "production data repair"
    if path.startswith(_R3_EXECUTION_PREFIXES) or path in _R3_EXECUTION_EXACT:
        return "deploy execution or evidence path"
    # Separator split OR CamelCase split (UserAuthController), so the CamelCase pass only ever adds matches.
    # Guardian (the parent model) is not a `guard`; every other term still applies to it.
    words = set(re.split(r"[/_.-]+", path.lower())) | {
        w.lower() for w in re.findall(r"[A-Z]+(?![a-z])|[A-Z]?[a-z]+|[0-9]+", path)
    }
    is_test = path.startswith(("backend/tests/", "frontend/e2e/")) or "/__tests__/" in path or bool(
        re.search(r"\.(?:test|spec)\.[cm]?[jt]s$", path))
    if path.startswith(("backend/", "frontend/")) and not is_test and any(
        word.startswith(term) and not (term == "guard" and word.startswith("guardian"))
        for word in words if word for term in _R3_IDENTITY_PATH_TERMS
    ):
        return "identity/credential boundary"
    label = _r3_hold_label(path)
    return label if label == "identity/credential boundary" else None


def _r3_hold_label(path: str) -> str:
    if path.startswith(_MIGRATION_PREFIX):
        return "migration (deploy.yml cannot roll code back after it)"
    if path.startswith(("backend/app/Console/Commands/Repair", "backend/app/Services/Repair")):
        return "production data repair"
    if path.startswith(("backend/app/Http/Controllers/Auth", "backend/app/Http/Controllers/StudentIdentity",
                        "backend/app/Http/Middleware/")) or any(
        part.startswith(term) for part in re.split(r"[/_.-]+", path.lower())
        for term in _ALWAYS_FOUNDER_ACTIVATION_PATH_TERMS if part
    ):
        return "identity/credential boundary"
    return "release/control plane"


def unresolved_review_threads(conn: object) -> int | None:
    """Open threads in a ``reviewThreads(first:100)`` connection; None when unknown.

    Same rule as ``.github/scripts/land-queue.mjs`` ``unresolvedCount``: a thread is open until it
    is resolved and replied to (2+ comments); a second page or a missing count is unknown.
    """

    if not isinstance(conn, Mapping) or not isinstance(conn.get("nodes"), list):
        return None
    if (conn.get("pageInfo") or {}).get("hasNextPage") is not False:
        return None
    open_threads = 0
    for thread in conn["nodes"]:
        replies = ((thread or {}).get("comments") or {}).get("totalCount")
        if not isinstance(replies, int) or isinstance(replies, bool):
            return None
        if thread.get("isResolved") is not True or replies < 2:
            open_threads += 1
    return open_threads


def final_head_review_evidence(
    *, repo: str, pr_numbers: Iterable[object], api: Callable[..., object], graphql: Callable[[str], object],
) -> dict[str, object]:
    """Independent review on the final head of every PR ("LGTM on the final patch set").

    Codex's explicit no-findings confirmation of the PR's exact merged head
    (``codex_confirms_head``) and zero open review threads. API errors propagate to the caller,
    which fails closed; anything missing here is a hold.
    """

    owner, name = repo.split("/", 1)
    numbers = [int(str(number)) for number in pr_numbers]
    if not numbers:
        return {"ok": False, "reason": "no PRs to review"}
    flags = ("--paginate", "--slurp")

    def flat(value: object) -> list:
        if not isinstance(value, list):
            return []
        return [item for page in value for item in (page if isinstance(page, list) else [page])]

    for number in numbers:
        pr = api(f"/repos/{repo}/pulls/{number}")
        head = ((pr or {}).get("head") or {}).get("sha")
        if not codex_confirms_head(
            head,
            flat(api(f"/repos/{repo}/issues/{number}/comments?per_page=100", *flags)),
            flat(api(f"/repos/{repo}/pulls/{number}/reviews?per_page=100", *flags)),
            flat(api(f"/repos/{repo}/issues/{number}/reactions?per_page=100", *flags)),
        ):
            return {"ok": False, "reason": f"PR #{number}: no Codex no-findings confirmation on its final head"}
        threads = graphql(
            f'{{repository(owner:{json.dumps(owner)},name:{json.dumps(name)}){{pullRequest(number:{number})'
            '{reviewThreads(first:100){nodes{isResolved comments{totalCount}} pageInfo{hasNextPage}}}}}'
        )
        conn = (((threads or {}).get("data") or {}).get("repository") or {}).get("pullRequest") or {}
        open_threads = unresolved_review_threads(conn.get("reviewThreads"))
        if open_threads != 0:
            state = "unknown" if open_threads is None else str(open_threads)
            return {"ok": False, "reason": f"PR #{number}: open review threads {state}"}
    return {"ok": True, "reason": "final-head Codex review with no open threads on " +
            ", ".join(f"#{n}" for n in numbers)}


def additive_activation_confirmed(
    *, repo: str, number: object, body: str, paths: Iterable[str], patch: str,
    api: Callable[..., object], graphql: Callable[[str], object],
    classify: Callable[[list[str], str], object] | None = None,
) -> bool:
    """May a declared additive migration activate without the click? (Founder 2026-10-14（三）補充 #1, 2026-10-28 A)

    All of: the PR declares ``Additive-Migration: yes`` and the change adds migrations; ``classify``
    (in deploy.yml: the *deployed* policy's ``additive_migration_paths``, the same one
    post-deploy-verify.py ``range_additive`` loads for the automatic rollback; default: this module's)
    accepts every one of them; and ``final_head_review_evidence`` (Codex no-findings on the exact head,
    zero open threads). Missing evidence, disagreement or any error is False: the production-activation click.
    """

    paths = [str(path) for path in paths]
    migrations = {path for path in paths if path.startswith(_MIGRATION_PREFIX)}
    if not migrations or not declares_additive_migration(body or ""):
        return False
    try:
        accepted = (classify or additive_migration_paths)(sorted(paths), patch)
        if not isinstance(accepted, (set, frozenset)) or set(accepted) != migrations:
            return False
        return final_head_review_evidence(repo=repo, pr_numbers=[number], api=api, graphql=graphql).get("ok") is True
    except Exception:  # noqa: BLE001 - any doubt keeps the click
        return False


DEPLOY_JOB_NAME = "Deploy to Production"
_FREEZE_LOOKBACK_PAGES = 3  # x100 deploy.yml runs; job reads only for runs updated after the newest deploy found.
DEPLOY_STEP_NAME = "Deploy"  # the executor step; a job that failed before it never touched production


def never_started(job: dict) -> bool:
    """Positive proof a job ran nothing: the API reports an empty step list and no runner (#4775).

    A release train superseded while waiting at Founder approval ends this way; missing fields are not proof.
    """
    return job.get("steps") == [] and "runner_name" in job and job["runner_name"] is None


def deploy_freeze_reason(*, repo: str, api: Callable[..., object]) -> str | None:
    """Stop the line: None only when main CI is green and the last production deploy succeeded.

    The newest decided ``CI — PHPUnit Tests`` run on main must be a success, and the newest
    deploy.yml run whose ``Deploy to Production`` job ran must have succeeded (a failed,
    rolled-back or held deploy freezes auto-activation until a reviewed deploy succeeds).
    API errors propagate (the caller fails closed); an unknown state is a freeze.
    """

    ci = api(f"/repos/{repo}/actions/workflows/ci.yml/runs?branch=main&status=completed&per_page=20")
    decided = [
        run for run in ((ci or {}).get("workflow_runs") or [])
        if run.get("name") == "CI — PHPUnit Tests" and run.get("conclusion") not in {"cancelled", "skipped", None}
        and run.get("event") in {"push", "workflow_dispatch"}  # same events resolve-target trusts
    ]
    if not decided:
        return "main CI state unknown"
    if decided[0].get("conclusion") != "success":
        return f"main CI is red (run {decided[0].get('id')}: {decided[0].get('conclusion')})"
    # The newest *deploy job* by completion time decides, not run order: an older run can be re-run later.
    latest = None
    for page in range(1, _FREEZE_LOOKBACK_PAGES + 1):
        # Every status: a failed deploy job decides while its incident job still keeps the run open (#4560 review).
        runs = (api(f"/repos/{repo}/actions/workflows/deploy.yml/runs?per_page=100&page={page}")
                or {}).get("workflow_runs") or []
        for run in runs:
            # A run last updated before the newest deploy found cannot hold a later one (re-runs bump updated_at).
            if latest is not None and run.get("updated_at") and str(run["updated_at"]) <= str(latest[0]):
                continue
            jobs = api(f"/repos/{repo}/actions/runs/{run.get('id')}/jobs?per_page=100")
            for job in (jobs or {}).get("jobs") or []:
                if job.get("name") != DEPLOY_JOB_NAME or job.get("conclusion") in {"skipped", None}:
                    continue
                # A stale-target refusal, GO recheck or SSH setup failure ends the job before the executor (#4560 review).
                # Skip only on positive proof the executor step was skipped; missing or unknown step data counts.
                if any(step.get("name") == DEPLOY_STEP_NAME and step.get("conclusion") == "skipped"
                       for step in job.get("steps") or []):
                    continue
                if never_started(job):
                    continue
                if not job.get("completed_at"):
                    return f"deploy job in run {run.get('id')} has no completion time; state unknown"
                if latest is None or str(job["completed_at"]) > str(latest[0]):
                    latest = (job["completed_at"], run.get("id"), job.get("conclusion"))
        if len(runs) < 100:
            break
    if latest is not None:
        if latest[2] == "success":
            return None
        return (f"previous production deploy (run {latest[1]}) ended {latest[2]}; "
                "stop the line until a reviewed deploy succeeds")
    return f"no production deploy in the last {_FREEZE_LOOKBACK_PAGES * 100} deploy runs; state unknown"


def decide_r3_auto_activation(
    records: Iterable[dict[str, object]], *, event_name: str, rollback_evidence: bool,
    range_paths: Iterable[str] | None, review: Mapping[str, object] | None = None,
    freeze_reason: str | None = "freeze state not evaluated", renamed: bool | None = None,
) -> dict[str, object]:
    """Founder 2026-10-21（二）之二: may this held range activate through production-auto?

    ``ok`` only when the classifier (re-run here on the raw attributed records) holds the range
    solely because it is T3, its provenance is complete, every PR has rollback evidence, no PR
    carries a migration, data-repair, identity/credential or control-plane hold, and no commit in
    the range touches the gate policy, no range path (rename sources included) is a migration,
    data-repair, identity/credential or deploy-execution path, no file is renamed, the line is
    not frozen (``deploy_freeze_reason``) and every PR in the range (application and control
    plane) has final-head review (``final_head_review_evidence``; the caller passes them all). Freeze and review are re-checked by the deploy job after it
    holds the executor slot, together with exact-main CI. Fails closed.
    """

    def hold(reason: str) -> dict[str, object]:
        return {"ok": False, "reason": reason}

    if not R3_APPLICATION_AUTO_ACTIVATION:
        return hold("R3 auto-activation is disabled")
    if event_name not in {"workflow_run", "repository_dispatch", "schedule"}:
        return hold(f"event {event_name!r} keeps the Founder gate")
    if range_paths is None:
        return hold("range path evidence is incomplete")
    paths = {str(path).replace("\\", "/") for path in range_paths if path}
    if not paths:
        return hold("range path evidence is empty")
    if paths & _GATE_POLICY_PATHS:
        return hold("range changes the gate policy or deploy workflow; reviewer required")
    protected = sorted(f"{label}: {path}" for path in paths if (label := _r3_protected_path(path)))
    if protected:
        return hold("Founder-gated path in range: " + "; ".join(protected))
    provenance = classify_activation_provenance(records)
    applications = provenance.get("application_prs") or []
    if provenance.get("blocked") or not applications:
        return hold(f"provenance is not an application range: {provenance.get('reason')}")
    if renamed is not False:  # unknown counts as renamed
        return hold("range renames a file (or rename state unknown); a rename keeps the Founder gate")
    decision = decide_activation(
        event_name=event_name, deployable=True, classifier_available=True, machine_validated=True,
        machine_tier=provenance.get("tier_name"),
        declared_risk=f"R{provenance.get('declared_risk')}", declared_tier=f"T{provenance.get('declared_tier')}",
        protected_activation=bool(provenance.get("protected_activation")),
        ci_success=True, rollback_evidence=rollback_evidence,
    )
    if (
        decision["decision"] != "awaiting-activation"
        or decision["effective_tier"] != "T3"
        or decision["reason"] not in _R3_FOUNDER_ONLY_REASONS
    ):
        return hold(f"not held only for R3: {decision['reason']}")
    if not rollback_evidence:
        return hold("rollback evidence missing")
    holds = [
        f"PR #{pr['number']} {item}" for pr in applications
        for item in ((pr.get("scope") or {}).get("auto_activation_holds", ["scope unavailable"]))
    ]
    if holds:
        return hold("Founder-gated effect: " + "; ".join(holds))
    if freeze_reason is not None:
        return hold(f"deploy freeze: {freeze_reason}")
    if not isinstance(review, Mapping) or review.get("ok") is not True:
        return hold(f"final-head review: {(review or {}).get('reason', 'not evaluated')}")
    numbers = ", ".join(f"#{pr['number']}" for pr in applications)
    return {"ok": True, "reason": f"R3 auto (Founder 2026-10-21): PRs {numbers}; tier T3; "
            "no migration/data-repair/identity/credential effect; rollback evidence; "
            f"{review.get('reason')}; no deploy freeze"}


EXAM_REFERENCE_DATA_PATH = "frontend/src/lib/schoolExamReferenceData.generated.js"
_EXAM_DATA_HEADER_RE = re.compile(r"  (?:(?:year|semester): \d{1,4}|source: '[^'\\\n]{0,80}'),")


def exam_reference_data_is_pure(text: object) -> bool:
    """Is this exactly what ``scripts/exams/build-school-exam-reference.py`` writes: data and nothing else?

    Founder 2026-11-28: GitHub returns no patch for this large file, so ``deploy.yml`` reads the blob and asks here
    instead. Leading ``//`` comment lines, ``export default {``, ``year`` / ``semester`` / ``source`` scalars,
    ``rows: [`` with one flat JSON array of strings and integers per line, then ``],`` and ``};``. Anything else
    (an expression, a call, a nested value, a comment after the export, an oversized file) is False.
    """

    if not isinstance(text, str) or not 0 < len(text) <= 2_000_000:
        return False
    # JavaScript also ends a line (and so a `//` comment) at CR, U+2028 and U+2029; Python's split("\n") does not.
    # No control or line-separator character other than "\n" may appear anywhere.
    if any(ch != "\n" and (ord(ch) < 32 or ord(ch) == 127 or ch in "\u0085\u2028\u2029\ufeff") for ch in text):
        return False
    lines = text.split("\n")
    while lines and lines[0].startswith("//"):
        lines.pop(0)
    if lines[-2:] != ["};", ""] or lines[:1] != ["export default {"] or "  rows: [" not in lines:
        return False
    rows_at = lines.index("  rows: [")
    if lines[-3] != "  ]," or not all(_EXAM_DATA_HEADER_RE.fullmatch(line) for line in lines[1:rows_at]):
        return False
    for line in lines[rows_at + 1:-3]:
        if not (line.startswith("    [") and line.endswith("],")):
            return False
        try:
            row = json.loads(line[4:-1])
        except ValueError:
            return False
        if not isinstance(row, list) or not all(type(cell) in (str, int) for cell in row):
            return False
    return True


def _parse_timestamp(value: object) -> datetime | None:
    if not isinstance(value, str) or not value.strip():
        return None
    try:
        return datetime.fromisoformat(value.replace("Z", "+00:00"))
    except ValueError:
        return None


def _full_sha(value: object) -> str | None:
    candidate = str(value or "").strip().lower()
    return candidate if _FULL_SHA_RE.fullmatch(candidate) else None


def _file_evidence(files: Iterable[Mapping[str, object]]) -> dict[str, tuple[object, ...]] | None:
    normalized: dict[str, tuple[object, ...]] = {}
    for item in files:
        path = str(item.get("filename") or "").replace("\\", "/")
        patch = item.get("patch")
        if not path or patch is None or path in normalized:
            return None
        normalized[path] = (
            item.get("status"),
            item.get("additions"),
            item.get("deletions"),
            item.get("changes"),
            str(patch),
        )
    return normalized


def aggregate_landed_pr_effects(
    commit_effects: Iterable[Mapping[str, object]],
) -> list[dict[str, object]]:
    """Aggregate actual landed commit effects by their merged PR.

    A PR's historical branch file list can contain work that landed through a
    different PR while the branch was being rebased or integrated.  Activation
    classification must therefore consume only the commit effects in the
    undeployed main range.  The caller supplies those commit effects in main
    order; this helper preserves patch order while deterministically unioning
    their changed paths for each PR.
    """

    grouped: dict[str, dict[str, object]] = {}
    for effect in commit_effects:
        number = str(effect.get("number") or "").strip()
        if not number:
            continue
        group = grouped.setdefault(
            number,
            {
                "number": number,
                "merged_at": effect.get("merged_at"),
                "declared_risk": effect.get("declared_risk"),
                "declared_tier": effect.get("declared_tier"),
                "additive_confirmed": effect.get("additive_confirmed") is True,
                "paths": [],
                "patch_parts": [],
                "patch_complete": True,
                "metadata_consistent": True,
            },
        )
        for key in ("merged_at", "declared_risk", "declared_tier"):
            if group[key] != effect.get(key):
                group["metadata_consistent"] = False
        if effect.get("additive_confirmed") is not True:
            group["additive_confirmed"] = False
        paths = effect.get("paths")
        if not isinstance(paths, list):
            group["patch_complete"] = False
        else:
            group["paths"].extend(str(path).replace("\\", "/") for path in paths if path)
        patch = effect.get("patch")
        if not isinstance(patch, str):
            group["patch_complete"] = False
        else:
            commit_sha = str(effect.get("commit_sha") or "").strip()
            prefix = f"commit {commit_sha}\n" if commit_sha else ""
            group["patch_parts"].append(prefix + patch)
        if effect.get("patch_complete") is not True:
            group["patch_complete"] = False

    aggregated = []
    for number, group in grouped.items():
        aggregated.append({
            "number": number,
            "merged_at": group["merged_at"],
            "paths": sorted(set(group["paths"])),
            "patch": "\n".join(group["patch_parts"]),
            "patch_complete": bool(group["patch_complete"] and group["metadata_consistent"]),
            "declared_risk": group["declared_risk"] if group["metadata_consistent"] else None,
            "declared_tier": group["declared_tier"] if group["metadata_consistent"] else None,
            "additive_confirmed": bool(group["additive_confirmed"] and group["metadata_consistent"]),
        })
    return aggregated


def _required_check_contract(value: object) -> list[tuple[str, int | None]] | None:
    if not isinstance(value, list) or not value:
        return None
    contract: list[tuple[str, int | None]] = []
    seen: set[str] = set()
    for item in value:
        if not isinstance(item, Mapping):
            return None
        context = str(item.get("context") or "").strip()
        if not context or context in seen:
            return None
        integration_id = item.get("integration_id")
        if integration_id is not None:
            try:
                integration_id = int(integration_id)
            except (TypeError, ValueError):
                return None
            if integration_id < 0:
                return None
        seen.add(context)
        contract.append((context, integration_id))
    return contract


def _check_evidence_is_green(check_evidence: Mapping[str, object]) -> bool:
    required = _required_check_contract(check_evidence.get("required_status_checks"))
    check_runs = check_evidence.get("check_runs")
    statuses = check_evidence.get("statuses")
    if required is None or not isinstance(check_runs, list) or not isinstance(statuses, list) or not check_runs:
        return False
    if check_evidence.get("check_runs_total") != len(check_runs):
        return False
    if check_evidence.get("statuses_total") != len(statuses):
        return False
    if any(
        not isinstance(item, Mapping)
        or item.get("status") != "completed"
        or item.get("conclusion") not in {"success", "neutral", "skipped"}
        for item in check_runs
    ):
        return False
    if any(
        not isinstance(item, Mapping) or item.get("state") != "success"
        for item in statuses
    ):
        return False

    for context, integration_id in required:
        matches = []
        for item in check_runs:
            if not isinstance(item, Mapping) or item.get("name") != context:
                continue
            app = item.get("app")
            app_id = item.get("app_id")
            if app_id is None and isinstance(app, Mapping):
                app_id = app.get("id")
            if integration_id is not None:
                try:
                    if int(app_id) != integration_id:
                        continue
                except (TypeError, ValueError):
                    continue
            matches.append(item)
        if matches:
            continue
        if integration_id is None and any(
            isinstance(item, Mapping) and item.get("context") == context
            for item in statuses
        ):
            continue
        return False
    return True


def _already_integrated_closeout(
    comments: Iterable[Mapping[str, object]],
    *,
    target_sha: str,
    head_sha: str,
    target_timestamp: datetime,
) -> bool:
    marker = re.compile(r"(?:closing|closed)\s+as\s+already\s+integrated|already\s+integrated|已整合", re.IGNORECASE)
    rejected = re.compile(
        r"review\s+rejection|product\s+rejection|security\s+finding|ci\s+(?:failure|failed)|rejected|遭拒|退回",
        re.IGNORECASE,
    )
    target_prefix = target_sha[:8]
    head_prefix = head_sha[:8]
    for comment in comments:
        if str(comment.get("author_association") or "").upper() not in {
            "OWNER", "MEMBER", "COLLABORATOR",
        }:
            continue
        body = str(comment.get("body") or "")
        created_at = _parse_timestamp(comment.get("created_at"))
        if (
            marker.search(body)
            and not rejected.search(body)
            and target_prefix in body.lower()
            and head_prefix in body.lower()
            and created_at is not None
            and created_at >= target_timestamp
        ):
            return True
    return False


def reconcile_preexisting_pr_provenance(
    *,
    target_commit: Mapping[str, object],
    pr: Mapping[str, object],
    pr_files: Iterable[Mapping[str, object]],
    target_files: Iterable[Mapping[str, object]],
    pr_head_commit: Mapping[str, object],
    check_evidence: Mapping[str, object],
    closeout_comments: Iterable[Mapping[str, object]],
) -> dict[str, object]:
    """Recover only independently provable, pre-existing PR provenance.

    This path is for a PR whose exact implementation reached main through a
    direct commit before GitHub recorded a merge.  It never synthesizes
    ``merged_at`` and returns an explicit ``reconciled`` record only after
    time, tree, file/patch, check, declaration, review, and closeout evidence
    all pass.  Commit-message PR references are only candidate locators; they
    are never validation evidence.
    """

    def reject(reason: str) -> dict[str, object]:
        return {"accepted": False, "reason": reason, "record": None}

    target_sha = _full_sha(target_commit.get("sha"))
    head_sha = _full_sha((pr.get("head") or {}).get("sha") if isinstance(pr.get("head"), Mapping) else None)
    if not target_sha or not head_sha:
        return reject("target or PR head SHA is invalid")
    if pr.get("state") != "closed" or pr.get("merged_at"):
        return reject("PR is not closed without a merge timestamp")
    base = pr.get("base")
    if not isinstance(base, Mapping) or base.get("ref") != "main":
        return reject("PR base is not main")

    target_timestamp = _parse_timestamp(target_commit.get("committer_date"))
    head_timestamp = _parse_timestamp(pr_head_commit.get("committer_date"))
    created_at = _parse_timestamp(pr.get("created_at"))
    closed_at = _parse_timestamp(pr.get("closed_at"))
    if not target_timestamp or not head_timestamp or not created_at or not closed_at:
        return reject("timestamp evidence is incomplete")
    if created_at >= target_timestamp:
        return reject("PR was created after the target commit")
    if head_timestamp > target_timestamp:
        return reject("PR head was not present before the target commit")
    if closed_at < target_timestamp:
        return reject("PR closed before the target commit")

    target_parents = target_commit.get("parents")
    head_parents = pr_head_commit.get("parents")
    if not isinstance(target_parents, list) or not isinstance(head_parents, list) or len(target_parents) != 1 or len(head_parents) != 1:
        return reject("single-parent commit evidence is required")
    target_parent = _full_sha((target_parents[0] or {}).get("sha")) if isinstance(target_parents[0], Mapping) else None
    head_parent = _full_sha((head_parents[0] or {}).get("sha")) if isinstance(head_parents[0], Mapping) else None
    if not target_parent or target_parent != head_parent:
        return reject("target and PR head do not share the same parent")

    target_tree = _full_sha((target_commit.get("tree") or {}).get("sha") if isinstance(target_commit.get("tree"), Mapping) else None)
    head_tree = _full_sha((pr_head_commit.get("tree") or {}).get("sha") if isinstance(pr_head_commit.get("tree"), Mapping) else None)
    if not target_tree or target_tree != head_tree:
        return reject("target and PR head trees are not identical")

    target_files_map = _file_evidence(target_files)
    pr_files_map = _file_evidence(pr_files)
    if not target_files_map or not pr_files_map or target_files_map != pr_files_map:
        return reject("changed-file set or patch evidence is not exact-equivalent")

    if not _check_evidence_is_green(check_evidence):
        return reject("PR head required checks are not completely green")
    if not _already_integrated_closeout(
        closeout_comments,
        target_sha=target_sha,
        head_sha=head_sha,
        target_timestamp=target_timestamp,
    ):
        return reject("already-integrated closeout evidence is missing")

    paths = sorted(target_files_map)
    patch = "\n".join(
        f"diff --git a/{path} b/{path}\n+++ b/{path}\n{target_files_map[path][-1]}"
        for path in paths
    )
    scope = classify_activation_scope(paths, patch)
    declared_risk, declared_tier = parse_declaration(str(pr.get("body") or ""))
    if declared_risk not in {0, 1} or declared_tier not in {0, 1} or declared_risk != declared_tier:
        return reject("only matching R0/T0 or R1/T1 declarations are recoverable")
    if int(scope["machine_minimum_tier"]) > 1 or bool(scope["founder_required"]):
        return reject("machine classification is outside the reversible R0/R1 boundary")
    if any(is_production_activation_sensitive_path(path) for path in paths):
        return reject("changed paths cross a protected activation boundary")

    return {
        "accepted": True,
        "reason": "pre-existing exact-equivalent PR accepted as reconciled",
        "record": {
            "number": str(pr.get("number") or ""),
            "provenance_state": "reconciled",
            "reconciliation_basis": "pre-existing-exact-equivalent",
            "paths": paths,
            "patch": patch,
            "patch_complete": True,
            "declared_risk": declared_risk,
            "declared_tier": declared_tier,
            "reconciliation_evidence": {
                "target_sha": target_sha,
                "pr_head_sha": head_sha,
                "target_tree_sha": target_tree,
                "pr_head_tree_sha": head_tree,
                "target_commit_at": target_timestamp.isoformat(),
                "pr_created_at": created_at.isoformat(),
            },
        },
    }


def classify_activation_provenance(records: Iterable[dict[str, object]]) -> dict[str, object]:
    """Classify an undeployed range from independently attributed PRs.

    Control-plane-only PRs are already effective when merged and therefore do
    not become part of a later application release's effect.  Application
    effects are still accumulated across PRs, while each PR is classified from
    its own files and patch.  A separately validated pre-existing exact-
    equivalent record may be marked ``reconciled``; missing or invalid
    attribution/evidence remains a hard hold.
    """

    normalized = list(records)
    if not normalized:
        return {
            "machine_minimum_tier": 3,
            "tier_name": "T3",
            "activation_class": "blocked",
            "founder_required": True,
            "protected_activation": True,
            "blocked": True,
            "reason": "no merged PR provenance for current main target; fail closed",
            "application_prs": [],
        }

    application_prs: list[dict[str, object]] = []
    minimum = 0
    blocked_reasons: list[str] = []
    declared_minimum = 0
    for record in normalized:
        number = record.get("number")
        paths = [str(path).replace("\\", "/") for path in (record.get("paths") or []) if path]
        patch = str(record.get("patch") or "")
        provenance_state = record.get("provenance_state", "merged")
        if not number or not paths:
            blocked_reasons.append("PR attribution is incomplete")
            continue
        if provenance_state == "merged":
            if not record.get("merged_at"):
                blocked_reasons.append("merged PR attribution is incomplete")
                continue
        elif provenance_state == "reconciled":
            if record.get("reconciliation_basis") != "pre-existing-exact-equivalent":
                blocked_reasons.append(f"PR #{number}: reconciled provenance basis is invalid")
                continue
        else:
            blocked_reasons.append(f"PR #{number}: unknown provenance state")
            continue

        application = any(is_application_runtime_path(path) for path in paths)
        control_plane = is_control_plane_only_paths(paths)
        if not application and control_plane:
            # Its control-plane effect is effective at merge and must not raise
            # the next application release's tier.
            continue
        if not application:
            blocked_reasons.append(f"PR #{number}: provenance has no classified effect")
            continue
        if record.get("patch_complete") is not True:
            blocked_reasons.append(f"PR #{number}: application patch evidence is incomplete")
            continue

        scope = classify_activation_scope(paths, patch, record.get("additive_confirmed") is True)
        application_prs.append({
            "number": str(number),
            "provenance_state": provenance_state,
            "scope": scope,
            "paths": paths,
        })
        minimum = max(minimum, int(scope["machine_minimum_tier"]))

        declared_risk = record.get("declared_risk")
        declared_tier = record.get("declared_tier")
        if isinstance(declared_risk, int):
            declared_minimum = max(declared_minimum, declared_risk)
        if isinstance(declared_tier, int):
            declared_minimum = max(declared_minimum, declared_tier)
        _, declaration_error = effective_tier(
            int(scope["machine_minimum_tier"]), declared_risk, declared_tier
        )
        if declaration_error:
            blocked_reasons.append(f"PR #{number}: {declaration_error}")

    if blocked_reasons:
        return {
            "machine_minimum_tier": max(3, minimum),
            "tier_name": "T3",
            "activation_class": "blocked",
            "founder_required": True,
            "protected_activation": True,
            "blocked": True,
            "reason": "; ".join(blocked_reasons),
            "application_prs": application_prs,
        }
    if not application_prs:
        return {
            "machine_minimum_tier": 0,
            "tier_name": "T0",
            "activation_class": "control-plane-only",
            "founder_required": False,
            "protected_activation": False,
            "blocked": False,
            "reason": "merged control-plane-only PRs are effective on main",
            "application_prs": [],
        }

    return {
        "machine_minimum_tier": minimum,
        "tier_name": f"T{minimum}",
        "activation_class": "founder-required" if minimum >= 3 else "routine",
        "founder_required": minimum >= 3,
        "protected_activation": minimum >= 3,
        "blocked": False,
        "reason": "application effects classified from independently attributed PRs",
        "application_prs": application_prs,
        "declared_risk": declared_minimum,
        "declared_tier": declared_minimum,
    }


def decide_activation(
    *,
    event_name: str,
    deployable: bool,
    classifier_available: bool,
    machine_validated: bool,
    machine_tier: str | None = None,
    declared_risk: str | None = None,
    declared_tier: str | None = None,
    protected_activation: bool = False,
    ci_success: bool = False,
    rollback_evidence: bool = False,
) -> dict[str, str]:
    """Choose automatic activation only for validated reversible changes.

    T2 is eligible for the autonomous path when exact-target CI and rollback
    readiness are complete. T3/protected paths never become automatic through
    routine evidence.
    """

    if not deployable:
        return {"decision": "no-op", "effective_tier": "none", "reason": "non-deployable change"}
    if event_name == "workflow_dispatch":
        return {"decision": "manual", "effective_tier": "protected", "reason": "manual activation requires the production environment gate"}
    if not classifier_available or not machine_validated or machine_tier not in TIER_VALUES:
        return {"decision": "awaiting-activation", "effective_tier": "unknown", "reason": "activation classifier evidence unavailable; fail closed"}
    if declared_risk not in RISK_VALUES or declared_tier not in TIER_VALUES:
        return {"decision": "awaiting-activation", "effective_tier": f"T{TIER_VALUES.get(machine_tier, 3)}", "reason": "missing or invalid risk/tier declaration; fail closed"}
    if RISK_VALUES[declared_risk] != TIER_VALUES[declared_tier]:
        return {"decision": "awaiting-activation", "effective_tier": f"T{max(RISK_VALUES[declared_risk], TIER_VALUES[declared_tier])}", "reason": "Risk-Class and Autonomy-Tier do not match; fail closed"}
    if TIER_VALUES[declared_tier] < TIER_VALUES[machine_tier]:
        return {"decision": "awaiting-activation", "effective_tier": machine_tier, "reason": "declared tier is below the machine-derived minimum; fail closed"}
    effective = max(TIER_VALUES[declared_tier], TIER_VALUES[machine_tier])
    if protected_activation:
        return {"decision": "awaiting-activation", "effective_tier": f"T{effective}", "reason": "production-side-effect boundary requires protected activation"}
    if effective in (0, 1):
        return {"decision": "auto", "effective_tier": f"T{effective}", "reason": f"validated reversible {declared_risk}/{declared_tier} change is auto-deployable"}
    if effective == 2:
        missing = []
        if not ci_success:
            missing.append("successful CI")
        if not rollback_evidence:
            missing.append("rollback evidence")
        if not missing:
            return {"decision": "auto", "effective_tier": "T2", "reason": "validated reversible R2/T2 change has successful CI and rollback evidence"}
        return {"decision": "awaiting-activation", "effective_tier": "T2", "reason": "activation blocked until required evidence is satisfied: " + ", ".join(missing)}
    return {"decision": "awaiting-activation", "effective_tier": f"T{effective}", "reason": f"effective tier T{effective} requires Founder activation"}


def is_founder_approval_eligible(
    decision: dict[str, str], *, protected_activation: bool = False,
) -> bool:
    """Return whether an awaiting decision may enter the Founder Environment."""

    return decision.get("decision") == "awaiting-activation" and (
        protected_activation or decision.get("effective_tier") == "T3"
    )


# A GO is an affirmative prose line naming the Founder and a date, e.g.
# "Founder GO: Jerry 2026-10-07 \"GO 3702\"". Lines in fences/comments (_founder_go_prose),
# quotes, indented code, placeholders, strikethrough and negations do not count.
# Founder 1A evidence lives at the very top of the PR body, where no Markdown construct
# (fence, comment, quote, HTML block, lazy continuation) can precede and hide it:
#   line 1  Founder GO: Jerry 2026-10-07 approves #3737 at <40-hex head SHA>   (class 3 only)
#   next    Rollback: revert this PR
# Free text never counts, and any other line of the raw body that mentions rollback,
# reversibility, undo or recovery voids the evidence.
_FOUNDER_GO_TOKEN_RE = re.compile(
    r"Founder GO: Jerry (20[0-9]{2}-[01][0-9]-[0-3][0-9]) approves #([1-9][0-9]*) at ([0-9a-f]{40})"
)
_ROLLBACK_TOKEN = "Rollback: revert this PR"
_ROLLBACK_MENTION_RE = re.compile(r"roll[ -]?back|revers|revert|undo|recover", re.IGNORECASE)
_TITLE_PR_RE = re.compile(r"\(#([1-9][0-9]*)\)\s*$")
_COMMIT_API_FILE_CAP = 300
_GATE_POLICY_PATHS = {"scripts/governance/autonomy_gate.py", ".github/workflows/deploy.yml", *_DEPLOY_EXECUTOR_PATHS}


def has_strict_rollback(body: str, *, after_go: bool = False) -> bool:
    """``Rollback: revert this PR`` is body line 1 (line 2 after a GO) and the only rollback mention."""

    lines = (body or "").split("\n")
    index = 1 if after_go else 0
    if len(lines) <= index or lines[index].rstrip("\r") != _ROLLBACK_TOKEN:
        return False
    return not any(_ROLLBACK_MENTION_RE.search(line) for i, line in enumerate(lines) if i != index)


def founder_go_approved_head(body: str, number: int, merged_at: datetime | None = None) -> str | None:
    """The head SHA that body line 1 approves for PR ``number``; None unless the evidence is exact."""

    first = (body or "").split("\n", 1)[0].rstrip("\r")
    match = _FOUNDER_GO_TOKEN_RE.fullmatch(first)
    if not match or int(match.group(2)) != number or not has_strict_rollback(body, after_go=True):
        return None
    try:
        approved_on = date.fromisoformat(match.group(1))
    except ValueError:
        return None
    # Not after the merge day in Taipei (UTC+8): a GO cannot be dated in the future.
    if merged_at is None or approved_on > (merged_at + timedelta(hours=8)).date():
        return None
    return match.group(3)


def commit_effective_class(body: str, files: object,
                           additive_ok: Callable[[list[str], str], bool] | None = None) -> int | None:
    """Effective class (max of machine, declared) via presubmit's own ``validate_declaration`` and patch format; None = unknown."""

    if not isinstance(files, list) or not files or len(files) >= _COMMIT_API_FILE_CAP:
        return None
    if any(not isinstance(item, Mapping) or item.get("patch") is None or not item.get("filename") for item in files):
        return None
    paths = [str(item["filename"]) for item in files]
    patch = "\n".join(f"diff --git a/{path} b/{path}\n{item['patch']}" for path, item in zip(paths, files))
    paths += [str(item["previous_filename"]) for item in files if item.get("previous_filename")]
    # The additive opt-in counts only with the caller's full evidence (additive_activation_confirmed).
    result = validate_declaration(body, paths, patch, allow_additive=bool(additive_ok and additive_ok(paths, patch)))
    if not result["valid"] or result["effective_tier"] not in TIER_VALUES:
        return None
    return TIER_VALUES[result["effective_tier"]]


def founder_go_release_evidence(
    *, repo: str, comparison: Mapping[str, object],
    fetch_pr: Callable[[int], object], effective_class: Callable[[str, str], object],
    scope_matches: Callable[[str, str], object],
) -> dict[str, object]:
    """Founder 1A: every commit is an owner PR squash-merged into main, body last edited by the owner
    before merge; class-3 PRs need a GO token bound to their exact diff (``scope_matches``). Fails closed."""

    def fail(reason: str) -> dict[str, object]:
        return {"ok": False, "missing": [], "reason": reason}

    owner = repo.split("/", 1)[0]
    commits = comparison.get("commits")
    if not isinstance(commits, list) or not commits or comparison.get("total_commits") != len(commits):
        return fail("commit list is empty, truncated or unavailable")
    missing: list[int] = []
    for commit in commits:
        sha = str((commit or {}).get("sha") or "")
        title = str(((commit or {}).get("commit") or {}).get("message") or "").split("\n", 1)[0]
        match = _TITLE_PR_RE.search(title)
        if not _FULL_SHA_RE.fullmatch(sha) or not match:
            return fail(f"commit {sha[:10] or '?'} has no merged PR number")
        number = int(match.group(1))
        pr = fetch_pr(number)
        merged_at = _parse_timestamp(pr.get("merged_at")) if isinstance(pr, Mapping) else None
        edited_at = pr.get("last_edited_at") if isinstance(pr, Mapping) else None
        if (
            merged_at is None
            or "last_edited_at" not in pr
            or (edited_at is not None and (
                (_parse_timestamp(edited_at) or merged_at) >= merged_at or pr.get("last_editor") != owner
            ))
            or pr.get("number") != number
            or pr.get("merge_commit_sha") != sha
            or (pr.get("base") or {}).get("ref") != "main"
            or ((pr.get("head") or {}).get("repo") or {}).get("full_name") != repo
            or pr.get("author_association") != "OWNER"
        ):
            return fail(f"PR #{number} is not an owner PR merged into main as {sha[:10]} with an owner-edited merge-time body")
        body = str(pr.get("body") or "")
        tier = effective_class(sha, body)
        if not isinstance(tier, int) or isinstance(tier, bool) or tier not in TIER_VALUES.values():
            return fail(f"PR #{number} class unavailable or declaration invalid; counts as R3 without a GO")
        if tier in (1, 2) and not has_strict_rollback(body):
            return fail(f"PR #{number} is R{tier} without rollback evidence")
        if tier < 3:
            continue
        approved = founder_go_approved_head(body, number, merged_at)
        if not (approved and scope_matches(approved, sha) is True):
            missing.append(number)
    if missing:
        listed = ", ".join(f"#{n}" for n in missing)
        return {"ok": False, "missing": missing, "reason": f"R3 PRs without a valid Founder GO: {listed}"}
    return {"ok": True, "missing": [], "reason": "every merged PR is R0-R2 or carries a valid Founder GO"}


def _exact_diff(files: object) -> list[tuple[str, ...]] | None:
    if not isinstance(files, list) or not files or len(files) >= _COMMIT_API_FILE_CAP:
        return None
    # Blob OIDs prove complete content even where the API truncates a patch.
    if any(not isinstance(item, Mapping) or item.get("patch") is None or not item.get("sha") for item in files):
        return None
    return sorted(
        (str(item.get("filename")), str(item.get("previous_filename") or ""), str(item.get("status")),
         str(item.get("sha") or ""), str(item["patch"]))
        for item in files
    )


def _tree_modes(graphql: Callable[[str], object], owner: str, name: str, rev: str, paths: list[str]) -> dict | None:
    """Git modes of ``paths`` at ``rev`` (None when any entry is missing)."""

    if not paths:
        return {}
    aliases = "".join(
        f'p{i}: object(expression:{json.dumps(rev + ":" + path.rpartition("/")[0])}) {{ ... on Tree {{ entries {{ name mode }} }} }} '
        for i, path in enumerate(paths)
    )
    repository = graphql(f"{{repository(owner:{json.dumps(owner)},name:{json.dumps(name)}){{ {aliases}}}}}")["data"]["repository"]
    modes = {}
    for i, path in enumerate(paths):
        entries = (repository.get(f"p{i}") or {}).get("entries") or []
        found = [entry.get("mode") for entry in entries if entry.get("name") == path.rpartition("/")[2]]
        if len(found) != 1:
            return None
        modes[path] = found[0]
    return modes


def evaluate_founder_go_range(
    *, repo: str, base_sha: str, target_sha: str,
    api: Callable[[str], object], graphql: Callable[[str], object],
) -> dict[str, object]:
    """Fetch production...target via ``api``/``graphql`` (which raise on error) and evaluate Founder 1A evidence."""

    if not (_FULL_SHA_RE.fullmatch(base_sha or "") and _FULL_SHA_RE.fullmatch(target_sha or "")):
        return {"ok": False, "missing": [], "reason": "deployed or target SHA is invalid"}
    comparison = api(f"/repos/{repo}/compare/{base_sha}...{target_sha}")
    if not isinstance(comparison, Mapping) or comparison.get("status") != "ahead":
        return {"ok": False, "missing": [], "reason": "target is not strictly ahead of production"}
    owner, name = repo.split("/", 1)
    details: dict[str, Mapping] = {}
    numbers: dict[str, int] = {}  # merge commit -> PR, recorded as founder_go_release_evidence fetches each PR

    def detail(sha: str) -> Mapping:
        if sha not in details:
            details[sha] = api(f"/repos/{repo}/commits/{sha}")
        return details[sha]

    def fetch_pr(number: int) -> Mapping:
        pr = dict(api(f"/repos/{repo}/pulls/{number}"))
        edit = graphql(
            f'{{repository(owner:"{owner}",name:"{name}"){{pullRequest(number:{number}){{lastEditedAt editor{{login}}}}}}}}'
        )["data"]["repository"]["pullRequest"]
        pr["last_edited_at"] = edit["lastEditedAt"]
        pr["last_editor"] = (edit.get("editor") or {}).get("login")
        numbers[str(pr.get("merge_commit_sha"))] = number
        return pr

    def effective_class(sha: str, body: str) -> int | None:
        # #4590 review: a declared additive migration is class 2 here only with the push path's evidence.
        number = numbers.get(sha)
        return commit_effective_class(body, detail(sha).get("files"), additive_ok=None if number is None else (
            lambda paths, patch: additive_activation_confirmed(
                repo=repo, number=number, body=body, paths=paths, patch=patch, api=api, graphql=graphql)))

    def scope_matches(approved: str, sha: str) -> bool:
        parents = detail(sha).get("parents") or []
        files = detail(sha).get("files") or []
        # A GO never skips review for migrations (reverting code does not restore schema/data).
        if len(parents) != 1 or any("/migrations/" in f"/{item.get('filename')}" for item in files):
            return False
        merged = _exact_diff(detail(sha).get("files"))
        approved_files = api(f"/repos/{repo}/compare/{parents[0]['sha']}...{approved}").get("files")
        if merged is None or _exact_diff(approved_files) != merged:
            return False
        # The API patch omits file modes; compare the tree entry modes of every changed path.
        paths = [str(item.get("filename")) for item in approved_files if item.get("status") != "removed"]
        return all(_tree_modes(graphql, owner, name, rev, paths) is not None for rev in (approved, sha)) and (
            _tree_modes(graphql, owner, name, approved, paths) == _tree_modes(graphql, owner, name, sha, paths)
        )

    # A range that changes the gate policy or the deploy workflow is judged by a human:
    # neither endpoint policy may vouch for an intervening policy change.
    for commit in comparison.get("commits") or []:
        files = detail(str(commit.get("sha"))).get("files")
        if not isinstance(files, list) or any(
            path in _GATE_POLICY_PATHS for item in files for path in (item.get("filename"), item.get("previous_filename"))
        ):
            return {"ok": False, "missing": [], "reason": "range changes the gate policy or deploy workflow; reviewer required"}
    return founder_go_release_evidence(
        repo=repo, comparison=comparison, fetch_pr=fetch_pr,
        effective_class=effective_class,
        scope_matches=scope_matches,
    )


def decide_manual_activation(
    *, workflow_ref: str, target_sha: str, current_main_sha: str,
    ci_success: bool, founder_gate_reached: bool,
    release_train: bool = False, target_in_main: bool = False,
) -> dict[str, str]:
    """Validate a protected manual activation without performing production work.

    A release train approves one exact target that main may have moved past while
    the approval waited; it stays valid while main still contains it. Every other
    activation must still target the current main SHA.
    """

    if workflow_ref != "refs/heads/main":
        return {"decision": "rejected", "reason": "manual application activation must run from refs/heads/main"}
    if not _FULL_SHA_RE.fullmatch(target_sha or ""):
        return {"decision": "rejected", "reason": "activation requires a full target SHA"}
    if release_train:
        if target_sha != current_main_sha and not target_in_main:
            return {"decision": "rejected", "reason": "release train target is no longer contained in main"}
    elif target_sha != current_main_sha:
        return {"decision": "rejected", "reason": "target SHA is not the current main SHA"}
    if not ci_success:
        return {"decision": "rejected", "reason": "exact target SHA has no successful main CI"}
    if not founder_gate_reached:
        return {"decision": "awaiting-founder-approval", "reason": "production environment approval is required"}
    return {"decision": "activation-gate-reached", "reason": "Founder-approved exact-main activation may proceed"}


def classify_production_runtime(
    *,
    production_sha: str,
    target_sha: str,
    comparison_status: str | None,
    provenance_sha: str | None,
    manifest_source: str | None,
) -> dict[str, object]:
    """Classify the deployed runtime relative to an exact activation target.

    A verified deployed ancestor is expected version lag while a deployment is
    pending. It must remain behind the protected activation boundary, but it
    must not be mistaken for an unexpected production fork. Any missing or
    contradictory identity evidence fails closed.
    """

    full_shas = (production_sha, target_sha)
    if any(not _FULL_SHA_RE.fullmatch(value or "") for value in full_shas):
        return {
            "state": "invalid-evidence",
            "retry_allowed": False,
            "reason": "production or target SHA is invalid",
        }
    if manifest_source != "github-actions:deploy.yml":
        return {
            "state": "provenance-unknown",
            "retry_allowed": False,
            "reason": "production manifest provenance is unknown",
        }
    if not _FULL_SHA_RE.fullmatch(provenance_sha or "") or provenance_sha != production_sha:
        return {
            "state": "provenance-unknown",
            "retry_allowed": False,
            "reason": "no successful deploy provenance matches the production SHA",
        }
    if production_sha == target_sha and comparison_status == "identical":
        return {
            "state": "current",
            "retry_allowed": False,
            "reason": "production already matches the activation target",
        }
    if production_sha != target_sha and comparison_status == "ahead":
        return {
            "state": "normal-version-lag",
            "retry_allowed": True,
            "reason": "production is a verified deployed ancestor of the target",
        }
    return {
        "state": "unexpected-production-sha",
        "retry_allowed": False,
        "reason": "production SHA is not a verified ancestor of the target",
    }


def wait_for_exact_successful_provenance(
    *, lookup, expected_sha: str, attempts: int = 7, interval_seconds: int = 10, sleep_fn=None,
) -> str | None:
    """Bound a same-SHA deployment-provenance visibility retry to 60 seconds.

    The caller supplies the authoritative completed-success lookup. This helper
    never treats a manifest, a wrong SHA, or an API error represented as None
    as deployment proof.
    """

    if not _FULL_SHA_RE.fullmatch(expected_sha or ""):
        return None
    if attempts < 1 or interval_seconds < 0:
        raise ValueError("retry bounds must be non-negative")
    sleeper = sleep_fn or __import__("time").sleep
    for attempt in range(attempts):
        if lookup(expected_sha) == expected_sha:
            return expected_sha
        if attempt + 1 < attempts:
            sleeper(interval_seconds)
    return None


def environment_protection_is_valid(
    *, event_name: str, phase: str, required_reviewers_configured: bool,
    prevent_self_review: bool,
) -> bool:
    """Validate the single static Founder production environment boundary.

    Every protected activation event uses the same GitHub Environment
    configuration: the Founder is the required reviewer, self-review is
    allowed for this single-Founder repository, administrator bypass is checked
    by the workflow, and deployment is restricted to ``main``. Manual
    exceptional phases additionally retain their typed confirmation step in
    ``deploy.yml``. Evidence-complete reversible T2 does not call this gate.
    """

    if event_name not in {"workflow_run", "repository_dispatch", "workflow_dispatch", "schedule"}:
        return False
    # A scheduled release train has no inputs; deploy.yml passes phase=application-deploy.
    if event_name in {"workflow_run", "repository_dispatch", "schedule"} and phase != "application-deploy":
        return False
    if event_name == "workflow_dispatch" and phase not in {
        "application-deploy", "release-train", "parent-portal-smoke", "pop-bootstrap",
        "phase1-create", "phase2-cutover", "phase3-lock",
    }:
        return False
    return required_reviewers_configured and prevent_self_review is False


def auto_environment_is_valid(
    *, event_name: str, phase: str, mode: str, go_evidence: str, branch_names: Iterable[str],
) -> bool:
    """Accept the reviewer-less ``production-auto`` Environment only with verified 1A evidence.

    For ``auto-r3`` the caller passes the R3 classifier evidence (Founder 2026-10-21) as ``go_evidence``.

    Manual exceptional phases never use it; they keep ``production-activation``.
    """

    if go_evidence != "verified" or mode not in {"auto", "auto-founder-go", "auto-r3"}:
        return False
    if event_name == "workflow_dispatch":
        if phase != "release-train":
            return False
    elif event_name not in {"workflow_run", "repository_dispatch", "schedule"}:
        return False
    return list(branch_names) == ["main"]


def effective_tier(
    machine_minimum_tier: int,
    declared_risk: int | None,
    declared_tier: int | None,
) -> tuple[int | None, str | None]:
    """Validate declarations and return the effective numeric tier."""

    if machine_minimum_tier not in range(4):
        return None, "machine-derived tier is invalid"
    if declared_risk not in range(4) or declared_tier not in range(4):
        return None, "missing or invalid risk/tier declaration"
    if declared_risk != declared_tier:
        return None, "Risk-Class and Autonomy-Tier do not match"
    if declared_tier < machine_minimum_tier:
        return None, "declared tier is below the machine-derived minimum"
    return max(machine_minimum_tier, declared_tier), None


def machine_declaration(
    paths: Iterable[str], patch: str = "", additive_declared: bool = False
) -> dict[str, object]:
    """Return the declaration generated from the actual changed scope.

    This is an authoring aid, not an authority override: callers must still
    validate the submitted declaration with :func:`validate_declaration`.
    """

    paths = list(paths)
    scope = classify_scope(paths, patch, additive_declared)
    reasons = list(scope["reasons"])
    minimum = int(scope["machine_minimum_tier"])
    # deploy.yml re-checks an application PR's declaration against the activation classifier
    # (classify_activation_provenance); a lower minimum here let #5417 and #5441 merge as R1/R2 and
    # then hold every later deploy for the Founder (2026-11-17).
    activation = classify_activation_scope(paths, patch, additive_declared)
    if any(is_application_runtime_path(path) for path in paths) and int(activation["machine_minimum_tier"]) > minimum:
        minimum = int(activation["machine_minimum_tier"])
        reasons += [f"deploy activation: {reason}" for reason in activation["reasons"]]
    return {
        "risk_class": f"R{minimum}",
        "autonomy_tier": f"T{minimum}",
        "machine_minimum_tier": minimum,
        "reasons": reasons,
    }


def validate_declaration(
    body: str, paths: Iterable[str], patch: str = "", *, allow_additive: bool = True
) -> dict[str, object]:
    """Validate a PR declaration against an independently classified scope.

    ``allow_additive=False`` ignores an ``Additive-Migration: yes`` line, for callers
    that cannot also check the Codex confirmation the opt-in requires.
    """

    additive = allow_additive and declares_additive_migration(body)
    generated = machine_declaration(paths, patch, additive)
    declared_risk, declared_tier = parse_declaration(body)
    effective, error = effective_tier(
        int(generated["machine_minimum_tier"]), declared_risk, declared_tier
    )
    return {
        "valid": error is None,
        "error": error,
        "declared_risk": None if declared_risk is None else f"R{declared_risk}",
        "declared_tier": None if declared_tier is None else f"T{declared_tier}",
        "effective_tier": None if effective is None else f"T{effective}",
        "generated": generated,
    }


__all__ = [
    "classify_activation_scope",
    "codex_confirms_head",
    "classify_activation_provenance",
    "aggregate_landed_pr_effects",
    "reconcile_preexisting_pr_provenance",
    "classify_scope",
    "declares_additive_migration",
    "decide_activation",
    "decide_manual_activation",
    "decide_r3_auto_activation",
    "deploy_freeze_reason",
    "final_head_review_evidence",
    "additive_activation_confirmed",
    "unresolved_review_threads",
    "is_founder_approval_eligible",
    "classify_production_runtime",
    "wait_for_exact_successful_provenance",
    "environment_protection_is_valid",
    "effective_tier",
    "machine_declaration",
    "validate_declaration",
    "has_rollback_evidence",
    "is_application_runtime_path",
    "is_control_plane_only_paths",
    "is_control_plane_path",
    "is_deployable_path",
    "is_readonly_probe_only",
    "is_production_activation_sensitive_path",
    "parse_declaration",
]
