<?php

declare(strict_types=1);

namespace App\Web\Runtime;

use App\Core\Utils\NameMark;
use App\Web\Config\AppDestination;

/**
 * What the Events page calls a slow request: the page a person opened, by the name the app shows for
 * it, or what a page was doing for the person, such as "Starting the video player".
 *
 * A key is a route as it is registered, with `{}` for each part that changes. A key that ends in
 * `/*` names the route before it and every route below it, and one that starts with a method names
 * that method's requests alone. The most exact key wins: the one with the most parts, then the one
 * with the fewest `{}`, then one without `/*`, and then one with a method.
 *
 * `SlowRequestNamesTest` walks every registered route and fails for one that has no name here.
 */
final class SlowRequestNames
{
    /** A page, or a part of one that stands for it. The sentence says that it took long to respond. */
    private const array PAGES = [
        '/' => 'The *Media Table*',
        '/media' => 'The *Media Table*',
        '/media/table' => 'The *Media Table*',
        '/media/title/*' => 'The *Media Table*',
        '/ui/media' => 'The *Media Table*',
        '/ui/media/table' => 'The *Media Table*',
        '/ui/media/table-sort' => 'The *Media Table*',
        '/ui/media/rows/*' => 'The *Media Table*',
        '/ui/media/folders' => 'The *Media Table*',
        '/ui/media/folder-values' => 'The *Media Table*',
        '/ui/media/title-folders' => 'The *Media Table*',
        '/ui/media/tree/*' => 'The *Media Table*',
        '/ui/media/ids' => 'The *Media Table*',
        '/ui/media/ids-in-range' => 'The *Media Table*',
        '/staged' => 'The *Staged Files* page',
        '/partials/staged' => 'The *Staged Files* page',
        AppDestination::Tasks->value => 'The *Task Dashboard* page',
        '/ui/tasks' => 'The *Task Dashboard* page',
        '/partials/task-dashboard' => 'The *Task Dashboard* page',
        '/partials/task-results-list' => 'The *Task Dashboard* page',
        '/new-subtitles' => 'The *New Subtitles* page',
        '/partials/new-subtitles/*' => 'The *New Subtitles* page',
        '/metadata-matches/*' => 'The *Metadata Matches* page',
        '/partials/metadata-matches/*' => 'The *Metadata Matches* page',
        'GET /setup/*' => 'The *Setup* page',
        '/help/*' => 'The *Help* page',
        '/login' => 'The *Sign In* page',
        '/claim' => 'The *Claim This Install* page',
        '/presets/import/*' => 'The page that imports a shared preset',
        '/settings' => 'The *Settings* page',
        '/ui/settings' => 'The *Settings* page',
        '/settings/about/*' => 'The *About* page of *Settings*',
        '/settings/backups' => 'The *Backups* page of *Settings*',
        '/settings/connections' => 'The *Connections* page of *Settings*',
        '/settings/connections/list' => 'The *Connections* page of *Settings*',
        '/settings/connections/data' => 'The *Connections* page of *Settings*',
        '/settings/connections/details-rows' => 'The *Connections* page of *Settings*',
        '/settings/connections/earlier-servers' => 'The *Connections* page of *Settings*',
        '/settings/connections/path-mappings/*' => 'The *Connections* page of *Settings*',
        '/settings/path-mappings' => 'The *Connections* page of *Settings*',
        '/partials/settings/plex-provider/*' => 'The *Connections* page of *Settings*',
        '/partials/settings/watch-history/*' => 'The *Connections* page of *Settings*',
        '/settings/database' => 'The *Database* page of *Settings*',
        '/settings/desktop' => 'The *Desktop* page of *Settings*',
        '/settings/developer/*' => 'The *Developer* page of *Settings*',
        '/settings/events' => 'The *Events* page of *Settings*',
        '/settings/events/table' => 'The *Events* page of *Settings*',
        '/settings/file-naming' => 'The *File Naming* page of *Settings*',
        '/settings/general' => 'The *General* page of *Settings*',
        '/partials/settings/opening-rules' => 'The *General* page of *Settings*',
        '/settings/keyboard' => 'The *Keyboard* page of *Settings*',
        '/settings/keyboard/check' => 'The *Keyboard* page of *Settings*',
        '/settings/libraries' => 'The *Libraries* page of *Settings*',
        '/settings/libraries/mediainfo-waiting' => 'The *Libraries* page of *Settings*',
        '/settings/libraries/owed-refreshes' => 'The *Libraries* page of *Settings*',
        '/settings/libraries/work-folders' => 'The *Libraries* page of *Settings*',
        '/partials/settings/library-lists' => 'The *Libraries* page of *Settings*',
        '/settings/logs' => 'The *Logs* page of *Settings*',
        '/partials/logs/files' => 'The *Logs* page of *Settings*',
        '/ui/logs/state' => 'The *Logs* page of *Settings*',
        '/ui/logs/tail' => 'The *Logs* page of *Settings*',
        '/settings/media-table' => 'The *Media Table* page of *Settings*',
        '/settings/metadata' => 'The *Metadata* page of *Settings*',
        '/settings/notifications/*' => 'The *Notifications* page of *Settings*',
        '/settings/scanning' => 'The *Scanning* page of *Settings*',
        '/partials/settings/extension-groups/*' => 'The *Scanning* page of *Settings*',
        '/settings/schedules' => 'The *Schedules* page of *Settings*',
        '/settings/schedules/list' => 'The *Schedules* page of *Settings*',
        '/settings/schedules/backup-card' => 'The *Schedules* page of *Settings*',
        '/settings/script-tasks/*' => 'The *Script Tasks* page of *Settings*',
        '/settings/security' => 'The *Security* page of *Settings*',
        'GET /ui/settings/api-tokens' => 'The *Security* page of *Settings*',
        '/settings/status' => 'The *Status* page of *Settings*',
        '/partials/settings/status-health' => 'The *Status* page of *Settings*',
        '/partials/settings/support-exports/*' => 'The *Status* page of *Settings*',
        '/partials/settings/update' => 'The *Status* page of *Settings*',
        '/settings/subtitles' => 'The *Subtitles* page of *Settings*',
        '/settings/system-schedules/*' => 'The *System Schedules* page of *Settings*',
        '/settings/tags' => 'The *Title Tags* page of *Settings*',
        '/partials/tags/*' => 'The *Title Tags* page of *Settings*',
        '/ui/tags/options' => 'The *Title Tags* page of *Settings*',
        '/ui/tags/delete-preview' => 'The *Title Tags* page of *Settings*',
        '/ui/tags/unlink-preview' => 'The *Title Tags* page of *Settings*',
        '/ui/tags/rules/enable-summary' => 'The *Title Tags* page of *Settings*',
        '/ui/tags/sets/rules' => 'The *Title Tags* page of *Settings*',
        '/settings/task-presets' => 'The *Task Presets* page of *Settings*',
        '/settings/task-presets/list' => 'The *Task Presets* page of *Settings*',
        '/settings/tasks' => 'The *Tasks* page of *Settings*',
        '/settings/tools' => 'The *Media Tools* page of *Settings*',
        '/partials/settings/managed-tools' => 'The *Media Tools* page of *Settings*',
        '/settings/trash' => 'The *Trash* page of *Settings*',
        '/settings/trash/table' => 'The *Trash* page of *Settings*',
        '/settings/trash/empty-count' => 'The *Trash* page of *Settings*',
        '/settings/trash/empty-offline' => 'The *Trash* page of *Settings*',
        '/settings/triggers/*' => 'The *Triggers* page of *Settings*',
        '/partials/settings/backup-list' => 'The *Backups* page of *Settings*',
        '/partials/settings/database-size' => 'The *Database* page of *Settings*',
    ];

