#!/bin/bash
#
# Deletes what Tabularr stored in its data root, and says what it left.
#
# The .deb, the .rpm, and the Arch package copy this script to /var/lib/tabularr-removed when they are
# removed, because their program files go with them, and the message they end with names the command
# that runs it. It deletes a file only when its folder and its name are Tabularr's, by the list of the
# data root's names, AppDataRoot::NAMES, and a folder only when nothing is left in it, so a file a
# person put in the data root stays with the folders above it, as the Windows uninstaller's
# delete-data-root.ps1 leaves it. The data root itself goes last, when it is empty.
#
# It follows no link. A link in the data root stays and is named, and so does the folder it is in.
#
# Root runs it, and it deletes as the tabularr account, which owns everything in the data root and
# could replace any folder there with a link, because root writes nothing below the data root. Root
# then deletes the data root once it is empty, and the copy of this script.
#
# Usage: delete-data-root.sh [DATA_ROOT]. It exits 0 when it left nothing, 3 when it left something,
# and 1 when it could not run.

set -u
shopt -s nullglob dotglob
export LC_ALL=C

DATA_ROOT=${1:-/var/lib/tabularr}
DATA_ROOT=${DATA_ROOT%/}
ACCOUNT=tabularr
# Where the packages copy this script, which it deletes once it ran from there.
REMOVED_COPY=/var/lib/tabularr-removed/delete-data-root.sh

