#!/usr/bin/env bash

set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
GUARD="$ROOT/scripts/pre-push-security-guard.sh"
TMP="$(mktemp -d)"
zero_sha='0000000000000000000000000000000000000000'
trap 'rm -rf "$TMP"' EXIT

git -C "$TMP" init -q
git -C "$TMP" config user.name 'Guard Test'
git -C "$TMP" config user.email 'guard-test@example.invalid'
git -C "$TMP" remote add origin "$TMP/unused-remote"

echo safe > "$TMP/safe.txt"
git -C "$TMP" add safe.txt
git -C "$TMP" commit -qm 'test: safe base'
safe_sha="$(git -C "$TMP" rev-parse HEAD)"
git -C "$TMP" update-ref refs/remotes/origin/main "$safe_sha"

git -C "$TMP" checkout -qb safe-branch
echo more >> "$TMP/safe.txt"
git -C "$TMP" commit -qam 'test: safe change'
safe_head="$(git -C "$TMP" rev-parse HEAD)"
printf 'refs/heads/safe-branch %s refs/heads/safe-branch %s\n' "$safe_head" "$zero_sha" \
  | (cd "$TMP" && "$GUARD" origin) >/dev/null

mkdir -p "$TMP/.cursor/projects"
echo artifact > "$TMP/.cursor/projects/session.jsonl"
git -C "$TMP" add -f .cursor/projects/session.jsonl
git -C "$TMP" commit -qm 'test: forbidden history'
bad_head="$(git -C "$TMP" rev-parse HEAD)"

if printf 'refs/heads/bad %s refs/heads/bad %s\n' "$bad_head" "$zero_sha" \
  | (cd "$TMP" && "$GUARD" origin) >/dev/null 2>&1; then
  echo 'ERROR: guard allowed forbidden outgoing history' >&2
  exit 1
fi

if ! printf 'refs/heads/bad %s refs/heads/bad %s\n' "$zero_sha" "$bad_head" \
  | (cd "$TMP" && "$GUARD" origin) >/dev/null; then
  echo 'ERROR: guard blocked branch deletion' >&2
  exit 1
fi

# Live uploads can be staged with -f, deleted, or introduced only by a merge.
# None of the synthetic names may ever appear in the guard's diagnostics.
cd "$TMP"
cp "$ROOT/.gitignore" .
expect_block() {
  local message
  if message=$("$@" 2>&1); then
    echo 'ERROR: expected rejection' >&2
    exit 1
  fi
  if [[ "$message" == *private-sample* ]]; then
    echo 'ERROR: guard logged a file name' >&2
    exit 1
  fi
}

git checkout -qb runtime "$safe_head"
file=$'backend/storage/app/bug-reports/private-sample\n測試.png'
mkdir -p "$(dirname "$file")"
echo example > "$file"
git add -f -- "$file"
git commit -qm 'test: upload'
upload=$(git rev-parse HEAD)
git rm -q -- "$file"
git commit -qm 'test: remove upload'
clean=$(git rev-parse HEAD)
expect_block "$GUARD" origin <<<"refs/heads/runtime $clean refs/heads/runtime $safe_head"
expect_block "$GUARD" origin <<<"refs/heads/runtime $clean refs/heads/runtime $zero_sha"
expect_block "$GUARD" --range "$safe_sha" "$clean"
"$GUARD" --range "$upload" "$clean" >/dev/null
"$GUARD" --range "$safe_sha" "$safe_head" >/dev/null

for prefix in backend/storage/app/{private,public,chat-attachments,bug-reports} \
              storage/app/private {backend/,}public/{storage,uploads}; do
  path="$prefix/private-sample.jpg"
  git check-ignore --no-index -q -- "$path"
  mkdir -p "$prefix"
  echo fixture > "$path"
  git add -f -- "$path"
  git commit -qm 'test: ignored file'
  expect_block "$GUARD" --range HEAD~ HEAD
  git rm -q -- "$path"
  git commit -qm 'test: delete ignored file'
done