    /** What a page was doing for the person. The sentence says that it took long. */
    private const array ACTIONS = [
        // Signing in, and what other apps ask for.
        'POST /login' => 'Signing in',
        'POST /claim' => 'Claiming this install',
        '/logout' => 'Signing out',
        '/plex-provider' => 'Answering a metadata request from *Plex*',
        '/hooks/*' => 'Answering another app that fired a trigger',
        '/api/v1/*' => 'Answering a request to the Tabularr API',

        // Settings.
        'POST /settings/*' => 'Making a change in *Settings*',
        '/settings/{}/save' => 'Saving a change in *Settings*',
        '/settings/connections/upsert' => 'Saving a connection',
        '/settings/connections/delete' => 'Deleting a connection',
        '/settings/connections/clear-data' => 'Starting to clear the data of a connection',
        '/settings/libraries/upsert' => 'Saving a library',
        '/settings/libraries/delete' => 'Deleting a library',
        '/settings/libraries/path/upsert' => 'Saving a library path',
        '/settings/libraries/path/delete' => 'Deleting a library path',
        'POST /settings/schedules/*' => 'Changing a schedule',
        '/settings/task-config/create-version-tag-formats' => 'Creating custom formats in the media managers',
        '/settings/task-presets/import' => 'Importing task presets',
        '/settings/search' => 'Searching the settings',
        '/settings/connections/test' => 'Testing a connection',
        '/settings/connections/detect' => 'Looking for a connection',
        '/settings/connections/rescan' => 'Starting a scan of a connection',
        '/settings/connections/sign-in/*' => 'Signing in to a connection',
        '/settings/connections/reveal-key' => 'Showing an API key',
        '/settings/connections/validate-web-url' => 'Checking the address of a connection',
        '/settings/connections/library-paths' => 'Reading the library paths of a connection',
        '/settings/connections/path-mappings/save' => 'Saving the path mappings',
        '/settings/connections/plex-provider/*' => 'Changing the metadata provider that Tabularr gives *Plex*',
        '/settings/connections/plex-provider/reveal' => 'Showing the address of the metadata provider that Tabularr gives *Plex*',
        '/ui/settings/notifications/*' => 'Changing a notification',
        '/ui/settings/notifications/{}/reveal' => 'Showing a secret of a notification',
        '/ui/settings/triggers/*' => 'Changing a trigger',
        '/ui/settings/triggers/{}/subtitle-manager-webhook' => 'Setting up the webhook of a trigger',
        '/settings/create-directory' => 'Creating a folder',
        '/settings/validate-directory' => 'Checking a folder',
        '/settings/validate-tool' => 'Checking a media tool',
        '/settings/libraries/media-location/*' => 'Starting *Change Media Location*',
        '/settings/libraries/media-location/preview' => 'Reading what *Change Media Location* changes',
        '/settings/libraries/media-location/files-left-behind' => 'Counting the files of a library path',
        '/settings/libraries/media-server-folders' => 'Reading the folders of the media servers',
        '/settings/libraries/reachability' => 'Checking whether the library paths can be reached',
        '/settings/libraries/validate-path' => 'Checking a library path',
        '/settings/libraries/path/title-folders' => 'Reading the folders of a library path',
        '/settings/libraries/path/metadata/*' => 'Reading the metadata settings of a library path',
        '/settings/library-stats/recalculate' => 'Starting to count the library again',
        '/settings/schedules/run-now' => 'Starting a schedule',
        '/settings/task-config/measure-folder-sizes' => 'Starting to measure the size of folders',
        '/settings/task-config/pull-filename-layout' => 'Reading the file name layout of another app',
        '/settings/task-config/version-tag-preview' => 'Drawing a preview of the version tags',
        '/settings/task-presets/import/preview' => 'Reading a file of task presets',
        '/settings/trash/empty' => 'Starting to empty the trash',
        '/settings/trash/find-unrecorded' => 'Starting to look for files in the trash that have no record',
        '/settings/trash/forget' => 'Removing a row of the trash',
        'POST /partials/settings/*' => 'Making a change in *Settings*',
        '/partials/settings/check-update' => 'Checking for an update',
        '/partials/settings/apply-update' => 'Starting an update',
        '/partials/settings/backup-create' => 'Starting to create a backup',
        '/partials/settings/backup-restore/*' => 'Starting to restore a backup',
        '/partials/settings/backup-restore-latest' => 'Starting to restore a backup',
        '/partials/settings/database-optimize' => 'Starting to optimize the database',
        '/partials/settings/install-tool' => 'Starting the installation of a media tool',
        '/partials/settings/import' => 'Importing settings',
        '/partials/settings/support-export' => 'Starting to create a support export',
        '/partials/settings/support-logs-export' => 'Starting to create a support export',
        '/partials/settings/library-list-export' => 'Starting to create a list of the library',
        '/ui/settings/*' => 'Making a change in *Settings*',
        '/ui/settings/export' => 'Exporting the settings',
        '/ui/settings/import' => 'Importing settings',
        '/ui/settings/import/contents' => 'Reading a file of settings',
        '/ui/settings/library-lists/*' => 'Downloading a list of the library',
        '/ui/settings/notifications/{}/test' => 'Testing a notification',
        '/ui/settings/api-tokens/{}/reveal' => 'Showing an API token',
        '/ui/settings/scanning/*' => 'Counting the files that a scan setting changes',
        '/ui/settings/scanning/new-subtitles/list-existing' => 'Listing the existing subtitles on the *New Subtitles* page',
        '/ui/settings/watch-history/save' => 'Starting to save the watch history',
        '/ui/settings/watch-history/{}/restore' => 'Starting to restore the watch history',
        '/ui/settings/watch-history/{}/delete' => 'Deleting a saved watch history',
        '/ui/settings/triggers/{}/app-webhook/*' => 'Setting up the webhook of a trigger',
        '/ui/settings/script-tasks/*' => 'Changing a script task',
        '/ui/settings/script-tasks/check' => 'Starting to check the script tasks',
        '/ui/logs/download' => 'Downloading a log',
        '/ui/opening-rules' => 'Reading which program opens a file',
        '/ui/task-pins/*' => 'Reading or changing the pinned tasks',

        // Setup.
        'POST /setup/*' => 'Saving a step of *Setup*',
        '/setup/connections/discover' => 'Looking for connections',
        '/setup/automation/check' => 'Checking the automation of *Setup*',
        '/setup/first-scan/start' => 'Starting the first scan',
        '/setup/first-scan/estimate' => 'Estimating how long the first scan takes',
        '/setup/libraries/suggestions' => 'Looking for folders that hold media',
        '/libraries/first-scan-notice' => 'Reading the state of the first scan',

        // The media table and what it opens.
        '/media/search' => 'Searching the library',
        '/ui/media/search' => 'Searching the library',
        '/ui/media/search-types' => 'Searching the library',
        '/media/{}/artwork' => 'Loading a poster',
        '/ui/provider-match/poster' => 'Loading a poster',
        '/people/{}/photo' => 'Loading the photo of a person',
        '/ui/icons/*' => 'Loading an icon',
        '/media/{}/detail' => 'Opening the details of a file',
        '/ui/media/{}/detail' => 'Opening the details of a file',
        '/ui/media/{}/file-history' => 'Opening the history of a file',
        '/ui/media/folder-history' => 'Opening the history of a folder',
        '/partials/history/*' => 'Opening the history of a file or a title',
        '/ui/media/selection/*' => 'Reading the selected files',
        '/partials/media-selection/files' => 'Reading the selected files',
        '/ui/media/ask-connections-to-rescan' => 'Starting to ask the connections for a library scan',
        '/ui/media/copy-values' => 'Copying values of the *Media Table*',
        '/ui/media/column-catalog' => 'Reading the columns of the *Media Table*',
        '/ui/media/condition-catalog' => 'Reading the filters of the *Media Table*',
        '/ui/media/filter/distinct-values' => 'Reading the values of a filter',
        '/ui/value-catalogs' => 'Reading the values of a filter',
        '/ui/media/style-range' => 'Reading the values of a style',
        '/partials/style-deco-preview' => 'Drawing a preview of a style',
        '/ui/media/column-presets/*' => 'Changing a column preset',
        '/ui/media/column-presets/export' => 'Exporting a column preset',
        '/ui/media/filter-presets/*' => 'Changing a filter preset',
        '/ui/media/filter-presets/export' => 'Exporting a filter preset',
        '/ui/media/style-presets/*' => 'Changing a style preset',
        '/ui/media/style-presets/export' => 'Exporting a style preset',
        '/ui/media/rename-presets/*' => 'Changing a rename preset',
        '/ui/media/presets/*' => 'Reading the presets',
        '/ui/media/presets/online/*' => 'Reading shared presets on the internet',
        '/ui/media/scan-path' => 'Starting a library scan',
        '/ui/libraries' => 'Reading the libraries',
        '/ui/libraries/*' => 'Starting a task for a library',
        '/ui/libraries/reread-names' => 'Reading the file names of a library again',
        '/ui/libraries/purge-albums-without-media/preview' => 'Counting what a purge removes',
        '/ui/libraries/purge-emptied-titles/preview' => 'Counting what a purge removes',
        '/ui/libraries/purge-orphaned/preview' => 'Counting what a purge removes',
        '/ui/libraries/scan-all' => 'Starting a library scan',
        '/ui/libraries/scan-folders' => 'Starting a library scan',
        '/ui/libraries/scan-library' => 'Starting a library scan',
        '/ui/libraries/refresh-mediainfo' => 'Starting to read MediaInfo',
        '/ui/libraries/verify-path' => 'Checking a library path',
        '/partials/library-panel/*' => 'Counting the library',
        '/partials/library-stats/*' => 'Counting the library',
        '/partials/folder-picker/*' => 'Listing folders',
        '/partials/path-nav/*' => 'Reading the folders of the path bar',
        '/partials/path-nav/tags/pin' => 'Pinning or unpinning a tag of the path bar',
        '/ui/path-nav/*' => 'Reading the folders of the path bar',
        '/partials/path-lists/*' => 'Reading the saved paths',
        'POST /partials/path-lists/*' => 'Changing the saved paths',
        '/ui/work-folders/check' => 'Checking a folder',
        '/partials/internal-xml/*' => 'Reading the MediaInfo of a file',
        '/partials/cli-viewer/*' => 'Reading the MediaInfo of a file',
        '/ui/files/{}/mediainfo' => 'Reading the MediaInfo of a file',
        '/ui/files/{}/trashed-mediainfo' => 'Reading the MediaInfo of a file',
        '/ui/staged/{}/outputs/{}/mediainfo' => 'Reading the MediaInfo of a file',
        '/ui/trash-copies/{}/mediainfo' => 'Reading the MediaInfo of a file',
        '/ui/desktop/open' => 'Opening a file in another program',
        '/ui/files/{}/download' => 'Downloading a file',
        '/ui/files/{}/serve' => 'Opening a file',
        '/ui/files/{}/trashed-serve' => 'Opening a file',
        '/ui/staged/{}/outputs/{}/serve' => 'Opening a file',
        '/ui/trash-copies/{}/serve' => 'Opening a file',
        '/ui/files/{}/restore' => 'Starting to restore a file from the trash',
        '/ui/trash-copies/{}/restore' => 'Starting to restore a file from the trash',
        '/partials/files/*' => 'Comparing two files',
        '/partials/files/{}/subtitle-tracks/compare' => 'Comparing two subtitles',

        // A title.
        '/title/{}/detail' => 'Opening the details of a title',
        '/partials/title/*' => 'Opening the details of a title',
        '/ui/title-by-path' => 'Opening the details of a title',
        '/partials/title/{}/edit' => 'Opening the dialog that edits a title',
        '/partials/title/{}/rematch' => 'Opening the matches of a title',
        '/partials/title/{}/provider-match' => 'Opening the matches of a title',
        '/partials/title/{}/metadata-locks' => 'Reading the metadata locks of a title',
        '/partials/title/{}/episode-compare' => 'Comparing the episodes of a series',
        '/partials/title/{}/choose-episodes' => 'Comparing the episodes of a series',
        '/partials/title/{}/server-shows-wrong' => 'Comparing the episodes of a series',
        '/ui/title/{}/episode-compare.csv' => 'Downloading a comparison of episodes',
        '/partials/title/{}/episode-orders' => 'Reading the episode orders of a series',
        '/partials/title/{}/episode-order-card' => 'Reading the episode orders of a series',
        '/ui/episode-orders/listed' => 'Reading the episode orders of a series',
        '/partials/title/{}/set-episode-order/*' => 'Reading the episodes for *Set Episode Order*',
        '/partials/set-episode-order/*' => 'Reading the episodes for *Set Episode Order*',
        '/ui/title/{}/set-episode-order.csv' => 'Downloading the episodes of *Set Episode Order*',
        '/ui/title/{}/set-episode-order/*' => 'Reading the episodes for *Set Episode Order*',
        '/ui/set-episode-order/*' => 'Setting an episode order',
        '/ui/set-episode-order/check' => 'Reading the episodes for *Set Episode Order*',
        '/ui/set-episode-order/forget' => 'Reading the episodes for *Set Episode Order*',
        '/ui/set-episode-order/new-orders' => 'Starting *Look for New Orders*',
        '/partials/title/{}/reorder-files' => 'Reading the files for *Reorder Files*',
        '/ui/title/{}/reorder-files' => 'Starting *Reorder Files*',
        '/partials/title/{}/rename-in-sonarr' => 'Reading the file names from *Sonarr*',
        '/ui/title/{}/rename-in-sonarr' => 'Starting to rename files in *Sonarr*',
        '/ui/title/{}/*' => 'Changing a title',
        '/ui/title/{}/tags/*' => 'Changing the tags of a title',
        '/ui/title/{}/provider-match/*' => 'Changing the match of a title',
        '/ui/title/{}/episode-orders/*' => 'Changing the episode orders of a series',
        '/ui/title/{}/episode-orders/fetch' => 'Fetching the episode orders of a series',
        '/ui/title/{}/plexmatch/*' => 'Starting to change the *.plexmatch* file of a title',
        '/ui/title/{}/episode-panels/*' => 'Starting a task for a series',
        '/ui/title/{}/metadata-locks/unlock' => 'Starting to unlock the metadata of a title',
        '/ui/title-folder-choices/*' => 'Changing a choice about the folders of a title',
        '/ui/wrong-episodes/*' => 'Showing a hidden episode again',
        '/ui/metadata-matches/*' => 'Downloading a list of *Metadata Matches*',
        '/ui/metadata-matches/search-missing' => 'Starting a search for missing matches',

        // The dialogs of the context menu.
        '/partials/ctx-dialog/bulk-rename/*' => 'Reading the new file names',
        '/partials/ctx-dialog/rename' => 'Reading the new file names',
        '/partials/ctx-dialog/path-operation/fitted-name' => 'Reading the new file names',
        '/partials/ctx-dialog/copy/*' => 'Reading the files to copy',
        '/partials/ctx-dialog/move/*' => 'Reading the files to move',
        '/partials/ctx-dialog/trash/*' => 'Reading the files to move to the trash',
        '/partials/ctx-dialog/edit-tracks/*' => 'Reading the tracks of the selected files',
        '/partials/ctx-dialog/edit-tracks/presets/*' => 'Changing a track preset',
        '/partials/ctx-dialog/edit-tracks/preset-builder/*' => 'Reading a track preset',
        '/partials/ctx-dialog/edit-tracks/title-formats/*' => 'Changing a title format',
        '/partials/ctx-dialog/metadata-choices/*' => 'Reading the metadata choices of a title',
        '/partials/ctx-dialog/metadata-matches' => 'Opening the matches of a title',
        '/partials/ctx-dialog/release-info/*' => 'Reading the release details of a file',
        '/partials/ctx-dialog/upload' => 'Opening the dialog that uploads files',
        '/ui/upload/*' => 'Uploading files',
        '/ui/upload/conflicts' => 'Checking the files to upload',
        '/ui/upload/{}/cancel' => 'Canceling an upload',
        '/ui/import' => 'Starting to import files',
        '/ui/import/preview' => 'Reading the files to import',

        // The player and the subtitles.
        '/ui/files/{}/stream' => 'Starting the video player',
        '/ui/files/{}/hls/{}/probe' => 'Starting the video player',
        '/ui/staged/{}/outputs/{}/hls/{}/probe' => 'Starting the video player',
        '/ui/trash-copies/{}/hls/{}/probe' => 'Starting the video player',
        '/ui/files/{}/hls/{}/{}' => 'Loading the next part of a video in the player',
        '/ui/staged/{}/outputs/{}/hls/{}/{}' => 'Loading the next part of a video in the player',
        '/ui/trash-copies/{}/hls/{}/{}' => 'Loading the next part of a video in the player',
        '/ui/hls/stop-all' => 'Stopping the video players',
        '/ui/files/{}/subtitles' => 'Reading the subtitles of a video',
        '/ui/files/{}/subtitle-vtt' => 'Reading the subtitles of a video',
        '/ui/files/{}/embedded-subtitle' => 'Reading the subtitles of a video',
        '/ui/staged/{}/outputs/{}/subtitles' => 'Reading the subtitles of a video',
        '/ui/staged/{}/outputs/{}/subtitle-vtt' => 'Reading the subtitles of a video',
        '/ui/staged/{}/outputs/{}/embedded-subtitle' => 'Reading the subtitles of a video',
        '/ui/trash-copies/{}/embedded-subtitle' => 'Reading the subtitles of a video',
        '/partials/subtitles/*' => 'Reading a subtitle for *Edit Subtitles*',
        '/partials/subtitles/preview/*' => 'Drawing a preview of a subtitle',
        '/partials/subtitles/tree' => 'Listing subtitle files',
        '/partials/subtitles/step/*' => 'Preparing a change to a subtitle',
        '/ui/subtitles/*' => 'Reading a subtitle for *Edit Subtitles*',
        '/ui/subtitles/apply/*' => 'Saving a subtitle',
        '/ui/subtitles/apply/{}/check' => 'Checking a subtitle before it is saved',
        '/ui/subtitles/received/*' => 'Uploading a subtitle',
        '/ui/subtitles/received/{}/analyze' => 'Reading an uploaded subtitle',
        '/ui/subtitles/received/discard' => 'Removing an uploaded subtitle',
        'DELETE /ui/subtitles/received/{}' => 'Removing an uploaded subtitle',
        '/ui/subtitles/waveform' => 'Reading the sound of a video for its waveform',
        '/ui/timeline/*' => 'Reading the timeline of a video',

        // New subtitles and staged files.
        '/ui/new-subtitles/*' => 'Making a change on the *New Subtitles* page',
        '/ui/new-subtitles/trash-dialog' => 'Opening the dialog that deletes subtitle files',
        '/ui/new-subtitles/counts' => 'Reading the *New Subtitles* page',
        '/ui/new-subtitles/facts' => 'Reading the *New Subtitles* page',
        '/ui/new-subtitles/selection' => 'Reading the *New Subtitles* page',
        '/partials/new-subtitles/requests/{}/compare' => 'Comparing two subtitles',
        '/partials/staged/*' => 'Comparing a staged file with its original',
        '/partials/staged/{}/outputs/{}/subtitle-tracks/compare' => 'Comparing two subtitles',
        '/ui/items/staged/*' => 'Reading a staged file',
        '/ui/staged/accept' => 'Starting to accept staged files',
        '/ui/staged/reject' => 'Rejecting staged files',
        '/ui/staged/rejections' => 'Reading the rejected files',
        '/ui/staged/rerun-options' => 'Reading the options of a task',
        '/ui/staged/rerun' => 'Starting a task again',

        // Tasks.
        AppDestination::Tasks->value . '/launch' => 'Starting a task',
        '/ui/tasks/launch' => 'Starting a task',
        '/partials/task-file-card/*' => 'Opening a task run',
        '/partials/task-monitor/*' => 'Opening a task run',
        '/partials/task-paths/*' => 'Opening a task run',
        '/partials/tasks/*' => 'Opening a task run',
        '/partials/task-log/*' => 'Opening the log of a task run',
        '/ui/tasks/{}/*' => 'Opening a task run',
        '/ui/tasks/{}/cancel' => 'Canceling a task run',
        '/ui/tasks/{}/retry' => 'Starting a task again',
        '/ui/tasks/{}/run-for-real' => 'Starting a task',
        '/ui/tasks/{}/export' => 'Downloading the results of a task run',
        '/ui/tasks/{}/undo-lock' => 'Starting to undo what a task run changed',
        '/ui/tasks/{}/undo-rename' => 'Starting to undo what a task run changed',
        '/ui/tasks/live-notices/nfo-schedule' => 'Adding a schedule',
        '/ui/tasks/{}/allow-again' => 'Allowing a task to change a file again',
        '/ui/tasks/bulk-delete' => 'Deleting task runs',
        '/ui/tasks/bulk-review' => 'Marking task runs as reviewed',
        '/ui/tasks/bulk-status' => 'Reading the state of task runs',
        '/ui/tasks/active-cards' => 'Reading the tasks that run now',
        '/ui/tasks/scan-state' => 'Reading whether a library scan runs',
        '/ui/tasks/target-notices' => 'Preparing the dialog that starts a task',
        '/partials/task-picker-modal' => 'Preparing the dialog that starts a task',
        '/partials/task-picker-preset-bar' => 'Preparing the dialog that starts a task',
        '/ui/media/task-definitions' => 'Reading the list of tasks',
        '/ui/tasks/presets' => 'Reading the task presets',
        '/ui/tasks/presets/*' => 'Changing a task preset',
        '/ui/tasks/presets/export' => 'Exporting task presets',
        '/ui/developer/*' => 'Scoring a match again',

        // Title tags.
        '/ui/tags/*' => 'Changing the title tags',
        '/ui/tags/import' => 'Importing title tags',
        '/ui/tags/sets/import' => 'Importing title tags',
        '/ui/tags/sets/preview' => 'Reading a file of title tags',
        '/ui/tags/export' => 'Exporting the title tags',
        '/ui/tags/sets/export' => 'Exporting the title tags',
        '/ui/tags/sync/*' => 'Changing how title tags sync with a connection',
        '/ui/tags/sync/{}/preview' => 'Reading what a sync of title tags changes',
        '/ui/tags/sync/{}/read' => 'Starting to read the tags of a connection',
        '/ui/tags/sync/{}/run' => 'Starting to sync title tags with a connection',
        '/ui/tags/rules/preview' => 'Counting the titles of a tag rule',
        '/ui/tags/rules/run' => 'Starting the tag rules',

        // Tabularr itself.
        '/ui/help/*' => 'Opening the help',
        '/partials/shortcut-help' => 'Opening the keyboard shortcuts',
        '/notices/*' => 'Hiding or showing a tip',
        '/ui/session/csrf-token' => 'Renewing the session of an open page',
        '/ui/system/backups' => 'Reading the backups',
        '/ui/system/backups/create' => 'Creating a backup',
        '/ui/system/backups/restore' => 'Starting to restore a backup',
        '/ui/system/backups/{}/download' => 'Downloading a backup',
        '/ui/system/memory' => 'Reading the memory in use',
        '/partials/mem-widget-panel' => 'Reading the memory in use',
        '/ui/system/memory/release' => 'Releasing memory',
        '/ui/system/power/*' => 'Stopping or restarting Tabularr',
        '/ui/system/support-exports/*' => 'Downloading a support export',
    ];

