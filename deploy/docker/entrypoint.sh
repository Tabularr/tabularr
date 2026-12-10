#!/bin/sh
#
# Container entrypoint, and the third implementation of the install-time sequence. It adopts
# PUID and PGID and drops privileges, provisions, runs render-caddyfile --write, then execs
# the supervisor.
#
# docs/PACKAGING.md "The container image" describes the design. The differences from the
# .deb are the ones a container forces: no dpkg, no systemd, no service account creation
# because the image ships the user, and a supervisor that is the container's own process
# rather than something an init system starts.
#
# Every line of this file below the prologue runs unprivileged. When the container starts as
# root the prologue adopts PUID and PGID and re-execs this same script as that user, so the
# rest of the file, the app and every process the app spawns are that user. The privileged
# window is the twenty lines under the PUID/PGID heading.

set -eu

TABULARR_DATA_DIR="${TABULARR_DATA_DIR:-/data}"
export TABULARR_DATA_DIR

APP_DIR=/app
FRANKENPHP=/usr/local/bin/frankenphp

# The account the image ships, named once. Its ids are read from the passwd and group
# entries rather than restated as 1000, because the block below moves them.
APP_USER=tabularr
APP_GROUP=tabularr

# What this application puts in its own data root. The app builds these paths six ways:
#
#   App\Config\AppDataRoot                      config.json, runtime, support, tasks
#   DirectoryValidator::DATA_SUBDIRS            logs, databases, temp, transcode, backups
#   Config::resolveDataSubDir()                 the same, from the other end
#   DirectorySizeMeter::targets()               cache, the app's own inventory
#   ManagedToolPaths::root()                    tools, built with DIRECTORY_SEPARATOR
#   the Dockerfile's XDG_* variables            .config and .local, for Caddy's state
#
# A name missing from this list is treated as unrecognized. `cache` is the costly omission,
# because the artwork cache is a file per title and on a real install runs far past
# UNKNOWN_CHILD_CAP. A remap then logs that the app's own cache looks like a library rather
# than a data root, leaves it owned by the previous uid, and every cover write after that
# fails, which is the failure this allowlist exists to prevent.
#
# `trash` is not here even though DirectorySizeMeter names it. Config::getTrashDir() has no
# {data_dir}/trash fallback, because trash sits on the media filesystem so a trash move
# stays a rename, so a directory of that name in the data root holds somebody's media and is
# what the unknown-child cap is for.
#
# Tests\Unit\Deployment\ContainerUidRemapTest reads all of those sources and fails if a
# data root directory exists there and is missing here.
KNOWN_DATA_ROOT_CHILDREN='config.json claim-code.txt databases logs runtime support tasks scripts temp transcode backups library-lists watch-history exports cache tools .config .local'

# How many entries an unrecognized top-level directory may hold and still be taken over.
# Something this app dropped in the data root holds tens of entries and a library does
# not, so the number sits far below any library and far above anything the app creates.
UNKNOWN_CHILD_CAP=1000

# The outer net under the allowlist. A walk this large is pathological rather than large,
# and rewriting somebody's storage for minutes without saying so is not the behavior to
# have.
#
# It is not the library guard, which is the allowlist above, so the number stays clear of
# the app's own legitimate size. The artwork cache is one file per title, so a large library
# puts six figures under `cache/` and a cap of 50,000 would refuse to start a container
# whose data root was correct.
DATA_ROOT_ENTRY_CAP=500000

# The status of a refused start, sysexits.h EX_CONFIG. The systemd unit and the Podman quadlet
# name it in RestartPreventExitStatus=, so a refusal stays down there instead of restarting.
EXIT_REFUSED=78

log() {
    printf '[entrypoint] %s\n' "$*"
}

# Decodes a path of the mount table, which spells a space as \040, into $decoded. A path with no
# backslash is taken as it is, which saves a process per line.
#
# printf reads up to three digits after \0, so an escape followed by a digit would take that
# digit with it. A 0 before each escape fills the three.
decode_mount() {
    case "$1" in
    *\\*) decoded="$(printf '%b' "$(printf '%s' "$1" | sed 's/\\\([0-7][0-7][0-7]\)/\\0\1/g')")" ;;
    *) decoded="$1" ;;
    esac
}

# Holds the container up with the port closed, as `entrypoint.sh parked <why>`.
#
# A park is a process of its own with its reason among its arguments, which is how
# healthcheck.php tells a parked container from one that still starts. A marker file would need
# a folder this container may write, and a refused start often has none.
#
# The sleep is backgrounded and waited on because a POSIX shell only runs a trap between
# commands, so a foreground sleep would hold SIGTERM for its whole duration and turn every
# `docker stop` into a 45 s wait ending in SIGKILL.
if [ "${1:-}" = parked ]; then
    case "${2:-}" in
    refused) parked_exit="$EXIT_REFUSED" ;;
    *) parked_exit=0 ;;
    esac
    trap 'log "stopping the container"; exit "$parked_exit"' INT TERM
    while true; do
        sleep 3600 &
        wait "$!" || true
    done
fi

# Becomes the park above, for `refused` or `shutdown`.
park() {
    exec /bin/sh "$0" parked "$1"
}

# Ends a start this script refused.
#
# Everything it checks comes from the image, the volume and the environment, and a restart
# changes none of them, so every refusal exits EXIT_REFUSED. Under TABULARR_STAY_DOWN the
# restart policy starts an exited container again whatever its status, so the container parks
# instead, with the port closed, until it is stopped or restarted.
refuse_start() {
    if [ -n "${TABULARR_STAY_DOWN:-}" ]; then
        # On stderr with the FATAL lines, because `docker logs` orders two streams by arrival.
        log "Tabularr did not start. Fix what is named above, then restart the container." >&2
        park refused
    fi
    exit "$EXIT_REFUSED"
}

# Prints FATAL plus any number of explanatory lines, then refuses the start.
#
# deploy/linux/verify-install.sh greps for the word FATAL on the first line to tell a
# container that refused to start and said why from one that died. `docker logs` is the only
# place a container failure is visible.
fatal() {
    printf '[entrypoint] FATAL: %s\n' "$1" >&2
    shift
    for extra in "$@"; do
        printf '[entrypoint] %s\n' "$extra" >&2
    done
    refuse_start
}

