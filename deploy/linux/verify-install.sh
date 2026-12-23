#!/bin/sh
#
# The install test matrix, as a program.
#
#   verify-install.sh --shape deb|rpm|arch|docker|podman [--artifact PATH] [--rows T1,T3-T9]
#                     [--container NAME] [--image NAME]
#   verify-install.sh --shape macos [--rows T3-T10] [--app-dir PATH]
#
# The macos shape runs deploy/macos/verify-agent.sh on the Mac, which checks the launchd
# agent with the same row numbers, so no Linux row carries a macOS branch.
#
# It is the Linux counterpart of deploy/windows/installer/verify-install.ps1, and the
# executable form of an install test matrix that a person once read and carried out by hand.
# That does not scale to two package formats, two container runtimes and five virtual
# machines. See docs/PACKAGING.md "Install checks".
#
# Run it on the target rather than on the development box. It installs and removes packages
# and stops services. The argument for a disposable guest is that a machine which already
# has PHP, ffmpeg or a runtime lets a payload missing one of them pass.
#
# Output is one line per row, in a shape a driving session can read off the tail:
#
#   T4 PASS  provisioning: both keys present, 64 chars, distinct
#   T9 FAIL  shutdown: unit reached failed, expected inactive
#   T15 SKIP not applicable to this shape
#   T5 MANUAL needs a second clean machine - see the note
#
# MANUAL is not a polite SKIP. A row this harness cannot decide by itself prints MANUAL and
# says what a person has to do, because a gate that scans nothing reports clean, and reboot
# persistence is the row most easily dropped.
#
# Every row is in OS_TESTING_MATRIX.md "Row mappings", with the same number, so a result
# here reads straight against that table.
#
# T18 is rootless Podman's linger check. T19 is reboot
# persistence, which the WSL rig could not test. T20 is the desktop entry, AppStream
# metainfo, icon and launcher. T21 runs the image as uid 568 with a 568-owned /data, which
# is the NAS convention of running as the dataset owner.
# T22 to T28 are the image's PUID and PGID support: the default that must not move, the
# remap that lets the app write beside media owned by a host account, the mismatch that has
# to fail out loud, the media mount nested inside the data root that the ownership fix must
# never reach, the Unraid 99:100 pair, which is the only one that remaps onto a gid the
# image already names, the PUID=0 refusal, and the warning an ignored PUID has to print.
# T21 and T23 are the two supported answers to one question and both have to keep passing.
#
# T29 to T31 are the desktop window: the binary, the WebKitGTK Recommends, and the launcher's
# choice between the window and the browser (docs/DESKTOP.md "Linux"). T32 is the polkit
# action behind the window's Start Server and Stop Server, and T33 the sign-in start. T36 reaches
# the port from another network namespace through firewalld or ufw and checks the install
# report said so. T34 and T35 are the Mac agent's rows in deploy/macos/verify-agent.sh.
#
# Exit status is 0 when no row failed and 1 otherwise. MANUAL and SKIP do not fail the run,
# and the summary counts them so they cannot be mistaken for passes.
#
# It never prints the value of a key. T4, T5 and T6 compare the lengths and the equality of
# the two mercure_*_jwt_key values and print nothing else about them.

set -u

SHAPE=""
ARTIFACT=""
ROWS=""
IMAGE="tabularr:dev"
MACOS_APP_DIR=""

# The name every shipped instruction creates. deploy/build.ps1's next-steps hint says
# `docker run --name tabularr`, and deploy/podman/tabularr.container pins
# `ContainerName=tabularr`. A default no instruction produces fails every container row
# on a healthy install, with each row reporting the symptom rather than the cause.
CONTAINER="tabularr"

while [ $# -gt 0 ]; do
    case "$1" in
    --shape) SHAPE="$2"; shift 2 ;;
    --artifact) ARTIFACT="$2"; shift 2 ;;
    --rows) ROWS="$2"; shift 2 ;;
    --image) IMAGE="$2"; shift 2 ;;
    --container) CONTAINER="$2"; shift 2 ;;
    --app-dir) MACOS_APP_DIR="$2"; shift 2 ;;
    -h | --help)
        # Derived rather than a line range. A `sed -n '2,48p'` truncates --help
        # mid-sentence the first time a line is added to the header above.
        awk 'NR == 1 { next } /^#/ { sub(/^# ?/, ""); print; next } { exit }' "$0"
        exit 0
        ;;
    *) echo "unknown argument: $1" >&2; exit 2 ;;
    esac
done

case "$SHAPE" in
deb | rpm | arch | docker | podman) ;;
macos)
    # Beside this script in a published version folder, and in deploy/macos in a checkout.
    AGENT_HARNESS="$(dirname "$0")/verify-agent.sh"
    [ -f "$AGENT_HARNESS" ] || AGENT_HARNESS="$(dirname "$0")/../macos/verify-agent.sh"
    exec sh "$AGENT_HARNESS" ${ROWS:+--rows "$ROWS"} ${MACOS_APP_DIR:+--app-dir "$MACOS_APP_DIR"}
    ;;
*) echo "usage: $0 --shape deb|rpm|arch|docker|podman|macos [--artifact PATH] [--rows T1,T3-T9] [--container NAME]" >&2; exit 2 ;;
esac

# curl is checked rather than assumed. Every HTTP row goes through it, and
# `curl: command not found` is swallowed by the redirection in http_status(), so a guest
# without it reports that nothing answered on port 7676 for T3, T7 and T15 alike. That reads
# as three findings about the install rather than one about the machine, and minimal cloud
# images omit curl.
if ! command -v curl >/dev/null 2>&1; then
    echo "curl is required (every HTTP row uses it) and is not on PATH." >&2
    echo "  apt-get install -y curl   /   dnf install -y curl   /   pacman -S curl" >&2
    exit 2
fi

PASS_COUNT=0
FAIL_COUNT=0
SKIP_COUNT=0
MANUAL_COUNT=0
CURRENT_ROW=""

pass()   { PASS_COUNT=$((PASS_COUNT + 1));     printf '%s PASS  %s\n' "$CURRENT_ROW" "$1"; }
fail()   { FAIL_COUNT=$((FAIL_COUNT + 1));     printf '%s FAIL  %s\n' "$CURRENT_ROW" "$1"; }
skip()   { SKIP_COUNT=$((SKIP_COUNT + 1));     printf '%s SKIP  %s\n' "$CURRENT_ROW" "$1"; }
manual() { MANUAL_COUNT=$((MANUAL_COUNT + 1)); printf '%s MANUAL %s\n' "$CURRENT_ROW" "$1"; }

# --rows accepts a list and ranges, as in --rows T1,T3-T9. A row that is not selected is not
# run and not counted, which differs from SKIP, where the row was selected and does not
# apply to this shape.
row_selected() {
    [ -z "$ROWS" ] && return 0
    want="${1#T}"
    OLDIFS="$IFS"; IFS=','
    for part in $ROWS; do
        part="${part#T}"
        case "$part" in
        *-*)
            low="${part%%-*}"; high="${part##*-}"; high="${high#T}"
            if [ "$want" -ge "$low" ] 2>/dev/null && [ "$want" -le "$high" ] 2>/dev/null; then
                IFS="$OLDIFS"; return 0
            fi
            ;;
        *)
            if [ "$want" = "$part" ]; then IFS="$OLDIFS"; return 0; fi
            ;;
        esac
    done
    IFS="$OLDIFS"
    return 1
}

row() {
    CURRENT_ROW="$1"
    row_selected "$1"
}

# The per-shape vocabulary. These functions are the whole of what differs between a package
# and a container, and keeping them this small is what stops the assertions below from
# sprouting per-shape branches.

is_container() { [ "$SHAPE" = docker ] || [ "$SHAPE" = podman ]; }
runtime() { if [ "$SHAPE" = podman ]; then echo podman; else echo docker; fi; }

# These are two different questions, and conflating them puts `podman stop` into a quadlet's
# lifecycle rows.
#
#   is_container()          where the app lives. It decides how to exec, where config.json
#                           is, and how to read a pid. True for docker and podman.
#   supervised_by_systemd() who owns the lifecycle. It decides who to ask to stop and start
#                           the app, and who to ask whether it restarted. True for deb, rpm,
#                           arch and podman, because a quadlet is a systemd unit.
#
# Stopping a quadlet's container with `podman stop` goes behind the back of the thing that
# supervises it. The unit stays active over a container that is gone, and the restart policy
# the row means to test is systemd's `Restart=` rather than podman's. Rootless Podman is a
# container by the first question and a service by the second.
supervised_by_systemd() { [ "$SHAPE" != docker ]; }

# `exec` into the container lands as root. The image declares no `USER`, so the entrypoint
# can adopt PUID and PGID, and Docker runs `exec` as the image's user rather than as
# whatever the entrypoint became. Anything here that writes into /data therefore becomes the
# app's user first, or it salts the data root with root-owned files the app cannot rewrite,
# and the row that fails is not the row that caused it.
#
# The ids are read from the data root itself rather than from PUID and PGID or from
# `docker inspect`. That is the one answer correct for a remap, for `--user` and for an
# image running its own default, and it is what the app is running as.
app_ids() {
    $(runtime) exec "$CONTAINER" stat -c '%u:%g' /data 2>/dev/null || echo ''
}

exec_as_app() {
    ids="$(app_ids)"
    case "$ids" in
    [0-9]*:[0-9]*) $(runtime) exec -u "$ids" "$CONTAINER" "$@" ;;
    # Unreadable ownership is a broken container rather than a reason to run as root.
    *) $(runtime) exec "$CONTAINER" "$@" ;;
    esac
}

# systemctl, aimed at the right manager. Rootless Podman's quadlet is a user unit, so a bare
# `systemctl` queries the system manager and reports "not found" for a service that is
# running one bus over.
sctl() {
    if [ "$SHAPE" = podman ]; then
        systemctl --user "$@"
    else
        systemctl "$@"
    fi
}

# The same split for the journal. `journalctl -u` reads the system journal and finds nothing
# for a user unit, which reads as no SIGKILL in the journal and passes.
jctl() {
    if [ "$SHAPE" = podman ]; then
        journalctl --user "$@"
    else
        journalctl "$@"
    fi
}

APP_DIR=/opt/tabularr
DATA_ROOT=/var/lib/tabularr
FRANKENPHP="$APP_DIR/runtime/frankenphp/frankenphp"
UNIT=tabularr.service

service_active() {
    if is_container; then
        [ "$($(runtime) inspect -f '{{.State.Running}}' "$CONTAINER" 2>/dev/null)" = true ]
    else
        sctl is-active --quiet "$UNIT"
    fi
}

# Reinstall rather than install, which is the whole worth of the upgrade row.
#
# T11 hands this the artifact the guest already has installed, because that is what a
# driving session has to hand. `apt-get install ./same.deb` answers that tabularr is
# already the newest version and exits 0, and `dnf install same.rpm` answers "Nothing to do"
# and exits 0, so the `rpm -Uvh --force` fallback never fires. No maintainer script runs and
# no file moves, and the row then compares a fingerprint with itself, finds the service
# still active, and passes over a transaction that never happened.
#
# --reinstall and reinstall force the unpack-and-reconfigure cycle, which is what the row
# tests: that the scriptlets survive running a second time over a live data root. The row
# proves the transaction happened before it believes any of it. See payload_stamp().
install_artifact() {
    case "$SHAPE" in
    deb)
        apt-get install --reinstall -y "$ARTIFACT" >/dev/null 2>&1 ||
            dpkg -i "$ARTIFACT" >/dev/null 2>&1
        ;;
    # openSUSE has no dnf. zypper reinstalls with --force, and refuses the unsigned package
    # without --allow-unsigned-rpm.
    rpm)
        if command -v dnf >/dev/null 2>&1; then
            dnf reinstall -y "$ARTIFACT" >/dev/null 2>&1 ||
                rpm -Uvh --force "$ARTIFACT" >/dev/null 2>&1
        elif command -v zypper >/dev/null 2>&1; then
            zypper --non-interactive install --force --allow-unsigned-rpm "$ARTIFACT" >/dev/null 2>&1 ||
                rpm -Uvh --force "$ARTIFACT" >/dev/null 2>&1
        else
            rpm -Uvh --force "$ARTIFACT" >/dev/null 2>&1
        fi
        ;;
    # pacman reinstalls a package of the same version with a warning and runs post_upgrade,
    # so it needs no fallback.
    arch)
        pacman -U --noconfirm "$ARTIFACT" >/dev/null 2>&1
        ;;
    docker | podman) return 0 ;;
    esac
}

# What tabularr's install script printed in its newest run, with pacman's prefixes removed.
# pacman logs every line a scriptlet prints as `[ALPM-SCRIPTLET] <line>` in pacman.log, which
# is the Arch counterpart of apt's term.log, after the line that installed, upgraded or
# reinstalled the package. Only the lines after the newest such line are read, so a run
# whose script printed nothing cannot pass on an earlier run's lines. PACMAN_LOG moves the
# file for a test.
arch_install_log() {
    tr -d '\r' <"${PACMAN_LOG:-/var/log/pacman.log}" 2>/dev/null |
        awk '/\[ALPM\] (installed|upgraded|reinstalled|downgraded) tabularr \(/ { n = 0; next }
            sub(/^.*\[ALPM-SCRIPTLET\] /, "") { lines[n++] = $0 }
            END { for (i = 0; i < n; i++) print lines[i] }'
}

# A Mac host runs the docker shape through Docker Desktop, which serves every bind mount as
# the signed-in user and keeps the uid and gid a container sees in an extended attribute. A file
# without the attribute reads 0:0 inside, and a chown inside writes the attribute, never the
# host's own uid. Docker Desktop cannot reach a host path another account owns, and it lets every
# container uid write a path the Mac user owns.
host_is_darwin() { [ "$(uname -s)" = Darwin ]; }
DESKTOP_OWNER_XATTR=com.docker.grpcfuse.ownership

# The uid and gid a container sees owning a host path, as "uid:gid", or "?" when it cannot be
# read. GNU stat takes -c, and a Mac host answers from Docker Desktop's attribute.
host_ids() {
    if host_is_darwin; then
        [ -e "$1" ] || { echo '?'; return; }
        raw="$(xattr -p "$DESKTOP_OWNER_XATTR" "$1" 2>/dev/null)"
        [ -n "$raw" ] || { echo '0:0'; return; }
        uid="$(printf '%s' "$raw" | sed -n 's/.*"UID":\([0-9][0-9]*\).*/\1/p')"
        gid="$(printf '%s' "$raw" | sed -n 's/.*"GID":\([0-9][0-9]*\).*/\1/p')"
        if [ -n "$uid" ] && [ -n "$gid" ]; then echo "$uid:$gid"; else echo "unreadable $raw"; fi
        return
    fi
    stat -c '%u:%g' "$1" 2>/dev/null || echo '?'
}

# Gives host paths, recursively, the uid and gid a container sees. A Mac host records them in Docker
# Desktop's attribute, because a host chown to another account puts the path out of reach.
host_chown() {
    owner="$1"
    shift
    if host_is_darwin; then
        find "$@" -exec xattr -w "$DESKTOP_OWNER_XATTR" \
            "{\"UID\":${owner%%:*},\"GID\":${owner##*:}}" {} +
    else
        chown -R "$owner" "$@"
    fi
}

# A probe directory a container can mount. Under sudo on a Mac, mktemp lands in root's own
# temporary folder, which only root can enter, so Docker Desktop could never reach it. /tmp is
# among the folders Docker Desktop shares by default.
probe_mktemp() {
    if host_is_darwin; then
        mktemp -d /tmp/tabularr-probe.XXXXXX
    else
        mktemp -d
    fi
}

