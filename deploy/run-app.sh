#!/usr/bin/env bash
#
# Supervisor for the app's restart and shutdown controls on POSIX, in production.
#
# The app cannot stop itself, because PHP is embedded in the server process, so it writes a
# one-line intent file and this loop does the rest. $TABULARR_DATA_DIR/runtime/power-intent holds
# "restart" or "shutdown" on its first line, and docs/PROCESS_LIFECYCLE.md is the contract.
#
# This script starts the server, watches for that file, stops the server when it appears,
# and then loops on a restart or exits on a shutdown. A server that dies before it has listened
# on its port for APP_LIFECYCLE_STARTED_SECONDS is started again after a doubling wait, and
# after APP_LIFECYCLE_FAILED_START_LIMIT such failures in a row this script exits 69. A start
# that failed because another program holds the port is not counted: the supervisor waits for
# the port and starts the server once it is free. A server that dies later exits this script
# with its status, so a crash stays the service manager's business.
#
# Usage:
#   deploy/run-app.sh <server command...>
#
# As a systemd ExecStart:
#   /opt/scripts/deploy/run-app.sh /usr/local/bin/frankenphp run --config /opt/scripts/Caddyfile
#
# The unit keeps Restart=on-failure, so a crash, which is a non-zero exit with no intent
# file, brings the app back, while a deliberate shutdown exits 0 here and stays down. It
# names 69 and 78 in RestartPreventExitStatus=, so giving up and a refusal stay down too.

set -uo pipefail

if [ "$#" -lt 1 ]; then
    echo "run-app.sh: no server command given" >&2
    echo "usage: run-app.sh <server command...>" >&2
    exit 2
fi

# Resolve the data root as the app does: TABULARR_DATA_DIR when set, else <app>/data, and on macOS
# ~/Library/Application Support/Tabularr. App\Config\AppDataRoot is the authority for that
# rule, and this changes with it.
APP_ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
if [ -z "${TABULARR_DATA_DIR:-}" ] && [ "$(uname -s)" = Darwin ] && [ -n "${HOME:-}" ]; then
    TABULARR_DATA_DIR="$HOME/Library/Application Support/Tabularr"
fi
TABULARR_DATA_DIR="${TABULARR_DATA_DIR:-$APP_ROOT/data}"
RUNTIME_DIR="$TABULARR_DATA_DIR/runtime"
INTENT_FILE="$RUNTIME_DIR/power-intent"

# Where a deliberate shutdown is recorded so it survives this process.
#
# The intent file above is consumed the instant it is read, because it is an instruction and
# acting on it twice would be wrong. Under a container restart policy that resurrects an
# exited container, which a NAS needs because nothing else starts the app after the host
# reboots, the shutdown has to outlive the process that obeyed it, or the platform brings
# the app straight back and the Shut down button means nothing. This file is that record,
# and only the container entrypoint reads it. See deploy/docker/entrypoint.sh.
SHUTDOWN_RECORD="$RUNTIME_DIR/shutdown-intent"

# When this supervisor last stopped the server because someone asked, a stop signal or a
# power intent. The app's orphan sweep reads it, through App\Core\Lifecycle\StopRecord, so a
# task the stop ended reads as stopped rather than as a failure.
STOP_RECORD="$RUNTIME_DIR/stop-requested"

# How often to look for the intent file, and how long to wait for a polite stop
# before insisting.
POLL_SECONDS="${APP_LIFECYCLE_POLL_SECONDS:-0.5}"
STOP_TIMEOUT_SECONDS="${APP_LIFECYCLE_STOP_TIMEOUT:-30}"

# How often, while the server serves, this supervisor asks it for /api/health, and how long it
# waits for the answer's first line. The server starts its background runner again only when it
# boots and when it serves a request, so a runner that stopped while nobody opened a page stayed
# down, with no schedule firing and no watched folder scanned. The request keeps that from
# lasting more than about a minute on every shape this script supervises.
RUNNER_CHECK_SECONDS="${APP_LIFECYCLE_RUNNER_CHECK_SECONDS:-60}"
RUNNER_CHECK_WAIT_SECONDS=5

# A server that exits before it has listened on its port for this long failed to start rather
# than crashed. The time since its launch says nothing, because a start on a busy machine can
# take minutes to fail. It counts only where nothing shows whether the server listens, see
# server_has_served. Failed starts in a row are retried after a wait that starts at
# FAILED_START_WAIT_SECONDS and doubles, and the FAILED_START_LIMIT-th one ends this script. The
# defaults retry for 155 s, which covers a mount arriving late. A held port is waited out
# instead, see wait_out_a_held_port.
# The retries live here rather than in the unit's start limit, because systemd 252 counts an
# operator's `systemctl restart` toward that limit and has no RestartSteps= to back off with.
STARTED_SECONDS="${APP_LIFECYCLE_STARTED_SECONDS:-60}"
FAILED_START_LIMIT="${APP_LIFECYCLE_FAILED_START_LIMIT:-6}"
FAILED_START_WAIT_SECONDS="${APP_LIFECYCLE_FAILED_START_WAIT:-5}"

# sysexits.h EX_UNAVAILABLE for giving up and EX_CONFIG for a refusal. systemd prints them as
# 69/UNAVAILABLE and 78/CONFIG.
EXIT_GAVE_UP=69
EXIT_CONFIG=78

# Ends this script with a status that means "stay down". launchd has no
# RestartPreventExitStatus=, and the macOS agent's KeepAlive restarts every exit but 0, so the
# agent sets APP_LIFECYCLE_STAY_DOWN_EXIT=0 and the log line keeps the real number. Unset, as
# under systemd, the status is the one given.
stay_down() {
    if [ "$1" -eq "$EXIT_CONFIG" ]; then
        notify_status "Not started: refused for a reason trying again cannot fix"
        write_public_issue "Tabularr Server was not started, for a reason trying again cannot fix. $PUBLIC_LOG_HINT"
    fi
    leave_launchd
    exit "${APP_LIFECYCLE_STAY_DOWN_EXIT:-$1}"
}

