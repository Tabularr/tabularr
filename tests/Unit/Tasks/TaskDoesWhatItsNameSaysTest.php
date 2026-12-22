<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks;

use App\Core\Utils\Cast;
use App\MediaProcessing\Subtitles\Cleaning\SubtitleCleaningOptions;
use App\MediaProcessing\Subtitles\Fixing\SubFixerTaskOptionsMapper;
use App\Tasks\Contracts\Task;
use App\Tasks\Execution\ExactCutsOption;
use App\Tasks\User\Check\CheckSubtitleLanguages;
use App\Tasks\User\Convert\CleanTrackTitles;
use App\Tasks\User\Manage\JoinVideoParts;
use App\Tasks\User\Manage\SplitMultiEpisodeFile;
use App\Tasks\User\Metadata\RemovePlexmatchFiles;
use App\Tasks\User\Metadata\WriteNfoFiles;
use App\Tasks\User\Metadata\WritePlexmatchFiles;
use App\Tasks\User\Rename\RenameToEpisodeOrder;
use App\Tasks\User\Rename\StripSpecialCharacters;
use App\Tasks\User\Subtitles\ConvertAssToSrt;
use App\Tasks\User\Subtitles\ConvertVttToSrt;
use App\Tasks\User\Subtitles\CoverBurnedInSubtitles;
use App\Tasks\User\Subtitles\FixEmbeddedSubtitles;
use App\Tasks\User\Subtitles\FixSubtitleFiles;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A task does what its name suggests by default, as CODING_STANDARDS "Task names" says, measured by
 * what a person who reads the name expects. Each option here sits in the Advanced section of the
 * task's options. One that makes the task do more than its name suggests is off by default, and one
 * that makes it deliver what its name suggests, as the main job needs, is on, even where that costs
 * work the person does not see.
 */
final class TaskDoesWhatItsNameSaysTest extends TestCase
{
    /** @return iterable<string, array{class-string, string, bool}> */
    public static function extraWork(): iterable
    {
        yield 'Check Actual Subtitle Language copies to the trash' => [CheckSubtitleLanguages::class, 'backup_to_trash', false];
        yield 'Convert ASS Subtitles to SRT Tracks cleans' => [ConvertAssToSrt::class, 'clean_subtitle_text', false];
        yield 'Convert VTT Subtitles to SRT Tracks cleans' => [ConvertVttToSrt::class, 'clean_subtitle_text', false];
        yield 'Fix Subtitle Files cleans' => [FixSubtitleFiles::class, SubFixerTaskOptionsMapper::CLEAN_FIRST_OPTION, false];
        yield 'Fix Subtitle Files removes ads' => [FixSubtitleFiles::class, SubtitleCleaningOptions::ADVERTISEMENTS, false];
        yield 'Fix Embedded Subtitles cleans' => [FixEmbeddedSubtitles::class, SubFixerTaskOptionsMapper::CLEAN_FIRST_OPTION, false];
        yield 'Fix Embedded Subtitles removes ads' => [FixEmbeddedSubtitles::class, SubtitleCleaningOptions::ADVERTISEMENTS, false];
        yield 'Remove Words from Track Titles cleans the container title' => [CleanTrackTitles::class, 'clean_container_title', false];
        yield 'Replace Special Characters in Filenames replaces accents' => [StripSpecialCharacters::class, 'transliterate_accents', false];
        // The main job needs these, so they stay on.
        yield 'Write .plexmatch Files refreshes Plex' => [WritePlexmatchFiles::class, WritePlexmatchFiles::OPTION_REFRESH, true];
        yield 'Write NFO Files refreshes the media servers' => [WriteNfoFiles::class, WriteNfoFiles::OPTION_REFRESH, true];
        yield 'Rename Files to Episode Order moves to season folders' => [RenameToEpisodeOrder::class, RenameToEpisodeOrder::SEASON_FOLDERS, true];
        // A person who splits a file expects each episode to start where it starts and does not know
        // that a copy can only start on a keyframe, so Exact Cuts is on, though it re-encodes a few
        // seconds at each cut. Trim at the Joins cuts at the marks a person sets the same way.
        yield 'Split Multi-Episode Files cuts exactly' => [SplitMultiEpisodeFile::class, ExactCutsOption::KEY, true];
        yield 'Join Video Parts trims exactly' => [JoinVideoParts::class, ExactCutsOption::KEY, true];
    }

    /** @param class-string $class */
    #[DataProvider('extraWork')]
    public function testAnOptionThatDoesMoreSitsInAdvancedWithItsDefault(string $class, string $option, bool $default): void
    {
        $task = self::task($class);
        self::assertSame($default, $task->defaults[$option] ?? null, $task->label . ' starts with ' . $option . ' ' . ($default ? 'on' : 'off') . '.');
        $field = self::field($task, $option);
        self::assertTrue($field['folded'] ?? false, $task->label . ' shows ' . $option . ' in the Advanced section.');
    }