# Hands probe paths made as root to the signed-in Mac user, so Docker Desktop can reach them.
# Nothing changes on Linux, where root-owned is the state a row starts from.
desktop_reach() {
    host_is_darwin || return 0
    chown -R "${SUDO_UID:-$(id -u)}" "$@"
}

# Says whether the package manager did anything. Both packagers replace a file by writing a
# new one and renaming over the old, so a real transaction changes the inode and the ctime
# of every payload file. Identical values across an upgrade mean the transaction did
# nothing, whatever it exited with. composer.json is the probe because it is small, always
# present, and owned by the package in both formats.
payload_stamp() {
    stat -c '%i:%Z' "$APP_DIR/composer.json" 2>/dev/null || echo ERROR
}

# config.json is read by parsing it, never with sed. The two Mercure keys are base64 and so
# contain '/' and '+', and a text extraction that escapes for a shell still shifts on those.
# A probe that returns empty on failure reports that a key changed. The bundled runtime is a
# PHP interpreter and is present in every shape this runs against.
#
# The keys live under global_config rather than at the top level. Reading them from the root
# returns empty for both, and empty compares equal to empty, so the idempotency row T6
# passes on an install whose keys it never read. That is why config_json() below returns the
# string ERROR rather than an empty value on any failure, and why every caller treats ERROR
# as a failed row.
CONFIG_PREFIX='$c = $c["global_config"] ?? [];'

# Runs a PHP fragment against the installed config.json and prints its output. The fragment
# sees $c already narrowed to global_config.
#
# The script is written to a file on both paths and never fed on stdin. `frankenphp php-cli`
# takes a script path positionally and cannot read /dev/stdin. Inside a container it fails
# with "Failed opening required '/dev/stdin'" even with `docker exec -i`, and the PHP fatal
# then lands in the middle of the value this function returns.
config_json() {
    fragment="$1"
    if is_container; then
        config_path=/data/config.json
    else
        config_path="$DATA_ROOT/config.json"
    fi

    {
        printf '<?php\n'
        printf '$raw = @file_get_contents("%s");\n' "$config_path"
        printf 'if ($raw === false) { echo "ERROR"; exit; }\n'
        printf '%s\n' '$raw = str_starts_with((string)$raw, "\xEF\xBB\xBF") ? substr((string)$raw, 3) : (string)$raw;'
        printf '$c = json_decode($raw, true);\n'
        printf 'if (!is_array($c)) { echo "ERROR"; exit; }\n'
        printf '%s\n' "$CONFIG_PREFIX"
        printf '%s\n' "$fragment"
    } >/tmp/verify-config.php

    if is_container; then
        # cat reads stdin through `exec -i`, and only PHP cannot.
        $(runtime) exec -i "$CONTAINER" sh -c 'cat > /tmp/verify-config.php' \
            </tmp/verify-config.php 2>/dev/null
        $(runtime) exec "$CONTAINER" /usr/local/bin/frankenphp php-cli /tmp/verify-config.php 2>/dev/null || echo ERROR
        $(runtime) exec "$CONTAINER" rm -f /tmp/verify-config.php 2>/dev/null
    else
        "$FRANKENPHP" php-cli /tmp/verify-config.php 2>/dev/null || echo ERROR
    fi
    rm -f /tmp/verify-config.php
}

# Matched as a pattern rather than by equality. A failed read need not produce the bare word
# ERROR. It can produce a PHP warning, a fatal and a stack trace with ERROR at the end, and
# `[ "$x" = ERROR ]` is false for all of that, which puts the harness back to comparing two
# unreadable values and calling them equal.
is_error() {
    case "$1" in
    '' | *ERROR* | *Fatal* | *Warning*) return 0 ;;
    *) return 1 ;;
    esac
}

# The LENGTH of a key, never the value.
config_key_length() {
    config_json "echo isset(\$c['$1']) && is_string(\$c['$1']) ? strlen(\$c['$1']) : 0;"
}

# Whether the two keys differ, computed where the values live so neither crosses into this
# script's variables.
keys_are_distinct() {
    result="$(config_json '$a = $c["mercure_publisher_jwt_key"] ?? ""; $b = $c["mercure_subscriber_jwt_key"] ?? ""; echo ($a !== "" && $b !== "" && $a !== $b) ? "distinct" : "same";')"
    [ "$result" = distinct ]
}

# A fingerprint that identifies the key pair without disclosing it, for the rows that ask
# whether a key changed (T6, T11, T14). It is safe to print and to compare across runs and
# machines, and it returns ERROR rather than a hash of two empty strings.
keys_fingerprint() {
    config_json '$a = $c["mercure_publisher_jwt_key"] ?? ""; $b = $c["mercure_subscriber_jwt_key"] ?? ""; echo ($a === "" || $b === "") ? "ERROR" : substr(hash("sha256", $a . "|" . $b), 0, 16);'
}

# The app's port, read rather than assumed. server.port is editable, and a harness that
# hardcodes 7676 reports a healthy install as broken on a box serving 8080.
app_port() {
    port="$(config_json 'echo (int)($c["server"]["port"] ?? 0);')"
    case "$port" in
    '' | 0 | ERROR* | *[!0-9]*) echo 7676 ;;
    *) echo "$port" ;;
    esac
}

# Finding the server process. The sweep has to match an invocation rather than a mention.
#
# `pgrep -f 'frankenphp run'` also matches the supervisor, because run-app.sh is invoked
# with the whole server command as its arguments, so its own command line contains the
# string being searched for. The first hit is then the supervisor's pid, which does not
# change across an in-app restart, so the restart row compares the supervisor against itself
# and reports that the intent was ignored.
#
# The image has neither pgrep nor ps, because it is a slim Debian carrying the app's runtime
# and the media tools and nothing for process inspection. The container path therefore walks
# /proc and compares each process's `comm`, which needs no package.
#
# `comm` alone is not enough either. The task worker and the scheduler run as
# `frankenphp php-cli …`, so they carry the same comm as the server, and `| head -1` returns
# the lowest pid. A worker that outlives one restart keeps a pid below every later server's,
# so from then on the row compares that worker against itself and reports that the server
# pid did not change, on an install whose supervisor journal shows every restart honored. It
# presents as intermittent, because it depends on whether a worker is running and where its
# pid landed. Measured on Fedora 44 and Rocky 9.8. `run` appears in the server's argv and in
# no php-cli worker's.
#
# One mechanism serves both paths. The pgrep branch could not express this without
# `pgrep -f`, which matches the supervisor's argv again, and two spellings of one question
# is how this file drifted before.
PROC_SWEEP='for p in /proc/[0-9]*; do [ "$(cat "$p/comm" 2>/dev/null)" = frankenphp ] || continue; case " $(tr "\0" " " <"$p/cmdline" 2>/dev/null)" in *" run "*) echo "${p#/proc/}" ;; esac; done | head -1'

server_pid() {
    if is_container; then
        $(runtime) exec "$CONTAINER" sh -c "$PROC_SWEEP" 2>/dev/null
    else
        sh -c "$PROC_SWEEP"
    fi
}

# One HTTP probe, retried. Prints the status line's code, or nothing.
# The seconds a row waits for an app that updates its database. An upgrade's schema steps can take
# longer than a start, and the app answers 503 meanwhile.
UPDATE_WAIT=600

# Whether the app on the port says its database update is running, which is what its 503 means then.
database_updating() {
    curl -s --max-time 5 "http://127.0.0.1:$1/migration-status" 2>/dev/null | grep -Eq '"status": *"running"'
}

# The app's answer within the seconds given, or nothing. A 503 while the database update runs is
# waited through for up to UPDATE_WAIT seconds, and the row fails only past that.
http_status() {
    port="$1"
    deadline="$2"
    waited=0
    while :; do
        code="$(curl -s -o /dev/null -w '%{http_code}' --max-time 5 "http://127.0.0.1:$port/" 2>/dev/null)"
        case "$code" in
        200 | 301 | 302 | 303 | 307 | 308 | 401 | 403) echo "$code"; return 0 ;;
        esac
        if [ "$code" = 503 ] && database_updating "$port"; then
            [ "$waited" -lt "$UPDATE_WAIT" ] || break
        else
            [ "$waited" -lt "$deadline" ] || break
        fi
        sleep 2
        waited=$((waited + 2))
    done
    echo ""
    return 1
}

# Says whether the app is serving now, with one probe and no retries. The callers below ask
# whether it is up at this instant rather than waiting for it to come up.
app_responds() {
    code="$(curl -s -o /dev/null -w '%{http_code}' --max-time 5 "http://127.0.0.1:$(app_port)/" 2>/dev/null)"
    case "$code" in
    200 | 301 | 302 | 303 | 307 | 308 | 401 | 403) return 0 ;;
    esac
    return 1
}

echo "== tabularr install verification: shape=$SHAPE =="
[ -n "$ARTIFACT" ] && echo "== artifact: $ARTIFACT"
echo

# The matrix.

# T1, the build gate. It belongs to the build rather than to an installed machine, because
# the extension check runs inside build-deb.sh, build-rpm.sh and the Dockerfile and fails
# the build there.
if row T1; then
    if is_container; then
        if $(runtime) run --rm --entrypoint /usr/local/bin/frankenphp "$IMAGE" \
            php-cli /app/deploy/check-runtime-extensions.php >/dev/null 2>&1; then
            pass "build gate: the image's runtime carries every required extension"
        else
            fail "build gate: check-runtime-extensions.php failed inside the image"
        fi
    elif [ -x "$FRANKENPHP" ]; then
        if "$FRANKENPHP" php-cli "$APP_DIR/deploy/check-runtime-extensions.php" >/dev/null 2>&1; then
            pass "build gate: the installed runtime carries every required extension"
        else
            fail "build gate: the installed runtime is missing an extension the app needs"
        fi
    else
        manual "build gate: nothing installed yet - run after installing, or read the build log"
    fi
fi

# T2, artifact hygiene. It is answerable from the artifact alone, which is why it runs
# before anything is installed.
if row T2; then
    if is_container; then
        leaked="$($(runtime) run --rm --entrypoint /bin/sh "$IMAGE" -c 'ls -A /app/data /app/config.json /app/tests /app/docs 2>/dev/null' 2>/dev/null)"
        deploy_extra="$($(runtime) run --rm --entrypoint /bin/sh "$IMAGE" -c 'ls -A /app/deploy' 2>/dev/null \
            | grep -Ev '^(run-app\.sh|php\.posix\.ini|check-runtime-extensions\.php|notify-status\.php|docker)$' || true)"
        if [ -n "$leaked" ]; then
            fail "artifact hygiene: the image carries data/, config.json, tests/ or docs/"
        elif [ -n "$deploy_extra" ]; then
            fail "artifact hygiene: unexpected deploy/ entries in the image: $(echo "$deploy_extra" | tr '\n' ' ')"
        else
            pass "artifact hygiene: no data/, config.json, tests/ or docs/; deploy/ trimmed correctly"
        fi
    elif [ -z "$ARTIFACT" ] || [ ! -f "$ARTIFACT" ]; then
        manual "artifact hygiene: pass --artifact <the .deb/.rpm> to check the package itself"
    else
        case "$SHAPE" in
        deb) listing="$(dpkg -c "$ARTIFACT" 2>/dev/null | awk '{print $6}')" ;;
        arch) listing="$(pacman -Qlpq "$ARTIFACT" 2>/dev/null)" ;;
        *) listing="$(rpm -qlp "$ARTIFACT" 2>/dev/null)" ;;
        esac
        # Anchored to the app root. An unanchored /tests/ or /data/ matches vendored
        # packages' own fixtures, such as vendor/neitanod/forceutf8/test/data/, which is in
        # every build, and the row then fails on a clean package. What must not ship is this
        # project's tests/, data/ and docs/, and a config.json belonging to the builder.
        bad="$(echo "$listing" \
            | grep -E '^\.?/opt/tabularr/(tests|data|docs)/|^\.?/opt/tabularr/config\.json$|^\.?/opt/tabularr/\.git' || true)"
        deploy_extra="$(echo "$listing" \
            | grep -E '/opt/tabularr/deploy/' \
            | grep -Ev '/deploy/?$|/deploy/run-app\.sh$|/deploy/php\.posix\.ini$|/deploy/check-runtime-extensions\.php$|/deploy/notify-status\.php$|/deploy/tabularr-update\.php$|/deploy/put-back-settings\.php$|/deploy/restart-after-failed-setup\.sh$|/deploy/delete-data-root\.sh$' || true)"
        owns_data="$(echo "$listing" | grep '/var/lib/tabularr' || true)"
        if [ -n "$bad" ]; then
            fail "artifact hygiene: package carries tests/, docs/, .git, config.json or data/"
        elif [ -n "$deploy_extra" ]; then
            fail "artifact hygiene: unexpected deploy/ entries: $(echo "$deploy_extra" | tr '\n' ' ')"
        elif [ -n "$owns_data" ]; then
            fail "artifact hygiene: the package CLAIMS /var/lib/tabularr - an erase would take the library with it"
        else
            pass "artifact hygiene: deploy/ trimmed, no test/vcs/config material, data root unowned"
        fi
    fi
fi

# T3, a fresh install answers.
#
# An Arch package never enables or starts its service, so on that shape the row first checks
# that the install left it stopped and disabled and printed the command that starts it, then
# runs that command, so every later row finds the service running. A service already running
# was started by whoever ran the harness before, and the row only asks whether it answers.
if row T3 && [ "$SHAPE" = arch ] && ! service_active; then
    if sctl is-enabled --quiet "$UNIT" 2>/dev/null; then
        fail "fresh install: the service is enabled but not running - an Arch package leaves it disabled"
    elif ! arch_install_log | grep -q '^    sudo systemctl enable --now tabularr$'; then
        fail "fresh install: the service was left stopped, but pacman.log holds no line telling the administrator how to start it"
    else
        sctl enable --now "$UNIT" >/dev/null 2>&1
        port="$(app_port)"
        code="$(http_status "$port" 40)"
        if [ -n "$code" ]; then
            pass "fresh install: left stopped and disabled with the enable command printed; after it, HTTP $code from 127.0.0.1:$port"
        else
            fail "fresh install: 'systemctl enable --now' ran and nothing answered on port $port within 40s"
        fi
    fi
elif row T3; then
    if service_active; then
        port="$(app_port)"
        code="$(http_status "$port" 40)"
        if [ -n "$code" ]; then
            pass "fresh install: service active, HTTP $code from 127.0.0.1:$port"
        else
            fail "fresh install: service is active but nothing answered on port $port within 40s"
        fi
    else
        fail "fresh install: the service/container is not running"
    fi
fi

# T4, provisioning.
if row T4; then
    pub_len="$(config_key_length mercure_publisher_jwt_key)"
    sub_len="$(config_key_length mercure_subscriber_jwt_key)"
    if is_error "$pub_len" || is_error "$sub_len"; then
        fail "provisioning: could not read config.json"
    else
    case "$pub_len$sub_len" in
    *[!0-9]* | '') fail "provisioning: could not read config.json (got '$pub_len'/'$sub_len')" ;;
    *)
        if [ "$pub_len" -lt 32 ] || [ "$sub_len" -lt 32 ]; then
            fail "provisioning: a Mercure key is missing or too short (lengths $pub_len/$sub_len)"
        elif ! keys_are_distinct; then
            fail "provisioning: the publisher and subscriber keys are IDENTICAL"
        else
            pass "provisioning: both keys present ($pub_len/$sub_len chars) and distinct"
        fi
        ;;
    esac
    fi
fi

# T5, uniqueness across installations. It needs a second clean machine, because two installs
# on one box share a data root and the row exists to show that two installations do not
# share keys.
if row T5; then
    fp="$(keys_fingerprint)"
    if is_error "$fp"; then
        fail "uniqueness: could not fingerprint the keys, so there is nothing to compare against a second guest"
    else
        manual "uniqueness: install on a SECOND clean guest and compare this fingerprint - $fp - they must differ"
    fi
