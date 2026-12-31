#!/usr/bin/env python3
"""每週資安掃描（唯讀）。用法、限制、結束碼：同資料夾的 README.md。

只用 Python 標準函式庫。讀的是 git 裡某一個提交的內容，不讀工作目錄、不執行專案程式，
唯一的網路連線是 api.osv.dev（只送套件名稱和版本）。
畫面上只印數字；位置明細只寫到 --details-out，而且不准寫進公開庫。
"""
import argparse
import collections
import hashlib
import json
import math
import os
import re
import secrets
import stat
import subprocess
import sys
import time
import urllib.request

OSV_URL = "https://api.osv.dev/v1/querybatch"  # the only host this script may contact
OSV_BATCH = 500
OK, REVIEW, BROKEN = 0, 1, 2
CHECKS = collections.OrderedDict([
    ("dependency", "套件已知漏洞公告"),
    ("secret", "疑似寫死的金鑰"),
    ("campus", "查詢旁邊沒看到校區條件"),
    ("route", "路由沒有登入或角色檢查"),
])
KIND_LABELS = {
    "advisory": "有公告的套件版本", "unpinned": "沒鎖版本、查不了的套件",
    "specific": "格式明確的金鑰", "generic": "像密碼的字串", "file": "不該進庫的檔名",
    "read": "讀取", "write": "寫入",
    "no_auth": "沒有登入檢查", "no_role": "有登入、沒有角色檢查", "direct_php": "不經路由的 PHP 入口",
}


class Result:
    """One check. `reasons` non-empty means the check did not finish, whatever was found."""

    def __init__(self):
        self.findings, self.reasons, self.stats = [], [], {}

    def add(self, check, kind, identity, **detail):
        fp = hashlib.sha256("\0".join([check, kind, *map(str, identity)]).encode()).hexdigest()[:16]
        self.findings.append({"fp": fp, "check": check, "kind": kind, **detail})

    def incomplete(self, reason):
        if reason not in self.reasons:
            self.reasons.append(reason)


class SafeError(Exception):
    """Carries a fixed message that is safe to print. Never put a path, a value or a server reply in it."""


# ── reading one commit ──────────────────────────────────────────────────────

def git(root, *args, data=None):
    run = subprocess.run(["git", "-C", root, *args], input=data, capture_output=True, check=False)
    if run.returncode != 0:
        raise SafeError("git 讀取失敗")
    return run.stdout


def load_tree(root, rev):
    """(sha, {path: bytes}) of every tracked file in the commit, so uncommitted edits cannot change the answer."""
    sha = git(root, "rev-parse", "--verify", rev + "^{commit}").decode().strip()
    entries = []
    for row in git(root, "ls-tree", "-r", "-z", "--full-tree", sha).split(b"\0"):
        if row:
            meta, path = row.split(b"\t", 1)
            mode, kind, oid = meta.split()[:3]
            if kind == b"blob" and mode != b"120000":
                entries.append((path.decode("utf-8", "surrogateescape"), oid))
    raw, pos, files = git(root, "cat-file", "--batch", data=b"\n".join(o for _, o in entries) + b"\n"), 0, {}
    for path, _ in entries:
        end = raw.index(b"\n", pos)
        size = int(raw[pos:end].split()[2])
        files[path] = raw[end + 1:end + 1 + size]
        pos = end + 2 + size
    return sha, files


def text_of(blob):
    return blob.decode("utf-8", "replace")


# ── check 1: dependency advisories ──────────────────────────────────────────

def read_lockfiles(files, res):
    """[(lockfile, ecosystem, name, version, runtime|dev)]"""
    out, seen = [], 0
    unsupported = {"yarn.lock", "pnpm-lock.yaml", "poetry.lock", "uv.lock", "pipfile.lock", "gemfile.lock",
                   "cargo.lock", "go.sum", "bun.lock", "bun.lockb", "npm-shrinkwrap.json"}
    for path, blob in sorted(files.items()):
        base = path.rsplit("/", 1)[-1].lower()
        if base in unsupported:
            res.incomplete("有本程式看不懂的套件鎖定檔")
        try:
            if base == "composer.lock":
                seen += 1
                lock = json.loads(blob)
                for section, scope in (("packages", "runtime"), ("packages-dev", "dev")):
                    for p in lock[section]:
                        out.append((path, "Packagist", p["name"].lower(), str(p["version"]).lstrip("vV"), scope))
            elif base == "package-lock.json":
                seen += 1
                lock = json.loads(blob)
                if "packages" not in lock:
                    raise KeyError("packages")
                for key, p in lock["packages"].items():
                    if "node_modules/" in key and not p.get("link"):
                        out.append((path, "npm", p.get("name") or key.rsplit("node_modules/", 1)[1], p["version"],
                                    "dev" if p.get("dev") or p.get("devOptional") else "runtime"))
            elif re.fullmatch(r"requirements[\w.-]*\.txt", base):
                seen += 1
                for line in text_of(blob).splitlines():
                    line = line.split(" #")[0].strip()
                    if not line or line.startswith("#"):
                        continue
                    m = re.match(r"([A-Za-z0-9._-]+)(?:\[[^\]]*\])?\s*==\s*([A-Za-z0-9.!+_-]+)", line)
                    if m:
                        out.append((path, "PyPI", m[1].lower(), m[2], "runtime"))
                    else:
                        name = re.match(r"[A-Za-z0-9._-]*", line)[0]
                        res.add("dependency", "unpinned", (path, name), file=path, package=name)
        except (ValueError, KeyError, TypeError, AttributeError):
            res.incomplete("有套件鎖定檔讀不懂")
    if seen == 0:
        res.incomplete("找不到任何套件鎖定檔")
    elif not out:
        res.incomplete("套件鎖定檔裡讀不到任何套件")
    return out


class NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, *_args, **_kwargs):
        return None  # a redirect becomes an error, so only the fixed host is ever contacted


OPENER = urllib.request.build_opener(NoRedirect)


def osv_post(payload):
    req = urllib.request.Request(OSV_URL, data=json.dumps(payload).encode(),
                                 headers={"Content-Type": "application/json", "User-Agent": "weekly-sweep"})
    for attempt in range(3):
        try:
            with OPENER.open(req, timeout=30) as reply:
                return json.loads(reply.read())
        except (OSError, ValueError):
            if attempt == 2:
                raise
            time.sleep(2 * (attempt + 1))


def check_dependency(files, post):
    res = Result()
    packages = read_lockfiles(files, res)
    wanted = sorted({p[1:4] for p in packages})
    hits, answered = collections.defaultdict(set), set()
    pending = [(w, None) for w in wanted]
    rounds = 0
    while pending and rounds < 200:
        rounds += 1
        batch, pending = pending[:OSV_BATCH], pending[OSV_BATCH:]
        queries = [{"package": {"ecosystem": eco, "name": name}, "version": ver, **({"page_token": tok} if tok else {})}
                   for (eco, name, ver), tok in batch]
        try:
            rows = post({"queries": queries})["results"]
            if not isinstance(rows, list) or len(rows) != len(batch):
                raise ValueError("size")
            for (key, _), row in zip(batch, rows):
                for vuln in row.get("vulns") or []:
                    hits[key].add(str(vuln["id"]))
                if row.get("next_page_token"):
                    pending.append((key, row["next_page_token"]))
                else:
                    answered.add(key)
        except Exception:  # noqa: BLE001  any failure is "not finished"; the reply is never echoed
            res.incomplete("漏洞資料庫查詢失敗或只回了一部分")
            break
    if len(answered) != len(wanted):
        res.incomplete("漏洞資料庫查詢失敗或只回了一部分")
    for lock, eco, name, ver, scope in sorted(set(packages)):
        for vid in sorted(hits.get((eco, name, ver), ())):
            res.add("dependency", "advisory", (lock, eco, name, ver, vid),
                    file=lock, package=name, version=ver, scope=scope, advisory=vid)
    res.stats = {"packages": len(wanted), "answered": len(answered)}
    return res


# ── check 2: hard-coded secrets ─────────────────────────────────────────────

# Literals are split so that no secret scanner, this one included, matches its own rules.
SECRET_RULES = [(name, re.compile(rx)) for name, rx in [
    ("private-key", "-----BEGIN " + r"[A-Z0-9 ]*PRIVATE KEY(?: BLOCK)?-----"),
    ("github-token", r"\b(?:gh[pousr]" + r"_[A-Za-z0-9]{30,}|github_" + r"pat_[A-Za-z0-9_]{30,})"),
    ("aws-key-id", r"\b(?:AK" + r"IA|AS" + r"IA)[0-9A-Z]{16}\b"),
    ("google-api-key", r"\bAI" + r"za[0-9A-Za-z_-]{35}"),
    ("anthropic-or-openai-key", r"\bsk-" + r"(?:ant-|proj-|svcacct-)?[A-Za-z0-9_-]{24,}"),
    ("slack-token", r"\bxox" + r"[abeprs]-[0-9A-Za-z-]{10,}|hooks\.slack\.com/" + r"services/T\w+/B\w+/\w+"),
    ("stripe-key", r"\b[sr]k_" + r"live_[0-9A-Za-z]{16,}"),
    ("telegram-bot-token", r"\b\d{8,10}:" + r"AA[A-Za-z0-9_-]{33}\b"),
    ("line-channel-token", r"(?<![A-Za-z0-9+/=])[A-Za-z0-9+/]{150,}=?/?[A-Za-z0-9+/]*1O/" + r"w1cDnyilFU="),
    ("laravel-app-key", r"base64:" + r"[A-Za-z0-9+/]{43}="),
    ("alltrue-triage-token", r"alltrue_" + r"triage_[A-Za-z0-9]{40}"),
    ("sentry-auth-token", r"\bsntr" + r"[yus]+_[A-Za-z0-9_=+/-]{30,}"),
    ("jwt", r"\bey" + r"J[A-Za-z0-9_-]{15,}\.ey" + r"J[A-Za-z0-9_-]{15,}\.[A-Za-z0-9_-]{20,}"),
    ("url-with-password", r"\b[a-z][a-z0-9+.-]{2,20}://[^\s:/@'\"<>{}$]{1,64}:" + r"[^\s:/@'\"<>{}$*]{6,}@[\w.-]+"),
]]
GENERIC_RULE = re.compile(
    r"(?i)[\w-]*(?:passw(?:or)?d|passwd|secret|token|api[_-]?key|access[_-]?key|private[_-]?key|psw)[\w-]*['\"]?\]?"
    r"\s*(?:=>|:=|=|:)\s*(?:(['\"])(?P<q>[^'\"\s]{12,})\1|(?P<bare>[A-Za-z0-9+/_=-]{16,})\s*$)", re.M)