# Unloads the macOS launch agent this script runs as, before an exit that stays down. launchd
# keeps a stopped job loaded, and `launchctl bootstrap`, which `brew services start` runs,
# then fails with status 5 for as long as it stays. The unload frees the label at once,
# measured on macOS 27, and launchd's SIGTERM during it only ends this script. Only the
# process launchd names as the service's pid unloads, or its child under the Mac app's
# launcher, deploy/macos/launcher.c, because XPC_SERVICE_NAME also names the terminal a hand
# run starts from.
leave_launchd() {
    [ "$(uname -s)" = Darwin ] || return 0
    case "${XPC_SERVICE_NAME:-0}" in 0 | */*) return 0 ;; esac
    local service pid
    service="gui/$(id -u)/$XPC_SERVICE_NAME"
    pid="$(launchctl print "$service" 2>/dev/null | awk '$1 == "pid" && $2 == "=" { print $3; exit }')"
    [ "$pid" = "$$" ] || [ "$pid" = "$PPID" ] || return 0
    log "unloading the launch agent $XPC_SERVICE_NAME, so a start can load it again"
    trap 'exit 0' INT TERM
    launchctl bootout "$service" >/dev/null 2>&1 || true
}

# Advertise the supervisor to the app. It has to be a process environment variable, because
# a Caddyfile `env` directive populates only the request environment and is invisible at
# boot. See App\Core\Diagnostics\FrankenPhpRuntime for the measurement.
export APP_LIFECYCLE_SUPERVISED=1

# What a Linux package wrote before it replaced the program, when that still stands. This server
# starts from the new files, so it is about the server before this one, and the app passes it by.
# See App\Core\Process\ProgramReplacement.
TABULARR_REPLACEMENT_SEEN="$(cat /run/tabularr-replacing 2>/dev/null || true)"
export TABULARR_REPLACEMENT_SEEN
export TABULARR_DATA_DIR

# The server and every CLI process it spawns read deploy/php.posix.ini, which turns off PHP's
# URL reads. The runtime reads a php.ini that PHPRC names and ignores PHP_INI_SCAN_DIR.
export PHPRC="$APP_ROOT/deploy/php.posix.ini"

mkdir -p "$RUNTIME_DIR"

log() {
    echo "[run-app] $*"
}

# systemd's notification socket, which the unit's NotifyAccess= sets. It is taken out of the
# environment before anything starts, so the server never sees it. Caddy inside it would send
# STOPPING=1 on every in-app Restart, and the unit would sit in `deactivating` until systemd
# killed it. Everywhere but under that unit it is unset, and notify_status says nothing.
STATUS_SOCKET="${NOTIFY_SOCKET:-}"
unset NOTIFY_SOCKET

# Whether `systemd-notify` waits until systemd has read the line it sends, which it does from
# systemd 246, whose `systemd-notify` has `--no-block` to turn that off. systemd 239, which Rocky 8
# runs, finds the unit a line belongs to through the cgroup of the process that sent it, and drops
# the line when that process has already ended, so its `systemd-notify`, which ends at once, loses
# most lines. There deploy/notify-status.php sends the line on the bundled PHP and stays
# until systemd has read it.
NOTIFY_WAITS=1
if [ -n "$STATUS_SOCKET" ]; then
    case "$(systemd-notify --help 2>/dev/null)" in
        *--no-block*) ;;
        *) NOTIFY_WAITS=0 ;;
    esac
fi

# Puts $1 on the `Status:` line of `systemctl status`. The unit reads `active` from the moment
# this script runs, because systemd's state for a service that is not up yet makes every
# `systemctl start` and the boot wait for it. This line says what the script is doing meanwhile.
# Any account can read it, so it never carries a program's output.
notify_status() {
    [ -n "$STATUS_SOCKET" ] || return 0
    if [ "$NOTIFY_WAITS" = 1 ]; then
        NOTIFY_SOCKET="$STATUS_SOCKET" systemd-notify --status="$1" >/dev/null 2>&1 || true
    else
        NOTIFY_SOCKET="$STATUS_SOCKET" "${SERVER_COMMAND[0]:-frankenphp}" php-cli "$APP_ROOT/deploy/notify-status.php" "$1" \
            </dev/null >/dev/null 2>&1 || true
    fi
}

# Where the reason a start is not done yet is put for every account to read, or nothing. systemd
# makes the folder from the unit's RuntimeDirectory=, /run/tabularr, and the data root stays
# closed to the window's account. Only the port report and this script's own sentences go here.
# The report names the port, its holder, and the settings file. What the server or provisioning
# printed never goes here, because it can quote a setting.
PUBLIC_ISSUE=""
if [ -n "${RUNTIME_DIRECTORY:-}" ] && [ -d "$RUNTIME_DIRECTORY" ]; then
    PUBLIC_ISSUE="$RUNTIME_DIRECTORY/startup-issue.txt"
fi

# The end of a public reason whose cause is in the journal, which needs an administrator.
PUBLIC_LOG_HINT="This shows its log:
sudo journalctl -u tabularr -n 50 --no-pager"

# The chmod answers the unit's UMask=0027, and the rename keeps a reader off half a file.
write_public_issue() {
    [ -n "$PUBLIC_ISSUE" ] || return 0
    printf '%s\n' "$1" > "$PUBLIC_ISSUE.$$.tmp" 2>/dev/null \
        && chmod 0644 "$PUBLIC_ISSUE.$$.tmp" 2>/dev/null \
        && mv -f "$PUBLIC_ISSUE.$$.tmp" "$PUBLIC_ISSUE" 2>/dev/null
}

clear_public_issue() {
    [ -z "$PUBLIC_ISSUE" ] || rm -f "$PUBLIC_ISSUE" "$PUBLIC_ISSUE.$$.tmp"
}

# Stop the server politely, then insist. SIGTERM is what makes this graceful for FrankenPHP
# and Caddy, which finish in-flight requests, including the one that asked for the restart,
# before the process goes away.
stop_server() {
    local pid="$1"

    kill -TERM "$pid" 2>/dev/null || return 0

    # Counted in tenths of a second, so a server that stops at once is seen at once. Docker
    # Desktop ends a container about three seconds after it asks it to stop, and a whole second
    # spent here on a server already gone cost a stop that time. Integer arithmetic keeps the
    # loop free of bc and awk.
    local tenths=0
    while kill -0 "$pid" 2>/dev/null; do
        if [ "$tenths" -ge $((STOP_TIMEOUT_SECONDS * 10)) ]; then
            log "server $pid did not stop within ${STOP_TIMEOUT_SECONDS}s; sending SIGKILL"
            kill -KILL "$pid" 2>/dev/null || true
            break
        fi
        sleep 0.1
        tenths=$((tenths + 1))
    done

    wait "$pid" 2>/dev/null || true
    log "server $pid stopped after about $(((tenths + 5) / 10))s"
}

# The supervisor owns the intent file's whole lifecycle. It is cleared before every launch
# and consumed after every stop. Nothing in the app deletes it, because a boot-time cleanup
# inside the app would race a live request in FrankenPHP worker mode, where a lazily started
# thread could delete an intent someone had just written and turn a restart into a permanent
# shutdown.
read_and_clear_intent() {
    if [ ! -f "$INTENT_FILE" ]; then
        echo ""
        return
    fi

    local intent
    intent="$(head -n 1 "$INTENT_FILE" 2>/dev/null | tr -d '\r' | tr -d '[:space:]')"
    rm -f "$INTENT_FILE"
    echo "$intent"
}

# The canonical form of a folder, or the text as given when the folder does not exist.
canonical_dir() {
    (cd "$1" 2>/dev/null && pwd -P) || printf '%s' "$1"
}

# The first folder a Caddyfile serves that is not this install's web/ folder, or nothing when
# every `root` directive in it names this install. A missing file and a file with no root are
# named in words, because neither serves this install. A root that is a placeholder, as the
# file hand-off's `root {resp.header.X-Tabularr-File-Root}`, names the folder of a file the
# app checked for each response rather than a folder the file serves, so it is passed over.
foreign_root_in() {
    local caddyfile="$1" own root found=0
    if [ ! -f "$caddyfile" ]; then
        echo "nothing, because $caddyfile does not exist"
        return
    fi
    own="$(canonical_dir "$APP_ROOT/web")"
    while IFS= read -r root; do
        case "$root" in
            "{"*"}") continue ;;
        esac
        found=1
        if [ "$(canonical_dir "$root")" != "$own" ]; then
            echo "$root"
            return
        fi
    done < <(sed -nE 's/^[[:space:]]*root[[:space:]]+(\*[[:space:]]+)?("([^"]*)"|([^[:space:]"]+)).*/\3\4/p' "$caddyfile")
    if [ "$found" -eq 0 ]; then
        echo "no folder, because $caddyfile has no root directive"
    fi
}

# Homebrew starts this script through its opt link, /opt/homebrew/opt/tabularr, which names the
# version's folder in the Cellar. `brew upgrade` points the link at the new version's folder and
# deletes the old one, after which a server started from the old folder answers 404 to every
# page. PROGRAM_DIR is the folder the link named at launch, and program_moved is true once the
# link names another one or nothing. The Debian package, the container and the Mac app's copy
# reach their folder directly, where APP_ROOT and PROGRAM_DIR are the same text and nothing
# moves. `-ef` compares device and inode, so the check starts no process.
PROGRAM_DIR="$(canonical_dir "$APP_ROOT")"
ORIGINAL_ARGS=("$@")
# The app reads both, so that the old server starts no run between the moment the link moves and
# the moment this script stops it. See App\Core\Process\ProgramReplacement. A script that
# hand_over started inherits the old version's values, so they are always set again or taken away.
unset TABULARR_PROGRAM_LINK TABULARR_PROGRAM_FOLDER
if [ "$APP_ROOT" != "$PROGRAM_DIR" ]; then
    export TABULARR_PROGRAM_LINK="$APP_ROOT" TABULARR_PROGRAM_FOLDER="$PROGRAM_DIR"
fi

program_moved() {
    [ "$APP_ROOT" != "$PROGRAM_DIR" ] && ! [ "$APP_ROOT" -ef "$PROGRAM_DIR" ]
}

# How long a moved program folder may go without a run-app.sh before the supervisor stays
# down. Homebrew removes the link and makes it again while it relinks, so the new script can
# be missing for a moment.
HANDOVER_WAIT_SECONDS="${APP_LIFECYCLE_HANDOVER_WAIT:-30}"

# The processes this install started besides the server, one target per line: a pid, or a
# process group written as a minus sign and its leader's pid.
#
# The background runner, the MediaInfo workers and the watchers share this supervisor's
# process group, which launchd gives the job. They count only while this process leads that
# group, as under launchd, so a supervisor started from a terminal never signals the terminal's
# other processes. On a Mac and in a container a task worker counts too.
# App\Tasks\Execution\TaskWorkerRunner makes each one a session of its own, so a cancel reaches
# its ffmpeg or mkvmerge, and that also takes it out of launchd's reach and out of the group tini
# signals. It is found as a `php-cli` running a script in this install's bin/ while leading its
# own group, and its whole group is the target. On Linux outside a container systemd's control
# group ends every task worker.
satellite_targets() {
    local own sessions=0
    own="$(process_table | awk -v me="$$" '$1 == me { print $2; exit }')"
    stops_its_own_processes && sessions=1
    # awk reads every value from the environment, which keeps the folder's characters literal.
    process_table \
        | ME="$$" OWN="$own" SERVER="${SERVER_PID:-}" SESSIONS="$sessions" SCRIPTS=" php-cli $PROGRAM_DIR/bin/" awk '
            $1 == ENVIRON["ME"] || $1 == ENVIRON["SERVER"] { next }
            ENVIRON["OWN"] == ENVIRON["ME"] && $2 == ENVIRON["OWN"] { print $1; next }
            ENVIRON["SESSIONS"] == 1 && $1 == $2 && index($0, ENVIRON["SCRIPTS"]) > 0 { print "-" $1 }'
}

