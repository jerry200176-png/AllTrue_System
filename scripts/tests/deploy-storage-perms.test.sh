#!/usr/bin/env bash
# deploy.yml [2b/7] must keep the historical 775 for writable Laravel dirs but
# never widen storage/app/private (POP machine key, reviewed financial manifest).
# Runs scripts/deploy-storage-perms.sh (called by deploy.yml) on a synthetic tree.
set -euo pipefail
ROOT="$(cd "$(dirname "$0")/../.." && pwd)"
DEPLOY="$ROOT/.github/workflows/deploy.yml"
fail() { echo "FAIL: $*" >&2; exit 1; }

# #4137 moves the remote deploy block into scripts/production-deploy/; check both.
for src in "$DEPLOY" "$ROOT/scripts/production-deploy/pi-remote-deploy.sh"; do
  [ -f "$src" ] || continue
  if grep -qE 'chmod -R [0-7]+ [^#]*storage' "$src"; then
    fail "$src still runs a recursive chmod over storage (would widen storage/app/private)"
  fi
done

grep -qF 'bash /home/admin/scripts/deploy-storage-perms.sh || abort_deploy' "$DEPLOY" \
  "$ROOT/scripts/production-deploy/pi-remote-deploy.sh" \
  || fail "deploy.yml [2b/7] must call scripts/deploy-storage-perms.sh and abort the deploy on failure"

WORK="$(mktemp -d)"
trap 'rm -rf "$WORK"' EXIT
APP="$WORK/backend"
mkdir -p "$APP"/storage/{logs,framework/cache,app/public,app/private/pop} "$APP"/bootstrap/cache
touch "$APP"/storage/logs/laravel.log "$APP"/bootstrap/cache/packages.php
chmod 755 "$APP"/storage/logs; chmod 644 "$APP"/storage/logs/laravel.log
P="$APP/storage/app/private"
chmod 750 "$P"; chmod 750 "$P/pop"
printf 'pop_machine_x\n' > "$P/pop-machine.key"; chmod 775 "$P/pop-machine.key"   # drift from old deploys
printf '{}' > "$P/pop/reviewed-financial-cases.json"; chmod 640 "$P/pop/reviewed-financial-cases.json"
printf '{}' > "$P/pop/legacy.json"; chmod 775 "$P/pop/legacy.json"

# Storage writers set these modes for the web worker and background jobs.
# Keep the real disk layout and both the old and new attachment roots.
trees=(bug-reports chat-attachments public/bug-reports public/chat-attachments .legacy-attachment-migration)
for tree in "${trees[@]}"; do
  root="$APP/storage/app/$tree"
  mkdir -p "$root/10/sub"
  printf 'fixture' > "$root/10/sub/sample"
  chmod 2770 "$root"
  chmod 771 "$root/10"
  chmod 750 "$root/10/sub"
  chmod 640 "$root/10/sub/sample"
done
# An entry outside the two attachment trees keeps the regular writable
# directory behavior, even if its name begins with a protected prefix.
mkdir "$APP/storage/app/bug-reports-archive"
chmod 750 "$APP/storage/app/bug-reports-archive"
# A second name outside the protected tree still refers to the same inode.
ln "$APP/storage/app/chat-attachments/10/sub/sample" "$APP/storage/logs/copy-name"
mkdir "$APP/storage/app/public/avatars"
chmod 755 "$APP/storage/app/public/avatars"

ACL=0
if command -v setfacl >/dev/null && setfacl -m u:nobody:r-- "$P/pop/reviewed-financial-cases.json" 2>/dev/null; then
  setfacl -m u:nobody:r--,m::r-- "$APP/storage/app/bug-reports/10/sub/sample"
  ACL=1
fi

run_step() { bash "$ROOT/scripts/deploy-storage-perms.sh" "$APP" >/dev/null; }
mode() { stat -c '%a' "$1"; }
expect() { [ "$(mode "$1")" = "$2" ] || fail "$1 mode $(mode "$1") != $2"; }