PLACEHOLDER = re.compile(r"(?i)^synthetic-|^(?:nullable|required|sometimes)\b|example|changeme|placeholder|your[_-]|dummy|xxxx|\*\*\*|\.\.\.|[${}<>()]|::|->")
SECRET_FILE = re.compile(r"(?i)(?:^|/)(?:\.env(?:\.(?!.*example|.*sample|.*dist)[\w.-]+)?|id_(?:rsa|dsa|ecdsa|ed25519)"
                         r"|[^/]+\.(?:pem|key|p12|pfx|jks|keystore|ppk))$")


def looks_random(value):
    counts = collections.Counter(value)
    entropy = -sum(n / len(value) * math.log2(n / len(value)) for n in counts.values())
    return entropy >= 3.3 and bool(re.search(r"\d", value)) and bool(re.search(r"[A-Za-z]", value))


def check_secret(files):
    res, seen, binary = Result(), collections.Counter(), 0
    if not files:
        res.incomplete("這個提交裡讀不到任何檔案")

    def hit(kind, rule, path, line_no, line, value):
        # The fingerprint uses the line with the value cut out: a hash of a short secret could be guessed back.
        shape = hashlib.sha256(re.sub(r"\s+", " ", line.replace(value, "\0")).strip().encode("utf-8", "replace")).hexdigest()
        seen[(path, rule, shape)] += 1
        res.add("secret", kind, (path, rule, shape, seen[(path, rule, shape)]), file=path, line=line_no, pattern=rule)

    for path, blob in sorted(files.items()):
        if SECRET_FILE.search(path):
            res.add("secret", "file", (path,), file=path, line=0, pattern="file-name")
        if b"\0" in blob[:8192]:
            binary += 1
            continue
        text = text_of(blob)
        starts, taken = None, []
        for kind, rule, rx in [("specific", n, r) for n, r in SECRET_RULES] + [("generic", "generic-assignment", GENERIC_RULE)]:
            for m in rx.finditer(text):
                value = m[0] if kind == "specific" else (m["q"] or m["bare"])
                if kind == "generic" and (PLACEHOLDER.search(value) or not looks_random(value)
                                          or any(a < m.end() and m.start() < b for a, b in taken)):
                    continue
                taken.append(m.span())
                if starts is None:
                    starts = [0] + [i.end() for i in re.finditer("\n", text)]
                line_no = _line_at(starts, m.start())
                end = text.find("\n", m.start())
                hit(kind, rule, path, line_no, text[starts[line_no - 1]:end if end >= 0 else None], value)
    res.stats = {"files": len(files), "binary_skipped": binary}
    return res


def _line_at(starts, pos):
    lo, hi = 0, len(starts)
    while hi - lo > 1:
        mid = (lo + hi) // 2
        lo, hi = (mid, hi) if starts[mid] <= pos else (lo, mid)
    return lo + 1


# ── small PHP reader shared by checks 3 and 4 ───────────────────────────────

class Php:
    """`code`: comments and string contents blanked (safe to match brackets). `src`: only comments blanked. Same offsets."""
    LEX = re.compile(r"//[^\n]*|#(?!\[)[^\n]*|/\*.*?\*/|'(?:\\.|[^'\\])*'|\"(?:\\.|[^\"\\])*\""
                     r"|<<<[ \t]*(['\"]?)(\w+)\1\n.*?\n[ \t]*\2\b", re.S)
    PAIRS = {"(": ")", "[": "]", "{": "}"}

    def __init__(self, text):
        blank = lambda s: re.sub(r"[^\n]", " ", s)  # noqa: E731
        text = re.sub(r"^\s*<\?php\b", lambda m: blank(m[0]), text)
        self.src = self.LEX.sub(lambda m: blank(m[0]) if m[0][0] in "/#" else m[0], text)
        self.code = self.LEX.sub(lambda m: blank(m[0]) if m[0][0] in "/#<" else m[0][0] + blank(m[0][1:-1]) + m[0][-1], text)
        self.starts = [0] + [m.end() for m in re.finditer("\n", text)]

    def line(self, pos):
        return _line_at(self.starts, pos)

    def close(self, pos):
        """Offset just after the bracket that closes the one at pos."""
        depth = 0
        for i in range(pos, len(self.code)):
            if self.code[i] in "([{":
                depth += 1
            elif self.code[i] in ")]}":
                depth -= 1
                if depth == 0:
                    return i + 1
        return len(self.code)

    def expr_end(self, pos):
        """End of the statement or argument that contains pos."""
        depth = 0
        for i in range(pos, len(self.code)):
            c = self.code[i]
            if c in "([{":
                depth += 1
            elif c in ")]}":
                depth -= 1
                if depth < 0:
                    return i
            elif c == ";" and depth == 0:
                return i
        return len(self.code)

    def methods(self):
        """[(name, start, end)] of every named function."""
        out = []
        for m in re.finditer(r"\bfunction\s+&?(\w+)\s*\(", self.code):
            body = re.compile(r"[{;]").search(self.code, self.close(m.end() - 1))
            if body and body[0] == "{":
                out.append((m[1], m.start(), self.close(body.start())))
        return out


# ── check 3: queries on campus-scoped tables without a campus condition ─────

