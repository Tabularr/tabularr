-- Tabularr's own presets have no stars, downloads, or rating form. What the website held for them goes, once.
-- Run once, by hand, with a user that may change tables.
--
-- A rating, a download a person took, a total, and a burst of ratings of one of Tabularr's own have no `community`.
-- Reports of them stay: a report is about what a preset holds, and hides none of Tabularr's own.

DELETE FROM ratings WHERE community IS NULL;

DELETE FROM person_downloads WHERE community IS NULL;

DELETE FROM totals WHERE community IS NULL;

DELETE FROM bursts WHERE community IS NULL AND preset IS NOT NULL;

INSERT INTO schema_versions (version, applied_at) VALUES (6, UTC_TIMESTAMP());
