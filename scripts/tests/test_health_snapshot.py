"""Offline tests. Use generated files, a fixed clock, and no network or live services."""
import copy
import gzip
import json
import os
from pathlib import Path
import shutil
import subprocess
import tempfile
import unittest
from datetime import datetime, timedelta, timezone

ROOT = Path(__file__).resolve().parents[2]
CHECK = ROOT / 'scripts/pi-health-snapshot.sh'
WORKFLOW = ROOT / '.github/workflows/pi-health.yml'
CANARY = 'SYNTHETIC_DO_NOT_LOG'
NOW = datetime(2026,12,21,9,0,0,tzinfo=timezone(timedelta(hours=8)))
STAMP = int(NOW.timestamp())
GOOD = b'CREATE TABLE synthetic(id INTEGER);\n-- Dump completed on 2026-12-21  7:00:00\n'


def stub(path, code):
    path.write_text('#!/bin/bash\nset -eu\n' + code + '\n')
    path.chmod(0o700)


class Snapshot(unittest.TestCase):
    def setUp(self):
        tmp = tempfile.TemporaryDirectory()
        self.addCleanup(tmp.cleanup)
        self.home = Path(tmp.name)
        self.bin = self.home / 'bin'
        self.backups = self.home / 'backups/sixhour'
        self.log = self.home / 'logs/schedule.log'
        self.ledger = self.home / 'backend/storage/logs/scheduler-evidence/2026-12-21.jsonl'
        for d in (self.bin, self.home/'scripts',self.backups,self.ledger.parent,self.log.parent):
            d.mkdir(parents=True)
        for directory in ('app','framework/cache'):
            (self.home/'backend'/'storage'/directory).mkdir(parents=True)
        shutil.copyfile(ROOT/'scripts/verify-db-backup.sh',self.home/'scripts/verify-db-backup.sh')
        self.path = self.archive()
        self.log.write_text(CANARY)
        self.ledger.write_text(CANARY)
        self.age(self.log, 58)
        self.age(self.ledger, 7200)
        self.payload = {
            'date':'2026-12-21', 'timezone':'Asia/Taipei', 'execution_healthy':True,
            'critical_jobs':dict(expected=2, executed=2, succeeded=1, succeeded_with_zero_work=1,
                                 partial=0, failed=0, stale=0, no_run=0, unknown=0),
            'jobs':{'example':{'status':'succeeded'},'noop':{'status':'succeeded_with_zero_work'}},
            'reconciliation_baseline':{'status':'green'},'extra':CANARY,
        }
        self.payload.update(healthy=True,observed_at=NOW.isoformat())
        for key, row in self.payload['jobs'].items():
            stamp=(NOW-timedelta(hours=1)).isoformat()
            row.update(run_status=row['status'], job_key=key, executions=1,
                       zero_work=(key=='noop'), latest_execution=stamp, evidence_timestamp=stamp)
        self.env={'PATH':str(self.bin)+':/usr/bin:/bin','HOME':str(self.home),'PRIVATE':CANARY}
        stub(self.bin/'df',"""printf 'filesystem test\\nnone 0 0 0 %s%% /\\n' "${USED:-50}" """)
        stub(self.bin/'date','''case "$1" in
            +%s) t=''' + str(STAMP) + '''; if [[ -f "$HOME/verified" ]]; then t=$((t+${SHIFT:-0})); fi; echo "$t" ;;
            +%F) echo 2026-12-21 ;;
            *) exec /bin/date "$@" ;;
        esac''')
        stub(self.bin/'fake-php','''echo "$PRIVATE" >&2
            touch "$HOME/verified"
            if [[ "${REPLACE:-}" == 1 ]]; then
              for f in "$HOME"/backups/sixhour/*.sql.gz; do printf x >> "$f"; done
            fi
            [[ "$2" == "scheduler:evidence-summary" && "$3" == "--date=2026-12-21" ]]
            printf "%s" "$DATA"; exit "${STATUS:-0}"''')
        script=CHECK.read_text().replace('/usr/bin/php8.2','fake-php')
        self.assertIn('root=${HOME:?}',script)
        self.assertIn('fake-php',script)
        self.script=script

    def age(self, path, seconds):
        os.utime(path,(STAMP-seconds,STAMP-seconds))

    def archive(self, minutes=120, data=GOOD):
        path=self.backups/('alltrue_6h_'+(NOW-timedelta(minutes=minutes)).strftime('%Y-%m-%d_%H%M')+'.sql.gz')
        path.write_bytes(gzip.compress(data))
        return path

    def check(self, want=None, raw=None, **env):
        data = json.dumps(self.payload) if raw is None else raw
        p = subprocess.run(['bash','-s'],input=self.script,text=True,capture_output=True,timeout=8,
                           env={**self.env,'DATA':data,**env})
        self.assertNotIn(CANARY, p.stdout+p.stderr)
        self.assertEqual(p.stderr,'')
        self.assertEqual(p.stdout,(want+'\n') if want else '')
        self.assertEqual(p.returncode==0, want is not None)

    def test_full_read_and_zero_work(self):
        self.check('OK')
        self.check('OK',USED='85')
        self.check('WARN',USED='86')
        self.check('WARN',USED='95')
        self.check(USED='96')
        self.check(USED='nan')

    def test_permission_diagnostics_remain_read_only_and_skip_links(self):
        tree = self.home/'backend/storage/app/public/bug-reports'
        tree.mkdir(parents=True)
        self.check('OK')
        (tree/CANARY).symlink_to(self.home)
        self.check('WARN')
        self.assertTrue((tree/CANARY).is_symlink())
        (tree/CANARY).unlink()
        self.check('OK')

    def test_verified_archive_must_still_be_the_same_at_completion(self):
        self.check(REPLACE='1')

    def test_local_backup_bounds_and_independent_filename(self):
        self.path.unlink()
        self.check()
        for minutes,result in [(361,None),(360,'WARN'),(300,'WARN'),(299,'OK'),(-2,'OK'),(-3,None)]:
            with self.subTest(minutes=minutes):
                f=self.archive(minutes)
                self.age(f,0)
                self.check(result)
                f.unlink()

    def test_expiry_during_checks(self):
        self.path.unlink()
        self.archive(359)
        self.check(SHIFT='61')
        (self.home/'verified').unlink()
        self.check(SHIFT='-1')

    def test_backup_contents(self):
        for data in (b'',b'broken',gzip.compress(GOOD)[:-4],gzip.compress(b'no dump'),gzip.compress(GOOD+CANARY.encode())):
            self.path.write_bytes(data)
            self.check()
        self.path.unlink()
        outside=self.home/'outside'
        outside.write_bytes(gzip.compress(GOOD))
        self.path.symlink_to(outside)
        self.check()

    def test_invalid_newest_name(self):
        for name in ['9999-99-99_1234','2026-12-21_' + CANARY, '2026-12-21_2600']:
            f=self.backups/('alltrue_6h_'+name+'.sql.gz')
            f.write_bytes(gzip.compress(GOOD))
            self.check()
            f.unlink()

    def test_ledger_and_driver_in_seconds(self):
        for file,limit in [(self.log,600),(self.ledger,129600)]:
            for age,want in [(limit,'OK'),(limit+1,None),(-121,None)]:
                self.age(file,age)
                self.check(want)
            self.age(file,20)
        self.log.unlink()
        self.check()

    def test_reconciliation_is_not_an_execution_failure(self):
        for status in ('amber','red'):
            self.payload['reconciliation_baseline']['status']=status
            self.check('WARN')
        self.payload['reconciliation_baseline']['status']='unknown'
        self.check()

    def test_aggregate_must_match_outcomes(self):
        # The same total alone cannot distinguish real work from an empty run.
        counts=self.payload['critical_jobs']
        counts.update(succeeded=2,succeeded_with_zero_work=0)
        self.check()
        self.payload['jobs']['noop'].update(status='succeeded',run_status='succeeded',zero_work=False)
        self.check('OK')
        counts.update(succeeded=0,succeeded_with_zero_work=2)
        self.check()
        for job in self.payload['jobs'].values():
            job.update(status='succeeded_with_zero_work',run_status='succeeded_with_zero_work',zero_work=True)
        self.check('OK')

    def test_cross_check_job_evidence_and_execution_counts(self):
        original = copy.deepcopy(self.payload)
        for update in (
            {'run_status':'failed'}, {'job_key':'other'}, {'executions':True}, {'executions':0},
            {'executions':2}, {'zero_work':True}, {'evidence_timestamp':None},
            {'evidence_timestamp':(NOW + timedelta(minutes=3)).isoformat()},
            {'evidence_timestamp':(NOW - timedelta(days=1)).isoformat()},
            {'latest_execution':(NOW - timedelta(minutes=1)).isoformat()},
        ):
            with self.subTest(fields=tuple(update)):
                self.payload = copy.deepcopy(original)
                self.payload['jobs']['example'].update(update)
                self.check()
        for change in ({'healthy':False}, {'observed_at':None},
                       {'observed_at':(NOW-timedelta(minutes=15)).isoformat()},
                       {'observed_at':(NOW+timedelta(minutes=15)).isoformat()}):
            self.payload = {**original, **change}
            self.check()

    def test_policy_skips_are_counted_separately_from_work(self):
        job = self.payload['jobs']['example']
        job['status'] = job['run_status'] = 'skipped_by_policy'
        self.check('WARN')
        job['zero_work'] = True
        self.check()

    def test_clock_must_still_cover_driver_and_ledger_after_validation(self):
        for file, limit in [(self.log,600),(self.ledger,129600)]:
            self.age(file,limit)
            self.check(SHIFT='1')
            (self.home/'verified').unlink()
            self.age(file,30)

    def test_ambiguous_json_must_never_certify_health(self):
        good=json.dumps(self.payload)
        for raw in ('{"execution_healthy":false,'+good[1:],
                    good.replace('"failed": 0','"failed": 1,"failed": 0'),
                    good.replace('"example": {','"example": {"status":"failed"}, "example": {'),
                    good.replace('"'+CANARY+'"','NaN'),
                    good.replace('"'+CANARY+'"','Infinity'),
                    good.replace('"'+CANARY+'"','-Infinity')):
            with self.subTest(case=raw[:42]):
                self.assertNotEqual(good,raw)
                self.check(raw=raw)
        self.check("OK")

    def test_damaged_or_untrusted_evidence(self):
        self.check(STATUS='1')
        for broken in (CANARY,'{}','null','[]','',json.dumps(self.payload)+CANARY):
            self.check(raw=broken)
        source=copy.deepcopy(self.payload)
        for field,val in [('date','2026-12-20'),('timezone','UTC'),('execution_healthy',False),
                          ('execution_healthy',1),('jobs',{}),('reconciliation_baseline',None)]:
            self.payload={**source,field:val}
            self.check()
        self.payload=source
        self.payload['critical_jobs']['executed']=1
        self.check()
        self.payload['critical_jobs']['executed']=2
        self.payload['critical_jobs']['failed']=1
        self.check()
        self.payload['critical_jobs']['failed']=0
        self.payload['jobs']['example']['status']='failed'
        self.check()