    /**
     * The requests nobody waits for: a program's check whether Tabularr runs, and what a page sends
     * without showing that it waits, such as the stop that a closed player leaves behind. A slow one
     * keeps its line in the log and writes no Events row.
     *
     * @var list<string>
     */
    private const array NOBODY_WAITS = [
        '/api/health',
        '/api/v1/openapi.json',
        '/migration-status',
        '/ui/system/tray-activity',
        '/ui/system/memory/idle-release',
        '/ui/system/presence',
        '/ui/session/live-updates-token',
        '/partials/topbar-alerts',
        '/partials/topbar-health',
        '/partials/topbar-task-count',
        '/partials/mem-summary',
        '/partials/scan-activity',
        '/partials/scan-button',
        '/partials/tasks/live-notices',
        '/ui/tasks/{}/log-tail',
        '/ui/media/remembered-state',
        '/ui/media/disk-check',
        '/ui/media/field-population',
        '/ui/media/table-sort/end',
        '/ui/path-lists/recent/add',
        '/ui/player/video-transcode',
        '/ui/subtitles/waveform/release',
        '/ui/tags/panel-visibility',
        '/ui/media/presets/browse/yours/drop',
        '/ui/media/presets/online/saved',
        '/ui/settings/triggers/{}/url-copied',
        '/settings/events/native-title',
        '/setup/live',
        '/ui/files/{}/hls/{}/alive',
        '/ui/files/{}/hls/{}/stop',
        '/ui/staged/{}/outputs/{}/hls/{}/alive',
        '/ui/staged/{}/outputs/{}/hls/{}/stop',
        '/ui/trash-copies/{}/hls/{}/alive',
        '/ui/trash-copies/{}/hls/{}/stop',
    ];