# Every process as "PID PGID COMMAND", one per line, from `ps`, or from /proc where there is no
# `ps`, as in the container image, which leaves procps out. A process that ends while it is read,
# and a kernel thread, which has no command line, are left out.
process_table() {
    if ps -o pid= -p "$$" >/dev/null 2>&1; then
        ps -A -ww -o pid= -o pgid= -o command= 2>/dev/null
        return 0
    fi
    local stat pid fields command
    for stat in /proc/[0-9]*/stat; do
        pid="${stat#/proc/}"
        pid="${pid%/stat}"
        { IFS= read -r fields < "$stat"; } 2>/dev/null || continue
        # The command's name stands in parentheses and may hold spaces, so the fields are read
        # after its closing one: the state, the parent, and the process group.
        fields="${fields##*) }"
        read -r _ _ fields _ <<< "$fields"
        command="$(tr '\0' ' ' < "/proc/$pid/cmdline" 2>/dev/null)"
        [ -n "$command" ] || continue
        printf '%s %s %s\n' "$pid" "$fields" "${command% }"
    done
}

# Sends a signal to a target from satellite_targets. A group that cannot be signaled as one,
# such as a pid that leads no group, gets the signal on its leader alone.
signal_target() {
    kill "-$1" -- "$2" 2>/dev/null && return 0
    case "$2" in -*) kill "-$1" "${2#-}" 2>/dev/null ;; *) return 1 ;; esac
}

SATELLITES=""
SATELLITES_SIGNALED_AT=0

# Sends SIGTERM to every target from satellite_targets, naming them as $1 in the log.
signal_satellites() {
    local target
    SATELLITES=""
    for target in $(satellite_targets); do
        signal_target 0 "$target" && SATELLITES="$SATELLITES $target"
    done
    SATELLITES_SIGNALED_AT=$SECONDS
    [ -n "$SATELLITES" ] || return 0
    log "stopping $1:$SATELLITES"
    for target in $SATELLITES; do
        signal_target TERM "$target" || true
    done
}

# Waits for the targets signal_satellites signaled, and sends SIGKILL to any still alive
# STOP_TIMEOUT_SECONDS after the SIGTERM, so a stop that also waited for the server stays
# within launchd's ExitTimeOut.
await_satellites() {
    local target alive
    while [ -n "$SATELLITES" ]; do
        alive=""
        for target in $SATELLITES; do
            signal_target 0 "$target" && alive="$alive $target"
        done
        SATELLITES="$alive"
        [ -n "$SATELLITES" ] || break
        if [ $((SECONDS - SATELLITES_SIGNALED_AT)) -ge "$STOP_TIMEOUT_SECONDS" ]; then
            log "processes$SATELLITES did not stop within ${STOP_TIMEOUT_SECONDS}s; sending SIGKILL"
            for target in $SATELLITES; do
                signal_target KILL "$target" || true
            done
            SATELLITES=""
            break
        fi
        sleep 0.1
    done
}

# Whether this supervisor stops the install's other processes itself: on a Mac, where launchd
# ends only the job's own process group, and in a container, where `docker stop` signals only the
# supervisor and the container's end then kills every process still running, with no chance to
# close a database. The entrypoint sets APP_CONTAINER_DATA on every start of a container.
stops_its_own_processes() {
    [ "$(uname -s)" = Darwin ] || [ -n "${APP_CONTAINER_DATA:-}" ]
}

# Stops this install's other processes at an exit that stays down, on a Mac only. launchd ends
# the job's process group at a stop but not a task worker's own group, so without this a task
# goes on with no server, and after an upgrade with the removed version's code. On Linux the
# service manager or the container ends them.
stop_satellites_on_a_mac() {
    [ "$(uname -s)" = Darwin ] || return 0
    signal_satellites "this install's other processes"
    await_satellites
}

# Runs the new version's run-app.sh in this process, with the arguments this one was given, so
# launchd keeps the same job and pid. The old version's other processes stop first, or the old
# runner keeps its lease and a task worker runs code from the folder Homebrew removes. A folder
# that stays empty is an uninstall: the server stays stopped and the agents that name the
# folder are removed, because Homebrew leaves them, and launchd would retry a missing program
# every 10 s from the next sign-in on.
hand_over() {
    local waited=0 plist
    signal_satellites "the old version's other processes"
    await_satellites
    while [ ! -x "$APP_ROOT/deploy/run-app.sh" ]; do
        if [ "$waited" -ge "$HANDOVER_WAIT_SECONDS" ]; then
            log "$APP_ROOT holds no deploy/run-app.sh after ${waited}s, so the server stays stopped"
            for plist in "$LAUNCH_AGENTS"/com.tabularr.tabularr.*.plist; do
                [ -f "$plist" ] || continue
                if grep -qF "<string>$(xml_text "$APP_ROOT")/" "$plist"; then
                    rm -f "$plist"
                    log "removed $plist, which names the uninstalled program"
                fi
            done
            stay_down "$EXIT_GAVE_UP"
        fi
        sleep 1
        waited=$((waited + 1))
    done
    log "handing over to the new version at $(canonical_dir "$APP_ROOT")"
    # launchd started this process in the old folder, which Homebrew deletes after an upgrade.
    cd "$APP_ROOT" || true
    exec "$APP_ROOT/deploy/run-app.sh" "${ORIGINAL_ARGS[@]}"
}

# A Mac asks once per program before it lets one read the Desktop, Documents or Downloads
# folder, a removable volume or a network volume, or reach the local network. It names a bare
# binary by its file name, frankenphp, and ties the answer to the binary's path. Homebrew's
# Cellar path carries the version, and the Mac app's server copy sits in a folder per build,
# so either would ask again after every update.
#
# On a Mac the server therefore runs from a small bundle in the data root,
# runtime/frankenphp/<key>.noindex/Tabularr.app. Its Info.plist, from deploy/macos/server-bundle,
# names it Tabularr with the app's icon under the identifier com.tabularr.tabularr.server, so
# every prompt and every Privacy & Security entry reads Tabularr. The bundle is signed ad hoc
# here, which seals the Info.plist and the icon into the executable's signature. That
# signature is the same for the same inputs, and the folder's key is a checksum of them, so an
# upgrade that keeps the same FrankenPHP keeps the folder, the signature and every answer.
# Every worker runs the same executable, because App\Core\Process\PhpCliCommand names the
# running one, and the executable keeps the name frankenphp, which PhpCliCommand, lsof and
# pgrep recognize the server by.
#
# A bundle is never changed once built. It is assembled under a name of its own and renamed
# to its key, so a process still running an older bundle keeps its files, and macOS, which
# kills a process whose code file changes under it, has nothing to object to. Two starts that
# build the same key at once each finish a whole bundle, and the second rename only lands
# inside the first's folder, where it is removed.
#
# Spotlight skips a folder whose name ends in .noindex. Indexed, the bundle was Spotlight's top
# answer to "Tabularr", and opening it shows nothing, because frankenphp with no arguments exits
# at once. LaunchServices still registers it, which tccutil needs.
SERVER_BUNDLES="$RUNTIME_DIR/frankenphp"
BUNDLE_TEMPLATE="$APP_ROOT/deploy/macos/server-bundle"


# A release ships the bundle ready made as deploy/macos/server-bundle/Tabularr.app, in the Mac app
# and in the Homebrew tarball alike, signed on the build rig with Tabularr's Developer ID and the
# hardened runtime, because that signature cannot be made on the user's Mac. The Mac window opens
# only a Server that carries it, and macOS keys every answer to the Team ID and the identifier
# instead of the code, so the bundle carries the release's version. It is copied file by file as it
# is and checked with codesign, and when the copy does not verify, the bundle runs where it is once
# codesign accepts it there. A bundle is built and signed ad hoc here only for a program folder
# that ships none, as a checkout or an older release does, or one that codesign refuses, and the
# window opens neither.
SIGNED_BUNDLE="$BUNDLE_TEMPLATE/Tabularr.app"

# The executable inside the bundle for this bundled frankenphp, made when no bundle with its
# key exists, or a failure, after which the server runs the bundled binary.
server_bundle() {
    local bundled="$1" app said
    [ "$(uname -s)" = Darwin ] || return 1
    case "$bundled" in */frankenphp) ;; *) return 1 ;; esac
    [ -x "$bundled" ] && [ -f "$BUNDLE_TEMPLATE/Info.plist" ] || return 1

    if [ -x "$SIGNED_BUNDLE/Contents/MacOS/frankenphp" ]; then
        if ! app="$(install_bundle signed "$SIGNED_BUNDLE")"; then
            app=""
            if said="$(codesign --verify --strict "$SIGNED_BUNDLE" 2>&1)"; then
                log "so the server runs the signed bundle where it is: $SIGNED_BUNDLE" >&2
                remove_other_bundles ""
                printf '%s
' "$SIGNED_BUNDLE/Contents/MacOS/frankenphp"
                return 0
            fi
            log "codesign does not accept $SIGNED_BUNDLE either: ${said:-no reason given}" >&2
            log "could not use the signed bundle $SIGNED_BUNDLE, so the server signs one of its own" >&2
        fi
    fi
    if [ -z "${app:-}" ]; then
        app="$(install_bundle ad-hoc "$bundled")" || {
            log "so the server runs $bundled" >&2
            return 1
        }
    fi

    remove_other_bundles "$(basename "$(dirname "$app")")"
    register_bundle -f "$app"
    printf '%s\n' "$app/Contents/MacOS/frankenphp"
}

# Every file of the bundle $1, one relative path a line, in a fixed order.
bundle_files() {
    (cd "$1" && find . -type f | LC_ALL=C sort)
}

