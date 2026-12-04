-- The schema of a real runtime.db at runtime schema v9, read from its sqlite_master on
-- 2026-09-26. It is the oldest runtime schema an upgrade supports,
-- RuntimeSchemaMigrator::MIN_SUPPORTED_VERSION.

CREATE TABLE "job_logs" (
                id          INTEGER PRIMARY KEY AUTOINCREMENT,
                job_id      INTEGER NOT NULL UNIQUE,
                raw_output  TEXT    NOT NULL,
                created_at  TEXT    NOT NULL DEFAULT CURRENT_TIMESTAMP
            );

CREATE TABLE "job_files" (
                id                INTEGER PRIMARY KEY AUTOINCREMENT,
                job_id            INTEGER NOT NULL,
                media_file_id     INTEGER NOT NULL,
                file_path         TEXT,
                new_media_file_id INTEGER,
                status            TEXT    NOT NULL DEFAULT 'queued',
                trash_files       TEXT,
                data_group_id     INTEGER,
                data_json         TEXT,
                raw_output        TEXT,
                created_at        TEXT    NOT NULL DEFAULT CURRENT_TIMESTAMP
            );

CREATE TABLE "job_data_groups" (
                id          INTEGER PRIMARY KEY AUTOINCREMENT,
                job_id      INTEGER NOT NULL,
                group_key   TEXT    NOT NULL,
                group_label TEXT,
                data_json   TEXT    NOT NULL DEFAULT '{}',
                created_at  TEXT    NOT NULL DEFAULT CURRENT_TIMESTAMP
            );

CREATE TABLE "events" (
                id           INTEGER PRIMARY KEY AUTOINCREMENT,
                created_at   TEXT    NOT NULL,
                last_at      TEXT    NOT NULL,
                level        TEXT    NOT NULL,
                type         TEXT    NOT NULL,
                message      TEXT    NOT NULL,
                origin       TEXT,
                source_tag   TEXT    NOT NULL,
                pid          INTEGER NOT NULL,
                job_id       INTEGER,
                repeat_count INTEGER NOT NULL DEFAULT 1,
                match_key    TEXT    NOT NULL
            );

CREATE TABLE "connection_health" (
                connection_id        TEXT    PRIMARY KEY,
                fingerprint          TEXT    NOT NULL,
                status               TEXT    NOT NULL,
                consecutive_failures INTEGER NOT NULL DEFAULT 0,
                last_checked_at      TEXT    NOT NULL,
                state_changed_at     TEXT
            );

CREATE TABLE "scan_unreadable_paths" (
                path          TEXT PRIMARY KEY,
                first_seen_at TEXT NOT NULL,
                last_seen_at  TEXT NOT NULL
            );

CREATE TABLE "temp_files" (
                path          TEXT PRIMARY KEY,
                source_path   TEXT NOT NULL,
                process_token TEXT NOT NULL,
                pid           INTEGER NOT NULL,
                created_at    TEXT NOT NULL
            );

CREATE UNIQUE INDEX idx_job_files_job_path
            ON job_files(job_id, file_path) WHERE media_file_id = 0 AND file_path IS NOT NULL;

CREATE INDEX idx_job_files_job_status
            ON job_files(job_id, status);

CREATE INDEX idx_job_files_media
            ON job_files(media_file_id);

CREATE INDEX idx_job_files_group
            ON job_files(job_id, data_group_id);

CREATE UNIQUE INDEX idx_job_data_groups_job_key
            ON job_data_groups(job_id, group_key);

CREATE INDEX idx_events_type ON events(type, id);

CREATE INDEX idx_events_match ON events(type, match_key, last_at);

CREATE INDEX idx_events_level ON events(level, id);

CREATE INDEX idx_events_last_at ON events(last_at);

CREATE INDEX idx_events_job ON events(job_id) WHERE job_id IS NOT NULL;

CREATE INDEX idx_temp_files_created
            ON temp_files(created_at);

CREATE UNIQUE INDEX idx_job_files_job_media
            ON job_files(job_id, media_file_id) WHERE media_file_id > 0;

CREATE TABLE "directory_write_probes" (
                path      TEXT NOT NULL PRIMARY KEY,
                kind      TEXT NOT NULL,
                status    TEXT NOT NULL,
                detail    TEXT NOT NULL DEFAULT '',
                probed_at TEXT NOT NULL,
                probed_by TEXT NOT NULL
            );
