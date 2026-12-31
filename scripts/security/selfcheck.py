"""Offline self-check for weekly_security_sweep.py (run it with --selfcheck). Synthetic data only, no network.

Every fake secret is assembled at run time, so this file never contains one.
"""
import contextlib
import io
import json
import os
import re
import stat
import subprocess
import tempfile

import weekly_security_sweep as sweep

FAILED = []


def check(name, ok):
    if not ok:
        FAILED.append(name)


def kinds(result):
    return sorted((f["kind"], f.get("route") or f.get("table") or f.get("package") or f.get("pattern")) for f in result.findings)


# ── dependency ──────────────────────────────────────────────────────────────

LOCKS = {
    "a/composer.lock": json.dumps({"packages": [{"name": "Acme/Bad", "version": "v1.0.0"}],
                                   "packages-dev": [{"name": "acme/good", "version": "2.0.0"}]}).encode(),
    "b/package-lock.json": json.dumps({"packages": {"": {}, "node_modules/x/node_modules/@s/bad": {"version": "3.1.0", "dev": True},
                                                    "node_modules/link": {"link": True}}}).encode(),
    "c/requirements-x.txt": b"# note\npinned==1.2.3\nloose>=2\n",
}


def osv_stub(payload):
    """acme/bad has 2 advisories on 2 pages, @s/bad has 1, everything else none."""
    rows = []
    for q in payload["queries"]:
        name, token = q["package"]["name"], q.get("page_token")
        if name == "acme/bad":
            rows.append({"vulns": [{"id": "T-2"}]} if token else {"vulns": [{"id": "T-1"}], "next_page_token": "p2"})
        else:
            rows.append({"vulns": [{"id": "T-3"}]} if name == "@s/bad" else {})
    return {"results": rows}


def broken_osv(_payload):
    raise OSError("reply that must not be shown")


def test_dependency():
    res = sweep.check_dependency(LOCKS, osv_stub)
    got = {(f["package"], f.get("version"), f.get("advisory"), f.get("scope")) for f in res.findings}
    check("dependency: finds advisories on every page, runtime and dev", got == {
        ("acme/bad", "1.0.0", "T-1", "runtime"), ("acme/bad", "1.0.0", "T-2", "runtime"),
        ("@s/bad", "3.1.0", "T-3", "dev"), ("loose", None, None, None)})
    check("dependency: complete when every package was answered", not res.reasons and res.stats["answered"] == 4)
    check("dependency: a failed lookup is incomplete", sweep.check_dependency(LOCKS, broken_osv).reasons)
    check("dependency: a short reply is incomplete", sweep.check_dependency(LOCKS, lambda p: {"results": osv_stub(p)["results"][:-1]}).reasons)
    check("dependency: no lockfile is incomplete", sweep.check_dependency({"x.txt": b""}, osv_stub).reasons == ["找不到任何套件鎖定檔"])
    check("dependency: unreadable lockfile is incomplete", sweep.check_dependency({**LOCKS, "d/composer.lock": b"{"}, osv_stub).reasons)
    check("dependency: unknown lockfile type is incomplete", sweep.check_dependency({**LOCKS, "yarn.lock": b""}, osv_stub).reasons)


# ── secrets ─────────────────────────────────────────────────────────────────

def fake_secrets():
    word = "aB3dE5fG7hJ9kL2mN4pQ6rS8tU1vW3xY5zA7bC9d"  # 40 characters, assembled into token shapes below
    return {
        "private-key": "-----BEGIN " + "RSA PRIVATE KEY-----", "github-token": "gh" + "p_" + word[:36],
        "aws-key-id": "AK" + "IA" + "ABCDEFGH12345678", "google-api-key": "AI" + "za" + word[:35],
        "anthropic-or-openai-key": "sk" + "-ant-" + word, "slack-token": "xox" + "b-" + "1234567890-abc",
        "stripe-key": "sk" + "_live_" + word[:20], "telegram-bot-token": "123456789" + ":AA" + word[:33],
        "line-channel-token": word * 4 + "1O/" + "w1cDnyilFU=", "laravel-app-key": "base64" + ":" + word + "abc" + "=",
        "alltrue-triage-token": "alltrue_" + "triage_" + word, "sentry-auth-token": "sntr" + "ys_" + word,
        "jwt": "ey" + "J" + word[:20] + ".ey" + "J" + word[:20] + "." + word[:30],
        "url-with-password": "mysql://root" + ":" + "hunter2hunter2" + "@db.internal",
        "generic-assignment": "Zx9" + "kQ27vbnM4",
    }


