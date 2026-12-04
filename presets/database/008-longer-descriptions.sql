-- A description of 400 characters, the length a preset's description holds in Tabularr, so Share carries the
-- longest description a person wrote there whole. A collection's description takes the same length.
-- Run once, by hand, with a user that may change tables, before the code that takes 400 characters goes up.
--
-- Widening a column keeps every row, and a second run of the whole file changes nothing and ends without an error.

ALTER TABLE versions MODIFY COLUMN description VARCHAR(400) NOT NULL;

ALTER TABLE collections MODIFY COLUMN description VARCHAR(400) NOT NULL;

INSERT INTO schema_versions (version, applied_at) VALUES (8, UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE version = version;