class DisclosureTests(unittest.TestCase):
    def test_no_remote_text_forwarded(self):
        text=WORKFLOW.read_text().split('- name: Run health checks on Pi',1)[1].split('\n      - name:',1)[0]
        step='\n'.join(s[10:] for s in text.split('run: |',1)[1].splitlines())
        self.assertEqual(step.count('ssh -i'),1)
        # Replace the sole transport with a local fixture, never call a client.
        step=step.replace('ssh -i','fixture -i')
        pre='fixture(){ echo "$PRIVATE" >&2; echo "$OUTPUT"; return "$CODE"; }\npython3(){ /usr/bin/python3 "$@"; }\n'
        for status,code,ok in [('OK',0,True),('WARN',0,True),(CANARY,0,False),('OK\n'+CANARY,0,False),('OK',1,False),('OK\n',0,False),('OK\x01',0,False)]:
            p=subprocess.run(['/bin/bash','-s'],cwd=ROOT,text=True,input=pre+step,capture_output=True,timeout=5,
                             env={'PATH':'/nonexistent','OUTPUT':status,'CODE':str(code),'PRIVATE':CANARY,
                                  'PI_HOST':'test.invalid','PI_USER':'offline','HOME':'/nonexistent'})
            self.assertNotIn(CANARY,p.stdout+p.stderr)
            self.assertEqual(p.returncode==0,ok)
            if status=='WARN':
                self.assertIn('::warning::',p.stdout)

    def test_thermal_summary_never_reports_raw_values(self):
        with tempfile.TemporaryDirectory() as folder:
            d=Path(folder)
            tmp=d/'temperature'
            tmp.write_text('50000')
            stub(d/'sleep','exit 0')
            stub(d/'vcgencmd','case "$1" in measure_temp) echo 50.0;; *) echo "$FLAGS";; esac')
            for flags, result, ok in [('0x0','OK\n',True),('0x10000','WARN\n',True),('0x1','',False)]:
                p=subprocess.run(['bash',ROOT/'scripts/pi-thermal-check.sh','--summary'],
                                 env={'PATH':folder+':/usr/bin:/bin','THERMAL_SYSFS_PATH':str(tmp),'FLAGS':flags},
                                 capture_output=True,text=True,timeout=4)
                self.assertEqual(p.stdout+p.stderr,result)
                self.assertEqual(p.returncode==0,ok)

    def test_external_monitor_status_offline(self):
        text=WORKFLOW.read_text().split("<<'PYEOF'",1)[1].split('\n          PYEOF',1)[0]
        body='\n'.join(s[10:] for s in text.splitlines())
        self.assertIn('urllib.request.build_opener',body)
        src='''import io, os, urllib.request
class Offline:
    def open(self,url,form,timeout):
        return io.BytesIO(os.environ['PAYLOAD'].encode())
urllib.request.build_opener=lambda *a: Offline()
urllib.request.urlopen=lambda *a,**kw: (_ for _ in ()).throw(AssertionError("offline"))
''' + body
        ok={'stat':'ok','monitors':[{'status':2,'friendly_name':CANARY}],'pagination':{'total':1}}
        for payload,key,success in [(ok,CANARY,True),(ok,'',False),({**ok,'pagination':{}},CANARY,False),
            ({**ok,'pagination':{'total':2}},CANARY,False),({**ok,'monitors':[]},CANARY,False),
            ({**ok,'stat':'fail','error':CANARY},CANARY,False),('invalid',CANARY,False),('{"stat":"fail",'+json.dumps(ok)[1:],CANARY,False),
            (json.dumps(ok)[:-1]+',"other":NaN}',CANARY,False)] + [
                ({**ok,'monitors':[{'status':s,'friendly_name':CANARY}]}, CANARY,False) for s in (0,1,8,9,None,'2',True)]:
            p=subprocess.run(['python3','-I','-c',src],env={'PATH':'/usr/bin:/bin','PAYLOAD':payload if isinstance(payload,str) else json.dumps(payload),
                'UPTIMEROBOT_API_KEY':key},capture_output=True,text=True,timeout=5)
            self.assertEqual(p.returncode==0,success)
            self.assertNotIn(CANARY,p.stdout+p.stderr)


if __name__=='__main__':
    unittest.main()
