#!/bin/sh
#
# The install test matrix for the macOS server under its launchd agent.
#
#   deploy/linux/verify-install.sh --shape macos [--rows T3,T8-T10] [--app-dir PATH]
#
# verify-install.sh hands the macos shape to this file, so the Linux rows stay as they are.
# It runs on the Mac, as the signed-in user whose agent it checks, and prints the same
# one-line verdicts with the same row numbers as the Linux harness:
#
#   T9 PASS  shutdown intent: the agent unloaded itself and stayed down for 40s
#
# The program folder defaults to Homebrew's, /opt/homebrew/opt/tabularr/libexec, and
# --app-dir names another, such as an app bundle's server folder. The data root is TABULARR_DATA_DIR,
# or ~/Library/Application Support/Tabularr.
#
# launchd's `runs` count, from `launchctl print`, stands in for systemd's NRestarts: it moves
# only when launchd spawned the job again. T8 to T10 and T15 stop, restart and kill the
# server, so the run ends with the agent started again.

set -u

ROWS=""
APP_DIR=/opt/homebrew/opt/tabularr/libexec

while [ $# -gt 0 ]; do
    case "$1" in
    --shape) shift 2 ;;
    --rows) ROWS="$2"; shift 2 ;;
    --app-dir) APP_DIR="$2"; shift 2 ;;
    *) echo "unknown argument: $1" >&2; exit 2 ;;
    esac
done

[ "$(uname -s)" = Darwin ] || { echo "the macos shape runs on the Mac" >&2; exit 2; }

TABULARR_DATA_DIR="${TABULARR_DATA_DIR:-$HOME/Library/Application Support/Tabularr}"
FRANKENPHP="$APP_DIR/runtime/frankenphp/frankenphp"
LABEL=com.tabularr.tabularr.server
DOMAIN="gui/$(id -u)"
TARGET="$DOMAIN/$LABEL"
PLIST="$HOME/Library/LaunchAgents/$LABEL.plist"
SUPERVISOR_LOGS="$TABULARR_DATA_DIR/logs/tabularr.out.log /opt/homebrew/var/log/tabularr.out.log"

PASS_COUNT=0
FAIL_COUNT=0
SKIP_COUNT=0
MANUAL_COUNT=0
CURRENT_ROW=""

pass()   { PASS_COUNT=$((PASS_COUNT + 1));     printf '%s PASS  %s\n' "$CURRENT_ROW" "$1"; }
fail()   { FAIL_COUNT=$((FAIL_COUNT + 1));     printf '%s FAIL  %s\n' "$CURRENT_ROW" "$1"; }
skip()   { SKIP_COUNT=$((SKIP_COUNT + 1));     printf '%s SKIP  %s\n' "$CURRENT_ROW" "$1"; }
manual() { MANUAL_COUNT=$((MANUAL_COUNT + 1)); printf '%s MANUAL %s\n' "$CURRENT_ROW" "$1"; }

row_selected() {
    [ -z "$ROWS" ] && return 0
    want="${1#T}"
    OLDIFS="$IFS"; IFS=','
    for part in $ROWS; do
        part="${part#T}"
        case "$part" in
        *-*)
            low="${part%%-*}"; high="${part##*-}"; high="${high#T}"
            if [ "$want" -ge "$low" ] && [ "$want" -le "$high" ]; then IFS="$OLDIFS"; return 0; fi
            ;;
        *) if [ "$want" = "$part" ]; then IFS="$OLDIFS"; return 0; fi ;;
        esac
    done
    IFS="$OLDIFS"
    return 1
}

row() {
    CURRENT_ROW="$1"
    row_selected "$1"
}

# One stat for both syntaxes: GNU coreutils' `-c` when it is on PATH, BSD's `-f` otherwise.
# The format is GNU's, and the three fields the rows read are translated for BSD.
file_stat() {
    if stat -c '%u' / >/dev/null 2>&1; then
        stat -c "$1" "$2" 2>/dev/null
    else
        stat -f "$(printf '%s' "$1" | sed -e 's/%u/%u/g' -e 's/%g/%g/g' -e 's/%a/%Lp/g')" "$2" 2>/dev/null
    fi
}

agent_field() {
    launchctl print "$TARGET" 2>/dev/null | sed -n "s/^[[:space:]]*$1 = //p" | head -1
}