fi

# T6, idempotency. Re-running provision leaves live keys untouched.
if row T6; then
    before_fp="$(keys_fingerprint)"
    if is_container; then
        exec_as_app /usr/local/bin/frankenphp php-cli /app/bin/provision.php >/dev/null 2>&1
    else
        TABULARR_DATA_DIR="$DATA_ROOT" "$FRANKENPHP" php-cli "$APP_DIR/bin/provision.php" >/dev/null 2>&1
    fi
    after_fp="$(keys_fingerprint)"
    # The ERROR check comes first. When the keys could not be read at all, both
    # fingerprints are equally unreadable and a plain comparison concludes that nothing
    # changed.
    if is_error "$before_fp" || is_error "$after_fp"; then
        fail "idempotency: could not fingerprint the keys - nothing was compared"
    elif [ "$before_fp" = "$after_fp" ]; then
        pass "idempotency: re-running provision left both keys untouched"
    else
        fail "idempotency: re-running provision CHANGED the keys ($before_fp -> $after_fp)"
    fi
fi

# T7, the hub rejects an unauthenticated subscribe.
if row T7; then
    port="$(app_port)"
    code="$(curl -s -o /dev/null -w '%{http_code}' --max-time 8 \
        "http://127.0.0.1:$port/.well-known/mercure?match=test" 2>/dev/null)"
    # Only a 401 or 403 is the auth gate. A 400 is the hub refusing the request's shape,
    # which an open hub answers too.
    case "$code" in
    200) fail "hub gate: an unauthenticated subscribe was ACCEPTED (HTTP 200)" ;;
    000) fail "hub gate: no response from the hub endpoint" ;;
    401 | 403) pass "hub gate: unauthenticated subscribe rejected (HTTP $code)" ;;
    *) fail "hub gate: the subscribe answered HTTP $code, which is not the auth gate" ;;
    esac
fi

# T8, the restart power intent. The supervisor survives it and the server does not.
if row T8; then
    if is_container; then
        before_pid="$(server_pid)"
        exec_as_app sh -c 'echo restart > /data/runtime/power-intent' 2>/dev/null
        sleep 12
        after_pid="$(server_pid)"
        if [ -z "$before_pid" ] || [ -z "$after_pid" ]; then
            fail "restart intent: could not read the server pid inside the container"
        elif [ "$before_pid" = "$after_pid" ]; then
            fail "restart intent: the server pid did not change - the intent was ignored"
        elif service_active; then
            pass "restart intent: server replaced ($before_pid -> $after_pid), container still up"
        else
            fail "restart intent: the container stopped instead of restarting the server"
        fi
    else
        main_before="$(sctl show -p MainPID --value "$UNIT" 2>/dev/null)"
        srv_before="$(server_pid)"
        install -d -o tabularr -g tabularr "$DATA_ROOT/runtime" 2>/dev/null
        echo restart >"$DATA_ROOT/runtime/power-intent"
        chown tabularr:tabularr "$DATA_ROOT/runtime/power-intent" 2>/dev/null
        sleep 12
        main_after="$(sctl show -p MainPID --value "$UNIT" 2>/dev/null)"
        srv_after="$(server_pid)"
        if [ "$main_before" != "$main_after" ]; then
            fail "restart intent: the SUPERVISOR pid changed ($main_before -> $main_after) - systemd restarted the unit instead"
        elif [ "$srv_before" = "$srv_after" ]; then
            fail "restart intent: the server pid did not change - the intent was ignored"
        elif service_active; then
            pass "restart intent: server replaced ($srv_before -> $srv_after), supervisor $main_after unchanged"
        else
            fail "restart intent: the unit is no longer active"
        fi
    fi
fi

# T9, the shutdown power intent. It exits 0, stays down and is not resurrected.
#
# The row splits by supervisor rather than by container-ness. Under a quadlet the container
# is systemd's and may not exist once it has exited, because quadlet-generated units run
# podman with --rm, so `podman inspect` after a clean shutdown reports "no such container"
# and a container-shaped assertion turns a correct shutdown into a failure. The unit knows,
# and it answers the same question in the same words the .deb's row uses.
if row T9; then
    if [ "$SHAPE" = docker ]; then
        # Staying down under `restart: unless-stopped` does not mean exited.
        #
        # The reference compose file needs a policy that starts the container at boot,
        # because neither NAS has an autostart of its own and `on-failure` never starts one.
        # That policy also resurrects a container that exited on its own, which is what the
        # Shut down button causes, so the promise is kept a level up: the entrypoint
        # consumes the shutdown record and parks. This row asserts that the app is not
        # serving and does not come back on its own. Asserting `exited:0` would assert the
        # mechanism rather than the promise, and would fail a correct install.
        exec_as_app sh -c 'echo shutdown > /data/runtime/power-intent' 2>/dev/null
        sleep 20
        if app_responds; then
            fail "shutdown intent: the app is still serving 20s after the shutdown intent"
        else
            # Give the restart policy a chance to undo it, then ask again. A single
            # probe cannot tell down from down for a moment.
            sleep 20
            if app_responds; then
                fail "shutdown intent: the app came back on its own - the stay-down record was not honored"
            else
                pass "shutdown intent: the app stopped serving and stayed down for 40s"
            fi
        fi
        # A restarted container answers once its start is through, which took 21.4s on an emulated
        # arm64 guest, so the row waits for it as T3 waits for a first start.
        $(runtime) restart "$CONTAINER" >/dev/null 2>&1
        if [ -n "$(http_status "$(app_port)" 60)" ]; then
            pass "shutdown intent: an explicit start brings it back"
        else
            fail "shutdown intent: an explicit start did NOT bring it back within 60s - the record outlived its one use"
        fi
    elif [ "$SHAPE" = podman ]; then
        exec_as_app sh -c 'echo shutdown > /data/runtime/power-intent' 2>/dev/null
        sleep 15
        state="$(sctl is-active "$UNIT" 2>/dev/null)"
        result="$(sctl show -p Result --value "$UNIT" 2>/dev/null)"
        if [ "$state" = inactive ] && [ "$result" = success ]; then
            pass "shutdown intent: the user unit went inactive with result=success, not restarted"
        elif [ "$state" = active ]; then
            fail "shutdown intent: the unit is still active - Restart=always in the quadlet would do this"
        else
            fail "shutdown intent: expected inactive/success from the user unit, got $state/$result"
        fi
        sctl start "$UNIT" >/dev/null 2>&1
        sleep 10
    else
        echo shutdown >"$DATA_ROOT/runtime/power-intent"
        chown tabularr:tabularr "$DATA_ROOT/runtime/power-intent" 2>/dev/null
        sleep 15
        state="$(sctl is-active "$UNIT" 2>/dev/null)"
        result="$(sctl show -p Result --value "$UNIT" 2>/dev/null)"
        if [ "$state" = inactive ] && [ "$result" = success ]; then
            pass "shutdown intent: unit inactive, result=success, no auto-restart"
        elif [ "$state" = failed ]; then
            fail "shutdown intent: the unit reached FAILED - a clean shutdown was read as a crash"
        else
            fail "shutdown intent: expected inactive/success, got $state/$result"
        fi
        sctl start "$UNIT" >/dev/null 2>&1
        sleep 8
    fi
fi

# T10, the graceful stop budget. A SIGKILL in the log means the drain did not fit.
#
# It splits by supervisor too. `podman stop` on a quadlet's container stops the container
# while systemd still believes the unit is up, so it measures podman's own stop timeout
# rather than the TimeoutStopSec= the quadlet sets, which is the number this row checks.
if row T10; then
    if [ "$SHAPE" = docker ]; then
        start_ts="$(date +%s)"
        $(runtime) stop -t 45 "$CONTAINER" >/dev/null 2>&1
        elapsed="$(( $(date +%s) - start_ts ))"
        if [ "$elapsed" -ge 45 ]; then
            fail "stop budget: the container took ${elapsed}s and was killed at the limit"
        else
            pass "stop budget: stopped cleanly in ${elapsed}s (limit 45)"
        fi
        $(runtime) start "$CONTAINER" >/dev/null 2>&1
        sleep 10
    else
        start_ts="$(date +%s)"
        sctl stop "$UNIT" >/dev/null 2>&1
        elapsed="$(( $(date +%s) - start_ts ))"
        killed="$(jctl -u "$UNIT" -n 40 --no-pager 2>/dev/null | grep -ci 'sigkill\|killing process' || true)"
        if [ "${killed:-0}" -gt 0 ]; then
            fail "stop budget: SIGKILL appears in the journal - the drain was cut short"
        else
            pass "stop budget: stopped in ${elapsed}s with no SIGKILL in the journal"
        fi
        sctl start "$UNIT" >/dev/null 2>&1
        sleep 8
    fi
fi

# T11, an upgrade over a live install keeps the data, the keys and the running state.
if row T11; then
    if is_container; then
        skip "upgrade: a container is replaced rather than upgraded - the volume carries the state, covered by T14"
    elif [ -z "$ARTIFACT" ] || [ ! -f "$ARTIFACT" ]; then
        manual "upgrade: re-install the same artifact over this install and re-run T4/T6 - pass --artifact to automate"
    else
        was_active=no
        service_active && was_active=yes
        before_fp="$(keys_fingerprint)"
        before_stamp="$(payload_stamp)"
        install_artifact
        sleep 10
        after_fp="$(keys_fingerprint)"
        after_stamp="$(payload_stamp)"
        now_active=no
        service_active && now_active=yes
        # The transaction is checked first, then what it did. Every assertion below is
        # satisfied by a package manager that decided it had nothing to do: the keys are
        # unchanged because nothing touched them, and the service is active because nothing
        # stopped it. A row that cannot tell a survived upgrade from an upgrade that never
        # ran is not testing the upgrade. The fingerprint check below and T6's have the same
        # shape, where an unreadable answer fails rather than comparing equal to itself.
        if [ "$before_stamp" = ERROR ] || [ "$after_stamp" = ERROR ]; then
            fail "upgrade: could not stat $APP_DIR/composer.json - cannot tell whether anything was installed"
        elif [ "$before_stamp" = "$after_stamp" ]; then
            fail "upgrade: the payload did not change (inode and ctime identical) - the package manager treated this as 'already installed' and NOTHING was reinstalled, so nothing was tested"
        elif is_error "$before_fp" || is_error "$after_fp"; then
            fail "upgrade: could not fingerprint the keys - nothing was compared"
        elif [ "$before_fp" != "$after_fp" ]; then
            fail "upgrade: the Mercure keys changed ($before_fp -> $after_fp) - every client token is now invalid"
        elif [ "$was_active" != "$now_active" ]; then
            fail "upgrade: running state changed (was active=$was_active, now active=$now_active)"
        else
            pass "upgrade: payload genuinely reinstalled, data root and keys intact, service still active=$now_active"
        fi
    fi
fi

# Each package manager's remove, and its purge or the nearest thing it has. rpm has no purge,
# and pacman's -Rns also removes the dependencies nothing else needs. An .rpm host with zypper
# and no dnf is openSUSE.
rpm_remove_command() {
    if command -v dnf >/dev/null 2>&1 || ! command -v zypper >/dev/null 2>&1; then
        echo 'dnf remove -y tabularr'
    else
        echo 'zypper --non-interactive remove tabularr'
    fi
}
remove_command() {
    case "$SHAPE" in
    deb) echo 'apt-get remove -y tabularr' ;;
    arch) echo 'pacman -R --noconfirm tabularr' ;;
    *) rpm_remove_command ;;
    esac
}
purge_command() {
    case "$SHAPE" in
    deb) echo 'apt-get purge -y tabularr' ;;
    arch) echo 'pacman -Rns --noconfirm tabularr' ;;
    *) rpm_remove_command ;;
    esac
}

# T12 and T13, remove and purge or erase. They are destructive and order-dependent, so they
# are the last rows and they are opt-in. Running them unasked would leave the guest with
# nothing installed and every later row meaningless.
if row T12; then
    if is_container; then
        # A container has no remove and purge split and owns no data root. The volume is
        # the state, and `docker rm` does not touch a named volume.
        skip "remove: containers are removed, not uninstalled; the named volume survives '$(runtime) rm' by definition - the state question is T14"
    else
        manual "remove: run '$(remove_command)' then confirm $DATA_ROOT is intact"
    fi
fi
if row T13; then
    if is_container; then
        skip "purge: no purge stage exists for a container - deleting the volume is an explicit '$(runtime) volume rm', never implied by removal"
    else
        manual "purge: run '$(purge_command)' - $DATA_ROOT must SURVIVE and be announced"
    fi
fi
if row T14; then
    fp="$(keys_fingerprint)"
    if is_error "$fp"; then
        fail "reinstall after remove: could not fingerprint the keys, so a reinstall could not be checked"
    elif is_container; then
        manual "recreate from the same volume: '$(runtime) rm -f $CONTAINER' then run it again with the SAME volume - the fingerprint must return to $fp"
    else
        manual "reinstall after remove: install the artifact again - the fingerprint must return to $fp"
    fi
fi

# T15, crash restart. It kills the server rather than the supervisor, and the manager brings
# it back.
#
# The image has neither pkill nor pgrep, so a `pkill -9 -x frankenphp` inside the container
# exits 127 into /dev/null, nothing dies, and the row is reassured that a server nobody
# disturbed is still answering. PROC_SWEEP above exists for the same reason and says so.
#
# Two things fix that, and only together:
#
#   1. Kill by pid with the shell's own `kill` builtin, which needs no package. The pid
#      comes from server_pid(), which walks /proc. No pid means there is nothing to kill and
#      the row fails rather than proceeding.
#
#   2. Assert on a manager's record of the restart rather than on liveness. Running and
#      answering is equally true of a server that was never killed. systemd's NRestarts and
#      docker's RestartCount increment only when a supervised process died and was brought
#      back.
#
# Two managers can bring the server back. A server that dies before it has listened for 60 s is
# relaunched by run-app.sh itself, as a failed start, and the supervisor keeps running, so
# the unit's or the container's counter does not move. A server that served longer makes the
# supervisor exit, and systemd or the runtime restarts it. The row therefore also accepts
# run-app.sh's own relaunch line, read from the log written since the kill, and says which
# manager brought the server back.
#
# Comparing pids across the restart does not work for containers. The pid namespace starts
# over on every container run, so the replacement frankenphp often lands on the number it
# had before. That comparison is right for a restart within one container run, which is
# T8's, and wrong here.
if row T15; then
    before_pid="$(server_pid)"

    if supervised_by_systemd; then
        restarts_before="$(sctl show -p NRestarts --value "$UNIT" 2>/dev/null)"
    else
        restarts_before="$($(runtime) inspect -f '{{.RestartCount}}' "$CONTAINER" 2>/dev/null)"
    fi
    case "${restarts_before:-x}" in
    '' | *[!0-9]*) restarts_before="" ;;
    esac

    if [ -z "$before_pid" ]; then
        fail "crash restart: could not find the server process, so nothing was killed - the row was not run"
    elif [ -z "$restarts_before" ]; then
        fail "crash restart: could not read the manager's restart counter, so a restart could not be proved"
    else
        kill_epoch="$(date +%s)"
        if is_container; then
            # `kill` is a shell builtin, so every image has it and none has pkill.
            $(runtime) exec "$CONTAINER" sh -c "kill -9 $before_pid" >/dev/null 2>&1
        else
            kill -9 "$before_pid" >/dev/null 2>&1
        fi
        sleep 20

        if supervised_by_systemd; then
            restarts_after="$(sctl show -p NRestarts --value "$UNIT" 2>/dev/null)"
            relaunch_log="$(jctl -u "$UNIT" --since "@$kill_epoch" --no-pager -o cat 2>/dev/null)"
        else
            restarts_after="$($(runtime) inspect -f '{{.RestartCount}}' "$CONTAINER" 2>/dev/null)"
            relaunch_log="$($(runtime) logs --since "$kill_epoch" "$CONTAINER" 2>&1)"
        fi
        case "${restarts_after:-x}" in
        '' | *[!0-9]*) restarts_after="" ;;
        esac
        relaunched="$(echo "$relaunch_log" | grep -m1 '\[run-app\] the server stopped by itself.*starting it again' || true)"

        port="$(app_port)"
        if [ -z "$restarts_after" ]; then
            fail "crash restart: the manager's restart counter became unreadable after the kill"
        elif [ "$restarts_after" -le "$restarts_before" ] && [ -n "$relaunched" ]; then
            if ! service_active; then
                fail "crash restart: run-app.sh relaunched the server but the app is not running"
            elif [ -z "$(http_status "$port" 40)" ]; then
                fail "crash restart: run-app.sh relaunched the server but nothing answered on port $port within 40s"
            else
                pass "crash restart: server pid $before_pid killed before it had listened for 60s, run-app.sh relaunched it (${relaunched#*\[run-app\] }), app answers again"
            fi
        elif [ "$restarts_after" -le "$restarts_before" ]; then
            if is_container; then
                fail "crash restart: the server (pid $before_pid) was killed but the restart count did not move ($restarts_before) - the container has no restart policy. 'docker run' needs --restart on-failure; compose.yaml and the quadlet both set it."
            else
                fail "crash restart: the server (pid $before_pid) was killed but NRestarts did not move ($restarts_before) - the unit did not recover (Restart=on-failure / RestartSec=10?)"
            fi
        elif ! service_active; then
            fail "crash restart: restart count moved ($restarts_before -> $restarts_after) but the app is not running"
        elif [ -z "$(http_status "$port" 40)" ]; then
            fail "crash restart: restarted ($restarts_before -> $restarts_after) but nothing answered on port $port within 40s"
        else
            pass "crash restart: server pid $before_pid killed, restart count $restarts_before -> $restarts_after, app answers again"
        fi
    fi
