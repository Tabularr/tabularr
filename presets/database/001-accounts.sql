-- The accounts: who signed in, their sessions, the sign-ins under way, and the counts of the limits.
-- Run once, by hand, with a user that may change tables. Times are UTC.

CREATE TABLE schema_versions (
    version SMALLINT UNSIGNED NOT NULL,
    applied_at DATETIME NOT NULL,
    PRIMARY KEY (version)
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_bin;

CREATE TABLE people (
    github_id BIGINT UNSIGNED NOT NULL,
    login VARCHAR(100) NOT NULL,
    github_since DATE NOT NULL,
    first_day DATE NOT NULL,
    last_day DATE NOT NULL,
    PRIMARY KEY (github_id),
    KEY people_last_day (last_day)
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_bin;

CREATE TABLE sessions (
    token_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    person BIGINT UNSIGNED NOT NULL,
    signed_in_at DATETIME NOT NULL,
    expires_at DATETIME NOT NULL,
    PRIMARY KEY (token_hash),
    KEY sessions_person (person),
    KEY sessions_expires_at (expires_at),
    CONSTRAINT sessions_person FOREIGN KEY (person) REFERENCES people (github_id) ON DELETE CASCADE
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_bin;

CREATE TABLE sign_ins (
    state_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    browser_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    expires_at DATETIME NOT NULL,
    PRIMARY KEY (state_hash),
    KEY sign_ins_expires_at (expires_at)
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_bin;

CREATE TABLE limit_keys (
    day DATE NOT NULL,
    secret CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    PRIMARY KEY (day)
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_bin;

CREATE TABLE limits (
    what VARCHAR(20) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    who CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    since DATETIME NOT NULL,
    hits INT UNSIGNED NOT NULL,
    PRIMARY KEY (what, who, since),
    KEY limits_since (since)
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_bin;

INSERT INTO schema_versions (version, applied_at) VALUES (1, UTC_TIMESTAMP());