    /**
     * Every key split at its slashes, with its sentence, or null for one nobody waits for.
     *
     * @var list<array{method: string, parts: list<string>, below: bool, rank: int, sentence: ?string}>|null
     */
    private static ?array $keys = null;

    /** The sentence the Events row of a slow request says, or null when nobody waits for it. */
    public static function sentence(string $method, string $path): ?string
    {
        $key = self::keyOf($method, $path);

        // Every registered route has a name, so only an address that no route serves comes here.
        return $key === null ? 'Answering an address that Tabularr does not have took longer than expected.' : $key['sentence'];
    }

    /** Whether the route has a name here, or is listed as one nobody waits for. */
    public static function knows(string $method, string $path): bool
    {
        return self::keyOf($method, $path) !== null;
    }

    /** @return array{method: string, parts: list<string>, below: bool, rank: int, sentence: ?string}|null */
    private static function keyOf(string $method, string $path): ?array
    {
        $method = strtoupper($method) === 'HEAD' ? 'GET' : strtoupper($method);
        $parts = self::partsOf($path);
        $best = null;
        foreach (self::$keys ??= self::read() as $key) {
            if ($best !== null && $key['rank'] <= $best['rank']) {
                continue;
            }
            if (self::fits($key, $method, $parts)) {
                $best = $key;
            }
        }

        return $best;
    }

