#!/bin/bash
#
# Deletes what Tabularr stored in its data root, and says what it left.
#
# The .deb, the .rpm, and the Arch package copy this script to /var/lib/tabularr-removed when they are
# removed, because their program files go with them, and the message they end with names the command
# that runs it. On a Mac the guides run it from the app or from Homebrew's server before either is
# removed. It deletes a file only when its folder and its name are Tabularr's, by the list of the data
# root's names, AppDataRoot::NAMES, and a folder only when nothing is left in it, so a file a person put
# in the data root stays with the folders above it, as the Windows uninstaller's delete-data-root.ps1
# leaves it. The data root itself goes last, when it is empty. The folders that config.json has
# Tabularr keep its data in outside the data root are named and never deleted, because they are the
# person's own choice.
#
# It follows no link. A link in the data root stays and is named, and so does the folder it is in.
#
# Root runs it on Linux, and it deletes as the tabularr account, which owns everything in the data
# root and could replace any folder there with a link, because root writes nothing below the data
# root. When the account is gone, it deletes as the user and group that own the data root, so root
# still writes nothing below it. Root then deletes the data root once it is empty, and the copy of this
# script once the data root is gone, so the command runs again while anything is left. On a Mac the data root belongs to the person, who runs it without sudo.
#
# It runs with the bash 3.2 that macOS ships, so it uses no associative array, and an array that may be
# empty is expanded as ${name[@]+"${name[@]}"}, because bash before 4.4 calls an empty array unbound.
#
# Usage: delete-data-root.sh [DATA_ROOT]. It exits 0 when it left nothing, 3 when it left something,
# and 1 when it could not run.

set -u
shopt -s nullglob dotglob
export LC_ALL=C

if [[ $(uname -s) == Darwin ]]; then
    DATA_ROOT=${1:-$HOME/Library/Application Support/Tabularr}
else
    DATA_ROOT=${1:-/var/lib/tabularr}