# The data root has to be an absolute path that is not the filesystem root, and that is
# checked before anything reads it. The ownership fix chowns the data root itself before any
# of its own caps apply, so a TABULARR_DATA_DIR of "/" hands the container's root directory to the
# app user. A relative one resolves against whatever directory this started in, which is a
# different bug on every shape.
case "$TABULARR_DATA_DIR" in
/*) ;;
*)
    fatal "TABULARR_DATA_DIR must start with a slash, and it is '$TABULARR_DATA_DIR'." \
        "Remove TABULARR_DATA_DIR to use /data."
    ;;
esac

# The data root is canonicalized once, here, and everything downstream uses the result.
#
# Rejecting the literal string "/" is not enough, because the shell compares text while the
# kernel compares paths. `//` is not "/" as a string and is the same directory, so the chown
# below runs on the container's root and /etc comes back owned by the app user, which is
# root at the next `docker exec`. `//data`, `/./data` and `/data/..` each defeat the prune,
# which compares "$data_prefix"/* against /proc/self/mounts and so sees canonical paths.
# Nothing matches, no mount is pruned, and a nested media mount becomes an ordinary unknown
# directory.
#
# `cd … && pwd -P` collapses duplicate slashes, `.`, `..` and symlinks into the one
# spelling the kernel uses, which is the spelling /proc/self/mounts reports, so the two
# agree by construction. The refusal of "/" runs against the canonical value, so `//` and
# `/./` are refused with it.
#
# The mkdir comes first, because a data root that does not exist yet cannot be cd'd into and
# creating it is this entrypoint's job on a fresh named volume.
mkdir -p "$TABULARR_DATA_DIR" 2>/dev/null || true
canonical_data_dir="$(cd "$TABULARR_DATA_DIR" 2>/dev/null && pwd -P)" || canonical_data_dir=''

if [ -z "$canonical_data_dir" ]; then
    fatal "the data folder $TABULARR_DATA_DIR does not exist and could not be created." \
        "Tabularr's settings, databases, and logs go there. If you mounted a folder at" \
        "$TABULARR_DATA_DIR, check that it exists on the host and that the container may open it."
fi

case "$canonical_data_dir" in
/)
    fatal "TABULARR_DATA_DIR is the top folder of the container ('$TABULARR_DATA_DIR')." \
        "Tabularr takes over its data folder and fills it with its settings, databases," \
        "and logs, so it needs a folder of its own. Remove TABULARR_DATA_DIR to use /data."
    ;;
esac

# Exported, so the re-executed unprivileged half, run-app.sh and the PHP that reads
# TABULARR_DATA_DIR all see the same spelling this file made its decisions about.
TABULARR_DATA_DIR="$canonical_data_dir"
export TABULARR_DATA_DIR

# Reads what the data root is kept on from the kernel's mount table, into these variables:
#
#   data_kind        folder, volume, anonymous, memory, unmounted, or unknown
#   data_mount       the mount the data root is on, or inside of
#   data_volume      the name of a volume
#   data_anonymous_volume  the 64-digit name of a volume nobody named
#   data_read_only   1 when that mount is read-only
#   other_mounts     every other folder somebody mounted, as "/dat, /media"
#
# The image declares /data a volume, so a container that mounts nothing there gets one of its
# own, whose name is 64 hex digits. Docker and Podman keep a volume in a folder named for it,
# so the name is in the mount's root. A mount above the data root keeps it and one below does
# not, so the longest mount the data root starts with decides, and the last of two at one path
# is the one on top. docs/PACKAGING.md "Where a container keeps its data" has the shapes.
read_data_mount() {
    data_kind=unknown
    data_mount=''
    data_volume=''
    data_anonymous_volume=''
    data_read_only=''
    other_mounts=''
    if [ ! -r /proc/self/mountinfo ]; then
        return 0
    fi

    data_root=''
    data_type=''
    while read -r _id _parent _device mount_root mount_point mount_options mount_rest; do
        decode_mount "$mount_point"
        mount_point="$decoded"
        mount_prefix="${mount_point%/}"
        case "$TABULARR_DATA_DIR" in
        "$mount_point" | "$mount_prefix"/*) ;;
        *) continue ;;
        esac
        if [ "${#mount_point}" -lt "${#data_mount}" ]; then
            continue
        fi
        data_mount="$mount_point"
        decode_mount "$mount_root"
        data_root="$decoded"
        # The fields after the optional ones, which " - " ends: type, source, superblock options.
        case "$mount_rest" in
        "- "*) mount_rest="${mount_rest#- }" ;;
        *) mount_rest="${mount_rest#* - }" ;;
        esac
        data_type="${mount_rest%% *}"
        data_read_only=''
        case ",$mount_options,${mount_rest##* }," in
        *,ro,*) data_read_only=1 ;;
        esac
    done </proc/self/mountinfo

    if [ -z "$data_mount" ]; then
        return 0
    fi
    read_other_mounts

    if [ "$data_mount" = / ]; then
        data_kind=unmounted
        return 0
    fi
    case "$data_type" in
    tmpfs | ramfs)
        data_kind=memory
        return 0
        ;;
    esac
    if is_anonymous_volume "$data_root"; then
        data_kind=anonymous
        data_anonymous_volume="$anonymous_name"
        return 0
    fi

    data_kind=folder
    case "$data_root" in
    */volumes/*/_data)
        data_volume="${data_root%/_data}"
        data_volume="${data_volume##*/}"
        data_kind=volume
        ;;
    esac
}

# Says whether $1 is the root of a volume nobody named.
is_anonymous_volume() {
    case "$1" in
    */_data) ;;
    *) return 1 ;;
    esac
    anonymous_name="${1%/_data}"
    anonymous_name="${anonymous_name##*/}"
    if [ "${#anonymous_name}" -ne 64 ]; then
        return 1
    fi
    case "$anonymous_name" in
    *[!0-9a-f]*) return 1 ;;
    esac
    return 0
}

