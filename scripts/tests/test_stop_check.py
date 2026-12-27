"""Contract of .claude/hooks/stop_check.py, run as the real hook in a throwaway repo (php and eslint are fake scripts)."""
import json
import os
from pathlib import Path
import re
import shutil
import subprocess
import sys
import tempfile
import unittest

HOOK = Path(__file__).resolve().parents[2] / ".claude/hooks/stop_check.py"
# Fails with eslint's own exit codes: 1 = lint errors, 2 = eslint is broken.
FAKE_ESLINT = """const fs = require('fs');
fs.writeFileSync('node_modules/ran', process.argv.join(' '));
const text = process.argv.slice(2).filter((a) => a.startsWith('src/')).map((f) => fs.readFileSync(f, 'utf8')).join('');
if (text.includes('SLOW')) while (true);
if (text.includes('CRASH')) process.exit(2);
if (text.includes('missingName')) { console.log("'missingName' is not defined"); process.exit(1); }
"""
FAKE_PHP = "#!/bin/sh\nif grep -q BROKEN \"$2\"; then echo \"Parse error in $2\"; exit 255; fi\n"


class StopCheckTest(unittest.TestCase):
    def setUp(self):
        tmp = tempfile.TemporaryDirectory()
        self.addCleanup(tmp.cleanup)
        self.repo = Path(tmp.name)
        self.write(".claude/hooks/stop_check.py", HOOK.read_text(encoding="utf-8"))
        self.write(".gitignore", "node_modules\n")
        self.write("frontend/eslint.config.js", "export default [];\n")
        self.write("frontend/package.json", "{}\n")
        self.write("frontend/src/a.js", "export {};\n")
        self.write("frontend/node_modules/eslint/bin/eslint.js", FAKE_ESLINT)
        self.write("frontend/node_modules/bin/php", FAKE_PHP)
        (self.repo / "frontend/node_modules/bin/php").chmod(0o755)
        self.git("init", "-q", "-b", "main")
        self.commit()
        self.git("update-ref", "refs/remotes/origin/main", "HEAD")

    def write(self, path, text):
        file = self.repo / path
        file.parent.mkdir(parents=True, exist_ok=True)
        file.write_text(text, encoding="utf-8")

    def git(self, *args):
        subprocess.run(["git", "-c", "user.name=t", "-c", "user.email=t@example.invalid", *args],
                       cwd=self.repo, check=True, capture_output=True)

    def commit(self):
        self.git("add", "-A")
        self.git("commit", "-q", "-m", "x")

    def stop(self, **event):
        env = {**os.environ, "PATH": f"{self.repo}/frontend/node_modules/bin:{os.environ['PATH']}"}
        r = subprocess.run([sys.executable, str(self.repo / ".claude/hooks/stop_check.py")], input=json.dumps(event),
                           cwd="/", env=env, capture_output=True, text=True, timeout=60)
        return r.returncode, r.stdout, r.stderr

    def test_nothing_changed_is_silent(self):
        self.assertEqual(self.stop(), (0, "", ""))

    def test_good_change_passes_and_bad_one_blocks_with_the_reason(self):
        self.write("frontend/src/a.js", "export const a = 1;\n")
        self.assertEqual(self.stop(stop_hook_active=False), (0, "", ""))
        self.write("frontend/src/a.js", "missingName;\n")
        code, _, err = self.stop()
        self.assertEqual(code, 2)
        self.assertIn("'missingName' is not defined", err)

    def test_committed_and_new_files_are_checked_too(self):
        self.write("frontend/src/new name.vue", "missingName")
        self.assertEqual(self.stop()[0], 2)
        self.commit()
        self.assertEqual(self.stop()[0], 2)

    def test_php_that_does_not_parse_blocks(self):
        self.write("backend/app/A.php", "<?php BROKEN")
        code, _, err = self.stop()
        self.assertEqual(code, 2)
        self.assertIn("backend/app/A.php", err)

    def test_already_continuing_never_blocks_again(self):
        self.write("frontend/src/a.js", "missingName;\n")
        self.assertEqual(self.stop(stop_hook_active=True), (0, "", ""))

    def test_cannot_run_is_a_note_not_a_block(self):
        self.write("frontend/src/a.js", "missingName;\n")
        self.write("frontend/eslint.config.js", "throw 1;\n")  # a config the branch edited is not executed
        self.assertNote("eslint 的設定")
        self.git("checkout", "-q", "--", "frontend/eslint.config.js")
        self.write("frontend/src/a.js", "CRASH")
        self.assertNote("eslint 無法執行")
        shutil.rmtree(self.repo / "frontend/node_modules")
        self.assertNote("node_modules")
        self.git("update-ref", "-d", "refs/remotes/origin/main")
        self.assertNote("origin/main")

    def test_a_branch_cannot_get_its_own_code_run_through_eslint(self):
        config, modules = "frontend/eslint.config.js", "frontend/node_modules"
        cases = {
            "deleted, .mjs added": lambda: (self.git("rm", "-q", config), self.write("frontend/eslint.config.mjs", "1")),
            "renamed and committed": lambda: (self.git("mv", config, "frontend/eslint.config.cjs"), self.commit()),
            "edit hidden from git diff": lambda: (self.git("update-index", "--skip-worktree", config), self.write(config, "1")),
            "package.json (a package can import itself by name)": lambda: self.write("frontend/package.json", '{"name":"globals"}'),
            "node_modules committed": lambda: (self.write(modules + "/globals/index.js", "1"),
                                               self.git("add", "-f", modules + "/globals/index.js"), self.commit()),
        }
        for name, tamper in cases.items():
            with self.subTest(name):
                self.write("frontend/src/a.js", "missingName;\n")
                tamper()
                (self.repo / modules / "ran").unlink(missing_ok=True)
                self.assertNote("eslint 的設定")
                self.assertFalse((self.repo / modules / "ran").exists())
                self.git("update-index", "--no-skip-worktree", *([config] if name.startswith("edit") else []))
                self.git("reset", "-q", "--hard", "origin/main")
                self.git("clean", "-qfd")

    def test_eslint_is_told_which_config_to_load(self):
        self.write("frontend/src/a.js", "export const a = 1;\n")
        self.stop()
        self.assertIn("--config eslint.config.js", (self.repo / "frontend/node_modules/ran").read_text(encoding="utf-8"))

    def test_a_later_timeout_keeps_the_failure_already_found(self):
        self.write("backend/app/A.php", "<?php BROKEN")
        self.write("frontend/src/a.js", "SLOW")
        hook = self.repo / ".claude/hooks/stop_check.py"
        hook.write_text(re.sub(r"(?m)^BUDGET = \d+", "BUDGET = 1", hook.read_text(encoding="utf-8")), encoding="utf-8")
        code, _, err = self.stop()
        self.assertEqual(code, 2)
        self.assertIn("backend/app/A.php", err)
        self.assertIn("eslint 逾時", err)

    def assertNote(self, text):
        code, out, err = self.stop()
        self.assertEqual((code, err), (0, ""))
        self.assertIn(text, json.loads(out)["systemMessage"])


if __name__ == "__main__":
    unittest.main()
