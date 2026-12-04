<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\User\Rename;

use App\Library\Rename\RenameRules;
use App\Tasks\Batch\Results\FileReport;
use App\Tasks\User\Rename\RenameReport;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The rule behind a rename, in the words the bulk rename dialog uses, and the new name a
 * dry run reports in place of the diff it cannot draw.
 */
final class RenameReportTest extends TestCase
{
    public function testARuleSetThatChangesNothingHasNoTags(): void
    {
        self::assertSame([], RenameReport::ruleTags(RenameRules::fromArray([])));
    }

    public function testEveryRuleFamilyThatIsOnGetsOneTag(): void
    {
        $tags = RenameReport::ruleTags(RenameRules::fromArray([
            'find'                      => 'a',
            'replace_with'              => 'b',
            'prefix'                    => 'P-',
            'suffix'                    => '-S',
            'insert_text'               => 'I',
            'insert_pos'                => 2,
            'remove_position'           => 3,
            'remove_count'              => 1,
            'number_enabled'            => true,
            'number_start'              => 5,
            'number_increment'          => 2,
            'pad_numbers'               => true,
            'case_transform'            => 'title',
            'cleanup_problematic_chars' => true,
            'cleanup_collapse_spaces'   => true,
            'cleanup_trim'              => true,
            'cleanup_empty_brackets'    => true,
            'normalize_diacritics'      => true,
            'replace_symbols'           => true,
            'ext_transform'             => 'replace',
            'ext_replace'               => 'mkv',
        ]));

        self::assertSame([
            ['text' => 'Replace', 'title' => 'Replaces the text "a" with "b"'],
            ['text' => 'Prefix', 'title' => 'Adds "P-" before the name'],
            ['text' => 'Suffix', 'title' => 'Adds "-S" after the name'],
            ['text' => 'Insert', 'title' => 'Inserts "I" at position 2'],
            ['text' => 'Remove', 'title' => 'Removes 1 character from position 3'],
            ['text' => 'Number', 'title' => 'Numbers from 5 in steps of 2'],
            ['text' => 'Pad numbers', 'title' => 'Pads each number in the name to 2 digits'],
            ['text' => 'Case', 'title' => 'Title Case'],
            ['text' => 'Replace problematic path characters', 'title' => ''],
            ['text' => 'Remove extra spaces', 'title' => ''],
            ['text' => 'Trim ends', 'title' => ''],
            ['text' => 'Remove empty brackets', 'title' => ''],
            ['text' => 'Remove diacritics', 'title' => ''],
            ['text' => 'Replace symbols and emoji', 'title' => ''],
            ['text' => 'Extension', 'title' => 'Replaces the extension with .mkv'],
        ], $tags);
    }

    public function testARegexReplaceSaysItIsARegex(): void
    {
        $tags = RenameReport::ruleTags(RenameRules::fromArray(['find' => '\d+', 'match_mode' => 'regex', 'ext_transform' => 'lower']));

        self::assertSame('Replaces the regex "\d+" with ""', $tags[0]['title']);
        self::assertSame(['text' => 'Extension', 'title' => 'lowercase'], $tags[1]);
    }

    /** @return array<string, array{array<string, string>, string}> */
    public static function matchChoices(): array
    {
        return [
            'first literal'    => [['occurrence' => 'first'], 'Replaces the first match of the text "a" with "b"'],
            'last regex'       => [['match_mode' => 'regex', 'occurrence' => 'last'], 'Replaces the last match of the regex "a" with "b"'],
            'wildcard'         => [['match_mode' => 'wildcard'], 'Replaces a name matching the wildcard "a" with "b"'],
            'wildcard ignores' => [['match_mode' => 'wildcard', 'occurrence' => 'last'], 'Replaces a name matching the wildcard "a" with "b"'],
        ];
    }

    /** @param array<string, string> $choice */
    #[DataProvider('matchChoices')]
    public function testTheReplaceTagNamesTheMatchAndOccurrences(array $choice, string $title): void
    {
        $tags = RenameReport::ruleTags(RenameRules::fromArray(['find' => 'a', 'replace_with' => 'b'] + $choice));

        self::assertSame(['text' => 'Replace', 'title' => $title], $tags[0]);
    }

