-- Collections: a named set of public presets, by an author or by the project, that a person looked at by hand
-- before it shows. Run once, by hand, with a user that may change tables. Times are UTC.
--
-- A collection's `author` is null for the project's own. A member names any preset by its id, Tabularr's own
-- included, and `community` holds the id again for one a person made, so that its end takes the row along.
-- A run that stopped between the tables is finished by running the file again, and a run after a whole one
-- changes nothing and ends without an error.

CREATE TABLE IF NOT EXISTS collections (
    id CHAR(8) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    author BIGINT UNSIGNED NULL,
    name VARCHAR(60) NOT NULL,
    description VARCHAR(300) NOT NULL,
    state VARCHAR(10) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    made_at DATETIME NOT NULL,
    decided_at DATETIME NULL,
    note VARCHAR(500) NOT NULL DEFAULT '',
    PRIMARY KEY (id),
    KEY collections_author (author),
    KEY collections_state (state, made_at),
    CONSTRAINT collections_author FOREIGN KEY (author) REFERENCES people (github_id) ON DELETE CASCADE
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_bin;

CREATE TABLE IF NOT EXISTS collection_presets (
    collection CHAR(8) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    preset CHAR(8) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    community CHAR(8) CHARACTER SET ascii COLLATE ascii_bin NULL,
    position SMALLINT UNSIGNED NOT NULL,
    PRIMARY KEY (collection, preset),
    KEY collection_presets_preset (preset),
    KEY collection_presets_community (community),
    CONSTRAINT collection_presets_collection FOREIGN KEY (collection) REFERENCES collections (id) ON DELETE CASCADE,
    CONSTRAINT collection_presets_community FOREIGN KEY (community) REFERENCES presets (id) ON DELETE CASCADE
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_bin;

INSERT INTO schema_versions (version, applied_at) VALUES (7, UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE version = version;