agent_running() { [ "$(agent_field state)" = running ]; }

agent_runs() {
    runs="$(agent_field runs)"
    case "$runs" in '' | *[!0-9]*) echo "" ;; *) echo "$runs" ;; esac
}

# The supervisor is launchd's process for the job, and the server is the frankenphp child
# whose argv holds `run`, which no php-cli worker's does.
supervisor_pid() { agent_field pid; }

server_pid() {
    for p in $(pgrep -x frankenphp 2>/dev/null); do
        case " $(ps -o args= -p "$p" 2>/dev/null) " in
        *" run "*) echo "$p"; return ;;
        esac
    done
}

config_json() {
    {
        printf '<?php\n'
        printf '$raw = @file_get_contents(getenv("TABULARR_DATA_DIR") . "/config.json");\n'
        printf 'if ($raw === false) { echo "ERROR"; exit; }\n'
        printf '$c = json_decode((string) $raw, true);\n'
        printf 'if (!is_array($c)) { echo "ERROR"; exit; }\n'
        printf '%s\n' '$c = $c["global_config"] ?? [];'
        printf '%s\n' "$1"
    } >"${TMPDIR:-/tmp}/verify-config.php"
    TABULARR_DATA_DIR="$TABULARR_DATA_DIR" "$FRANKENPHP" php-cli "${TMPDIR:-/tmp}/verify-config.php" 2>/dev/null || echo ERROR
    rm -f "${TMPDIR:-/tmp}/verify-config.php"
}

is_error() {
    case "$1" in
    '' | *ERROR* | *Fatal* | *Warning*) return 0 ;;
    *) return 1 ;;
    esac
}

keys_fingerprint() {
    config_json '$a = $c["mercure_publisher_jwt_key"] ?? ""; $b = $c["mercure_subscriber_jwt_key"] ?? ""; echo ($a === "" || $b === "") ? "ERROR" : substr(hash("sha256", $a . "|" . $b), 0, 16);'
}

app_port() {
    port="$(config_json 'echo (int)($c["server"]["port"] ?? 0);')"
    case "$port" in
    '' | 0 | ERROR* | *[!0-9]*) echo 7676 ;;
    *) echo "$port" ;;
    esac
}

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
    waited=0
    while :; do
        code="$(curl -s -o /dev/null -w '%{http_code}' --max-time 5 "http://127.0.0.1:$1/" 2>/dev/null)"
        case "$code" in
        200 | 301 | 302 | 303 | 307 | 308 | 401 | 403) echo "$code"; return 0 ;;
        esac
        if [ "$code" = 503 ] && database_updating "$1"; then
            [ "$waited" -lt "$UPDATE_WAIT" ] || break
        else
            [ "$waited" -lt "$2" ] || break
        fi
        sleep 2
        waited=$((waited + 2))
    done
    echo ""
    return 1
}

app_responds() { [ -n "$(http_status "$(app_port)" 0)" ]; }

# Starts the agent again after a row stopped it, and waits for the app to answer. A Shut down
# unloads the agent, so a kickstart that finds no job loads the plist, as `brew services
# start` does.
start_again() {
    launchctl kickstart "$TARGET" >/dev/null 2>&1 || launchctl bootstrap "$DOMAIN" "$PLIST" >/dev/null 2>&1 || true
    http_status "$(app_port)" 60 >/dev/null
}

supervisor_log_since() {
    for log in $SUPERVISOR_LOGS; do
        [ -f "$log" ] && tail -n "+$1" "$log" 2>/dev/null
    done
}

log_lines() {
    total=0
    for log in $SUPERVISOR_LOGS; do
        [ -f "$log" ] && total=$((total + $(wc -l <"$log")))
    done
    echo "$total"
}

echo "== tabularr install verification: shape=macos =="
echo "== program: $APP_DIR"
echo

for r in 1 2; do
    if row "T$r"; then skip "belongs to the build on the rig, where deploy/macos/stage-payload.sh gates the runtime"; fi
done

