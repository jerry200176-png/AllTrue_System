#!/usr/bin/env bash

# Shared by the local pre-push hook and the existing CI path check. Inspect
# names only. Never include a file name or commit message in the diagnostics.
set -euo pipefail
export LC_ALL=C GIT_NO_REPLACE_OBJECTS=1
shopt -s nocasematch

is_forbidden_path() {
  case "$1" in
    .cursor/projects/* | TelegramWebHook/* | 'AllTrue (3).sql' | \
    backups/*.sql | backups/*.sql.gz | backend/storage/backups/* | \
    backend/bootstrap/cache/config.php | docs/AllTrue_backup.sql | \
    scripts/raspberry-pi/nppBackup/* | \
    backend/storage/app | backend/storage/app/* | storage/app | storage/app/* | \
    backend/public/uploads | backend/public/uploads/* | public/uploads | public/uploads/* | \
    backend/public/storage | backend/public/storage/* | public/storage | public/storage/*)
      return 0 ;;
  esac
  local name="${1##*/}"
  # Keep the existing template allowlist exact, even on a case-folding disk.
  if [ "$name" = .env.example ] || [ "$name" = .env.monitor.example ] ||
     [ "$name" = .env.docker ] || [ "$name" = .env.production.example ]; then
    return 1
  fi
  case "$name" in
    .env | .env.* | *.pem | *.key | id_rsa* | secret.yaml | secret.yml | \
    secrets.yaml | secrets.yml | *.p12 | *.pfx)
      return 0 ;;
  esac
  return 1
}

check_paths() {
  local path
  while IFS= read -r -d '' path; do
    if is_forbidden_path "$path"; then return 1; fi
  done
}

check_tree() {
  local entry path
  git ls-tree -rz --full-tree "$1" |
    while IFS= read -r -d '' entry; do
      path="${entry#*$'\t'}"
      # The existing public disk link is a symlink, never a file or an upload.
      if [[ "$entry" == '120000 '* && "$path" == backend/public/storage ]]; then continue; fi
      if is_forbidden_path "$path"; then return 1; fi
    done
}

check_history() {
  local head="$1" commits shallow
  shift
  commits=$(git rev-list "$head" "$@" </dev/null) || return 1
  # A missing parent outside the outgoing range is fine. Within it, fail closed.
  shallow=$(git rev-parse --git-path shallow) || return 1
  if [[ -s "$shallow" ]]; then
    if grep -Fxf "$shallow" <<<"$commits" >/dev/null; then return 1
    elif [[ $? != 1 ]]; then return 1; fi
  fi
  if [[ -n "$commits" ]]; then
    # One diff-tree for all commits. Compare merges to every parent, treat
    # moves as delete+add and allow cleanup of an already published artifact.
    git diff-tree --stdin --root -r -m --no-commit-id --no-renames \
      --diff-filter=ACMRT --name-only -z <<<"$commits" | check_paths || return 1
  fi
  check_tree "$head"
}

check_range() {
  local base head
  base=$(git rev-parse --verify --end-of-options "$1^{commit}") || return 1
  head=$(git rev-parse --verify --end-of-options "$2^{commit}") || return 1
  check_history "$head" --not "$base"
}

check_push() {
  local remote="$1" local_ref local_sha remote_ref remote_sha extra head
  local oid='^[0-9a-f]{40}([0-9a-f]{24})?$'
  while read -r local_ref local_sha remote_ref remote_sha extra; do
    [[ -n "$local_ref" && -n "$remote_ref" && -z "$extra" &&
       "$local_sha" =~ $oid && "$remote_sha" =~ $oid ]] || return 1
    [[ "$local_sha" != *[!0]* ]] && continue
    if [[ "$remote_sha" != *[!0]* ]]; then
      head=$(git rev-parse --verify --end-of-options "$local_sha^{commit}") || return 1
      check_history "$head" --not "--remotes=$remote" || return 1
    else
      check_range "$remote_sha" "$local_sha" || return 1
    fi
  done
}

block_push() {
  echo 'Blocked: restricted path or incomplete Git history. Check the range locally.' >&2
  echo 'Use a clean branch from current origin/main and publish only safe commits.' >&2
  exit 1
}

if [[ "${1:-}" == --range ]]; then
  if [[ $# != 3 ]] || ! check_range "$2" "$3" 2>/dev/null; then block_push; fi
else
  check_push "${1:-origin}" 2>/dev/null || block_push
fi

echo "pre-push-security-guard: OK"