for path in private-sample.key private-sample.PEM .env.test .env.EXAMPLE secrets.yaml \
            cert.p12 id_rsa.old backend/bootstrap/cache/config.php .cursor/projects/file; do
  mkdir -p "$(dirname "$path")"
  echo fixture > "$path"
  git add -f -- "$path"
  git commit -qm 'test: restricted file'
  expect_block "$GUARD" --range HEAD~ HEAD
  expect_block "$GUARD" --range HEAD HEAD
  git rm -q -- "$path"
  git commit -qm 'test: delete file'
done

git checkout -qb sibling "$safe_sha"
mkdir -p backend/storage/application
echo placeholder > backend/storage/application/example
touch .env.example .env.monitor.example .env.production.example .env.docker
git add -f backend/storage/application/example .env.{example,monitor.example,production.example,docker}
git commit -qm 'test: safe sibling and templates'
"$GUARD" --range "$safe_sha" HEAD >/dev/null
git merge -q --no-commit --no-ff "$safe_head" 2>/dev/null
mkdir -p public/uploads
echo fixture > public/uploads/private-sample
git add -f public/uploads/private-sample
git commit -qm 'test: upload only in merge'
merge=$(git rev-parse HEAD)
expect_block "$GUARD" origin <<<"refs/heads/merge $merge refs/heads/merge $safe_head"
expect_block "$GUARD" --range "$safe_head" "$merge"

# An incomplete record or missing object must not cause silent success.
missing=1111111111111111111111111111111111111111
expect_block "$GUARD" origin <<<"refs/heads/a $safe_head refs/heads/a $zero_sha
refs/heads/b $bad_head refs/heads/b $zero_sha"
expect_block "$GUARD" origin <<<"refs/heads/a $safe_head refs/heads/a $missing"
expect_block "$GUARD" origin <<<"refs/heads/a $safe_head refs/heads/a"
expect_block "$GUARD" --range "$missing" "$safe_head"
expect_block "$GUARD" --range "$safe_sha" "$missing"
expect_block "$GUARD" --range "$safe_sha" "$safe_head:safe.txt"

# Git command failures and truncated shallow histories fail closed.
mkdir -p fake-bin
real_git=$(command -v git)
cat > fake-bin/git <<'EOF'
#!/usr/bin/env bash
if [ "$1" = "$fail_at" ]; then exit 17; fi
exec "$real_git" "$@"
EOF
chmod +x fake-bin/git
for subcommand in rev-list diff-tree ls-tree; do
  expect_block env PATH="$TMP/fake-bin:$PATH" fail_at="$subcommand" real_git="$real_git" \
    "$GUARD" --range "$safe_sha" "$safe_head"
done
git branch clean-shallow "$safe_head"
git clone -q --depth 1 --branch clean-shallow "file://$TMP" "$TMP/shallow"
(
  cd shallow
  expect_block "$GUARD" elsewhere <<<"refs/heads/new $safe_head refs/heads/new $zero_sha"
  "$GUARD" origin <<<"refs/heads/new $safe_head refs/heads/new $zero_sha" >/dev/null
)
git replace "$bad_head" "$safe_head"
expect_block "$GUARD" --range "$safe_sha" "$bad_head"
git replace -d "$bad_head" >/dev/null

# Verify installation outside the checkout and prove that a real push
# containing the deleted fixture cannot publish any ref to the local remote.
mkdir -p scripts
cp "$ROOT/scripts/install-git-hooks.sh" "$GUARD" scripts/
git init -q --bare "$TMP/unused-remote"
(cd "$TMP/unused-remote" && bash "$TMP/scripts/install-git-hooks.sh") >/dev/null
test -x "$TMP/.git/hooks/pre-push-security-guard"
git push -q origin "$safe_head:refs/heads/allowed"
if git push -q origin "$clean:refs/heads/blocked" >/dev/null 2>&1; then
  echo 'ERROR: installed hook accepted a restricted push' >&2
  exit 1
fi
test "$(git --git-dir="$TMP/unused-remote" for-each-ref --format='%(refname)')" = refs/heads/allowed

echo 'pre-push-security-guard test: OK'