for pass in 1 2; do   # second pass proves idempotence
  run_step
  for tree in "${trees[@]}"; do
    root="$APP/storage/app/$tree"
    expect "$root" 2770
    expect "$root/10" 771
    expect "$root/10/sub" 750
    expect "$root/10/sub/sample" 640
  done
  expect "$APP/storage/logs/copy-name" 640
  expect "$APP/storage/app/public/avatars" 775
  expect "$APP/storage/app/bug-reports-archive" 775
  expect "$APP/storage/logs" 775
  expect "$APP/storage/logs/laravel.log" 775
  expect "$APP/bootstrap/cache/packages.php" 775
  expect "$P" 750
  expect "$P/pop" 750
  expect "$P/pop-machine.key" 600
  expect "$P/pop/reviewed-financial-cases.json" 640
  expect "$P/pop/legacy.json" 770
  if [ "$ACL" = 1 ]; then
    getfacl -cp "$APP/storage/app/bug-reports/10/sub/sample" | grep -qx 'mask::r--' \
      || fail "attachment ACL mask changed (pass $pass)"
    getfacl -cp "$P/pop/reviewed-financial-cases.json" | grep -qx 'user:nobody:r--' \
      || fail "named-user ACL lost (pass $pass)"
    getfacl -cp "$P/pop/reviewed-financial-cases.json" | grep -qx 'mask::r--' \
      || fail "ACL mask widened (pass $pass)"
  fi
done
# A private file the deploy user cannot fix (simulated EPERM via a chmod shim)
# must fail the step with exit 3 instead of being reported as hardened.
SHIM="$WORK/shim"; mkdir -p "$SHIM"
cat >"$SHIM/chmod" <<'SH'
#!/usr/bin/env bash
for a in "$@"; do case "$a" in *foreign*) echo "chmod: Operation not permitted" >&2; exit 1;; esac; done
exec /bin/chmod "$@"
SH
/bin/chmod +x "$SHIM/chmod"
printf 'x' > "$P/foreign.json"; chmod 644 "$P/foreign.json"
set +e
PATH="$SHIM:$PATH" bash "$ROOT/scripts/deploy-storage-perms.sh" "$APP" >"$WORK/out" 2>&1
rc=$?
set -e
[ "$rc" = 3 ] || fail "unfixable world-readable private file must exit 3 (got $rc)"
grep -q 'world-accessible' "$WORK/out" || fail "missing ::error:: for unfixable private file"
rm -f "$P/foreign.json"

# Symlinks are never followed: a link under storage must not widen its target.
OUTSIDE="$WORK/outside-target"; printf 'x' >"$OUTSIDE"; chmod 600 "$OUTSIDE"
ln -s "$OUTSIDE" "$APP/storage/logs/link-out"
bash "$ROOT/scripts/deploy-storage-perms.sh" "$APP" >/dev/null || fail "symlink tree must exit 0"
[ "$(stat -c '%a' "$OUTSIDE")" = 600 ] || fail "symlink target widened to $(stat -c '%a' "$OUTSIDE")"
rm -f "$APP/storage/logs/link-out"

# A symlinked machine key is refused rather than followed.
mv "$P/pop-machine.key" "$WORK/real.key"; ln -s "$WORK/real.key" "$P/pop-machine.key"; chmod 644 "$WORK/real.key"
set +e; bash "$ROOT/scripts/deploy-storage-perms.sh" "$APP" >"$WORK/out" 2>&1; rc=$?; set -e
[ "$rc" = 3 ] || fail "symlinked key must exit 3 (got $rc)"
[ "$(stat -c '%a' "$WORK/real.key")" = 644 ] || fail "symlinked key target was modified"
rm -f "$P/pop-machine.key"; mv "$WORK/real.key" "$P/pop-machine.key"; chmod 600 "$P/pop-machine.key"

