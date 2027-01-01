#!/usr/bin/env bash
# Read-only. No probes, settings changes, or service restarts.
set -uo pipefail
export LC_ALL=C
private=false
summary=false
case "${1:-}" in
  --private) private=true ;;
  --summary) summary=true ;;
  '') ;;
  *) exit 2 ;;
esac
fails=0
failed() {
  fails=$((fails + 1))
  if "$private"; then printf 'NOT VERIFIED   %s\n' "$1"; fi
}
firewall=$(sudo -n ufw status 2>/dev/null || ufw status 2>/dev/null) || firewall=""
grep -Fxq 'Status: active' <<<"$firewall" || failed firewall
systemctl is-active --quiet fail2ban 2>/dev/null || failed fail2ban

effective() {
  local config
  config=$(sudo -n sshd -T "$@" 2>/dev/null) || config=$(sshd -T "$@" 2>/dev/null) || config=""
  setting() { awk -v key="$1" 'tolower($1)==key {print tolower($2)}' <<<"$config"; }
  [ "$(setting passwordauthentication)" = no ] || failed ssh-password
  [ "$(setting kbdinteractiveauthentication)" = no ] || failed ssh-interactive
  [ "$(setting permitrootlogin)" = no ] || failed ssh-root
  [ "$(setting pubkeyauthentication)" = yes ] || failed ssh-publickey
}
# File concatenation does not reproduce sshd defaults, Includes or Match rules.
effective
local_port=""
if [[ -n "${SSH_CONNECTION:-}" ]]; then
  read -r remote peer_port local_ip local_port extra <<<"$SSH_CONNECTION"
  if [[ "$remote" =~ ^[0-9A-Fa-f:.]+$ && "$local_ip" =~ ^[0-9A-Fa-f:.]+$ &&
        "$local_port" =~ ^[1-9][0-9]{0,4}$ && "$peer_port" =~ ^[1-9][0-9]{0,4}$ &&
        -z "$extra" && "${USER:-}" =~ ^[a-zA-Z0-9._-]+$ ]] && ((peer_port <= 65535 && local_port <= 65535)); then
    effective -C "user=$USER,addr=$remote,laddr=$local_ip,lport=$local_port"
  else
    failed ssh-context
  fi
elif "$summary"; then
  failed ssh-context
fi

# Extra ports the owner accepts live only on the host: root-owned, not writable by others, one port number per line.
# No file keeps the strict default. A file that fails any check allows nothing and fails the audit.
port_list=/etc/alltrue-audit-ports
extra_ports=""
if [[ -e "$port_list" || -L "$port_list" ]]; then
  if [[ "$(stat -c '%u %a %F' "$port_list" 2>/dev/null)" =~ ^0\ [0-7]?[0-7][0145][0145]\ regular\ file$ ]] &&
     ports=$(cat "$port_list" 2>/dev/null) && [[ "$ports" =~ ^[1-9][0-9]{0,4}($'\n'[1-9][0-9]{0,4})*$ ]]; then
    extra_ports=${ports//$'\n'/ }
  else
    failed port-list
  fi
fi

listeners="$(ss -tlnH 2>/dev/null)" || listeners=""
if ! awk -v expected="${local_port:-22}" -v extra="$extra_ports" '
  BEGIN { split("22 80 443 " extra, list, " "); for (i in list) allowed[list[i]]=1 }
  NF < 5 || $1 != "LISTEN" { bad=1; next }
  $4 ~ /^(127[.]|[[]::1[]]:)/ { next }
  {
    n=split($4, parts, ":"); port=parts[n]
    if (n<2 || !(port in allowed)) bad=1
    if (port == expected) seen++
  }
  END { exit ((bad || !seen) ? 1 : 0) }
' <<<"$listeners"; then failed tcp-listeners; fi
if ((fails > 0)); then
  echo 'Host controls require private review.'
  exit 2
fi
if "$summary"; then echo OK; else echo 'Host control checks passed for the evaluated context.'; fi