fi
DATA_ROOT=${DATA_ROOT%/}
ACCOUNT=tabularr
# Where the packages copy this script, which it deletes once the data root is gone.
REMOVED_COPY=/var/lib/tabularr-removed/delete-data-root.sh
# This script by its whole path, because the run as the account starts it again from the folder /.
SCRIPT=$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd)/${BASH_SOURCE[0]##*/}

# BEGIN the data root names, written by php tools/data-root-names.php from AppDataRoot::NAMES.
# The pattern the whole name of a file Tabularr stores matches, by the kind of its folder, in REPLY.
kind_files() {
    case $1 in
    'root') REPLY='(config\.json(\.lock|\.[0-9]+\.tmp)?|config\.restored-from-backup\.json|config\.before-one-store\.json|libraries-and-connections\.json(\.lock|\.[0-9]+\.tmp)?|claim-code\.txt)' ;;
    'tree') REPLY='(.+)' ;;
    'database') REPLY='((tabularr\.db|runtime\.db))(-(wal|shm|journal)|\.lock|\.swap\.lock|\.swap-journal(\.tmp)?|\.restored\.lock|\.staging\.lock|\.restored-(config|serving|report)(\.[A-Za-z0-9._-]+)?|\.pending-restore(-(config|serving|report))?(\.[A-Za-z0-9._-]+)?(-(wal|shm|journal))?|\.(swap|restore)-[0-9a-f]{12}(\.tmp)?(-(wal|shm|journal))?|\.set-aside-[0-9]{8}-[0-9]{6}(-[0-9]+)?(-(wal|shm))?)?' ;;
    'backup') REPLY='((backup|pre_restore)_v[0-9]+\.[0-9]+\.[0-9]+[A-Za-z0-9.-]*_[0-9]{8}_[0-9]{6}(_[0-9]+)?\.db|pre_update_v[0-9]+\.[0-9]+\.[0-9]+[A-Za-z0-9.-]*_from_v[0-9]+_[0-9]{8}_[0-9]{6}(_[0-9]+)?\.db|pre_update_v[0-9]+\.[0-9]+\.[0-9]+[A-Za-z0-9.-]*_from_v[0-9]+_[0-9]{8}_[0-9]{6}\.config\.json)((\.gz)?(\.[0-9a-f]{8}\.tmp)?(-(wal|shm|journal))?)?' ;;
    'backupwork') REPLY='((backup|pre_restore)_v[0-9]+\.[0-9]+\.[0-9]+[A-Za-z0-9.-]*_[0-9]{8}_[0-9]{6}(_[0-9]+)?\.db|pre_update_v[0-9]+\.[0-9]+\.[0-9]+[A-Za-z0-9.-]*_from_v[0-9]+_[0-9]{8}_[0-9]{6}(_[0-9]+)?\.db|pre_update_v[0-9]+\.[0-9]+\.[0-9]+[A-Za-z0-9.-]*_from_v[0-9]+_[0-9]{8}_[0-9]{6}\.config\.json)((\.gz)?(\.[0-9a-f]{8}\.tmp)?(-(wal|shm|journal))?)?' ;;
    'backuprun') REPLY='((backup|pre_restore)_v[0-9]+\.[0-9]+\.[0-9]+[A-Za-z0-9.-]*_[0-9]{8}_[0-9]{6}(_[0-9]+)?\.db|pre_update_v[0-9]+\.[0-9]+\.[0-9]+[A-Za-z0-9.-]*_from_v[0-9]+_[0-9]{8}_[0-9]{6}(_[0-9]+)?\.db|pre_update_v[0-9]+\.[0-9]+\.[0-9]+[A-Za-z0-9.-]*_from_v[0-9]+_[0-9]{8}_[0-9]{6}\.config\.json)((\.gz)?(\.[0-9a-f]{8}\.tmp)?(-(wal|shm|journal))?)?' ;;
    'lists') REPLY='(\.library-list-partial-[0-9a-f]{8}\.lock)' ;;
    'list') REPLY='((radarr|sonarr|lidarr)-list\.json|export\.json|tabularr-titles-[0-9-]+\.csv|tabularr-files-[0-9-]+\.csv(\.gz)?)' ;;
    'watched') REPLY='(written-[0-9a-f]{16}-[0-9a-f]{16}\.jsonl|last-save-name\.txt)' ;;
    'watchsave') REPLY='(manifest\.json|marks\.jsonl\.gz|preview\.json)' ;;
    'exports') REPLY='(media-table-[0-9]+\.csv(\.[A-Za-z0-9._-]+\.tmp)?)' ;;
    'cache') REPLY='(online-presets\.json)' ;;
    'images') REPLY='([A-Za-z0-9._-]+\.(cache|miss|tmp|probe|probing|up|marker))' ;;
    'stream') REPLY='(playlist\.m3u8(\.tmp)?|\.ffmpeg_out\.m3u8(\.tmp)?|\.served\.m3u8|\.hls\.(lock|canceled|alive)|\.hls\.limit|\.segment_layout|\.restart_anchor|\.duration|\.source(_path|_stamp)?|seg_[0-9]+\.ts(\.tmp)?)' ;;
    'support') REPLY='(support-(export|logs)_[A-Za-z0-9._-]+\.(db|log)(\.gz)?(\.[0-9a-f]{8}\.tmp)?(-(wal|shm|journal))?)' ;;
    'downloads') REPLY='(\.lock|[a-z][a-z0-9_]*-[0-9a-f]{64}\.[a-z0-9.]+)' ;;
    'tool') REPLY='(.+)' ;;
    'models') REPLY='([A-Za-z0-9_]+\.traineddata)' ;;
    'runtime') REPLY='(shutdown-intent|refused-start|supervisor\.lock|provision-preflight\.(out|err)|port-check\.[0-9]+\.out|admin-port\.json|admin\.sock|Caddyfile|power-intent|stop-requested|boot-banner\.pid|boot-error\.log|database-damage\.json|database-epoch|database-opened|database-recovery\.lock|database-compaction\.lock|database-compaction\.json|in-place-edit\.lock|database-recovery-form|database-recovery-code|database-recovery-attempts|database-recovery-account|new-database-consent|directory-sizes\.json|known-browser\.key|login-form\.key|api-token-fingerprint\.key|address-check\.key|download-ticket\.key|preset-source-key|plex-provider\.json|plex-provider-activity\.json|plex-provider-hosts\.json|this-machine-names\.json|migrate\.log|migration\.lock|migration-state\.json|migration-runner\.started|worker-bootstrap\.log|embedded-text-extract\.log|notification-worker\.log|notifications\.lock|script-task-probe\.log|script-task-probe\.lock|script-task-probe\.request|setup-webhook-job\.log|waveform-read\.log|setup-webhooks-[a-z]+\.json|process-table\.json|tool-identity\.json|web-activity\.stamp|runner-release\.request|runner-first-start\.json|background-task-turns\.json|runner-launch\.json|restore-report\.json|background-restore\.json|background-restore\.log|background-restore\.lock|background-restore\.claim|media-location-move\.json|library-draw\.holder|library-draw\.dropped|changed-folder-scan\.lock|webhook-port-move\.lock|cli-viewer\.lock|online-presets\.lock|port-changed\.json|webhook-saves-unconfirmed\.json|loopback-relay\.json|plain-http-visitor\.json|refused-host-names\.json|untrusted-proxy\.json|startup-issue\.txt|mercure-history\.db|earlier-hub-history\.txt|backup-run\.lock|restore\.lock|poster-fetch\.lock|library-draw\.lock|library-edit\.lock|folder-count-[0-9]+\.lock|task-definitions-[0-9a-f]{12}\.ser|detached-spawn-[0-9a-f]{16}\.ps1|spoken-language-[0-9a-f]{12}-[0-9]+(-speech)?\.wav)((\.[A-Za-z0-9._-]+\.tmp|\.[0-9]+|\.[0-9a-f]{16}\.part)?)?' ;;
    'runtimelog') REPLY='((background-runner\.log|(scheduler|library-watcher|worker-[0-9]+)\.log)(\.[0-9]+|\.[0-9a-f]{16}\.part)?)' ;;
    'waveformlocks') REPLY='([0-9]+-[0-9]+\.lock)' ;;
    'scanwalks') REPLY='([0-9]+\.json)' ;;
    'sharedsets') REPLY='(folder-count-[0-9]+\.lock)' ;;
    'waveformreads') REPLY='(\.lock|[0-9]+\.json)' ;;
    'heldcalls') REPLY='(room|[0-9]+-[0-9a-f]{12}\.(part|[0-9]+\.json))' ;;
    'pagereads') REPLY='([0-9]+-[0-9a-f]{12}\.(path|lock|stop))' ;;
    'mkvheaders') REPLY='([0-9a-f]{40}\.header)' ;;
    'live') REPLY='(job-[0-9]+\.(log(\.1)?|watch|children\.log|active))' ;;
    'hashes') REPLY='([0-9a-f]{40}(\.(lock|json))?(\.[A-Za-z0-9._-]+\.tmp)?)' ;;
    'php') REPLY='(php\.ini|trusted-roots\.pem(\.[0-9a-f]{8}\.tmp)?)' ;;
    'sorts') REPLY='([0-9a-f]{32}\.(values|ended)|lane\.lock)' ;;
    'ledgers') REPLY='([0-9]+-[0-9a-f]{16}\.ledger)' ;;
    'claims') REPLY='([0-9]+-[0-9a-f]{16}\.claim(\.lock)?|claims\.lock)' ;;
    'sessions') REPLY='(sess_[A-Za-z0-9,-]+)' ;;
    'ticketmarks') REPLY='([0-9]{1,12}\.[0-9a-f]{32})' ;;
    'receipts') REPLY='([0-9]{1,12}\.[0-9a-f]{32})' ;;
    'turns') REPLY='([A-Za-z0-9-]+\.turn)' ;;
    'startup') REPLY='((startup-issue\.txt|served)(\.[0-9]+\.tmp)?)' ;;
    'receivedfiles') REPLY='([0-9a-f]{32}\.json)' ;;
    'uploads') REPLY='((\.)?upload-[0-9a-f]{32}-[0-9]+(\.upload|\.tabularr-part)(\.complete)?|\.ignore)' ;;
    'texts') REPLY='(\.queue-lock|\.worker-[0-9]+\.lock|\.worker-[0-9]+\.reserved)' ;;
    'text') REPLY='(\.lock|[A-Za-z0-9._-]+\.(json|srt|ass|ssa|vtt|sup|sub|idx|txt)(\.styling)?(\.[0-9a-f]+\.tmp)?)' ;;
    'updates') REPLY='(Tabularr-[A-Za-z0-9._-]+(-setup\.exe|\.dmg)(\.part)?|setup\.log|update-app\.log|update-app\.run|setup-outcome-[A-Za-z0-9._-]+\.txt(\.new)?|root-update-request)' ;;
    'tray') REPLY='(request\.txt(\.new)?|claim-[0-9a-f]{32}\.txt|answer-[0-9a-f]{32}-[0-9]+-S-[0-9-]+\.txt)' ;;
    'caddy') REPLY='(autosave\.json|instance\.uuid|last_clean\.json|mercure\.db(\.lock)?)' ;;
    'caddylocks') REPLY='([A-Za-z0-9._-]+\.lock)' ;;
    *) REPLY= ;;
    esac
}
# The kind of each folder whose name alone makes it Tabularr's, by the kind and the name, in REPLY.
kind_own() {
    case $1 in
    'root/databases') REPLY='database' ;;
    'root/logs') REPLY='log' ;;
    'root/backups') REPLY='backup' ;;
    'root/library-lists') REPLY='lists' ;;
    'root/exports') REPLY='exports' ;;
    'root/watch-history') REPLY='watched' ;;
    'root/cache') REPLY='cache' ;;
    'root/temp') REPLY='temp' ;;
    'root/transcode') REPLY='transcode' ;;
    'root/runtime') REPLY='runtime' ;;
    'root/support') REPLY='support' ;;
    'root/tools') REPLY='tools' ;;
    'root/tasks') REPLY='empty' ;;
    'root/scripts') REPLY='empty' ;;
    'root/.config') REPLY='homeconfig' ;;
    'root/.local') REPLY='homelocal' ;;
    'database/.backup-working') REPLY='backupwork' ;;
    'cache/artwork') REPLY='images' ;;
    'cache/icons') REPLY='images' ;;
    'transcode/hls') REPLY='hls' ;;
    'tools/.staging') REPLY='staging' ;;
    'tools/.downloads') REPLY='downloads' ;;
    'tools/tessdata') REPLY='models' ;;
    'runtime/background') REPLY='runtimelog' ;;
    'runtime/scheduler') REPLY='runtimelog' ;;
    'runtime/watcher') REPLY='runtimelog' ;;
    'runtime/task-worker') REPLY='runtimelog' ;;
    'runtime/live') REPLY='live' ;;
    'runtime/launch-latches') REPLY='hashes' ;;
    'runtime/pacing') REPLY='hashes' ;;
    'runtime/silent-shares') REPLY='hashes' ;;
    'runtime/refused-share-scans') REPLY='hashes' ;;
    'runtime/frankenphp') REPLY='tree' ;;
    'runtime/php') REPLY='php' ;;
    'runtime/sessions') REPLY='sessions' ;;
    'runtime/startup') REPLY='startup' ;;
    'runtime/subtitle-received') REPLY='received' ;;
    'runtime/embedded-text') REPLY='texts' ;;
    'runtime/updates') REPLY='updates' ;;
    'runtime/hls') REPLY='hls' ;;
    'runtime/caddy') REPLY='caddy' ;;
    'runtime/title-sorts') REPLY='sorts' ;;
    'runtime/series-writers') REPLY='claims' ;;
    'runtime/media-server-owed') REPLY='ledgers' ;;
    'runtime/nfo-reads-owed') REPLY='ledgers' ;;
    'runtime/watch-history-owed') REPLY='ledgers' ;;
    'runtime/poster-saves-owed') REPLY='ledgers' ;;
    'runtime/download-tickets-used') REPLY='ticketmarks' ;;
    'runtime/metadata-provider-turns') REPLY='turns' ;;
    'runtime/scan-walks') REPLY='scanwalks' ;;
    'runtime/shared-sets') REPLY='sharedsets' ;;
    'runtime/address-check-receipts') REPLY='receipts' ;;
    'runtime/waveform-locks') REPLY='waveformlocks' ;;
    'runtime/waveform-reads') REPLY='waveformreads' ;;
    'runtime/page-reads') REPLY='pagereads' ;;
    'runtime/held-calls') REPLY='heldcalls' ;;
    'runtime/mkv-edits') REPLY='mkvheaders' ;;
    'receivedfiles/.tmp') REPLY='uploads' ;;
    'updates/tray') REPLY='tray' ;;
    'homeconfig/caddy') REPLY='caddy' ;;
    'homelocal/share') REPLY='homeshare' ;;
    'homeshare/caddy') REPLY='caddy' ;;
    'caddy/locks') REPLY='caddylocks' ;;
    *) REPLY= ;;
    esac
}
# The kind of each folder named by a pattern, as the kind of its folder, the pattern, and its kind.
KIND_DIRS=(
    'tree' '.+' 'tree'
    'backupwork' '[0-9a-f]{12}' 'backuprun'
    'lists' '(library-list-[0-9]{8}-[0-9]{6}(-[0-9]+)?|\.library-list-partial-[0-9a-f]{8})' 'list'
    'watched' 'watch-history-[0-9]{8}-[0-9]{6}(-[0-9]{1,3})?' 'watchsave'
    'temp' 'scratch-([0-9]+|[0-9a-f]{12})' 'tree'
    'temp' 'scan-enrich-lanes-[0-9]+\.[0-9a-f.]+' 'tree'
    'hls' '[A-Za-z0-9._-]+' 'stream'
    'tools' '[a-z][a-z0-9_]*' 'tool'
    'staging' '[a-z][a-z0-9_]*-.+' 'tree'
    'tool' '.+' 'tree'
    'received' '[0-9a-f]{32}' 'receivedfiles'
    'texts' '[0-9]+-[0-9]+-[0-9]+' 'text'
)
# Whether the files of a kind are logs, told from another program's logs by their first line.
kind_logs() {
    case $1 in
    'log') return 0 ;;
    esac
    return 1
}
# The file without which a folder of the kind is not Tabularr's, in REPLY.
kind_record() {
    case $1 in
    'tool') REPLY='.installed.json' ;;
    *) REPLY= ;;
    esac
}
WRITE_PROBE='\.write-probe-[A-Za-z0-9-]+'
LOG_NAMES=('app' 'index' 'database_errors' 'command_errors' 'background-runner' 'backup-copy' 'check-downgrade' 'check-port' 'clean-retired-task-files' 'disk-answer' 'embedded-text-extract' 'install-summary' 'install-tool' 'library-scan' 'mediainfo-sync' 'migrate' 'notification-worker' 'provision' 'render-caddyfile' 'restore-backup' 'restore-in-background' 'run' 'scan-enrich' 'script-task-probe' 'setup-webhook-job' 'subfixer' 'task-worker' 'tool-report' 'trash-survey' 'waveform-read' 'scheduler' 'library-watcher')
# END the data root names.

