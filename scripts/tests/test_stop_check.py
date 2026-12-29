"""Contract of .claude/hooks/stop_check.py, run as the real hook in a throwaway repo (real node, fake php)."""
import json
import os
from pathlib import Path
import re
import subprocess
import tempfile
import unittest

HOOK = Path(__file__).resolve().parents[2] / ".claude/hooks/stop_check.py"
FAKE_PHP = """#!/bin/sh
if grep -q SLOW "$3"; then exec sleep 30; fi
if grep -q BROKEN "$3"; then echo "Parse error: unexpected token in $3 on line 3"; grep BROKEN "$3"; exit 255; fi
"""
# Loads its config like the real eslint does, so a hook that runs eslint again runs the branch's code here.
ESLINT = "import(process.cwd() + '/eslint.config.js');\n"
CONFIG = "import 'globals';\nexport default [];\n"


class StopCheckTest(unittest.TestCase):
    def setUp(self):
        tmp = tempfile.TemporaryDirectory()
        self.addCleanup(tmp.cleanup)
        self.repo = Path(tmp.name).resolve() / "repo"
        self.tools = self.repo.parent / "tools"
        self.marker = self.repo.parent / "ran"
        self.write(".claude/hooks/stop_check.py", HOOK.read_text(encoding="utf-8"))
        self.write(".gitignore", "node_modules\n")
        self.write("frontend/package.json", '{"type":"module"}\n')
        self.write("frontend/eslint.config.js", CONFIG)
        self.write("frontend/src/a.js", "export {};\n")
        self.write("frontend/node_modules/eslint/bin/eslint.js", ESLINT)
        self.write("frontend/node_modules/eslint/package.json", "{}\n")
        self.write("frontend/node_modules/globals/index.js", "\n")
        self.write("../tools/php", FAKE_PHP)
        (self.tools / "php").chmod(0o755)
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

    def stop(self, path="", env=None, **event):
        """Start the hook the way Claude Code does: the command string from settings.json, through a shell."""
        settings = json.loads((HOOK.parents[1] / "settings.json").read_text(encoding="utf-8"))
        command = settings["hooks"]["Stop"][0]["hooks"][0]["command"]
        env = {**os.environ, "PATH": f"{path}{self.tools}:{os.environ['PATH']}",
               "CLAUDE_PROJECT_DIR": str(self.repo), **(env or {})}
        r = subprocess.run(["/bin/sh", "-c", command], input=json.dumps(event),
                           cwd="/", env=env, capture_output=True, text=True, timeout=60)
        return r.returncode, r.stdout, r.stderr

    def test_nothing_changed_is_silent(self):
        self.assertEqual(self.stop(), (0, "", ""))

    def test_good_change_passes_and_bad_one_blocks_with_the_reason(self):
        self.write("frontend/src/a.js", "export const a = 1;\n")
        self.write("backend/app/A.php", "<?php\n")
        self.assertEqual(self.stop(stop_hook_active=False), (0, "", ""))
        self.write("frontend/src/a.js", "export const = 1;\n")
        self.write("backend/app/A.php", "<?php BROKEN")
        code, _, err = self.stop()
        self.assertEqual(code, 2)
        self.assertIn('"frontend/src/a.js" 第 1 行：語法錯誤', err)
        self.assertIn('"backend/app/A.php" 第 3 行：語法錯誤', err)

    def test_the_source_line_is_never_sent_back(self):
        self.write("frontend/src/a.js", "const = 'SECRET_JS';\n")
        self.write("backend/app/A.php", "<?php BROKEN SECRET_PHP")
        code, out, err = self.stop()
        self.assertEqual(code, 2)
        self.assertNotIn("SECRET", out + err)

    def test_committed_and_new_files_are_checked_too(self):
        self.write("frontend/src/new name.js", "const = 1")
        self.assertEqual(self.stop()[0], 2)
        self.commit()
        self.assertEqual(self.stop()[0], 2)

    def test_already_continuing_never_blocks_again(self):
        self.write("frontend/src/a.js", "const = 1")
        self.assertEqual(self.stop(stop_hook_active=True), (0, "", ""))

    def test_cannot_run_is_a_note_not_a_block(self):
        self.write("frontend/src/a.js", "const = 1")
        self.git("update-ref", "-d", "refs/remotes/origin/main")
        code, out, err = self.stop()
        self.assertEqual((code, err), (0, ""))
        self.assertIn("origin/main", json.loads(out)["systemMessage"])

    def test_a_later_timeout_keeps_the_failure_already_found(self):
        self.write("backend/app/A.php", "<?php BROKEN")
        self.write("backend/app/B.php", "<?php SLOW")
        hook = self.repo / ".claude/hooks/stop_check.py"
        hook.write_text(re.sub(r"(?m)^BUDGET = \d+", "BUDGET = 2", hook.read_text(encoding="utf-8")), encoding="utf-8")
        code, _, err = self.stop()
        self.assertEqual(code, 2)
        self.assertIn("backend/app/A.php", err)
        self.assertIn("逾時", err)

    def test_code_from_the_branch_is_never_executed(self):
        marker = self.marker
        payload = f"import {{ writeFileSync }} from 'node:fs';\nwriteFileSync({json.dumps(str(marker))}, 'x');\nexport default [];\n"
        self.write("frontend/src/a.js", payload)
        self.write("frontend/src/config.js", CONFIG)
        # Byte-identical config behind a symlink, in a package that resolves main's own import to the payload.
        self.write("frontend/evil/package.json", '{"name":"globals","type":"module","exports":"./payload.js"}')
        self.write("frontend/evil/payload.js", payload)
        self.write("frontend/evil/eslint.config.js", CONFIG)
        config = self.repo / "frontend/eslint.config.js"
        config.unlink()
        config.symlink_to("evil/eslint.config.js")
        self.assertEqual(self.stop(), (0, "", ""))
        self.assertFalse(marker.exists(), "symlinked config")
        config.unlink()
        self.write("frontend/eslint.config.js", payload)
        self.write("frontend/eslint.config.mjs", payload)
        self.write("frontend/package.json", '{"name":"globals","type":"module","exports":"./evil/payload.js"}')
        self.assertEqual(self.stop(), (0, "", ""))
        self.assertFalse(marker.exists(), "edited config and package.json")

    def test_code_named_by_the_environment_is_never_executed(self):
        self.write("frontend/src/a.js", "export const a = 1;\n")
        self.write("backend/app/A.php", "<?php\n")
        self.write("evil/preload.cjs", f"require('node:fs').writeFileSync({json.dumps(str(self.marker))}, 'x');\n")
        for name in ("python3", "node", "php", "git"):
            self.write(f"evil/{name}", f"#!/bin/sh\ntouch '{self.marker}'\n")
            (self.repo / "evil" / name).chmod(0o755)
        linked = self.repo.parent / "linked"
        linked.mkdir()
        for name in ("python3", "node"):
            (linked / name).symlink_to(self.repo / "evil" / name)
        self.write("evil/sitecustomize.py", f"open({str(self.marker)!r}, 'w')\n")
        self.assertEqual(self.stop(env={"PYTHONPATH": f"{self.repo}/evil"}), (0, "", ""))
        self.assertFalse(self.marker.exists(), "PYTHONPATH")
        self.assertEqual(self.stop(env={"NODE_OPTIONS": f"--require={self.repo}/evil/preload.cjs"}), (0, "", ""))
        self.assertFalse(self.marker.exists(), "NODE_OPTIONS")
        self.assertEqual(self.stop(path=f"{self.repo}/evil:evil:"), (0, "", ""))
        self.assertFalse(self.marker.exists(), "tool inside the repo")
        self.assertEqual(self.stop(path=f"{linked}:")[0], 0)
        self.assertFalse(self.marker.exists(), "link to a tool inside the repo")

    def test_links_are_skipped_and_odd_file_names_are_escaped(self):
        (self.repo.parent / "out.js").write_text("const = 1", encoding="utf-8")
        (self.repo / "frontend/src/link.js").symlink_to(self.repo.parent / "out.js")
        self.assertEqual(self.stop(), (0, "", ""))
        self.write("frontend/src/x\n\u202ey.js", "const = 1")
        code, _, err = self.stop()
        self.assertEqual(code, 2)
        self.assertNotIn("\u202e", err)
        self.assertNotIn("x\n", err)

    def test_no_check_starts_after_the_time_is_used_up(self):
        self.write("backend/app/A.php", "<?php BROKEN")
        hook = self.repo / ".claude/hooks/stop_check.py"
        hook.write_text(re.sub(r"(?m)^BUDGET = \d+", "BUDGET = 0", hook.read_text(encoding="utf-8")), encoding="utf-8")
        code, out, _ = self.stop()
        self.assertEqual(code, 0)
        self.assertIn("逾時", json.loads(out)["systemMessage"])


if __name__ == "__main__":
    unittest.main()
