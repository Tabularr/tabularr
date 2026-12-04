#!/bin/sh
#
# Installs, removes, starts and stops the per-user launchd agent that runs Tabularr's server
# on macOS.
#
# Usage:
#   deploy/macos/tabularr-agent.sh install|uninstall|start|stop|status
#
# install writes ~/Library/LaunchAgents/com.tabularr.tabularr.server.plist from the template
# beside this script, with this install's program folder and the data root, and loads it. The
# agent starts at once and again at every sign-in. uninstall unloads and removes it, and
# leaves the data root alone. stop sends the polite stop, so the agent stays loaded and stays
# down until start. A Shut down in the app unloads it instead, and start loads it again. Every
# command runs as the signed-in user and needs no password.
#
# The Homebrew route writes the same agent through `brew services`, from the formula's
# service block, under the same label, so either route's commands control the one agent.
#
# TABULARR_DATA_DIR overrides the data root, which defaults to ~/Library/Application Support/Tabularr,
# the default App\Config\AppDataRoot gives a Mac.

set -eu

LABEL=com.tabularr.tabularr.server
SCRIPT_DIR="$(cd "$(dirname "$0")" && pwd -P)"
PROGRAM="$(cd "$SCRIPT_DIR/../.." && pwd -P)"
TEMPLATE="$SCRIPT_DIR/$LABEL.plist"
TABULARR_DATA_DIR="${TABULARR_DATA_DIR:-$HOME/Library/Application Support/Tabularr}"
AGENTS="$HOME/Library/LaunchAgents"
PLIST="$AGENTS/$LABEL.plist"
DOMAIN="gui/$(id -u)"

say() { echo "[tabularr-agent] $*"; }
die() {
    echo "[tabularr-agent] error: $*" >&2
    exit 1
}

# A value as XML text and then as a sed replacement. The data root holds a space, and a
# folder name may hold an ampersand.
escaped() {
    printf '%s' "$1" | sed -e 's/&/\&amp;/g' -e 's/</\&lt;/g' -e 's/>/\&gt;/g' -e 's/[\\|&]/\\&/g'
}

is_loaded() {
    launchctl print "$DOMAIN/$LABEL" >/dev/null 2>&1
}

# Unload the agent and wait until launchd lets go of its label. bootout returns before that,
# and a bootstrap in the gap fails with status 5, which a Mac measured at 1.35 s. The wait
# covers the plist's 45 s ExitTimeOut, after which launchd has killed the server.
unload_agent() {
    is_loaded || return 0
    launchctl bootout "$DOMAIN/$LABEL" 2>/dev/null || true
    waited=0
    while is_loaded && [ "$waited" -lt 50 ]; do
        sleep 1
        waited=$((waited + 1))
    done
    ! is_loaded || die "launchd still holds $LABEL after $waited s"
}

# The Mac app registers the agent from its copy of the server, which outlives the app. When the
# app runs this script, `ps` names the app's executable as the parent, and the app's folder and
# its device and inode numbers are written into the copy's app-location file.
# deploy/run-app.sh reads it at each start, follows the app when it moves and stays down once
# it is in the Trash or deleted. A run from a shell, from Homebrew's folder, from a disk image
# or from macOS's translocated copy of a downloaded app records nothing.
record_app() {
    case "$PROGRAM" in */com.tabularr.tabularr.shell/server/*) ;; *) return 0 ;; esac
    caller="$(ps -o comm= -p "$PPID" 2>/dev/null || true)"
    case "$caller" in /*.app/Contents/MacOS/*) ;; *) return 0 ;; esac
    case "$caller" in /Volumes/* | */AppTranslocation/*) return 0 ;; esac
    app="${caller%%.app/Contents/MacOS/*}.app"
    [ -d "$app/Contents/Resources/server" ] || return 0
    printf '%s\n%s\n' "$app" "$(stat -f '%d %i' "$app")" > "$PROGRAM/app-location"
    say "recorded $app as the Tabularr.app this server came from"
}

install_agent() {
    [ -f "$TEMPLATE" ] || die "the agent template is missing: $TEMPLATE"
    record_app
    [ -x "$PROGRAM/runtime/frankenphp/frankenphp" ] || die "no server runtime under $PROGRAM"
    mkdir -p "$TABULARR_DATA_DIR/logs" "$AGENTS"

    program="$(escaped "$PROGRAM")"
    data_dir="$(escaped "$TABULARR_DATA_DIR")"
    rendered="$(mktemp "${TMPDIR:-/tmp}/tabularr-agent.XXXXXX")"
    sed -e "s|@PROGRAM@|$program|g" -e "s|@DATA_ROOT@|$data_dir|g" "$TEMPLATE" > "$rendered"
    plutil -lint "$rendered" >/dev/null || {
        rm -f "$rendered"
        die "the rendered agent is not a valid property list"
    }

    unload_agent
    mv "$rendered" "$PLIST"
    chmod 0644 "$PLIST"
    launchctl bootstrap "$DOMAIN" "$PLIST"
    say "installed $PLIST, serving $PROGRAM with the data root $TABULARR_DATA_DIR"
}

uninstall_agent() {
    unload_agent
    rm -f "$PLIST"
    say "removed the agent; the data root $TABULARR_DATA_DIR is left as it was"
}

start_agent() {
    if ! is_loaded; then
        [ -f "$PLIST" ] || die "the agent is not installed. Run: $0 install"
        launchctl bootstrap "$DOMAIN" "$PLIST"
        return
    fi
    launchctl kickstart "$DOMAIN/$LABEL"
}

# SIGTERM reaches run-app.sh, which stops the server politely and exits 0, and KeepAlive with
# SuccessfulExit false leaves a clean exit stopped.
stop_agent() {
    is_loaded || return 0
    launchctl kill SIGTERM "$DOMAIN/$LABEL" 2>/dev/null || true
}

case "${1:-}" in
    install) install_agent ;;
    uninstall) uninstall_agent ;;
    start) start_agent ;;
    stop) stop_agent ;;
    status) launchctl print "$DOMAIN/$LABEL" ;;
    *)
        echo "usage: $0 install|uninstall|start|stop|status" >&2
        exit 2
        ;;
esac