fi

# T16, the port pre-flight. Four verdicts, one implementation. See OS_TESTING_MATRIX.md row
# M16.
if row T16; then
    if is_container; then
        skip "port pre-flight: not checked for containers - the port is namespaced, and a published-port clash fails loudly in the runtime before the entrypoint exists"
    elif [ ! -x "$FRANKENPHP" ]; then
        manual "port pre-flight: nothing installed to run bin/check-port.php with"
    else
        # The app is holding its port, so the checker reports it held. That is the
        # mutation check: a port checker that finds nothing passes every install and is
        # worthless when it matters.
        TABULARR_DATA_DIR="$DATA_ROOT" "$FRANKENPHP" php-cli "$APP_DIR/bin/check-port.php" --wait-seconds=2 >/dev/null 2>&1
        status=$?
        if [ "$status" = 3 ]; then
            pass "port pre-flight: correctly reports the running app's own port as held (exit 3)"
        elif [ "$status" = 0 ]; then
            fail "port pre-flight: reported CLEAR while the app is listening - the check cannot see a held port"
        elif [ "$status" = 2 ]; then
            fail "port pre-flight: could not read the TCP listener table (exit 2)"
        else
            fail "port pre-flight: unexpected exit $status"
        fi
    fi
fi

# Whether this is an EL8 or EL9 machine, by the rule bin/tool-report.php applies: VERSION_ID
# 8 or 9, and ID rhel or an ID_LIKE that names rhel. OS_RELEASE_FILE moves the file for a test.
rpm_is_el() {
    (
        os_release="${OS_RELEASE_FILE:-/etc/os-release}"
        [ -r "$os_release" ] || exit 1
        . "$os_release"
        case "${VERSION_ID%%.*}" in 8 | 9) ;; *) exit 1 ;; esac
        [ "${ID:-}" = rhel ] && exit 0
        case " ${ID_LIKE:-} " in *" rhel "*) exit 0 ;; esac
        exit 1
    )
}

# A dnf log and its rotations, oldest first, so the last entry in the stream is the newest.
# DNF_LOG_DIR moves the folder for a test.
rpm_dnf_logs() {
    for n in 4 3 2 1; do
        [ -f "${DNF_LOG_DIR:-/var/log}/$1.$n" ] && printf '%s\n' "${DNF_LOG_DIR:-/var/log}/$1.$n"
    done
    [ -f "${DNF_LOG_DIR:-/var/log}/$1" ] && printf '%s\n' "${DNF_LOG_DIR:-/var/log}/$1"
    return 0
}

# What tabularr's %posttrans printed, one line per printed line, from dnf 5's log.
#
# dnf 5 logs a scriptlet's output as `INFO [scriptlet] <text>` entries between the RPM
# callback lines that start and stop it. It reads the pipe in chunks and logs each chunk's
# pieces, so a printed line that straddles two chunks arrives as two entries, "  dnf insta"
# and "ll ffmpeg", measured on Fedora 44's dnf 5.4.1. Every line the reports print is empty,
# starts with two spaces, or is a rule of dashes, so a piece that is none of these continues the
# one before it.
rpm_dnf5_posttrans_output() {
    rpm_dnf_logs dnf5.log | while IFS= read -r log; do cat "$log" 2>/dev/null; done |
        awk '
            /RPM callback start %posttrans scriptlet "tabularr-/ { inside = 1; line = ""; held = 0; next }
            /RPM callback stop %posttrans scriptlet "tabularr-/ {
                if (held) print line
                inside = 0; held = 0; next
            }
            inside && /INFO \[scriptlet\] / {
                piece = $0
                sub(/^.*INFO \[scriptlet\] /, "", piece)
                starts = piece == "" || piece == " " || piece ~ /^  / || piece ~ /^-----/ || piece ~ /^\[tabularr\]/
                if (held && !starts) { line = line piece; next }
                if (held) print line
                line = piece; held = 1
            }'
}

# The newest media tools report in lines an installer printed, which PackageToolReport::lines()
# words. It starts at its first sentence and ends at the closing report's rule, so the last one in
# the stream is the newest.
media_tools_report() {
    awk '/^ *(A media tool is|Some media tools are) missing\. / { report = ""; inside = 1 }
        /^----------/ { inside = 0 }
        inside { report = report $0 "\n" }
        END { printf "%s", report }'
}

# Whether report $1 names the binary $2 on a row of its own and an install command $3 that takes
# the package $4.
report_names_tool() {
    printf '%s\n' "$1" | grep -Eq "^    $2  +[a-z]" &&
        printf '%s\n' "$1" | grep -Eq "^    sudo $3(.* | )$4( |\$)"
}

# The newest media tools report %posttrans printed, with the package manager's own prefix
# removed. dnf 4, which EL8 and EL9 run, logs whole lines to dnf.rpm.log. dnf 5, which Fedora
# runs, logs pieces to dnf5.log. A machine carries one or the other.
rpm_install_report() {
    {
        rpm_dnf_logs dnf.rpm.log | while IFS= read -r log; do cat "$log" 2>/dev/null; done |
            sed 's/^[0-9][^ ]* [A-Z]* //'
        rpm_dnf5_posttrans_output
    } | media_tools_report
}

# The newest media tools report the .deb's postinst printed, from apt's terminal log, with the
# carriage returns removed. Rotated logs are read oldest first, so the last report in the
# stream is the newest. Only lines the report prints are read, never the tool names alone,
# because apt's own "Suggested packages:" lines name them on any install.
deb_install_report() {
    {
        for log in $(ls -rv /var/log/apt/term.log.*.gz 2>/dev/null); do
            zcat "$log" 2>/dev/null
        done
        cat /var/log/apt/term.log 2>/dev/null
    } | tr -d '\r' | media_tools_report
}

# Whether this report says HostPackageManager has no measured commands for this host, the
# sentence its $otherwise prints through PackageToolReport::lines() when
# HostDistribution::fromOsRelease() answers Uncovered. EL10 is Uncovered until its own
# commands are measured, and so is any other rpm host nothing here has seen.
rpm_report_uncovered() {
    printf '%s\n' "$1" | tr '\n' ' ' | tr -s ' ' | grep -q 'Tabularr has no commands for '
}

# The arguments dnf 5 was launched with for the newest transaction that ran tabularr's
# %posttrans, as dnf5.log records them. Empty under dnf 4.
rpm_install_arguments() {
    rpm_dnf_logs dnf5.log | while IFS= read -r log; do cat "$log" 2>/dev/null; done |
        awk '
            /--- DNF5 launched with arguments: / {
                launched = $0
                sub(/^.*--- DNF5 launched with arguments: /, "", launched)
                sub(/ ---$/, "", launched)
                next
            }
            /RPM callback start %posttrans scriptlet "tabularr-/ { installed = launched }
            END { print installed }'
}

# Whether dnf left out weak dependencies for the install, and why, or nothing when it kept
# them. The transaction's own `--setopt` decides when it carries one, and dnf's main
# configuration otherwise. A dnf that cannot dump its configuration counts as on, which is
# dnf's default.
rpm_weak_dependencies_off() {
    arguments="$(rpm_install_arguments)"
    case "$arguments" in
    *install_weak_deps=[Ff]alse* | *install_weak_deps=0* | *install_weak_deps=[Nn]o*)
        echo "the install ran with --setopt=install_weak_deps off ($arguments)"
        return 0
        ;;
    *install_weak_deps=*) return 0 ;;
    esac
    configured="$(dnf --dump-main-config 2>/dev/null | sed -n 's/^install_weak_deps *= *//p' | head -1)"
    case "$configured" in
    0 | [Ff]alse | [Nn]o) echo "dnf's configuration sets install_weak_deps=$configured" ;;
    esac
    return 0
}

# Every tool in $1, a space-separated list of missing binaries, that report $2 does not name
# with both its row and a "dnf install" line for its package.
rpm_unnamed_tools() {
    unnamed=""
    for tool in $1; do
        case "$tool" in
        mkvmerge) package=mkvtoolnix ;;
        inotifywait) package=inotify-tools ;;
        *) package="$tool" ;;
        esac
        report_names_tool "$2" "$tool" 'dnf install' "$package" || unnamed="$unnamed$tool "
    done
    printf '%s' "$unnamed"
}

# Whether this is openSUSE, by the rule bin/tool-report.php applies: ID opensuse-leap or
# opensuse-tumbleweed.
rpm_is_opensuse() {
    (
        [ -r /etc/os-release ] || exit 1
        . /etc/os-release
        case "${ID:-}" in opensuse-leap | opensuse-tumbleweed) exit 0 ;; esac
        exit 1
    )
}

# zypper's history and its rotations, oldest first. libzypp writes a scriptlet's output there
# as `# <line>` after the header `# <date> %posttrans(<package>) script output:`, measured on
# Leap 15.6, Leap 16.0 and Tumbleweed. ZYPP_HISTORY moves the file for a test.
zypper_history() {
    history="${ZYPP_HISTORY:-/var/log/zypp/history}"
    for log in $(ls -rv "$history"-* 2>/dev/null); do
        case "$log" in
        *.xz) xzcat "$log" 2>/dev/null ;;
        *.gz) zcat "$log" 2>/dev/null ;;
        *) cat "$log" 2>/dev/null ;;
        esac
    done
    cat "$history" 2>/dev/null
    return 0
}

# The newest media tools report tabularr's %posttrans printed under zypper, with zypper's own
# prefix removed.
rpm_zypper_install_report() {
    zypper_history | sed -n 's/^# \{0,1\}//p' | media_tools_report
}

# Whether zypper left out weak dependencies for the newest tabularr install, and why, or
# nothing when it kept them. The transaction's own flag decides when it carries one, and
# solver.onlyRequires otherwise, which openSUSE's cloud images set: in zypp.conf on Leap and in
# a zypp.conf.d file on Tumbleweed. The value read last wins.
rpm_zypper_recommends_off() {
    arguments="$(zypper_history | awk -F'|' '
        $2 == "command" { launched = $4 }
        $2 == "install" && $3 == "tabularr" { installed = launched }
        END { print installed }')"
    case "$arguments" in
    *"'--no-recommends'"*)
        echo "the install ran with --no-recommends"
        return 0
        ;;
    *"'--recommends'"*) return 0 ;;
    esac
    only=""
    from=""
    main=/etc/zypp/zypp.conf
    [ -f "$main" ] || main=/usr/etc/zypp/zypp.conf
    for conf in "$main" /usr/etc/zypp/zypp.conf.d/*.conf /etc/zypp/zypp.conf.d/*.conf; do
        [ -f "$conf" ] || continue
        value="$(sed -n 's/^[[:space:]]*solver\.onlyRequires[[:space:]]*=[[:space:]]*\([A-Za-z0-9]*\).*/\1/p' "$conf" | tail -1)"
        if [ -n "$value" ]; then
            only="$value"
            from="$conf"
        fi
    done
    case "$only" in
    [Tt]rue | 1 | [Yy]es) echo "solver.onlyRequires = $only in $from" ;;
    esac
    return 0
}

# Every tool in $1 that report $2 does not name with both its row and a "zypper install" line for
# its package.
rpm_zypper_unnamed_tools() {
    unnamed=""
    for tool in $1; do
        case "$tool" in
        mkvmerge) package=mkvtoolnix ;;
        inotifywait) package=inotify-tools ;;
        *) package="$tool" ;;
        esac
        report_names_tool "$2" "$tool" 'zypper install' "$package" || unnamed="$unnamed$tool "
    done
    printf '%s' "$unnamed"
}

