-- The schema of a real v81 database, an install that was walked forward through the
-- migration steps, read from its sqlite_master on 2026-09-26. The FTS5 shadow tables are
-- left out, because each CREATE VIRTUAL TABLE builds its own. The cache_* tables are left
-- out, because CacheSchema creates them on every boot outside the versioned schema. It is
-- the oldest schema an upgrade supports, SchemaMigrator::MIN_SUPPORTED_VERSION.

CREATE TABLE media_titles (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                title TEXT,
                title_normalized TEXT,
                title_path TEXT NOT NULL UNIQUE,
                release_date TEXT,
                release_year INTEGER,
                original_language TEXT,
                status TEXT,
                duration REAL,
                tvdb_id INTEGER,
                tmdb_id INTEGER,
                imdb_id TEXT,
                certification TEXT,
                genres TEXT,
                kind TEXT,
                studio TEXT,
                rating_imdb REAL,
                rating_tmdb REAL,
                rating_rt_critic INTEGER,
                rating_rt_audience INTEGER,
                rating_metacritic INTEGER,
                created_at TEXT NOT NULL,
                updated_at TEXT NOT NULL
            , artist TEXT, sub_type TEXT, musicbrainz_artist_id TEXT, musicbrainz_release_group_id TEXT, musicbrainz_release_id TEXT);

CREATE TABLE tags (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                tag_key TEXT NOT NULL UNIQUE,
                label TEXT NOT NULL,
                label_normalized TEXT NOT NULL UNIQUE,
                description TEXT NOT NULL DEFAULT '',
                color TEXT,
                icon TEXT,
                is_archived INTEGER NOT NULL DEFAULT 0,
                sort_order INTEGER NOT NULL DEFAULT 0,
                created_at TEXT NOT NULL,
                updated_at TEXT NOT NULL
            );

CREATE TABLE media_title_tags (
                media_title_id INTEGER NOT NULL,
                tag_id INTEGER NOT NULL,
                source_type TEXT NOT NULL,
                source_key TEXT NOT NULL,
                assigned_by_user_id INTEGER,
                reason TEXT,
                created_at TEXT NOT NULL,
                updated_at TEXT NOT NULL,
                PRIMARY KEY (media_title_id, tag_id, source_type, source_key),
                FOREIGN KEY (media_title_id) REFERENCES media_titles(id),
                FOREIGN KEY (tag_id) REFERENCES tags(id),
                FOREIGN KEY (assigned_by_user_id) REFERENCES users(id)
            );

CREATE TABLE tag_definitions (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    kind TEXT NOT NULL CHECK (kind IN ('rule', 'policy')),
    name TEXT NOT NULL,
    name_normalized TEXT NOT NULL,
    enabled INTEGER NOT NULL DEFAULT 1,
    config_json TEXT NOT NULL DEFAULT '{}',
    stats_json TEXT NOT NULL DEFAULT '{}',
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL,
    UNIQUE (kind, name_normalized)
);

CREATE TABLE tag_definition_tags (
    definition_id INTEGER NOT NULL,
    tag_id INTEGER NOT NULL,
    PRIMARY KEY (definition_id, tag_id),
    FOREIGN KEY (definition_id) REFERENCES tag_definitions(id),
    FOREIGN KEY (tag_id) REFERENCES tags(id)
);

CREATE TABLE tag_definition_titles (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    definition_id INTEGER NOT NULL,
    media_title_id INTEGER,
    kind TEXT NOT NULL CHECK (kind IN ('exclusion', 'queued')),
    dedupe_key TEXT NOT NULL UNIQUE,
    reason TEXT,
    created_at TEXT NOT NULL,
    FOREIGN KEY (definition_id) REFERENCES tag_definitions(id),
    FOREIGN KEY (media_title_id) REFERENCES media_titles(id)
);

CREATE TABLE tag_mappings (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    provider TEXT NOT NULL,
    direction TEXT NOT NULL,
    connection_id INTEGER,
    remote_key TEXT NOT NULL,
    remote_label TEXT NOT NULL DEFAULT '',
    tag_id INTEGER NOT NULL,
    enabled INTEGER NOT NULL DEFAULT 1,
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL,
    FOREIGN KEY (connection_id) REFERENCES connections(id),
    FOREIGN KEY (tag_id) REFERENCES tags(id),
    UNIQUE (provider, direction, connection_id, remote_key, tag_id)
);

CREATE TABLE media_volumes (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                media_title_id INTEGER NOT NULL,
                number INTEGER,
                name TEXT,
                created_at TEXT NOT NULL,
                updated_at TEXT NOT NULL,
                FOREIGN KEY (media_title_id) REFERENCES media_titles(id),
                UNIQUE (id, media_title_id)
            );

CREATE TABLE media_entries (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                media_volume_id INTEGER NOT NULL,
                media_title_id INTEGER NOT NULL,
                number INTEGER NOT NULL,
                name TEXT,
                duration REAL,
                release_date TEXT,
                created_at TEXT NOT NULL,
                updated_at TEXT NOT NULL, musicbrainz_recording_id TEXT, musicbrainz_track_id TEXT, musicbrainz_work_id TEXT, "absolute_number" INTEGER,
                FOREIGN KEY (media_volume_id, media_title_id)
                    REFERENCES media_volumes(id, media_title_id),
                FOREIGN KEY (media_title_id) REFERENCES media_titles(id),
                UNIQUE (id, media_title_id),
                UNIQUE (media_volume_id, number)
            );

CREATE TABLE media_items (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                media_title_id INTEGER NOT NULL,
                part_number INTEGER NOT NULL DEFAULT 1 CHECK (part_number > 0),
                created_at TEXT NOT NULL,
                updated_at TEXT NOT NULL,
                processing_enabled INTEGER NOT NULL DEFAULT 1, "kind" TEXT NOT NULL DEFAULT 'title' CHECK (kind IN ('title', 'entry', 'dedicated')),
                FOREIGN KEY(media_title_id) REFERENCES media_titles(id),
                UNIQUE (id, media_title_id)
            );

CREATE TABLE media_entry_items (
                media_entry_id INTEGER NOT NULL,
                media_item_id INTEGER NOT NULL,
                media_title_id INTEGER NOT NULL,
                position INTEGER NOT NULL DEFAULT 1 CHECK (position > 0),
                created_at TEXT NOT NULL,
                PRIMARY KEY (media_entry_id, media_item_id),
                UNIQUE (media_item_id, position),
                FOREIGN KEY (media_entry_id, media_title_id)
                    REFERENCES media_entries(id, media_title_id),
                FOREIGN KEY (media_item_id, media_title_id)
                    REFERENCES media_items(id, media_title_id)
            );

