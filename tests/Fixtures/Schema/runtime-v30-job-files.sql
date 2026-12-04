CREATE TABLE runtime.job_files (
                id                INTEGER PRIMARY KEY AUTOINCREMENT,
                job_id            INTEGER NOT NULL,
                media_file_id     INTEGER NOT NULL,
                file_path         TEXT,
                new_media_file_id INTEGER,
                output_media_file_ids_json TEXT,
                status            TEXT    NOT NULL DEFAULT 'queued',
                matched           INTEGER,
                effect            TEXT,
                resolved_at       TEXT,
                report_json       TEXT,
                trash_files_json  TEXT,
                data_group_id     INTEGER,
                data_json         TEXT,
                raw_output        TEXT,
                created_at        TEXT    NOT NULL DEFAULT CURRENT_TIMESTAMP,
                outcome TEXT GENERATED ALWAYS AS (CASE
                    WHEN lower(trim(status)) IN ('failed', 'errored') THEN 'failed'
                    WHEN lower(trim(status)) = 'skipped' THEN 'skipped'
                    WHEN lower(trim(status)) IN ('queued', 'processing', 'running', 'starting') THEN NULL
                    WHEN COALESCE(effect, '') = 'staged' THEN 'staged'
                    WHEN (COALESCE(effect, '') IN ('changed', 'would_change')
                        OR COALESCE(matched, 0) = 1
                        OR (effect IS NULL AND (COALESCE(new_media_file_id, 0) > 0
                            OR lower(trim(status)) IN ('changed', 'found', 'matched')))) THEN 'changed'
                    ELSE 'unchanged' END) VIRTUAL,
                sort_name TEXT COLLATE NOCASE
            );
CREATE UNIQUE INDEX IF NOT EXISTS runtime.idx_job_files_job_media
            ON job_files(job_id, media_file_id) WHERE media_file_id > 0;
CREATE UNIQUE INDEX IF NOT EXISTS runtime.idx_job_files_job_path
            ON job_files(job_id, file_path) WHERE media_file_id = 0 AND file_path IS NOT NULL;
CREATE INDEX IF NOT EXISTS runtime.idx_job_files_job_status
            ON job_files(job_id, status);
CREATE INDEX IF NOT EXISTS runtime.idx_job_files_media
            ON job_files(media_file_id);
CREATE INDEX IF NOT EXISTS runtime.idx_job_files_group
            ON job_files(job_id, data_group_id);
CREATE INDEX IF NOT EXISTS runtime.idx_job_files_job_outcome_name
            ON job_files(job_id, outcome, sort_name) WHERE outcome IS NOT NULL;
CREATE INDEX IF NOT EXISTS runtime.idx_job_files_job_name
            ON job_files(job_id, sort_name);