# BEGIN the data root names, written by php tools/data-root-names.php from AppDataRoot::NAMES.
# The pattern the whole name of a file Tabularr stores matches, by the kind of its folder.
declare -A KIND_FILES=(
    [root]='(config\.json(\.lock|\.[0-9]+\.tmp)?|config\.restored-from-backup\.json|config\.before-one-store\.json|libraries-and-connections\.json(\.lock|\.[0-9]+\.tmp)?|claim-code\.txt)'
    [tree]='(.+)'
    [database]='((tabularr\.db|runtime\.db))(-(wal|shm|journal)|\.lock|\.swap\.lock|\.swap-journal(\.tmp)?|\.restored\.lock|\.staging\.lock|\.restored-(config|serving|report)(\.[A-Za-z0-9._-]+)?|\.pending-restore(-(config|serving|report))?(\.[A-Za-z0-9._-]+)?(-(wal|shm|journal))?|\.(swap|restore)-[0-9a-f]{12}(\.tmp)?(-(wal|shm|journal))?|\.set-aside-[0-9]{8}-[0-9]{6}(-[0-9]+)?(-(wal|shm))?)?'
    [backup]='((backup|pre_restore)_v[0-9]+\.[0-9]+\.[0-9]+[A-Za-z0-9.-]*_[0-9]{8}_[0-9]{6}(_[0-9]+)?\.db|pre_update_v[0-9]+\.[0-9]+\.[0-9]+[A-Za-z0-9.-]*_from_v[0-9]+_[0-9]{8}_[0-9]{6}(_[0-9]+)?\.db|pre_update_v[0-9]+\.[0-9]+\.[0-9]+[A-Za-z0-9.-]*_from_v[0-9]+_[0-9]{8}_[0-9]{6}\.config\.json)((\.gz)?(\.[0-9a-f]{8}\.tmp)?(-(wal|shm|journal))?)?'
    [backupwork]='((backup|pre_restore)_v[0-9]+\.[0-9]+\.[0-9]+[A-Za-z0-9.-]*_[0-9]{8}_[0-9]{6}(_[0-9]+)?\.db|pre_update_v[0-9]+\.[0-9]+\.[0-9]+[A-Za-z0-9.-]*_from_v[0-9]+_[0-9]{8}_[0-9]{6}(_[0-9]+)?\.db|pre_update_v[0-9]+\.[0-9]+\.[0-9]+[A-Za-z0-9.-]*_from_v[0-9]+_[0-9]{8}_[0-9]{6}\.config\.json)((\.gz)?(\.[0-9a-f]{8}\.tmp)?(-(wal|shm|journal))?)?'
    [backuprun]='((backup|pre_restore)_v[0-9]+\.[0-9]+\.[0-9]+[A-Za-z0-9.-]*_[0-9]{8}_[0-9]{6}(_[0-9]+)?\.db|pre_update_v[0-9]+\.[0-9]+\.[0-9]+[A-Za-z0-9.-]*_from_v[0-9]+_[0-9]{8}_[0-9]{6}(_[0-9]+)?\.db|pre_update_v[0-9]+\.[0-9]+\.[0-9]+[A-Za-z0-9.-]*_from_v[0-9]+_[0-9]{8}_[0-9]{6}\.config\.json)((\.gz)?(\.[0-9a-f]{8}\.tmp)?(-(wal|shm|journal))?)?'
    [lists]='(\.library-list-partial-[0-9a-f]{8}\.lock)'
    [list]='((radarr|sonarr|lidarr)-list\.json|export\.json|tabularr-titles-[0-9-]+\.csv|tabularr-files-[0-9-]+\.csv(\.gz)?)'
    [watched]='(written-[0-9a-f]{16}-[0-9a-f]{16}\.jsonl|last-save-name\.txt)'
    [watchsave]='(manifest\.json|marks\.jsonl\.gz|preview\.json)'
    [exports]='(media-table-[0-9]+\.csv(\.[A-Za-z0-9._-]+\.tmp)?)'
    [cache]='(online-presets\.json)'
    [images]='([A-Za-z0-9._-]+\.(cache|miss|tmp|probe|probing|up|marker))'
    [stream]='(playlist\.m3u8(\.tmp)?|\.ffmpeg_out\.m3u8(\.tmp)?|\.served\.m3u8|\.hls\.(lock|canceled|alive)|\.hls\.limit|\.segment_layout|\.restart_anchor|\.duration|\.source(_path|_stamp)?|seg_[0-9]+\.ts(\.tmp)?)'
    [support]='(support-(export|logs)_[A-Za-z0-9._-]+\.(db|log)(\.gz)?(\.[0-9a-f]{8}\.tmp)?(-(wal|shm|journal))?)'
    [downloads]='(\.lock|[a-z][a-z0-9_]*-[0-9a-f]{64}\.[a-z0-9.]+)'
    [tool]='(.+)'
    [models]='([A-Za-z0-9_]+\.traineddata)'
    [runtime]='(shutdown-intent|refused-start|supervisor\.lock|provision-preflight\.(out|err)|port-check\.[0-9]+\.out|admin-port\.json|admin\.sock|Caddyfile|power-intent|stop-requested|boot-banner\.pid|boot-error\.log|database-damage\.json|database-epoch|database-opened|database-recovery\.lock|database-recovery-form|database-recovery-code|database-recovery-attempts|database-recovery-account|new-database-consent|directory-sizes\.json|known-browser\.key|login-form\.key|api-token-fingerprint\.key|address-check\.key|download-ticket\.key|preset-source-key|plex-provider\.json|plex-provider-activity\.json|plex-provider-hosts\.json|this-machine-names\.json|migrate\.log|migration\.lock|migration-state\.json|migration-runner\.started|worker-bootstrap\.log|embedded-text-extract\.log|notification-worker\.log|notifications\.lock|script-task-probe\.log|script-task-probe\.lock|script-task-probe\.request|setup-webhook-job\.log|waveform-read\.log|setup-webhooks-[a-z]+\.json|process-table\.json|tool-identity\.json|web-activity\.stamp|runner-release\.request|runner-first-start\.json|background-task-turns\.json|runner-launch\.json|restore-report\.json|background-restore\.json|background-restore\.log|background-restore\.lock|background-restore\.claim|media-location-move\.json|library-draw\.holder|library-draw\.dropped|changed-folder-scan\.lock|webhook-port-move\.lock|cli-viewer\.lock|online-presets\.lock|port-changed\.json|webhook-saves-unconfirmed\.json|loopback-relay\.json|plain-http-visitor\.json|refused-host-names\.json|untrusted-proxy\.json|startup-issue\.txt|mercure-history\.db|earlier-hub-history\.txt|backup-run\.lock|restore\.lock|poster-fetch\.lock|library-draw\.lock|library-edit\.lock|folder-count-[0-9]+\.lock|task-definitions-[0-9a-f]{12}\.ser|detached-spawn-[0-9a-f]{16}\.ps1|spoken-language-[0-9a-f]{12}-[0-9]+(-speech)?\.wav)((\.[A-Za-z0-9._-]+\.tmp|\.[0-9]+|\.[0-9a-f]{16}\.part)?)?'
    [runtimelog]='((background-runner\.log|(scheduler|library-watcher|worker-[0-9]+)\.log)(\.[0-9]+|\.[0-9a-f]{16}\.part)?)'
    [waveformlocks]='([0-9]+-[0-9]+\.lock)'
    [scanwalks]='([0-9]+\.json)'
    [sharedsets]='(folder-count-[0-9]+\.lock)'
    [waveformreads]='(\.lock|[0-9]+\.json)'
    [pagereads]='([0-9]+-[0-9a-f]{12}\.(path|lock|stop))'
    [live]='(job-[0-9]+\.(log(\.1)?|watch|children\.log|active))'
    [hashes]='([0-9a-f]{40}(\.(lock|json))?(\.[A-Za-z0-9._-]+\.tmp)?)'
    [php]='(php\.ini|trusted-roots\.pem(\.[0-9a-f]{8}\.tmp)?)'
    [sorts]='([0-9a-f]{32}\.(values|ended)|lane\.lock)'
    [ledgers]='([0-9]+-[0-9a-f]{16}\.ledger)'
    [claims]='([0-9]+-[0-9a-f]{16}\.claim(\.lock)?|claims\.lock)'
    [sessions]='(sess_[A-Za-z0-9,-]+)'
    [ticketmarks]='([0-9]{1,12}\.[0-9a-f]{32})'
    [receipts]='([0-9]{1,12}\.[0-9a-f]{32})'
    [turns]='([A-Za-z0-9-]+\.turn)'
    [startup]='((startup-issue\.txt|served)(\.[0-9]+\.tmp)?)'
    [receivedfiles]='([0-9a-f]{32}\.json)'
    [uploads]='(upload-[0-9a-f]{32}-[0-9]+\.upload(\.complete)?|\.ignore)'
    [texts]='(\.queue-lock|\.worker-[0-9]+\.lock|\.worker-[0-9]+\.reserved)'
    [text]='(\.lock|[A-Za-z0-9._-]+\.(json|srt|ass|ssa|vtt|sup|sub|idx|txt)(\.styling)?(\.[0-9a-f]+\.tmp)?)'
    [updates]='(Tabularr-[A-Za-z0-9._-]+(-setup\.exe|\.dmg)(\.part)?|setup\.log|update-app\.log|update-app\.run|setup-outcome-[A-Za-z0-9._-]+\.txt(\.new)?|root-update-request)'
    [tray]='(request\.txt(\.new)?|claim-[0-9a-f]{32}\.txt|answer-[0-9a-f]{32}-[0-9]+-S-[0-9-]+\.txt)'
    [caddy]='(autosave\.json|instance\.uuid|last_clean\.json|mercure\.db(\.lock)?)'
    [caddylocks]='([A-Za-z0-9._-]+\.lock)'
)
# The kind of each folder whose name alone makes it Tabularr's, by the kind and the name.
declare -A KIND_OWN=(
    ['root/databases']='database'
    ['root/logs']='log'
    ['root/backups']='backup'
    ['root/library-lists']='lists'
    ['root/exports']='exports'
    ['root/watch-history']='watched'
    ['root/cache']='cache'
    ['root/temp']='temp'
    ['root/transcode']='transcode'
    ['root/runtime']='runtime'
    ['root/support']='support'
    ['root/tools']='tools'
    ['root/tasks']='empty'
    ['root/scripts']='empty'
    ['root/.config']='homeconfig'
    ['root/.local']='homelocal'
    ['database/.backup-working']='backupwork'
    ['cache/artwork']='images'
    ['cache/icons']='images'
    ['transcode/hls']='hls'
    ['tools/.staging']='staging'
    ['tools/.downloads']='downloads'
    ['tools/tessdata']='models'
    ['runtime/background']='runtimelog'
    ['runtime/scheduler']='runtimelog'
    ['runtime/watcher']='runtimelog'
    ['runtime/task-worker']='runtimelog'
    ['runtime/live']='live'
    ['runtime/launch-latches']='hashes'
    ['runtime/pacing']='hashes'
    ['runtime/silent-shares']='hashes'
    ['runtime/refused-share-scans']='hashes'
    ['runtime/frankenphp']='tree'
    ['runtime/php']='php'
    ['runtime/sessions']='sessions'
    ['runtime/startup']='startup'
    ['runtime/subtitle-received']='received'
    ['runtime/embedded-text']='texts'
    ['runtime/updates']='updates'
    ['runtime/hls']='hls'
    ['runtime/caddy']='caddy'
    ['runtime/title-sorts']='sorts'
    ['runtime/series-writers']='claims'
    ['runtime/media-server-owed']='ledgers'
    ['runtime/nfo-reads-owed']='ledgers'
    ['runtime/watch-history-owed']='ledgers'
    ['runtime/poster-saves-owed']='ledgers'
    ['runtime/download-tickets-used']='ticketmarks'
    ['runtime/metadata-provider-turns']='turns'
    ['runtime/scan-walks']='scanwalks'
    ['runtime/shared-sets']='sharedsets'
    ['runtime/address-check-receipts']='receipts'
    ['runtime/waveform-locks']='waveformlocks'
    ['runtime/waveform-reads']='waveformreads'
    ['runtime/page-reads']='pagereads'
    ['receivedfiles/.tmp']='uploads'
    ['updates/tray']='tray'
    ['homeconfig/caddy']='caddy'
    ['homelocal/share']='homeshare'
    ['homeshare/caddy']='caddy'
    ['caddy/locks']='caddylocks'
)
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
# The kinds whose files are logs, told from another program's logs by their first line.
declare -A KIND_LOGS=(
    [log]=1
)
# The file without which a folder of the kind is not Tabularr's.
declare -A KIND_RECORD=(
    [tool]='.installed.json'
)
WRITE_PROBE='\.write-probe-[A-Za-z0-9-]+'
LOG_NAMES=('app' 'index' 'database_errors' 'command_errors' 'background-runner' 'backup-copy' 'check-downgrade' 'check-port' 'clean-retired-task-files' 'disk-answer' 'embedded-text-extract' 'install-summary' 'install-tool' 'library-scan' 'mediainfo-sync' 'migrate' 'notification-worker' 'provision' 'render-caddyfile' 'restore-backup' 'restore-in-background' 'run' 'scan-enrich' 'script-task-probe' 'setup-webhook-job' 'subfixer' 'task-worker' 'tool-report' 'trash-survey' 'waveform-read' 'scheduler' 'library-watcher')
# END the data root names.