def test_secret():
    fakes = fake_secrets()
    files = {f"s/{rule}.txt": (f"password = '{v}'\n" if rule == "generic-assignment" else f"x {v} y\n").encode() for rule, v in fakes.items()}
    files["ok/clean.php"] = b"<?php $password = env('DB_PASSWORD'); 'token' => 'synthetic-4326-abc', 'password' => 'required|string|min:8',"
    files["deploy/id_rsa"] = b"x"
    files["conf/.env.production"] = b"x"
    files["conf/.env.example"] = b"x"
    res = sweep.check_secret(files)
    for rule in fakes:
        check(f"secret: finds {rule}", [f["pattern"] for f in res.findings if f["file"] == f"s/{rule}.txt"] == [rule])
    check("secret: placeholders and env() are not findings", not [f for f in res.findings if f["file"].startswith("ok/")])
    check("secret: file names", sorted(f["file"] for f in res.findings if f["kind"] == "file") == ["conf/.env.production", "deploy/id_rsa"])
    dump = json.dumps(res.findings)
    check("secret: values are never kept", not any(v in dump for v in fakes.values()))
    moved = sweep.check_secret({"s/github-token.txt": b"\n\n" + files["s/github-token.txt"]})
    check("secret: the fingerprint survives a line move", moved.findings[0]["fp"] in {f["fp"] for f in res.findings})
    check("secret: nothing to read is incomplete", sweep.check_secret({}).reasons)


# ── campus ──────────────────────────────────────────────────────────────────

MIGRATION = b"""<?php return new class { const T = 'rooms';
public function up() {
  Schema::create('Student', function ($t) { $t->id(); $t->integer('CampusID'); });
  Schema::create('StudentClass', function ($t) { $t->id(); $t->integer('StudentID'); });
  Schema::create(self::T, function ($t) { $t->unsignedInteger('campus_id'); });
  Schema::create('Color', function ($t) { $t->string('name'); });
  DB::statement('ALTER TABLE `Swipe` ADD COLUMN `CampusID` INT NULL');
}
public function down() { Schema::table('Color', function ($t) { $t->integer('campus_id'); }); } };"""

SERVICE = b"""<?php class S {
  public function bad($id) { return Student::where('id', $id)->first(); }
  public function badWrite($id) { DB::table('StudentClass')->where('ID', $id)->update(['x' => 1]); }
  public function badSql() { return DB::select('SELECT * FROM Swipe WHERE id = 1'); }
  public function commentOnly($id) { /* CampusID is checked elsewhere */ return DB::table('rooms')->find($id); }
  public function printsOnly($id) { $r = Student::find($id); return ['branch_id' => $r->x]; }
  public function goodFilter($c) { return Student::whereIn('CampusID', $c)->get(); }
  public function goodHelper($id) { $this->assertCampus($id); return Student::find($id); }
  private function assertCampus($id) { if ($this->campusOf($id) !== 1) { abort(403); } }
  public function goodCaller($c) { $q = Student::where('CampusID', $c); return $this->load(3); }
  private function load($id) { return StudentClass::find($id); }
  public function other() { return DB::table('Color')->get(); }
  public function ownHelper() { return Student::label(1); }
}"""

CONTROLLER = b"""<?php class C {
  public function trustsRequest($r) { return DB::table('rooms')->where('campus_id', $r->input('campus_id'))->get(); }
  public function checksCaller($r) { $ids = $r->attributes->get('auth_campus_ids'); return DB::table('rooms')->whereIn('campus_id', $ids)->get(); }
}"""