CREATE TABLE media_files (id INTEGER PRIMARY KEY AUTOINCREMENT,
                media_item_id INTEGER,
                library_id INTEGER,
                file_path TEXT NOT NULL,
                filename TEXT NOT NULL,
                file_extension TEXT NOT NULL,
                file_size INTEGER NOT NULL,
                edge_hash BLOB,
                file_mtime INTEGER NOT NULL,
                deleted_at TEXT,
                deleted_reason TEXT,
                created_at TEXT NOT NULL, directory TEXT GENERATED ALWAYS AS (COALESCE(substr(file_path, 1, length(file_path) - length(filename) - 1), '') COLLATE NOCASE) VIRTUAL,
                FOREIGN KEY(media_item_id) REFERENCES media_items(id),
                FOREIGN KEY(library_id) REFERENCES libraries(id));

CREATE TABLE connections (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                config_key TEXT NOT NULL UNIQUE,
                name TEXT NOT NULL,
                type TEXT NOT NULL,
                enabled INTEGER NOT NULL DEFAULT 1,
                address TEXT NOT NULL DEFAULT '',
                port INTEGER NOT NULL DEFAULT 0,
                ssl INTEGER NOT NULL DEFAULT 0,
                base_url TEXT NOT NULL DEFAULT '',
                api_key TEXT NOT NULL DEFAULT '',
                web_url TEXT NOT NULL DEFAULT '',
                properties_json TEXT NOT NULL DEFAULT '{}',
                is_deleted INTEGER NOT NULL DEFAULT 0,
                created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
            );

CREATE TABLE servarr_tags (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                servarr_tag_id INTEGER NOT NULL,
                servarr_type TEXT NOT NULL,
                name TEXT NOT NULL
            );

CREATE TABLE servarr_custom_formats (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                servarr_custom_format_id INTEGER NOT NULL,
                servarr_type TEXT NOT NULL,
                name TEXT NOT NULL
            , "include_when_renaming" INTEGER NOT NULL DEFAULT 0);

CREATE TABLE servarr_files (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                media_file_id INTEGER NOT NULL,
                servarr_file_id INTEGER NOT NULL,
                date_added TEXT,
                release_group TEXT,
                languages TEXT,
                quality_name TEXT,
                quality_source TEXT,
                quality_resolution INTEGER,
                custom_formats TEXT,
                custom_format_score INTEGER,
                quality_cutoff_not_met INTEGER NOT NULL DEFAULT 0,
                created_at TEXT NOT NULL,
                updated_at TEXT NOT NULL, edition TEXT,
                FOREIGN KEY(media_file_id) REFERENCES media_files(id)
            );

CREATE TABLE servarr_titles (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                media_title_id INTEGER NOT NULL,
                connection_id INTEGER NOT NULL,
                servarr_title_id INTEGER,
                title TEXT,
                title_slug TEXT,
                sort_title TEXT,
                original_title TEXT,
                alternate_titles TEXT,
                status TEXT,
                year INTEGER,
                release_date TEXT,
                duration REAL,
                tvdb_id INTEGER,
                tmdb_id INTEGER,
                imdb_id TEXT,
                certification TEXT,
                genres TEXT,
                tags TEXT,
                studio TEXT,
                original_language TEXT,
                summary TEXT,
                monitored INTEGER,
                quality_profile TEXT,
                rating_imdb REAL,
                rating_tmdb REAL,
                rating_metacritic INTEGER,
                rating_rt_critic INTEGER,
                rating_community REAL,
                servarr_added_at TEXT,
                servarr_updated_at TEXT,
                created_at TEXT NOT NULL,
                updated_at TEXT NOT NULL, sub_type TEXT, artist_name TEXT, servarr_artist_id INTEGER, artwork_flags INTEGER, foreign_album_id TEXT, foreign_artist_id TEXT,
                FOREIGN KEY(media_title_id) REFERENCES media_titles(id),
                FOREIGN KEY(connection_id) REFERENCES connections(id),
                UNIQUE(media_title_id, connection_id)
            );

CREATE TABLE servarr_volumes (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                media_volume_id INTEGER NOT NULL,
                connection_id INTEGER NOT NULL,
                monitored INTEGER,
                created_at TEXT NOT NULL,
                updated_at TEXT NOT NULL,
                FOREIGN KEY(media_volume_id) REFERENCES media_volumes(id),
                FOREIGN KEY(connection_id) REFERENCES connections(id),
                UNIQUE(media_volume_id, connection_id)
            );

CREATE TABLE servarr_entries (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                media_entry_id INTEGER NOT NULL,
                connection_id INTEGER NOT NULL,
                servarr_entry_id INTEGER,
                title TEXT,
                release_date TEXT,
                duration REAL,
                monitored INTEGER,
                absolute_number INTEGER,
                summary TEXT,
                servarr_updated_at TEXT,
                created_at TEXT NOT NULL,
                updated_at TEXT NOT NULL, foreign_track_id TEXT, foreign_recording_id TEXT, explicit INTEGER,
                FOREIGN KEY(media_entry_id) REFERENCES media_entries(id),
                FOREIGN KEY(connection_id) REFERENCES connections(id),
                UNIQUE(media_entry_id, connection_id)
            );

CREATE TABLE servarr_title_probes (
                media_title_id INTEGER PRIMARY KEY,
                probed_at TEXT NOT NULL
            );

CREATE TABLE servarr_artist_folders (
                connection_id INTEGER NOT NULL,
                folder_path TEXT NOT NULL,
                servarr_artist_id INTEGER NOT NULL,
                checked_at TEXT NOT NULL,
                PRIMARY KEY (connection_id, folder_path, servarr_artist_id),
                FOREIGN KEY(connection_id) REFERENCES connections(id)
            ) WITHOUT ROWID;

CREATE TABLE mediaserver_titles (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                media_title_id INTEGER NOT NULL,
                connection_id INTEGER NOT NULL,
                service TEXT NOT NULL CHECK (service IN ('plex','jellyfin','emby')),
                library_id TEXT, library_type TEXT,
                remote_id TEXT, guid TEXT, slug TEXT,
                tmdb_id INTEGER, tvdb_id INTEGER, imdb_id TEXT,
                title TEXT, title_sort TEXT, original_title TEXT, studio TEXT, content_rating TEXT,
                year INTEGER, originally_available_at TEXT, summary TEXT, tagline TEXT,
                rating_critic REAL, rating_audience REAL,
                rating_imdb REAL, rating_tmdb REAL, rating_rt_critic INTEGER, rating_rt_audience INTEGER,
                genres TEXT, labels TEXT, collections TEXT,
                leaf_count INTEGER, child_count INTEGER, has_trailer INTEGER,
                artist_title TEXT, artist_remote_id TEXT,
                artwork_flags INTEGER,
                deleted_at TEXT, remote_added_at TEXT, remote_updated_at TEXT,
                created_at TEXT NOT NULL, updated_at TEXT NOT NULL,
                FOREIGN KEY(media_title_id) REFERENCES media_titles(id),
                FOREIGN KEY(connection_id) REFERENCES connections(id),
                UNIQUE(connection_id, remote_id)
            );

