#!/usr/bin/env bash
# Read-only local evidence. The caller accepts only a fixed status, never raw output.
# Local freshness is not evidence that the independent copy can be restored.
set -euo pipefail
export TZ=Asia/Taipei LC_ALL=C
root=${HOME:?}
[[ "$root" == /* && "$root" != / ]] || exit 1
now=$(date +%s)
today=$(date +%F)
warning=0
exec 2>/dev/null

fresh_file() {
  local stamp age
  [[ -s "$1" && -f "$1" && ! -L "$1" ]] || return 1
  stamp=$(stat -c %Y -- "$1") || return 1
  [[ "$stamp" =~ ^[0-9]+$ ]] || return 1
  age=$((now - stamp))
  ((age >= -120 && age <= $2))
}

used=$(df -P / | awk 'NR==2 {sub(/%$/, "", $5); print $5}')
[[ "$used" =~ ^[0-9]{1,3}$ ]] && ((10#$used <= 95)) || exit 1
if ((10#$used > 85)); then warning=1; fi

dir="$root/backups/sixhour"
[[ -d "$dir" && ! -L "$dir" && -r "$dir" && -x "$dir" ]] || exit 1
shopt -s nullglob
files=("$dir"/alltrue_6h_*.sql.gz)
(( ${#files[@]} > 0 )) || exit 1
latest=${files[-1]}
[[ -f "$latest" && -s "$latest" && ! -L "$latest" ]] || exit 1
[[ "${latest##*/}" =~ ^alltrue_6h_([0-9]{4}-[0-9]{2}-[0-9]{2})_([0-9]{2})([0-9]{2})\.sql\.gz$ ]] || exit 1
timestamp=$(date -d "${BASH_REMATCH[1]} ${BASH_REMATCH[2]}:${BASH_REMATCH[3]}" +%s)
check_age() {
  local age=$((now - timestamp))
  ((age >= -120 && age <= 21600)) || exit 1
  if ((age >= 18000)); then warning=1; fi
}
check_age
verified_file=$(stat -c '%d:%i:%s:%y:%z' -- "$latest")
timeout 90 bash "$root/scripts/verify-db-backup.sh" "$latest" >/dev/null

fresh_file "$root/logs/schedule.log" 600
fresh_file "$root/backend/storage/logs/scheduler-evidence/$today.jsonl" 129600
cd "$root/backend"
# Same read-only diagnostics under the current identity. Never enumerate names into logs.
for base in storage/framework/cache storage/app; do
  if [[ -L "$base" || ! -d "$base" || ! -w "$base" || ! -x "$base" ]]; then warning=1; fi
done
for tree in storage/app/{,public/}{bug-reports,chat-attachments} storage/framework/cache/data; do
  [[ -e "$tree" || -L "$tree" ]] || continue
  if [[ -L "$tree" || -L "$(dirname "$tree")" || ! -d "$tree" ]]; then warning=1; continue; fi
  if ! trouble=$(timeout 10 find -P "$tree" -xdev -maxdepth 2 \
      \( -type l -o \( -type d \( ! -readable -o ! -writable -o ! -executable \) \) \) \
      -printf x -quit) || [[ -n "$trouble" ]]; then warning=1; fi
done
# The scheduled command returns nonzero on execution failures. Also reject damaged or
# stale summaries even when a wrapper incorrectly returns a successful exit status.
result=$(timeout 90 /usr/bin/php8.2 artisan scheduler:evidence-summary --date="$today" |
  python3 -c '
import json, sys
from datetime import datetime, timedelta
raw = sys.stdin.buffer.read(2097153)
if len(raw) > 2097152:
    raise SystemExit(1)
def unique_object(items):
    result = {}
    for key, value in items:
        if key in result:
            raise ValueError("duplicate field")
        result[key] = value
    return result

def invalid_constant(_):
    raise ValueError("non-JSON number")

e = json.loads(raw, object_pairs_hook=unique_object, parse_constant=invalid_constant)
c = e["critical_jobs"]
jobs = e["jobs"]
if (e["date"] != sys.argv[1] or e["timezone"] != "Asia/Taipei" or
        e["execution_healthy"] is not True or e["healthy"] is not True or
        not isinstance(jobs, dict) or not jobs or
        any(type(c[k]) is not int or c[k] < 0 for k in
            ("expected","executed","succeeded","succeeded_with_zero_work")) or
        any(type(c[k]) is not int or c[k] != 0 for k in ("partial","failed","stale","no_run","unknown")) or
        c["expected"] != len(jobs) or c["executed"] != c["expected"] or
        c["succeeded"] + c["succeeded_with_zero_work"] != c["expected"]):
    raise SystemExit(1)

def local_stamp(text):
    moment = datetime.fromisoformat(text)
    if moment.utcoffset() != timedelta(hours=8) or moment.date().isoformat() != sys.argv[1]:
        raise ValueError("timestamp outside the health day")
    return moment.timestamp()

observed = local_stamp(e["observed_at"])
if not int(sys.argv[2]) - 120 <= observed <= int(sys.argv[2]) + 300:
    raise SystemExit(1)
totals = {"succeeded": 0, "succeeded_with_zero_work": 0}
skipped = False
for key, row in jobs.items():
    state = row["status"]
    if (row["job_key"] != key or row["run_status"] != state or
            type(row["executions"]) is not int or row["executions"] != 1 or
            row["zero_work"] is not (state == "succeeded_with_zero_work") or
            row["latest_execution"] != row["evidence_timestamp"] or
            local_stamp(row["evidence_timestamp"]) > observed + 120):
        raise SystemExit(1)
    # SchedulerEvidence counts a recorded policy skip in succeeded, never as work.
    if state == "skipped_by_policy":
        skipped = True
        state = "succeeded"
    totals[state] += 1
if any(c[state] != count for state, count in totals.items()):
    raise SystemExit(1)

baseline = e["reconciliation_baseline"]["status"]
if baseline not in ("green","amber","red"):
    raise SystemExit(1)
print("OK" if baseline == "green" and not skipped else "WARN")
' "$today" "$now")
case "$result" in
  WARN) warning=1 ;;
  OK) ;;
  *) exit 1 ;;
esac
start=$now
now=$(date +%s)
((now >= start)) || exit 1
[[ "$(date +%F)" == "$today" ]] || exit 1
check_age
fresh_file "$root/logs/schedule.log" 600
fresh_file "$root/backend/storage/logs/scheduler-evidence/$today.jsonl" 129600
[[ -f "$latest" && -s "$latest" && ! -L "$latest" ]] || exit 1
[[ "$(stat -c '%d:%i:%s:%y:%z' -- "$latest")" == "$verified_file" ]] || exit 1
if ((warning)); then echo WARN; else echo OK; fi