# How the first line of a log the app writes starts.
LOG_LINE='^\[[A-Z]+\] [0-9]{4}-[0-9]{2}-[0-9]{2} [0-9]{2}:[0-9]{2}:[0-9]{2}\.[0-9]{3} [+-][0-9]{2}:[0-9]{2}(:| \[)'
# The Windows service's and its wrapper's logs, which an install moved from Windows may hold.
SERVICE_LOG='^tabularr\.([0-9]+\.)?(out|err|wrapper|server\.out|server\.err)(\.[0-9]+)?\.log(\.old|\.[0-9]+)?$'
# A log of a process, rotated or not, whose name says which process wrote it.
PROCESS_LOG='^([A-Za-z0-9_-]+)\.log(\.[0-9]{8}-[0-9]{6}(-[0-9]{1,3})?(\.gz)?)?$'
# The settings of config.json that name a folder Tabularr keeps its data in, which may lie outside
# the data root, as the Windows script reads them.
ELSEWHERE_KEYS='db_dir log_dir db_backup_dir library_list_dir temp_dir transcode_dir trash_dir'
NEWLINE=$'\n'
TAB=$'\t'

# What was left, each as the path and why, the why empty for what Tabularr did not make.
LEFT=()

left() {
    LEFT+=("$1$TAB${2:-}")
}

