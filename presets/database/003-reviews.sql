-- Reviewing: which version of a preset is public, what was decided and why, who is blocked, and how each
-- preset looks in another release.
-- Run once, by hand, with a user that may change tables. Times are UTC.

ALTER TABLE presets
    ADD COLUMN public_number SMALLINT UNSIGNED NULL,
    ADD KEY presets_public_number (public_number);

ALTER TABLE versions
    ADD COLUMN search TEXT NOT NULL DEFAULT (''),
    ADD COLUMN drawn_with VARCHAR(40) NOT NULL DEFAULT '',
    ADD COLUMN decided_at DATETIME NULL,
    ADD COLUMN edited VARCHAR(60) NOT NULL DEFAULT '',
    ADD COLUMN reason VARCHAR(20) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT '',
    ADD COLUMN note VARCHAR(500) NOT NULL DEFAULT '',
    ADD COLUMN is_told TINYINT UNSIGNED NOT NULL DEFAULT 0;

ALTER TABLE drafts ADD COLUMN drawn_with VARCHAR(40) NOT NULL DEFAULT '';

ALTER TABLE drawings
    ADD COLUMN drawn_with VARCHAR(40) NOT NULL DEFAULT '' AFTER number,
    DROP PRIMARY KEY,
    ADD PRIMARY KEY (preset, number, drawn_with, name);

CREATE TABLE release_results (
    preset CHAR(8) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    number SMALLINT UNSIGNED NOT NULL,
    drawn_with VARCHAR(40) NOT NULL,
    result VARCHAR(10) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    notes MEDIUMTEXT NOT NULL,
    facts MEDIUMTEXT NOT NULL,
    made_at DATETIME NOT NULL,
    PRIMARY KEY (preset, number, drawn_with),
    KEY release_results_drawn_with (drawn_with, result),
    CONSTRAINT release_results_version FOREIGN KEY (preset, number) REFERENCES versions (preset, number) ON DELETE CASCADE
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_bin;

CREATE TABLE decisions (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    made_at DATETIME NOT NULL,
    what VARCHAR(10) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    person BIGINT UNSIGNED NULL,
    preset CHAR(8) CHARACTER SET ascii COLLATE ascii_bin NULL,
    number SMALLINT UNSIGNED NULL,
    name VARCHAR(60) NOT NULL DEFAULT '',
    reason VARCHAR(20) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT '',
    note VARCHAR(500) NOT NULL DEFAULT '',
    PRIMARY KEY (id),
    KEY decisions_made_at (made_at),
    KEY decisions_person (person),
    CONSTRAINT decisions_person FOREIGN KEY (person) REFERENCES people (github_id) ON DELETE SET NULL
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_bin;

CREATE TABLE blocks (
    person BIGINT UNSIGNED NOT NULL,
    made_at DATETIME NOT NULL,
    reason VARCHAR(20) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    note VARCHAR(500) NOT NULL,
    PRIMARY KEY (person)
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_bin;

CREATE TABLE site_values (
    name VARCHAR(20) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    value VARCHAR(100) NOT NULL,
    PRIMARY KEY (name)
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_bin;

INSERT INTO schema_versions (version, applied_at) VALUES (3, UTC_TIMESTAMP());
