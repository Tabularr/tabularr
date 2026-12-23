<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Plans;

use App\Config\Model\MediaKind;
use App\Core\Utils\NameMark;
use App\Library\Rename\FilenameTemplateEngine;
use App\Library\Rename\TemplateContext;
use App\Tasks\Plans\RenameEntry;
use App\Tasks\Plans\RenamePlan;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class RenamePlanTest extends TestCase
{
    public function testAcceptsExplicitPlan(): void
    {
        $result = RenamePlan::fromArray([
            'version' => 1,
            'mode'    => 'explicit',
            'ask_connections_to_rescan' => true,
            'entries' => [
                ['media_file_id' => 1, 'path' => 'D:/m/old.mkv', 'new_name' => 'new.mkv'],
            ],
        ]);

        self::assertTrue($result->isSuccess());
        $plan = $result->getValue();
        self::assertInstanceOf(RenamePlan::class, $plan);
        self::assertSame(RenamePlan::MODE_EXPLICIT, $plan->mode);
        self::assertTrue($plan->askConnections);
        self::assertFalse($plan->numberConflicts);
        self::assertNull($plan->rules);
        $entries = $plan->entries();
        self::assertInstanceOf(RenameEntry::class, $entries[0]);
        self::assertSame('new.mkv', $entries[0]->newName);
        self::assertSame(0, $entries[0]->index);
    }

    public function testExplicitPlanCanNumberConflicts(): void
    {
        $result = RenamePlan::fromArray([
            'version' => 1,
            'mode' => 'explicit',
            'number_conflicts' => true,
            'entries' => [['media_file_id' => 1, 'path' => 'D:/m/old.mkv', 'new_name' => 'new.mkv']],
        ]);

        self::assertTrue($result->isSuccess());
        $plan = $result->getValue();
        self::assertInstanceOf(RenamePlan::class, $plan);
        self::assertTrue($plan->numberConflicts);
    }

    /** An explicit plan names the task it undoes, and no other mode carries one. */
    public function testOnlyAnExplicitPlanCarriesTheTaskItUndoes(): void
    {
        $undoOf = static function (string $mode, mixed $undoOf): int {
            $result = RenamePlan::fromArray([
                'version' => 1,
                'mode'    => $mode,
                'undo_of' => $undoOf,
                'rules'   => [],
                'entries' => [['media_file_id' => 1, 'path' => 'D:/m/new.mkv', 'new_name' => 'old.mkv']],
            ]);
            self::assertTrue($result->isSuccess());
            $plan = $result->getValue();
            self::assertInstanceOf(RenamePlan::class, $plan);

            return $plan->undoOf;
        };

        self::assertSame([12, 0, 0, 0], [
            $undoOf('explicit', '12'),
            $undoOf('explicit', null),
            $undoOf('explicit', -3),
            $undoOf('rules', 12),
        ]);
    }

    /** Only an undo names the folder a file goes back to, and only one beside, above, or below its own. */
    #[DataProvider('foldersAnUndoNames')]
    public function testAnUndoPutsAFileBackInAFolderOfItsTitleOnly(string $folder, int $undoOf, ?string $taken): void
    {
        $result = RenamePlan::fromArray([
            'version' => 1,
            'mode'    => 'explicit',
            'undo_of' => $undoOf,
            'renumbers' => true,
            'put_watch_history_back' => true,
            'entries' => [['media_file_id' => 1, 'path' => '/tv/Show/Season 01/new.mkv', 'new_name' => 'old.mkv', 'new_folder' => $folder]],
        ]);

        self::assertSame($taken !== null, $result->isSuccess());
        if ($taken !== null) {
            $plan = $result->getValue();
            self::assertInstanceOf(RenamePlan::class, $plan);
            self::assertSame($taken, $plan->entries()[0]->newFolder);
            self::assertSame([$undoOf > 0, $undoOf > 0], [$plan->renumbers, $plan->putWatchHistoryBack]);
        }
    }

    /** @return iterable<string, array{0: string, 1: int, 2: string|null}> */
    public static function foldersAnUndoNames(): iterable
    {
        yield 'beside' => ['/tv/Show/Season 02', 4, '/tv/Show/Season 02'];
        yield 'above' => ['/tv/Show', 4, '/tv/Show'];
        yield 'below' => ['/tv/Show/Season 01/Part', 4, '/tv/Show/Season 01/Part'];
        yield 'none' => ['', 4, ''];
        yield 'no undo' => ['/tv/Show/Season 02', 0, ''];
        yield 'another title' => ['/tv/Other/Season 02', 4, null];
        yield 'elsewhere' => ['/etc', 4, null];
        yield 'a way out' => ['/tv/Show/../Other', 4, null];
    }

    /** A plan of the Naming Formats names each episode by the type of its series, a movie with its own format, and no other kind. */
    public function testATemplatePlanOfTheNamingFormatsNamesEachFileWithItsFormat(): void
    {
        $plan = RenamePlan::fromArray([
            'version' => 1,
            'mode' => RenamePlan::MODE_TEMPLATE,
            'naming_formats' => [
                'standard_episode' => ['template' => '{Series Title} - S{season:00}E{episode:00}', 'label' => 'Standard Episode Format'],
                'daily_episode'    => ['template' => '{Series Title} - {Air-Date}', 'label' => 'Daily Episode Format'],
                'anime_episode'    => ['template' => '{Series Title} - {absolute:000}', 'label' => 'Anime Episode Format'],
                'standard_movie'   => ['template' => '{Movie Title}', 'label' => 'Standard Movie Format'],
                'other'            => ['template' => '{Title}', 'label' => 'Not a format'],
            ],
            'entries' => [
                ['media_file_id' => 1, 'path' => '/tv/a.mkv'],
                ['media_file_id' => 2, 'path' => '/tv/b.mkv', 'series_type' => 'daily'],
                ['media_file_id' => 3, 'path' => '/tv/c.mkv', 'series_type' => 'anime'],
            ],
        ])->getValue();

        self::assertInstanceOf(RenamePlan::class, $plan);
        [$standard, $daily, $anime] = $plan->entries();
        $label = static fn(RenameEntry $entry, ?MediaKind $kind, int $season = 1, bool $absolute = true): ?string => $plan->templateFor(
            $entry,
            TemplateContext::fromArray(['season' => $season, ...($absolute ? [FilenameTemplateEngine::ABSOLUTE_NUMBERS_KEY => true] : [])], $kind),
        )['label'] ?? null;
        self::assertSame('Standard Episode Format', $label($standard, MediaKind::Series));
        self::assertSame('Daily Episode Format', $label($daily, MediaKind::Series));
        self::assertSame('Standard Episode Format', $label($daily, MediaKind::Series, season: 0));
        self::assertSame('Anime Episode Format', $label($anime, MediaKind::Series));
        self::assertSame('Standard Episode Format', $label($anime, MediaKind::Series, absolute: false));
        self::assertSame('Standard Movie Format', $label($daily, MediaKind::Movie));
        self::assertNull($label($standard, MediaKind::Music));
        self::assertNull($label($standard, null));
        self::assertSame('{Series Title} - S{season:00}E{episode:00} {Series Title} - {Air-Date} {Series Title} - {absolute:000} {Movie Title}', $plan->templatesText());
    }

    public function testExplicitRejectsMissingNewName(): void
    {
        $result = RenamePlan::fromArray([
            'version' => 1,
            'mode'    => 'explicit',
            'entries' => [['media_file_id' => 1, 'path' => 'D:/m/old.mkv']],
        ]);
        self::assertTrue($result->isFailure());
    }

    public function testExplicitRejectsPathSeparatorInNewName(): void
    {
        $result = RenamePlan::fromArray([
            'version' => 1,
            'mode'    => 'explicit',
            'entries' => [['media_file_id' => 1, 'path' => 'D:/m/old.mkv', 'new_name' => 'sub/dir.mkv']],
        ]);
        self::assertTrue($result->isFailure());
    }

    public function testAcceptsRulesPlanAndAssignsIndexes(): void
    {
        $result = RenamePlan::fromArray([
            'version' => 1,
            'mode'    => 'rules',
            'rules'   => ['prefix' => 'X-'],
            'entries' => [
                ['media_file_id' => 1, 'path' => 'D:/m/a.mkv'],
                ['media_file_id' => 2, 'path' => 'D:/m/b.mkv'],
            ],
        ]);

        self::assertTrue($result->isSuccess());
        $plan = $result->getValue();
        self::assertInstanceOf(RenamePlan::class, $plan);
        self::assertSame(RenamePlan::MODE_RULES, $plan->mode);
        self::assertFalse($plan->askConnections);
        self::assertNotNull($plan->rules);
        $entries = $plan->entries();
        self::assertNull($entries[0]->newName);
        self::assertSame(0, $entries[0]->index);
        self::assertSame(1, $entries[1]->index);
    }

    public function testAnEntryCarriesTheNumberIndexTheDialogComputed(): void
    {
        $result = RenamePlan::fromArray([
            'version' => 1,
            'mode'    => 'rules',
            'rules'   => ['number_enabled' => true, 'number_order' => 'name'],
            'entries' => [
                ['media_file_id' => 1, 'path' => 'D:/m/b.mkv', 'number_index' => 1],
                ['media_file_id' => 2, 'path' => 'D:/m/a.mkv', 'number_index' => 0],
                ['media_file_id' => 3, 'path' => 'D:/m/c.mkv'],
                ['media_file_id' => 4, 'path' => 'D:/m/d.mkv', 'number_index' => -2],
            ],
        ]);

        self::assertTrue($result->isSuccess());
        $plan = $result->getValue();
        self::assertInstanceOf(RenamePlan::class, $plan);
        self::assertSame([1, 0, 2, 0], array_map(static fn(RenameEntry $entry): int => $entry->index, $plan->entries()));
    }

    public function testAcceptsTemplatePlan(): void
    {
        $result = RenamePlan::fromArray([
            'version' => 1,
            'mode'    => 'template',
            'template' => '{Series Title}',
            'entries' => [
                ['media_file_id' => 1, 'path' => 'D:/m/a.mkv'],
            ],
        ]);

        self::assertTrue($result->isSuccess());
        $plan = $result->getValue();
        self::assertInstanceOf(RenamePlan::class, $plan);
        self::assertSame(RenamePlan::MODE_TEMPLATE, $plan->mode);
        self::assertSame('{Series Title}', $plan->template);
        self::assertNull($plan->rules);
    }

    public function testTemplateModeRejectsAnEmptyTemplate(): void
    {
        $result = RenamePlan::fromArray([
            'version' => 1,
            'mode'    => 'template',
            'template' => '  ',
            'entries' => [['media_file_id' => 1, 'path' => 'D:/m/a.mkv']],
        ]);
        self::assertTrue($result->isFailure());
    }

    public function testRulesModeRejectsMissingRules(): void
    {
        $result = RenamePlan::fromArray([
            'version' => 1,
            'mode'    => 'rules',
            'entries' => [['media_file_id' => 1, 'path' => 'D:/m/a.mkv']],
        ]);
        self::assertTrue($result->isFailure());
    }

    /**
 * A new_name that is a path is the whole reason this guard exists: rename()
 * with a separator in it moves the file out of its folder. Each of the four
 * arms is its own `||` branch, and one example only holds one of them.
 *
 * @param string $newName
 */
    #[DataProvider('unusableNewNames')]
    public function testExplicitRefusesANewNameThatIsNotABareFilename(string $newName, string $why): void
    {
        $result = RenamePlan::fromArray([
            'version' => 1,
            'mode' => 'explicit',
            'entries' => [['media_file_id' => 1, 'path' => 'D:/a.mkv', 'new_name' => $newName]],
        ]);

        self::assertTrue($result->isFailure(), $why);
    }

    /**
 * @return iterable<string, array{string, string}>
 */
    public static function unusableNewNames(): iterable
    {
        yield 'forward slash' => ['sub/b.mkv', 'a forward slash relocates the file'];
        // On Linux and macOS a backslash is part of a name.
        if (DIRECTORY_SEPARATOR === '\\') {
            yield 'backslash' => ['sub\\b.mkv', 'a backslash relocates the file on Windows'];
        }
        yield 'dot' => ['.', 'renaming to "." is renaming to the folder itself'];
        yield 'dot dot' => ['..', 'renaming to ".." is renaming to the parent'];
        yield 'whitespace only' => ["   ", 'a name of spaces is no name'];
        yield 'empty' => ['', 'a name is required in explicit mode'];
    }

    /**
 * The mode is trimmed before it is matched, so a stray space around it is a
 * usable plan rather than an unknown mode.
 */
    public function testModeIsTrimmedBeforeItIsMatched(): void
    {
        $result = RenamePlan::fromArray([
            'version' => 1,
            'mode' => '  explicit  ',
            'entries' => [['media_file_id' => 1, 'path' => 'D:/a.mkv', 'new_name' => 'b.mkv']],
        ]);

        self::assertTrue($result->isSuccess(), (string) $result->getMessage());
        $plan = $result->getValue();
        self::assertInstanceOf(RenamePlan::class, $plan);
        self::assertSame('explicit', $plan->mode);
    }

    public function testTheSideEffectSwitchesDefaultOffAndCarryWhatIsStated(): void
    {
        $base = [
            'version' => 1,
            'mode' => 'explicit',
            'entries' => [['media_file_id' => 1, 'path' => 'D:/a.mkv', 'new_name' => 'b.mkv']],
        ];

        $silent = RenamePlan::fromArray($base)->getValue();
        self::assertInstanceOf(RenamePlan::class, $silent);
        self::assertFalse($silent->askConnections, 'an unstated choice is off');

        $loud = RenamePlan::fromArray($base + ['ask_connections_to_rescan' => true])->getValue();
        self::assertInstanceOf(RenamePlan::class, $loud);
        self::assertTrue($loud->askConnections);
    }

    public function testRejectsUnknownMode(): void
    {
        $result = RenamePlan::fromArray([
            'version' => 1,
            'mode'    => 'wobble',
            'entries' => [['media_file_id' => 1, 'path' => 'a.mkv']],
        ]);
        self::assertTrue($result->isFailure());
    }

    /** @return array<string, array{array<string, mixed>}> */
    public static function everyMode(): array
    {
        return [
            'explicit' => [['mode' => 'explicit']],
            'rules'    => [['mode' => 'rules', 'rules' => []]],
            'template' => [['mode' => 'template', 'template' => '{Series Title}']],
        ];
    }

    /**
     * Direct edits are refused outside Edit mode.
     *
     * @param array<string, mixed> $fields
     */
    #[DataProvider('everyMode')]
    public function testEditsAreRefusedInOtherModes(array $fields): void
    {
        $edits = ['items' => [['anchor' => 'end', 'offset' => 0, 'remove' => 9, 'insert' => '']], 'include_extension' => true];
        $entry = ['media_file_id' => 1, 'path' => 'D:/m/old.mkv', 'new_name' => 'new.mkv'];

        $without = RenamePlan::fromArray([...$fields, 'version' => 1, 'entries' => [$entry]]);
        $with = RenamePlan::fromArray([...$fields, 'version' => 1, 'entries' => [$entry], 'edits' => $edits]);

        self::assertTrue($without->isSuccess());
        $plain = $without->getValue();
        self::assertInstanceOf(RenamePlan::class, $plain);
        self::assertTrue($plain->edits->isEmpty());
        self::assertTrue($with->isFailure());
        self::assertSame(NameMark::fromStars('Direct edits apply only in *Edit* mode.'), $with->getMessage());
        $null = RenamePlan::fromArray([...$fields, 'version' => 1, 'entries' => [$entry], 'edits' => null]);
        self::assertTrue($null->isFailure());
        self::assertSame(NameMark::fromStars('Direct edits apply only in *Edit* mode.'), $null->getMessage());
    }

    public function testInvalidEditsRefuseThePlan(): void
    {
        $base = ['version' => 1, 'mode' => 'edit', 'entries' => [['media_file_id' => 1, 'path' => 'D:/m/old.mkv']]];

        $notAnObject = RenamePlan::fromArray([...$base, 'edits' => 'start']);
        self::assertTrue($notAnObject->isFailure());
        self::assertSame('edits must be an object.', $notAnObject->getMessage());

        $pathInsert = RenamePlan::fromArray([...$base, 'edits' => ['items' => [['anchor' => 'start', 'offset' => 0, 'remove' => 0, 'insert' => 'a/b']]]]);
        self::assertTrue($pathInsert->isFailure());
        self::assertSame('Edit 1 must contain a filename without a path.', $pathInsert->getMessage());
    }
    public function testEditModeRequiresEditsAndRefusesOtherModeFields(): void
    {
        $base = ['version' => 1, 'mode' => 'edit', 'entries' => [['media_file_id' => 1, 'path' => 'D:/old.mkv']]];
        $edits = ['items' => [['anchor' => 'start', 'offset' => 0, 'remove' => 0, 'insert' => 'New ']]];
        foreach ([[], ['edits' => ['items' => []]], ['edits' => null]] as $fields) {
            $result = RenamePlan::fromArray([...$base, ...$fields]);
            self::assertTrue($result->isFailure());
            self::assertSame('Edit mode requires at least one direct edit.', $result->getMessage());
        }
        foreach (['rules' => [], 'template' => 'x'] as $key => $value) {
            $result = RenamePlan::fromArray([...$base, 'edits' => $edits, $key => $value]);
            self::assertTrue($result->isFailure());
            self::assertSame('Edit mode does not accept rules or a template.', $result->getMessage());
        }
        $named = RenamePlan::fromArray([...$base, 'edits' => $edits, 'entries' => [['media_file_id' => 1, 'path' => 'D:/old.mkv', 'new_name' => 'x']]]);
        self::assertTrue($named->isFailure());
        self::assertSame('Edit mode does not accept per-entry new_name.', $named->getMessage());
        $valid = RenamePlan::fromArray([...$base, 'edits' => $edits]);
        self::assertTrue($valid->isSuccess());
        $plan = $valid->getValue();
        self::assertInstanceOf(RenamePlan::class, $plan);
        self::assertSame('edit', $plan->mode);
        self::assertSame($edits['items'][0]['insert'], $plan->edits->edits[0]->insert);
    }

    /** An undo moves a folder of subtitles back too, and no other folder. */
    public function testAnUndoNamesASidecarInItsFilesFolderOrItsSubsOnly(): void
    {
        $refusal = static function (array $sidecar): string {
            $plan = RenamePlan::fromArray(['version' => 1, 'mode' => 'explicit', 'undo_of' => 9, 'entries' => [[
                'media_file_id' => 1, 'path' => '/tv/Show/Season 01/S01E13.mkv', 'new_name' => 'S02E01.mkv', 'sidecars' => [$sidecar],
            ]]]);

            return $plan->isSuccess() ? '' : $plan->getMessage();
        };

        self::assertSame('', $refusal(['path' => '/tv/Show/Season 01/Subs/S01E13', 'new_name' => 'S02E01', 'subfolder' => 'subs']));
        self::assertSame('', $refusal(['path' => '/tv/Show/Season 01/S01E13.trickplay', 'new_name' => 'S02E01.trickplay']));
        foreach (['/tv/Show/Season 01/Other/S01E13', '/tv/Show/Subs/S01E13', '/tv/Show/Season 01/Subs/x/S01E13'] as $path) {
            self::assertSame('Each sidecar must be a path in its file\'s folder.', $refusal(['path' => $path, 'new_name' => 'x']), $path);
        }
        self::assertSame('A sidecar goes back to its file\'s folder, or to the subtitle folder in it.', $refusal(['path' => '/tv/Show/Season 01/Subs/S01E13', 'new_name' => 'S02E01', 'subfolder' => '../..']));
    }

    /** Only an undo brings lines of a .plexmatch back. */
    public function testOnlyAnUndoCarriesWhatThePlexmatchSaid(): void
    {
        $places = static function (int $undoOf): array {
            $plan = RenamePlan::fromArray(['version' => 1, 'mode' => 'explicit', 'undo_of' => $undoOf, 'entries' => [[
                'media_file_id' => 1, 'path' => '/tv/Show/S01E13.mkv', 'new_name' => 'S02E01.mkv', 'plexmatch' => ['/tv/Show/S02E01.mkv' => '5:1'],
            ]]]);
            self::assertTrue($plan->isSuccess(), $plan->getMessage());

            $entry = $plan->getValue()->entries()[0] ?? null;
            self::assertInstanceOf(RenameEntry::class, $entry);

            return $entry->plexPlaces;
        };

        self::assertSame(['/tv/Show/S02E01.mkv' => '5:1'], $places(9));
        self::assertSame([], $places(0));
    }
}
