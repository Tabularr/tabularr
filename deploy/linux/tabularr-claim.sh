#!/bin/sh
# Prints a fresh install's claim code for the desktop window. pkexec runs it as root, under the
# polkit action com.tabularr.tabularr.claim, which names this file's installed path,
# /opt/tabularr/desktop/tabularr-claim.
#
# It takes no arguments and reads no environment, so a caller chooses nothing. The code goes to
# stdout, which is the window's own pipe, and nowhere else.
#
# Everything the service account owns is read as that account, in a unit of its own that systemd
# starts. The account owns the data root and the running Server, so it could put a link, a pipe,
# or an endless file in the code's place, or an endless environment on its process. Read that way
# it yields nothing the account cannot read by itself. In this process's place a child of the
# account's could be taken over, with the desktop user's session around it.
#
# Exit 3 means there is no code, so the install was claimed, and exit 4 that it could not be read.
LC_ALL=C
export LC_ALL

# The account deploy/linux/tabularr.service runs the Server as.
ACCOUNT=tabularr

# One symbol of a code, the alphabet of App\Config\Deployment\ClaimCodeFile, and four of them.
SYMBOL='[23456789ABCDEFGHJKLMNPQRSTUVWXYZ]'
GROUP="$SYMBOL$SYMBOL$SYMBOL$SYMBOL"

fail() {
    echo "$1" >&2
    exit 4
}

if [ "$#" -ne 0 ]; then
    echo "usage: tabularr-claim" >&2
    exit 2
fi

cd / || exit 4

# The running Server's main process, whose environment names the data root, because
# /etc/default/tabularr can move it. The window shows a claim page only while the Server runs.
pid="$(systemctl show --property=MainPID --value tabularr.service 2>/dev/null)" || pid=""
case "$pid" in
'' | 0 | *[!0-9]*) fail "Tabularr Server is not running." ;;
esac

# Runs the script below as the account, with $1 saying whether it prints the code or only answers.
# The script comes on stdin, because systemd expands a dollar sign in a command. A unit that does
# not end in time is killed, so nothing the account does holds the window.
as_account() {
    systemd-run --quiet --pipe --wait --collect --property="User=$ACCOUNT" --property="Group=$ACCOUNT" \
        --property=NoNewPrivileges=yes --property=RuntimeMaxSec=10 --property=TimeoutStopSec=2 \
        --property=KillSignal=SIGKILL -- /bin/sh -s "$pid" "$1" 2>/dev/null <<'SCRIPT'
data_dir="$(head -c 131072 "/proc/$1/environ" | tr '\0' '\n' | sed -n 's/^TABULARR_DATA_DIR=//p' | head -n 1)"
case "$data_dir" in
/*) ;;
*) exit 5 ;;
esac
# The folder is asked about first, so one that cannot be reached does not read as claimed.
[ -x "$data_dir" ] || exit 6
[ -e "$data_dir/claim-code.txt" ] || exit 3
[ "$2" = print ] || exit 0
exec head -c 64 -- "$data_dir/claim-code.txt"
SCRIPT
}

as_account ask >/dev/null
case "$?" in
0) ;;
3) exit 3 ;;
6) fail "Tabularr Server's data folder could not be opened." ;;
*) fail "Tabularr Server's data folder could not be read." ;;
esac

# No more than a code is taken, whatever is sent. bash warns of a null byte, dash does not.
{ code="$(as_account print | head -c 64)"; } 2>/dev/null
case "$code" in
$GROUP-$GROUP-$GROUP-$GROUP) ;;
*) fail "The claim code file does not hold a claim code." ;;
esac

# printf is the shell's own, so the code is on no command line.
printf '%s\n' "$code"