# The mounts that are neither the data root's nor the runtime's own, so a person who mounted
# the wrong path sees the path they mounted.
read_other_mounts() {
    while read -r _id _parent _device mount_root mount_point _rest; do
        decode_mount "$mount_point"
        mount_point="$decoded"
        case "$mount_point" in
        / | "$data_mount" | /proc | /proc/* | /sys | /sys/* | /dev | /dev/* | /run | /run/* | /etc/* | /usr/* | /sbin/*) continue ;;
        esac
        if is_anonymous_volume "$mount_root"; then
            continue
        fi
        other_mounts="${other_mounts:+$other_mounts, }$mount_point"
    done </proc/self/mountinfo
}

read_data_mount

# A folder mounted read-only is told apart from one that belongs to somebody else, because
# chown fails on both and only this one is fixed in the line that mounts it.
if [ -n "$data_read_only" ] && [ "$data_mount" != / ]; then
    fatal "the data folder $TABULARR_DATA_DIR is mounted read-only." \
        "Tabularr keeps its settings, databases, and logs there, so it cannot run until it can" \
        "write. Remove \`:ro\` from the line that mounts $data_mount, or make the filesystem it" \
        "is on writable on the host."
fi

# Strips leading zeros from a validated, all-digit id.
#
# It does not use `$((value))`. POSIX arithmetic reads a leading zero as octal, so a PUID of
# 01000 becomes uid 512, a plausible number and the wrong account. The comparison in the
# `--user` branch below normalizes for the same reason: `usermod` reads "01000" as decimal
# 1000, so an un-normalized string compare afterwards reports a PUID that was honored as
# ignored.
strip_leading_zeros() {
    value="$1"
    while [ "${#value}" -gt 1 ] && [ "${value#0}" != "$value" ]; do
        value="${value#0}"
    done
    printf '%s' "$value"
}

# Backslash-escapes the four characters find's -path treats as glob metacharacters, plus the
# backslash itself.
#
# `-path "$mountpoint"` is a pattern rather than a string. A mount point containing [, ], *
# or ? does not match itself, so the one thing the prune exists to skip is walked into.
# Escaped, find matches it literally.
escape_glob() {
    printf '%s' "$1" | sed 's/[][*?\]/\\&/g'
}

# PUID and PGID adopt the ids the operator's storage already uses.
#
# This is the linuxserver.io convention a NAS app template expects. PUID and PGID name the
# uid and gid the app should run as, the entrypoint adopts them while it still has the
# privilege to, and it drops before anything else happens. Both default to the ids the image
# was built with, so a container that sets neither behaves as it did before this block.
#
# The cost is that the container starts as root, so tini as PID 1 is root for the
# container's life and `docker exec` without `-u` lands as root. What it buys is the half
# `--user` cannot do. A container told to run as 3000:3000 cannot make /data writable for
# 3000, so the operator is sent to the host to chown it, and on a NAS whose app UI has
# PUID/PGID fields and no shell that is where the install stops. With PUID the container
# fixes its own data root, and only the parts of it that are its own. It leaves a mount
# under it and a directory it does not recognize alone, and logs what it left. See
# take_ownership_of_the_data_root().
#
# docs/PACKAGING.md "The container image" states this trade. `user: <uid>:<gid>` still
# works, T21 proves it, and this block steps aside for it. The app never runs as root on
# any path through this file.

# Refuse anything that is not a plain, non-zero number. $1 is the variable, $2 the option that
# makes `id` print its number, $3 and $4 the same of the other variable, and $5 the value.
validate_id() {
    name="$1"
    value="$5"

    case "$value" in
    '' | *[!0-9]*)
        fatal "$name must be a number, and it is '$value'." \
            "Use the number \`id $2\` prints on the host for the account that owns your media," \
            "and for $3 the one \`id $4\` prints. The container does not know your host's" \
            "account names."
        ;;
    esac

    # The length test comes first, because a twenty-digit value overflows the shell's own
    # integers and the numeric comparison meant to catch it is then the thing that
    # misbehaves.
    if [ "${#value}" -gt 10 ] || [ "$value" -gt 4294967294 ]; then
        fatal "$name is $value, which is too large. The largest is 4294967294."
    fi

    if [ "$value" -eq 0 ]; then
        fatal "$name is 0, which is the administrator account, root." \
            "Tabularr does not run as root. Set PUID and PGID to the account that owns your" \
            "media. On the host, this prints both numbers:" \
            "    stat -c '%u %g' /path/you/mounted"
    fi
}

# The data root's own children, and nothing else, change hands.
#
# This block could destroy a library, so four independent guards stand between it and
# one:
#
#   1. The known-children allowlist. The walk descends only into the directories this
#      application creates in its own data root, $KNOWN_DATA_ROOT_CHILDREN, gated against
#      the PHP that creates them. A top-level directory nobody here recognizes is counted
#      first and taken over only if it is small, and one holding $UNKNOWN_CHILD_CAP entries
#      or more is left alone with its path logged. That protects a library the
#      operator keeps as a plain subdirectory of a bind-mounted data root, which is not a
#      mount, so no mount-table reading can see it, and which the entry cap alone would not
#      save either, because 50,000 files is an ordinary library.
#   2. The mount-table prune. Every mount point under the data root is read from
#      /proc/self/mounts and pruned by path, glob-escaped by escape_glob. A library
#      bind-mounted inside the data root at /data/media is skipped whole, and find neither
#      descends into it nor re-owns its mount point.
#
#      `-xdev` is not this guard. Two bind mounts sourced from the same host filesystem
#      report the same st_dev inside the container, so there is no boundary for -xdev to
#      see. verify-install.sh T25 measured it with /data and /data/media as bind mounts from
#      one disk, and the media came back owned by the app. -xdev stays as a second net for
#      the mounts that do cross a device.
#   3. `chown -h`, and find never follows symlinks, so a link inside the data root is
#      re-owned as a link. Without -h, chown follows it and rewrites the ownership of
#      whatever it points at, which is how a bounded walk reaches outside its own subtree.
#   4. The global entry cap. A total that reaches $DATA_ROOT_ENTRY_CAP refuses and says so
#      rather than spending an hour rewriting a NAS.
#
# Only entries whose ownership is wrong are touched, so an ordinary start costs one walk and
# no writes.
#
# The guards are also why the image's passwd entry gives $APP_USER a home of /nonexistent
# while HOME points at the data root. `usermod -u` chowns the tree at the user's passwd home
# itself, with none of them. See the Dockerfile's useradd.

# Says whether $1 is a mount point, read from the kernel rather than inferred every time it
# is asked. /proc/self/mounts is a few dozen lines and this is asked a few dozen times.
is_mount_point() {
    is_mount_target="$1"
    while IFS=' ' read -r _source mountpoint _rest; do
        # /proc/self/mounts escapes space, tab and newline in octal, so each line is
        # decoded. Undecoded, a mount point with a space in its name matches nothing and is
        # walked into.
        decode_mount "$mountpoint"
        if [ "$decoded" = "$is_mount_target" ]; then
            return 0
        fi
    done </proc/self/mounts

    return 1
}

# Every mount point under $1, one per line, in the raw octal-escaped form /proc uses.
#
# It stays raw. Decoding here would turn a mount point containing an escaped newline, \012,
# into a real one and split this list in the middle of a path. Callers decode each line
# individually, where a newline inside it is harmless.
#
# Both the walk and the unknown-directory count read this, so the two cannot disagree about
# what is mounted. A count that used -xdev alone would let a small unrecognized directory
# holding a same-device mount count the mount's contents into its own total and be skipped
# as a library.
mounts_under() {
    while IFS=' ' read -r _source mountpoint _rest; do
        decode_mount "$mountpoint"
        case "$decoded" in
        "$1"/*) printf '%s\n' "$mountpoint" ;;
        esac
    done </proc/self/mounts
}

take_ownership_of_the_data_root() {
    puid="$1"
    pgid="$2"

    # Canonical since the top of this file, with no trailing slash, no `//`, no `.` or `..`
    # and no symlinks. It is the spelling /proc/self/mounts reports, which is what makes the
    # prune below a comparison.
    data_prefix="$TABULARR_DATA_DIR"

    if [ ! -d "$data_prefix" ]; then
        fatal "the data folder $data_prefix is not a folder." \
            "Tabularr's settings, databases, and logs go there, so mount a folder at it."
    fi

    if ! said="$(chown -h "$puid:$pgid" "$data_prefix" 2>&1)"; then
        fatal "the data folder $data_prefix could not be given to user $puid, group $pgid." \
            "The usual cause is a folder mounted read-only, with \`:ro\` or on the host. Tabularr" \
            "keeps its settings, databases, and logs there, so it cannot run until it can write." \
            "On the host, run \`chown $puid:$pgid /path/you/mounted\` and remove any \`:ro\`, or use a" \
            "named volume for $data_prefix, which has the right owner from the start." \
            "The system said: $said"
    fi

    # What is mounted under the data root belongs to the operator, and each mount is named
    # rather than counted. A single file bind-mounted at /data/config.json is pruned like
    # any other mount and stays owned by whatever the host says, so the app cannot save
    # settings later and this log line is the only place that connects the two.
    while IFS= read -r raw_mount; do
        [ -n "$raw_mount" ] || continue
        decode_mount "$raw_mount"
        log "left $decoded as it is, because you mounted it. If Tabularr cannot write it later, change its owner on the host."
    done <<MOUNTS
$(mounts_under "$data_prefix")
MOUNTS

    # The top-level children this walk may enter, one start path per child. The data root
    # itself is not among them. It is chowned above, on its own, so that find never gets a
    # start path from which it could reach a directory nobody vetted.
    set --
    starts=0
    for entry in "$data_prefix"/* "$data_prefix"/.[!.]* "$data_prefix"/..?*; do
        # An unmatched glob expands to itself, and -e with -L tells the two apart. -L as
        # well as -e, because a dangling symlink still needs its own ownership fixed.
        if [ ! -e "$entry" ] && [ ! -L "$entry" ]; then
            continue
        fi

        # A mount is the operator's, whatever its name. It is skipped here as well as
        # pruned in the expression below, because a start path that is itself pruned is
        # legal and reads as an accident, and the two guards answer to different failures.
        if is_mount_point "$entry"; then
            continue
        fi

        name="${entry##*/}"
        case " $KNOWN_DATA_ROOT_CHILDREN " in
        *" $name "*)
            set -- "$@" "$entry"
            starts=$((starts + 1))
            continue
            ;;
        esac

        # Not this app's by name. A file, or a symlink, which is never followed, is one
        # entry and costs nothing to re-own.
        if [ -L "$entry" ] || [ ! -d "$entry" ]; then
            set -- "$@" "$entry"
            starts=$((starts + 1))
            continue
        fi

        # An unrecognized directory is the dangerous case, because that is where a
        # library kept as a plain subdirectory of the data root would be. It is counted,
        # bounded so a library costs one capped walk rather than a full enumeration, and
        # left alone unless it is small.
        #
        # The count uses the same mount prune the walk uses, in a subshell so `set --` here
        # cannot disturb the start paths accumulated above. Without the prune, a small
        # directory with a media mount inside it counts the mount's contents as its own and
        # is skipped with a log line calling a two-entry directory a library.
        child_entries="$(
            set -- "$entry" -xdev "("
            while IFS= read -r raw_mount; do
                [ -n "$raw_mount" ] || continue
                decode_mount "$raw_mount"
                set -- "$@" -path "$(escape_glob "$decoded")" -o
            done <<MOUNTS
$(mounts_under "$data_prefix")
MOUNTS
            set -- "$@" -false ")" -prune -o -mindepth 1 -print0
            find "$@" 2>/dev/null | head -z -n "$UNKNOWN_CHILD_CAP" | tr -dc '\0' | wc -c | tr -d '[:space:]'
        )"

        if [ "${child_entries:-0}" -ge "$UNKNOWN_CHILD_CAP" ]; then
            log "left $entry as it is: Tabularr did not create it and it holds $child_entries or more files, so it looks like a library and not a part of Tabularr's data. If it is Tabularr's, change its owner on the host."
            continue
        fi

        set -- "$@" "$entry"
        starts=$((starts + 1))
    done

    if [ "$starts" -eq 0 ]; then
        # A fresh data root with nothing in it yet. The root itself is already done.
        return 0
    fi

    # The expression, appended to the start paths already in "$@". `set --` is the only way
    # to carry paths with spaces into a command safely in a POSIX shell, so the whole
    # invocation is accumulated as positional parameters and handed to find at once.
    set -- "$@" -xdev "("
    while IFS= read -r raw_mount; do
        [ -n "$raw_mount" ] || continue
        decode_mount "$raw_mount"
        set -- "$@" -path "$(escape_glob "$decoded")" -o
    done <<MOUNTS