CAMPUS_COLUMN = re.compile(r"(?i)^(?:\w+_)?(?:campus|branch)_?ids?$")
CAMPUS_WORD = re.compile(r"(?i)campus|branch")
# Services: a method handles the campus if it filters, compares or calls something named after it (printing it does not count).
CAMPUS_GUARD = re.compile(r"(?i)auth_campus|\b\w*(?:campus|branch)\w*\s*\(|(?:where|on|in_array|join)\w*\([^;]{0,120}?(?:campus|branch)"
                          r"|(?:campus|branch)\w*\W{0,12}[!=]==?|[!=]==?[^;]{0,60}?(?:campus|branch)")
# Controllers: a campus taken from the request proves nothing, so the method must look at who is asking.
CALLER_GUARD = re.compile(r"(?i)auth_(?:campus|role|teacher)|\b\w*(?:allowed|access|authori[sz]e|in_?scope|(?:campus|branch)\w*(?:guard|scope)"
                          r"|scope\w*campus|resolve\w*campus|assert\w*(?:campus|branch)|campus\w*ids|writable|readable|canmanage)\w*\s*\(")
NOT_A_COLUMN = {"index", "unique", "primary", "foreign", "dropColumn", "dropIndex", "dropUnique", "dropForeign",
                "renameColumn", "after", "references", "on", "fullText", "spatialIndex", "dropConstrainedForeignId"}
WRITE_CALL = re.compile(r"(?:->|::)(?:update|insert|delete|forceDelete|upsert|increment|decrement|create|save|updateOrCreate"
                        r"|firstOrCreate|updateOrInsert|insertGetId|insertOrIgnore|insertUsing|forceCreate|destroy|truncate|touch)\w*\s*\(")


def model_tables(files):
    """{model class: (table, names of its own static methods, source)}"""
    out = {}
    for path, blob in files.items():
        m = re.fullmatch(r"backend/app/Models/(\w+)\.php", path)
        if m:
            php = Php(text_of(blob))
            named = re.search(r"\$table\s*=\s*['\"](\w+)['\"]", php.src)
            snake = re.sub(r"(?<!^)(?=[A-Z])", "_", m[1]).lower()
            plural = snake[:-1] + "ies" if re.search(r"[^aeiou]y$", snake) else snake + ("es" if re.search(r"(?:s|x|ch|sh)$", snake) else "s")
            out[m[1]] = (named[1] if named else plural,
                         set(re.findall(r"static\s+function\s+(\w+)", php.code)), text_of(blob))
    return out


def campus_tables(files, models, res):
    """(direct, indirect): tables with a campus column, and tables that point at one of those."""
    columns, links = collections.defaultdict(set), collections.defaultdict(set)
    migrations = [p for p in files if re.fullmatch(r"backend/database/migrations/[^/]+\.php", p)]
    for path in migrations:
        php = Php(text_of(files[path]))
        down = [(a, b) for name, a, b in php.methods() if name == "down"]
        consts = dict(re.findall(r"const\s+(?:string\s+)?(\w+)\s*=\s*['\"](\w+)['\"]", php.src))
        for m in re.finditer(r"Schema::(create|table)\(\s*(?:['\"](\w+)['\"]|(?:self|static)::(\w+)|(\$\w+))", php.src):
            if any(a <= m.start() < b for a, b in down):
                continue
            block = php.src[m.start():php.close(php.src.index("(", m.start()))]
            table = m[2] or consts.get(m[3] or "")
            if not table:
                if m[1] == "create" or any(CAMPUS_COLUMN.match(c) for c in re.findall(r"['\"](\w+)['\"]", block)):
                    res.incomplete("有資料表名稱從程式算出來，推不出是哪張表")
                continue
            for call, col in re.findall(r"->(\w+)\(\s*['\"](\w+)['\"]", block):
                if call not in NOT_A_COLUMN:
                    columns[table].add(col)
            for target in re.findall(r"(?:->on|constrained)\(\s*['\"](\w+)['\"]", block):
                links[table].add(target)
        for table, col in re.findall(r"ALTER TABLE\s+[`\"\\]*(\w+)[`\"\\]*\s+ADD (?:COLUMN )?(?:IF NOT EXISTS )?[`\"\\]*(\w+)", php.src):
            columns[table].add(col)
    for table, _, src in models.values():
        fillable = re.search(r"\$fillable\s*=\s*\[(.*?)\]", src, re.S)
        columns[table].update(re.findall(r"@property\S*\s+\S+\s+\$(\w+)", src))
        columns[table].update(re.findall(r"['\"](\w+)['\"]", fillable[1]) if fillable else ())
    direct = {t for t, cols in columns.items() if any(CAMPUS_COLUMN.match(c) for c in cols)}
    key = lambda name: re.sub(r"s$", "", name.replace("_", "").lower())  # noqa: E731
    scoped = set(direct)
    while True:
        names = {key(t) for t in scoped}
        more = {t for t, cols in columns.items() if t not in scoped
                and (links[t] & scoped or any(re.search(r"(?i)id$", c) and key(re.sub(r"(?i)_?id$", "", c)) in names for c in cols))}
        if not more:
            break
        scoped |= more
    if not migrations or not direct:
        res.incomplete("推不出哪些資料表屬於校區")
    return direct, scoped - direct