    /** @return iterable<string, array{class-string, list<string>}> */
    public static function extraWorkWords(): iterable
    {
        yield 'Check Actual Subtitle Language' => [CheckSubtitleLanguages::class, ['trash']];
        yield 'Convert ASS Subtitles to SRT Tracks' => [ConvertAssToSrt::class, ['clean']];
        yield 'Convert VTT Subtitles to SRT Tracks' => [ConvertVttToSrt::class, ['clean']];
        yield 'Fix Subtitle Files' => [FixSubtitleFiles::class, ['clean', 'advertisement', ' ads']];
        yield 'Fix Embedded Subtitles' => [FixEmbeddedSubtitles::class, ['clean', 'advertisement', ' ads']];
        yield 'Remove Words from Track Titles' => [CleanTrackTitles::class, ['container title', 'title of the file']];
        yield 'Replace Special Characters in Filenames' => [StripSpecialCharacters::class, ['accent']];
    }

    /**
     * Neither the task's description nor an option in view outside the Advanced section promises
     * the work a person turns on there, because a run that starts from the defaults does not do it.
     *
     * @param class-string $class
     * @param list<string> $words
     */
    #[DataProvider('extraWorkWords')]
    public function testNoTextInViewPromisesTheWorkThatIsOff(string $class, array $words): void
    {
        $task = self::task($class);
        $texts = ['the task description' => $task->description];
        foreach (self::fields($task) as $field) {
            if (($field['folded'] ?? false) !== true) {
                $texts[Cast::toString($field['label'] ?? '')] = Cast::toString($field['description'] ?? '');
            }
        }
        foreach ($texts as $where => $text) {
            foreach ($words as $word) {
                self::assertStringNotContainsStringIgnoringCase($word, $text, $task->label . ': ' . $where . ' names work that is off by default.');
            }
        }
    }

    /** A field that only works with an option in the Advanced section sits there with it. */
    public function testTheCleaningFieldsOfAConversionOrAFixSitWithTheirSwitch(): void
    {
        foreach ([ConvertAssToSrt::class, ConvertVttToSrt::class, FixSubtitleFiles::class, FixEmbeddedSubtitles::class] as $class) {
            $task = self::task($class);
            foreach (self::fields($task) as $field) {
                if (($field['heading'] ?? '') === 'Cleaning') {
                    self::assertTrue($field['folded'] ?? false, $task->label . ' shows ' . Cast::toString($field['key'] ?? '') . ' in the Advanced section.');
                }
            }
        }
    }

    /** Remove .plexmatch Files reads the emptied file through its refresh, so it stays as it was. */
    public function testRemovePlexmatchFilesKeepsItsRefreshInView(): void
    {
        $task = self::task(RemovePlexmatchFiles::class);
        self::assertTrue($task->defaults[RemovePlexmatchFiles::OPTION_REFRESH]);
        self::assertArrayNotHasKey('folded', self::field($task, RemovePlexmatchFiles::OPTION_REFRESH));
    }

    /**
     * The built-in Fix presets and Cover Burned-In Subtitles clean and remove ads as they did
     * before, because schedules and triggers name the presets, and the cover task's name does
     * not promise a fix that leaves text errors.
     */
    public function testTheFixPresetsAndTheCoverStillClean(): void
    {
        foreach ([FixSubtitleFiles::class, FixEmbeddedSubtitles::class] as $class) {
            $task = self::task($class);
            foreach ($task->builtInPresets as $preset) {
                self::assertTrue($preset['options'][SubFixerTaskOptionsMapper::CLEAN_FIRST_OPTION], $preset['name'] . ' of ' . $task->label . ' cleans.');
                self::assertSame($preset['key'] !== 'safe-text', $preset['options'][SubtitleCleaningOptions::ADVERTISEMENTS], $preset['name'] . ' of ' . $task->label . ' removes ads unless it is Safe Text Normalization.');
            }
        }
        $cover = self::task(CoverBurnedInSubtitles::class);
        self::assertTrue($cover->defaults[SubFixerTaskOptionsMapper::CLEAN_FIRST_OPTION]);
        self::assertTrue($cover->defaults[SubtitleCleaningOptions::ADVERTISEMENTS]);
    }

    /** @param class-string $class */
    private static function task(string $class): Task
    {
        return (new \ReflectionClass($class))->getAttributes(Task::class)[0]->newInstance();
    }

    /** @return list<array<string, mixed>> */
    private static function fields(Task $task): array
    {
        return array_values(array_map(static fn(mixed $field): array => Cast::toStringKeyedArray($field), $task->optionsSchema));
    }

    /** @return array<string, mixed> */
    private static function field(Task $task, string $option): array
    {
        foreach (self::fields($task) as $field) {
            if (($field['key'] ?? null) === $option) {
                return $field;
            }
        }
        self::fail($task->label . ' declares no ' . $option . ' field.');
    }
}