# Makes the bundle for $2 under its key unless it exists, and prints its path. $1 is ad-hoc, for
# a frankenphp to wrap and sign here, or signed, for a bundle to copy.
install_bundle() {
    local kind="$1" source="$2" key folder app partial icon="" file
    if [ "$kind" = signed ]; then
        key="signed-$(bundle_files "$source" | while IFS= read -r file; do cat "$source/$file"; done | cksum | tr -s ' ' '-')" || return 1
    else
        [ -f "$BUNDLE_TEMPLATE/Tabularr.icns" ] && icon="$BUNDLE_TEMPLATE/Tabularr.icns"
        key="$(cat "$source" "$BUNDLE_TEMPLATE/Info.plist" ${icon:+"$icon"} | cksum | tr -s ' ' '-')" || return 1
    fi
    folder="$SERVER_BUNDLES/$key.noindex"
    app="$folder/Tabularr.app"

    # A key's folder with no executable is what an interrupted removal leaves, and it is made
    # again rather than run around for good.
    if [ -e "$folder" ] && [ ! -x "$app/Contents/MacOS/frankenphp" ]; then
        rm -rf "$folder"
    fi
    if [ ! -x "$app/Contents/MacOS/frankenphp" ]; then
        if ! { mkdir -p "$SERVER_BUNDLES" && partial="$(mktemp -d "$SERVER_BUNDLES/.partial.XXXXXX")"; }; then
            log "could not make a folder in $SERVER_BUNDLES for $source" >&2
            return 1
        fi
        # cat copies no extended attributes, so the bundle never inherits a quarantine flag
        # from the copy the Mac app made of itself.
        if [ "$kind" = signed ]; then
            if copy_signed_bundle "$source" "$partial/Tabularr.app" && [ ! -e "$folder" ] && mv "$partial" "$folder"; then
                log "copied $app from $source, which the server runs" >&2
            fi
        elif mkdir -p "$partial/Tabularr.app/Contents/MacOS" "$partial/Tabularr.app/Contents/Resources" \
            && cat "$BUNDLE_TEMPLATE/Info.plist" > "$partial/Tabularr.app/Contents/Info.plist" \
            && { [ -z "$icon" ] || cat "$icon" > "$partial/Tabularr.app/Contents/Resources/Tabularr.icns"; } \
            && cat "$source" > "$partial/Tabularr.app/Contents/MacOS/frankenphp" \
            && chmod 755 "$partial/Tabularr.app/Contents/MacOS/frankenphp" \
            && sign_bundle "$partial/Tabularr.app" \
            && [ ! -e "$folder" ] && mv "$partial" "$folder"; then
            log "built $app from $source, which the server runs" >&2
        fi
        rm -rf "$partial" "$folder/${partial##*/}"
        if [ ! -x "$app/Contents/MacOS/frankenphp" ]; then
            [ "$kind" = signed ] || log "could not build $app" >&2
            return 1
        fi
    fi

    printf '%s\n' "$app"
}

# Copies the signed bundle $1 to $2 byte for byte, keeping each file's executable bit, and
# succeeds only when codesign accepts the copy.
copy_signed_bundle() {
    local file said
    while IFS= read -r file; do
        mkdir -p "$(dirname "$2/$file")" && cat "$1/$file" > "$2/$file" || return 1
        if [ -x "$1/$file" ]; then chmod 755 "$2/$file" || return 1; fi
    done < <(bundle_files "$1")
    said="$(codesign --verify --strict "$2" 2>&1)" && return 0
    log "codesign does not accept the copy of $1: ${said:-no reason given}" >&2
    return 1
}

# Signs a bundle ad hoc, and logs what codesign said when it refuses.
sign_bundle() {
    local said
    said="$(codesign --force --sign - --timestamp=none "$1" 2>&1)" && return 0
    log "codesign could not sign $1: ${said:-no reason given}" >&2
    return 1
}

# The names of the bundle folders a running process runs from. A start beside a running server,
# as from a terminal, must not delete the executable that server starts its workers from.
bundles_in_use() {
    ps -A -ww -o command= 2>/dev/null | ROOT="$SERVER_BUNDLES/" awk '
        index($0, ENVIRON["ROOT"]) == 1 {
            name = substr($0, length(ENVIRON["ROOT"]) + 1)
            sub(/[\/ ].*/, "", name)
            print name
        }'
}

# Removes older bundles, a build a stopped start left over ten minutes ago, and the bare copy an
# earlier release ran, keeping the bundle folder named $1 and any a running process uses.
remove_other_bundles() {
    local entry name in_use
    in_use="$(bundles_in_use)"
    for entry in "$SERVER_BUNDLES"/* "$SERVER_BUNDLES"/.partial.*; do
        [ -e "$entry" ] || continue
        name="${entry##*/}"
        [ "$name" != "$1" ] || continue
        case "$name" in
            .partial.*) [ -n "$(find "$entry" -maxdepth 0 -mmin +10 2>/dev/null)" ] || continue ;;
        esac
        if printf '%s\n' "$in_use" | grep -qxF -e "$name"; then
            log "kept $entry, which a running process uses" >&2
            continue
        fi
        [ -d "$entry/Tabularr.app" ] && register_bundle -u "$entry/Tabularr.app"
        rm -rf "$entry"
    done
}

# macOS answers `tccutil reset All com.tabularr.tabularr.server`, the step that forgets the
# folder answers when Tabularr is removed, only for a bundle LaunchServices has registered,
# and nothing registers one that is never opened from Finder. -f registers it, -u forgets it.
LSREGISTER="${APP_LIFECYCLE_LSREGISTER:-/System/Library/Frameworks/CoreServices.framework/Frameworks/LaunchServices.framework/Support/lsregister}"

register_bundle() {
    [ -x "$LSREGISTER" ] || return 0
    "$LSREGISTER" "$1" "$2" >/dev/null 2>&1 || true
}

# The Mac app's server runs from a copy beside the app's settings, and its agent starts it at
# every sign-in whether or not the app is still installed. deploy/macos/tabularr-agent.sh
# records the app the copy came from in app-location: its folder on the first line, and its
# device and inode numbers on the second. When that app is in the Trash or deleted, the server
# stays down and removes the agents that name the copy or the app. The window's sign-in agent
# names the app as a whole argument to `open -a`, with no slash after it.
#
# A missing folder alone proves nothing, because a renamed or moved app keeps its inode. The
# inode is looked up in the Trash and then through /.vol, which macOS answers for any inode on
# a mounted volume, so a moved app is followed and its new folder recorded. The device number
# is trusted only while the app's old parent folder still carries it, because macOS numbers
# volumes as it mounts them. A deleted app is followed to another copy of the same build that
# Spotlight knows, and an app in the Trash is never followed. Anything the check cannot settle
# starts the server. A copy with no record, the Homebrew folder and every Linux shape skip the
# check.
LAUNCH_AGENTS="${HOME:-}/Library/LaunchAgents"
APP_LOCATION="$APP_ROOT/app-location"
VOLFS="${APP_LIFECYCLE_VOLFS:-/.vol}"
REMOVED_RECHECK_SECONDS="${APP_LIFECYCLE_REMOVED_RECHECK:-10}"

# "DEVICE INODE" for a path, or nothing.
file_id() {
    stat -f '%d %i' "$1" 2>/dev/null
}

is_app() {
    [ -d "$1/Contents/MacOS" ]
}