def check_campus(files):
    res = Result()
    models = model_tables(files)
    direct, indirect = campus_tables(files, models, res)
    scoped = direct | indirect
    by_model = {name: info for name, info in models.items() if info[0] in scoped}
    model_rx = re.compile(r"(?<![\w$>])(%s)::([a-z]\w*)\s*\(" % "|".join(sorted(map(re.escape, by_model), key=len, reverse=True))) if by_model else None
    lower = {t.lower(): t for t in scoped}
    queries = elsewhere = 0
    for path in sorted(files):
        if not re.match(r"backend/app/.+\.php$", path) or re.match(r"backend/app/(?:Console|Models)/", path):
            continue
        php = Php(text_of(files[path]))
        found = [(m.start(), m[1]) for m in re.finditer(r"(?:DB::|->)table\(\s*['\"](\w+)", php.src)]
        if model_rx:
            found += [(m.start(), by_model[m[1]][0]) for m in model_rx.finditer(php.code) if m[2] not in by_model[m[1]][1]]
        for m in re.finditer(r"DB::(?:select\w*|statement|update|insert|delete|affectingStatement)\s*\(", php.code):
            sql = php.src[m.start():php.close(m.end() - 1)]
            found += [(m.start(), t) for t in re.findall(r"(?i)\b(?:from|join|update|into)\s+[`\"]?(\w+)", sql)]
        if not found:
            continue
        methods = php.methods()
        bodies = collections.defaultdict(str)
        for name, a, b in methods:
            bodies[name] += php.src[a:b]
        guard = CALLER_GUARD if path.startswith("backend/app/Http/") else CAMPUS_GUARD
        calls = {n: set(re.findall(r"(?:\$this->|self::|static::)(\w+)\s*\(", body)) for n, body in bodies.items()}
        marked = {n for n, body in bodies.items() if guard.search(body)}
        while True:  # a method is covered by a helper it calls, however deep, inside the same class
            more = {n for n in bodies if n not in marked and calls[n] & marked}
            if not more:
                break
            marked |= more
        seen = collections.Counter()
        for pos, table in sorted(set(found)):
            table = lower.get(table.lower())
            if table is None:
                continue
            queries += 1
            method = max(((a, n) for n, a, b in methods if a <= pos < b), default=(0, ""))[1]
            statement = php.src[pos:php.expr_end(pos)]
            if guard is CAMPUS_GUARD and CAMPUS_WORD.search(statement):
                continue
            callers = [n for n in bodies if method in calls[n] and n != method]
            # Handled in this method, in a helper it calls, or in every caller inside the class: counted apart.
            if method in marked or (callers and all(c in marked for c in callers)):
                elsewhere += 1
                continue
            write = bool(WRITE_CALL.search(statement)) or bool(re.match(r"DB::(?:update|insert|delete)", statement))
            seen[(method, table, write)] += 1
            res.add("campus", "write" if write else "read", (path, method, table, write, seen[(method, table, write)]),
                    file=path, line=php.line(pos), method=method, table=table, scope="direct" if table in direct else "indirect")
    if queries == 0:
        res.incomplete("找不到任何校區資料表的查詢")
    res.stats = {"tables_direct": len(direct), "tables_indirect": len(indirect), "queries": queries, "campus_elsewhere": elsewhere}
    return res


# ── check 4: routes without an auth or role middleware ──────────────────────

# Class short names. A middleware that is not listed counts as "does not check", so a new one shows up instead of hiding.
ROLE_CHECKS = {"RequireRole", "RequireSuperAdmin", "Authorize"}
AUTH_CHECKS = ROLE_CHECKS | {"RequireAuthUser", "RequireCampus", "ApiKeyAuth", "PopMachineAuth", "AuthenticateTriageToken",
                             "McpGate", "Authenticate", "ValidateSignature"}
BUILT_IN = {"auth": "Authenticate", "can": "Authorize", "signed": "ValidateSignature"}
VERBS = {"get", "post", "put", "patch", "delete", "options", "any", "match", "view", "redirect", "permanentRedirect",
         "resource", "apiResource", "singleton", "apiSingleton", "fallback"}
PROVIDER = "backend/app/Providers/RouteServiceProvider.php"


