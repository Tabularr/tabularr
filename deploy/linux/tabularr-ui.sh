#!/bin/sh
#
# Opens Tabularr: the desktop window when this machine can show one, and the web
# interface in a browser otherwise. Both packages install it as /usr/bin/tabularr-ui,
# and it is what the desktop entry's Exec= runs.
#
# The window is /opt/tabularr/desktop/tabularr-desktop. It runs when four things
# hold, and the browser opens when any one of them does not:
#
#   1. The binary exists and is executable.
#   2. ldconfig knows libwebkit2gtk-4.1.so.0. The packages Recommend it rather than Depend on
#      it, so a server installed with --no-install-recommends has no WebKitGTK.
#   3. DISPLAY or WAYLAND_DISPLAY is set, because a window needs a display.
#   4. TABULARR_URL is unset. That variable names a browser address, often a remote one,
#      and the window only ever shows the server on this machine.
#
# The window resolves its port with the same cascade as the browser branch below, and asks the
# system where the Server listens when config.json cannot be read, so it needs no port argument.
# The launcher's own arguments go to it, which is how the autostart entry's `--tray` arrives. On a
# machine that cannot show the window, `--tray` opens nothing, because sign-in asked for a tray
# icon rather than a browser. docs/DESKTOP.md "Linux" states these rules.
#
# The browser branch opens the address the app serves on, and that address is not a constant,
# because server.port is a setting.
#
# The port has to be read, and on an ordinary desktop session it cannot be. config.json and
# the rendered Caddyfile both inline the Mercure JWT signing keys, so both are 0640
# tabularr:tabularr and unreadable by the person clicking the menu entry. The
# cascade below therefore degrades in steps:
#
#   1. $TABULARR_URL, the whole address, for a reverse proxy or a remote server.
#   2. $TABULARR_PORT, the port alone.
#   3. server.port from config.json, when this runs as root or as the service account, from
#      `sudo tabularr-ui` or a maintenance script, and the file is readable.
#   4. 7676, the shipped default, which is what most installs serve on and what the package
#      description and the closing install report both name.
#
# An operator who moved the port and wants the launcher to follow sets TABULARR_URL in
# their environment. There is no second copy of the port in an /etc file for the setting to
# drift away from.
#
# The port is read with the bundled runtime rather than a system php, because a Linux
# install of this app is not guaranteed to have one.

set -eu

APP_DIR=/opt/tabularr
TABULARR_DATA_DIR="${TABULARR_DATA_DIR:-/var/lib/tabularr}"
FRANKENPHP="$APP_DIR/runtime/frankenphp/frankenphp"
DESKTOP_BINARY="$APP_DIR/desktop/tabularr-desktop"
CONFIG="$TABULARR_DATA_DIR/config.json"
DEFAULT_PORT=7676

# ldconfig is in /sbin, which a desktop user's PATH does not include on Debian, so the
# absolute paths come first. `ldconfig -p` reads the cache and needs no root.
webkitgtk_is_installed() {
    for ldconfig in /sbin/ldconfig /usr/sbin/ldconfig ldconfig; do
        if command -v "$ldconfig" >/dev/null 2>&1; then
            "$ldconfig" -p 2>/dev/null | grep -q 'libwebkit2gtk-4\.1\.so\.0 '
            return
        fi
    done
    return 1
}

window_is_possible() {
    [ -z "${TABULARR_URL:-}" ] &&
        [ -n "${DISPLAY:-}${WAYLAND_DISPLAY:-}" ] &&
        [ -x "$DESKTOP_BINARY" ] &&
        webkitgtk_is_installed
}

if window_is_possible; then
    exec "$DESKTOP_BINARY" "$@"
fi

if [ "${1:-}" = "--tray" ]; then
    exit 0
fi

resolve_port() {
    if [ -n "${TABULARR_PORT:-}" ]; then
        echo "$TABULARR_PORT"
        return
    fi

    # `[ -r ]` comes first, because an unreadable config is the ordinary case here rather
    # than an error: the desktop user cannot read it and is not meant to. Everything below
    # is silenced for the same reason, because this runs from a menu entry with no terminal
    # attached and a diagnostic on stderr goes nowhere anyone reads.
    if [ -r "$CONFIG" ] && [ -x "$FRANKENPHP" ]; then
        # Two traps here, each of which produces a launcher that answers 7676 on a machine
        # serving 9191:
        #
        #   1. `frankenphp php-cli` takes a script path positionally. It is not the php CLI,
        #      it has no `-r` flag, and it cannot read /dev/stdin, which is the finding
        #      verify-install.sh's config_json() documents. The fragment is written to a
        #      file and the file is run.
        #   2. The port is the flat key `server.port` under `global_config`. A nested
        #      $c["server"]["port"] returns nothing, at the root or under `global_config`,
        #      and nothing cannot be told from an unconfigured port.
        #
        # An editor can save config.json with a UTF-8 byte order mark, which json_decode()
        # refuses, so the fragment drops it first.
        #
        # The path travels in the environment rather than being interpolated into the PHP
        # source, because a data root with a quote in it would be a syntax error. PHPRC names
        # the php.ini that turns PHP's URL reads off, as it does for every shipped PHP run.
        script="$(mktemp /tmp/tabularr-ui.XXXXXX 2>/dev/null || echo '')"
        if [ -n "$script" ]; then
            {
                echo '<?php'
                echo '$raw = @file_get_contents((string)getenv("TABULARR_CONFIG_PATH"));'
                # printf rather than echo, because dash's echo reads backslash escapes.
                printf '%s\n' '$raw = is_string($raw) && str_starts_with($raw, "\xEF\xBB\xBF") ? substr($raw, 3) : $raw;'
                echo '$c = is_string($raw) ? json_decode($raw, true) : null;'
                echo '$c = is_array($c) ? ($c["global_config"] ?? []) : [];'
                echo 'echo is_array($c) ? (int)($c["server.port"] ?? 0) : 0;'
            } >"$script"
            port="$(PHPRC="$APP_DIR/deploy/php.posix.ini" TABULARR_CONFIG_PATH="$CONFIG" "$FRANKENPHP" php-cli "$script" 2>/dev/null || true)"
            rm -f "$script"

            case "$port" in
            '' | 0 | *[!0-9]*) ;;
            *)
                echo "$port"
                return
                ;;
            esac
        fi
    fi

    echo "$DEFAULT_PORT"
}

if [ -n "${TABULARR_URL:-}" ]; then
    URL="$TABULARR_URL"
else
    URL="http://localhost:$(resolve_port)/"
fi

# xdg-open comes first, because it honors the session's default browser. The fallbacks are
# for a box with no xdg-utils, such as a slim server install that still has a desktop
# session, where nothing happening would be the only symptom.
for opener in xdg-open gio kde-open open; do
    if command -v "$opener" >/dev/null 2>&1; then
        case "$opener" in
        gio) exec gio open "$URL" ;;
        *) exec "$opener" "$URL" ;;
        esac
    fi
done

# There is nothing to open it with, so the address is printed rather than the script exiting
# without a word. A terminal invocation is the case where this branch is both reachable and
# read.
echo "Tabularr is at $URL" >&2
echo "Open that address in a web browser. This system has no program that opens one." >&2
exit 1