in_trash() {
    case "$1" in */.Trash/* | */.Trashes/*) return 0 ;; *) return 1 ;; esac
}

# Where the recorded app is now: "present", "moved <folder>", "trashed", "deleted" or
# "unknown".
app_whereabouts() {
    local app="$1" id="$2" parent_id item found
    is_app "$app" && { echo present; return; }
    [ -n "$id" ] || { echo unknown; return; }
    parent_id="$(file_id "$(dirname "$app")")"
    [ "${parent_id%% *}" = "${id%% *}" ] || { echo unknown; return; }
    for item in "${HOME:-/nonexistent}"/.Trash/*; do
        [ "$(file_id "$item")" = "$id" ] && { echo trashed; return; }
    done
    if [ -e "$VOLFS/${id%% *}/${id##* }" ]; then
        found="$(cd "$VOLFS/${id%% *}/${id##* }" 2>/dev/null && pwd -P)"
        if [ -n "$found" ] && in_trash "$found/"; then
            echo trashed
        elif [ -n "$found" ] && is_app "$found"; then
            echo "moved $found"
        else
            echo unknown
        fi
        return
    fi
    # /.vol answers only a device and inode pair, never a device alone, so the parent folder's
    # own pair shows that it answers for this volume.
    [ -e "$VOLFS/${parent_id%% *}/${parent_id##* }" ] && echo deleted || echo unknown
}

# An app Spotlight knows that holds this copy's own build, as after the app was copied to another
# folder and the original deleted. Only the places the window runs from count, so an app in a
# Trash, on a disk image or any other volume under /Volumes, or in a translocated copy is never
# followed, and neither is another build kept in Downloads.
indexed_app() {
    local found
    while IFS= read -r found; do
        [ -n "$found" ] && is_app "$found" || continue
        in_trash "$found/" && continue
        case "$found" in /Volumes/* | */AppTranslocation/*) continue ;; esac
        same_build "$found" || continue
        echo "$found"
        return
    done < <(mdfind "kMDItemCFBundleIdentifier == 'com.tabularr.tabularr'" 2>/dev/null)
}

# Whether an app carries the server build this copy was made from. The packaged build is stamped
# into AppVersion.php, so the two files match only for the same build.
same_build() {
    cmp -s "$1/Contents/Resources/server/src/Core/AppVersion.php" "$PROGRAM_DIR/src/Core/AppVersion.php"
}

# A path as a plist names it, with the three characters the window and tabularr-agent.sh escape.
xml_text() {
    printf '%s' "$1" | sed -e 's/&/\&amp;/g' -e 's/</\&lt;/g' -e 's/>/\&gt;/g'
}

# Records the app's new folder, and points the window's sign-in agent at it.
follow_moved_app() {
    local old new plist="$LAUNCH_AGENTS/com.tabularr.tabularr.window.plist"
    printf '%s\n%s\n' "$2" "$(file_id "$2")" > "$APP_LOCATION.new" && mv -f "$APP_LOCATION.new" "$APP_LOCATION"
    log "Tabularr.app, which this server came from, moved from $1 to $2, so the server follows it"
    # The plist's first program is the app's own executable, so the app folder is its prefix.
    old="$(xml_text "$1")"
    new="$(xml_text "$2")"
    [ -f "$plist" ] && grep -qF "<string>$old/" "$plist" || return 0
    # awk reads both strings from the environment, which keeps every character literal.
    FROM="<string>$old/" TO="<string>$new/" awk '
        { line = $0; out = ""
          while ((i = index(line, ENVIRON["FROM"])) > 0) {
              out = out substr(line, 1, i - 1) ENVIRON["TO"]
              line = substr(line, i + length(ENVIRON["FROM"]))
          }
          print out line }' "$plist" > "$plist.new" && mv -f "$plist.new" "$plist"
    log "pointed $plist at $2"
}

# Repairs an app that a stopped update-app.sh left half replaced. On a volume that cannot swap two
# folders in one step, a stop between the script's two renames leaves the old app beside its place
# as .Tabularr.app.old-<pid>, so it is moved back. What else a stopped update left there is deleted.
finish_stopped_update() {
    local app="$1" id="$2" parent left
    parent="$(dirname "$app")"
    for left in "$parent"/.Tabularr.app.old-* "$parent"/.Tabularr.app.update-*; do
        [ -d "$left" ] || continue
        # The brackets keep this line's own grep from being found.
        ps -A -ww -o command= 2>/dev/null | grep -q '/deploy/macos/update-app[.]sh ' && return 0
        if [ ! -e "$app" ] && is_app "$left" && [ "$(file_id "$left")" = "$id" ] && mv "$left" "$app"; then
            log "put Tabularr.app back at $app, because an update stopped before the new app took its place"
        elif is_app "$app"; then
            if rm -rf "$left" 2>/dev/null; then
                log "deleted $left, which a stopped update left"
            else
                log "could not delete $left, an earlier Tabularr.app that this account may not delete. The server does not use it"
            fi
        fi
    done
}

leave_if_app_removed() {
    local app id where plist
    [ -f "$APP_LOCATION" ] || return 0
    app="$(sed -n 1p "$APP_LOCATION")"
    id="$(sed -n 2p "$APP_LOCATION")"
    [ -n "$app" ] || return 0
    finish_stopped_update "$app" "$id"
    where="$(app_whereabouts "$app" "$id")"
    case "$where" in
        present | unknown) return 0 ;;
        moved\ *) follow_moved_app "$app" "${where#moved }"; return 0 ;;
    esac

    # Finder's Replace removes the old app before the new one is whole, so a start in that
    # moment looks again before it acts.
    sleep "$REMOVED_RECHECK_SECONDS"
    is_app "$app" && return 0
    # An app found in the Trash is the one the copy came from, so no other copy stands in for it.
    if [ "$where" = deleted ]; then
        local elsewhere
        elsewhere="$(indexed_app)"
        if [ -n "$elsewhere" ]; then
            follow_moved_app "$app" "$elsewhere"
            return 0
        fi
    fi

    log "Tabularr.app at $app, which this server came from, is $where, so the server stays down and removes its agents"
    local program_text app_text
    program_text="$(xml_text "$PROGRAM_DIR")"
    app_text="$(xml_text "$app")"
    for plist in "$LAUNCH_AGENTS"/com.tabularr.tabularr.*.plist; do
        [ -f "$plist" ] || continue
        if grep -qF -e "$program_text/" -e "$app_text/" -e "<string>$app_text</string>" "$plist"; then
            rm -f "$plist"
            log "removed $plist"
        fi
    done
    # The copy is the app's own, and the app makes a new one when it opens again. bash keeps
    # this script open, so it runs on to the exit.
    case "$PROGRAM_DIR" in
        */com.tabularr.tabularr.shell/server/?*)
            rm -rf "$PROGRAM_DIR"
            log "removed the server copy $PROGRAM_DIR"
            ;;
    esac
    stay_down "$EXIT_GAVE_UP"
}

# The Caddyfile the server command loads, from its --config argument.
server_caddyfile() {
    local previous=""
    for arg in "$@"; do
        case "$arg" in
            --config=*) echo "${arg#--config=}"; return ;;
        esac
        if [ "$previous" = "--config" ]; then
            echo "$arg"
            return
        fi
        previous="$arg"
    done
    echo "$RUNTIME_DIR/Caddyfile"
}

# Self-heal, and the refusals that stop a boot.
#
# provision seeds config.json and mints missing secrets, then the Caddyfile is rendered.
# Both are idempotent and do nothing on a healthy install, so a data root restored from
# backup or carried over from an older layout repairs itself on restart. Both write into the
# data root and never into the program directory, which is read-only at run time.
#
# They run before every launch, as deploy/run-app.ps1 does on Windows, so a restart from the
# app's power menu starts the server on what config.json says now. The web server's settings,
# such as Web Workers and PHP Threads, are lines of the Caddyfile, and a server started again on
# the previous file kept the previous numbers although the page says a restart applies them.
#
# They run here, in the main process, rather than as the unit's ExecStartPre. A refusal exits
# 78, which the unit names in RestartPreventExitStatus=. systemd applies that only to the main
# process, so as an ExecStartPre the refusal is retried, and because `systemctl status` prints
# the journal of the current invocation, the last invocation is always the rate-limited one
# that never ran provision. From the main process it fails on the first attempt and its own
# words are what an operator sees. deploy/run-app.ps1 does the same on Windows.
#
# Any other provisioning failure returns its status, and the caller counts it as a failed
# start, because a retry may fix it.
#
# Skipped when no frankenphp was given, which is the built-in-server dev path passing
# `php -S`. The launch loop skips it before a container's first launch, see
# PROVISIONED_BY_ENTRYPOINT.
self_heal() {
    local frankenphp="$1" caddyfile="$2" status render_output served
    case "$frankenphp" in
        */frankenphp) ;;
        *) return 0 ;;
    esac
    [ -x "$frankenphp" ] || return 0

    if [ -f "$APP_ROOT/bin/provision.php" ]; then
        "$frankenphp" php-cli "$APP_ROOT/bin/provision.php"
        status=$?
        if [ "$status" -eq "$EXIT_CONFIG" ]; then
            log "Tabularr cannot use this data folder for the reason above (exit $status), so the server is not started"
            stay_down "$EXIT_CONFIG"
        fi
        if [ "$status" -ne 0 ]; then
            log "Tabularr could not be set up (exit $status)"
            return "$status"
        fi
    fi

    # A failed render falls back to the previous Caddyfile, because a server on the previous
    # config beats no server. The fallback is taken only when every folder that file serves
    # is this install's web/ folder. A data root copied from another install carries that
    # install's Caddyfile, and starting on it serves the other install's code against this
    # data root.
    #
    # Exit 78 from the render means this binary's Mercure cannot serve the app's live
    # updates, so no previous config can work either, and starting on one would bury the
    # render's message under Caddy's parse error.
    if [ -f "$APP_ROOT/bin/render-caddyfile.php" ]; then
        # The render writes the data root's own Caddyfile, so the server's port is config.json's
        # server.port only when the server loads that file.
        [ "$caddyfile" != "$RUNTIME_DIR/Caddyfile" ] || PORT_FOLLOWS_CONFIG=1
        render_output="$("$frankenphp" php-cli "$APP_ROOT/bin/render-caddyfile.php" --write 2>&1)"
        status=$?
        if [ -n "$render_output" ]; then
            printf '%s\n' "$render_output"
        fi
        if [ "$status" -eq "$EXIT_CONFIG" ]; then
            log "this FrankenPHP's Mercure cannot serve Tabularr (exit 78), so the server is not started"
            stay_down "$EXIT_CONFIG"
        fi
        if [ "$status" -ne 0 ]; then
            served="$(foreign_root_in "$caddyfile")"
            if [ -n "$served" ]; then
                log "the web server's settings could not be made (exit $status), and the previous ones at $caddyfile serve $served rather than this install's $APP_ROOT/web, so the server is not started. Fix what the render reported and start the service again. The render said: ${render_output:-nothing}"
                stay_down "$EXIT_CONFIG"
            fi
            log "the web server's settings could not be made (exit $status); starting on the previous ones at $caddyfile, which serve this install's $APP_ROOT/web"
        fi
    fi
}

