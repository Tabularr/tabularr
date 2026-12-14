<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Execution;

use App\Core\Files\LongNameMode;
use App\Tasks\Execution\Models\LongNamesTaskOption;
use App\Tasks\Execution\Models\TaskDefinition;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Execution\TaskRunOptions;
use App\Tasks\User\Manage\RenameFiles;
use App\Tasks\User\Rename\RenameFilesInMediaManager;
use App\Tasks\User\Rename\RenameFromMediaInfo;
use App\Tasks\User\Rename\RenameFromTemplate;
use App\Tasks\User\Rename\RenameTemporaryEpisodeNames;
use App\Tasks\User\Rename\ShortenFilenames;
use App\Tasks\User\Rename\StripSpecialCharacters;
use App\Tasks\User\Rename\SyncTitleFolderName;
use App\Tasks\User\Rename\TitleFolderReport;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Tasks\TaskKeys;

/**
 * Every rename task and Rename Files offer the Long Name Handling option, with File Naming Setting as the
 * default, as docs/NAME_AND_PATH_LIMITS.md "Task options" requires.
 */
#[CoversClass(LongNamesTaskOption::class)]
final class LongNamesTaskOptionTest extends TestCase
{
    /**
     * The rename tasks that do not offer it, each with its reason. Shorten Long Paths for Windows always
     * fits Windows paths to its own target, Rename Title Folders to Match Media Manager and Rename Title Folders from Template rename
     * folders, which the policy never shortens, and Find Renamed Title Folders renames nothing.
     *
     * @var list<class-string>
     */
    private const array RENAME_TASKS_WITHOUT_THE_OPTION = [
        ShortenFilenames::class,
        SyncTitleFolderName::class,
        TitleFolderReport::class,
        \App\Tasks\User\Rename\RenameTitleFoldersFromTemplate::class,
    ];

    public function testTheTasksThatOfferTheOptionAreTheRenameTasksAndRenameFiles(): void
    {
        self::assertEqualsCanonicalizing(
            [
                TaskKeys::of(RenameFiles::class),
                TaskKeys::of(RenameFromMediaInfo::class),
                TaskKeys::of(RenameFromTemplate::class),
                TaskKeys::of(StripSpecialCharacters::class),
                TaskKeys::of(RenameTemporaryEpisodeNames::class),
                TaskKeys::of(RenameFilesInMediaManager::class),
                TaskKeys::of(\App\Tasks\User\Rename\RenameToEpisodeOrder::class),
            ],
            array_keys(self::tasksWithTheOption()),
        );
    }

    public function testEveryRenameTaskOffersTheOptionOrHasAReasonNotTo(): void
    {
        $exempt = array_map(static fn(string $class): string => TaskKeys::of($class), self::RENAME_TASKS_WITHOUT_THE_OPTION);
        $missing = [];
        foreach ((new TaskRegistry())->all() as $id => $definition) {
            if ($definition->getCategory() === 'rename' && !in_array($id, $exempt, true) && !isset(self::tasksWithTheOption()[$id])) {
                $missing[] = $definition->getLabel();
            }
        }

        self::assertSame([], $missing);
    }

    public function testEachTaskDeclaresTheSharedFieldAndAppSettingAsItsDefault(): void
    {
        foreach (self::tasksWithTheOption() as $id => $definition) {
            $fields = array_values(array_filter(
                $definition->getOptionsSchema(),
                static fn(mixed $field): bool => is_array($field) && ($field['key'] ?? null) === LongNamesTaskOption::KEY,
            ));

            self::assertSame([LongNamesTaskOption::FIELD], $fields, $id);
            self::assertSame(LongNamesTaskOption::APP_SETTING, $definition->getDefaultOptions()[LongNamesTaskOption::KEY] ?? null, $id);
        }
    }

    public function testTheChoicesAreAppSettingAndEveryMode(): void
    {
        self::assertSame(
            [LongNamesTaskOption::APP_SETTING, ...array_map(static fn(LongNameMode $mode): string => $mode->value, LongNameMode::cases())],
            array_column(LongNamesTaskOption::CHOICES, 'value'),
        );
        self::assertSame(['File Naming Setting', 'Refuse', 'Fit File Names', 'Fit Windows Paths'], array_column(LongNamesTaskOption::CHOICES, 'label'));
        self::assertSame('select', LongNamesTaskOption::FIELD['type']);
    }

    /** The developer doc names each choice by the label the option shows. */
    public function testTheDocNamesEachChoiceAsTheOptionShowsIt(): void
    {
        $doc = (string) preg_replace('/\s+/', ' ', (string) file_get_contents(__DIR__ . '/../../../../docs/NAME_AND_PATH_LIMITS.md'));

        foreach (array_column(LongNamesTaskOption::CHOICES, 'label') as $label) {
            self::assertTrue(str_contains($doc, $label), 'docs/NAME_AND_PATH_LIMITS.md does not name ' . $label . '.');
        }
        self::assertFalse(stripos($doc, 'App Setting'), 'docs/NAME_AND_PATH_LIMITS.md names the choice App Setting, which is File Naming Setting.');
    }

    /** @return iterable<string, array{array<string, mixed>, LongNameMode|null}> */
    public static function runs(): iterable
    {
        yield 'no option' => [[], null];
        yield 'File Naming Setting' => [[LongNamesTaskOption::KEY => 'app_setting'], null];
        yield 'Refuse' => [[LongNamesTaskOption::KEY => 'refuse'], LongNameMode::Refuse];
        yield 'Fit File Names' => [[LongNamesTaskOption::KEY => 'fit_file_names'], LongNameMode::FitFileNames];
        yield 'Fit Windows Paths' => [[LongNamesTaskOption::KEY => ' fit_windows_paths '], LongNameMode::FitWindowsPaths];
        yield 'an unknown value' => [[LongNamesTaskOption::KEY => 'shorten_somehow'], null];
    }

    /** @param array<string, mixed> $options */
    #[DataProvider('runs')]
    public function testTheOverrideIsTheChosenModeOrNullForTheSetting(array $options, ?LongNameMode $expected): void
    {
        $runOptions = new TaskRunOptions();
        $runOptions->initialize($options);

        self::assertSame($expected, LongNamesTaskOption::override($runOptions));
    }

    /**
     * The registered tasks that declare the option.
     *
     * @return array<string, TaskDefinition>
     */
    private static function tasksWithTheOption(): array
    {
        $found = [];
        foreach ((new TaskRegistry())->all() as $id => $definition) {
            foreach ($definition->getOptionsSchema() as $field) {
                if (is_array($field) && ($field['key'] ?? null) === LongNamesTaskOption::KEY) {
                    $found[$id] = $definition;
                }
            }
        }

        return $found;
    }
}