CREATE TABLE mediaserver_volumes (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                media_volume_id INTEGER NOT NULL,
                connection_id INTEGER NOT NULL,
                service TEXT NOT NULL CHECK (service IN ('plex','jellyfin','emby')),
                library_id TEXT,
                remote_id TEXT, guid TEXT,
                title TEXT, summary TEXT,
                remote_added_at TEXT, remote_updated_at TEXT,
                created_at TEXT NOT NULL, updated_at TEXT NOT NULL,
                FOREIGN KEY(media_volume_id) REFERENCES media_volumes(id),
                FOREIGN KEY(connection_id) REFERENCES connections(id),
                UNIQUE(connection_id, remote_id)
            );

CREATE TABLE mediaserver_entries (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                media_entry_id INTEGER NOT NULL,
                connection_id INTEGER NOT NULL,
                service TEXT NOT NULL CHECK (service IN ('plex','jellyfin','emby')),
                library_id TEXT,
                remote_id TEXT, guid TEXT,
                title TEXT, volume_number INTEGER, entry_number INTEGER,
                originally_available_at TEXT, rating_audience REAL, summary TEXT,
                has_intro_marker INTEGER, has_credits_marker INTEGER, chapter_source TEXT,
                remote_added_at TEXT, remote_updated_at TEXT,
                created_at TEXT NOT NULL, updated_at TEXT NOT NULL,
                FOREIGN KEY(media_entry_id) REFERENCES media_entries(id),
                FOREIGN KEY(connection_id) REFERENCES connections(id),
                UNIQUE(connection_id, remote_id)
            );

CREATE TABLE mediaserver_files (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                media_file_id INTEGER NOT NULL,
                connection_id INTEGER NOT NULL,
                service TEXT NOT NULL CHECK (service IN ('plex','jellyfin','emby')),
                library_id TEXT,
                remote_id TEXT, remote_media_id TEXT, remote_file_id TEXT, edition_title TEXT,
                file_exists INTEGER, file_accessible INTEGER, has_preview_thumbnails INTEGER,
                remote_added_at TEXT, remote_updated_at TEXT,
                created_at TEXT NOT NULL, updated_at TEXT NOT NULL,
                FOREIGN KEY(media_file_id) REFERENCES media_files(id),
                FOREIGN KEY(connection_id) REFERENCES connections(id),
                UNIQUE(connection_id, remote_file_id)
            );

CREATE TABLE mediaserver_libraries (
                connection_id INTEGER NOT NULL,
                service TEXT NOT NULL CHECK (service IN ('plex','jellyfin','emby')),
                library_id TEXT NOT NULL,
                uuid TEXT,
                title TEXT,
                library_type TEXT,
                remote_updated_at INTEGER,
                remote_scanned_at INTEGER,
                remote_content_changed_at INTEGER,
                last_walked_at TEXT NOT NULL,
                remote_saved_watermark INTEGER,
                walked_entry_total INTEGER,
                created_at TEXT NOT NULL, updated_at TEXT NOT NULL,
                PRIMARY KEY (connection_id, library_id),
                FOREIGN KEY(connection_id) REFERENCES connections(id)
            );

CREATE TABLE mediaserver_labels (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                connection_id INTEGER NOT NULL,
                service TEXT NOT NULL CHECK (service IN ('plex','jellyfin','emby')),
                remote_tag_id TEXT NOT NULL,
                name TEXT NOT NULL,
                UNIQUE(connection_id, remote_tag_id)
            );

CREATE TABLE mediaserver_collections (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                connection_id INTEGER NOT NULL,
                service TEXT NOT NULL CHECK (service IN ('plex','jellyfin','emby')),
                remote_tag_id TEXT NOT NULL,
                name TEXT NOT NULL,
                UNIQUE(connection_id, remote_tag_id)
            );

CREATE TABLE people (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                name TEXT NOT NULL,
                tmdb_person_id INTEGER,
                plex_person_guid TEXT,
                musicbrainz_artist_id TEXT,
                thumb_url TEXT,
                created_at TEXT NOT NULL, updated_at TEXT NOT NULL
            );

CREATE TABLE media_title_people (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                media_title_id INTEGER NOT NULL,
                person_id INTEGER NOT NULL,
                role_type TEXT NOT NULL,
                character_name TEXT,
                sort_order INTEGER NOT NULL DEFAULT 0,
                created_at TEXT NOT NULL, updated_at TEXT NOT NULL, credit_detail TEXT,
                FOREIGN KEY(media_title_id) REFERENCES media_titles(id),
                FOREIGN KEY(person_id) REFERENCES people(id),
                UNIQUE(media_title_id, person_id, role_type)
            );

CREATE TABLE media_entry_people (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                media_entry_id INTEGER NOT NULL,
                person_id INTEGER NOT NULL,
                role_type TEXT NOT NULL,
                credit_detail TEXT,
                sort_order INTEGER NOT NULL DEFAULT 0,
                created_at TEXT NOT NULL,
                updated_at TEXT NOT NULL,
                FOREIGN KEY(media_entry_id) REFERENCES media_entries(id),
                FOREIGN KEY(person_id) REFERENCES people(id),
                UNIQUE(media_entry_id, person_id, role_type)
            );

CREATE TABLE mediainfo_general (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                media_file_id INTEGER NOT NULL,
                source_mtime INTEGER NOT NULL,
                source_size INTEGER NOT NULL,
                mediainfo_version TEXT,
                unique_id TEXT,
                video_count INTEGER,
                audio_count INTEGER,
                text_count INTEGER,
                image_count INTEGER,
                menu_count INTEGER,
                other_count INTEGER,
                file_extension TEXT,
                format TEXT,
                format_version TEXT,
                format_profile TEXT,
                codec_id TEXT,
                codec_id_compatible TEXT,
                file_size INTEGER,
                duration REAL,
                overall_bit_rate_mode TEXT,
                overall_bit_rate INTEGER,
                frame_rate REAL,
                frame_count INTEGER,
                stream_size INTEGER,
                header_size INTEGER,
                data_size INTEGER,
                footer_size INTEGER,
                is_streamable INTEGER,
                title TEXT,
                encoded_date TEXT,
                tagged_date TEXT,
                encoded_application TEXT,
                encoded_application_name TEXT,
                encoded_application_version TEXT,
                encoded_library TEXT,
                encoded_library_name TEXT,
                extra TEXT,
                misc TEXT,
                mediainfo_hash BLOB,
                created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
                FOREIGN KEY(media_file_id) REFERENCES media_files(id) ON DELETE CASCADE
            );