class Routes:
    def __init__(self, files, res):
        self.files, self.res, self.php, self.done = files, res, {}, collections.defaultdict(set)
        self.routes = []
        kernel = text_of(files.get("backend/app/Http/Kernel.php", b""))
        self.alias = {**BUILT_IN, **{k: c.rsplit("\\", 1)[-1] for k, c in re.findall(r"'([\w.]+)'\s*=>\s*\\?([\w\\]+)::class", Php(kernel).src)}}

    def load(self, path):
        if path not in self.php:
            self.php[path] = Php(text_of(self.files[path]))
        return self.php[path]

    def names(self, text):
        """Middleware class short names in a piece of source: 'role:x', X::class, X::class.':y', 'App\\...\\X:y'."""
        if re.search(r"\$\w|\bfn\b|\bfunction\b|\.\.\.|config\(", text):
            self.res.incomplete("有路由的權限設定從程式算出來，讀不懂")
        out = [c.rsplit("\\", 1)[-1] for c in re.findall(r"([\w\\]+)::class", text)]
        for lit in re.findall(r"'([^']*)'|\"([^\"]*)\"", text):
            name = (lit[0] or lit[1]).split(":", 1)[0]
            if name:
                out.append(self.alias.get(name, name.rsplit("\\", 1)[-1]))
        return out

    @staticmethod
    def array_value(php, a, b, key):
        m = re.compile(r"['\"]%s['\"]\s*=>\s*" % key).search(php.src, a, b)
        if not m:
            return None
        if php.code[m.end()] == "[":
            return php.src[m.end():php.close(m.end())]
        stop = re.compile(r"[,\]]").search(php.code, m.end(), b)
        return php.src[m.end():stop.start() if stop else b]

    def chain(self, php, pos):
        """[(call, args start, args end)] of  X::a(..)->b(..)->c(..)  starting at pos."""
        calls, link = [], re.compile(r"\s*(?:\w+::|->)\s*(\w+)\s*\(")
        while True:
            m = link.match(php.code, pos)
            if not m:
                return calls
            pos = php.close(m.end() - 1)
            calls.append((m[1], m.end(), pos - 1))

    def walk(self, path, start, end, prefix, mw):
        php, pos = self.load(path), start
        while pos < end:
            m = re.compile(r"\S").search(php.code, pos, end)
            if not m:
                return
            pos, stop, depth = m.start(), None, 0
            for i in range(pos, end):  # next `;` or `{` that is not inside brackets
                c = php.code[i]
                if depth == 0 and c in ";{":
                    stop = i
                    break
                depth += (c in "([{") - (c in ")]}")
            if stop is None:
                stop = end
            head = php.code[pos:stop]
            if stop < end and php.code[stop] == "{":
                inner_end = php.close(stop)
                if re.search(r"\b(?:for|foreach|while)\b", head) and re.search(r"\b(?:Route|Mcp)::", php.code[stop:inner_end]):
                    self.res.incomplete("有路由是用迴圈產生的，讀不懂")
                self.walk(path, stop + 1, inner_end - 1, prefix, mw)
                pos = inner_end
                continue
            self.statement(path, php, pos, stop, prefix, mw)
            pos = stop + 1

    def statement(self, path, php, a, b, prefix, mw):
        src = php.src[a:b]
        inc = re.match(r"(?:require|include)(?:_once)?\s*\(?\s*__DIR__\s*\.\s*['\"]/([\w/.-]+)['\"]", src)
        if inc:
            return self.file(os.path.normpath(os.path.join(os.path.dirname(path), inc[1])), prefix, mw)
        if not re.match(r"\\?(?:[\w\\]+\\)?(?:Route|Mcp)::", src):
            if re.search(r"\b(?:Route|Mcp)::|\$router->|\b(?:require|include)(?:_once)?\b", php.code[a:b]):
                self.res.incomplete("有路由寫法讀不懂")
            return None
        a = php.code.index("::", a) - (5 if "Route::" in php.code[a:a + 60].split("(")[0] else 3)
        self.done[path].add(a)
        calls = self.chain(php, a)
        prefix, mw = list(prefix), list(mw)
        verb = group = None
        removed = []
        for name, x, y in calls:
            args = php.src[x:y]
            if name == "middleware":
                mw += self.names(args)
            elif name == "withoutMiddleware":
                removed += self.names(args)
            elif name == "prefix" and not verb:
                lit = re.match(r"\s*['\"]([^'\"]*)['\"]\s*$", args)
                prefix.append(lit[1] if lit else "{?}")
            elif name == "group":
                group = (x, y)
                if php.code[x:y].lstrip().startswith("["):
                    mw += self.names(self.array_value(php, x, y, "middleware") or "")
                    lit = re.match(r"['\"]([^'\"]*)", self.array_value(php, x, y, "prefix") or "")
                    prefix += [lit[1]] if lit else []
            elif name in VERBS and verb is None:
                verb = (name, x, y)
            elif name == "web" and php.code[a:a + 3] == "Mcp":
                verb = ("mcp", x, y)
        mw = [n for n in mw if n not in removed]
        if group:
            x, y = group
            target = re.search(r"base_path\(\s*['\"]([\w/.-]+)['\"]|__DIR__\s*\.\s*['\"]/([\w/.-]+)['\"]", php.src[x:y])
            body = re.compile(r"\bfunction\b[^{]*\{").search(php.code, x, y)
            if body:
                return self.walk(path, body.end(), php.close(body.end() - 1) - 1, prefix, mw)
            if target:
                return self.file("backend/" + target[1] if target[1] else os.path.normpath(os.path.join(os.path.dirname(path), target[2])), prefix, mw)
        if verb and not group:
            name, x, y = verb
            mw += self.names(self.array_value(php, x, y, "middleware") or "")
            literal = re.compile(r"\s*['\"]([^'\"]*)['\"]")
            at = php.close(php.code.index("[", x)) + 1 if name == "match" and "[" in php.code[x:y] else x
            uri = "{fallback}" if name == "fallback" else (literal.match(php.src, at, y) or [None, None])[1]
            if uri is not None:
                method = "+".join(re.findall(r"\w+", php.src[x:at])).upper() if name == "match" else name.upper()
                full = "/" + "/".join(p.strip("/") for p in [*prefix, uri] if p.strip("/"))
                self.routes.append((path, php.line(a), method, full, tuple(mw)))
                return None
        if not (calls and calls[0][0] in {"pattern", "model", "bind", "aliasMiddleware"}):
            self.res.incomplete("有路由寫法讀不懂")
        return None

    def file(self, path, prefix, mw):
        if path not in self.files:
            return self.res.incomplete("路由設定指到找不到的檔案")
        self.done.setdefault(path, set())
        return self.walk(path, 0, len(self.load(path).code), prefix, mw)