# T3, the agent is loaded, running and answering.
if row T3; then
    port="$(app_port)"
    if ! launchctl print "$TARGET" >/dev/null 2>&1; then
        fail "fresh install: no launchd job $LABEL - run 'brew services start tabularr' or tabularr-agent.sh install"
    elif ! agent_running; then
        fail "fresh install: the agent is loaded and not running (last exit code $(agent_field 'last exit code'))"
    elif [ -z "$(http_status "$port" 60)" ]; then
        fail "fresh install: the agent is running and nothing answered on port $port within 60s"
    else
        pass "fresh install: the agent is running and the app answers on port $port"
    fi
fi

# T4, provisioning.
if row T4; then
    lengths="$(config_json '$a = $c["mercure_publisher_jwt_key"] ?? ""; $b = $c["mercure_subscriber_jwt_key"] ?? ""; echo strlen((string) $a) . " " . strlen((string) $b) . " " . ($a !== "" && $a !== $b ? "distinct" : "same");')"
    if is_error "$lengths"; then
        fail "provisioning: could not read config.json"
    else
        set -- $lengths
        if [ "$1" -lt 32 ] || [ "$2" -lt 32 ]; then
            fail "provisioning: a Mercure key is missing or too short (lengths $1/$2)"
        elif [ "$3" != distinct ]; then
            fail "provisioning: the publisher and subscriber keys are IDENTICAL"
        else
            pass "provisioning: both keys present ($1/$2 chars) and distinct"
        fi
    fi
    # The agent runs as the signed-in user, so that user owns what provisioning wrote.
    owner="$(file_stat '%u' "$TABULARR_DATA_DIR/config.json")"
    if [ "$owner" = "$(id -u)" ]; then
        pass "provisioning: the signed-in user owns config.json"
    else
        fail "provisioning: config.json is owned by uid '$owner', not the signed-in user"
    fi
fi

if row T5; then
    manual "uniqueness: install on a second Mac and compare this fingerprint - $(keys_fingerprint) - they must differ"
fi

# T6, idempotency.
if row T6; then
    before_fp="$(keys_fingerprint)"
    TABULARR_DATA_DIR="$TABULARR_DATA_DIR" "$FRANKENPHP" php-cli "$APP_DIR/bin/provision.php" >/dev/null 2>&1
    after_fp="$(keys_fingerprint)"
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
    code="$(curl -s -o /dev/null -w '%{http_code}' --max-time 8 "http://127.0.0.1:$(app_port)/.well-known/mercure?match=test" 2>/dev/null)"
    case "$code" in
    401 | 403) pass "hub gate: unauthenticated subscribe rejected (HTTP $code)" ;;
    200) fail "hub gate: an unauthenticated subscribe was ACCEPTED (HTTP 200)" ;;
    *) fail "hub gate: the subscribe answered HTTP $code, which is not the auth gate" ;;
    esac
fi

# T8, the restart power intent. The supervisor survives it and the server does not.
if row T8; then
    sup_before="$(supervisor_pid)"
    srv_before="$(server_pid)"
    mkdir -p "$TABULARR_DATA_DIR/runtime"
    echo restart >"$TABULARR_DATA_DIR/runtime/power-intent"
    sleep 12
    http_status "$(app_port)" 40 >/dev/null
    sup_after="$(supervisor_pid)"
    srv_after="$(server_pid)"
    if [ -z "$srv_before" ] || [ -z "$srv_after" ]; then
        fail "restart intent: could not find the server process ($srv_before -> $srv_after)"
    elif [ "$sup_before" != "$sup_after" ]; then
        fail "restart intent: the SUPERVISOR pid changed ($sup_before -> $sup_after) - launchd restarted the job instead"
    elif [ "$srv_before" = "$srv_after" ]; then
        fail "restart intent: the server pid did not change - the intent was ignored"
    elif ! app_responds; then
        fail "restart intent: the server was replaced and the app does not answer"
    else
        pass "restart intent: server replaced ($srv_before -> $srv_after), supervisor $sup_after unchanged"
    fi
fi