CREATE TABLE mediainfo_audio (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                media_file_id INTEGER NOT NULL,
                stream_order INTEGER,
                stream_kind_order INTEGER,
                track_id INTEGER,
                unique_id TEXT,
                format TEXT,
                format_commercial_if_any TEXT,
                format_version TEXT,
                format_profile TEXT,
                format_settings_mode TEXT,
                format_settings_sbr TEXT,
                format_settings_endianness TEXT,
                format_additional_features TEXT,
                codec_id TEXT,
                duration REAL,
                bit_rate_mode TEXT,
                bit_rate INTEGER,
                bit_rate_nominal INTEGER,
                bit_rate_maximum INTEGER,
                channels INTEGER,
                channel_positions TEXT,
                channel_layout TEXT,
                samples_per_frame INTEGER,
                sampling_rate INTEGER,
                sampling_count INTEGER,
                frame_rate REAL,
                frame_count INTEGER,
                bit_depth INTEGER,
                compression_mode TEXT,
                delay REAL,
                delay_source TEXT,
                video_delay REAL,
                stream_size INTEGER,
                title TEXT,
                encoded_library TEXT,
                language TEXT,
                language_normalized TEXT,
                service_kind TEXT,
                encoded_date TEXT,
                tagged_date TEXT,
                "default" INTEGER,
                "forced" INTEGER,
                extra TEXT,
                has_replay_gain INTEGER,
                misc TEXT,
                FOREIGN KEY(media_file_id) REFERENCES media_files(id) ON DELETE CASCADE
            );

CREATE TABLE mediainfo_text (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                media_file_id INTEGER NOT NULL,
                stream_order INTEGER,
                stream_kind_order INTEGER,
                track_id INTEGER,
                unique_id TEXT,
                format TEXT,
                codec_id TEXT,
                duration REAL,
                bit_rate INTEGER,
                frame_rate REAL,
                frame_count INTEGER,
                element_count INTEGER,
                compression_mode TEXT,
                stream_size INTEGER,
                title TEXT,
                language TEXT,
                language_normalized TEXT,
                service_kind TEXT,
                "default" INTEGER,
                "forced" INTEGER,
                extra TEXT,
                misc TEXT,
                FOREIGN KEY(media_file_id) REFERENCES media_files(id) ON DELETE CASCADE
            );

CREATE TABLE mediainfo_music (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                media_file_id INTEGER NOT NULL,
                album TEXT,
                album_performer TEXT,
                album_performer_sort TEXT,
                track_title TEXT,
                track_position INTEGER,
                track_position_total INTEGER,
                part_position INTEGER,
                part_position_total INTEGER,
                performer TEXT,
                performer_sort TEXT,
                composer TEXT,
                composer_sort TEXT,
                conductor TEXT,
                lyricist TEXT,
                arranger TEXT,
                producer TEXT,
                mixer TEXT,
                remixer TEXT,
                label TEXT,
                genre TEXT,
                recorded_date TEXT,
                original_released_date TEXT,
                original_year INTEGER,
                work TEXT,
                isrc TEXT,
                barcode TEXT,
                catalog_number TEXT,
                media TEXT,
                script TEXT,
                release_status TEXT,
                release_country TEXT,
                release_type TEXT,
                cover INTEGER,
                cover_type TEXT,
                cover_mime TEXT,
                musicbrainz_artist_id TEXT,
                musicbrainz_album_artist_id TEXT,
                musicbrainz_release_id TEXT,
                musicbrainz_release_group_id TEXT,
                musicbrainz_recording_id TEXT,
                musicbrainz_track_id TEXT,
                musicbrainz_work_id TEXT,
                musicbrainz_disc_id TEXT,
                musicbrainz_original_artist_id TEXT,
                musicbrainz_original_album_id TEXT,
                disc_subtitle TEXT,
                acoustid_id TEXT,
                created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
                FOREIGN KEY(media_file_id) REFERENCES media_files(id) ON DELETE CASCADE
            );

CREATE TABLE app_settings (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                setting_key TEXT NOT NULL UNIQUE,
                setting_value TEXT NOT NULL,
                value_type TEXT NOT NULL DEFAULT 'string',
                category TEXT NOT NULL DEFAULT 'general',
                description TEXT,
                is_deleted INTEGER NOT NULL DEFAULT 0,
                created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
            );

CREATE TABLE libraries (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                config_key TEXT,
                name TEXT NOT NULL UNIQUE,
                description TEXT,
                is_deleted INTEGER NOT NULL DEFAULT 0,
                created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
            , statistics TEXT);

CREATE TABLE library_paths (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                library_id INTEGER NOT NULL,
                path TEXT NOT NULL,
                media_type TEXT NOT NULL DEFAULT 'unknown',
                title_depth INTEGER NOT NULL DEFAULT 1,
                connection_id INTEGER,
                -- The third state of the media-server allowlist below: 0 = automatic or
                -- an explicit list, 1 = this path takes nothing from any media server.
                -- See V65LibraryPathMediaServersDisabled for why a column and not a
                -- sentinel row in the join table.
                media_servers_disabled INTEGER NOT NULL DEFAULT 0,
                is_deleted INTEGER NOT NULL DEFAULT 0,
                created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
                FOREIGN KEY(library_id) REFERENCES libraries(id),
                FOREIGN KEY(connection_id) REFERENCES connections(id)
            );

CREATE TABLE library_path_media_servers (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                library_path_id INTEGER NOT NULL,
                connection_id INTEGER NOT NULL,
                created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
                FOREIGN KEY(library_path_id) REFERENCES library_paths(id) ON DELETE CASCADE,
                FOREIGN KEY(connection_id) REFERENCES connections(id) ON DELETE CASCADE,
                UNIQUE(library_path_id, connection_id)
            );

CREATE TABLE task_presets (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                preset_name TEXT NOT NULL,
                task_id TEXT NOT NULL,
                description TEXT,
                options_json TEXT NOT NULL DEFAULT '{}',
                created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
            );

CREATE TABLE jobs (
                id                 INTEGER PRIMARY KEY AUTOINCREMENT,
                task_id            TEXT    NOT NULL,
                status             TEXT    NOT NULL DEFAULT 'queued',
                percent            INTEGER NOT NULL DEFAULT 0,
                target_paths_json  TEXT,
                trigger_source     TEXT    NOT NULL DEFAULT 'manual',
                latest_log_line    TEXT,
                -- The run's stage checklist as JSON (V62). NULL means this job has no
                -- checklist, which is both the pre-V62 state and the correct answer for
                -- any task that has not declared stages — the monitor's mode gate reads
                -- exactly this.
                progress_stages    TEXT,
                error_message      TEXT,
                scope_file_count    INTEGER NOT NULL DEFAULT 0,
                result_total        INTEGER NOT NULL DEFAULT 0,
                result_evaluated    INTEGER NOT NULL DEFAULT 0,
                result_failed       INTEGER NOT NULL DEFAULT 0,
                result_skipped      INTEGER NOT NULL DEFAULT 0,
                result_changed      INTEGER NOT NULL DEFAULT 0,
                result_matched      INTEGER NOT NULL DEFAULT 0,
                result_would_change INTEGER NOT NULL DEFAULT 0,
                options_json       TEXT    NOT NULL DEFAULT '{}',
                plan_json          TEXT,
                result_columns_json TEXT,
                worker_pid         INTEGER,
                cancel_requested_at TEXT,
                canceled_at        TEXT,
                queued_at          TEXT    NOT NULL DEFAULT CURRENT_TIMESTAMP,
                started_at         TEXT,
                finished_at        TEXT,
                created_at         TEXT    NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at         TEXT    NOT NULL DEFAULT CURRENT_TIMESTAMP
            , schedule_id INTEGER, writer_handover INTEGER NOT NULL DEFAULT 0, "not_before" TEXT);