def check_route(files):
    res = Result()
    reader = Routes(files, res)
    if PROVIDER in files:
        php = reader.load(PROVIDER)
        for m in re.finditer(r"\bRoute::", php.code):
            reader.statement(PROVIDER, php, m.start(), php.expr_end(m.start()), [], [])
    else:
        res.incomplete("找不到路由的進入點")
    for path in sorted(files):  # every Route:: in routes/ must have been read, or the count cannot be trusted
        if re.match(r"backend/routes/.+\.php$", path):
            php = reader.load(path)
            if {m.start() for m in re.finditer(r"\b(?:Route|Mcp)::", php.code)} - reader.done.get(path, set()):
                res.incomplete("有路由寫法讀不懂")
    if not reader.routes:
        res.incomplete("讀不到任何路由")
    seen = collections.Counter()
    for path, line, method, uri, mw in reader.routes:
        kind = "no_auth" if not set(mw) & AUTH_CHECKS else "no_role" if not set(mw) & ROLE_CHECKS else None
        if kind:
            seen[(method, uri)] += 1
            res.add("route", kind, (method, uri, seen[(method, uri)]), file=path, line=line, route=f"{method} {uri}", middleware=sorted(set(mw)))
    for path in sorted(files):
        if re.match(r"backend/public/.+\.php$", path) and path != "backend/public/index.php":
            res.add("route", "direct_php", (path,), file=path, line=1)
    res.stats = {"routes": len(reader.routes)}
    return res


# ── where details may go ────────────────────────────────────────────────────

def _git_facts(folder):
    """(shared .git folder, normalized remotes) of the repo that contains folder, or (None, empty)."""
    def ask(*args):
        run = subprocess.run(["git", "-C", folder, *args], capture_output=True, text=True, check=False)
        return run.stdout.strip() if run.returncode == 0 else ""
    common = ask("rev-parse", "--git-common-dir")
    if not common:
        return None, set()
    urls = {re.sub(r"\.git$", "", u.split()[1].lower().rstrip("/")) for u in ask("config", "--get-regexp", r"^remote\..*\.url$").splitlines() if " " in u}
    return os.path.realpath(os.path.join(folder, common)), {"/".join(re.split(r"[/:]", u)[-2:]) for u in urls}


def refuse_public_path(target, roots):
    """The real path of target, or SafeError when it lands in the scanned repo, one of its worktrees or another clone."""
    real = os.path.realpath(target)
    folder = os.path.dirname(real)
    if not os.path.isdir(folder):
        raise SafeError("指定的明細位置不存在")
    common, urls = _git_facts(folder)
    for root in roots:
        base = os.path.realpath(root)
        root_common, root_urls = _git_facts(base)
        if os.path.commonpath([real, base]) == base or (common and common == root_common) or urls & root_urls:
            raise SafeError("拒絕：明細和基準檔不能放在公開庫裡，請指到私有庫")
    return real


def refuse_shared_file(path):
    """A baseline must be a plain file with one name: a second hard link could sit in the public repo."""
    info = os.lstat(path)
    if not stat.S_ISREG(info.st_mode) or info.st_nlink != 1:
        raise SafeError("拒絕：基準檔要是一般檔案，不能是連結")
    return path


def write_private(out, text, roots):
    """Write a new owner-only file and swap it in. An existing file is never opened, so a hard link to it keeps its content."""
    folder, name = os.path.split(out)
    where = os.open(folder, os.O_RDONLY | os.O_DIRECTORY | os.O_NOFOLLOW)
    temp = f".{name}.{secrets.token_hex(8)}"
    try:
        # The sweep takes a while: check again, and check the very folder that is now held open.
        if refuse_public_path(out, roots) != out or not os.path.samestat(os.fstat(where), os.stat(folder)):
            raise SafeError("拒絕：明細位置在掃描途中變了")
        if name in os.listdir(where) and not stat.S_ISREG(os.stat(name, dir_fd=where, follow_symlinks=False).st_mode):
            raise SafeError("拒絕：明細位置不是一般檔案")
        handle = os.open(temp, os.O_WRONLY | os.O_CREAT | os.O_EXCL | os.O_NOFOLLOW, 0o600, dir_fd=where)
        try:
            with os.fdopen(handle, "w", encoding="utf-8") as fh:
                fh.write(text)
            os.replace(temp, name, src_dir_fd=where, dst_dir_fd=where)
        except BaseException:
            os.unlink(temp, dir_fd=where)
            raise
    finally:
        os.close(where)


# ── command line ────────────────────────────────────────────────────────────

def run_checks(files, post):
    jobs = {"dependency": lambda: check_dependency(files, post), "secret": lambda: check_secret(files),
            "campus": lambda: check_campus(files), "route": lambda: check_route(files)}
    out = collections.OrderedDict()
    for name in CHECKS:
        try:
            out[name] = jobs[name]()
        except Exception as error:  # noqa: BLE001  the message could quote file content, so only the type is kept
            out[name] = Result()
            out[name].incomplete(f"檢查程式出錯（{type(error).__name__}）")
    return out


# What no check looks at. Printed every time, so a quiet report is not read as "all covered".
NOT_COVERED = (
    "線上網站的動態掃描（沒有連任何網站）",
    "主機、網路與雲端服務的設定",
    "git 舊歷史、圖片和壓縮檔裡的金鑰",
    "GitHub Actions、Docker 映像、作業系統套件的漏洞",
    "權限檢查寫錯、放在別的檔案，以及模型關聯查詢和背景指令",
)