# T17, the media tools, per shape.
#
# The row asks whether this installation kept the package's promise about the tools, which
# is that a tool is present or named. The four tools are `Recommends:` rather than
# `Depends:`, because the .rpm can never depend on ffmpeg, which comes from RPM Fusion, so
# `Depends:` would fork the tool policy per package shape, and an appliance that sets
# `APT::Install-Recommends "false"` is expressing an admin preference a package has no
# business overriding. Absence is a failure only when it is also a surprise.
if row T17; then
    missing=""
    for tool in ffmpeg mediainfo mkvmerge; do
        if is_container; then
            $(runtime) exec "$CONTAINER" sh -c "command -v $tool" >/dev/null 2>&1 || missing="$missing$tool "
        else
            command -v "$tool" >/dev/null 2>&1 || missing="$missing$tool "
        fi
    done
    if is_container; then
        if [ -z "$missing" ]; then
            pass "media tools: all three present in the image"
        else
            fail "media tools: missing from the image ($missing) - the Dockerfile installs them, so this is a regression"
        fi
    elif [ "$SHAPE" = arch ]; then
        # pacman installs no optional dependency, so after a fresh install every tool is
        # missing by design. The row requires that the install report named each missing
        # binary, and its package on the pacman line, which is the promise this shape keeps
        # instead of installing them. It passes outright once that line has been run.
        command -v inotifywait >/dev/null 2>&1 || missing="${missing}inotifywait "
        if [ -z "$missing" ]; then
            pass "media tools: all four present"
        else
            report="$(arch_install_log | media_tools_report)"
            unnamed=""
            for tool in $missing; do
                case "$tool" in
                mkvmerge) package=mkvtoolnix-cli ;;
                inotifywait) package=inotify-tools ;;
                *) package="$tool" ;;
                esac
                report_names_tool "$report" "$tool" 'pacman -Syu --needed' "$package" || unnamed="$unnamed$tool "
            done
            if [ -z "$report" ]; then
                fail "media tools: missing ${missing}- and no install report in /var/log/pacman.log"
            elif [ -n "$unnamed" ]; then
                fail "media tools: missing ${missing}- the install report did not name ${unnamed}with a pacman -Syu --needed line"
            else
                pass "media tools: missing ${missing}- EXPECTED, because pacman installs no optional dependency, and the install report named each one with its pacman line. NOTE: enrichment and processing stay idle until that command runs"
            fi
        fi
    elif [ "$SHAPE" = rpm ] && rpm_is_opensuse; then
        # openSUSE, where zypper keeps the install report in its history. ffmpeg comes from
        # Packman, so the package does not recommend it. mediainfo, mkvtoolnix and
        # inotify-tools are Recommends from the base repositories, so they are absent only when
        # recommends were off for the install, as the cloud images set them.
        command -v inotifywait >/dev/null 2>&1 || missing="${missing}inotifywait "
        if [ -z "$missing" ]; then
            pass "media tools: all four present"
        else
            report="$(rpm_zypper_install_report)"
            unnamed="$(rpm_zypper_unnamed_tools "$missing" "$report")"
            recommends_off="$(rpm_zypper_recommends_off)"
            if [ -z "$report" ]; then
                fail "media tools: missing ${missing}- and no install report in /var/log/zypp/history. Installed with 'rpm -i' instead of 'zypper install ./x.rpm'?"
            elif [ -n "$unnamed" ]; then
                fail "media tools: missing ${missing}- the install report did not name ${unnamed}with a zypper install line"
            elif [ "$missing" = 'ffmpeg ' ]; then
                pass "media tools: mediainfo, mkvmerge and inotifywait present; ffmpeg absent is EXPECTED on openSUSE (Packman), and the install report named it with its zypper lines"
            elif [ -n "$recommends_off" ]; then
                pass "media tools: missing ${missing}- EXPECTED on this host: $recommends_off, and the install report named each one with a zypper install line. NOTE: enrichment and processing stay idle until those commands run"
            else
                fail "media tools: missing ${missing}- the install report named them, but recommends were on for the install, so zypper should have pulled in mediainfo, mkvtoolnix and inotify-tools"
            fi
        fi
    elif [ "$SHAPE" = rpm ] && rpm_is_el; then
        # EL8 and EL9 carry none of the four tools in their base repositories, so any of them
        # may be missing after a fresh install. The row requires that %posttrans named each
        # missing binary and the package that ships it, in the report dnf 4 keeps in
        # dnf.rpm.log. It passes once the report's commands have run, because then nothing is
        # missing.
        command -v inotifywait >/dev/null 2>&1 || missing="${missing}inotifywait "
        if [ -z "$missing" ]; then
            pass "media tools: all four present"
        else
            report="$(rpm_install_report)"
            unnamed="$(rpm_unnamed_tools "$missing" "$report")"
            if [ -z "$report" ]; then
                fail "media tools: missing ${missing}- and no install report in /var/log/dnf.rpm.log* or /var/log/dnf5.log*. Installed with 'rpm -i' instead of 'dnf install ./x.rpm'?"
            elif [ -n "$unnamed" ]; then
                fail "media tools: missing ${missing}- the install report did not name ${unnamed}with a dnf install line"
            else
                pass "media tools: missing ${missing}- EXPECTED on EL8 and EL9 until the install report's commands run, and the report named each one with its repository and a dnf install line"
            fi
        fi
    elif [ "$SHAPE" = rpm ] && rpm_report_uncovered "$(rpm_install_report)"; then
        # An rpm host HostPackageManager has not measured commands for, EL10 among them. The
        # package names what is missing and says it has no commands for this host, rather
        # than a dnf install line nothing here proved works. The row passes once the report
        # named every missing tool on a row of its own and said so.
        command -v inotifywait >/dev/null 2>&1 || missing="${missing}inotifywait "
        if [ -z "$missing" ]; then
            pass "media tools: all four present"
        else
            report="$(rpm_install_report)"
            unnamed=""
            for tool in $missing; do
                printf '%s\n' "$report" | grep -Eq "^    $tool  +[a-z]" || unnamed="$unnamed$tool "
            done
            if [ -z "$report" ]; then
                fail "media tools: missing ${missing}- and no install report in /var/log/dnf.rpm.log* or /var/log/dnf5.log*. Installed with 'rpm -i' instead of 'dnf install ./x.rpm'?"
            elif [ -n "$unnamed" ]; then
                fail "media tools: missing ${missing}- the install report did not name ${unnamed}on a row of its own"
            else
                pass "media tools: missing ${missing}- EXPECTED on this host, which the app has no measured install commands for, and the install report named each one and said so. NOTE: install them by hand, or set explicit paths in Settings → Media Tools"
            fi
        fi
    elif [ "$SHAPE" = rpm ]; then
        # Fedora, where dnf 5 keeps the install report in dnf5.log. Every missing tool has to
        # be named there with a dnf install line, and then two absences are expected. ffmpeg
        # is not in the distribution and comes from RPM Fusion, so the package does not
        # recommend it. mediainfo and mkvtoolnix are Recommends, so they are absent only when
        # weak dependencies were off for the install, which is the .deb row's third verdict
        # in dnf's words.
        if [ -z "$missing" ]; then
            pass "media tools: all three present"
        else
            report="$(rpm_install_report)"
            unnamed="$(rpm_unnamed_tools "$missing" "$report")"
            weak_off="$(rpm_weak_dependencies_off)"
            if [ -z "$report" ]; then
                fail "media tools: missing ${missing}- and no install report in /var/log/dnf5.log* or /var/log/dnf.rpm.log*. Installed with 'rpm -i' instead of 'dnf install ./x.rpm'?"
            elif [ -n "$unnamed" ]; then
                fail "media tools: missing ${missing}- the install report did not name ${unnamed}with a dnf install line"
            elif [ "$missing" = 'ffmpeg ' ]; then
                pass "media tools: mediainfo+mkvmerge present; ffmpeg absent is EXPECTED on this family (RPM Fusion), and the install report named it with its dnf install lines"
            elif [ -n "$weak_off" ]; then
                pass "media tools: missing ${missing}- EXPECTED on this host: $weak_off, and the install report named each one with a dnf install line. NOTE: enrichment and processing stay idle until those commands run"
            else
                fail "media tools: missing ${missing}- the install report named them, but weak dependencies were on for the install, so dnf should have pulled in mediainfo and mkvtoolnix"
            fi
        fi
    elif [ -z "$missing" ]; then
        pass "media tools: all three present (installed with apt, so Recommends were honored)"
    else
        # The third verdict.
        #
        # OpenMediaVault ships /etc/apt/apt.conf.d/99openmediavault-norecommends, so
        # `apt-get install ./tabularr.deb`, the documented command, lands with none of the four
        # tools. That answer is knowable here rather than MANUAL: the appliance turned
        # Recommends off, and the install report named every tool it cost.
        #
        # Both conditions have to hold. Recommends being off explains the absence, and the
        # install report naming the tools is the promise being kept. Either one alone fails,
        # because an install that loses its tools without saying so looks identical to one
        # that reports them.
        recommends_off=no
        if command -v apt-config >/dev/null 2>&1; then
            case "$(apt-config dump APT::Install-Recommends 2>/dev/null | tr 'A-Z' 'a-z')" in
            *'"false"'*) recommends_off=yes ;;
            esac
        fi

        # Whether the install said so. postinst prints its report through apt's terminal
        # log, which is where an operator's scrollback comes from. Rotated logs are searched
        # too, because a guest that has run apt a few times since the install still holds
        # the evidence outside term.log. Each missing binary must have a row in the report, and
        # its package be on an "apt install" line.
        report="$(deb_install_report)"
        named=no
        if [ -n "$report" ]; then
            named=yes
            for tool in $missing; do
                case "$tool" in
                mkvmerge) package=mkvtoolnix ;;
                *) package="$tool" ;;
                esac
                report_names_tool "$report" "$tool" 'apt install' "$package" || named=no
            done
        fi

        if [ "$recommends_off" = yes ] && [ "$named" = yes ]; then
            pass "media tools: missing ${missing}- EXPECTED on this host: it sets APT::Install-Recommends false, and the install report named the packages and the apt install line that fixes it. NOTE: enrichment and processing stay idle until that command is run"
        elif [ "$recommends_off" = yes ]; then
            fail "media tools: missing ${missing}- this host sets APT::Install-Recommends false, which explains the absence, but no install report named each one with an apt install line (looked in /var/log/apt/term.log*). Silently toolless is the failure this row exists to catch"
        elif [ "$named" = yes ]; then
            fail "media tools: missing ${missing}- the install report named them, but Recommends are ENABLED here, so apt should have pulled them in. Installed with 'dpkg -i' instead of 'apt install ./x.deb'?"
        else
            fail "media tools: missing ${missing}- Recommends are enabled here and no install report named them. Either apt did not resolve them, or postinst's closing report never ran"
        fi
    fi
fi

# Rows this harness cannot decide.
#
# They are printed rather than omitted. Reboot persistence is the one thing the WSL rig
# could not test and the reason the lab runs real virtual machines, and a harness that
# did not mention it would recreate the blind spot the VMs exist to close.
if row T18; then
    if [ "$SHAPE" = podman ]; then
        linger="$(loginctl show-user "$(id -un)" --property=Linger --value 2>/dev/null)"
        if [ "$linger" = yes ]; then
            pass "linger: enabled for $(id -un) - the user manager survives logout"
        else
            fail "linger: NOT enabled - run 'loginctl enable-linger $(id -un)' or the app dies at logout and never starts at boot"
        fi
    else
        skip "linger: only meaningful for rootless podman"
    fi
fi
if row T19; then
    manual "reboot persistence: reboot this guest, then re-run --rows T3,T4 - nothing else proves the app comes back on its own"
fi
# T20, the desktop metadata: the four files that make the package an application rather than
# a set of files. Nothing else in this harness touches them and their failure mode is
# silent. A menu entry whose Exec= resolves to nothing does nothing when clicked, and a
# metainfo naming a .desktop that is not there produces a software-center entry with no
# launch button. Neither is logged.
#
# The launcher is executed rather than merely found. `install -m 0755` on a file that is not
# a shell script still produces a present, executable path, and the row exists to show that
# clicking the menu entry does something. TABULARR_URL short-circuits the port lookup,
# so this asks about the script rather than about the running app, and the opener list is
# allowed to come up empty on a headless guest, where exit 1 with the address on stderr is
# the script working.
if row T20; then
    if is_container; then
        skip "desktop metadata: an image has no desktop session to install a menu entry into"
    else
        missing=""
        for f in /usr/share/applications/com.tabularr.tabularr.desktop \
            /usr/share/metainfo/com.tabularr.tabularr.metainfo.xml \
            /usr/share/icons/hicolor/16x16/apps/com.tabularr.tabularr.png \
            /usr/share/icons/hicolor/256x256/apps/com.tabularr.tabularr.png \
            /usr/share/icons/hicolor/scalable/apps/com.tabularr.tabularr.svg \
            /usr/bin/tabularr-ui; do
            [ -e "$f" ] || missing="$missing $f"
        done

        if [ -n "$missing" ]; then
            fail "desktop metadata: not installed:$missing"
        elif [ ! -x /usr/bin/tabularr-ui ]; then
            fail "desktop metadata: /usr/bin/tabularr-ui is not executable - the menu entry would do nothing"
        else
            launcher_out="$(TABULARR_URL=http://verify.invalid:1/ /usr/bin/tabularr-ui 2>&1 || true)"
            if echo "$launcher_out" | grep -q 'verify.invalid:1'; then
                pass "desktop metadata: entry, metainfo, icon and a launcher that runs and resolves its address"
            elif [ -z "$launcher_out" ]; then
                # It found an opener and handed the address over. Also correct.
                pass "desktop metadata: entry, metainfo, icon and a launcher that ran and opened its address"
            else
                fail "desktop metadata: the launcher ran but said something unexpected: $launcher_out"
            fi
        fi
    fi
fi

# T21, the image runs as a uid other than the one it was built with.
#
# TrueNAS SCALE's convention is uid 568 and its Apps UI offers a "run as" field, and
# Synology, Unraid and every compose file with a `user:` line do the same. An image that
# renders the Caddyfile into a /app owned by uid 1000 can only be uid 1000, and a
# `user: 568:568` container then dies at the render step while the operator sees
# `restart: on-failure` repeating one FATAL line.
#
# The row uses 568 with a /data owned by 568, because the pair is the promise: run as
# whoever owns the data and it works. Any uid with root-owned data does not work, and the
# entrypoint says so. A probe that mounted a world-writable /data would pass without proving
# anything about ownership.
#
# It uses its own container name and its own data directory rather than $CONTAINER or the
# real /data. A probe that reused either would be testing, and could damage, the
# installation the other rows are measuring.
if row T21; then
    if ! is_container; then
        skip "run-as-any-uid: a package installs a service that runs as its own account; this is the container question"
    elif [ "$(id -u)" != 0 ]; then
        # chown to a uid this user does not own needs root. Say so rather than passing.
        manual "run-as-any-uid: needs root to create a 568-owned data directory - re-run this row with sudo"
    else
        probe_name="${CONTAINER}-uid568-probe"
        probe_data="$(probe_mktemp)"
        host_chown 568:568 "$probe_data"
        chmod 0750 "$probe_data"

        desktop_reach "$probe_data"
        $(runtime) rm -f "$probe_name" >/dev/null 2>&1

        probe_out=""
        if $(runtime) run -d --name "$probe_name" --user 568:568 \
            -v "$probe_data:/data" -p 7699:7676 "$IMAGE" >/dev/null 2>&1; then
            # The supervisor line is the proof, because it is printed after provision and
            # after the Caddyfile render. It is polled rather than slept on, because a fixed
            # sleep is either flaky or slow and this settles in about a second.
            waited=0
            while [ "$waited" -lt 30 ]; do
                probe_out="$($(runtime) logs "$probe_name" 2>&1 || true)"
                case "$probe_out" in
                *"starting Tabularr"* | *FATAL*) break ;;
                esac
                waited=$((waited + 1))
                sleep 1
            done

            probe_uid="$($(runtime) exec "$probe_name" id -u 2>/dev/null || echo '?')"
            probe_state="$($(runtime) inspect -f '{{.State.Running}}' "$probe_name" 2>/dev/null || echo unknown)"

            case "$probe_out" in
            *FATAL*)
                fail "run-as-any-uid: a 568:568 container with a 568-owned /data refused to start: $(echo "$probe_out" | grep FATAL | head -1)"
                ;;
            *"starting Tabularr"*)
                if [ "$probe_state" = true ] && [ "$probe_uid" = 568 ]; then
                    pass "run-as-any-uid: image started as uid 568 with a 568-owned /data, provisioned and rendered its Caddyfile, and is running - nothing needs uid 1000"
                else
                    fail "run-as-any-uid: reached the supervisor but the container is running=$probe_state as uid $probe_uid (expected true / 568)"
                fi
                ;;
            *)
                fail "run-as-any-uid: a 568:568 container never reached the supervisor within 30s. Last output: $(echo "$probe_out" | tail -3 | tr '\n' ' ')"
                ;;
            esac
        else
            fail "run-as-any-uid: could not start a probe container from $IMAGE as 568:568"
        fi

        $(runtime) rm -f "$probe_name" >/dev/null 2>&1
        rm -rf "$probe_data"
    fi
fi

# T22 to T25, PUID and PGID.
#
# Four rows for one feature, because it has four ways of being wrong and three of them are
# silent:
#
#   T22  setting nothing changes nothing, which is the regression the feature could cause
#   T23  the ids are adopted and the app can write beside media owned by them, which is the
#        NAS failure the feature exists to fix
#   T24  ids that do not match the media fail out loud, which is the failure that would
#        otherwise be silent
#   T25  a library mounted inside the data root is never chowned, which is the
#        catastrophe the feature must not enable
#
# Each builds its own container, its own data root and its own media directory, and touches
# neither $CONTAINER nor the real /data. A probe that reused either would be testing, and
# could damage, the installation the other rows are measuring.
#
# 3000:3000 is the uid and gid of the share account in the TrueNAS measurement that produced
# this work, where a scan as uid 568 indexed nothing and a write could not have landed
# either. See docs/PACKAGING.md "Running it on a NAS".

