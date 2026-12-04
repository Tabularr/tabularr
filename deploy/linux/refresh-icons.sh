#!/bin/sh
# Tells every running desktop session to reload its icons, so an upgrade that brings a new logo
# shows it at once. The package runs it as root after it installs the hicolor icons.
#
# KDE Plasma 5 keeps every icon it has drawn in memory for as long as plasmashell runs, and a
# new file under the same name changes nothing on the panel, the menu or the task manager until
# the next sign-in. The iconChanged signal on /KIconLoader is the one Plasma's own icon settings
# send, and every KDE program that hears it drops its icon caches and reads the files again.
# GNOME Shell needs no signal, because it rereads the icon theme when its cache file changes.
#
# A session bus accepts only its own user, so the signal goes out as each user who has one. A
# machine with no desktop has no listener, and nothing here can fail an install.

command -v busctl >/dev/null 2>&1 || exit 0
command -v runuser >/dev/null 2>&1 || exit 0

for bus in /run/user/*/bus; do
    [ -S "$bus" ] || continue
    uid="$(stat -c %u "$bus" 2>/dev/null)" || continue
    user="$(getent passwd "$uid" | cut -d: -f1)"
    [ -n "$user" ] || continue
    runuser -u "$user" -- busctl --address="unix:path=$bus" \
        emit /KIconLoader org.kde.KIconLoader iconChanged i 0 >/dev/null 2>&1 || true
done
exit 0