$(mounts_under "$data_prefix")
MOUNTS
    # -false closes the -o chain, and makes the parenthesis legal when nothing is mounted.
    set -- "$@" -false ")" -prune -o \( ! -uid "$puid" -o ! -gid "$pgid" \) -print0

    # The list goes to a temporary file, and a container with a read-only root and no /tmp of its
    # own has nowhere to make one, which ends here like every other refusal rather than with the
    # bare status 1 of set -e.
    if ! listing="$(mktemp 2>&1)"; then
        fatal "Tabularr could not make a temporary file in ${TMPDIR:-/tmp}, which it needs to check who owns the files under $data_prefix." \
            "A container whose root is read-only needs a writable /tmp of its own, such as \`--tmpfs /tmp\` on" \
            "\`docker run\` or a \`tmpfs: /tmp\` line in compose.yaml." \
            "The system said: $listing"
    fi

    # head stops the walk. On a tree far larger than a data root, find is killed by SIGPIPE
    # at the cap rather than enumerating a library to discover it is a library.
    find "$@" 2>/dev/null |
        head -z -n "$((DATA_ROOT_ENTRY_CAP + 1))" >"$listing" || true
    count="$(tr -dc '\0' <"$listing" | wc -c | tr -d '[:space:]')"

    if [ "$count" -gt "$DATA_ROOT_ENTRY_CAP" ]; then
        rm -f "$listing"
        fatal "$data_prefix holds more than $DATA_ROOT_ENTRY_CAP files and folders that belong to someone else." \
            "Tabularr never puts that many there, even with a large artwork cache, and folders it" \
            "does not recognize were already left out. Nothing has been changed." \
            "Check what $data_prefix is mounted on. If it is Tabularr's own data folder, give it over" \
            "once on the host: chown -R $puid:$pgid /path/you/mounted"
    fi

    if [ "$count" -gt 0 ]; then
        log "giving $count files and folders under $data_prefix to user $puid, group $pgid"
        if ! xargs -0 chown -h "$puid:$pgid" <"$listing"; then
            rm -f "$listing"
            fatal "could not give everything under $data_prefix to user $puid, group $pgid." \
                "Some of it now belongs to user $puid, group $pgid and some does not, so Tabularr does not" \
                "start on it. Finish it on the host: chown -R $puid:$pgid /path/you/mounted"
        fi
    fi

    rm -f "$listing"
}

# Refuses a start whose PUID and PGID cannot be taken, because groupmod or usermod failed. Both
# are named as one, because a person set the two together and one setting undoes both. $1 and $2
# are the ids and $3 what the failed one printed, which names a cause that is not the usual one.
cannot_take_the_ids() {
    fatal "could not run as user $1, group $2." \
        "PUID and PGID change a file in /etc, so the usual cause is a read-only container" \
        "(\`read_only: true\`, or \`docker run --read-only\`). Remove that setting, or remove" \
        "PUID and PGID and set the account with \`user: \"$1:$2\"\` instead." \
        "The system said: $3"
}

# Adopts the ids, hands over the data root, and execs this same script as that user.
#
# Re-execing the entrypoint rather than dropping at the final exec keeps this auditable.
# Everything below the prologue is unprivileged, including the stay-down park,
# provision, the render and the supervisor, and one line in the file runs as root
# while one line stops doing so.
adopt_ids_and_drop_privileges() {
    default_uid="$(id -u "$APP_USER")"
    default_gid="$(id -g "$APP_USER")"
    puid="${PUID:-$default_uid}"
    pgid="${PGID:-$default_gid}"

    validate_id PUID -u PGID -g "$puid"
    validate_id PGID -g PUID -u "$pgid"

    # Normalized straight after validation, so every comparison from here on is between
    # numbers rather than spellings of numbers. That covers the "$puid" != "$default_uid"
    # tests below and the ignored-PUID warning in the other branch.
    puid="$(strip_leading_zeros "$puid")"
    pgid="$(strip_leading_zeros "$pgid")"

    if [ "$pgid" != "$default_gid" ]; then
        # -o makes the gid non-unique, because the target gid often already belongs to a
        # group the base image ships. 100 is `users` on Debian, which is the gid an Unraid
        # template's default PGID names, and refusing it because Debian has a name for it
        # would fail the most common configuration there is.
        said="$(groupmod -o -g "$pgid" "$APP_GROUP" 2>&1)" || cannot_take_the_ids "$puid" "$pgid" "$said"
    fi

    as_asked=""
    if [ "$puid" != "$default_uid" ] || [ "$pgid" != "$default_gid" ]; then
        as_asked=", as PUID and PGID ask"
        said="$(usermod -o -u "$puid" -g "$pgid" "$APP_USER" 2>&1)" || cannot_take_the_ids "$puid" "$pgid" "$said"
    fi

    take_ownership_of_the_data_root "$puid" "$pgid"

    # Everything `--group-add` put this container in is carried across the drop, minus
    # root's own gid 0. setpriv replaces the supplementary set wholesale, so without this
    # the documented answer for media owned by a third account, `--group-add <its gid>` from
    # docs/PACKAGING.md "Running it on a NAS", would be discarded here. The symptom would
    # be a container that can read the media as root during the prologue and cannot a moment
    # later.
    supplementary=""
    for gid in $(id -G); do
        if [ "$gid" = "0" ] || [ "$gid" = "$pgid" ]; then
            continue
        fi
        supplementary="${supplementary:+$supplementary,}$gid"
    done

    # Read by the re-executed copy of this script, which uses it to tell an already dropped
    # process from one that was never privileged. It is exported, so it also answers from
    # inside whether this container remapped.
    APP_ENTRYPOINT_DROPPED="${puid}:${pgid}"
    export APP_ENTRYPOINT_DROPPED

    log "running as user ${puid}, group ${pgid}${supplementary:+, with groups $supplementary}${as_asked}"

    # Nothing downstream needs a capability or a privilege escalation. The app binds 7676,
    # which is above 1024, and the media tools it spawns are ordinary programs. All three
    # flags go on and none is redundant:
    #
    #   --inh-caps=-all      nothing is inherited across this exec.
    #   --bounding-set=-all  nothing can be regained afterwards. --no-new-privs stops a
    #                        setuid binary or a file capability from granting anything, and
    #                        that is a policy attached to the process, while emptying the
    #                        bounding set removes the capabilities themselves. Both survive
    #                        into every child the app spawns.
    #   --no-new-privs       the second half of the pair, and the first thing an audit
    #                        looks for.
    if [ -n "$supplementary" ]; then
        exec setpriv --reuid "$puid" --regid "$pgid" --groups "$supplementary" \
            --inh-caps=-all --bounding-set=-all --no-new-privs -- "$0" "$@"
    fi
    exec setpriv --reuid "$puid" --regid "$pgid" --clear-groups \
        --inh-caps=-all --bounding-set=-all --no-new-privs -- "$0" "$@"
}

if [ "$(id -u)" -eq 0 ]; then
    if [ -n "${APP_ENTRYPOINT_DROPPED:-}" ]; then
        fatal "the container still runs as root, and Tabularr does not." \
            "The image is damaged or was changed. Pull it again."
    fi

    adopt_ids_and_drop_privileges "$@"
    # Never reached, because adopt_ids_and_drop_privileges() ends in exec.
fi

# The container was started as somebody else, by `user:`, `--user` or a NAS "run as" field.
#
# This is the other supported answer (T21). There is no privilege to remap with, so PUID and
# PGID cannot be honored, and an ignored request says so out loud, because the symptom
# otherwise is an app running as an id the operator asked it not to use. It is not fatal.
# `--user` is the more specific instruction of the two, it already does what PUID asked for,
# and refusing here would break every deployment that carries both.
#
# The comparison is between numbers. `PUID=01000` against a container running as 1000 is the
# same request spelled differently, and a string compare would announce that it had been
# ignored while the root branch, which normalizes, would have honored it.
ids_ignored=''
if [ -n "${PUID:-}" ]; then
    case "${PUID}" in
    '' | *[!0-9]*) requested_uid="${PUID}" ;;
    *) requested_uid="$(strip_leading_zeros "${PUID}")" ;;
    esac
    [ "$requested_uid" = "$(id -u)" ] || ids_ignored=1
fi
if [ -n "${PGID:-}" ]; then
    case "${PGID}" in
    '' | *[!0-9]*) requested_gid="${PGID}" ;;
    *) requested_gid="$(strip_leading_zeros "${PGID}")" ;;
    esac
    [ "$requested_gid" = "$(id -g)" ] || ids_ignored=1