# A symlinked private root or private subdirectory is refused: find would not
# descend into it, so its files would never be checked.
mv "$P" "$WORK/private-real"; ln -s "$WORK/private-real" "$P"
chmod 644 "$WORK/private-real/pop/reviewed-financial-cases.json"
set +e; bash "$ROOT/scripts/deploy-storage-perms.sh" "$APP" >"$WORK/out" 2>&1; rc=$?; set -e
[ "$rc" = 3 ] || fail "symlinked private root must exit 3 (got $rc)"
grep -q 'is a symlink' "$WORK/out" || fail "missing ::error:: for symlinked private root"
rm -f "$P"; mv "$WORK/private-real" "$P"; chmod 640 "$P/pop/reviewed-financial-cases.json"
mv "$P/pop" "$WORK/pop-real"; ln -s "$WORK/pop-real" "$P/pop"
set +e; bash "$ROOT/scripts/deploy-storage-perms.sh" "$APP" >"$WORK/out" 2>&1; rc=$?; set -e
[ "$rc" = 3 ] || fail "symlinked private subdirectory must exit 3 (got $rc)"
grep -q 'contains a symlink' "$WORK/out" || fail "missing ::error:: for symlinked private subdirectory"
rm -f "$P/pop"; mv "$WORK/pop-real" "$P/pop"

# Any other symlink is refused without classifying its target (classifying can
# fail silently when the target path is not searchable): dangling link here.
ln -s "$WORK/does-not-exist/dir" "$P/unclassifiable"
set +e; bash "$ROOT/scripts/deploy-storage-perms.sh" "$APP" >"$WORK/out" 2>&1; rc=$?; set -e
[ "$rc" = 3 ] || fail "unclassifiable private symlink must exit 3 (got $rc)"
rm -f "$P/unclassifiable"

# World-writable private directories are tightened.
mkdir -p "$P/drop"; chmod 777 "$P/drop"
bash "$ROOT/scripts/deploy-storage-perms.sh" "$APP" >/dev/null || fail "o+w dir must be fixable"
[ "$(stat -c '%a' "$P/drop")" = 775 ] || fail "private dir kept world-write ($(stat -c '%a' "$P/drop"))"

# A world-writable directory the deploy user cannot fix fails the step.
mkdir -p "$P/foreign-dir"; chmod 777 "$P/foreign-dir"
set +e
PATH="$SHIM:$PATH" bash "$ROOT/scripts/deploy-storage-perms.sh" "$APP" >"$WORK/out" 2>&1; rc=$?
set -e
[ "$rc" = 3 ] || fail "unfixable world-writable private dir must exit 3 (got $rc)"
chmod 755 "$P/foreign-dir"

# A scan that cannot finish (unreadable subdirectory) fails instead of passing.
mkdir -p "$P/sealed"; printf 'x' >"$P/sealed/m.json"
if [ "$(id -u)" = 0 ]; then
  # root reads everything; simulate the scan failure with a find shim.
  cat >"$SHIM/find" <<'SH'
#!/usr/bin/env bash
for a in "$@"; do [ "$a" = -quit ] && { echo "find: Permission denied" >&2; exit 1; }; done
exec /usr/bin/find "$@"
SH
  /bin/chmod +x "$SHIM/find"
else
  chmod 311 "$P/sealed"
fi
set +e
PATH="$SHIM:$PATH" bash "$ROOT/scripts/deploy-storage-perms.sh" "$APP" >"$WORK/out" 2>&1; rc=$?
set -e
chmod 755 "$P/sealed"; rm -f "$SHIM/find"
[ "$rc" = 3 ] || fail "incomplete private scan must exit 3 (got $rc)"
grep -q 'could not be fully scanned' "$WORK/out" || fail "missing ::error:: for incomplete scan"
rm -rf "$P/sealed" "$P/drop" "$P/foreign-dir"

bash "$ROOT/scripts/deploy-storage-perms.sh" "$APP" >/dev/null || fail "clean tree must exit 0"

echo "deploy storage perms: ok (acl_checked=$ACL)"