failed_starts=0
failed_start_wait="$FAILED_START_WAIT_SECONDS"

# The reason a start is waiting, where the window reads it when the data root is its account's
# own. A package's is not, and the window there reads PUBLIC_ISSUE.
# deploy/windows/startup-issue.ps1 writes the same file on Windows, and desktop/src/endpoint.rs
# names the folder.
STARTUP_ISSUE="$RUNTIME_DIR/startup/startup-issue.txt"

# How long one look at a held port lasts. bin/check-port.php answers within a second of the
# port freeing, and at the end of the look it reports the port still held, which refreshes the
# startup issue for a window opened meanwhile.
PORT_CHECK_SECONDS="${APP_LIFECYCLE_PORT_CHECK_SECONDS:-30}"

# How often a port that stays held is named in the log again.
PORT_REMINDER_SECONDS="${APP_LIFECYCLE_PORT_REMINDER_SECONDS:-3600}"

# Whether the server's port is config.json's server.port, through the Caddyfile self_heal renders.
# A wait for a held port then ends when the setting changes, as in deploy/run-app.ps1.
PORT_FOLLOWS_CONFIG=""

# How long a waiting supervisor naps between two reads of server.port. A person who reads that the
# port is held sets another one, and the server starts on it within a second. A look at the port
# that ends during a nap is noticed when the nap ends, so a nap is short.
PORT_SETTING_NAP_SECONDS=0.5

# Set when a wait ended because server.port changed, so the loop starts over, renders the new port,
# and provisioning moves the addresses that named the old port, before the server starts on it.
RENDER_AGAIN=""

# Whether the container's entrypoint has just provisioned and rendered, which it says with
# APP_LIFECYCLE_PROVISIONED, so the first launch does not do both again. Every later launch does,
# because a restart in a container applies config.json as it does anywhere else. The variable is
# taken out of the environment, so a server or a supervisor started from here does not inherit it.
PROVISIONED_BY_ENTRYPOINT="${APP_LIFECYCLE_PROVISIONED:-}"
unset APP_LIFECYCLE_PROVISIONED

write_startup_issue() {
    write_public_issue "$1"
    mkdir -p "${STARTUP_ISSUE%/*}" 2>/dev/null
    printf '%s\n' "$1" > "$STARTUP_ISSUE.$$.tmp" 2>/dev/null && mv -f "$STARTUP_ISSUE.$$.tmp" "$STARTUP_ISSUE" 2>/dev/null
}

clear_startup_issue() {
    rm -f "$STARTUP_ISSUE"
    clear_public_issue
}

# The kernel's listener tables this host has, which any account may read. Off Linux there are
# none, and the checks below then cost no process.
TCP_TABLES=""
for table in ${APP_LIFECYCLE_TCP_TABLES:-/proc/net/tcp /proc/net/tcp6}; do
    [ -r "$table" ] && TCP_TABLES="$TCP_TABLES $table"
done

# The port the rendered Caddyfile serves on, or nothing when it names none.
served_port() {
    sed -nE 's/^:([0-9]+)[[:space:]]*\{.*/\1/p' "$CADDYFILE" 2>/dev/null | head -n 1
}

# Whether anything listens on a port, on any of this machine's addresses. State 0A is LISTEN and
# the tables write the port in hex.
port_is_listening() {
    local hex
    [ -n "$1" ] && [ -n "$TCP_TABLES" ] || return 1
    printf -v hex '%04X' "$1"
    # shellcheck disable=SC2086
    grep -qE "^ *[0-9]+: [0-9A-F]+:$hex [0-9A-F]+:[0-9A-F]+ 0A " $TCP_TABLES 2>/dev/null
}

# The addresses asked whether a program accepts connections on the port before a start, where there
# are no tables, as on macOS. A listener on the IPv4 wildcard alone, such as `python3 -m http.server
# --bind 0.0.0.0`, does not stop the server binding the IPv6 wildcard there, so the server starts and
# every request to 127.0.0.1 reaches the other program, measured on macOS 27. A connection also
# finds another account's listener, which lsof cannot see.
PROBE_ADDRESSES="${APP_LIFECYCLE_PROBE_ADDRESSES-127.0.0.1 ::1}"

# Whether a program accepts a connection on a port at one of PROBE_ADDRESSES.
port_accepts_connections() {
    local address
    [ -n "$1" ] || return 1
    for address in $PROBE_ADDRESSES; do
        if (exec 3<> "/dev/tcp/$address/$1") 2>/dev/null; then
            return 0
        fi
    done
    return 1
}

# Whether another program holds the port before a start: the tables where there are some, and a
# connection where there are none.
port_is_taken() {
    if [ -n "$TCP_TABLES" ]; then
        port_is_listening "$1"
    else
        port_accepts_connections "$1"
    fi
}

# Asks the server on its served port for /api/health and reads the first line of the answer,
# which is the request that makes the server start its background runner again when the runner
# has stopped. It runs in the foreground, in a subshell that holds the connection, so this script
# keeps one background child at a time, and a server that does not answer holds the loop for
# RUNNER_CHECK_WAIT_SECONDS at most. The site listens on every address or on loopback alone,
# so 127.0.0.1 reaches it either way.
ask_server_for_health() {
    [ -n "$SERVED_PORT" ] || return 0
    (
        exec 3<> "/dev/tcp/127.0.0.1/$SERVED_PORT" || exit 0
        printf 'GET /api/health HTTP/1.0
Host: 127.0.0.1:%s
Accept: application/json

' "$SERVED_PORT" >&3
        read -r -t "$RUNNER_CHECK_WAIT_SECONDS" _ <&3
    ) < /dev/null > /dev/null 2>&1
}

# Whether the server is seen listening on its port. The tables name no process, so another
# program's listener is seen there too, and server_has_served asks again once the server is gone.
# Where there are no tables, as on macOS, the port is asked for a connection, which reads no file.
# lsof is not asked, because it reads every open file of the account, and a file on a share whose
# server has gone silent holds it in the kernel until macOS unmounts the share, ten minutes later
# with the default options. The start waited until no program accepted connections on the port,
# so a connection the port accepts now is the server's.
server_listens() {
    if [ -n "$TCP_TABLES" ]; then
        port_is_listening "$SERVED_PORT"
    else
        port_accepts_connections "$SERVED_PORT"
    fi
}

# Whether the server that just ended had started, so its end is a crash and not a failed start.
# A listener that outlives the server was another program's. Where nothing shows who listens, as
# with a Caddyfile that names no port, or with no tables and no address to ask, the time since the
# launch has to do.
server_has_served() {
    if [ -z "$SERVED_PORT" ] || [ -z "$TCP_TABLES$PROBE_ADDRESSES" ]; then
        [ $((SECONDS - launched_at)) -ge "$STARTED_SECONDS" ]
        return
    fi
    [ -n "$serving_since" ] && [ $((SECONDS - serving_since)) -ge "$STARTED_SECONDS" ] \
        && ! port_is_listening "$SERVED_PORT"
}

# server.port as config.json holds it now, in PORT_SETTING, or 0 when the server's port does not
# come from config.json, the file cannot be read, or the value is no port. A file that names no
# server.port is the default port, as for the render. It reads the file with bash's builtins alone,
# because it runs twice a second for as long as a wait lasts, and the app writes config.json one
# setting a line, with the whole file replaced at once.
PORT_SETTING=0
read_port_setting() {
    local json="" pattern='"server[.]port"[[:space:]]*:[[:space:]]*"?([0-9]{1,5})[^0-9]'
    PORT_SETTING=0
    [ -n "$PORT_FOLLOWS_CONFIG" ] && [ -r "$TABULARR_DATA_DIR/config.json" ] || return 0
    IFS= read -r -d '' json < "$TABULARR_DATA_DIR/config.json"
    if [[ $json =~ $pattern ]]; then
        PORT_SETTING=$((10#${BASH_REMATCH[1]}))
        [ "$PORT_SETTING" -ge 1 ] && [ "$PORT_SETTING" -le 65535 ] || PORT_SETTING=0
    elif [[ $json == *'"global_config"'* ]] && [[ $json != *'"server.port"'* ]]; then
        PORT_SETTING=7676
    fi
}

# The setting a change is measured from while a look at a held port runs, or nothing while no
# wait reads it. See port_check.
PORT_SETTING_AT_WAIT=""
NAP_PID=""

# Where bin/check-port.php writes its report while it runs. A stop signal ends port_check
# before it removes the file, so on_stop_signal removes it too.
PORT_CHECK_OUTPUT="$RUNTIME_DIR/port-check.$$.out"

# Runs bin/check-port.php with the given options and leaves its report in PORT_REPORT. It
# returns the script's status: 0 clear, 2 unreadable, 3 held. It runs in the background and is
# waited for, so a stop signal ends it at once. The dev path, with no frankenphp, answers 2.
#
# While PORT_SETTING_AT_WAIT names the setting a wait began with, it reads server.port between
# naps while the look runs, and ends the look and returns 4 when the setting names a port other
# than that one and the one served. A setting that already differed when the wait began is one the
# last start could not use, so it does not end the wait, which would only repeat that start.
PORT_REPORT=""
port_check() {
    local frankenphp="${SERVER_COMMAND[0]}" status
    PORT_REPORT=""
    case "$frankenphp" in */frankenphp) ;; *) return 2 ;; esac
    [ -x "$frankenphp" ] && [ -f "$APP_ROOT/bin/check-port.php" ] || return 2
    "$frankenphp" php-cli "$APP_ROOT/bin/check-port.php" "$@" < /dev/null > "$PORT_CHECK_OUTPUT" 2>/dev/null &
    WAIT_PID=$!
    # A wait for the port watches the port setting and the Mac app's launcher in short naps.
    while { [ -n "$PORT_SETTING_AT_WAIT" ] || [ -n "${LAUNCHER_PID:-}" ]; } && kill -0 "$WAIT_PID" 2>/dev/null; do
        sleep "$PORT_SETTING_NAP_SECONDS" &
        NAP_PID=$!
        wait "$NAP_PID"
        NAP_PID=""
        leave_if_launcher_ended
        [ -n "$PORT_SETTING_AT_WAIT" ] || continue
        read_port_setting
        if [ "$PORT_SETTING" -gt 0 ] && [ "$PORT_SETTING" != "$PORT_SETTING_AT_WAIT" ] && [ "$PORT_SETTING" != "$SERVED_PORT" ]; then
            kill "$WAIT_PID" 2>/dev/null
            wait "$WAIT_PID" 2>/dev/null
            WAIT_PID=""
            rm -f "$PORT_CHECK_OUTPUT"
            return 4
        fi
    done
    wait "$WAIT_PID"
    status=$?
    WAIT_PID=""
    PORT_REPORT="$(cat "$PORT_CHECK_OUTPUT" 2>/dev/null)"
    rm -f "$PORT_CHECK_OUTPUT"
    return "$status"
}