fi
if [ -n "$ids_ignored" ]; then
    log "WARNING: PUID and PGID were ignored, because 'user:' or --user already starts this container as user $(id -u), group $(id -g). Remove 'user:' to use PUID and PGID, or remove PUID and PGID."
fi

# /data has to be writable by this user.
#
# A named volume inherits the image's ownership. A bind mount does not: it arrives owned by
# whatever the host says, and the app then fails deep inside SQLite or the logger with an
# error that names neither the volume nor the uid. Checking here turns that into one line at
# startup.
#
# It is checked even though the prologue may have chowned it, because this line covers the
# `--user` path where there was no prologue, and it costs less than trusting the branch
# above ran.
mkdir -p "$TABULARR_DATA_DIR" 2>/dev/null || true
# A tmpfs belongs to root unless it was mounted with a mode, as Podman mounts the quadlet's
# `Tmpfs=` line, and it loses everything when the container stops anyway, so a person who mounted
# one is sent to a volume rather than to chown, which no host folder would answer. Podman writes
# /run/.containerenv into every container it starts.
if [ ! -w "$TABULARR_DATA_DIR" ] && [ "$data_kind" = memory ]; then
    if [ -e /run/.containerenv ] && [ -n "${TABULARR_QUADLET:-}" ]; then
        fatal "user $(id -u), group $(id -g) may not write the data folder $TABULARR_DATA_DIR, which is kept in memory (tmpfs) and belongs to root." \
            "Memory loses Tabularr's settings and databases whenever the container stops, so keep them in a volume" \
            "instead. In tabularr.container, replace the line Tmpfs=$TABULARR_DATA_DIR with this line:" \
            "    Volume=tabularr-data:$TABULARR_DATA_DIR" \
            "Then run:" \
            "    systemctl --user daemon-reload" \
            "    systemctl --user restart tabularr"
    elif [ -e /run/.containerenv ]; then
        # A quadlet saved without TABULARR_QUADLET looks like `podman run`, so its lines are named too.
        fatal "user $(id -u), group $(id -g) may not write the data folder $TABULARR_DATA_DIR, which is kept in memory (tmpfs) and belongs to root." \
            "Memory loses Tabularr's settings and databases whenever the container stops, so keep them in a volume" \
            "instead. In the podman run command that starts this container, replace --tmpfs $TABULARR_DATA_DIR with" \
            "-v tabularr-data:$TABULARR_DATA_DIR, then remove this container with podman rm and run that command again." \
            "If a tabularr.container file starts this container, replace the line Tmpfs=$TABULARR_DATA_DIR in it with the line Volume=tabularr-data:$TABULARR_DATA_DIR, add the line Environment=TABULARR_QUADLET=1 under [Container], and run:" \
            "    systemctl --user daemon-reload" \
            "    systemctl --user restart tabularr"
    else
        fatal "user $(id -u), group $(id -g) may not write the data folder $TABULARR_DATA_DIR, which is kept in memory (tmpfs) and belongs to root." \
            "Memory loses Tabularr's settings and databases whenever the container stops, so keep them in a folder" \
            "instead. In compose.yaml, replace what mounts $TABULARR_DATA_DIR with this line under volumes:" \
            "    - ./data:$TABULARR_DATA_DIR" \
            "Then run:" \
            "    docker compose up -d"
    fi
fi
if [ ! -w "$TABULARR_DATA_DIR" ]; then
    fatal "user $(id -u), group $(id -g) may not write the data folder $TABULARR_DATA_DIR." \
        "If it is mounted read-only, remove \`:ro\`. Otherwise there are three fixes, and" \
        "on a NAS the last two usually suit:" \
        "" \
        "  1. Give the folder to this account, on the host:" \
        "       chown -R $(id -u):$(id -g) /path/you/mounted" \
        "" \
        "  2. Or set PUID and PGID to the account that owns the folder, and leave out" \
        "     'user:' and --user. Tabularr then takes the folder over as it starts." \
        "" \
        "  3. Or run the container as the account that owns the folder, with" \
        "     'user: <uid>:<gid>' in compose, '--user <uid>:<gid>' with docker run," \
        "     or the 'run as' fields of your NAS. Any account works."
fi

# config.json holds the app's keys, so every start leaves it readable by its owner alone.
#
# A `docker cp` or a hand edit from outside can leave it at any mode, and the app's own saves
# carry the mode they find. This runs before the shutdown park and provision, so a parked or
# refused start repairs it as well.
#
# A file bind-mounted here is the operator's, as the prologue says of every mount, and its owner
# or mode may be how this uid reads it, so a chmod could lock the app out of its own config. A
# symlink is skipped for the reason the prologue uses `chown -h`: a chmod follows it to whatever
# it names. Neither is changed, and a line in the log says what to do about a loose mode.
#
# A failed chmod warns rather than refuses. A `user:` container cannot change a file `docker cp`
# left owned by root, and refusing would take the app down over a file it can still read.
restore_config_mode() {
    config_file="$TABULARR_DATA_DIR/config.json"

    if [ -L "$config_file" ] || [ ! -f "$config_file" ]; then
        return 0
    fi

    config_mode="$(stat -c '%a' "$config_file" 2>/dev/null || echo unknown)"

    if is_mount_point "$config_file"; then
        case "$config_mode" in
        600 | 400) ;;
        *)
            log "WARNING: other accounts may read $config_file, which holds Tabularr's security keys (mode $config_mode). You mounted that file, so it is left as it is."
            log "WARNING: If user $(id -u) owns it on the host, run chmod 600 on it there."
            ;;
        esac
        return 0
    fi

    if [ "$config_mode" = "600" ]; then
        return 0
    fi

    if chmod 600 "$config_file" 2>/dev/null; then
        log "closed $config_file to other accounts (mode 600, was $config_mode)"
    else
        log "WARNING: other accounts may read $config_file, which holds Tabularr's security keys, and user $(id -u) may not change that (mode $config_mode)."
        log "WARNING: Give the file to user $(id -u), or start the container without 'user:' so that a start can close it."
    fi
}
restore_config_mode

# What Tabularr creates in the data folder is for its own account and group, and for nobody else.
#
# A container starts under umask 0022, which makes a new file 0644, so with a folder of the host
# mounted at the data root every account of that host could read the logs, and the logs name
# files, addresses, and the people who signed in. 0027 makes a new file 0640 and a new folder
# 0750, which is what UMask=0027 gives the service of the Linux packages. The account's group
# still reads them, so a person in that group on the host does too.
#
# A library is not governed by this. What Tabularr writes there takes the group and the mode of
# the folder it lands in, through App\Core\Files\InheritedPermissions.
umask 0027

# The umask changes no file that is already there, so the logs an earlier version wrote lose
# their access for other accounts here, at every start, and so does the folder that lists them.
# Only the logs folder of the data root is known to this script. A link in its place is left
# alone, and a change that is refused, such as on a share that keeps no modes, is not an error.
close_the_logs_to_other_accounts() {
    logs="$TABULARR_DATA_DIR/logs"
    if [ -d "$logs" ] && [ ! -L "$logs" ]; then
        find "$logs" \( -type f -o -type d \) -perm /007 -exec chmod o-rwx {} + 2>/dev/null || true
    fi
}
close_the_logs_to_other_accounts

# Tells the app which runtime it runs under, for App\Core\Lifecycle\ContainerRuntime.
#
# Docker Desktop hands the app every visitor from one gateway address, and Docker Engine does the
# same for a browser on its own host, so the address cannot say which this is. docs/SECURITY.md
# "The address a container sees" has the measurements.
#
# Docker Desktop's image store leaves its name in the mount table, which needs no network. A
# Docker Desktop still on the older image store has no such mark, and it answers for two names
# Docker Engine and Podman never serve. Podman's /etc/hosts carries host.docker.internal, and a
# Compose file can add it under Engine, so that name is not one of the two. Each lookup is capped,
# because a host with no DNS would otherwise hold every Engine start for as long as the resolver
# retries.
#
# A miss leaves the app as it was before this check, and a wrong yes only asks for the password.
runs_under_docker_desktop() {
    if grep -q '/desktop-containerd/' /proc/self/mountinfo 2>/dev/null; then
        return 0
    fi

    timeout 2 getent hosts vm.docker.internal >/dev/null 2>&1 &&
        timeout 2 getent hosts gateway.docker.internal >/dev/null 2>&1
}