# Whether a name matches a pattern of the table whole.
matches() {
    local whole="^($2)\$"
    [[ $1 =~ $whole ]]
}

# A path as it is shown, in REPLY, with a control character such as a new line or an escape shown as
# a question mark, so a file name cannot break the list into lines or change the terminal.
shown() {
    REPLY=${1//[[:cntrl:]]/?}
}

# The first text of a log, unpacked when it is a compressed archive.
log_head() {
    if [[ $1 == *.gz ]]; then
        head -c 4096 -- "$1" 2>/dev/null | gzip -dc 2>/dev/null | head -c 512 | tr -d '\0'
    else
        head -c 4096 -- "$1" 2>/dev/null | tr -d '\0'
    fi
}

# Whether a file in the log folder is one of Tabularr's: the Windows service's by its name, Setup's
# by its words, and any other log, rotated or not, by how its first line starts. An empty log is one
# of Tabularr's by the process it is named for.
own_log() {
    local path=$1 name=${1##*/} head process known
    [[ $name =~ $SERVICE_LOG ]] && return 0
    [[ $name =~ $PROCESS_LOG ]] || return 1
    process=${BASH_REMATCH[1]}
    head=$(log_head "$path")
    if [[ $name == install.log ]]; then
        [[ $head == *post-install.ps1* || $head == *'[install-service]'* || $head == *'[grant-library-folders]'* ]]
        return
    fi
    local named=0
    for known in "${LOG_NAMES[@]}"; do
        [[ $known == "$process" ]] && named=1
    done
    [[ $process =~ ^system-[a-z0-9-]+$ ]] && named=1
    if [[ -z $head && $named == 1 ]]; then
        [[ ! -s $path ]]
        return
    fi
    [[ $head =~ $LOG_LINE ]]
}

# Whether a file is Tabularr's in a folder of a kind.
own_file() {
    local kind=$1 path=$2 name=${2##*/}
    matches "$name" "$WRITE_PROBE" && return 0
    if kind_logs "$kind"; then
        own_log "$path"
        return
    fi
    kind_files "$kind"
    [[ -n $REPLY ]] && matches "$name" "$REPLY"
}

# The kind of a folder in a folder of a kind, in CHILD_KIND, which is empty when it is not Tabularr's.
child_kind() {
    local kind=$1 name=$2 at
    kind_own "$kind/$name"
    CHILD_KIND=$REPLY
    [[ -n $CHILD_KIND ]] && return
    for ((at = 0; at < ${#KIND_DIRS[@]}; at += 3)); do
        if [[ ${KIND_DIRS[at]} == "$kind" ]] && matches "$name" "${KIND_DIRS[at + 1]}"; then
            CHILD_KIND=${KIND_DIRS[at + 2]}
            return
        fi
    done
}

# Deletes files, many to one rm, and names each one that is still there with why.
delete_files() {
    (($# == 0)) && return
    local path why
    printf '%s\0' "$@" | xargs -0 rm -f -- 2>/dev/null
    for path in "$@"; do
        if [[ -e $path || -L $path ]]; then
            why=$(rm -f -- "$path" 2>&1)
            why=${why##*: }
            [[ -e $path || -L $path ]] && left "$path" "${why:-it could not be deleted}"
        fi
    done
}

# Deletes what Tabularr stored in a folder of a kind, then the folder once nothing is left in it.
remove_folder() {
    local folder=$1 kind=$2 entry name record before=${#LEFT[@]} files=()
    kind_record "$kind"
    record=$REPLY
    if [[ ! -r $folder || ! -x $folder ]]; then
        left "$folder" 'it could not be opened'
        return
    fi
    # A folder of a kind with a record is Tabularr's only with it, and the record goes last, so a
    # deletion cut short is finished by the next one.
    if [[ -n $record && ( ! -f $folder/$record || -L $folder/$record ) ]]; then
        left "$folder"
        return
    fi
    for entry in "$folder"/*; do
        name=${entry##*/}
        if [[ -n $record && $name == "$record" ]]; then
            continue
        elif [[ $name == *"$NEWLINE"* ]]; then
            left "$entry"
        elif [[ -L $entry ]]; then
            left "$entry" 'a link, which was not followed'
        elif [[ -d $entry ]]; then
            child_kind "$kind" "$name"
            if [[ -z $CHILD_KIND ]]; then
                left "$entry"
            else
                remove_folder "$entry" "$CHILD_KIND"
            fi
        # A socket is a file of Tabularr's too where its name is, such as the admin socket of the
        # Caddy inside the server, which stays behind when the server was stopped by force.
        elif [[ -f $entry || -S $entry ]] && own_file "$kind" "$entry"; then
            files+=("$entry")
        else
            left "$entry"
        fi
    done
    delete_files ${files[@]+"${files[@]}"}
    [[ -n $record ]] && delete_files "$folder/$record"
    # The data root itself goes in the run as root, which may delete in its parent folder.
    [[ $kind == root ]] && return
    if ! rmdir -- "$folder" 2>/dev/null && ((${#LEFT[@]} == before)); then
        left "$folder" 'it could not be deleted'
    fi
}

# The global_config object of config.json, in REPLY, which is where the settings of ELSEWHERE_KEYS are.
# It reads the text up to the brace that closes the object, outside the strings, so the same key in
# another object is not read.
global_config() {
    local text at=0 depth=0 quoted=0 escaped=0 character open='"global_config"[[:space:]]*:[[:space:]]*\{'
    REPLY=
    [[ -f $DATA_ROOT/config.json && ! -L $DATA_ROOT/config.json ]] || return
    text=$(head -c 1048576 -- "$DATA_ROOT/config.json" 2>/dev/null) || return
    [[ $text =~ $open ]] || return
    text=${text#*"${BASH_REMATCH[0]}"}
    while ((at < ${#text})); do
        character=${text:at:1}
        if ((escaped)); then
            escaped=0
        elif ((quoted)); then
            [[ $character == '\' ]] && escaped=1
            [[ $character == '"' ]] && quoted=0
        elif [[ $character == '"' ]]; then
            quoted=1
        elif [[ $character == '{' || $character == '[' ]]; then
            depth=$((depth + 1))
        elif [[ $character == '}' || $character == ']' ]]; then
            ((depth == 0)) && break
            depth=$((depth - 1))
        fi
        at=$((at + 1))
    done
    REPLY=${text:0:at}
}

# A string of config.json as its text, in REPLY. Tabularr writes config.json with its slashes and its
# letters unescaped, so a backslash escapes only a quote or a backslash, and the character after it is
# read as itself.
unescaped() {
    local text=$1 at=0 character
    REPLY=
    while ((at < ${#text})); do
        character=${text:at:1}
        if [[ $character == '\' ]]; then
            at=$((at + 1))
            character=${text:at:1}
        fi
        REPLY+=$character
        at=$((at + 1))
    done
}

# Names each folder the settings have Tabularr keep its data in outside the data root, as the Windows
# script names them, and deletes none of them. A setting that is empty, not a whole path, in the data
# root, or names a folder that does not exist names nothing.
name_folders_elsewhere() {
    local settings key pattern value named=$NEWLINE
    global_config
    settings=$REPLY
    for key in $ELSEWHERE_KEYS; do
        pattern="\"$key\"[[:space:]]*:[[:space:]]*\"(([^\"\\\\]|\\\\.)*)\""
        [[ $settings =~ $pattern ]] || continue
        unescaped "${BASH_REMATCH[1]}"
        value=$REPLY
        while [[ $value == */ && $value != / ]]; do
            value=${value%/}
        done
        [[ $value == /* ]] || continue
        [[ $value == "$DATA_ROOT" || $value == "$DATA_ROOT"/* ]] && continue
        [[ $named == *"$NEWLINE$value$NEWLINE"* ]] && continue
        [[ -d $value ]] || continue
        named+=$value$NEWLINE
        shown "$value"
        printf 'E%s%s\n' "$TAB" "$REPLY"
    done
}

# The lines for the person, each after L and a tab, as delete_contents prints them. More than five
# things Tabularr did not make in one folder are named by the folder.
left_lines() {
    local item path why folder at found
    local folders=() texts=() counts=()
    for item in ${LEFT[@]+"${LEFT[@]}"}; do
        path=${item%%"$TAB"*}
        why=${item#*"$TAB"}
        shown "$path"
        if [[ -n $why ]]; then
            printf 'L%s%s (%s)\n' "$TAB" "$REPLY" "$why"
            continue
        fi
        folder=${path%/*}
        found=-1
        for ((at = 0; at < ${#folders[@]}; at++)); do
            if [[ ${folders[at]} == "$folder" ]]; then
                found=$at
                break
            fi
        done
        if ((found < 0)); then
            found=${#folders[@]}
            folders+=("$folder")
            texts+=('')
            counts+=(0)
        fi
        texts[found]+="L$TAB$REPLY$NEWLINE"
        counts[found]=$((counts[found] + 1))
    done
    for ((at = 0; at < ${#folders[@]}; at++)); do
        if ((counts[at] > 5)); then
            shown "${folders[at]}"
            printf 'L%s%s (%s files and folders Tabularr did not make)\n' "$TAB" "$REPLY" "${counts[at]}"
        else
            printf '%s' "${texts[at]}"
        fi
    done
}

# The deletion itself, which prints what it left, a path a line after L and a tab, and then the folders
# the settings name outside the data root, after E and a tab. Those are read before config.json goes.
delete_contents() {
    local elsewhere
    elsewhere=$(name_folders_elsewhere)
    remove_folder "$DATA_ROOT" root
    left_lines
    [[ -n $elsewhere ]] && printf '%s\n' "$elsewhere"
    return 0
}

# Deletes the copy the packages left, and its folder, once the data root is gone, when root runs it
# from there. The copy stays while the data root is still there, so the command the removal printed
# runs again, as after a person moved their own files out of the data root, and deletes what is left.
remove_copy() {
    if [[ $(id -u) == 0 && $SCRIPT == "$REMOVED_COPY" && ! -e $DATA_ROOT && ! -L $DATA_ROOT ]]; then
        rm -f -- "$REMOVED_COPY"
        rmdir -- "${REMOVED_COPY%/*}" 2>/dev/null
    fi
}

# The user and the group that own a path, as two numbers.
owner_of() {
    local mode links user group rest
    read -r mode links user group rest < <(ls -nd -- "$1" 2>/dev/null)
    printf '%s %s\n' "${user:-0}" "${group:-0}"
}

if [[ ${1:-} == --as-account ]]; then
    DATA_ROOT=${2%/}
    delete_contents
    exit 0
fi

if [[ -L $DATA_ROOT ]]; then
    echo "$DATA_ROOT is a link, so nothing in it was deleted."
    exit 1
fi
if [[ ! -e $DATA_ROOT ]]; then
    echo "$DATA_ROOT does not exist, so there is nothing to delete."
    remove_copy
    exit 0
fi
if [[ ! -d $DATA_ROOT ]]; then
    echo "$DATA_ROOT is not a folder, so nothing was deleted."
    exit 1
fi

read -r OWNER_UID OWNER_GID < <(owner_of "$DATA_ROOT")
if [[ $(id -u) == 0 ]]; then
    # The account may not enter the folder sudo started in, such as root's home.
    cd / || exit 1
    if id "$ACCOUNT" >/dev/null 2>&1; then
        lines=$(runuser -u "$ACCOUNT" -- bash "$SCRIPT" --as-account "$DATA_ROOT") || {
            echo "The deletion could not run as the $ACCOUNT account, so nothing more was deleted."
            exit 1
        }
    elif [[ $OWNER_UID != 0 && $(uname -s) == Darwin ]]; then
        lines=$(sudo -u "#$OWNER_UID" -- bash "$SCRIPT" --as-account "$DATA_ROOT") || {
            echo "The deletion could not run as the account that owns $DATA_ROOT, so nothing more was deleted."
            exit 1
        }
    elif [[ $OWNER_UID != 0 ]]; then
        # The numbers of an account that is gone, which chroot takes where runuser needs a name.
        lines=$(chroot --userspec="+$OWNER_UID:+$OWNER_GID" --groups="+$OWNER_GID" --skip-chdir / bash "$SCRIPT" --as-account "$DATA_ROOT") || {
            echo "The deletion could not run as the account that owns $DATA_ROOT, so nothing more was deleted."
            exit 1
        }
    else
        lines=$(delete_contents)
    fi
elif [[ -O $DATA_ROOT ]]; then
    lines=$(delete_contents)
else
    echo "The files in $DATA_ROOT belong to the $ACCOUNT account, so this command runs with sudo."
    exit 1
fi

left_text=
elsewhere_text=
while IFS= read -r line; do
    case $line in
    L"$TAB"*) left_text+="    ${line#L"$TAB"}$NEWLINE" ;;
    E"$TAB"*) elsewhere_text+="    ${line#E"$TAB"}$NEWLINE" ;;
    esac
done <<<"$lines"

if [[ -z $left_text ]] && ! rmdir -- "$DATA_ROOT" 2>/dev/null; then
    shown "$DATA_ROOT"
    left_text="    $REPLY (it could not be deleted)$NEWLINE"
fi

remove_copy

if [[ -z $left_text ]]; then
    echo "Tabularr's data in $DATA_ROOT was deleted."
else
    echo "Tabularr's data in $DATA_ROOT was deleted, except what is listed here, which Tabularr did not make or could not delete:"
    printf '%s' "$left_text"
fi
if [[ -n $elsewhere_text ]]; then
    echo "These folders outside $DATA_ROOT, where the settings had Tabularr keep its data, were not deleted:"
    printf '%s' "$elsewhere_text"
fi
[[ -z $left_text && -z $elsewhere_text ]] && exit 0
exit 3
