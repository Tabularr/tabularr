#!/bin/sh
#
# Restarts the service after the last script of a Linux package failed, and says what came of it.
#
# The new files are in place by then, and the old server still runs with its own program file
# replaced, so its pages open and every task it starts fails. The new files run whole once the
# service was restarted, or the service says in its log why it cannot start.
#
# Usage: restart-after-failed-setup.sh deb|rpm|arch
#
# The .deb's postinst, the .rpm's %post, and the Arch package's post_upgrade run it as root with the
# name of their package. Each has said by then what failed and how to finish the setup, and each
# still ends with its error. A service that does not run stays as it is.

set -u

PACKAGE="${1:-}"
APP_DIR=/opt/tabularr
DATA_ROOT=/var/lib/tabularr
FRANKENPHP="$APP_DIR/runtime/frankenphp/frankenphp"
SUMMARY="$APP_DIR/bin/install-summary.php"
# What deb-systemd-invoke asks before it restarts a service.
POLICY=/usr/sbin/policy-rc.d
# The php-cli run below reads the php.ini that turns PHP's URL reads off, as the server does.
export PHPRC="$APP_DIR/deploy/php.posix.ini"
# How long the new server gets to answer.
WAIT_SECONDS=20

is_active() {
    systemctl is-active --quiet tabularr.service
}

main_process() {
    systemctl show tabularr.service -p MainPID --value 2>/dev/null
}

# Whether the server answers. install-summary.php knows Tabularr's answer from another program's.
answers() {
    [ -x "$FRANKENPHP" ] && [ -f "$SUMMARY" ] || return 1
    TABULARR_DATA_DIR="$DATA_ROOT" "$FRANKENPHP" php-cli "$SUMMARY" --wait-seconds=0 >/dev/null 2>&1
}

[ -d /run/systemd/system ] || exit 0
is_active || exit 0

echo "[tabularr] restarting the service, so that it runs the new version's files"
BEFORE="$(main_process)"
systemctl daemon-reload || true
if [ "$PACKAGE" = deb ]; then
    # It does nothing where the system's policy forbids a restart. See service_action in
    # deploy/debian/postinst.
    deb-systemd-invoke try-restart tabularr.service || true
else
    systemctl try-restart tabularr.service || true
fi

if is_active && [ "$(main_process)" = "$BEFORE" ]; then
    WHY="its service did not restart"
    if [ "$PACKAGE" = deb ] && [ -x "$POLICY" ]; then
        STATUS=0
        "$POLICY" tabularr.service try-restart >/dev/null 2>&1 || STATUS=$?
        [ "$STATUS" != 101 ] || WHY="/usr/sbin/policy-rc.d on this computer allows no service to restart now"
    fi
    echo "Tabularr Server still runs the version that was installed before, because" >&2
    echo "$WHY." >&2
    echo "The tasks it starts fail until it restarts. This command restarts it:" >&2
    echo "    sudo systemctl restart tabularr" >&2
    exit 0
fi

WAITED=0
while is_active; do
    if answers; then
        echo "[tabularr] the service was restarted and runs the new version"
        exit 0
    fi
    [ "$WAITED" -lt "$WAIT_SECONDS" ] || break
    sleep 1
    WAITED=$((WAITED + 1))
done

# Only run-app.sh's own sentences are shown, because what the server prints can quote a setting and
# a package manager's log is read by every account on some systems.
echo "Tabularr Server was restarted to run the new version, but it does not answer. Its log says:" >&2
journalctl -u tabularr.service -n 200 -o cat --no-pager 2>/dev/null | grep '^\[run-app\]' | tail -n 1 | sed 's/^/    /' >&2
echo "This command shows the whole log:" >&2
echo "    sudo journalctl -u tabularr -n 50 --no-pager" >&2
echo "Once the cause is fixed, this command starts it:" >&2
echo "    sudo systemctl restart tabularr" >&2
exit 0
