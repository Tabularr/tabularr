-- The list for the app's preset browser: an app's saves apart from the website's downloads, and what a
-- new version changed, in its author's words.
-- Run once, by hand, with a user that may change tables. Times are UTC.
--
-- Until now an app's save counted as a download. The two are counted apart from here on, and what was
-- counted before stays a download.
--
-- Each column is added only where it is missing, so a run that stopped between them is finished by running the
-- file again, and a run after a whole one changes nothing and ends without an error.

SET @step = IF((SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'totals' AND column_name = 'saves') = 0, 'ALTER TABLE totals ADD COLUMN saves INT UNSIGNED NOT NULL DEFAULT 0', 'DO 0');
PREPARE step FROM @step;
EXECUTE step;
DEALLOCATE PREPARE step;

SET @step = IF((SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'versions' AND column_name = 'changes') = 0, 'ALTER TABLE versions ADD COLUMN changes VARCHAR(300) NOT NULL DEFAULT ''''', 'DO 0');
PREPARE step FROM @step;
EXECUTE step;
DEALLOCATE PREPARE step;

INSERT INTO schema_versions (version, applied_at) VALUES (5, UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE version = version;
