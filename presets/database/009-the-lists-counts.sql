-- What the list for the app counts of each version, kept with the version: the length of its file, and the `[` and `{`
-- of its file and its texts. The approval writes both, because it gives a version its final name and texts and makes
-- it public, so each request for a part of the list reads two numbers for each version and none of its files, where
-- it would otherwise read up to 2,500 files of up to 64 KB each. A version that waits holds 0 until it is approved.
-- Run once, by hand, with a user that may change tables, before the code that reads the two columns goes up, and
-- approve nothing between this file and the upload, because the code that is up until then writes neither number.
--
-- The brackets are counted by the bytes they take away, which is right because a bracket is one byte and no other
-- character holds its byte. The third statement counts every approved version there is, which takes some seconds on
-- a table of many large files. A run that stopped is finished by running the file again, and a run after a whole one
-- changes nothing and ends without an error.

ALTER TABLE versions ADD COLUMN IF NOT EXISTS size INT UNSIGNED NOT NULL DEFAULT 0;

ALTER TABLE versions ADD COLUMN IF NOT EXISTS brackets INT UNSIGNED NOT NULL DEFAULT 0;

UPDATE versions SET size = LENGTH(json), brackets = LENGTH(CONCAT(json, name, category, description, words, made_with, changes)) - LENGTH(REPLACE(REPLACE(CONCAT(json, name, category, description, words, made_with, changes), '[', ''), '{', '')) WHERE state = 'approved';

INSERT INTO schema_versions (version, applied_at) VALUES (9, UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE version = version;
