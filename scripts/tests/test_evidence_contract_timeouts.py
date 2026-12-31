"""EVIDENCE_CONTRACT reporter-verify timeouts must match the PHP constants (#3918).

The source of truth is the code: BugReportService and CloseStaleResolvedBugsCommand.
The doc names each constant next to its value; this test reads both sides and fails
when they disagree, so a constant change without a doc change cannot merge.

Run: python3 scripts/tests/test_evidence_contract_timeouts.py
"""

from pathlib import Path
import re
import unittest


ROOT = Path(__file__).parents[2]
DOC = ROOT / "docs/governance/EVIDENCE_CONTRACT.md"
SOP = ROOT / "docs/sop/BUG_REPORTER_TIMEOUT.md"
POP = ROOT / "backend/app/Operations/Strategies/InappReportReporterTimeoutStrategy.php"
SOURCES = {
    "BugReportService": ROOT / "backend/app/Services/BugReportService.php",
    "CloseStaleResolvedBugsCommand": ROOT / "backend/app/Console/Commands/CloseStaleResolvedBugsCommand.php",
}
REQUIRED = {
    "BugReportService": ["REPORTER_TIMEOUT_MIN_DAYS", "AWAITING_REPORTER_TIMEOUT_DAYS"],
    "CloseStaleResolvedBugsCommand": ["AUTO_DAYS", "AUTO_MAX_PER_RUN"],
}
SECTION_HEADING = "## Reporter-verify timeout (in-app)"


def php_int_constants(source: str) -> dict[str, int]:
    return {
        name: int(value)
        for name, value in re.findall(r"public\s+const\s+([A-Z0-9_]+)\s*=\s*([0-9]+)\s*;", source)
    }


def timeout_section(doc: str) -> str:
    start = doc.index(SECTION_HEADING)
    nxt = re.search(r"^## ", doc[start + len(SECTION_HEADING):], re.M)
    return doc[start: start + len(SECTION_HEADING) + nxt.start()] if nxt else doc[start:]


def doc_constant_values(section: str) -> dict[str, int]:
    """`Class::CONST` (= or :) **N** -> {"Class::CONST": N}."""
    return {
        ref: int(value)
        for ref, value in re.findall(r"`([A-Za-z]+::[A-Z0-9_]+)`\s*[=:]\s*\*\*([0-9]+)\*\*", section)
    }


def mismatches(doc: str, sources: dict[str, str]) -> list[str]:
    section = timeout_section(doc)
    documented = doc_constant_values(section)
    problems = []
    for cls, names in REQUIRED.items():
        values = php_int_constants(sources[cls])
        for name in names:
            ref = f"{cls}::{name}"
            if name not in values:
                problems.append(f"{ref} not found in PHP source")
            elif ref not in documented:
                problems.append(f"{ref} not named with a value in {SECTION_HEADING}")
            elif documented[ref] != values[name]:
                problems.append(f"{ref}: doc says {documented[ref]}, code says {values[name]}")
    for ref, value in documented.items():
        cls, name = ref.split("::")
        actual = php_int_constants(sources[cls]).get(name) if cls in sources else None
        if actual is not None and actual != value:
            problems.append(f"{ref}: doc says {value}, code says {actual}")
    if re.search(r"not auto-scheduled", section, re.I):
        problems.append("section still says the timeout is not auto-scheduled")
    return problems


def read_all() -> tuple[str, dict[str, str]]:
    return DOC.read_text(encoding="utf-8"), {k: p.read_text(encoding="utf-8") for k, p in SOURCES.items()}