CAMPUS = {
    "backend/database/migrations/1.php": MIGRATION,
    "backend/app/Models/Student.php": b"<?php class Student { protected $table = 'Student'; public static function label($x) {} }",
    "backend/app/Models/StudentClass.php": b"<?php class StudentClass { protected $table = 'StudentClass'; }",
    "backend/app/Services/S.php": SERVICE,
    "backend/app/Http/Controllers/C.php": CONTROLLER,
}


def test_campus():
    res = sweep.check_campus(CAMPUS)
    got = {(f["method"], f["table"], f["kind"], f["scope"]) for f in res.findings}
    want = {("bad", "Student", "read", "direct"), ("badWrite", "StudentClass", "write", "indirect"), ("badSql", "Swipe", "read", "direct"),
            ("commentOnly", "rooms", "read", "direct"), ("printsOnly", "Student", "read", "direct"),
            ("trustsRequest", "rooms", "read", "direct")}
    for item in sorted(want):
        check(f"campus: finds {item[0]}", item in got)
    for item in sorted(got - want):
        check(f"campus: {item[0]} must not be a finding", False)
    check("campus: complete", not res.reasons and res.stats["tables_direct"] == 3 and res.stats["tables_indirect"] == 1)
    check("campus: no campus table is incomplete", sweep.check_campus({k: v for k, v in CAMPUS.items() if "migrations" not in k}).reasons[:1] == ["推不出哪些資料表屬於校區"])
    check("campus: no query is incomplete", sweep.check_campus({k: v for k, v in CAMPUS.items() if "/C.php" not in k and "/S.php" not in k}).reasons)
    loop = b"<?php class M { function up() { foreach ($all as $t) { Schema::table($t, function ($b) { $b->integer('campus_id'); }); } } }"
    check("campus: a computed table name is incomplete", sweep.check_campus({**CAMPUS, "backend/database/migrations/2.php": loop}).reasons)


# ── routes ──────────────────────────────────────────────────────────────────

KERNEL = b"""<?php class Kernel { protected $routeMiddleware = ['role' => \\App\\Http\\Middleware\\RequireRole::class,
 'super_admin' => \\App\\Http\\Middleware\\RequireSuperAdmin::class, 'api_key' => \\App\\Http\\Middleware\\ApiKeyAuth::class,
 'require_auth' => \\App\\Http\\Middleware\\RequireAuthUser::class, 'throttle' => \\App\\Http\\Middleware\\ThrottleRequestsByIp::class]; }"""
ROUTE_FILES = {
    sweep.PROVIDER: b"<?php class P { function boot() { $this->routes(function () {"
                    b" Route::middleware('api')->prefix('api')->group(base_path('routes/api.php')); }); } }",
    "backend/app/Http/Kernel.php": KERNEL,
    "backend/public/index.php": b"<?php",
    "backend/routes/api.php": b"""<?php use X;
Route::get('/open', fn() => response()->json(['a;b' => '}']));
// Route::get('/commented', [C::class, 'x']);
Route::prefix('v1')->group(function () {
    Route::post('hook', [C::class, 'hook'])->middleware('throttle:5,1');
    Route::post('device', [C::class, 'd'])->middleware('api_key');
    Route::middleware(['role:director', 'throttle:9,1'])->group(static function () {
        Route::get('inside', [C::class, 'i']);
        Route::get('undone', [C::class, 'u'])->withoutMiddleware('role');
        require __DIR__ . '/api/more.php';
    });
    Route::group(['middleware' => ['require_auth'], 'prefix' => 'g'], function () {
        Route::match(['get', 'post'], 'login-only', 'C@l');
        Route::put('by-class', [C::class, 'b'])->middleware(\\App\\Http\\Middleware\\RequireSuperAdmin::class);
    });
    Route::get('array', ['middleware' => 'super_admin', 'uses' => 'C@a']);
    if (app()->environment('local')) { Route::delete('local', [C::class, 'z']); }
});""",
    "backend/routes/api/more.php": b"<?php Route::get('more', [C::class, 'm']);",
}