# Waits out a port another program holds and returns 0 once the port is free. It returns 1 at
# once when the port is not held, or when it cannot be read.
#
# It runs before a launch that a listener already on the port would fail, so the port report is
# the first thing the journal says and the web server's own bind error is never printed above
# it. It also runs after a launch that failed, where a return of 1 counts as any failure.
#
# A held port is not counted toward FAILED_START_LIMIT. Another account can hold the port for
# as long as it likes, and giving up after 155 s left the Server stopped once that account let
# go. So no server is launched while the port is held, the startup issue says why, and the
# server starts within a second of the port freeing. The report goes to app.log once, and the
# journal names the port again once an hour.
#
# The report tells a person to set server.port to a free port. When the setting changes during the
# wait, the wait ends within a second, RENDER_AGAIN asks the loop to render the new port, and the
# server starts on it, as deploy/run-app.ps1 does on Windows.
wait_out_a_held_port() {
    local since reminded status
    port_check
    [ "$?" -eq 3 ] || return 1

    since=$SECONDS
    reminded=$SECONDS
    printf '%s\n' "$PORT_REPORT"
    log "another program is using the port, so the server waits and starts once the port is free"
    notify_status "Waiting for port${SERVED_PORT:+ $SERVED_PORT}, which another program is using"
    write_startup_issue "$PORT_REPORT

Tabularr Server is waiting, and starts by itself once the port is free."

    read_port_setting
    PORT_SETTING_AT_WAIT=""
    [ -z "$PORT_FOLLOWS_CONFIG" ] || PORT_SETTING_AT_WAIT="$PORT_SETTING"
    while true; do
        port_check --no-log "--wait-seconds=$PORT_CHECK_SECONDS"
        status=$?
        case "$status" in
            4)
                PORT_SETTING_AT_WAIT=""
                log "server.port is now $PORT_SETTING, so the wait for port $SERVED_PORT ends and the server starts on port $PORT_SETTING once it is free"
                notify_status "Starting"
                clear_startup_issue
                RENDER_AGAIN=1
                return 0
                ;;
            0)
                PORT_SETTING_AT_WAIT=""
                log "the port is free after $((SECONDS - since))s; starting the server"
                notify_status "Starting"
                clear_startup_issue
                return 0
                ;;
            3)
                write_startup_issue "$PORT_REPORT

Tabularr Server is waiting, and starts by itself once the port is free."
                if [ $((SECONDS - reminded)) -ge "$PORT_REMINDER_SECONDS" ]; then
                    reminded=$SECONDS
                    log "the port is still held after $((SECONDS - since))s; the server starts once it is free"
                fi
                ;;
            *)
                PORT_SETTING_AT_WAIT=""
                log "the port could not be checked after $((SECONDS - since))s, so the wait for it ends"
                notify_status "Starting"
                clear_startup_issue
                return 1
                ;;
        esac
    done
}

# Counts a start that did not last, then gives up or waits before the next attempt.
failed_start() {
    failed_starts=$((failed_starts + 1))
    if [ "$failed_starts" -ge "$FAILED_START_LIMIT" ]; then
        notify_status "Not started: $failed_starts starts in a row failed"
        write_public_issue "Tabularr Server could not start after $failed_starts attempts, so it stays stopped. $PUBLIC_LOG_HINT"
        [ "$failed_starts" -ne 6 ] || failed_starts=six
        log "$1, $failed_starts times in a row, so it stays stopped (exit $EXIT_GAVE_UP). Fix the cause above, then start Tabularr again"
        stay_down "$EXIT_GAVE_UP"
    fi
    log "$1; starting it again in ${failed_start_wait}s (failed start $failed_starts of $FAILED_START_LIMIT)"
    notify_status "Start $failed_starts of $FAILED_START_LIMIT failed; trying again in ${failed_start_wait}s"
    write_public_issue "Tabularr Server could not start, and tries again in a moment. $PUBLIC_LOG_HINT"
    # In the background and waited for, so a stop signal ends the wait at once, and in short
    # naps under the Mac app's launcher, so the wait ends soon after the launcher does.
    sleep "$failed_start_wait" &
    WAIT_PID=$!
    while [ -n "${LAUNCHER_PID:-}" ] && kill -0 "$WAIT_PID" 2>/dev/null; do
        sleep "$PORT_SETTING_NAP_SECONDS" &
        NAP_PID=$!
        wait "$NAP_PID"
        NAP_PID=""
        leave_if_launcher_ended
    done
    wait "$WAIT_PID"
    WAIT_PID=""
    notify_status "Starting"
    failed_start_wait=$((failed_start_wait * 2))
}

# Sets the variable named $2 to the UTC time of the Unix time $1, as 2026-12-21T11:15:27Z, with
# no process of its own. The date comes from the count of days, by the civil calendar's rules.
utc_stamp() {
    local days=$(($1 / 86400 + 719468)) secs=$(($1 % 86400)) era doe yoe doy mp day month year
    era=$((days / 146097))
    doe=$((days - era * 146097))
    yoe=$(((doe - doe / 1460 + doe / 36524 - doe / 146096) / 365))
    doy=$((doe - (365 * yoe + yoe / 4 - yoe / 100)))
    mp=$(((5 * doy + 2) / 153))
    day=$((doy - (153 * mp + 2) / 5 + 1))
    month=$((mp < 10 ? mp + 3 : mp - 9))
    year=$((yoe + era * 400 + (month <= 2 ? 1 : 0)))
    printf -v "$2" '%04d-%02d-%02dT%02d:%02d:%02dZ' "$year" "$month" "$day" $((secs / 3600)) $((secs % 3600 / 60)) $((secs % 60))
}

# Written before the server is stopped. Under systemd's control-group kill the task workers
# get the same signal at the same moment, so the record has to exist before anything reads
# their rows. The kill also ends a process this function starts while systemd sends it, and a
# `date` ended that way left the record empty, so a run the stop ended read as a crash. Bash 4.2
# and newer read the clock themselves, and an older bash, such as the one macOS has, starts
# `date` again until one writes the time.
record_stop() {
    local now='' tries=0
    if printf -v now '%(%s)T' -1 2>/dev/null && [[ $now =~ ^[0-9]+$ ]]; then
        utc_stamp "$now" now
        printf '%s\n' "$now" > "$STOP_RECORD" 2>/dev/null || true
        return 0
    fi
    until date -u '+%Y-%m-%dT%H:%M:%SZ' > "$STOP_RECORD" 2>/dev/null; do
        tries=$((tries + 1))
        [ "$tries" -lt 20 ] || return 0
    done
}

# Waits for the process WAIT_PID names, which on_stop_signal has sent SIGTERM, so it never
# outlives this supervisor. It gets the same patience as the server, and then SIGKILL.
await_waited_process() {
    local pid="${WAIT_PID:-}" since=$SECONDS
    [ -n "$pid" ] || return 0
    while kill -0 "$pid" 2>/dev/null; do
        if [ $((SECONDS - since)) -ge "$STOP_TIMEOUT_SECONDS" ]; then
            log "process $pid did not stop within ${STOP_TIMEOUT_SECONDS}s; sending SIGKILL"
            kill -KILL "$pid" 2>/dev/null || true
            break
        fi
        sleep 0.1
    done
    wait "$pid" 2>/dev/null || true
}

# Stops as on a stop signal once the Mac app's launcher that runs this supervisor has ended. See
# LAUNCHER_PID.
leave_if_launcher_ended() {
    if [ -n "${LAUNCHER_PID:-}" ] && ! kill -0 "$LAUNCHER_PID" 2>/dev/null; then
        on_stop_signal "the launcher $LAUNCHER_PID that runs this supervisor ended, and launchd starts the agent again; stopping"
    fi
}

