<?php

declare(strict_types=1);

namespace Tests\Unit\PHPStan;

use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;
use Tests\PHPStan\Rules\MediaFilesBackboneMustNotGrowRule;

/**
 * @extends RuleTestCase<MediaFilesBackboneMustNotGrowRule>
 */
final class MediaFilesBackboneMustNotGrowRuleTest extends RuleTestCase
{
    private const string MESSAGE = '%s adds a column to the media_files backbone, which is not allowed '
        . '(owner rule, standing). This table is append-only and only ever grows, so every column is '
        . 'paid for on every row forever. Put a fact true of a SUBSET of rows in its own side table '
        . 'keyed by media_file_id (see media_file_trash_entries, which is where media_files.trashed_path was '
        . 'evicted to by V41EvictTrashedPathToSideTable); put "what happened to this file" in '
        . 'media_file_events; put regenerable data in the mediainfo_* tables or a cache. '
        . 'See CurrentSchema::mediaFilesColumnSql() and MediaFilesBackboneColumnsTest.';

    protected function getRule(): Rule
    {
        return new MediaFilesBackboneMustNotGrowRule(
            'media_files',
            ['addColumnIfMissing'],
            ['exec', 'query', 'prepare'],
        );
    }

    public function testFlagsColumnAdditionsToTheBackboneThroughTheHelperAndThroughRawSql(): void
    {
        $this->analyse(
            [__DIR__ . '/../../PHPStan/data/media-files-backbone-must-not-grow.php'],
            [
                [\sprintf(self::MESSAGE, "addColumnIfMissing(…, 'media_files', …)"), 19],
                [\sprintf(self::MESSAGE, 'ALTER TABLE media_files ADD COLUMN'), 20],
                // `ADD <col>` with COLUMN omitted, and a double-quoted table name: both
                // are legal SQLite and both widen the row.
                [\sprintf(self::MESSAGE, 'ALTER TABLE media_files ADD COLUMN'), 21],
            ],
        );
    }
}