# How the first line of a log the app writes starts.
LOG_LINE='^\[[A-Z]+\] [0-9]{4}-[0-9]{2}-[0-9]{2} [0-9]{2}:[0-9]{2}:[0-9]{2}\.[0-9]{3} [+-][0-9]{2}:[0-9]{2}(:| \[)'
# The Windows service's and its wrapper's logs, which an install moved from Windows may hold.
SERVICE_LOG='^tabularr\.([0-9]+\.)?(out|err|wrapper|server\.out|server\.err)(\.[0-9]+)?\.log(\.old|\.[0-9]+)?$'
# A log of a process, rotated or not, whose name says which process wrote it.
PROCESS_LOG='^([A-Za-z0-9_-]+)\.log(\.[0-9]{8}-[0-9]{6}(-[0-9]{1,3})?(\.gz)?)?$'
NEWLINE=$'\n'

# What was left, each as the path and why, the why empty for what Tabularr did not make.
LEFT=()

left() {
    LEFT+=("$1"$'\t'"${2:-}")
}

# Whether a name matches a pattern of the table whole.
matches() {
    local whole="^($2)\$"
    [[ $1 =~ $whole ]]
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
    if [[ -n ${KIND_LOGS[$kind]:-} ]]; then
        own_log "$path"
        return
    fi
    [[ -n ${KIND_FILES[$kind]:-} ]] && matches "$name" "${KIND_FILES[$kind]}"
}