CREATE TABLE job_preset_snapshots (
                job_id           INTEGER NOT NULL,
                position         INTEGER NOT NULL,
                source_preset_id INTEGER,
                preset_name      TEXT NOT NULL,
                task_id          TEXT NOT NULL,
                options_json     TEXT NOT NULL,
                created_at       TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (job_id, position),
                FOREIGN KEY (job_id) REFERENCES jobs(id) ON DELETE CASCADE
            );

CREATE TABLE job_path_locks (
                path        TEXT    NOT NULL PRIMARY KEY,
                job_id      INTEGER NOT NULL,
                worker_pid  INTEGER NOT NULL DEFAULT 0,
                created_at  TEXT    NOT NULL DEFAULT CURRENT_TIMESTAMP
            );

CREATE TABLE media_file_events (
                id                INTEGER PRIMARY KEY AUTOINCREMENT,
                media_file_id     INTEGER NOT NULL,
                new_media_file_id INTEGER,
                job_id            INTEGER,
                task_id           TEXT,
                event_type        TEXT    NOT NULL,
                details_json      TEXT,
                created_at        TEXT    NOT NULL DEFAULT CURRENT_TIMESTAMP
            );

CREATE TABLE media_file_trash (
                media_file_id INTEGER PRIMARY KEY,
                trashed_path  TEXT NOT NULL, removed_at TEXT, removed_reason TEXT,
                FOREIGN KEY(media_file_id) REFERENCES media_files(id)
            );

CREATE TABLE task_file_processed (
                task_id       TEXT    NOT NULL,
                media_file_id INTEGER NOT NULL,
                status        TEXT    NOT NULL,
                job_id        INTEGER,
                updated_at    TEXT    NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (task_id, media_file_id)
            );

CREATE TABLE system_backups (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                backup_name TEXT NOT NULL,
                backup_path TEXT NOT NULL,
                backup_size_bytes INTEGER NOT NULL DEFAULT 0,
                status TEXT NOT NULL DEFAULT 'created',
                metadata_json TEXT,
                config_source_path TEXT,
                config_ini TEXT,
                config_settings_json TEXT,
                created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
            );

CREATE TABLE ui_presets (
                id          INTEGER PRIMARY KEY AUTOINCREMENT,
                type        TEXT    NOT NULL,
                name        TEXT    NOT NULL,
                is_system   INTEGER NOT NULL DEFAULT 0,
                is_hidden   INTEGER NOT NULL DEFAULT 0,
                is_default  INTEGER NOT NULL DEFAULT 0,
                config_json TEXT    NOT NULL DEFAULT '[]',
                created_at  TEXT    NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at  TEXT    NOT NULL DEFAULT CURRENT_TIMESTAMP
            );

CREATE TABLE api_tokens (
                id           INTEGER PRIMARY KEY AUTOINCREMENT,
                label        TEXT    NOT NULL,
                token        TEXT    NOT NULL UNIQUE,
                scopes       TEXT    NOT NULL DEFAULT '',
                revoked_at   TEXT,
                last_used_at TEXT,
                created_at   TEXT    NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at   TEXT    NOT NULL DEFAULT CURRENT_TIMESTAMP
            , path_mappings TEXT NOT NULL DEFAULT '', "expires_at" TEXT);

CREATE TABLE users (
                id                 INTEGER PRIMARY KEY AUTOINCREMENT,
                username           TEXT    NOT NULL,
                password_hash      TEXT    NOT NULL,
                session_generation INTEGER NOT NULL DEFAULT 1,
                last_login_at      TEXT,
                created_at         TEXT    NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at         TEXT    NOT NULL DEFAULT CURRENT_TIMESTAMP
            );

CREATE TABLE login_attempts (
                id           INTEGER PRIMARY KEY AUTOINCREMENT,
                ip           TEXT    NOT NULL,
                username     TEXT    NOT NULL DEFAULT '',
                succeeded    INTEGER NOT NULL DEFAULT 0,
                attempted_at TEXT    NOT NULL DEFAULT CURRENT_TIMESTAMP
            , "kind" TEXT NOT NULL DEFAULT 'login');

CREATE TABLE schedules (
                id                INTEGER PRIMARY KEY AUTOINCREMENT,
                schedule_name     TEXT    NOT NULL,
                kind              TEXT    NOT NULL DEFAULT 'user',
                system_key        TEXT    UNIQUE,
                task_id           TEXT    NOT NULL,
                options_json      TEXT    NOT NULL DEFAULT '{}',
                target_paths_json TEXT    NOT NULL DEFAULT '[]',
                interval_value    INTEGER NOT NULL DEFAULT 1,
                interval_unit     TEXT    NOT NULL DEFAULT 'days',
                anchor_time       TEXT,
                enabled           INTEGER NOT NULL DEFAULT 1,
                next_due_at       TEXT    NOT NULL,
                last_run_at       TEXT,
                last_job_id       INTEGER,
                created_at        TEXT    NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at        TEXT    NOT NULL DEFAULT CURRENT_TIMESTAMP
            );

CREATE TABLE schedule_task_presets (
                schedule_id INTEGER NOT NULL,
                position    INTEGER NOT NULL,
                preset_id   INTEGER NOT NULL,
                PRIMARY KEY (schedule_id, position),
                UNIQUE (schedule_id, preset_id),
                FOREIGN KEY (schedule_id) REFERENCES schedules(id) ON DELETE CASCADE,
                FOREIGN KEY (preset_id) REFERENCES task_presets(id) ON DELETE RESTRICT
            );

CREATE TABLE process_leases (
    role           TEXT    PRIMARY KEY CHECK (role IN ('background')),
    instance_token TEXT    NOT NULL DEFAULT '',
    holder_pid     INTEGER NOT NULL DEFAULT 0,
    holder_host    TEXT    NOT NULL DEFAULT '',
    heartbeat_at   TEXT
);

CREATE TABLE health_dismissals (
    issue_key    TEXT NOT NULL PRIMARY KEY,
    fingerprint  TEXT NOT NULL,
    dismissed_at TEXT NOT NULL
);

CREATE TABLE mediainfo_video_settings (
                    mediainfo_video_id INTEGER PRIMARY KEY,
                    encoded_library_settings TEXT NOT NULL,
                    FOREIGN KEY(mediainfo_video_id) REFERENCES mediainfo_video(id) ON DELETE CASCADE
                );

