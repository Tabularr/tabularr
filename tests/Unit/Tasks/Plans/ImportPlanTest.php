<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Plans;

use App\Tasks\Plans\ImportEntry;
use App\Tasks\Plans\ImportPlan;
use PHPUnit\Framework\TestCase;

final class ImportPlanTest extends TestCase
{
    public function testValidPlanCarriesModeDestinationAndEntries(): void
    {
        $result = ImportPlan::fromArray($this->raw());

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $plan = $result->getValue();
        self::assertInstanceOf(ImportPlan::class, $plan);
        self::assertSame('D:/Media/Movies', $plan->destinationDir);
        self::assertSame(ImportPlan::MODE_COPY, $plan->mode);
        self::assertFalse($plan->isMove());
        self::assertSame(['C:/Downloads/a.mkv', 'C:/Downloads/Set/b.mkv'], $plan->targetPaths());

        $entries = $plan->entries();
        self::assertCount(2, $entries);
        self::assertInstanceOf(ImportEntry::class, $entries[0]);
        self::assertSame('C:/Downloads/a.mkv', $entries[0]->targetPath());
        self::assertSame('D:/Media/Movies/Set/b.mkv', $entries[1]->newPath);
    }

    public function testMoveModeIsRecognized(): void
    {
        $result = ImportPlan::fromArray($this->raw(['mode' => ImportPlan::MODE_MOVE]));

        self::assertTrue($result->isSuccess());
        $plan = $result->getValue();
        self::assertInstanceOf(ImportPlan::class, $plan);
        self::assertTrue($plan->isMove());
    }

    /**
 * THE ONE THAT MATTERS MOST. `mode` decides whether the user's originals survive, so
 * an absent or unrecognized value must be a refusal and never a default. A plan that
 * quietly fell back to either answer would be wrong half the time, and the half that is
 * wrong the destructive way is unrecoverable.
 *
 * @param array<string, mixed> $override
 */
    #[\PHPUnit\Framework\Attributes\DataProvider('unusableModes')]
    public function testAnUnusableModeIsRefusedRatherThanDefaulted(array $override): void
    {
        $result = ImportPlan::fromArray($this->raw($override));

        self::assertTrue($result->isFailure(), 'A plan with no clear mode must not be usable.');
        self::assertStringContainsString('mode must be', $result->getMessage());
    }

    /** @return array<string, array{array<string, mixed>}> */
    public static function unusableModes(): array
    {
        return [
            'absent'        => [['mode' => null]],
            'empty'         => [['mode' => '']],
            'unknown word'  => [['mode' => 'import']],
            'wrong case'    => [['mode' => 'COPY']],
            'close but not' => [['mode' => 'moved']],
        ];
    }

    public function testAnEntryWithoutANewPathIsRefused(): void
    {
        $result = ImportPlan::fromArray($this->raw([
            'entries' => [['path' => 'C:/Downloads/a.mkv']],
        ]));

        self::assertTrue($result->isFailure());
        // The message has to explain the rule, not just name the field: a reader who did not
        // write this plan needs to know a dropped folder's subtree depends on it.
        self::assertStringContainsString('subtree', $result->getMessage());
    }

    public function testAnEntryWithAnEmptyPathIsRefused(): void
    {
        $result = ImportPlan::fromArray($this->raw([
            'entries' => [['path' => '   ', 'new_path' => 'D:/Media/Movies/a.mkv']],
        ]));

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('empty path', $result->getMessage());
    }

    public function testAMissingDestinationIsRefused(): void
    {
        $result = ImportPlan::fromArray($this->raw(['destination_dir' => '']));

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('Choose a destination folder.', $result->getMessage());
    }

    public function testTheEnvelopeVersionIsEnforced(): void
    {
        $result = ImportPlan::fromArray($this->raw(['version' => 2]));

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('version', $result->getMessage());
    }

    public function testNoEntriesIsRefused(): void
    {
        $result = ImportPlan::fromArray($this->raw(['entries' => []]));

        self::assertTrue($result->isFailure());
    }

    /**
 * Every string this plan takes is trimmed before it is judged, and each
 * trim is its own guard: a whitespace-only value must read as absent, not
 * as a destination / a source path / a destination path made of spaces.
 *
 * @param array<string, mixed> $plan
 */
    #[\PHPUnit\Framework\Attributes\DataProvider('whitespaceOnlyFields')]
    public function testAWhitespaceOnlyValueReadsAsAbsent(string $why, array $plan): void
    {
        self::assertTrue(ImportPlan::fromArray($plan)->isFailure(), $why);
    }