def check_sop(sop: str, sources: dict[str, str], pop: str) -> list[str]:
    """One row per path. A manual default is not a minimum, and POP has its own window."""
    command = sources["CloseStaleResolvedBugsCommand"]
    default = re.search(r"\{--days=(\d+)\s", command)
    if not default:
        return ["manual --days default missing"]
    auto, service, operation = map(php_int_constants, (command, sources["BugReportService"], pop))
    # Days, minimum, cap, then the two HTTP reply paths in BugReportController::addComment (#6926).
    expected = {
        "auto": [auto["AUTO_DAYS"], "fixed", auto["AUTO_MAX_PER_RUN"], "in_progress", "in_progress"],
        "manual": [int(default[1]), service["REPORTER_TIMEOUT_MIN_DAYS"], "reviewed IDs", "in_progress", "in_progress"],
        "awaiting_reporter": [service["AWAITING_REPORTER_TIMEOUT_DAYS"], "fixed", "reviewed IDs", "triaged", "closed"],
        "inapp-report-reporter-timeout": [operation["DAYS"], "fixed", operation["MAX_IDS"], "in_progress", "in_progress"],
    }
    rows = [line.split("|")[1:-1] for line in sop.splitlines() if line.startswith("|") and line.endswith("|")]
    # GitHub renders the six fields together only with a matching delimiter row.
    problems = []
    columns = 1 + len(expected["auto"])
    if (len(rows) < 2 or len(rows[0]) != columns or len(rows[1]) != columns
            or any(not re.fullmatch(r":?-+:?", cell.strip()) for cell in rows[1])):
        problems.append("timeout SOP: header and delimiter must cover both reporter columns")
    table = [[cell.strip().strip("`") for cell in row] for row in rows if row]
    for path, values in expected.items():
        if [row[1:] for row in table if row[0] == path] != [list(map(str, values))]:
            problems.append(f"timeout SOP: missing, duplicate or stale {path} row")
    return problems


class EvidenceContractTimeoutsTest(unittest.TestCase):
    def test_operational_paths_match_their_own_sources(self):
        _, sources = read_all()
        self.assertEqual(check_sop(SOP.read_text(encoding="utf-8"), sources, POP.read_text(encoding="utf-8")), [])

    def test_sop_rejects_a_missing_reporter_column_in_the_delimiter(self):
        _, sources = read_all()
        sop = SOP.read_text(encoding="utf-8")
        divider = next(line for line in sop.splitlines() if line.startswith("| ---"))
        short = sop.replace(divider, "|".join(divider.split("|")[:-2]) + "|")
        self.assertTrue(any("delimiter" in problem for problem in check_sop(short, sources, POP.read_text(encoding="utf-8"))))

    def test_sop_rejects_old_minimum_wrong_reopen_and_pop_using_auto_window(self):
        _, sources = read_all()
        sop, pop = SOP.read_text(encoding="utf-8"), POP.read_text(encoding="utf-8")
        for path, index, old in [("manual", 3, "7"), ("auto", 5, "triaged"), ("awaiting_reporter", 5, "in_progress"),
                                 ("inapp-report-reporter-timeout", 2, "3"), ("auto", 6, "closed"),
                                 ("awaiting_reporter", 6, "triaged")]:
            with self.subTest(path=path):
                line = next(row for row in sop.splitlines() if row.startswith(f"| `{path}` |"))
                cells = line.split("|")
                cells[index] = f" {old} "
                altered = sop.replace(line, "|".join(cells))
                self.assertTrue(any(path in p for p in check_sop(altered, sources, pop)))

    def test_doc_matches_php_constants(self):
        doc, sources = read_all()
        self.assertEqual(mismatches(doc, sources), [])

    def test_changing_a_php_constant_breaks_the_check(self):
        doc, sources = read_all()
        values = php_int_constants(sources["CloseStaleResolvedBugsCommand"])
        bumped = dict(sources)
        bumped["CloseStaleResolvedBugsCommand"] = re.sub(
            r"(public\s+const\s+AUTO_DAYS\s*=\s*)[0-9]+",
            lambda m: m.group(1) + str(values["AUTO_DAYS"] + 1),
            sources["CloseStaleResolvedBugsCommand"],
        )
        self.assertTrue(any("AUTO_DAYS" in p for p in mismatches(doc, bumped)))

    def test_changing_a_doc_value_breaks_the_check(self):
        doc, sources = read_all()
        minimum = php_int_constants(sources["BugReportService"])["REPORTER_TIMEOUT_MIN_DAYS"]
        stale = doc.replace(
            f"`BugReportService::REPORTER_TIMEOUT_MIN_DAYS` = **{minimum}**",
            f"`BugReportService::REPORTER_TIMEOUT_MIN_DAYS` = **{minimum + 3}**",
        )
        self.assertNotEqual(stale, doc)
        self.assertTrue(any("REPORTER_TIMEOUT_MIN_DAYS" in p for p in mismatches(stale, sources)))


if __name__ == "__main__":
    unittest.main()