CREATE TABLE "mediainfo_video" ("id" INTEGER PRIMARY KEY AUTOINCREMENT, "media_file_id" INTEGER NOT NULL, "stream_order" INTEGER, "stream_kind_order" INTEGER, "track_id" INTEGER, "unique_id" TEXT, "format" TEXT, "format_profile" TEXT, "format_level" TEXT, "format_tier" TEXT, "hdr_format" TEXT, "hdr_format_compatibility" TEXT, "hdr_format_profile" TEXT, "hdr_format_version" TEXT, "hdr_format_level" TEXT, "hdr_format_settings" TEXT, "format_settings_cabac" TEXT, "format_settings_ref_frames" INTEGER, "format_settings_slice_count" INTEGER, "codec_id" TEXT, "duration" REAL, "bit_rate" INTEGER, "width" INTEGER, "height" INTEGER, "sampled_width" INTEGER, "sampled_height" INTEGER, "pixel_aspect_ratio" REAL, "display_aspect_ratio" REAL, "rotation" REAL, "frame_rate_mode" TEXT, "frame_rate" REAL, "frame_rate_num" INTEGER, "frame_rate_den" INTEGER, "frame_count" INTEGER, "color_space" TEXT, "chroma_subsampling" TEXT, "chroma_subsampling_position" TEXT, "bit_depth" INTEGER, "compression_mode" TEXT, "scan_type" TEXT, "delay" REAL, "delay_source" TEXT, "stream_size" INTEGER, "title" TEXT, "encoded_library" TEXT, "encoded_library_name" TEXT, "encoded_library_version" TEXT, "language" TEXT, "language_normalized" TEXT, "encoded_date" TEXT, "tagged_date" TEXT, "default" INTEGER, "forced" INTEGER, "colour_range" TEXT, "colour_range_source" TEXT, "colour_description_present" TEXT, "colour_description_present_source" TEXT, "colour_primaries" TEXT, "colour_primaries_source" TEXT, "transfer_characteristics" TEXT, "transfer_characteristics_source" TEXT, "matrix_coefficients" TEXT, "matrix_coefficients_source" TEXT, "extra" TEXT, "misc" TEXT, FOREIGN KEY(media_file_id) REFERENCES media_files(id) ON DELETE CASCADE);

CREATE TABLE tag_push_outbox (
    id             INTEGER PRIMARY KEY AUTOINCREMENT,
    mapping_id     INTEGER NOT NULL,
    media_title_id INTEGER NOT NULL,
    operation      TEXT NOT NULL CHECK (operation IN ('add', 'remove')),
    attempts       INTEGER NOT NULL DEFAULT 0,
    last_error     TEXT,
    available_at   TEXT NOT NULL,
    created_at     TEXT NOT NULL,
    updated_at     TEXT NOT NULL,
    FOREIGN KEY (mapping_id) REFERENCES tag_mappings(id),
    FOREIGN KEY (media_title_id) REFERENCES media_titles(id),
    UNIQUE (mapping_id, media_title_id)
);

CREATE INDEX idx_tag_definition_tags_tag
    ON tag_definition_tags(tag_id);

CREATE INDEX idx_tag_definition_titles_def
    ON tag_definition_titles(definition_id, kind);

CREATE INDEX idx_tag_definition_titles_title
    ON tag_definition_titles(media_title_id);

CREATE INDEX idx_tag_mappings_tag_provider
    ON tag_mappings(tag_id, provider, enabled);

CREATE INDEX idx_library_path_media_servers_path ON library_path_media_servers(library_path_id);

CREATE INDEX idx_job_preset_snapshots_source ON job_preset_snapshots(source_preset_id, job_id);

CREATE INDEX idx_ui_presets_type_hidden  ON ui_presets(type, is_hidden);

CREATE INDEX idx_ui_presets_type_default ON ui_presets(type, is_default);

CREATE INDEX idx_ui_presets_type_system  ON ui_presets(type, is_system);

CREATE UNIQUE INDEX idx_api_tokens_token ON api_tokens(token);

CREATE UNIQUE INDEX idx_users_username ON users(username);

CREATE INDEX idx_login_attempts_ip_time ON login_attempts(ip, attempted_at);

CREATE INDEX idx_schedules_enabled_due ON schedules(enabled, next_due_at);

CREATE INDEX idx_media_files_library_live ON media_files(library_id, created_at, id) WHERE deleted_at IS NULL;

CREATE INDEX idx_media_files_sort_created_at ON media_files(created_at, id DESC) WHERE deleted_at IS NULL;

CREATE INDEX idx_media_files_sort_file_path ON media_files(file_path, id ASC) WHERE deleted_at IS NULL;

CREATE INDEX idx_media_files_sort_filename ON media_files(filename COLLATE NOCASE, id DESC) WHERE deleted_at IS NULL;

CREATE INDEX idx_media_files_sort_size ON media_files(file_size, id DESC) WHERE deleted_at IS NULL;

CREATE INDEX idx_media_files_sort_file_mtime ON media_files(file_mtime, id DESC) WHERE deleted_at IS NULL;

CREATE INDEX idx_media_files_sort_file_extension ON media_files(file_extension COLLATE NOCASE, id DESC) WHERE deleted_at IS NULL;

CREATE INDEX idx_media_files_sort_group_created_at ON media_files(directory, created_at, id DESC) WHERE deleted_at IS NULL;

CREATE INDEX idx_media_files_sort_group_filename ON media_files(directory, filename COLLATE NOCASE, id DESC) WHERE deleted_at IS NULL;

CREATE INDEX idx_media_files_sort_group_size ON media_files(directory, file_size, id DESC) WHERE deleted_at IS NULL;

CREATE INDEX idx_media_files_sort_group_file_mtime ON media_files(directory, file_mtime, id DESC) WHERE deleted_at IS NULL;

CREATE INDEX idx_media_files_sort_group_file_extension ON media_files(directory, file_extension COLLATE NOCASE, id DESC) WHERE deleted_at IS NULL;

CREATE INDEX idx_media_files_group_dir ON media_files(directory) WHERE deleted_at IS NULL;

CREATE INDEX idx_media_files_group_dir_sorted ON media_files(COALESCE(substr(file_path, 1, length(file_path) - length(filename) - 1), '') COLLATE NOCASE) WHERE deleted_at IS NULL;

CREATE INDEX idx_media_files_group_dir_by_library ON media_files(library_id, COALESCE(substr(file_path, 1, length(file_path) - length(filename) - 1), '') COLLATE NOCASE) WHERE deleted_at IS NULL;

CREATE INDEX idx_media_files_media_item_id ON media_files(media_item_id);

CREATE INDEX idx_media_files_fast_live ON media_files(file_path, file_size, file_mtime) WHERE deleted_at IS NULL;

CREATE INDEX idx_media_files_edge_live ON media_files(edge_hash, file_size) WHERE deleted_at IS NULL;