    /**
 * @return iterable<string, array{string, array<string, mixed>}>
 */
    public static function whitespaceOnlyFields(): iterable
    {
        $entry = ['path' => 'D:/in/a.mkv', 'new_path' => 'D:/out/a.mkv'];

        yield 'destination_dir' => ['a destination of spaces is no destination', [
            'version' => 1, 'destination_dir' => '   ', 'mode' => 'copy', 'entries' => [$entry],
        ]];
        yield 'mode' => ['a mode of spaces is not "move" or "copy"', [
            'version' => 1, 'destination_dir' => 'D:/out', 'mode' => "  \t ", 'entries' => [$entry],
        ]];
        yield 'entry path' => ['a source of spaces is no source', [
            'version' => 1, 'destination_dir' => 'D:/out', 'mode' => 'copy',
            'entries' => [['path' => '   ', 'new_path' => 'D:/out/a.mkv']],
        ]];
        yield 'entry new_path' => ['a destination of spaces is no destination', [
            'version' => 1, 'destination_dir' => 'D:/out', 'mode' => 'copy',
            'entries' => [['path' => 'D:/in/a.mkv', 'new_path' => '  ']],
        ]];
    }

    /**
 * The refusal names the entry it is about - a plan with hundreds of files
 * is unusable otherwise, and the sentence is the only place the offending
 * path appears.
 */
    public function testTheMissingDestinationRefusalNamesTheEntry(): void
    {
        $result = ImportPlan::fromArray([
            'version' => 1,
            'destination_dir' => 'D:/out',
            'mode' => 'copy',
            'entries' => [
                ['path' => 'D:/in/good.mkv', 'new_path' => 'D:/out/good.mkv'],
                ['path' => 'D:/in/bad.mkv'],
            ],
        ]);

        self::assertTrue($result->isFailure());
        // The whole sentence, not a fragment of it: the second half is the only
        // place the plan explains WHY an import states every destination, and a
        // fragment assertion lets either half of the concatenation be dropped.
        self::assertSame(
            'Entry D:\\in\\bad.mkv has no new_path. An import states every '
            . 'destination explicitly so a dropped folder keeps its subtree.',
            $result->getMessage(),
        );
    }

    /**
     * The typed destination and mode are trimmed, and an entry's paths are kept exactly,
     * because they name files and a name may end in a space.
     */
    public function testTypedValuesAreTrimmedAndEntryPathsKeptExactly(): void
    {
        $result = ImportPlan::fromArray([
            'version' => 1,
            'destination_dir' => '  D:/out  ',
            'mode' => '  copy  ',
            'entries' => [['path' => '/in/a.mkv ', 'new_path' => '/out/a.mkv ']],
        ]);

        self::assertTrue($result->isSuccess(), (string) $result->getMessage());
        $plan = $result->getValue();
        self::assertInstanceOf(ImportPlan::class, $plan);
        self::assertSame('D:/out', $plan->destinationDir);
        self::assertSame('copy', $plan->mode);
        $entry = $plan->entries()[0];
        self::assertSame(['/in/a.mkv ', '/out/a.mkv '], [$entry->path, $entry->newPath]);
    }

    /**
 * An import entry deliberately carries NO `media_file_id`. See {@see ImportEntry}. A
 * plan naming one is accepted (the field is simply not read), but the entry type must
 * stay distinct from `FileOpEntry` so a task cannot confuse an import with a copy.
 */
    public function testEntriesAreImportEntriesAndNotFileOpEntries(): void
    {
        $result = ImportPlan::fromArray($this->raw());

        self::assertTrue($result->isSuccess());
        $plan = $result->getValue();
        self::assertInstanceOf(ImportPlan::class, $plan);
        foreach ($plan->entries() as $entry) {
            self::assertInstanceOf(ImportEntry::class, $entry);
        }
    }

    /**
 * @param array<string, mixed> $override
 * @return array<string, mixed>
 */
    private function raw(array $override = []): array
    {
        return [
            'version'         => 1,
            'mode'            => ImportPlan::MODE_COPY,
            'destination_dir' => 'D:/Media/Movies',
            'entries'         => [
                ['path' => 'C:/Downloads/a.mkv', 'new_path' => 'D:/Media/Movies/a.mkv'],
                ['path' => 'C:/Downloads/Set/b.mkv', 'new_path' => 'D:/Media/Movies/Set/b.mkv'],
            ],
            ...$override,
        ];
    }
}