# Podman writes /run/.containerenv into every container it starts.
runs_under_podman() {
    [ -e /run/.containerenv ]
}

# Podman's slirp4netns network gives the container 10.0.2.100, and its rootlessport then
# connects every published-port visitor from that same address. Rootless Podman 4 uses it by
# default. The kernel lists each address the container holds as "host LOCAL" in fib_trie.
runs_on_slirp4netns() {
    grep -A1 -e '-- 10\.0\.2\.100$' /proc/net/fib_trie 2>/dev/null | grep -q 'host LOCAL'
}

# It is set or cleared on every start, so a value in a Compose file means nothing.
unset APP_CONTAINER_RUNTIME copy_in
if runs_under_docker_desktop; then
    APP_CONTAINER_RUNTIME=docker-desktop
    export APP_CONTAINER_RUNTIME
    log "Docker Desktop gives every visitor the same address, so Tabularr cannot tell your network from the internet. Set a password under Settings → Security to protect it."
elif runs_under_podman; then
    APP_CONTAINER_RUNTIME=podman
    if runs_on_slirp4netns; then
        APP_CONTAINER_RUNTIME=podman-slirp4netns
        log "Podman's slirp4netns network gives every visitor the address 10.0.2.100, so Tabularr cannot tell your network from the internet. Set a password under Settings → Security to protect it."
    fi
    export APP_CONTAINER_RUNTIME
fi

# Compose starts a container on a network of its own, whose /etc/resolv.conf names Docker's own
# name server at 127.0.0.11. Docker Desktop's Run button and a plain `docker run` leave it on the
# default bridge, whose /etc/resolv.conf names the host's server, so a container that can read
# the file and finds no 127.0.0.11 in it was started without compose.yaml. docs/PACKAGING.md
# "Where a container keeps its data" has the measurement.
runs_on_the_default_network() {
    [ -r /etc/resolv.conf ] && ! grep -q '^nameserver[[:space:]][[:space:]]*127\.0\.0\.11[[:space:]]*$' /etc/resolv.conf
}

# Says whether this container was started with a plain `docker run` or `podman run`, or from Docker
# Desktop's Run button, rather than from compose.yaml or a quadlet. Under Docker that is a container
# on the default network. Podman shows a container nothing of the quadlet that started it, so the
# shipped tabularr.container sets TABULARR_QUADLET, and a Podman container without it counts as one
# that `podman run` started.
started_without_compose() {
    case "${APP_CONTAINER_RUNTIME:-}" in
    podman*) [ -z "${TABULARR_QUADLET:-}" ] ;;
    *) runs_on_the_default_network ;;
    esac
}

# A container started without compose.yaml or a quadlet on a volume nobody named gets steps that name
# this container, because it has no file to add a line to and often a name its engine made up. Docker
# and Podman give a container the first 12 digits of its ID as its host name, which Docker Desktop's
# Containers page shows as its Container ID, unless it was started with a host name of its own, and a
# container with one keeps the steps for compose.yaml or the quadlet. The volume without a name is
# exported beside the ID, so the steps can delete it once the data has moved. Both are set or cleared
# on every start, and App\Core\Lifecycle\StartedContainer gives the same steps from them.
unset APP_CONTAINER_ID APP_CONTAINER_VOLUME
if [ "$data_kind" = anonymous ] && started_without_compose; then
    case "${HOSTNAME:-}" in
    [0-9a-f][0-9a-f][0-9a-f][0-9a-f][0-9a-f][0-9a-f][0-9a-f][0-9a-f][0-9a-f][0-9a-f][0-9a-f][0-9a-f])
        APP_CONTAINER_ID="$HOSTNAME"
        APP_CONTAINER_VOLUME="$data_anonymous_volume"
        export APP_CONTAINER_ID APP_CONTAINER_VOLUME
        ;;
    esac
fi

# An in-app shutdown outlives the container it shut down.
#
# The in-app Shut down button makes the supervisor exit 0, which ends PID 1 and therefore
# the container. `restart: on-failure` leaves it down and never starts a container when the
# Docker daemon starts, so a host reboot leaves the app down for good. Measured on both
# OpenMediaVault and TrueNAS SCALE: the container's StartedAt predated `uptime -s`,
# RestartCount was 0, and 450 s of polling never brought it up. Neither NAS has an autostart
# of its own to make up for it.
#
# The policy is `unless-stopped`, which does start at boot, and the stay-down half lives
# here. run-app.sh records a deliberate shutdown in the data root, the policy resurrects the
# container, and this consumes that record once and parks instead of serving. The next
# start, from a platform UI, a redeploy or a reboot, finds no record and boots normally.
#
# It is gated on TABULARR_STAY_DOWN, set beside the `restart:` line that creates the
# need in deploy/docker/compose.yaml. The Podman quadlet's `Restart=on-failure` already
# leaves an exited container down and relies on systemd `enable` for boot, so it needs none
# of this, and parking there would cost an operator's first explicit start. The record is
# cleared either way, so a shape that does not park never accumulates one.
SHUTDOWN_RECORD="$TABULARR_DATA_DIR/runtime/shutdown-intent"

if [ -f "$SHUTDOWN_RECORD" ]; then
    shutdown_at="$(head -n 1 "$SHUTDOWN_RECORD" 2>/dev/null || true)"
    # Consumed here whether or not this shape parks, because a record that outlived its one
    # use would turn the next start into a second shutdown.
    rm -f "$SHUTDOWN_RECORD"

    # Parked rather than exited. Exiting would hand the container back to the restart policy,
    # which would run this again, and a restart loop is not a shutdown.
    if [ -n "${TABULARR_STAY_DOWN:-}" ]; then
        log "Tabularr was shut down from its menu at ${shutdown_at:-an unrecorded time}, so this container is up but serves nothing."
        log "To start Tabularr, restart the container, such as with \`docker restart tabularr\`."
        park shutdown
    fi

    log "clearing the record of an in-app shutdown at ${shutdown_at:-an unrecorded time}; booting normally."
fi

# Tells the app what keeps its data root, for App\Core\Lifecycle\ContainerData. It is also what
# says that this is a container at all, so it is set on every start.
case "$data_kind" in
folder | volume) APP_CONTAINER_DATA=kept ;;
*) APP_CONTAINER_DATA="$data_kind" ;;
esac
export APP_CONTAINER_DATA

# Provision and render, with no tolerated failure. The systemd unit tolerates a failed render
# because it has a previous config to run on. A container's config is regenerated every
# start, so carrying on with the old one is not an option, and failing at start is what makes
# `docker logs` the only place anyone has to look. Either failure refuses the start, because
# both read only config.json and the image, which a restart does not change.
#
# Their reports go to the log only when they fail. A warning of theirs is on stderr, which is
# never held back, and PHP's own, which is on stdout, is printed from the report. run-app.sh skips
# its own pass over the two before its first launch, which would repeat this one, and makes it
# before every later launch, such as a restart from the power menu, so a restart applies
# config.json. A render that fails then starts on the previous Caddyfile, as on the other shapes.
#
# Both of these write into $TABULARR_DATA_DIR and nothing writes into /app. That is what lets this
# image run as any uid that owns the data, such as TrueNAS's 568 or a NAS UI's "run as"
# field, rather than only as the uid /app belongs to.
print_php_warnings() {
    printf '%s\n' "$1" | grep -E '(Warning|Notice|Deprecated|Fatal error): ' >&2 || true
}

if [ -e "$TABULARR_DATA_DIR/config.json" ]; then
    had_config=1
else
    had_config=''
fi

status=0
report="$("$FRANKENPHP" php-cli "$APP_DIR/bin/provision.php")" || status=$?
if [ "$status" -ne 0 ]; then
    [ -z "$report" ] || printf '%s\n' "$report"
    fatal "Tabularr cannot start with this data folder, for the reason above (exit $status)."
fi
print_php_warnings "$report"
[ -n "$had_config" ] || echo "Created the settings file, $TABULARR_DATA_DIR/config.json."

status=0
report="$("$FRANKENPHP" php-cli "$APP_DIR/bin/render-caddyfile.php" --write)" || status=$?
if [ "$status" -ne 0 ]; then
    [ -z "$report" ] || printf '%s\n' "$report"
    fatal "the web server's settings could not be made from config.json (exit $status)."
fi
print_php_warnings "$report"
APP_LIFECYCLE_PROVISIONED=1
export APP_LIFECYCLE_PROVISIONED