# T9, the shutdown power intent. run-app.sh unloads the agent and exits 0, so launchd neither
# restarts it nor keeps the label that a later bootstrap would fail on with status 5.
if row T9; then
    echo shutdown >"$TABULARR_DATA_DIR/runtime/power-intent"
    sleep 15
    if agent_running || app_responds; then
        fail "shutdown intent: the app is still serving 15s after the shutdown intent"
    elif launchctl print "$TARGET" >/dev/null 2>&1; then
        fail "shutdown intent: stopped, but launchd still holds $LABEL (last exit code '$(agent_field 'last exit code')'), so brew services start fails with 5"
    else
        sleep 25
        if launchctl print "$TARGET" >/dev/null 2>&1 || app_responds; then
            fail "shutdown intent: something loaded $LABEL again or the app answers within 40s"
        else
            pass "shutdown intent: the agent unloaded itself and stayed down for 40s"
        fi
    fi
    if launchctl bootstrap "$DOMAIN" "$PLIST" >/dev/null 2>&1 && http_status "$(app_port)" 60 >/dev/null; then
        pass "shutdown intent: launchctl bootstrap, which brew services start runs, brings it back"
    else
        fail "shutdown intent: launchctl bootstrap did NOT bring it back"
    fi
fi

# T10, the polite stop fits ExitTimeOut. A SIGKILL line from run-app.sh means it did not.
if row T10; then
    from="$(( $(log_lines) + 1 ))"
    start_ts="$(date +%s)"
    launchctl kill SIGTERM "$TARGET" >/dev/null 2>&1
    while agent_running && [ "$(( $(date +%s) - start_ts ))" -lt 50 ]; do sleep 1; done
    elapsed="$(( $(date +%s) - start_ts ))"
    if agent_running; then
        fail "stop budget: still running ${elapsed}s after SIGTERM"
    elif supervisor_log_since "$from" | grep -qi 'sending SIGKILL'; then
        fail "stop budget: run-app.sh sent SIGKILL - the drain was cut short"
    elif [ "$(agent_field 'last exit code')" != 0 ]; then
        fail "stop budget: stopped in ${elapsed}s with last exit code $(agent_field 'last exit code')"
    else
        pass "stop budget: stopped in ${elapsed}s with status 0 and no SIGKILL (ExitTimeOut 45)"
    fi
    start_again >/dev/null
fi

# Counts the FrankenPHP servers, not its php-cli children. It is a function because the
# bash 3.2 that macOS runs as sh cannot parse a case pattern inside a command substitution.
count_servers() {
    pgrep -x frankenphp | while read -r p; do
        case " $(ps -o args= -p "$p") " in
        *" run "*) echo "$p" ;;
        esac
    done | wc -l | tr -d ' '
}

# T15, crash restart. The server is killed once it has listened past run-app.sh's 60 s start
# window, so run-app.sh exits with the server's status and launchd restarts the job. run-app.sh
# looks for the listener every 5 s here, which the wait covers.
if row T15; then
    srv="$(server_pid)"
    runs_before="$(agent_runs)"
    if [ -z "$srv" ] || [ -z "$runs_before" ]; then
        fail "crash restart: could not find the server process or the agent's run count"
    else
        age="$(ps -o etime= -p "$srv" | tr -d ' ')"
        case "$age" in ??:?? | ?:??) sleep 80 ;; esac
        kill -9 "$srv" 2>/dev/null
        http_status "$(app_port)" 60 >/dev/null
        runs_after="$(agent_runs)"
        srv_after="$(server_pid)"
        if [ -z "$runs_after" ] || [ "$runs_after" -le "$runs_before" ]; then
            fail "crash restart: server $srv killed and launchd's run count did not move ($runs_before -> $runs_after)"
        elif ! app_responds; then
            fail "crash restart: launchd restarted the job ($runs_before -> $runs_after) and the app does not answer"
        else
            pass "crash restart: server $srv killed, launchd ran the job again ($runs_before -> $runs_after), new server $srv_after answers"
        fi
    fi

    sup="$(supervisor_pid)"
    runs_before="$(agent_runs)"
    if [ -n "$sup" ]; then
        kill -9 "$sup" 2>/dev/null
        sleep 15
        http_status "$(app_port)" 60 >/dev/null
        runs_after="$(agent_runs)"
        servers="$(count_servers)"
        if [ -z "$runs_after" ] || [ "$runs_after" -le "$runs_before" ]; then
            fail "supervisor kill: run-app.sh $sup killed and launchd did not run the job again"
        elif [ "$servers" != 1 ]; then
            fail "supervisor kill: $servers servers are running after the restart - the old one outlived its supervisor"
        elif ! app_responds; then
            fail "supervisor kill: launchd ran the job again and the app does not answer"
        else
            pass "supervisor kill: run-app.sh $sup killed, launchd ran the job again and one server answers"
        fi
    fi
