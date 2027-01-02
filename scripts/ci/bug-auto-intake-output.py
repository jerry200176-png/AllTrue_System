"""Small, closed transport contract for the report queue. Never print remote errors."""
import json
import os
import re
import sys
from datetime import datetime

FAMILIES = {'billing', 'attendance', 'calendar', 'learning-records', 'parent-portal', 'ui'}
SAFETY = {'money_change', 'access_change', 'other_person_data', 'disable_control', 'ai_instruction'}
SEVERITY = {'low', 'medium', 'high', 'critical'}
SKIP_REASONS = {'status_triaged', 'status_in_progress', 'status_resolved', 'status_closed'}


def require(ok):
    if not ok:
        raise ValueError


def unique_fields(pairs):
    result = dict(pairs)
    require(len(result) == len(pairs))
    return result


def reject(_):
    raise ValueError


def read(limit):
    raw = sys.stdin.buffer.read(limit + 1)
    require(0 < len(raw) <= limit)
    return json.loads(raw.decode('utf-8'), object_pairs_hook=unique_fields,
                      parse_constant=reject, parse_float=reject)


def identifier(value):
    require(type(value) is int and 0 < value <= 9007199254740991)
    return value


def timestamp(value):
    require(re.fullmatch(r'[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2}(?:Z|[+-](?:0[0-9]|1[0-4]):[0-5][0-9])', value))
    datetime.fromisoformat(value.replace('Z', '+00:00'))
    return value


def collect():
    batch = read(262144)
    require(type(batch) is dict and set(batch) <= {'candidates', 'reopened'})
    new, again = batch['candidates'], batch.get('reopened', [])
    require(type(new) is list and len(new) <= 50 and type(again) is list and len(again) <= 200)
    seen, logs, candidates, reopened = set(), set(), [], []
    for row in new:
        require(type(row) is dict and set(row) <= {'bug_id', 'campus_id', 'severity', 'created_at', 'family', 'safety_reasons'})
        bug = identifier(row['bug_id'])
        # Validate the source schema. Neither campus nor exact times belong on the tracker.
        require(type(row['campus_id']) is int and 0 <= row['campus_id'] <= 4294967295)
        require(type(row['severity']) is str and row['severity'].isascii())
        severity = row['severity'].lower()
        require(severity in SEVERITY and bug not in seen)
        if row.get('created_at') is not None:
            timestamp(row['created_at'])
        seen.add(bug)
        family = row.get('family')
        family = family.lower() if type(family) is str and family.isascii() else ''
        reasons = row.get('safety_reasons')
        if type(reasons) is not list or len(reasons) > len(SAFETY) or not all(
                type(code) is str and code in SAFETY for code in reasons):
            reasons = ['unscreened']
        candidates.append(dict(bug_id=bug, severity=severity,
                               family=family if family in FAMILIES else '', safety=reasons))
    for row in again:
        require(type(row) is dict and set(row) == {'bug_id', 'log_id', 'at'})
        bug, log = identifier(row['bug_id']), identifier(row['log_id'])
        require(bug not in seen and log not in logs)
        seen.add(bug)
        logs.add(log)
        timestamp(row['at'])
        reopened.append(dict(bug_id=bug, log_id=log))
    return {'json': candidates, 'count': len(candidates), 'reopened': reopened, 'reopened_count': len(reopened)}


def issue(url):
    repo = os.environ['GITHUB_REPOSITORY']
    require(re.fullmatch(r'[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+', repo))
    prefix = 'https://github.com/' + repo + '/issues/'
    require(url.startswith(prefix) and re.fullmatch('[1-9][0-9]{0,15}', url[len(prefix):]))
    identifier(int(url[len(prefix):]))
    return url


def acknowledge():
    rows = read(65536)
    require(type(rows) is list and 0 < len(rows) <= 50)
    require(str(len(rows)) == os.environ['EXPECTED_COUNT'])
    # Consolidated issues may own multiple distinct reports.
    bugs, calls = set(), []
    for row in rows:
        require(type(row) is dict and set(row) == {'bug_id', 'url'})
        bug, url = identifier(row['bug_id']), issue(row['url'])
        require(bug not in bugs)
        bugs.add(bug)
        calls.append(f'{bug} {url}')
    return calls


def receipt(bug, url):
    row = read(4096)
    require(type(row) is dict and str(identifier(row['bug_id'])) == bug)
    if 'skipped' in row:
        require(set(row) == {'bug_id', 'skipped'} and row['skipped'] in SKIP_REASONS)
        return
    require(issue(row['issue']) == url)
    if row['ack'] == 'posted':
        # The workflow can update before the server. Its old exact response always meant public.
        fields = {'bug_id', 'issue', 'ack', 'status'}
        require(row.get('status') == 'new' and (set(row) == fields or
                (set(row) == fields | {'visibility'} and row['visibility'] == 'public')))
    elif row['ack'] == 'recorded':
        require(set(row) == {'bug_id', 'issue', 'ack', 'status', 'visibility'}
                and row['status'] == 'new' and row['visibility'] == 'internal')
    else:
        require(set(row) == {'bug_id', 'issue', 'ack'} and row['ack'] == 'skipped')


def main(args):
    if args == ['collect']:
        output = collect()
        print('\n'.join(k + '=' + json.dumps(v, separators=(',', ':')) for k, v in output.items()))
    elif args == ['pairs']:
        print('\n'.join(acknowledge()))
    elif len(args) == 3 and args[0] == 'receipt':
        receipt(*args[1:])
    else:
        raise ValueError


if __name__ == '__main__':
    try:
        main(sys.argv[1:])
    except Exception:
        sys.exit('intake contract rejected')