# The kind of a folder in a folder of a kind, in CHILD_KIND, which is empty when it is not Tabularr's.
child_kind() {
    local kind=$1 name=$2 at
    CHILD_KIND=${KIND_OWN[$kind/$name]:-}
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
    local folder=$1 kind=$2 entry name
    local record=${KIND_RECORD[$kind]:-} before=${#LEFT[@]} files=()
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
        elif [[ -f $entry ]] && own_file "$kind" "$entry"; then
            files+=("$entry")
        else
            left "$entry"
        fi
    done
    delete_files "${files[@]}"
    [[ -n $record ]] && delete_files "$folder/$record"
    # The data root itself goes in the run as root, which may delete in its parent folder.
    [[ $kind == root ]] && return
    if ! rmdir -- "$folder" 2>/dev/null && ((${#LEFT[@]} == before)); then
        left "$folder" 'it could not be deleted'
    fi
}

# The lines for the person. More than five things Tabularr did not make in one folder are named by
# the folder.
left_lines() {
    local item path why folder
    declare -A plain=()
    declare -a order=()
    for item in "${LEFT[@]}"; do
        path=${item%%$'\t'*}
        why=${item#*$'\t'}
        if [[ -n $why ]]; then
            printf '%s (%s)\n' "$path" "$why"
            continue
        fi
        folder=${path%/*}
        [[ -z ${plain[$folder]:-} ]] && order+=("$folder")
        plain[$folder]+="$path"$'\n'
    done
    for folder in "${order[@]}"; do
        local count
        count=$(printf '%s' "${plain[$folder]}" | grep -c '')
        if ((count > 5)); then
            printf '%s (%s files and folders Tabularr did not make)\n' "$folder" "$count"
        else
            printf '%s' "${plain[$folder]}"
        fi
    done
}

# The deletion itself, which prints what it left, a path a line.
delete_contents() {
    remove_folder "$DATA_ROOT" root
    left_lines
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
    exit 0
fi
if [[ ! -d $DATA_ROOT ]]; then
    echo "$DATA_ROOT is not a folder, so nothing was deleted."
    exit 1
fi

if [[ $(id -u) == 0 ]] && id "$ACCOUNT" >/dev/null 2>&1; then
    # The account may not enter the folder sudo started in, such as root's home.
    cd / || exit 1
    lines=$(runuser -u "$ACCOUNT" -- bash "${BASH_SOURCE[0]}" --as-account "$DATA_ROOT") || {
        echo "The deletion could not run as the $ACCOUNT account, so nothing more was deleted."
        exit 1
    }
elif [[ $(id -u) == 0 || -O $DATA_ROOT ]]; then
    lines=$(delete_contents)
else
    echo "The files in $DATA_ROOT belong to the $ACCOUNT account, so this command runs with sudo."
    exit 1
fi

if [[ -z $lines ]] && ! rmdir -- "$DATA_ROOT" 2>/dev/null; then
    lines="$DATA_ROOT (it could not be deleted)"
fi

# The copy the packages left goes once it ran, and so does its folder.
if [[ $(id -u) == 0 && ${BASH_SOURCE[0]} == "$REMOVED_COPY" ]]; then
    rm -f -- "$REMOVED_COPY"
    rmdir -- "${REMOVED_COPY%/*}" 2>/dev/null
fi

if [[ -z $lines ]]; then
    echo "Tabularr's data in $DATA_ROOT was deleted."
    exit 0
fi
echo "Tabularr's data in $DATA_ROOT was deleted, except what is listed here, which Tabularr did not make or could not delete:"
printf '%s\n' "$lines" | sed 's/^/    /'
exit 3