CREATE INDEX idx_media_files_size_mtime_live ON media_files(file_size, file_mtime) WHERE deleted_at IS NULL;

CREATE INDEX idx_media_files_path_range ON media_files(file_path);

CREATE INDEX idx_media_files_live_deleted_at ON media_files(deleted_at);

CREATE INDEX idx_media_titles_tvdb_id ON media_titles(tvdb_id);

CREATE INDEX idx_media_titles_tmdb_id ON media_titles(tmdb_id);

CREATE INDEX idx_media_titles_title_path ON media_titles(title_path);

CREATE INDEX idx_media_volumes_title ON media_volumes(media_title_id);

CREATE UNIQUE INDEX idx_media_volumes_title_number ON media_volumes(media_title_id, number) WHERE number IS NOT NULL;

CREATE UNIQUE INDEX idx_media_volumes_title_unknown ON media_volumes(media_title_id) WHERE number IS NULL;

CREATE INDEX idx_media_entries_volume ON media_entries(media_volume_id);

CREATE INDEX idx_media_entries_title ON media_entries(media_title_id);

CREATE UNIQUE INDEX idx_servarr_tags_servarr_unique ON servarr_tags(servarr_tag_id, servarr_type);

CREATE INDEX idx_servarr_tags_name ON servarr_tags(name);

CREATE UNIQUE INDEX idx_servarr_custom_formats_unique ON servarr_custom_formats(servarr_custom_format_id, servarr_type);

CREATE INDEX idx_servarr_custom_formats_type ON servarr_custom_formats(servarr_type);

CREATE UNIQUE INDEX idx_servarr_files_media_file_id ON servarr_files(media_file_id);

CREATE INDEX idx_servarr_files_servarr_file_id ON servarr_files(servarr_file_id);

CREATE INDEX idx_servarr_titles_connection ON servarr_titles(connection_id);

CREATE INDEX idx_servarr_titles_servarr_title_id ON servarr_titles(servarr_title_id);

CREATE INDEX idx_servarr_titles_servarr_updated_at ON servarr_titles(servarr_updated_at);

CREATE INDEX idx_servarr_volumes_connection ON servarr_volumes(connection_id);

CREATE INDEX idx_servarr_entries_connection ON servarr_entries(connection_id);

CREATE INDEX idx_servarr_artist_folders_artist ON servarr_artist_folders(connection_id, servarr_artist_id, checked_at);

CREATE INDEX idx_mediaserver_titles_media_title ON mediaserver_titles(media_title_id);

CREATE INDEX idx_mediaserver_titles_guid ON mediaserver_titles(guid);

CREATE INDEX idx_mediaserver_volumes_media_volume ON mediaserver_volumes(media_volume_id);

CREATE INDEX idx_mediaserver_entries_media_entry ON mediaserver_entries(media_entry_id);

CREATE INDEX idx_mediaserver_files_media_file ON mediaserver_files(media_file_id);

CREATE INDEX idx_mediaserver_files_conn_remote ON mediaserver_files(connection_id, remote_id);

CREATE INDEX idx_mediaserver_titles_service ON mediaserver_titles(service);

CREATE INDEX idx_mediaserver_volumes_service ON mediaserver_volumes(service);

CREATE INDEX idx_mediaserver_entries_service ON mediaserver_entries(service);

CREATE INDEX idx_mediaserver_files_service ON mediaserver_files(service);

CREATE INDEX idx_people_tmdb ON people(tmdb_person_id);

CREATE INDEX idx_people_plex_guid ON people(plex_person_guid);

CREATE INDEX idx_media_title_people_title ON media_title_people(media_title_id);

CREATE INDEX idx_media_title_people_person ON media_title_people(person_id);

CREATE INDEX idx_media_title_tags_tag_title ON media_title_tags(tag_id, media_title_id);

CREATE INDEX idx_media_title_tags_source ON media_title_tags(source_type, source_key);

CREATE INDEX idx_people_musicbrainz_artist ON people(musicbrainz_artist_id);

CREATE INDEX idx_media_entry_people_entry ON media_entry_people(media_entry_id);

CREATE INDEX idx_media_entry_people_person ON media_entry_people(person_id);

CREATE UNIQUE INDEX idx_mediainfo_music_media_file_id ON mediainfo_music(media_file_id);

CREATE UNIQUE INDEX idx_mediainfo_general_media_file_id ON mediainfo_general(media_file_id);

CREATE INDEX idx_mediainfo_general_source ON mediainfo_general(source_size, source_mtime);

CREATE INDEX idx_mediainfo_general_format ON mediainfo_general(format);

CREATE INDEX idx_mediainfo_audio_media_file_id ON mediainfo_audio(media_file_id);

CREATE INDEX idx_mediainfo_audio_media_file_stream_order ON mediainfo_audio(media_file_id, stream_order, id);

CREATE INDEX idx_mediainfo_audio_format ON mediainfo_audio(format);

CREATE INDEX idx_mediainfo_audio_language_norm ON mediainfo_audio(language_normalized);

CREATE INDEX idx_mediainfo_text_media_file_id ON mediainfo_text(media_file_id);

CREATE INDEX idx_mediainfo_text_media_file_stream_order ON mediainfo_text(media_file_id, stream_order, id);

CREATE INDEX idx_mediainfo_text_format ON mediainfo_text(format);

CREATE INDEX idx_mediainfo_text_language_norm ON mediainfo_text(language_normalized);

CREATE INDEX idx_mediainfo_audio_media_file_format ON mediainfo_audio(media_file_id, format);

CREATE INDEX idx_mediainfo_text_media_file_format ON mediainfo_text(media_file_id, format);

CREATE UNIQUE INDEX idx_app_settings_key ON app_settings(setting_key);

CREATE INDEX idx_app_settings_category ON app_settings(category);

CREATE INDEX idx_app_settings_active ON app_settings(is_deleted, setting_key);

CREATE UNIQUE INDEX idx_libraries_name ON libraries(name);

CREATE UNIQUE INDEX idx_libraries_config_key ON libraries(config_key) WHERE config_key IS NOT NULL;

CREATE INDEX idx_libraries_active ON libraries(is_deleted, name);

CREATE INDEX idx_library_paths_library ON library_paths(library_id, is_deleted);

CREATE INDEX idx_library_paths_path ON library_paths(path);

CREATE UNIQUE INDEX idx_library_paths_unique_active ON library_paths(library_id, path, is_deleted);

CREATE INDEX idx_jobs_status  ON jobs(status, queued_at);

CREATE INDEX idx_jobs_trigger ON jobs(trigger_source, queued_at);

CREATE INDEX idx_job_path_locks_job ON job_path_locks(job_id);

CREATE INDEX idx_media_file_events_file     ON media_file_events(media_file_id);

CREATE INDEX idx_media_file_events_new_file ON media_file_events(new_media_file_id);

CREATE INDEX idx_media_file_events_job      ON media_file_events(job_id);