def compare_lines(results, known):
    """Totals against the baseline, counting finished checks only."""
    if known is None:
        return ["跟上週比：沒有給基準檔，無法比較。"]
    done = [n for n, r in results.items() if not r.reasons]
    if not done:
        return ["跟上週比：沒有任何一項查完，無法比較。"]
    now = {f["fp"] for n in done for f in results[n].findings}
    before = {fp for fp, e in known.items() if e.get("check") in done}
    text = f"跟上週比：已解決 {len(before - now)}、還在 {len(now & before)}、新出現 {len(now - before)}"
    if len(done) < len(results):
        text += f"（{len(results) - len(done)} 項沒查完，沒有算在內）"
    return [text]


def not_covered_lines(results):
    lines = ["這次沒測什麼："]
    lines += [f"- {CHECKS[n]}：沒查完（{'；'.join(r.reasons)}），不能當成零" for n, r in results.items() if r.reasons]
    return lines + [f"- {item}" for item in NOT_COVERED]


def report(sha, results, known):
    """(text, exit code). `known` is {fingerprint: baseline entry} or None."""
    lines = [f"每週資安掃描（唯讀）　提交 {sha}",
             "以下是「待核」數量：程式認出來、還沒有人看過，不等於真的有漏洞。"]
    current = {f["fp"] for r in results.values() for f in r.findings}
    broken = [n for n, r in results.items() if r.reasons]
    new_total = 0
    for name, res in results.items():
        if res.reasons:
            lines.append(f"- {CHECKS[name]}：未完成，數量不算數（{'；'.join(res.reasons)}）")
            continue
        kinds = collections.Counter(f["kind"] for f in res.findings)
        text = f"- {CHECKS[name]}：完成，待核 {len(res.findings)}"
        if kinds:
            text += "（" + "、".join(f"{KIND_LABELS[k]} {n}" for k, n in sorted(kinds.items())) + "）"
        fresh = len(res.findings)
        if known is not None:
            fresh = sum(f["fp"] not in known for f in res.findings)
            gone = sum(e.get("check") == name and fp not in current for fp, e in known.items())
            text += f"；新的 {fresh}、上次就有 {len(res.findings) - fresh}、消失 {gone}"
        new_total += fresh
        lines.append(text)
    lines += compare_lines(results, known)
    lines += not_covered_lines(results)
    code = BROKEN if broken else REVIEW if new_total else OK
    lines.append({BROKEN: f"結論：未完成，{len(broken)} 項沒查完。不能當成沒問題。",
                  REVIEW: f"結論：查完了，有 {new_total} 筆要人看。",
                  OK: "結論：查完了，沒有新的待核項目。"}[code])
    return "\n".join(lines), code


def load_baseline(path):
    try:
        with open(path, encoding="utf-8") as handle:
            rows = json.load(handle)["findings"]
        return {row["fp"]: row for row in rows}
    except (OSError, ValueError, KeyError, TypeError):
        raise SafeError("基準檔讀不到或格式不對") from None


def main(argv=None, post=osv_post):
    here = os.path.dirname(os.path.abspath(__file__))
    ap = argparse.ArgumentParser(description="每週資安掃描（唯讀）。說明見同資料夾 README.md")
    ap.add_argument("--repo", default=os.path.dirname(os.path.dirname(here)), help="要掃的 git 工作目錄，預設是本庫")
    ap.add_argument("--rev", default="HEAD", help="要掃的提交，例如 origin/main")
    ap.add_argument("--baseline", help="上次的明細檔（在私有庫），用來分辨新的、上次就有、消失")
    ap.add_argument("--details-out", help="把位置明細寫到這裡；不准在公開庫裡")
    ap.add_argument("--selfcheck", action="store_true", help="用假資料離線檢查本程式")
    args = ap.parse_args(argv)
    if args.selfcheck:
        sys.path.insert(0, here)
        sys.dont_write_bytecode = True
        import selfcheck
        return selfcheck.run()
    try:
        roots = [args.repo, here]
        out = refuse_public_path(args.details_out, roots) if args.details_out else None
        known = load_baseline(refuse_shared_file(refuse_public_path(args.baseline, roots))) if args.baseline else None
        sha, files = load_tree(args.repo, args.rev)
        results = run_checks(files, post)
        text, code = report(sha, results, known)
        if out:
            rows = []
            for res in results.values():
                for f in res.findings:
                    old = (known or {}).get(f["fp"], {})
                    rows.append({**f, **{k: old[k] for k in ("verdict", "note") if k in old}})
            body = {"commit": sha, "complete": {n: not r.reasons for n, r in results.items()},
                    "stats": {n: r.stats for n, r in results.items()}}
            write_private(out, json.dumps(body, ensure_ascii=False)[:-1] + ', "findings": [\n'
                          + ",\n".join(json.dumps(r, ensure_ascii=False, separators=(",", ":")) for r in rows) + "\n]}\n", roots)
        print(text)
        return code
    except SafeError as error:
        print(f"未完成：{error}")
    except Exception as error:  # noqa: BLE001  never print the message: it may quote a path or a value
        print(f"未完成：程式出錯（{type(error).__name__}）")
    return BROKEN


if __name__ == "__main__":
    sys.exit(main())