# The log line every successful start prints, or the FATAL in its place. It is polled rather
# than slept on, because it settles in about a second and a fixed sleep is either flaky or
# slow.
probe_wait_for_start() {
    probe_waited=0
    probe_log=""
    while [ "$probe_waited" -lt 45 ]; do
        probe_log="$($(runtime) logs "$1" 2>&1 || true)"
        case "$probe_log" in
        *"starting Tabularr"* | *FATAL*) break ;;
        esac
        probe_waited=$((probe_waited + 1))
        sleep 1
    done
    echo "$probe_log"
}

# The uid the server process is running as, read from /proc rather than from anything the
# container was asked to do. The image has neither ps nor pgrep, as PROC_SWEEP says, and
# /proc/<pid> is owned by the process's uid, so stat answers it.
probe_app_uid() {
    # The supervisor prints its line before it execs the server, and on a slow host, an
    # emulated arm64 guest measured 5 s, the server process does not exist yet when the line
    # appears. The sweep is retried for 30 s rather than read once.
    probe_pid=""
    probe_tries=0
    while [ "$probe_tries" -lt 30 ]; do
        probe_pid="$($(runtime) exec "$1" sh -c "$PROC_SWEEP" 2>/dev/null)"
        [ -n "$probe_pid" ] && break
        probe_tries=$((probe_tries + 1))
        sleep 1
    done
    if [ -z "$probe_pid" ]; then
        echo ''
        return
    fi
    $(runtime) exec "$1" stat -c '%u' "/proc/$probe_pid" 2>/dev/null || echo ''
}

# Writes two consecutive identical cues, which Merge Duplicate Cues merges into one spanning
# 00:00:01,000 to 00:00:03,000, plus a third the fixer leaves alone. It is deterministic so
# the row can tell an app that could not write from an app that had nothing to write, which
# a fixer that leaves a clean file alone would report as the same thing.
#
# The file carries an old date. A task puts off a file modified in the last two minutes,
# because another program may still be writing it, and that is no error.
probe_write_srt() {
    printf '1\n00:00:01,000 --> 00:00:02,000\nHello there\n\n2\n00:00:02,000 --> 00:00:03,000\nHello there\n\n3\n00:00:04,000 --> 00:00:05,000\nSomething else entirely\n\n' >"$1"
    touch -t 202601010000 "$1"
}

# Turns library writes on in a probe container's own data root, as the given uid:gid.
#
# A fresh install keeps the library read only until the user allows file changes, and a task
# honors that. Without this every write probe reports "Library Access is read only", and the
# row measures the setting rather than the ids. The data root is the probe's throwaway one,
# never the install's. The script travels through `cat` because php-cli cannot read
# /dev/stdin, as config_json() says.
probe_allow_library_writes() {
    printf '%s\n' '<?php' \
        '$p = "/data/config.json";' \
        '$c = json_decode((string) file_get_contents($p), true);' \
        'if (!is_array($c)) { exit(1); }' \
        '$c["global_config"]["library_read_only"] = false;' \
        'exit(file_put_contents($p, json_encode($c, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)) === false ? 1 : 0);' \
        | $(runtime) exec -i -u "$2" "$1" sh -c 'cat > /tmp/allow-library-writes.php' 2>/dev/null
    $(runtime) exec -u "$2" "$1" /usr/local/bin/frankenphp php-cli /tmp/allow-library-writes.php >/dev/null 2>&1
}

# Runs Fix Subtitle Files on /media in a probe container, as the given uid:gid, and prints
# what the run said. The probe has no library, so --outside-library makes /media a work folder.
# The folder is named rather than the file, because a folder the account cannot open is what
# these rows look for. Merge Duplicates Only merges nothing on its own, so the run turns on
# Merge Duplicate Cues too, and Merge Duplicate Cues does nothing while its master switch,
# Merge and Split Cues, is off, which it is by default, so the run turns that on as well.
probe_fix_srt() {
    $(runtime) exec -u "$2" "$1" /usr/local/bin/frankenphp php-cli /app/bin/run.php \
        --run fix-subtitle-files --dir /media --outside-library \
        --option modify_lines=true \
        --option only_merge_duplicate=true --option merge_repeating_lines=true \
        --option clean_first=false 2>&1 || true
}

# T22, the default: nothing set and nothing changed.
#
# The regression row. PUID and PGID default to the ids the image was built with, so a
# container that sets neither has the same uid and the same data-root ownership as one built
# without the remap, and performs no remap.
if row T22; then
    if ! is_container; then
        skip "default ids: PUID/PGID is the container's question; a package runs as its own service account"
    else
        probe_name="${CONTAINER}-puid-default-probe"
        $(runtime) rm -f "$probe_name" >/dev/null 2>&1

        if $(runtime) run -d --name "$probe_name" -p 7691:7676 "$IMAGE" >/dev/null 2>&1; then
            probe_out="$(probe_wait_for_start "$probe_name")"
            probe_uid="$(probe_app_uid "$probe_name")"
            probe_owner="$($(runtime) exec "$probe_name" stat -c '%u:%g' /data 2>/dev/null || echo '?')"

            case "$probe_out" in
            *FATAL*)
                fail "default ids: a container with no PUID/PGID refused to start: $(echo "$probe_out" | grep FATAL | head -1)"
                ;;
            *"starting Tabularr"*)
                if [ "$probe_uid" != 1000 ] || [ "$probe_owner" != "1000:1000" ]; then
                    fail "default ids: expected the server as uid 1000 with /data owned 1000:1000, got uid ${probe_uid:-none} and /data $probe_owner"
                elif echo "$probe_out" | grep -q 'as PUID and PGID ask'; then
                    fail "default ids: nothing asked for a remap and the entrypoint performed one: $(echo "$probe_out" | grep 'as PUID and PGID ask' | head -1)"
                else
                    pass "default ids: no PUID/PGID, no remap, server runs as uid 1000 on a 1000:1000 /data - unchanged from the image before this feature"
                fi
                ;;
            *)
                fail "default ids: never reached the supervisor within 45s. Last output: $(echo "$probe_out" | tail -3 | tr '\n' ' ')"
                ;;
            esac
        else
            fail "default ids: could not start a probe container from $IMAGE"
        fi

        $(runtime) rm -f "$probe_name" >/dev/null 2>&1
    fi
fi

# T23, the row this feature was built for.
#
# Media owned by a host account the container knows nothing about, 3000:3000 and
# group-writable, a data root that arrives owned by root, which is the state a freshly
# created NAS host path is in, and PUID and PGID naming that account. The app ends up
# running as that account, the data root changes hands, and a subtitle sidecar written back
# into the media directory lands owned by 3000:3000.
#
# The write goes through the app's own writer, a Fix Subtitle Files run started with
# bin/run.php, rather than through a shell redirect. A `touch` would prove the uid can write
# and nothing about the code path that failed on the NAS.
if row T23; then
    if ! is_container; then
        skip "PUID/PGID: the container's question"
    elif [ "$(id -u)" != 0 ]; then
        manual "PUID/PGID: needs root to create host directories owned by 3000:3000 - re-run this row with sudo"
    else
        probe_name="${CONTAINER}-puid-adopt-probe"
        probe_data="$(probe_mktemp)"
        probe_media="$(probe_mktemp)"

        # The data root stays root-owned, because taking it over is half of what PUID
        # buys and it is the state a freshly created NAS host path arrives in.
        chmod 0755 "$probe_data"
        probe_write_srt "$probe_media/probe.srt"
        host_chown 3000:3000 "$probe_media"
        chmod 0770 "$probe_media"
        chmod 0660 "$probe_media/probe.srt"

        desktop_reach "$probe_data" "$probe_media"
        $(runtime) rm -f "$probe_name" >/dev/null 2>&1

        if $(runtime) run -d --name "$probe_name" -e PUID=3000 -e PGID=3000 \
            -v "$probe_data:/data" -v "$probe_media:/media" -p 7692:7676 "$IMAGE" >/dev/null 2>&1; then
            probe_out="$(probe_wait_for_start "$probe_name")"
            probe_uid="$(probe_app_uid "$probe_name")"
            probe_owner="$(host_ids "$probe_data")"

            case "$probe_out" in
            *FATAL*)
                fail "PUID/PGID: a PUID=3000 container refused to start: $(echo "$probe_out" | grep FATAL | head -1)"
                ;;
            *"starting Tabularr"*)
                if [ "$probe_uid" != 3000 ]; then
                    fail "PUID/PGID: asked for uid 3000 and the server is running as ${probe_uid:-none}"
                elif [ "$probe_owner" != "3000:3000" ]; then
                    fail "PUID/PGID: the data root is still owned $probe_owner after a PUID=3000 start; the app cannot write its own databases"
                else
                    probe_allow_library_writes "$probe_name" 3000:3000
                    probe_write_out="$(probe_fix_srt "$probe_name" 3000:3000)"
                    probe_file_owner="$(host_ids "$probe_media/probe.srt")"
                    # Docker Desktop records no owner for a file a container user writes, so on
                    # a Mac the file belongs to the signed-in user, who is the host account here.
                    probe_file_wanted=3000:3000
                    probe_file_lands='the file lands 3000:3000'
                    if host_is_darwin; then
                        probe_file_owner="$(stat -f %u "$probe_media/probe.srt" 2>/dev/null || echo '?')"
                        probe_file_wanted="${SUDO_UID:-$(id -u)}"
                        probe_file_lands="the file belongs to the Mac user, uid $probe_file_wanted"
                    fi

                    if ! grep -q '00:00:01,000 --> 00:00:03,000' "$probe_media/probe.srt" 2>/dev/null; then
                        fail "PUID/PGID: the app did not rewrite the subtitle in the media mount. Its output: $(echo "$probe_write_out" | tail -3 | tr '\n' ' ')"
                    elif [ "$probe_file_owner" != "$probe_file_wanted" ]; then
                        fail "PUID/PGID: the rewritten subtitle landed owned $probe_file_owner, expected $probe_file_wanted - the host account cannot manage its own file"
                    else
                        pass "PUID/PGID: adopted 3000:3000, took over a root-owned /data, and the app wrote a subtitle sidecar into media owned by 3000:3000 ($probe_file_lands)"
                    fi
                fi
                ;;
            *)
                fail "PUID/PGID: a PUID=3000 container never reached the supervisor within 45s. Last output: $(echo "$probe_out" | tail -3 | tr '\n' ' ')"
                ;;
            esac
        else
            fail "PUID/PGID: could not start a probe container from $IMAGE"
        fi

        $(runtime) rm -f "$probe_name" >/dev/null 2>&1
        rm -rf "$probe_data" "$probe_media"
    fi
fi

# T24, ids that do not match the media.
#
# The same shape as T23 with the wrong numbers: media owned 3000:3000 at mode 0750, which
# gives no access to anyone else and is what a NAS share user's directory looks like,
# against a container asked for 1001:1001. The app still starts, because its own data root
# is fine, runs as the ids it was given, and does not leave the media as it found it while
# reporting success. A refusal that says nothing is the failure this row exists for, and it
# is how a scan that worked with nothing written happens.
if row T24; then
    if ! is_container; then
        skip "mismatched ids: the container's question"
    elif host_is_darwin; then
        skip "mismatched ids: no isolation to check on macOS - Docker Desktop lets every container uid write a bind mount the Mac user owns, whatever ids it records, and none write one another account owns"
    elif [ "$(id -u)" != 0 ]; then
        manual "mismatched ids: needs root to create host directories owned by 3000:3000 - re-run this row with sudo"
    else
        probe_name="${CONTAINER}-puid-mismatch-probe"
        probe_data="$(probe_mktemp)"
        probe_media="$(probe_mktemp)"

        probe_write_srt "$probe_media/probe.srt"
        probe_before="$(cat "$probe_media/probe.srt")"
        host_chown 3000:3000 "$probe_media"
        chmod 0750 "$probe_media"

        $(runtime) rm -f "$probe_name" >/dev/null 2>&1

        if $(runtime) run -d --name "$probe_name" -e PUID=1001 -e PGID=1001 \
            -v "$probe_data:/data" -v "$probe_media:/media" -p 7693:7676 "$IMAGE" >/dev/null 2>&1; then
            probe_out="$(probe_wait_for_start "$probe_name")"
            probe_uid="$(probe_app_uid "$probe_name")"

            case "$probe_out" in
            *"starting Tabularr"*)
                if [ "$probe_uid" != 1001 ]; then
                    fail "mismatched ids: asked for uid 1001 and the server is running as ${probe_uid:-none}"
                else
                    probe_allow_library_writes "$probe_name" 1001:1001
                    probe_write_out="$(probe_fix_srt "$probe_name" 1001:1001)"
                    probe_after="$(cat "$probe_media/probe.srt")"
                    probe_file_owner="$(host_ids "$probe_media/probe.srt")"

                    if [ "$probe_before" != "$probe_after" ] || [ "$probe_file_owner" != "3000:3000" ]; then
                        fail "mismatched ids: uid 1001 modified media owned 3000:3000 mode 0750 - it now reads $probe_file_owner. The mount is not as isolated as it looks"
                    elif echo "$probe_write_out" | grep -Eqi 'permission|denied|cannot|could not|failed|error|no such'; then
                        pass "mismatched ids: the app ran as 1001, could not touch media owned 3000:3000, and said so - $(echo "$probe_write_out" | grep -Eim1 'permission|denied|cannot|could not|failed|error|no such')"
                    else
                        fail "mismatched ids: the write did not happen and NOTHING said so. Full output: $(echo "$probe_write_out" | tail -5 | tr '\n' ' ')"
                    fi
                fi
                ;;
            *FATAL*)
                fail "mismatched ids: the container refused to start entirely, which is more than asked - its own /data was fine: $(echo "$probe_out" | grep FATAL | head -1)"
                ;;
            *)
                fail "mismatched ids: never reached the supervisor within 45s. Last output: $(echo "$probe_out" | tail -3 | tr '\n' ' ')"
                ;;
            esac
        else
            fail "mismatched ids: could not start a probe container from $IMAGE"
        fi

        $(runtime) rm -f "$probe_name" >/dev/null 2>&1
        rm -rf "$probe_data" "$probe_media"
    fi
fi

