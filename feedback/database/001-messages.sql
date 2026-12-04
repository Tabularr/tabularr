-- The messages the form keeps, and when the last notice of them was mailed.
-- Run once, by hand, with a user that may change tables. Times are UTC.
-- No column holds an internet address.

CREATE TABLE schema_versions (
    version SMALLINT UNSIGNED NOT NULL,
    applied_at DATETIME NOT NULL,
    PRIMARY KEY (version)
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_bin;

CREATE TABLE messages (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    form CHAR(24) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    kind ENUM('problem', 'idea', 'other') NOT NULL,
    message TEXT NOT NULL,
    reply VARCHAR(200) NOT NULL,
    app VARCHAR(200) NOT NULL,
    received_at DATETIME NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY messages_form (form),
    KEY messages_received_at (received_at)
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_bin;

CREATE TABLE notices (
    id TINYINT UNSIGNED NOT NULL,
    last_message BIGINT UNSIGNED NOT NULL,
    sent_at DATETIME NULL,
    PRIMARY KEY (id)
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_bin;

INSERT INTO notices (id, last_message, sent_at) VALUES (1, 0, NULL);

INSERT INTO schema_versions (version, applied_at) VALUES (1, UTC_TIMESTAMP());
