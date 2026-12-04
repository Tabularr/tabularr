-- Ratings, downloads, and reports: what people think of a preset, how often it was taken, and what was
-- said against it.
-- Run once, by hand, with a user that may change tables. Times are UTC.
--
-- A column `preset` holds the id of any preset, Tabularr's own included, which are in no table. The column
-- `community` beside it holds the id again for one a person made, so that its end deletes the row.

ALTER TABLE presets
    ADD COLUMN public_since DATETIME NULL,
    ADD COLUMN hidden_at DATETIME NULL,
    ADD COLUMN is_fine TINYINT UNSIGNED NOT NULL DEFAULT 0;

UPDATE presets SET public_since = (SELECT MIN(v.decided_at) FROM versions v WHERE v.preset = presets.id AND v.state = 'approved') WHERE public_number IS NOT NULL;

CREATE TABLE ratings (
    person BIGINT UNSIGNED NOT NULL,
    preset CHAR(8) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    community CHAR(8) CHARACTER SET ascii COLLATE ascii_bin NULL,
    stars TINYINT UNSIGNED NOT NULL,
    rated_at DATETIME NOT NULL,
    PRIMARY KEY (person, preset),
    KEY ratings_preset (preset, rated_at),
    KEY ratings_community (community),
    CONSTRAINT ratings_person FOREIGN KEY (person) REFERENCES people (github_id) ON DELETE CASCADE,
    CONSTRAINT ratings_community FOREIGN KEY (community) REFERENCES presets (id) ON DELETE CASCADE
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_bin;

CREATE TABLE person_downloads (
    person BIGINT UNSIGNED NOT NULL,
    preset CHAR(8) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    community CHAR(8) CHARACTER SET ascii COLLATE ascii_bin NULL,
    PRIMARY KEY (person, preset),
    KEY person_downloads_community (community),
    CONSTRAINT person_downloads_person FOREIGN KEY (person) REFERENCES people (github_id) ON DELETE CASCADE,
    CONSTRAINT person_downloads_community FOREIGN KEY (community) REFERENCES presets (id) ON DELETE CASCADE
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_bin;

CREATE TABLE totals (
    preset CHAR(8) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    community CHAR(8) CHARACTER SET ascii COLLATE ascii_bin NULL,
    downloads INT UNSIGNED NOT NULL DEFAULT 0,
    ratings INT UNSIGNED NOT NULL DEFAULT 0,
    stars INT UNSIGNED NOT NULL DEFAULT 0,
    PRIMARY KEY (preset),
    KEY totals_community (community),
    CONSTRAINT totals_community FOREIGN KEY (community) REFERENCES presets (id) ON DELETE CASCADE
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_bin;

CREATE TABLE voids (
    person BIGINT UNSIGNED NOT NULL,
    made_at DATETIME NOT NULL,
    PRIMARY KEY (person)
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_bin;

CREATE TABLE bursts (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    kind VARCHAR(10) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    preset CHAR(8) CHARACTER SET ascii COLLATE ascii_bin NULL,
    community CHAR(8) CHARACTER SET ascii COLLATE ascii_bin NULL,
    author BIGINT UNSIGNED NULL,
    found_at DATETIME NOT NULL,
    PRIMARY KEY (id),
    KEY bursts_community (community),
    KEY bursts_author (author),
    CONSTRAINT bursts_community FOREIGN KEY (community) REFERENCES presets (id) ON DELETE CASCADE,
    CONSTRAINT bursts_author FOREIGN KEY (author) REFERENCES people (github_id) ON DELETE CASCADE
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_bin;

CREATE TABLE burst_people (
    burst INT UNSIGNED NOT NULL,
    person BIGINT UNSIGNED NOT NULL,
    PRIMARY KEY (burst, person),
    KEY burst_people_person (person),
    CONSTRAINT burst_people_burst FOREIGN KEY (burst) REFERENCES bursts (id) ON DELETE CASCADE,
    CONSTRAINT burst_people_person FOREIGN KEY (person) REFERENCES people (github_id) ON DELETE CASCADE
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_bin;

CREATE TABLE reports (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    preset CHAR(8) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    community CHAR(8) CHARACTER SET ascii COLLATE ascii_bin NULL,
    made_at DATETIME NOT NULL,
    reason VARCHAR(20) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    said VARCHAR(1000) NOT NULL DEFAULT '',
    email VARCHAR(254) NOT NULL DEFAULT '',
    reporter VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT '',
    state VARCHAR(10) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    closed_at DATETIME NULL,
    is_told TINYINT UNSIGNED NOT NULL DEFAULT 0,
    PRIMARY KEY (id),
    KEY reports_preset (preset, state),
    KEY reports_state (state, made_at),
    KEY reports_community (community),
    CONSTRAINT reports_community FOREIGN KEY (community) REFERENCES presets (id) ON DELETE CASCADE
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_bin;

CREATE TABLE report_keys (
    preset CHAR(8) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    community CHAR(8) CHARACTER SET ascii COLLATE ascii_bin NULL,
    secret CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    PRIMARY KEY (preset),
    KEY report_keys_community (community),
    CONSTRAINT report_keys_community FOREIGN KEY (community) REFERENCES presets (id) ON DELETE CASCADE
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_bin;

INSERT INTO schema_versions (version, applied_at) VALUES (4, UTC_TIMESTAMP());