# T25, the catastrophe that has to be impossible.
#
# The remap chowns the data root. People bind-mount media inside the data root, where
# /data/media is a common layout in NAS app templates because a form with one volume field
# invites it, and a recursive chown that walked into it would rewrite the ownership of an
# entire library.
#
# The guard is the mount table. Every mount point under the data root is read out of
# /proc/self/mounts and pruned by path, so the walk neither descends into one nor re-owns
# its mount point.
#
# `-xdev` is not that guard. Two bind mounts sourced from the same host filesystem report
# the same st_dev inside the container, so there is no device boundary to stop at, and the
# media comes back owned by the app. -xdev is still in the expression as a second net for
# the mounts that do cross a device.
#
# The row measures the claim: after a remap that changes the data root's owner, a file
# inside a media mount nested under it is byte for byte and owner for owner what it was.
if row T25; then
    if ! is_container; then
        skip "nested media mount: the container's question"
    elif [ "$(id -u)" != 0 ]; then
        manual "nested media mount: needs root to create a host directory owned by 3000:3000 - re-run this row with sudo"
    else
        probe_name="${CONTAINER}-puid-nested-probe"
        probe_data="$(probe_mktemp)"
        probe_media="$(probe_mktemp)"
        probe_deep="$(probe_mktemp)"

        printf 'do not touch me\n' >"$probe_media/sentinel.txt"
        host_chown 3000:3000 "$probe_media"
        chmod 0755 "$probe_media"

        # The second mount is what exercises the find-level prune, and without it the row
        # passes with the whole `-path … -prune` expression deleted. A top-level mount never
        # reaches that expression, because is_mount_point() drops it from the start paths
        # before find is called. Only a mount inside a known child is decided by the prune,
        # and the glob characters in its name are what exercise the escaping, because
        # `-path` is a pattern and `[archive]` matches the single characters a, r, c, h, i,
        # v and e rather than itself.
        printf 'do not touch me either\n' >"$probe_deep/sentinel.txt"
        host_chown 3000:3000 "$probe_deep"
        chmod 0755 "$probe_deep"
        mkdir -p "$probe_data/logs"

        desktop_reach "$probe_data" "$probe_media" "$probe_deep"
        $(runtime) rm -f "$probe_name" >/dev/null 2>&1

        if $(runtime) run -d --name "$probe_name" -e PUID=1001 -e PGID=1001 \
            -v "$probe_data:/data" -v "$probe_media:/data/media" \
            -v "$probe_deep:/data/logs/archive [2024]" -p 7694:7676 "$IMAGE" >/dev/null 2>&1; then
            probe_out="$(probe_wait_for_start "$probe_name")"
            probe_owner="$(host_ids "$probe_data")"
            probe_sentinel_owner="$(host_ids "$probe_media/sentinel.txt")"
            probe_media_owner="$(host_ids "$probe_media")"
            probe_deep_owner="$(host_ids "$probe_deep/sentinel.txt")"
            probe_logs_owner="$(host_ids "$probe_data/logs")"

            if [ "$probe_sentinel_owner" != "3000:3000" ] || [ "$probe_media_owner" != "3000:3000" ]; then
                fail "nested media mount: the remap chowned INSIDE a media mount nested under the data root - the directory now reads $probe_media_owner and the file $probe_sentinel_owner (both were 3000:3000)"
            elif [ "$probe_deep_owner" != "3000:3000" ]; then
                fail "nested media mount: the remap chowned inside a mount two levels down ('/data/logs/archive [2024]', now $probe_deep_owner) - the find-level prune or its glob escaping is not doing its job"
            elif [ "$probe_logs_owner" != "1001:1001" ]; then
                fail "nested media mount: /data/logs is $probe_logs_owner, so the walk never entered the known child holding the deep mount and this row proved nothing about the prune"
            elif ! echo "$probe_out" | grep -q 'left .*archive.* as it is'; then
                fail "nested media mount: the deep mount was left alone but nothing in the log named it, so an operator whose app cannot write there has no way to find out why"
            else
                pass "nested media mount: /data changed hands to 1001:1001, a mount at /data/media and one at '/data/logs/archive [2024]' were both left at 3000:3000, and the log names both"
            fi
        else
            fail "nested media mount: could not start a probe container from $IMAGE"
        fi

        $(runtime) rm -f "$probe_name" >/dev/null 2>&1
        rm -rf "$probe_data" "$probe_media" "$probe_deep"
    fi
fi

# T26, the Unraid pair, which is the most common one there is.
#
# Unraid's container templates default to PUID=99 and PGID=100, and its shares are owned by
# 99:100, `nobody:users`. That makes this the only configuration in the matrix that runs
# `groupmod -o` against a gid the base image already names, because 100 is `users` on
# Debian, so it is the row that catches a remap refusing a gid the container's own
# /etc/group uses. T23 uses 3000:3000, which collides with nothing.
#
# Unraid itself cannot be tested here, because it needs a physical USB key and a trial
# license, so this row tests the ids on Docker.
if row T26; then
    if ! is_container; then
        skip "unraid ids: the container's question"
    elif [ "$(id -u)" != 0 ]; then
        manual "unraid ids: needs root to create host directories owned by 99:100 - re-run this row with sudo"
    else
        probe_name="${CONTAINER}-puid-unraid-probe"
        probe_data="$(probe_mktemp)"
        probe_media="$(probe_mktemp)"

        probe_write_srt "$probe_media/probe.srt"
        host_chown 99:100 "$probe_media"
        chmod 0770 "$probe_media"
        chmod 0660 "$probe_media/probe.srt"

        desktop_reach "$probe_data" "$probe_media"
        $(runtime) rm -f "$probe_name" >/dev/null 2>&1

        if $(runtime) run -d --name "$probe_name" -e PUID=99 -e PGID=100 \
            -v "$probe_data:/data" -v "$probe_media:/media" -p 7695:7676 "$IMAGE" >/dev/null 2>&1; then
            probe_out="$(probe_wait_for_start "$probe_name")"
            probe_uid="$(probe_app_uid "$probe_name")"
            probe_owner="$(host_ids "$probe_data")"

            case "$probe_out" in
            *FATAL*)
                fail "unraid ids: a PUID=99 PGID=100 container refused to start: $(echo "$probe_out" | grep FATAL | head -1)"
                ;;
            *"starting Tabularr"*)
                if [ "$probe_uid" != 99 ] || [ "$probe_owner" != "99:100" ]; then
                    fail "unraid ids: expected the server as uid 99 with /data owned 99:100, got uid ${probe_uid:-none} and /data $probe_owner"
                else
                    probe_allow_library_writes "$probe_name" 99:100
                    probe_write_out="$(probe_fix_srt "$probe_name" 99:100)"

                    if grep -q '00:00:01,000 --> 00:00:03,000' "$probe_media/probe.srt" 2>/dev/null; then
                        pass "unraid ids: PUID=99 PGID=100 (gid 100 is 'users' in the image already) adopted, /data 99:100, and the app wrote into 99:100 media"
                    else
                        fail "unraid ids: adopted 99:100 but the app did not rewrite the subtitle. Its output: $(echo "$probe_write_out" | tail -3 | tr '\n' ' ')"
                    fi
                fi
                ;;
            *)
                fail "unraid ids: never reached the supervisor within 45s. Last output: $(echo "$probe_out" | tail -3 | tr '\n' ' ')"
                ;;
            esac
        else
            fail "unraid ids: could not start a probe container from $IMAGE"
        fi

        $(runtime) rm -f "$probe_name" >/dev/null 2>&1
        rm -rf "$probe_data" "$probe_media"
    fi
fi

# T27, PUID=0 is refused.
#
# The prologue's license to be privileged is that it ends in a drop to an unprivileged
# account. PUID=0 turns that into a no-op while every log line reads like a normal boot, so
# it is a refusal rather than a warning, and a refusal that is not exercised is a branch
# nobody has run.
#
# The row needs no root and no host directories, because the container is expected to die
# before it touches anything.
if row T27; then
    if ! is_container; then
        skip "root refusal: the container's question"
    else
        probe_name="${CONTAINER}-puid-zero-probe"
        $(runtime) rm -f "$probe_name" >/dev/null 2>&1

        probe_out="$($(runtime) run --name "$probe_name" -e PUID=0 "$IMAGE" 2>&1 || true)"
        probe_code="$($(runtime) inspect -f '{{.State.ExitCode}}' "$probe_name" 2>/dev/null || echo '?')"

        case "$probe_out" in
        *"FATAL: PUID is 0"*)
            if [ "$probe_code" = 78 ]; then
                pass "root refusal: PUID=0 refused with a FATAL naming it, exit 78 - the app is never started as root"
            else
                fail "root refusal: PUID=0 printed the refusal but the container exited $probe_code (expected 78, the refusal the unit and the quadlet do not restart)"
            fi
            ;;
        *)
            fail "root refusal: PUID=0 did not produce the refusal. Output: $(echo "$probe_out" | head -3 | tr '\n' ' ')"
            ;;
        esac

        $(runtime) rm -f "$probe_name" >/dev/null 2>&1
    fi
fi

# T28, an ignored PUID says so.
#
# `user:` or --user and PUID and PGID are two answers to one question, and an operator whose
# platform sets both gets whichever the container picks. It picks --user, because it has no
# privilege to do anything else, and the failure this row exists for is that it picks it
# without saying so, leaving the app running as an id the operator asked it not to use.
#
# The container is not expected to serve. /data here is the image's own directory, owned by
# 1000, and 568 cannot write it, so the entrypoint says so and stops. The warnings are
# printed before that check, so they are the first thing in the log either way.
if row T28; then
    if ! is_container; then
        skip "ignored ids: the container's question"
    else
        probe_name="${CONTAINER}-puid-ignored-probe"
        $(runtime) rm -f "$probe_name" >/dev/null 2>&1

        probe_out="$($(runtime) run --name "$probe_name" --user 568:568 -e PUID=3000 -e PGID=3000 \
            "$IMAGE" 2>&1 || true)"

        case "$probe_out" in
        *"PUID and PGID were ignored"*)
            if echo "$probe_out" | grep -q 'as PUID and PGID ask'; then
                fail "ignored ids: it warned about PUID and remapped anyway: $(echo "$probe_out" | grep 'as PUID and PGID ask' | head -1)"
            else
                pass "ignored ids: --user 568:568 with PUID/PGID=3000 warned about both and remapped nothing"
            fi
            ;;
        *)
            fail "ignored ids: a --user container with PUID=3000 said nothing about ignoring it. Output: $(echo "$probe_out" | head -4 | tr '\n' ' ')"
            ;;
        esac

        $(runtime) rm -f "$probe_name" >/dev/null 2>&1
    fi
fi

# T29 to T31, the desktop window. docs/DESKTOP.md "Linux".
#
#   T29  the binary is installed and executable, and an image leaves it out
#   T30  the package declares WebKitGTK as a Recommends rather than a Depends
#   T31  the launcher chooses the window exactly when ldconfig knows WebKitGTK
DESKTOP_BINARY="$APP_DIR/desktop/tabularr-desktop"

webkitgtk_known() {
    for ldconfig in /sbin/ldconfig /usr/sbin/ldconfig ldconfig; do
        if command -v "$ldconfig" >/dev/null 2>&1; then
            "$ldconfig" -p 2>/dev/null | grep -q 'libwebkit2gtk-4\.1\.so\.0 '
            return
        fi
    done
    return 1
}

if row T29; then
    if is_container; then
        if $(runtime) run --rm --entrypoint /bin/sh "$IMAGE" -c 'test -e /app/desktop' >/dev/null 2>&1; then
            fail "desktop binary: the image carries /app/desktop, and a container has no display to show it"
        else
            pass "desktop binary: the image leaves it out"
        fi
    elif [ ! -e "$DESKTOP_BINARY" ]; then
        fail "desktop binary: $DESKTOP_BINARY is not installed"
    elif [ ! -x "$DESKTOP_BINARY" ]; then
        fail "desktop binary: $DESKTOP_BINARY is not executable"
    else
        pass "desktop binary: $DESKTOP_BINARY is installed and executable"
    fi
fi

# The answer is read from the installed package's own record, because the row asks what the
# package declared and not what happens to be installed.
if row T30; then
    case "$SHAPE" in
    deb)
        recommends="$(dpkg-query -W -f='${Recommends}' tabularr 2>/dev/null || true)"
        depends="$(dpkg-query -W -f='${Depends}' tabularr 2>/dev/null || true)"
        wanted=libwebkit2gtk-4.1-0
        ;;
    # The .rpm names the library by its soname, which webkit2gtk4.1 provides on Fedora and
    # libwebkit2gtk-4_1-0 on openSUSE.
    rpm)
        recommends="$(rpm -q --recommends tabularr 2>/dev/null || true)"
        depends="$(rpm -q --requires tabularr 2>/dev/null || true)"
        wanted='libwebkit2gtk-4.1.so.0()(64bit)'
        ;;
    # pacman -Qi prints each field as `Name : value`, with the optional dependencies one per
    # line beneath it, so a field runs until the next line that starts with a letter.
    arch)
        recommends="$(LC_ALL=C pacman -Qi tabularr 2>/dev/null |
            awk '/^[A-Z]/ { keep = /^Optional Deps/ } keep' || true)"
        depends="$(LC_ALL=C pacman -Qi tabularr 2>/dev/null |
            awk '/^[A-Z]/ { keep = /^Depends On/ } keep' || true)"
        wanted=webkit2gtk-4.1
        ;;
    *)
        recommends=""
        depends=""
        wanted=""
        ;;
    esac

    if [ -z "$wanted" ]; then
        skip "WebKitGTK recommends: an image has no package record and leaves the window out"
    elif echo "$depends" | grep -qF "$wanted"; then
        fail "WebKitGTK recommends: $wanted is a hard dependency, so a headless server has to install it"
    elif echo "$recommends" | grep -qF "$wanted"; then
        pass "WebKitGTK recommends: $wanted is declared as a Recommends"
    else
        fail "WebKitGTK recommends: $wanted is not declared. Recommends: $recommends"
    fi
fi

# The launcher is run with a display set and every opener replaced by a stub that prints its
# argument, so neither branch opens anything. DISPLAY names a display nobody serves, so the
# window branch reaches the binary and the binary fails to open a window, which proves the
# launcher chose it. T20 runs the launcher with TABULARR_URL, which always means the
# browser, so it cannot answer this.
if row T31; then
    if is_container; then
        skip "launcher choice: an image has no menu entry and no window"
    elif [ ! -x /usr/bin/tabularr-ui ]; then
        fail "launcher choice: /usr/bin/tabularr-ui is not installed"
    else
        stubs="$(mktemp -d)"
        for opener in xdg-open gio kde-open open; do
            printf '#!/bin/sh\necho "browser-opened $*"\n' >"$stubs/$opener"
            chmod 0755 "$stubs/$opener"
        done
        launcher_out="$(env -u TABULARR_URL -u WAYLAND_DISPLAY DISPLAY=:97 PATH="$stubs:$PATH" \
            timeout 30 /usr/bin/tabularr-ui 2>&1 || true)"
        rm -rf "$stubs"

        if webkitgtk_known; then
            if echo "$launcher_out" | grep -q 'browser-opened'; then
                fail "launcher choice: WebKitGTK is installed and the launcher opened a browser: $launcher_out"
            else
                pass "launcher choice: WebKitGTK is installed and the launcher started the window"
            fi
        elif echo "$launcher_out" | grep -q 'browser-opened http://localhost:'; then
            pass "launcher choice: no WebKitGTK, and the launcher opened the browser at $(echo "$launcher_out" | sed 's/.*browser-opened //' | head -1)"
        else
            fail "launcher choice: no WebKitGTK, and the launcher did not open a browser: $launcher_out"
        fi
    fi
fi

# T32 and T33, the window's Start Server, Stop Server, and Enter the Claim Code, and its sign-in
# start.
#
#   T32  the two polkit actions and their helpers are installed, the helpers are root's and refuse
#        any other word, and polkit knows the actions where polkit is installed. The claim action
#        keeps no answer, so it asks every time
#   T33  the autostart entry's `tabularr-ui --tray` opens no browser where the window cannot
#        start
SERVICE_HELPER="$APP_DIR/desktop/tabularr-service"
POLKIT_ACTION=com.tabularr.tabularr.manage-service
POLKIT_POLICY="/usr/share/polkit-1/actions/$POLKIT_ACTION.policy"
CLAIM_HELPER="$APP_DIR/desktop/tabularr-claim"
CLAIM_ACTION=com.tabularr.tabularr.claim
CLAIM_POLICY="/usr/share/polkit-1/actions/$CLAIM_ACTION.policy"