fi

# T16, the port pre-flight answers through lsof and the wildcard bind.
if row T16; then
    TABULARR_DATA_DIR="$TABULARR_DATA_DIR" "$FRANKENPHP" php-cli "$APP_DIR/bin/check-port.php" --wait-seconds=2 >/dev/null 2>&1
    status=$?
    case "$status" in
    3) pass "port pre-flight: correctly reports the running app's own port as held (exit 3)" ;;
    0) fail "port pre-flight: reported CLEAR while the app is listening" ;;
    2) fail "port pre-flight: could not read the TCP listener table (exit 2)" ;;
    *) fail "port pre-flight: unexpected exit $status" ;;
    esac
fi

# T17, the media tools the formula declares, on the agent's PATH.
if row T17; then
    # launchctl print lists launchd's default environment before the job's own, and only
    # the job's block, indented one tab and titled `environment`, is what the agent runs with.
    agent_path="$(launchctl print "$TARGET" 2>/dev/null | awk '/^\tenvironment = \{/ { inside = 1; next } inside && /^\t\}/ { inside = 0 } inside && /PATH => / { sub(/^[[:space:]]*PATH => /, ""); print; exit }')"
    missing=""
    for tool in ffmpeg ffprobe mediainfo mkvmerge fswatch; do
        PATH="${agent_path:-/opt/homebrew/bin:/usr/bin:/bin}" command -v "$tool" >/dev/null 2>&1 || missing="$missing$tool "
    done
    if [ -z "$missing" ]; then
        pass "media tools: ffmpeg, ffprobe, mediainfo, mkvmerge and fswatch are on the agent's PATH"
    else
        fail "media tools: missing on the agent's PATH: $missing- brew install ffmpeg media-info mkvtoolnix fswatch"
    fi
fi

# T34, the server runs from the Tabularr bundle run-app.sh builds in the data root, so every
# privacy prompt names Tabularr and a grant outlives an upgrade.
if row T34; then
    srv="$(server_pid)"
    exe="$(ps -o comm= -p "${srv:-0}" 2>/dev/null)"
    bundle="${exe%/Contents/MacOS/frankenphp}"
    ident="$(codesign -dv "$bundle" 2>&1 | sed -n 's/^Identifier=//p')"
    case "$exe" in
    "$TABULARR_DATA_DIR"/runtime/frankenphp/*/Tabularr.app/Contents/MacOS/frankenphp)
        if [ "$ident" = "$LABEL" ]; then
            pass "server bundle: the server runs from $bundle, signed as $ident"
        else
            fail "server bundle: $bundle is signed as '${ident:-nothing}', not $LABEL"
        fi
        ;;
    "") fail "server bundle: no server process is running" ;;
    *) fail "server bundle: the server runs $exe, not a Tabularr bundle under the data root - see run-app.sh's log for why the build failed" ;;
    esac
fi

# T35, the agent starts through the launcher named Tabularr, the name macOS shows in Login Items
# and its background activity notice.
if row T35; then
    first="$(launchctl print "$TARGET" 2>/dev/null | awk '/^\tprogram = / { sub(/^\tprogram = /, ""); print; exit }')"
    case "$first" in
    */deploy/macos/Tabularr) pass "agent name: launchd starts $first, so Login Items names the agent Tabularr" ;;
    "") fail "agent name: no launchd job $LABEL" ;;
    *) fail "agent name: launchd starts $first, so Login Items names the agent ${first##*/}" ;;
    esac
fi

if row T19; then
    manual "reboot persistence: turn on automatic sign-in, restart the Mac, then re-run --rows T3,T4 - an agent starts at sign-in, not at boot"
fi

echo
echo "== $PASS_COUNT passed, $FAIL_COUNT failed, $SKIP_COUNT skipped, $MANUAL_COUNT manual =="
[ "$MANUAL_COUNT" -gt 0 ] && echo "== MANUAL rows are NOT passes: each names what a human still has to do =="
[ "$FAIL_COUNT" -eq 0 ] || exit 1
exit 0
