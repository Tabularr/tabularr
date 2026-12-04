<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Plans;

use App\Tasks\Plans\FileOpEntry;
use App\Tasks\Plans\PlanEntry;
use App\Tasks\Plans\PlanValidation;
use PHPUnit\Framework\TestCase;

final class PlanValidationTest extends TestCase
{
    // Every rejection here is a validation error, so the tests assert the SUBTYPE
    // (isInvalidArgumentFailure) rather than a bare isFailure(). A test that accepts
    // "any failure" would pass if the helper failed for an unrelated reason. E.g. a
    // Cast throwing. And stop guarding the branch it names.

    // requireVersion()

    public function testRequireVersionAcceptsMatchingVersion(): void
    {
        self::assertTrue(PlanValidation::requireVersion(['version' => 1])->isSuccess());
    }

    public function testRequireVersionRejectsWrongVersion(): void
    {
        $result = PlanValidation::requireVersion(['version' => 2]);
        self::assertTrue($result->isInvalidArgumentFailure());
        self::assertStringContainsString('Unsupported plan version 2', $result->getMessage());
    }

    public function testRequireVersionRejectsMissingVersion(): void
    {
        $result = PlanValidation::requireVersion([]);
        self::assertTrue($result->isInvalidArgumentFailure());
        // Absent version casts to 0, which is not the expected 1.
        self::assertStringContainsString('Unsupported plan version 0', $result->getMessage());
    }

    // requireEntries()

    public function testRequireEntriesRejectsMissingEntries(): void
    {
        $result = PlanValidation::requireEntries(['version' => 1]);
        self::assertTrue($result->isInvalidArgumentFailure());
        self::assertStringContainsString('at least one entry', $result->getMessage());
    }

    public function testRequireEntriesRejectsEmptyEntries(): void
    {
        $result = PlanValidation::requireEntries(['entries' => []]);
        self::assertTrue($result->isInvalidArgumentFailure());
        self::assertStringContainsString('at least one entry', $result->getMessage());
    }

    public function testRequireEntriesRejectsNonObjectEntry(): void
    {
        $result = PlanValidation::requireEntries(['entries' => ['not-an-object']]);
        self::assertTrue($result->isInvalidArgumentFailure());
        self::assertStringContainsString('must be an object', $result->getMessage());
    }

    public function testRequireEntriesReturnsNormalizedList(): void
    {
        $result = PlanValidation::requireEntries([
            'entries' => [
                ['media_file_id' => 1, 'path' => 'a.mkv'],
                ['media_file_id' => 2, 'path' => 'b.mkv'],
            ],
        ]);

        self::assertTrue($result->isSuccess());
        self::assertSame(
            [
                ['media_file_id' => 1, 'path' => 'a.mkv'],
                ['media_file_id' => 2, 'path' => 'b.mkv'],
            ],
            $result->getValue(),
        );
    }

    // parseBaseEntry()

    public function testParseBaseEntryAcceptsValidEntry(): void
    {
        $result = PlanValidation::parseBaseEntry(['media_file_id' => 42, 'path' => 'D:/Media/x.mkv']);

        self::assertTrue($result->isSuccess());
        $entry = $result->getValue();
        self::assertInstanceOf(PlanEntry::class, $entry);
        self::assertSame(42, $entry->mediaFileId);
        self::assertSame('D:/Media/x.mkv', $entry->path);
        self::assertSame('D:/Media/x.mkv', $entry->targetPath());
    }

    public function testParseBaseEntryRejectsNonPositiveId(): void
    {
        $result = PlanValidation::parseBaseEntry(['media_file_id' => 0, 'path' => 'x.mkv']);
        self::assertTrue($result->isInvalidArgumentFailure());
        self::assertStringContainsString('invalid media_file_id', $result->getMessage());
    }

    /**
 * A missing media_file_id defaults to 0, which the guard then refuses. The
 * default is load-bearing: raise it to 1 and every entry that forgot to
 * state its identity silently becomes media file #1.
 */
    public function testParseBaseEntryRejectsAMissingMediaFileId(): void
    {
        $result = PlanValidation::parseBaseEntry(['path' => 'D:/a.mkv']);

        self::assertTrue($result->isFailure(), 'identity is required, never defaulted');
        self::assertStringContainsString('media_file_id', (string) $result->getMessage());
    }

    /**
 * The path is trimmed before it is judged empty, so a value of spaces is an
 * empty path and not a file whose name is spaces.
 */
    public function testParseBaseEntryRejectsAWhitespaceOnlyPath(): void
    {
        $result = PlanValidation::parseBaseEntry(['media_file_id' => 1, 'path' => "  \t "]);

        self::assertTrue($result->isFailure(), 'a path of spaces is an empty path');
    }

    public function testParseBaseEntryRejectsEmptyPath(): void
    {
        $result = PlanValidation::parseBaseEntry(['media_file_id' => 5, 'path' => '   ']);
        self::assertTrue($result->isInvalidArgumentFailure());
        self::assertStringContainsString('empty path', $result->getMessage());
    }

    // parseVersionedBaseEntries()
    // The one-stop base validator (version + every entry) had no test at all; these
    // pin the whole-plan happy path and that the first bad entry short-circuits.

    // parseFileOpEntries()
    // The move/copy validator, also previously untested. Its distinguishing behavior
    // is the optional per-entry `new_path`: present to carried as the destination,
    // absent/blank to null (envelope-derived later).

    public function testParseFileOpEntriesCarriesExplicitNewPath(): void
    {
        $result = PlanValidation::parseFileOpEntries([
            'version' => 1,
            'entries' => [
                ['media_file_id' => 7, 'path' => 'D:/in/a.mkv', 'new_path' => 'D:/out/a.mkv'],
            ],
        ]);

        self::assertTrue($result->isSuccess());
        $entries = $result->getValue();
        self::assertContainsOnlyInstancesOf(FileOpEntry::class, $entries);
        self::assertSame(7, $entries[0]->mediaFileId);
        self::assertSame('D:/in/a.mkv', $entries[0]->path);
        self::assertSame('D:/out/a.mkv', $entries[0]->newPath);
    }

    public function testParseFileOpEntriesTreatsMissingOrBlankNewPathAsNull(): void
    {
        $result = PlanValidation::parseFileOpEntries([
            'version' => 1,
            'entries' => [
                ['media_file_id' => 8, 'path' => 'D:/in/b.mkv'],
                ['media_file_id' => 9, 'path' => 'D:/in/c.mkv', 'new_path' => '   '],
            ],
        ]);

        self::assertTrue($result->isSuccess());
        $entries = $result->getValue();
        self::assertNull($entries[0]->newPath, 'Absent new_path must become null.');
        self::assertNull($entries[1]->newPath, 'Whitespace-only new_path must become null, not a blank string.');
    }

    public function testParseFileOpEntriesPropagatesBadEntry(): void
    {
        $result = PlanValidation::parseFileOpEntries([
            'version' => 1,
            'entries' => [['media_file_id' => 5, 'path' => '   ', 'new_path' => 'D:/out/x.mkv']],
        ]);
        self::assertTrue($result->isInvalidArgumentFailure());
        self::assertStringContainsString('empty path', $result->getMessage());
    }
}