def test_route():
    res = sweep.check_route(ROUTE_FILES)
    want = [("no_auth", "DELETE /api/v1/local"), ("no_auth", "GET /api/open"), ("no_auth", "GET /api/v1/undone"),
            ("no_auth", "POST /api/v1/hook"), ("no_role", "GET+POST /api/v1/g/login-only"), ("no_role", "POST /api/v1/device")]
    check("route: tells no login from no role, through nesting, arrays, classes and required files", kinds(res) == want)
    check("route: complete", not res.reasons and res.stats["routes"] == 10)
    direct = sweep.check_route({**ROUTE_FILES, "backend/public/tool.php": b"<?php"})
    check("route: finds a PHP entry point beside index.php", [f["file"] for f in direct.findings if f["kind"] == "direct_php"] == ["backend/public/tool.php"])

    def broken(extra):
        return bool(sweep.check_route({**ROUTE_FILES, **extra}).reasons)
    check("route: no provider is incomplete", sweep.check_route({k: v for k, v in ROUTE_FILES.items() if k != sweep.PROVIDER}).reasons)
    check("route: nothing parsed is incomplete", sweep.check_route({sweep.PROVIDER: ROUTE_FILES[sweep.PROVIDER], "backend/routes/api.php": b"<?php"}).reasons)
    check("route: a file nobody loads is incomplete", broken({"backend/routes/lost.php": b"<?php Route::get('x', 'C@x');"}))
    more = "backend/routes/api/more.php"
    check("route: a loop is incomplete", broken({more: b"<?php foreach ($a as $b) { Route::get('x', 'C@x'); }"}))
    check("route: a computed address is incomplete", broken({more: b"<?php Route::get($x, 'C@x');"}))
    check("route: computed middleware is incomplete", broken({more: b"<?php Route::get('x', 'C@x')->middleware($m);"}))


# ── output, exit codes, where details may go ────────────────────────────────

def cmd(folder, *args):
    env = {**os.environ, "GIT_CONFIG_GLOBAL": os.devnull, "GIT_CONFIG_SYSTEM": os.devnull}
    subprocess.run(["git", "-C", folder, "-c", "user.name=t", "-c", "user.email=t@example.invalid", *args], check=True, capture_output=True, env=env)


def make_repo(folder, files, remote):
    os.makedirs(folder)
    cmd(folder, "init", "-q")
    cmd(folder, "remote", "add", "origin", remote)
    for path, blob in files.items():
        full = os.path.join(folder, path)
        os.makedirs(os.path.dirname(full), exist_ok=True)
        with open(full, "wb") as fh:
            fh.write(blob)
    cmd(folder, "add", "-A", "-f")
    cmd(folder, "commit", "-qm", "x")


def run_cli(post, *args):
    out = io.StringIO()
    with contextlib.redirect_stdout(out), contextlib.redirect_stderr(out):
        code = sweep.main(list(args), post=post)
    return code, out.getvalue()