    /**
     * @param array{method: string, parts: list<string>, below: bool, rank: int, sentence: ?string} $key
     * @param list<string> $parts
     */
    private static function fits(array $key, string $method, array $parts): bool
    {
        if ($key['method'] !== '' && $key['method'] !== $method) {
            return false;
        }
        if ($key['below'] ? count($parts) < count($key['parts']) : count($parts) !== count($key['parts'])) {
            return false;
        }

        return array_all($key['parts'], static fn(string $part, int $index): bool => $part === '{}' || $part === $parts[$index]);
    }

    /** @return list<array{method: string, parts: list<string>, below: bool, rank: int, sentence: ?string}> */
    private static function read(): array
    {
        $keys = [];
        foreach (self::PAGES as $key => $name) {
            $keys[] = self::split($key, NameMark::fromStars($name . ' took longer than expected to respond.'));
        }
        foreach (self::ACTIONS as $key => $doing) {
            $keys[] = self::split($key, NameMark::fromStars($doing . ' took longer than expected.'));
        }
        foreach (self::NOBODY_WAITS as $key) {
            $keys[] = self::split($key, null);
        }

        return $keys;
    }

    /** @return array{method: string, parts: list<string>, below: bool, rank: int, sentence: ?string} */
    private static function split(string $key, ?string $sentence): array
    {
        $space = strpos($key, ' ');
        $method = $space === false ? '' : substr($key, 0, $space);
        $path = $space === false ? $key : substr($key, $space + 1);
        $below = str_ends_with($path, '/*');
        $parts = self::partsOf($below ? substr($path, 0, -2) : $path);
        $open = count(array_keys($parts, '{}', true));
        $rank = count($parts) * 1000 - $open * 10 + ($below ? 0 : 2) + ($method !== '' ? 1 : 0);

        return ['method' => $method, 'parts' => $parts, 'below' => $below, 'rank' => $rank, 'sentence' => $sentence];
    }

    /** @return list<string> */
    private static function partsOf(string $path): array
    {
        return explode('/', trim($path, '/'));
    }
}