# The claim code of an install nobody has claimed, or nothing. Provisioning mints one only when
# TABULARR_CLAIM_CODE turned the claim code on before the first start, and removes a code nobody
# entered while it is off, so this is empty on most installs.
claim_code() {
    head -n 1 "$TABULARR_DATA_DIR/claim-code.txt" 2>/dev/null || true
}

# Says whether the install holds a library or a connection, which is what a person would lose. A
# container that restarts before anyone set it up has a settings file and nothing else.
# holds-data.php exits 3 for an install that holds neither, and any other answer, such as a
# settings file it cannot read, counts as data, because the steps that copy it out lose nothing.
holds_data() {
    holds_status=0
    "$FRANKENPHP" php-cli "$APP_DIR/deploy/docker/holds-data.php" >/dev/null 2>&1 || holds_status=$?
    [ "$holds_status" -ne 3 ]
}

# Says where the settings and the databases are, or that they are lost and what to do. An
# install whose settings file this start created, that nobody has claimed, or that holds no
# library and no connection holds nothing yet, so it is started again on the new mount. Any
# other holds data, which has to be copied out first.
#
# App\Core\Lifecycle\ContainerData gives the app's pages the same lines and commands.
say_where_the_data_is() {
    case "${APP_CONTAINER_RUNTIME:-}" in
    podman*) engine_name=Podman engine=podman started_from="a quadlet" ;;
    *) engine_name=Docker engine=docker started_from=compose.yaml ;;
    esac
    case "$data_kind" in
    unknown) return 0 ;;
    folder | volume)
        place="the folder you mounted there"
        [ "$data_mount" = "$TABULARR_DATA_DIR" ] || place="inside the folder you mounted at $data_mount"
        [ -z "$data_volume" ] || place="the volume $data_volume"
        log "Its settings, databases, and logs are in $TABULARR_DATA_DIR, $place."
        return 0
        ;;
    memory)
        log "WARNING: $TABULARR_DATA_DIR is kept in memory (tmpfs), so Tabularr's settings, its databases, and everything else it keeps there are lost when this container stops."
        ;;
    anonymous)
        log "WARNING: $TABULARR_DATA_DIR is on a volume without a name, which $engine_name made because this container was started with no volume for $TABULARR_DATA_DIR. A new container does not get this volume back, so Tabularr's settings, its databases, and everything else it keeps there are lost when this container is removed or replaced, as an update replaces it."
        ;;
    *)
        log "WARNING: no folder or volume is mounted at $TABULARR_DATA_DIR, so Tabularr's settings, its databases, and everything else it keeps there are lost when this container is removed."
        ;;
    esac
    [ -z "$other_mounts" ] || log "WARNING: This container mounts $other_mounts."

    case "${APP_CONTAINER_RUNTIME:-}" in
    podman*)
        # A container that `podman run` started outlives a stop, and only a quadlet's is removed. A
        # quadlet saved without TABULARR_QUADLET looks like `podman run`, so it is told so too.
        if [ -n "${APP_CONTAINER_ID:-}" ]; then
            log "WARNING: If a tabularr.container file starts this container, it removes the container each time it stops, so a restart or a reboot loses them too."
        else
            log "WARNING: A quadlet removes the container each time it stops, so a restart or a reboot loses them too."
        fi
        fresh_line="Volume=tabularr-data:$TABULARR_DATA_DIR"
        moved_line="Volume=%h/tabularr-data:$TABULARR_DATA_DIR"
        line_goes="under [Container] in tabularr.container"
        apply="systemctl --user daemon-reload
systemctl --user restart tabularr"
        copy_out="mkdir -p ~/tabularr-data
podman pause tabularr
podman cp tabularr:$TABULARR_DATA_DIR/. ~/tabularr-data"
        live_copy="mkdir -p ~/tabularr-data
podman exec tabularr cp -a $TABULARR_DATA_DIR/. /tmp/tabularr-data
podman cp tabularr:/tmp/tabularr-data/. ~/tabularr-data"
        ;;
    docker-desktop)
        fresh_line="- tabularr-data:$TABULARR_DATA_DIR"
        moved_line="$fresh_line"
        line_goes="under volumes in compose.yaml, with tabularr-data: under a volumes line of its own at the end"
        apply="docker compose up -d"
        copy_out="docker compose stop
docker cp tabularr:$TABULARR_DATA_DIR/. ./data"
        live_copy="docker exec tabularr cp -a $TABULARR_DATA_DIR/. /tmp/tabularr-data
docker cp tabularr:/tmp/tabularr-data/. ./data"
        copy_in="docker compose up --no-start
docker cp ./data/. tabularr:$TABULARR_DATA_DIR"
        ;;
    *)
        fresh_line="- ./data:$TABULARR_DATA_DIR"
        moved_line="$fresh_line"
        line_goes="under volumes in compose.yaml"
        apply="docker compose up -d"
        copy_out="docker compose stop
docker cp tabularr:$TABULARR_DATA_DIR/. ./data"
        live_copy="docker exec tabularr cp -a $TABULARR_DATA_DIR/. /tmp/tabularr-data
docker cp tabularr:/tmp/tabularr-data/. ./data"
        ;;
    esac

    if [ -z "$had_config" ] || [ -n "$(claim_code)" ] || ! holds_data; then
        if [ -n "${APP_CONTAINER_ID:-}" ] && [ "${APP_CONTAINER_RUNTIME:-}" != docker-desktop ]; then
            # A container from a plain run has no file to add a line to, so it is started again
            # with the volume, and its volume without a name, which holds nothing, goes with it.
            log "WARNING: Before you set anything up, remove this container and its volume without a name with this command, and start Tabularr again with the $engine run command you started it with, with -v tabularr-data:$TABULARR_DATA_DIR added to it:"
            warn_lines "$engine rm -f -v $APP_CONTAINER_ID"
            if [ "$engine" = podman ]; then
                log "WARNING: If a tabularr.container file starts this container, add these two lines under [Container] in that file instead, and then run the two commands after them:"
                warn_lines "$fresh_line
Environment=TABULARR_QUADLET=1"
                warn_lines "$apply"
            fi
            return 0
        fi
        if [ "$data_kind" = memory ]; then
            log "WARNING: Before you set anything up, replace what mounts $TABULARR_DATA_DIR with this line $line_goes:"
        else
            log "WARNING: Before you set anything up, add this line $line_goes:"
        fi
        warn_lines "$fresh_line"
        log "WARNING: Then run:"
        warn_lines "$apply"
        # Docker Desktop's Run button is how its own volume without a name usually comes about,
        # and the person who used it has no compose.yaml to add a line to.
        if [ "$data_kind" = anonymous ] && [ "${APP_CONTAINER_RUNTIME:-}" = docker-desktop ]; then
            log "WARNING: If you started this container from the Run button on Docker Desktop's Images page rather than from compose.yaml, remove it and start a new one from the image. Under Optional settings, type tabularr-data in the Host path field and $TABULARR_DATA_DIR in the Container path field, and a port such as 7676 in the Host port field."
        fi
    elif [ -n "${APP_CONTAINER_ID:-}" ] && [ "${APP_CONTAINER_RUNTIME:-}" != docker-desktop ]; then
        # A container from a plain run has no compose.yaml or quadlet and often a name its engine
        # made up, so its steps name it by its ID. It is paused rather than stopped, because one
        # started with --rm removes its volume when it stops, and its volume is copied into a new one
        # through a container of the same image, which keeps every file's owner. The volume without
        # a name is kept by the removal, unless --rm takes it, until the new container opens.
        if [ "$engine" = podman ]; then
            log "WARNING: This install holds data, and this container was started with podman run, or from a tabularr.container file without the line Environment=TABULARR_QUADLET=1, which tells Tabularr that the file starts it, because Podman shows a container nothing of the file. Move the data into a volume with a name before you change anything else."
        else
            log "WARNING: This install holds data, and this container was started with $engine run rather than from $started_from. Move the data into a volume with a name before you change anything else."
        fi
        log "WARNING: These three commands pause this container, copy everything it keeps into a new volume named tabularr-data, and remove the container. It is paused rather than stopped, because a container started with --rm removes its volume when it stops:"
        warn_lines "$engine pause $APP_CONTAINER_ID