def test_cli(tmp):
    secret = fake_secrets()["github-token"]
    files = {**LOCKS, **CAMPUS, **ROUTE_FILES, "conf/secretplace.txt": f"key {secret}\n".encode()}
    public, private = os.path.join(tmp, "public"), os.path.join(tmp, "private")
    make_repo(public, files, "https://github.com/o/Public.git")
    make_repo(private, {"readme": b"x"}, "https://github.com/o/private.git")
    details = os.path.join(private, "d.json")

    code, text = run_cli(osv_stub, "--repo", public, "--details-out", details)
    with open(details, encoding="utf-8") as fh:
        raw = fh.read()
    data = json.loads(raw)
    check("cli: findings without a baseline exit 1", code == 1)
    check("report: no baseline means no comparison", "跟上週比：沒有給基準檔" in text and "已解決" not in text)
    check("cli: the screen shows counts and the commit only", data["commit"] in text and "待核" in text
          and not re.search(r"secretplace|\.php|\.lock|acme|T-1|rooms|/api/|" + re.escape(tmp), text))
    check("cli: the secret value is on neither the screen nor in the details", secret not in text + raw and "secretplace" in raw)
    check("cli: details are private to the user", os.stat(details).st_mode & 0o077 == 0)

    code, text = run_cli(osv_stub, "--repo", public, "--baseline", details)
    check("cli: nothing new exits 0", code == 0 and "新的 0" in text)
    total = len(data["findings"])
    check("report: compares totals with the baseline", f"跟上週比：已解決 0、還在 {total}、新出現 0\n" in text)
    check("report: always says what was not tested", all(f"- {item}" in text for item in sweep.NOT_COVERED))
    data["findings"][0]["verdict"] = "看過沒問題"
    keep = [f for f in data["findings"] if f["check"] != "secret"] + [{"fp": "0" * 16, "check": "secret", "kind": "file"}]
    older = os.path.join(private, "older.json")
    with open(older, "w", encoding="utf-8") as fh:
        json.dump({"findings": keep}, fh)
    os.chmod(details, 0o644)
    code, text = run_cli(osv_stub, "--repo", public, "--baseline", older, "--details-out", details)
    check("cli: overwriting an open file makes it private", os.stat(details).st_mode & 0o077 == 0)
    check("cli: a new finding exits 1 and new, known and gone are counted", code == 1 and re.search(r"疑似寫死的金鑰.*新的 1、上次就有 0、消失 1", text))
    check("report: resolved and new totals are counted", re.search(r"跟上週比：已解決 1、還在 \d+、新出現 1\n", text))
    with open(details, encoding="utf-8") as fh:
        check("cli: an earlier verdict is carried over", any(f.get("verdict") for f in json.load(fh)["findings"]))
    with open(older, "w", encoding="utf-8") as fh:
        fh.write("{}")
    check("cli: a broken baseline exits 2", run_cli(osv_stub, "--repo", public, "--baseline", older)[0] == 2)

    code, text = run_cli(broken_osv, "--repo", public, "--baseline", details)
    line = next(x for x in text.splitlines() if "套件" in x)
    check("cli: an unfinished check exits 2 and shows no number", code == 2 and "未完成" in line and not re.search(r"待核 \d", line) and "must not" not in text)
    check("report: an unfinished check is listed as not tested", "沒查完（" in text.split("這次沒測什麼：")[1]
          and "1 項沒查完，沒有算在內" in text)
    real, sweep.check_secret = sweep.check_secret, lambda files: int(secret)  # raises an error that quotes its input
    code, text = run_cli(osv_stub, "--repo", public)
    sweep.check_secret = real
    check("cli: an error never quotes what it was reading", code == 2 and secret not in text and "ValueError" in text)
    check("cli: a bad revision exits 2", run_cli(osv_stub, "--repo", public, "--rev", "nope")[0] == 2)

    with open(os.path.join(public, "uncommitted.txt"), "w", encoding="utf-8") as fh:
        fh.write(secret)
    check("cli: only the commit is read", run_cli(osv_stub, "--repo", public, "--baseline", details)[0] == 0)

    os.symlink(public, os.path.join(tmp, "folderlink"))
    os.symlink(os.path.join(public, "x.json"), os.path.join(private, "filelink.json"))
    cmd(public, "worktree", "add", "-q", os.path.join(tmp, "worktree"))
    make_repo(os.path.join(tmp, "clone"), {"a": b"x"}, "git@github.com:o/public")
    for label, target in {"inside the repo": "public/x.json", "in .git": "public/.git/x.json", "through a linked folder": "folderlink/x.json",
                          "through a linked file": "private/filelink.json", "in another worktree": "worktree/x.json",
                          "in another clone": "clone/x.json", "with dots": "private/../public/x.json"}.items():
        full = os.path.join(tmp, target)
        code, text = run_cli(osv_stub, "--repo", public, "--details-out", full)
        check(f"path: refuses details {label}", code == 2 and "拒絕" in text and not os.path.exists(full) and tmp not in text)
    check("path: refuses details beside this script", run_cli(osv_stub, "--repo", public, "--details-out",
          os.path.join(os.path.dirname(os.path.abspath(__file__)), "x.json"))[0] == 2)
    tracked, linked = os.path.join(public, "readme.txt"), os.path.join(private, "linked.json")
    with open(tracked, "w", encoding="utf-8") as fh:
        fh.write("public text")
    os.link(tracked, linked)
    twin = os.path.join(private, "twin.json")
    os.link(details, twin)
    code, text = run_cli(osv_stub, "--repo", public, "--baseline", twin)
    check("path: refuses a baseline that has a second name", code == 2 and "拒絕" in text)
    os.unlink(twin)
    code, _ = run_cli(osv_stub, "--repo", public, "--details-out", linked)
    with open(tracked, encoding="utf-8") as fh:
        check("write: a hard-linked public file keeps its content", code == 1 and fh.read() == "public text" and not os.path.samefile(tracked, linked))

    def swapped(change):  # runs change() after the first path check, while the sweep is under way
        def post(payload):
            if not done:
                done.append(change())
            return osv_stub(payload)
        done = []
        return post
    late, moved = os.path.join(private, "late.json"), os.path.join(private, "sub")
    os.mkdir(moved)
    code, _ = run_cli(swapped(lambda: os.symlink(tracked, late)), "--repo", public, "--details-out", late)
    with open(tracked, encoding="utf-8") as fh:
        check("write: refuses a target swapped for a link", code == 2 and fh.read() == "public text")
    code, _ = run_cli(swapped(lambda: (os.rmdir(moved), os.symlink(public, moved))), "--repo", public, "--details-out", os.path.join(moved, "x.json"))
    check("write: refuses a folder swapped for a link", code == 2 and not os.path.exists(os.path.join(public, "x.json")))
    upper = os.path.join(tmp, "upper")
    os.makedirs(os.path.join(upper, "sub"))
    os.mkdir(os.path.join(public, "sub"))
    code, _ = run_cli(swapped(lambda: (os.rename(upper, upper + "-old"), os.symlink(public, upper))), "--repo", public,
                      "--details-out", os.path.join(upper, "sub", "x.json"))
    check("write: refuses a higher folder swapped for a link", code == 2 and not os.listdir(os.path.join(public, "sub")))
    pipe = os.path.join(private, "pipe.json")
    code, _ = run_cli(swapped(lambda: os.mkfifo(pipe)), "--repo", public, "--details-out", pipe)
    check("write: refuses a target that is not a plain file", code == 2 and stat.S_ISFIFO(os.lstat(pipe).st_mode))
    real, sweep.os.replace = sweep.os.replace, lambda *_a, **_k: int("x")
    code, _ = run_cli(osv_stub, "--repo", public, "--details-out", details)
    sweep.os.replace = real
    check("write: a failed write leaves no temporary file", code == 2 and not [n for n in os.listdir(private) if n.startswith(".d.json.")])
    check("network: redirects are not followed", sweep.NoRedirect().redirect_request(None, None, 302, "", {}, "https://x.test/") is None
          and any(isinstance(h, sweep.NoRedirect) for h in sweep.OPENER.handlers))
    with open(os.path.join(public, "base.json"), "w", encoding="utf-8") as fh:
        fh.write(raw)
    check("path: refuses a baseline kept in the public repo", run_cli(osv_stub, "--repo", public, "--baseline", os.path.join(public, "base.json"))[0] == 2)


def run():
    def no_network(*_args, **_kwargs):
        raise AssertionError("the self-check must stay offline")
    sweep.OPENER.open = no_network
    for test in (test_dependency, test_secret, test_campus, test_route):
        try:
            test()
        except Exception as error:  # noqa: BLE001
            check(f"{test.__name__} stopped: {type(error).__name__}", False)
    with tempfile.TemporaryDirectory() as tmp:
        try:
            test_cli(os.path.realpath(tmp))
        except Exception as error:  # noqa: BLE001
            check(f"test_cli stopped: {type(error).__name__}", False)
    for name in FAILED:
        print(f"沒通過：{name}")
    print("自我檢查沒通過" if FAILED else "自我檢查通過")
    return 1 if FAILED else 0