    public function testPositionsCountedFromTheEndSaySo(): void
    {
        $tags = RenameReport::ruleTags(RenameRules::fromArray([
            'insert_text'      => '-',
            'insert_pos'       => 2,
            'insert_from'      => 'end',
            'remove_position'  => 1,
            'remove_count'     => 2,
            'remove_from'      => 'end',
            'number_enabled'   => true,
            'number_placement' => 'pos',
            'number_pos'       => 3,
            'number_pos_from'  => 'end',
        ]));

        self::assertSame([
            ['text' => 'Insert', 'title' => 'Inserts "-" at position 2, counting from the end'],
            ['text' => 'Remove', 'title' => 'Removes 2 characters from position 1, counting from the end'],
            ['text' => 'Number', 'title' => 'Numbers from 1 in steps of 1 at position 3, counting from the end'],
        ], $tags);
    }

    public function testANumberAtAPositionFromTheStartNamesThePosition(): void
    {
        $tags = RenameReport::ruleTags(RenameRules::fromArray(['number_enabled' => true, 'number_placement' => 'pos', 'number_pos' => 4]));

        self::assertSame([['text' => 'Number', 'title' => 'Numbers from 1 in steps of 1 at position 4']], $tags);
    }

    /** @return array<string, array{array<string, mixed>, string}> */
    public static function numberingOptions(): array
    {
        return [
            'selection'         => [['number_order' => 'selection'], 'Numbers from 1 in steps of 1'],
            'name'              => [['number_order' => 'name'], 'Numbers from 1 in steps of 1, in name order'],
            'modified'          => [['number_order' => 'modified'], 'Numbers from 1 in steps of 1, in modified date order'],
            'episode'           => [['number_order' => 'season_episode'], 'Numbers from 1 in steps of 1, in episode order'],
            'restart'           => [['number_restart_per_folder' => true], 'Numbers from 1 in steps of 1, restarting in each folder'],
            'order and restart' => [['number_order' => 'name', 'number_restart_per_folder' => true], 'Numbers from 1 in steps of 1, in name order, restarting in each folder'],
        ];
    }

    /** @param array<string, mixed> $options */
    #[DataProvider('numberingOptions')]
    public function testTheNumberTagNamesTheOrderAndTheFolderRestart(array $options, string $title): void
    {
        $tags = RenameReport::ruleTags(RenameRules::fromArray(['number_enabled' => true] + $options));

        self::assertSame([['text' => 'Number', 'title' => $title]], $tags);
    }

    public function testPadNumbersGetsItsOwnTagWithItsWidth(): void
    {
        self::assertSame(
            [['text' => 'Pad numbers', 'title' => 'Pads each number in the name to 3 digits']],
            RenameReport::ruleTags(RenameRules::fromArray(['pad_numbers' => true, 'pad_numbers_width' => 3])),
        );
        self::assertSame(
            [['text' => 'Pad numbers', 'title' => 'Pads each number in the name to 1 digit']],
            RenameReport::ruleTags(RenameRules::fromArray(['pad_numbers' => true, 'pad_numbers_width' => 1])),
        );
    }

    /** A remove with no count removes nothing, so it is not listed. */
    public function testARemoveWithNoCountIsLeftOut(): void
    {
        self::assertSame([], RenameReport::ruleTags(RenameRules::fromArray(['remove_position' => 4])));
    }

    public function testOnlyADryRunCarriesTheNewName(): void
    {
        $report = FileReport::summary('Renamed by rename rules');

        self::assertSame([], RenameReport::withNewName($report, false, 'new.mkv')->details);
        $dry = RenameReport::withNewName($report, true, 'new.mkv')->details;
        self::assertSame('New name', $dry[0]->label);
        self::assertSame([['text' => 'new.mkv', 'title' => '']], $dry[0]->items);
    }
}