$engine run --rm --volumes-from $APP_CONTAINER_ID -v tabularr-data:/copy --entrypoint cp \$($engine inspect --format \"{{.Config.Image}}\" $APP_CONTAINER_ID) -a $TABULARR_DATA_DIR/. /copy
$engine rm -f $APP_CONTAINER_ID"
        log "WARNING: Then start Tabularr again with the $engine run command you started this container with, with -v tabularr-data:$TABULARR_DATA_DIR added to it. The new container opens with the same libraries, settings, task history, and sign-in."
        if [ "$engine" = podman ]; then
            log "WARNING: If a tabularr.container file starts this container, add these two lines under [Container] in that file instead, after the three commands above, and then run the two commands after them:"
            warn_lines "$fresh_line
Environment=TABULARR_QUADLET=1"
            warn_lines "$apply"
        fi
        if [ -n "${APP_CONTAINER_VOLUME:-}" ]; then
            log "WARNING: Once it does, this command deletes the volume without a name that this container used, if $engine_name kept it:"
            warn_lines "$engine volume rm $APP_CONTAINER_VOLUME"
        fi
    elif [ -n "${APP_CONTAINER_ID:-}" ]; then
        # A container from the Run button has no compose.yaml and a name Docker made up, so its
        # steps name it by its ID and copy its volume into a new one through a container of the
        # same image, which keeps every file's owner. Its data stops first, so the copy is whole.
        log "WARNING: This install holds data, and this container was started without compose.yaml, as Docker Desktop's Run button starts one. Move the data into a volume with a name before you change anything else."
        log "WARNING: Open a terminal with the >_ button at the bottom right of Docker Desktop's window, and choose Enable if Docker Desktop asks. Then run these two commands, which stop this container and copy everything it keeps into a new volume named tabularr-data:"
        warn_lines "docker stop $APP_CONTAINER_ID
docker run --rm --volumes-from $APP_CONTAINER_ID -v tabularr-data:/copy --entrypoint cp \$(docker inspect --format \"{{.Config.Image}}\" $APP_CONTAINER_ID) -a $TABULARR_DATA_DIR/. /copy"
        log "WARNING: Then start a new container from the Run button on Docker Desktop's Images page. Under Optional settings, type tabularr-data in the Host path field and $TABULARR_DATA_DIR in the Container path field, and a port such as 7676 in the Host port field. The new container opens with the same libraries, settings, task history, and sign-in."
        log "WARNING: Once it does, delete this container on the Containers page, where its Container ID is $APP_CONTAINER_ID, and Docker Desktop deletes the volume without a name with it."
    elif [ "$data_kind" = memory ]; then
        # Memory goes with the container, so the data is copied while Tabularr still runs, and a
        # backup made first gives the copy a database that a restore can put back whole.
        log "WARNING: This install holds data, which this container keeps only while it runs. Make a backup under Settings → Backups first, so that the copy holds one, and then copy the data out before anything stops this container:"
        warn_lines "$live_copy"
        log "WARNING: Then replace what mounts $TABULARR_DATA_DIR with this line $line_goes:"
        warn_lines "$moved_line"
        log "WARNING: Then run:"
        warn_lines "${copy_in:+$copy_in
}$apply"
        log "WARNING: The copy is taken while Tabularr runs, so if the new container reports a damaged database, restore that backup under Settings → Backups."
    else
        log "WARNING: This install holds data. Copy it out before you change anything else:"
        warn_lines "$copy_out"
        log "WARNING: Then add this line $line_goes:"
        warn_lines "$moved_line"
        log "WARNING: Then run:"
        warn_lines "${copy_in:+$copy_in
}$apply"
    fi
}

# Prints each line of $1 set apart, as a line to copy.
warn_lines() {
    while IFS= read -r warn_line; do
        log "WARNING:     $warn_line"
    done <<LINES
$1
LINES
}

# The last lines of a start, which are the ones a person needs: the address, the claim code,
# and where the data is.
say_started() {
    say_the_address
    say_the_claim_code
    say_where_the_data_is
}

# Where a browser reaches Tabularr. Nothing inside a container says which of its ports were
# published, as Docker Desktop's Run button publishes none unless a host port is typed, so the
# address is an example of a published port and the next line says where the published ones are
# listed. The port inside is the one healthcheck.php asks, which reads it from config.json.
say_the_address() {
    inside_port="$("$FRANKENPHP" php-cli "$APP_DIR/deploy/docker/healthcheck.php" --port 2>/dev/null)" || inside_port=''
    case "$inside_port" in
    '' | *[!0-9]*) inside_port=7676 ;;
    esac
    # A Podman container is most often a quadlet, which publishes a port with its own line rather
    # than with a ports line of compose.yaml.
    case "${APP_CONTAINER_RUNTIME:-}" in
    podman*) published_by="the line \`PublishPort=7676:$inside_port\` in tabularr.container" ;;
    *) published_by="the ports line of compose.yaml" ;;
    esac
    log "Tabularr is running, and it listens on port $inside_port inside this container. A browser reaches it only at a port of this computer that was published for the container, such as http://localhost:7676 for a container started with \`-p 7676:$inside_port\` or with $published_by."
    case "${APP_CONTAINER_RUNTIME:-}" in
    docker-desktop) listed="the Port(s) column of Docker Desktop's Containers page" ;;
    podman*) listed="the PORTS column of \`podman ps\`" ;;
    *) listed="the PORTS column of \`docker ps\`" ;;
    esac
    ran_without="look in $listed, which is empty for a container started without a published port."
    [ "${APP_CONTAINER_RUNTIME:-}" != docker-desktop ] ||
        ran_without="$ran_without The Run button on the Images page publishes a port only when a host port is typed under Optional settings."
    log "A container cannot see which ports were published for it, so if that address does not answer, $ran_without"
}

# The claim code of an install nobody has claimed, and the command that prints it again, which
# is run on the computer that runs the container. The claim page names the same command, which
# App\Config\Deployment\ClaimCodeCommand::forContainer() builds there.
say_the_claim_code() {
    code="$(claim_code)"
    if [ -n "$code" ]; then
        case "${APP_CONTAINER_RUNTIME:-}" in
        podman*) engine=podman ;;
        *) engine=docker ;;
        esac
        echo "Tabularr asks for claim code $code when it is first opened."
        echo "This command prints it again: $engine exec tabularr cat $TABULARR_DATA_DIR/claim-code.txt"
    fi
}

# Waits for the server to answer, then prints the last lines in one write, so nothing the server
# says lands between them. healthcheck.php waits 75 s for an answer. After ten rounds of that the
# server is the supervisor's to report, as when another program holds the port, and the claim
# code and the place are printed without the address. A server that answers and waits for a
# person is named first. Any other failure of the check is no answer.
announce_start() {
    asked=0
    until answer="$("$FRANKENPHP" php-cli "$APP_DIR/deploy/docker/healthcheck.php" 2>&1)"; do
        case "$answer" in
        *"is waiting for you"* | *"cannot use its data folder"* | *"is not serving"*)
            log "WARNING: ${answer#healthcheck: }"
            break
            ;;
        esac
        asked=$((asked + 1))
        if [ "$asked" -ge 10 ]; then
            last_lines="$(say_the_claim_code && say_where_the_data_is)"
            [ -z "$last_lines" ] || printf '%s\n' "$last_lines"
            return 0
        fi
        sleep 1
    done
    last_lines="$(say_started)"
    printf '%s\n' "$last_lines"
}

# The subshell ends at once, so the waiting process belongs to PID 1, which reaps it.
(announce_start &)

# Hands over to the supervisor with exec, so the supervisor inherits this PID and the
# signals tini forwards to it. Without exec the shell would sit in the middle holding the
# PID, SIGTERM would stop at the shell, and `docker stop` would degrade to a 10 s wait
# followed by SIGKILL.
#
# run-app.sh is here for the reason it is in the systemd unit. The app cannot stop itself,
# so the in-app Restart and Shut down buttons write a power-intent file and the supervisor
# acts on it, and pointing this at frankenphp directly would leave those buttons dead. On
# `shutdown` the supervisor exits 0, which ends PID 1 and therefore the container, and the
# block above is what makes that stay down under a restart policy.
#
# Nothing here advertises APP_LIFECYCLE_SUPERVISED, because run-app.sh exports it. See
# PACKAGING.md "Supervision".
log "starting Tabularr"
exec "$APP_DIR/deploy/run-app.sh" "$FRANKENPHP" run --config "$TABULARR_DATA_DIR/runtime/Caddyfile"
