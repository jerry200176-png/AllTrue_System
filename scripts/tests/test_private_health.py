"""Local command stubs only. Never read host settings or make any network connection."""
import subprocess
import tempfile
import unittest
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
AUDIT = ROOT / 'scripts/pi-host-hardening-audit.sh'
WORKFLOW = ROOT / '.github/workflows/pi-health.yml'
CONF = "permitrootlogin no\npasswordauthentication no\nkbdinteractiveauthentication no\npubkeyauthentication yes"
SOCKET = "LISTEN 0 128 0.0.0.0:22 0.0.0.0:*\nLISTEN 0 128 [::]:443 [::]:*"


class HostPolicy(unittest.TestCase):
    def run_audit(self, conf=CONF, sockets=SOCKET, ufw='active', ban='active', fail='', private=False, summary=False, connection="192.0.2.2 123 192.0.2.3 22",
                  ports=None, mode=0o644, owner=0, link=False):
        with tempfile.TemporaryDirectory() as td:
            d = Path(td)
            stubs = {
                'sshd': '[[ "$BAD" != ssh ]] || exit 1; printf "%s\\n" "$CFG"',
                'sudo': '[[ "$1" == "-n" ]] || exit 4; shift; exec "$(basename "$1")" "${@:2}"',
                'systemctl': '[[ "$*" == *fail2ban* && "$BAN" == active ]]',
                'ufw': 'echo "Status: $FW"',
                'ss': 'printf "%s\\n" "$SOCKET"; [[ "$BAD" != socket ]]',
            }
            listed = d/'ports'
            if ports is not None:
                target = d/'elsewhere' if link else listed
                target.write_text(ports)
                target.chmod(mode)
                if link:
                    listed.symlink_to(target)
                stubs['stat'] = f'out=$(/usr/bin/stat "$@"); echo "{owner} ${{out#* }}"'
            text = AUDIT.read_text()
            self.assertEqual(text.count('port_list=/etc/alltrue-audit-ports\n'), 1)
            audit = d/'audit.sh'
            audit.write_text(text.replace('port_list=/etc/alltrue-audit-ports\n', f'port_list={listed}\n'))
            for cmd, script in stubs.items():
                path = d/cmd
                path.write_text('#!/bin/bash\nset -eu\n' + script)
                path.chmod(0o700)
            p = subprocess.run(['bash', audit] + (['--private'] if private else []) + (['--summary'] if summary else []),text=True,capture_output=True,
                               env=dict(PATH=td+':/usr/bin:/bin',HOME=td,CFG=conf,FW=ufw,BAN=ban,
                                        SOCKET=sockets,BAD=fail,SSH_CONNECTION=connection,USER='fixture'))
            self.assertNotIn('192.0.2.',p.stdout+p.stderr)
            self.assertNotIn('12345',p.stdout+p.stderr)
            return p

    def test_authorized_defaults_only(self):
        self.assertEqual(self.run_audit().returncode,0)
        for value in CONF.splitlines():
            k,v = value.split()
            bad = CONF.replace(value,k+" "+("yes" if v=="no" else "no"))
            self.assertNotEqual(self.run_audit(conf=bad).returncode,0,k)
        for args in (dict(ban='no'),dict(ufw='inactive'),dict(conf=''),dict(sockets=''),
                     dict(fail='socket'),dict(fail='ssh'),dict(conf='permitrootlogin no'),
                     dict(sockets=SOCKET+"\nLISTEN 0 20 0.0.0.0:12345 0.0.0.0:*")):
            with self.subTest(fields=tuple(args)):
                p=self.run_audit(**args)
                self.assertNotEqual(p.returncode,0)
                self.assertNotIn('permitrootlogin',p.stdout)
                self.assertNotIn('ssh-password',p.stdout)
        self.assertIn('ssh-password',self.run_audit(conf='',private=True).stdout)

    def test_extra_ports_come_only_from_a_root_owned_host_file(self):
        extra = SOCKET+"\nLISTEN 0 20 0.0.0.0:12345 0.0.0.0:*\nLISTEN 0 20 [::]:12346 [::]:*"
        both = '12345\n12346\n'
        self.assertNotEqual(self.run_audit(sockets=extra).returncode,0,'no file stays strict')
        for ok in (dict(),dict(mode=0o444),dict(summary=True)):
            self.assertEqual(self.run_audit(sockets=extra,ports=both,**ok).returncode,0,str(ok))
        self.assertEqual(self.run_audit(ports=both).returncode,0,'a listed port need not be in use')
        self.assertNotEqual(self.run_audit(sockets=extra,ports='12345\n').returncode,0,'one port still unlisted')
        self.assertNotEqual(self.run_audit(sockets=extra,ports='1234\n12346\n').returncode,0,'no partial match')
        # A file that cannot be trusted fails even when nothing unusual is listening.
        for bad in (dict(owner=1000),dict(mode=0o664),dict(mode=0o646),dict(link=True),dict(mode=0o000),
                    dict(ports=''),dict(ports='12345-12346\n'),dict(ports='.*\n'),dict(ports='12345 # vpn\n'),
                    dict(ports='12345\n\n12346\n'),dict(ports='012345\n'),dict(ports='12345;id\n')):
            for sockets in (SOCKET,extra):
                with self.subTest(bad=bad,extra=sockets is extra):
                    p=self.run_audit(**{'sockets':sockets,'ports':both,'private':True,**bad})
                    self.assertNotEqual(p.returncode,0)
                    self.assertIn('port-list',p.stdout)

    def test_incomplete_or_unexpected_context_is_never_a_pass(self):
        for value in ('bad', '192.0.2.1 123 192.0.2.3 0', '192.0.2.1 123 192.0.2.3 99999',
                      '192.0.2.1 123 192.0.2.3 22 extra'):
            self.assertNotEqual(self.run_audit(connection=value).returncode,0)
        for value in ('LISTEN 0 128 [::1]:443 [::]:*', 'LISTEN 0 128 0.0.0.0:80 *:*',
                      'LISTEN 0 128 0.0.0.0:443 *:*', 'UNEXPECTED 0 128 0.0.0.0:22 *:*'):
            self.assertNotEqual(self.run_audit(sockets=value).returncode,0)

    def test_automated_health_needs_effective_context(self):
        self.assertEqual(self.run_audit(summary=True).stdout,'OK\n')
        self.assertNotEqual(self.run_audit(summary=True, connection='').returncode,0)

    def test_scheduled_failure_uses_the_existing_notifier_mode(self):
        step = WORKFLOW.read_text().split('- name: Notify ops channel on scheduled failure',1)[1].split('      - name:',1)[0]
        self.assertIn("failure() && github.event_name == 'schedule'",step)
        self.assertIn('monitor-alert.sh\\" notify ',step)
        self.assertIn('notify)  shift; send_notify "$*"', (ROOT/'scripts/monitor-alert.sh').read_text())
        self.assertIn('>/dev/null 2>/dev/null',step)

    def test_aggregate_only_and_no_partial_success(self):
        text=WORKFLOW.read_text()
        self.assertNotIn('pi_key -v',text)
        self.assertIn("steps.hardening.outcome != 'success'",text)
        self.assertIn('IdentitiesOnly=yes',text)
        self.assertNotIn('friendly_name',text)
        self.assertNotIn('error: {data}',text)
        self.assertNotIn('configured=false',text)
        self.assertNotIn('> 24%',text)
        self.assertIn('scripts/pi-health-snapshot.sh',text)
        self.assertNotIn('EVIDENCE_OUTPUT',text)
        self.assertNotIn('attachment_path=',text)
        self.assertNotIn('cache_access user=',text)
        self.assertNotIn('scheduler_shell_user=',text)
        self.assertNotIn('echo "$status"',text)
        self.assertIn('StrictHostKeyChecking=yes',text)
        self.assertIn('rm -f -- "$HOME/.ssh/pi_key"',text)
        self.assertIn("if: steps.capacity_baseline.outcome == 'success'", text)
        self.assertIn("steps.thermal.outcome != 'success'", text)
        self.assertIn('persist-credentials: false', text)
        self.assertIn('test -s ~/.ssh/pi_key', text)
        self.assertIn('umask 077', text)
        self.assertIn('chmod 600 ~/.ssh/pi_key', text)
        self.assertIn('host-key: ${{ secrets.PI_HOST_KEY }}', text)
        self.assertNotIn('continue-on-error: true', text.split('- name: Check Pi secrets',1)[1].split('- name: Check Pi thermal',1)[0])
        for block in text.split('      - name: ')[1:]:
            if 'ssh -i ' not in block:
                continue
            for flag in ('-o StrictHostKeyChecking=yes', '-o ForwardAgent=no', '-o BatchMode=yes',
                         '-o UserKnownHostsFile=~/.ssh/known_hosts', '-o IdentitiesOnly=yes'):
                self.assertIn(flag,block)
            self.assertIn('2>/dev/null',block)
            self.assertIn('set -euo pipefail',block)


if __name__=='__main__':
    unittest.main()