if row T32; then
    if is_container; then
        skip "polkit action: an image has no window to start the service from"
    elif [ ! -f "$POLKIT_POLICY" ]; then
        fail "polkit action: $POLKIT_POLICY is not installed"
    elif [ ! -x "$SERVICE_HELPER" ]; then
        fail "polkit action: $SERVICE_HELPER is not installed and executable"
    elif [ "$(stat -c '%U:%G %a' "$SERVICE_HELPER")" != "root:root 755" ]; then
        fail "polkit action: $SERVICE_HELPER is $(stat -c '%U:%G %a' "$SERVICE_HELPER"), and pkexec runs it as root"
    elif ! grep -q "<annotate key=\"org.freedesktop.policykit.exec.path\">$SERVICE_HELPER</annotate>" "$POLKIT_POLICY"; then
        fail "polkit action: $POLKIT_POLICY does not name $SERVICE_HELPER"
    elif "$SERVICE_HELPER" status >/dev/null 2>&1; then
        fail "polkit action: $SERVICE_HELPER ran \"status\", and it takes start and stop alone"
    elif [ ! -f "$CLAIM_POLICY" ]; then
        fail "polkit action: $CLAIM_POLICY is not installed"
    elif [ ! -x "$CLAIM_HELPER" ]; then
        fail "polkit action: $CLAIM_HELPER is not installed and executable"
    elif [ "$(stat -c '%U:%G %a' "$CLAIM_HELPER")" != "root:root 755" ]; then
        fail "polkit action: $CLAIM_HELPER is $(stat -c '%U:%G %a' "$CLAIM_HELPER"), and pkexec runs it as root"
    elif ! grep -q "<annotate key=\"org.freedesktop.policykit.exec.path\">$CLAIM_HELPER</annotate>" "$CLAIM_POLICY"; then
        fail "polkit action: $CLAIM_POLICY does not name $CLAIM_HELPER"
    elif "$CLAIM_HELPER" /etc/hostname >/dev/null 2>&1; then
        fail "polkit action: $CLAIM_HELPER took an argument, and it takes none"
    elif ! command -v systemd-run >/dev/null 2>&1; then
        fail "polkit action: systemd-run, which $CLAIM_HELPER reads the code through, is missing"
    elif command -v pkaction >/dev/null 2>&1; then
        if pkaction --action-id "$CLAIM_ACTION" --verbose 2>/dev/null | grep -E 'implicit (any|inactive|active):' | grep -vq ': *auth_admin$' ||
            ! pkaction --action-id "$CLAIM_ACTION" >/dev/null 2>&1; then
            fail "polkit action: pkaction does not list $CLAIM_ACTION with auth_admin alone: $(pkaction --action-id "$CLAIM_ACTION" --verbose 2>&1 | head -8)"
        elif pkaction --action-id "$POLKIT_ACTION" --verbose 2>/dev/null | grep -q 'implicit active: *auth_admin'; then
            pass "polkit action: $POLKIT_ACTION and $CLAIM_ACTION ask for an administrator, and the helpers are root's"
        else
            fail "polkit action: pkaction does not list $POLKIT_ACTION with auth_admin: $(pkaction --action-id "$POLKIT_ACTION" --verbose 2>&1 | head -5)"
        fi
    else
        pass "polkit action: installed, and the helpers are root's. polkit is not installed, so nothing reads it"
    fi
fi

# The same stubs as T31, with no display, so the window branch is never taken.
if row T33; then
    if is_container; then
        skip "sign-in start: an image has no menu entry and no window"
    elif [ ! -x /usr/bin/tabularr-ui ]; then
        fail "sign-in start: /usr/bin/tabularr-ui is not installed"
    else
        stubs="$(mktemp -d)"
        for opener in xdg-open gio kde-open open; do
            printf '#!/bin/sh\necho "browser-opened $*"\n' >"$stubs/$opener"
            chmod 0755 "$stubs/$opener"
        done
        tray_out="$(env -u TABULARR_URL -u WAYLAND_DISPLAY -u DISPLAY PATH="$stubs:$PATH" \
            timeout 30 /usr/bin/tabularr-ui --tray 2>&1)"
        tray_status=$?
        rm -rf "$stubs"

        if echo "$tray_out" | grep -q 'browser-opened'; then
            fail "sign-in start: --tray with no display opened a browser: $tray_out"
        elif [ "$tray_status" -ne 0 ]; then
            fail "sign-in start: --tray with no display exited $tray_status: $tray_out"
        else
            pass "sign-in start: --tray with no display opens nothing and exits 0"
        fi
    fi
fi

# T36, another computer reaches the port as the install report says.
#
# The report prints the address another machine opens the app at. When firewalld or ufw turns
# that port away, it says other computers cannot reach the app yet and prints the commands that
# open the port. When a ufw rule turns away the whole network the address is for, it names that
# rule and prints no command. This row reaches that address from outside the host, compares what
# it found with what the report said, runs the printed commands where the port was closed, and
# reaches the address again. It then closes the port it opened, so the machine ends as it started.
#
# The report is run here as the package runs it, rather than read from the package manager's
# log, because the row asks what it says about the firewall as it is now. An earlier install's
# report described the firewall of that moment.
#
# "Outside" is a network namespace joined to this machine by a veth pair. Its packets arrive on
# an interface as another computer's do, so firewalld and ufw judge them. A request to this
# machine's own address from here never would, because it arrives on `lo`, which both let in.
# firewalld judges the probe's interface by the zone of the interface the address is on, and
# ufw by its rules for every interface. A firewalld zone bound to source addresses or a ufw rule
# limited to one interface judges the probe differently from another computer. firewalld's
# iptables backend, and a firewalld rule or policy that drops, rejects or forwards, keep the
# report quiet by design. The row is manual in each of these cases. The veth names start with
# `veth`, which the report leaves out of its addresses.
T36_NS=tabularr-t36
T36_HOST_IF=veth-t36h
T36_PROBE_IF=veth-t36p
T36_HOST_ADDR=10.254.36.1
T36_PROBE_ADDR=10.254.36.2

# The report as the package prints it at the end of an install.
t36_report() {
    TABULARR_DATA_DIR="$DATA_ROOT" "$FRANKENPHP" php-cli "$APP_DIR/bin/install-summary.php" --service=tabularr --wait-seconds=20 2>&1
}

# The firewall this machine runs, in words.
t36_firewall_found() {
    if command -v firewall-cmd >/dev/null 2>&1 && [ "$(firewall-cmd --state 2>/dev/null)" = running ]; then
        echo "firewalld running, default zone $(firewall-cmd --get-default-zone 2>/dev/null)"
    elif command -v ufw >/dev/null 2>&1 && LC_ALL=C ufw status 2>/dev/null | grep -q '^Status: active'; then
        echo "ufw active"
    else
        echo "no firewall running"
    fi
}

# Puts the probe's interface in the firewalld zone of the interface named, at runtime only.
t36_bind_zone() {
    command -v firewall-cmd >/dev/null 2>&1 || return 0
    [ "$(firewall-cmd --state 2>/dev/null)" = running ] || return 0
    zone="$(firewall-cmd --get-zone-of-interface="$1" 2>/dev/null)"
    [ -n "$zone" ] && [ "$zone" != "no zone" ] || zone="$(firewall-cmd --get-default-zone 2>/dev/null)"
    firewall-cmd --zone="$zone" --change-interface="$T36_HOST_IF" >/dev/null 2>&1
}

# The firewalld zone that judges the interface named, or nothing when firewalld is not running.
t36_zone_of() {
    command -v firewall-cmd >/dev/null 2>&1 && [ "$(firewall-cmd --state 2>/dev/null)" = running ] || return 0
    zone="$(firewall-cmd --get-zone-of-interface="$1" 2>/dev/null)"
    [ -n "$zone" ] && [ "$zone" != "no zone" ] || zone="$(firewall-cmd --get-default-zone 2>/dev/null)"
    printf '%s\n' "$zone"
}

# Why this row cannot decide on this machine, or nothing when it can: the probe cannot stand in
# for another computer, or the report keeps quiet by design. Takes the address's interface.
t36_unprobeable() {
    t36_zone="$(t36_zone_of "$1")"
    if command -v firewall-cmd >/dev/null 2>&1 && [ "$(firewall-cmd --state 2>/dev/null)" = running ] &&
        firewall-cmd --get-active-zones 2>/dev/null | grep -q '^ *sources: *[^ ]'; then
        echo "a firewalld zone is bound to source addresses, and the probe's address is not among them"
    elif command -v firewall-cmd >/dev/null 2>&1 && [ "$(firewall-cmd --state 2>/dev/null)" = running ] &&
        grep -Eq '^[[:space:]]*FirewallBackend[[:space:]]*=[[:space:]]*iptables' /etc/firewalld/firewalld.conf 2>/dev/null; then
        echo "firewalld runs its iptables backend, where rules the report does not read share its chain, so the report says nothing"
    elif [ -n "$t36_zone" ] && { firewall-cmd --zone="$t36_zone" --list-rich-rules 2>/dev/null | grep -Eq ' (drop|reject)( |$)| forward-port ' ||
        [ -n "$(firewall-cmd --zone="$t36_zone" --list-forward-ports 2>/dev/null)" ] ||
        firewall-cmd --list-all-policies 2>/dev/null | grep -Eq '^ *target: (DROP|REJECT|%%REJECT%%)$'; }; then
        echo "a firewalld rule or policy for the $t36_zone zone drops, rejects or forwards traffic, where the report says nothing about a port it may turn away"
    elif command -v ufw >/dev/null 2>&1 && LC_ALL=C ufw status 2>/dev/null | grep -q '^Status: active' &&
        LC_ALL=C ufw status 2>/dev/null | grep -Eq ' on [^ ]+ +(ALLOW|DENY|REJECT|LIMIT)'; then
        echo "a ufw rule is limited to one interface, and the probe arrives on its own"
    fi
}

t36_cleanup() {
    if command -v firewall-cmd >/dev/null 2>&1 && [ "$(firewall-cmd --state 2>/dev/null)" = running ]; then
        zone="$(firewall-cmd --get-zone-of-interface="$T36_HOST_IF" 2>/dev/null)"
        [ -n "$zone" ] && [ "$zone" != "no zone" ] &&
            firewall-cmd --zone="$zone" --remove-interface="$T36_HOST_IF" >/dev/null 2>&1
    fi
    ip netns delete "$T36_NS" >/dev/null 2>&1
    ip link delete "$T36_HOST_IF" >/dev/null 2>&1
    return 0
}

t36_setup() {
    t36_cleanup
    ip netns add "$T36_NS" &&
        ip link add "$T36_HOST_IF" type veth peer name "$T36_PROBE_IF" &&
        ip link set "$T36_PROBE_IF" netns "$T36_NS" &&
        ip addr add "$T36_HOST_ADDR/30" dev "$T36_HOST_IF" &&
        ip link set "$T36_HOST_IF" up &&
        ip netns exec "$T36_NS" ip addr add "$T36_PROBE_ADDR/30" dev "$T36_PROBE_IF" &&
        ip netns exec "$T36_NS" ip link set "$T36_PROBE_IF" up &&
        ip netns exec "$T36_NS" ip link set lo up &&
        ip netns exec "$T36_NS" ip route add default via "$T36_HOST_ADDR"
}

# The HTTP status another computer gets from the address, or 000 when nothing came back.
t36_probe() {
    ip netns exec "$T36_NS" curl -s -o /dev/null -w '%{http_code}' --max-time 6 "http://$1:$2/" 2>/dev/null || true
}

t36_reached() {
    case "$1" in
    200 | 301 | 302 | 303 | 307 | 308 | 401 | 403) return 0 ;;
    esac
    return 1
}

# The commands the report printed, without their `sudo`, which this root shell does not need.
t36_commands() {
    printf '%s\n' "$1" | sed -n 's/^ *sudo \(firewall-cmd \|ufw \)/\1/p'
}

# Each command that opened the port, turned into the one that closes it again, in order.
t36_undo() {
    printf '%s\n' "$1" | sed -e 's/--add-port=/--remove-port=/' -e 's/^ufw allow /ufw delete allow /'
}

t36_run_each() {
    printf '%s\n' "$1" | while IFS= read -r command; do
        [ -n "$command" ] && sh -c "$command" >/dev/null 2>&1
    done
    return 0
}

if row T36; then
    if is_container; then
        skip "reach from another computer: the container host's firewall and port publishing decide it, outside this image"
    elif ! command -v ip >/dev/null 2>&1; then
        manual "reach from another computer: no 'ip' command for the probe's network namespace; open the report's address from another computer"
    else
        port="$(app_port)"
        before="$(t36_report)"
        address="$(printf '%s\n' "$before" | sed -n 's#^ *http://\([0-9.]*\):[0-9]*/ *(from another computer)$#\1#p' | head -1)"
        interface="$(ip -o -4 addr show 2>/dev/null | awk -v a="$address" 'index($4, a "/") == 1 { print $2; exit }')"
        found="$(t36_firewall_found)"
        commands="$(t36_commands "$before")"
        said_closed=no
        printf '%s\n' "$before" | grep -qE '(Other computers|Computers of the networks? .*) cannot reach it yet' && said_closed=yes
        # A rule that turns the address's network away is named with no command to run.
        said_refused=no
        printf '%s\n' "$before" | grep -qE '(Other computers|Computers of the networks? .*) cannot reach it, because' && said_refused=yes

        unprobeable="$(t36_unprobeable "$interface")"
        if [ -z "$address" ]; then
            fail "reach from another computer: the report printed no address for another machine ($found). It said: $(printf '%s' "$before" | tr '\n' '|')"
        elif [ -n "$unprobeable" ]; then
            manual "reach from another computer: $unprobeable ($found); open http://$address:$port/ from another computer and compare the report"
        elif ! t36_setup; then
            t36_cleanup
            manual "reach from another computer: could not build the probe's network namespace; open http://$address:$port/ from another computer"
        else
            t36_bind_zone "$interface"
            code="$(t36_probe "$address" "$port")"
            if t36_reached "$code"; then
                if [ "$said_closed" = yes ] || [ "$said_refused" = yes ]; then
                    fail "reach from another computer: HTTP $code from $address:$port ($found), but the report said other computers cannot reach it"
                else
                    pass "reach from another computer: HTTP $code from $address:$port ($found), and the report printed no firewall note"
                fi
            elif [ "$said_closed" = no ] && [ "$said_refused" = yes ]; then
                if [ -n "$commands" ]; then
                    fail "reach from another computer: the report named a rule that turns other computers away ($found) and still printed a command: $(printf '%s' "$commands" | tr '\n' ';')"
                else
                    pass "reach from another computer: nothing came back from $address:$port (curl $code, $found), as the report said, and it named the rule and printed no command that overrides it"
                fi
            elif [ "$said_closed" = no ]; then
                fail "reach from another computer: nothing came back from $address:$port (curl $code, $found), and the report said nothing about a firewall"
            elif [ -z "$commands" ]; then
                fail "reach from another computer: the report said the port is closed ($found) and printed no command that opens it"
            else
                t36_run_each "$commands"
                t36_bind_zone "$interface"
                after="$(t36_probe "$address" "$port")"
                opened="$(t36_report)"
                t36_run_each "$(t36_undo "$commands")"
                if ! t36_reached "$after"; then
                    fail "reach from another computer: closed as the report said ($found), but still nothing from $address:$port after the commands it printed (curl $after): $(printf '%s' "$commands" | tr '\n' ';')"
                elif printf '%s\n' "$opened" | grep -qE '(Other computers|Computers of the networks? .*) cannot reach it yet'; then
                    fail "reach from another computer: the commands the report printed opened $address:$port (HTTP $after), but the report still says other computers cannot reach it"
                else
                    pass "reach from another computer: closed as the report said ($found, curl $code); the commands it printed opened it (HTTP $after from $address:$port), the report then printed no firewall note, and the port is closed again"
                fi
            fi
            t36_cleanup
        fi
    fi
fi

echo
echo "== $PASS_COUNT passed, $FAIL_COUNT failed, $SKIP_COUNT skipped, $MANUAL_COUNT manual =="
[ "$MANUAL_COUNT" -gt 0 ] && echo "== MANUAL rows are NOT passes: each names what a human still has to do =="
[ "$FAIL_COUNT" -eq 0 ] || exit 1
exit 0
