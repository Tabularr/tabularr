-- Submitting: a person's draft, the presets they sent, and how each looks.
-- Run once, by hand, with a user that may change tables. Times are UTC.

ALTER TABLE sign_ins ADD COLUMN leads_to VARCHAR(40) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT '/account';

CREATE TABLE drafts (
    person BIGINT UNSIGNED NOT NULL,
    made_at DATETIME NOT NULL,
    kind VARCHAR(10) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    name VARCHAR(200) NOT NULL,
    made_with VARCHAR(60) NOT NULL,
    json MEDIUMTEXT NOT NULL,
    facts MEDIUMTEXT NOT NULL,
    PRIMARY KEY (person),
    KEY drafts_made_at (made_at),
    CONSTRAINT drafts_person FOREIGN KEY (person) REFERENCES people (github_id) ON DELETE CASCADE
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_bin;

CREATE TABLE draft_drawings (
    person BIGINT UNSIGNED NOT NULL,
    name VARCHAR(10) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    html MEDIUMTEXT NOT NULL,
    PRIMARY KEY (person, name),
    CONSTRAINT draft_drawings_person FOREIGN KEY (person) REFERENCES drafts (person) ON DELETE CASCADE
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_bin;

CREATE TABLE presets (
    id CHAR(8) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    kind VARCHAR(10) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    author BIGINT UNSIGNED NULL,
    made_at DATETIME NOT NULL,
    PRIMARY KEY (id),
    KEY presets_author (author),
    CONSTRAINT presets_author FOREIGN KEY (author) REFERENCES people (github_id) ON DELETE CASCADE
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_bin;

CREATE TABLE versions (
    preset CHAR(8) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    number SMALLINT UNSIGNED NOT NULL,
    state VARCHAR(10) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    name VARCHAR(60) NOT NULL,
    category VARCHAR(60) NOT NULL,
    description VARCHAR(300) NOT NULL,
    words VARCHAR(120) NOT NULL,
    license VARCHAR(20) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    made_with VARCHAR(60) NOT NULL,
    json MEDIUMTEXT NOT NULL,
    json_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    facts MEDIUMTEXT NOT NULL,
    sent_at DATETIME NOT NULL,
    PRIMARY KEY (preset, number),
    KEY versions_state (state, sent_at),
    KEY versions_json_hash (json_hash),
    CONSTRAINT versions_preset FOREIGN KEY (preset) REFERENCES presets (id) ON DELETE CASCADE
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_bin;

CREATE TABLE drawings (
    preset CHAR(8) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    number SMALLINT UNSIGNED NOT NULL,
    name VARCHAR(10) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    html MEDIUMTEXT NOT NULL,
    PRIMARY KEY (preset, number, name),
    CONSTRAINT drawings_version FOREIGN KEY (preset, number) REFERENCES versions (preset, number) ON DELETE CASCADE
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_bin;

INSERT INTO schema_versions (version, applied_at) VALUES (2, UTC_TIMESTAMP());