CREATE INDEX idx_task_file_processed_file  ON task_file_processed(media_file_id);

CREATE INDEX idx_system_backups_created_at ON system_backups(created_at);

CREATE INDEX idx_media_titles_musicbrainz_artist ON media_titles(musicbrainz_artist_id COLLATE NOCASE);

CREATE INDEX idx_media_titles_musicbrainz_release_group ON media_titles(musicbrainz_release_group_id COLLATE NOCASE);

CREATE INDEX idx_media_titles_musicbrainz_release ON media_titles(musicbrainz_release_id COLLATE NOCASE);

CREATE INDEX idx_media_entries_musicbrainz_recording ON media_entries(musicbrainz_recording_id COLLATE NOCASE);

CREATE INDEX idx_media_entries_musicbrainz_track ON media_entries(musicbrainz_track_id COLLATE NOCASE);

CREATE INDEX idx_media_entries_musicbrainz_work ON media_entries(musicbrainz_work_id COLLATE NOCASE);

CREATE UNIQUE INDEX idx_connections_config_key ON connections(config_key);

CREATE INDEX idx_connections_active ON connections(is_deleted, type, name);

CREATE INDEX idx_library_paths_connection_id ON library_paths(connection_id);

CREATE INDEX idx_media_items_lookup ON media_items(media_title_id, part_number);

CREATE INDEX idx_media_entry_items_item ON media_entry_items(media_item_id);

CREATE INDEX idx_media_entry_items_entry ON media_entry_items(media_entry_id);

CREATE INDEX idx_media_entry_items_title ON media_entry_items(media_title_id);

CREATE INDEX idx_media_titles_imdb_id
                ON media_titles(imdb_id);

CREATE INDEX idx_people_name_nocase
                ON people(name COLLATE NOCASE);

CREATE INDEX idx_mediainfo_video_media_file_id ON mediainfo_video(media_file_id);

CREATE INDEX idx_mediainfo_video_media_file_stream_order ON mediainfo_video(media_file_id, stream_order, id);

CREATE INDEX idx_mediainfo_video_format ON mediainfo_video(format);

CREATE INDEX idx_mediainfo_video_codec_id ON mediainfo_video(codec_id);

CREATE INDEX idx_mediainfo_video_language_norm ON mediainfo_video(language_normalized);

CREATE INDEX idx_mediainfo_video_media_file_format ON mediainfo_video(media_file_id, format);

CREATE INDEX idx_tag_push_outbox_ready
    ON tag_push_outbox(available_at, mapping_id);

CREATE INDEX idx_login_attempts_kind_ip_time
                    ON login_attempts(kind, ip, attempted_at);

CREATE VIRTUAL TABLE fts5_search_titles USING fts5(
                title_normalized,
                artist,
                content='media_titles',
                content_rowid='id',
                tokenize='unicode61 remove_diacritics 2',
                prefix='2 3'
            );

CREATE VIRTUAL TABLE fts5_search_entries USING fts5(
                name,
                content='media_entries',
                content_rowid='id',
                tokenize='unicode61 remove_diacritics 2',
                prefix='2 3'
            );

CREATE VIRTUAL TABLE fts5_search_people USING fts5(
                name,
                content='people',
                content_rowid='id',
                tokenize='unicode61 remove_diacritics 2',
                prefix='2 3'
            );

CREATE TRIGGER fts5_search_titles_ai
                AFTER INSERT ON media_titles BEGIN
                    INSERT INTO fts5_search_titles(rowid, title_normalized, artist)
                    VALUES (new.id, new.title_normalized, new.artist);
                END;

CREATE TRIGGER fts5_search_titles_ad
                AFTER DELETE ON media_titles BEGIN
                    INSERT INTO fts5_search_titles(
                        fts5_search_titles, rowid, title_normalized, artist
                    ) VALUES ('delete', old.id, old.title_normalized, old.artist);
                END;

CREATE TRIGGER fts5_search_titles_au
                AFTER UPDATE OF title_normalized, artist ON media_titles BEGIN
                    INSERT INTO fts5_search_titles(
                        fts5_search_titles, rowid, title_normalized, artist
                    ) VALUES ('delete', old.id, old.title_normalized, old.artist);
                    INSERT INTO fts5_search_titles(rowid, title_normalized, artist)
                    VALUES (new.id, new.title_normalized, new.artist);
                END;

CREATE TRIGGER fts5_search_entries_ai
                AFTER INSERT ON media_entries BEGIN
                    INSERT INTO fts5_search_entries(rowid, name)
                    VALUES (new.id, new.name);
                END;

CREATE TRIGGER fts5_search_entries_ad
                AFTER DELETE ON media_entries BEGIN
                    INSERT INTO fts5_search_entries(fts5_search_entries, rowid, name)
                    VALUES ('delete', old.id, old.name);
                END;

CREATE TRIGGER fts5_search_entries_au
                AFTER UPDATE OF name ON media_entries BEGIN
                    INSERT INTO fts5_search_entries(fts5_search_entries, rowid, name)
                    VALUES ('delete', old.id, old.name);
                    INSERT INTO fts5_search_entries(rowid, name)
                    VALUES (new.id, new.name);
                END;

CREATE TRIGGER fts5_search_people_ai
                AFTER INSERT ON people BEGIN
                    INSERT INTO fts5_search_people(rowid, name)
                    VALUES (new.id, new.name);
                END;

CREATE TRIGGER fts5_search_people_ad
                AFTER DELETE ON people BEGIN
                    INSERT INTO fts5_search_people(fts5_search_people, rowid, name)
                    VALUES ('delete', old.id, old.name);
                END;

CREATE TRIGGER fts5_search_people_au
                AFTER UPDATE OF name ON people BEGIN
                    INSERT INTO fts5_search_people(fts5_search_people, rowid, name)
                    VALUES ('delete', old.id, old.name);
                    INSERT INTO fts5_search_people(rowid, name)
                    VALUES (new.id, new.name);
                END;

CREATE TABLE media_file_release (
                media_file_id INTEGER PRIMARY KEY,
                source TEXT,
                resolution INTEGER,
                quality_name TEXT,
                streaming_service TEXT,
                release_group TEXT,
                edition TEXT,
                proper INTEGER NOT NULL DEFAULT 0,
                repack INTEGER NOT NULL DEFAULT 0,
                version TEXT,
                parsed_from TEXT NOT NULL,
                parser_version INTEGER NOT NULL,
                edited_at TEXT,
                created_at TEXT NOT NULL,
                updated_at TEXT NOT NULL,
                FOREIGN KEY (media_file_id) REFERENCES media_files(id)
            );

CREATE INDEX idx_media_file_release_source ON media_file_release(source);

CREATE INDEX idx_media_file_release_quality_name ON media_file_release(quality_name);

CREATE INDEX idx_media_file_release_release_group ON media_file_release(release_group);

CREATE INDEX idx_media_file_release_streaming_service ON media_file_release(streaming_service);
