<?php

declare(strict_types=1);

namespace App\Web\Config;

/**
 * Other words a reader types for a setting, which its label and its description do not hold.
 *
 * Each list belongs to one entry of {@see \App\Web\Services\SettingsSearchIndex}, named by its
 * page and its key, and `SettingsSearchKeywordsTest` refuses a key the index no longer has. A
 * keyword is another name for the same thing, the name Sonarr, Radarr, Plex, Jellyfin, or Emby
 * gives it, or a misspelling common enough to matter. It ranks below a label match. A name is
 * written as people write it, and the search matches without regard to case.
 */
final class SettingsSearchKeywords
{
    /** @var array<string, array<string, list<string>>> Page slug, then entry key, then its keywords. */
    public const array KEYWORDS = [
        'media-table' => [
            'appearance' => ['look', 'layout'],
            'ui.table_grid_lines' => ['borders', 'cell lines'],
            'ui.table_thin_scrollbars' => ['scroll bar', 'scrollbar width'],
            'ui.table_row_checkboxes' => ['tick boxes', 'select rows', 'multi select'],
            'ui.table_natural_sort' => ['alphanumeric sort', 'number order', 'human sort'],
            'ui.posters_card_size' => ['thumbnail size', 'card size', 'tile size'],
            'ui.default_sort_field' => ['sort order', 'order by'],
            'ui.default_sort_direction' => ['ascending', 'descending', 'sort order'],
            'ui.default_view_mode' => ['grid view', 'poster view', 'list view', 'tree view', 'cards'],
            'ui.default_library' => ['start library', 'home library', 'all libraries shows the files of every library'],
            'ui.default_style_presets' => ['none', 'starts with no styles applied'],
            'ui.default_filter_preset' => ['no preset', 'applies no filter preset'],
            'ui.folder_row_style' => ["folder's name"],
            'detail-panel' => ['side panel'],
            'ui.show_poster_in_detail' => ['cover art', 'artwork', 'thumbnail'],
            'ui.show_banner_in_detail' => ['fanart', 'backdrop', 'background art', 'banner'],
            'ui.media_panel_ratings' => ['imdb rating', 'rotten tomatoes', 'score'],
            'ui.media_panel_ids' => ['imdb id', 'tvdb id', 'tmdb id', 'external ids'],
            'ui.check_file' => ['missing files', 'file exists'],
            'ui.bulk_rename_confirm_threshold' => ['mass rename', 'rename many'],
            'ui.top_search_all_libraries' => ['global search', 'search all libraries'],
            'path_nav.recent_paths_max' => ['recent folders', 'history of folders'],
            'path_nav.favorites_max' => ['favorites', 'bookmarks'],
            'ui.tree_double_click_navigate' => ['double-click', 'open folder'],
            'path-translation' => ['path mapping', 'remote path mapping', 'mapped drive', 'network drive', 'unc path', 'mount', 'smb share'],
            'media_table.client_filesystem' => ['windows paths', 'mac paths', 'linux paths', 'backslash'],
            'ui.path_display' => ['client paths', 'server paths', 'path style'],
            'transcode_dir' => ['transcoder temporary directory', 'transcoding temp', 'transcode path', 'transcoding'],
            'ui.player_video_transcode' => ['transcoding', 'unsupported codec', 'hevc in browser', 'direct play'],
            'ui.player_transcode_resolution' => ['transcoder quality', 'resolution', 'transcoding quality', 'bitrate'],
            'ui.player_bitmap_subtitle_mode' => ['pgs subtitles', 'vobsub', 'image subtitles', 'subtitels', 'subs'],
            'ui.player_default_volume' => ['sound level', 'audio volume', 'loudness'],
            'performance' => ['speed', 'slow'],
            'ui.library_stats_ttl_minutes' => ['recalculate'],
            'ui.online_presets' => ['download presets', 'shared presets'],
        ],
        'libraries' => [
            'libraries.add' => ['root folder', 'media folder', 'library folder', 'new library', 'add folder'],
            'work-folders' => ['outside library'],
        ],
        'scanning' => [
            'library.new_paths_read_nfo' => ['kodi', 'new library path', 'new path', 'nfo for new paths'],
            'library.allow_nfo_writing' => ['kodi', 'stop writing nfo', 'read only nfo', 'never change nfo', 'sidecar metadata'],
            'skip_hidden' => ['dot files', 'dotfiles', 'hidden files', 'hidden folders', '.files'],
            'library.exclude.ignore_patterns' => ['exclude folder', 'ignore folder', 'ignore files', 'skip folder', 'blacklist', 'blocklist'],
            'library.exclude.ignore_extensions' => ['ignore extensions', 'skip file types'],
            'library.index.only_extensions' => ['file types', 'video extensions', 'file extensions'],
            'watcher' => ['real time monitoring', 'realtime monitoring', 'scan my library automatically', 'partial scan', 'inotify', 'file watcher', 'detect changes', 'auto scan'],
            'media-servers' => ['refresh plex', 'refresh jellyfin', 'refresh emby', 'notify media server', 'library refresh'],
            'enrichment' => ['metadata enrichment'],
            'library.enrich.only_extensions' => ['metadata enrichment', 'enrich'],
            'library.exclude.no_enrich_extensions' => ['metadata enrichment', 'not enriched'],
            'library.exclude.no_enrich_patterns' => ['metadata enrichment', 'not enriched'],
            'scan.detailed_mediainfo' => ['metadata enrichment'],
            'scan.parallel_enrichment' => ['parallel enrichment'],
            'scan.parallel_enrichment_processes' => ['parallel enrichment processes'],
            'mediainfo_workers' => ['analyse video files', 'analyze video files', 'probe'],
            'library.bulk_delete_guard_percent' => ['mass delete', 'bulk delete protection', 'delete protection'],
        ],
        'connections' => [
            'connections' => ['Sonarr', 'Radarr', 'Lidarr', 'Plex', 'Jellyfin', 'Emby', 'sonnar', 'raddar', 'jelyfin', 'media server', 'api key', 'server url', 'plex token', 'remote path mapping'],
            'connections.add' => ['new connection', 'add server', 'add sonarr', 'add radarr', 'add plex', 'add jellyfin', 'add emby'],
        ],
        'metadata' => [
            'title-matching' => ['wrong episode', 'mismatched episode', 'episode guard', 'match by name'],
            'metadata.source_precedence' => ['metadata order', 'source order', 'local metadata', 'prefer local metadata', 'nfo', 'kodi'],
            'metadata.field_precedence' => ['per field', 'release date source', 'imdb id'],
            'metadata-providers' => ['TMDB', 'TVDB', 'TheMovieDB', 'TheTVDB', 'the movie database'],
            'metadata.provider_language' => ['metadata language', 'langauge', 'locale'],
            'metadata.certification_country' => ['content rating', 'age rating', 'mpaa', 'parental rating'],
            'metadata.use_original_title' => ['foreign title', 'native title'],
            'plex_provider.enabled' => ['plex agent', 'custom metadata agent', 'metadata agent', 'plex provider'],
            'plex_provider.add' => ['plex agent', 'connect to plex'],
            'plex_provider.host' => ['plex host', 'plex address', 'docker address', 'container address'],
        ],
        'tags' => [
            'tags.import' => ['import tags', 'tags from sonarr', 'tags from radarr'],
            'tags.export' => ['export tags'],
            'tags.new' => ['create tag', 'add tag', 'labels'],
            'tags.view.rules' => ['autotag', 'rules for tags', 'tag rules', 'tagging rules', 'automatic tags', 'automatic tagging', 'auto tags', 'rule based tags', 'sonarr auto tagging', 'radarr auto tagging', 'starter rules', 'rule templates', 'example rules'],
            'tags.view.sets' => ['import tag set', 'export tag set', 'shared tags', 'share tags', 'tag presets'],
        ],
        'file-naming' => [
            'naming-formats' => ['filename format', 'rename format', 'filename layout', 'folder format'],
            'library.sonarr_episode_filename_layout' => ['episode naming'],
            'library.sonarr_daily_episode_format' => ['daily format'],
            'library.sonarr_anime_episode_format' => ['anime format'],
            'library.sonarr_series_folder_format' => ['series folder name', 'title folder'],
            'library.sonarr_season_folder_format' => ['season folder name'],
            'library.radarr_movie_filename_layout' => ['movie naming'],
            'library.radarr_movie_folder_format' => ['movie folder name', 'title folder'],
            'library.long_names' => ['long filenames', 'filename too long', 'path too long', 'file name longer than that'],
            'library.windows_path_limit' => ['max path', '260 characters', 'path length', 'long paths'],
            'version-tag' => ['version number', 'v1 tag', 'reencode tag'],
        ],
        'trash' => [
            'trash_dir' => ['recycle bin', 'recycling bin', 'recyclebin', 'deleted files', 'trash directory'],
            'tasks.trash.retention_days' => ['recycling bin cleanup', 'empty trash automatically', 'delete after days'],
            'trash.empty' => ['purge trash', 'clear trash', 'delete permanently'],
            'tasks.trash.size_warning_gb' => ['trash size', 'disk space'],
        ],
        'tasks' => [
            'tasks.defaults' => ['task defaults'],
            'schedules.run_missed_on_startup' => ['catch up'],
            'tasks.default_check_file_use' => ['file in use', 'locked file', 'still downloading', 'being copied'],
            'tasks.file_use.processing_scope' => ['Tdarr', 'Unmanic'],
            'tasks.default_rename_in_media_manager' => ['rename in sonarr', 'rename in radarr'],
            'tasks.hard_link_policy' => ['hardlinks', 'hard links', 'use hardlinks instead of copy', 'seeding'],
            'tasks.max_parallel_workers' => ['concurrent tasks', 'parallel tasks', 'simultaneous', 'threads'],
            'temp_dir' => ['temp directory', 'temporary folder', 'scratch folder', 'cache path', 'tmp'],
            'transfer.verify_full_hash' => ['checksum', 'verify copy', 'hash check'],
            'tasks.alert_on_failure' => ['failed task', 'task failure notification'],
            'tasks.prune.enabled' => ['delete old tasks', 'cleanup task history', 'clean up results'],
            'history' => ['task log'],
        ],
        'subtitles' => [
            'subtitles.strings_to_keep' => ['always keep', 'whitelist', 'allow list', 'subtitle ads', 'clean subtitles'],
            'subtitles.strings_to_remove' => ['always remove', 'blacklist', 'block list', 'subtitle ads', 'clean subtitles'],
        ],
        'task-presets' => [
            'task-presets' => ['saved tasks', 'task templates'],
        ],
        'script-tasks' => [
            'script-tasks' => ['custom script', 'run script', 'bash script', 'powershell'],
            // The names of the list too, because an install with script tasks off draws these steps in its place.
            'turn-on' => ['enable scripts', 'custom script', 'run script', 'bash script', 'powershell'],
        ],
        'schedules' => [
            'user-schedules' => ['cron', 'scheduled tasks', 'recurring task', 'timer'],
            'schedules.add' => ['new schedule', 'schedule a task'],
        ],
        'triggers' => [
            'triggers' => ['webhook', 'on import', 'on download', 'custom script', 'connect'],
            'triggers.add' => ['new webhook', 'add webhook'],
        ],
        'general' => [
            'updates.channel' => ['branch', 'beta', 'nightly', 'develop', 'update branch'],
            'general.theme' => ['dark mode', 'light mode', 'night mode', 'colors', 'thme'],
            'ui.title_tag_style' => ['tag colors'],
            'ui.thin_scrollbars' => ['scroll bar', 'scrollbar width'],
            'ui.mediainfo_friendly_labels' => ['codec names', 'friendly names'],
            'general.date_format' => ['date format', '24 hour clock', '12 hour clock', 'am pm', 'relative dates', 'short date format', 'time format'],
            'general.timezone' => ['time zone', 'timzone', 'utc', 'tz'],
            'server.app_address' => ['app address', 'external url', 'public url', 'base url', 'url base', 'custom server access url', 'published server uri', 'hostname', 'domain', 'port'],
            'install.data_dir' => ['appdata', 'config folder', 'config.json', 'data directory', 'tabularr_data_dir'],
            'memory' => ['ram', 'memory usage'],
            'library_read_only' => ['read only', 'safe mode', 'no writes', 'protect files'],
            'tasks.default_finished_output' => ['task settings', 'default run options', 'run options', 'auto accept', 'install', 'approve new files', 'review before replacing', 'keep the original'],
            'web-server' => ['frankenphp', 'caddy'],
            'server.worker_count' => ['threads', 'concurrency'],
        ],
        'keyboard' => [
            'page-navigation' => ['shortcuts', 'hotkeys', 'keybindings', 'key bindings', 'keyboard shortcuts'],
            'keyboard.help.shortcuts' => ['hotkeys', 'keybindings', 'cheat sheet'],
            'keyboard.files.trash' => ['delete key'],
        ],
        'desktop' => [
            'desktop.keep_running' => ['minimize to tray', 'system tray', 'tray', 'close to tray', 'background'],
            'desktop.start_at_sign_in' => ['start on boot', 'launch at login', 'autostart', 'run at startup', 'startup'],
            'default-apps' => ['open with', 'default program', 'file association', 'external player'],
            'your-apps' => ['external player', 'vlc', 'mpv', 'open in app'],
        ],
        'security' => [
            'security_authentication_method' => ['login', 'log in', 'sign in', 'forms login', 'basic auth', 'disable login', 'pasword'],
            'security_authentication_required' => ['disabled for local addresses', 'local addresses', 'no login on lan'],
            'security.password' => ['change password', 'pasword', 'passwd'],
            'security.username' => ['user name', 'login name', 'account'],
            'api-tokens' => ['api key', 'apikey', 'access token'],
            'security.new_token' => ['api key', 'new api key', 'generate key'],
            'security_trusted_proxies' => ['reverse proxy', 'proxy', 'nginx', 'traefik', 'cloudflare', 'known proxies', 'x-forwarded-for'],
            'security_allowed_networks' => ['ip whitelist', 'ip allowlist', 'lan networks', 'remote ip address filter', 'subnet'],
            'security_network_access' => ['remote access', 'local network', 'lan only', 'internet access'],
            'security_allowed_host_names' => ['hostname', 'host header', 'domain'],
            'security_api_allowed_origins' => ['cors'],
            'security_certificate_validation' => ['ssl', 'https', 'self-signed', 'tls'],
            'security.session_idle_minutes' => ['session timeout', 'auto logout', 'log out after'],
            'security.remember_me_days' => ['stay signed in', 'keep me logged in'],
            'server.listen' => ['bind address', 'listen address', 'port'],
        ],
        'notifications' => [
            'targets' => ['discord', 'slack', 'telegram', 'pushover', 'ntfy', 'gotify', 'webhook', 'push notification', 'connect', 'alerts'],
            'notifications.add' => ['add discord', 'add webhook', 'new notification'],
        ],
        'tools' => [
            'executables' => ['binary path', 'tool path'],
            'tools.mkvmerge_path' => ['mkvtoolnix'],
            'tools.mkvextract_path' => ['mkvtoolnix'],
            'tools.mkvpropedit_path' => ['mkvtoolnix'],
            'tools.dovi_tool_path' => ['dolby vision'],
            'tools.tesseract_path' => ['ocr', 'image-based subtitles', 'picture subtitles', 'pgs'],
            'tools.sherpa_onnx_vad_path' => ['speech language model', 'speech'],
            'tools.sherpa_onnx_language_id_path' => ['speech language model', 'spoken language'],
            'external-tools' => ['installed tools', 'missing tools', 'tool version'],
        ],
        'database' => [
            'database.optimize' => ['vacuum', 'compact database', 'shrink database', 'integrity check'],
            'database.purge_orphans' => ['clean bundles', 'orphans', 'stale entries', 'missing files cleanup'],
            'database.remove_empty_titles' => ['clean up titles'],
            'database.directory' => ['database location', 'database path', 'db folder', 'sqlite'],
            'library_cache_size_mb' => ['database cache size', 'sqlite cache'],
            'storage' => ['database size', 'disk usage'],
        ],
        'backups' => [
            'db_backup_dir' => ['backup directory', 'backup location', 'backup path'],
            'backups.retention_count' => ['backup retention', 'keep backups', 'backups to keep'],
            'backups.create' => ['backup now', 'back up now', 'manual backup'],
            'backups.restore_latest' => ['restore backup', 'roll back', 'rollback'],
            'backups.recurring' => ['scheduled backup', 'automatic backup', 'backup interval', 'backup every'],
            'backups.settings_file' => ['export settings', 'import settings', 'migrate settings', 'move to another computer', 'settings backup'],
            'watch-history' => ['watched status', 'play state', 'played', 'viewed', 'seen'],
            'library-lists' => ['csv', 'library export', 'list of files'],
        ],
        'system-schedules' => [
            'system-schedules' => ['scheduled tasks', 'butler', 'maintenance tasks', 'housekeeping'],
        ],
        'status' => [
            'status.health' => ['problems', 'warnings', 'system health', 'diagnostics'],
            'storage' => ['disk space', 'free space', 'drive space'],
            'updates.checks' => ['check for updates', 'auto update'],
            'version' => ['about version', 'build'],
        ],
        'events' => [
            'history' => ['activity', 'audit log', 'event log'],
        ],
        'logs' => [
            'minimum_log_level' => ['debug logging', 'verbose logging', 'trace', 'log verbosity'],
            'logs.directory' => ['log directory', 'log location', 'log path'],
            'logs.support_logs' => ['app log'],
            'logs.support_export' => ['support bundle', 'diagnostics', 'bug report', 'zip logs'],
            'logs.files' => ['view logs', 'log viewer', 'download logs'],
        ],
        'about' => [
            'thanks' => ['credits', 'acknowledgements'],
            'about.tmdb' => ['attribution', 'the movie database', 'credits'],
            'about.thetvdb' => ['attribution', 'credits'],
            'licenses' => ['open source', 'third party', 'gpl', 'agpl'],
        ],
    ];

    /** @return list<string> The keywords of the entry `$key` on the settings page `$page`. */
    public static function of(string $page, string $key): array
    {
        return self::KEYWORDS[$page][$key] ?? [];
    }
}