# Stops the server and this script, for a stop signal or for the reason given.
on_stop_signal() {
    record_stop
    log "${1:-supervisor received a stop signal}"
    notify_status "Stopping"
    # A signal can land between a child's start and the line that names it. This script runs one
    # background child at a time, so the one bash knows of is the one it did not name yet.
    if [ -z "${WAIT_PID:-}${SERVER_PID:-}" ]; then
        WAIT_PID="$(jobs -rp)"
    fi
    if [ -n "${WAIT_PID:-}" ]; then
        kill "$WAIT_PID" 2>/dev/null || true
    fi
    if [ -n "${NAP_PID:-}" ]; then
        kill "$NAP_PID" 2>/dev/null || true
    fi
    # On a Mac the other processes get their SIGTERM with the server's, as a control group's
    # do, and the one patience timer covers both. In a container they stop before the server, so
    # the server, which stops cleanly, is the last to close each database and removes its WAL
    # file, where a task worker or the background runner the container's end killed left it.
    if stops_its_own_processes; then
        signal_satellites "this install's other processes"
        [ "$(uname -s)" = Darwin ] || await_satellites
    fi
    if [ -n "${SERVER_PID:-}" ]; then
        stop_server "$SERVER_PID"
    fi
    await_waited_process
    rm -f "$PORT_CHECK_OUTPUT"
    await_satellites
    clear_startup_issue
    notify_status "Stopped"
    log "Tabularr stopped."
    exit 0
}

trap on_stop_signal INT TERM

# Under the Mac app's launcher, deploy/macos/launcher.c, launchd names the launcher as the agent's
# pid and runs this script as its child. The launcher passes every stop signal on, but a SIGKILL
# ends it alone, and launchd then starts the agent again while this script and its server run on,
# so two supervisors each ran a server, measured on macOS 27. This script notes the launcher here
# and stops as on a stop signal once the launcher is gone, whether it runs a server or waits,
# because a supervisor that waited for a held port or before a new start went on waiting beside
# the one launchd started, and took the port from it once the port was free.
LAUNCHER_PID=""
if [ "$(uname -s)" = Darwin ]; then
    case "${XPC_SERVICE_NAME:-0}" in
        0 | */*) ;;
        *)
            agent_pid="$(launchctl print "gui/$(id -u)/$XPC_SERVICE_NAME" 2>/dev/null | awk '$1 == "pid" && $2 == "=" { print $3; exit }')"
            if [ "$agent_pid" = "$PPID" ] && [ "$PPID" != "$$" ]; then
                LAUNCHER_PID=$PPID
            fi
            ;;
    esac
fi

leave_if_app_removed

SERVER_COMMAND=("$@")
if BUNDLED_SERVER="$(server_bundle "$1")"; then
    SERVER_COMMAND[0]="$BUNDLED_SERVER"
fi

CADDYFILE="$(server_caddyfile "$@")"
clear_startup_issue
notify_status "Starting"

while true; do
    # Every launch starts on what config.json says now: the first, a restart from the power menu,
    # a start after one that failed, and one after a wait that ended because server.port changed.
    RENDER_AGAIN=""
    if [ -n "$PROVISIONED_BY_ENTRYPOINT" ]; then
        PROVISIONED_BY_ENTRYPOINT=""
    else
        until self_heal "${SERVER_COMMAND[0]}" "$CADDYFILE"; do
            failed_start "Tabularr could not be set up"
        done
    fi

    # The port comes from the Caddyfile this launch reads. A port nobody listens on costs one
    # read of the tables, or a refused connection where there are none, and one somebody does is
    # asked about in full before a server is started.
    SERVED_PORT="$(served_port)"
    if port_is_taken "$SERVED_PORT" && wait_out_a_held_port; then
        failed_starts=0
        failed_start_wait="$FAILED_START_WAIT_SECONDS"
        [ -z "$RENDER_AGAIN" ] || continue
    fi

    # Clear anything left from a previous run before starting. A power cut between the app
    # writing an intent and this loop reading it would otherwise be acted on at the wrong
    # moment, and a stale "shutdown" is the worst version of that.
    rm -f "$INTENT_FILE"

    # A fresh id for this launch, inside the loop rather than once above it, because it has
    # to differ after a restart and a restart re-enters here without re-running the script.
    # The page that clicked Restart compares the id it was served with against the one
    # /api/health reports and reloads when they differ, which is how it notices a restart
    # too quick for its once-a-second poll to catch the app down. See
    # src/Core/Lifecycle/LaunchId.php.
    #
    # The kernel's uuid where it exists, which is every Linux this ships to, then `uuidgen`,
    # which macOS ships, and a nanoseconds-plus-pid fallback elsewhere. An older BSD `date`
    # prints a literal N for %N, so there the fallback differs through the pid alone. It only
    # has to differ from the previous launch's rather than be unguessable, because nothing
    # authenticates with it and it is served to any client that can reach /api/health.
    if [ -r /proc/sys/kernel/random/uuid ]; then
        APP_LAUNCH_ID="$(tr -d '-' < /proc/sys/kernel/random/uuid)"
    elif command -v uuidgen >/dev/null 2>&1; then
        APP_LAUNCH_ID="$(uuidgen | tr -d '-' | tr 'A-F' 'a-f')"
    else
        APP_LAUNCH_ID="$(date +%s%N)$$"
    fi
    export APP_LAUNCH_ID

    log "starting: ${SERVER_COMMAND[*]}"
    launched_at=$SECONDS
    "${SERVER_COMMAND[@]}" &
    SERVER_PID=$!

    intent=""
    # When the port was first seen listening, which is when the server began to serve.
    serving_since=""
    # When the server was last asked for /api/health, which keeps its background runner alive.
    health_asked_at=""
    while true; do
        if ! kill -0 "$SERVER_PID" 2>/dev/null; then
            # Exited on its own. No intent means a crash or an external stop, and either
            # way the decision to restart belongs to the service manager rather than to
            # this loop, which would otherwise fight its backoff.
            wait "$SERVER_PID"
            server_status=$?
            SERVER_PID=""
            intent="$(read_and_clear_intent)"
            if [ -z "$intent" ]; then
                up=$((SECONDS - launched_at))
                if server_has_served; then
                    log "the server stopped by itself (status $server_status) after ${up}s; supervisor exiting"
                    notify_status "Stopped: the server ended by itself with status $server_status"
                    exit "$server_status"
                fi
                ended="the server stopped by itself (status $server_status) after ${up}s"
                if wait_out_a_held_port; then
                    failed_starts=0
                    failed_start_wait="$FAILED_START_WAIT_SECONDS"
                else
                    failed_start "$ended"
                fi
                intent="relaunch"
            fi
            break
        fi

        leave_if_launcher_ended

        if [ -f "$INTENT_FILE" ]; then
            intent="$(read_and_clear_intent)"
            record_stop
            log "intent '$intent' received; stopping server $SERVER_PID"
            notify_status "Stopping"
            stop_server "$SERVER_PID"
            SERVER_PID=""
            break
        fi

        if program_moved; then
            record_stop
            log "the program folder $PROGRAM_DIR is no longer the one $APP_ROOT names, as after an upgrade; stopping server $SERVER_PID"
            stop_server "$SERVER_PID"
            SERVER_PID=""
            hand_over
        fi

        if [ -z "$serving_since" ] && server_listens; then
            serving_since=$SECONDS
            health_asked_at=$SECONDS
            notify_status "Running on port $SERVED_PORT"
            clear_public_issue
        fi

        if [ -n "$serving_since" ] && [ $((SECONDS - health_asked_at)) -ge "$RUNNER_CHECK_SECONDS" ]; then
            health_asked_at=$SECONDS
            ask_server_for_health
        fi

        # In the background and waited for, so a stop signal ends the nap at once, because bash
        # runs a trap only once a command in the foreground has ended.
        sleep "$POLL_SECONDS" &
        NAP_PID=$!
        wait "$NAP_PID"
        NAP_PID=""
    done

    case "$intent" in
        restart)
            # A server that stayed up until it was asked to restart has shown it can start.
            failed_starts=0
            failed_start_wait="$FAILED_START_WAIT_SECONDS"
            log "restarting"
            notify_status "Starting"
            ;;
        relaunch)
            ;;
        shutdown)
            # Written before the exit, because after it this process is gone. A timestamp
            # rather than an empty file, because it costs nothing and it is the first thing
            # anyone reading the data root wants to know.
            date -u '+%Y-%m-%dT%H:%M:%SZ' > "$SHUTDOWN_RECORD" 2>/dev/null || true
            stop_satellites_on_a_mac
            log "shutting down; supervisor exiting"
            notify_status "Stopped"
            leave_launchd
            exit 0
            ;;
        *)
            # An unrecognized intent is a contract violation rather than a reason to
            # guess. Staying down is the safe direction, because a wrong "restart" loops
            # forever.
            stop_satellites_on_a_mac
            log "unrecognized intent '$intent'; supervisor exiting"
            notify_status "Stopped"
            leave_launchd
            exit 0
            ;;
    esac
done
