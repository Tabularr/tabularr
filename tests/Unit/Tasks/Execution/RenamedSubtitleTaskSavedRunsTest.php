<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Execution;

use App\Core\Database\Migration\RuntimeSteps\R129SubtitleTaskPairHandles;
use App\Tasks\Execution\Models\TaskDefinition;
use App\Tasks\Execution\SavedTaskOptions;
use App\Tasks\Execution\TaskRegistry;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A preset, a schedule, and a trigger saved for a subtitle task that runtime step R129 renamed
 * keep doing what they did, because each names its task by its key, which the rename kept, and
 * reads its saved options through {@see SavedTaskOptions::forRun()} with the version it was saved
 * in. The image-based tasks took English as their default language at version 4, and a set saved
 * before it that left the languages out ran with every language, so it goes on doing so.
 */
final class RenamedSubtitleTaskSavedRunsTest extends TestCase
{
    /**
     * Each renamed task's key before the rename, which tools/task-keys.json held then, its new
     * handle, and the options a set saved at version 3 reads as now when it holds only `dry_run`.
     *
     * @return iterable<string, array{string, string, array<string, mixed>}>
     */
    public static function renamedTasks(): iterable
    {
        yield 'Add SRT Files from Image-Based Subtitles' => ['38fe7369', 'add-srt-files-from-image-based-subtitles', ['dry_run' => false, 'languages' => []]];
        yield 'Add SRT Tracks from Image-Based Subtitles' => ['2cb5ac23', 'add-srt-tracks-from-image-based-subtitles', ['dry_run' => false, 'languages' => []]];
        yield 'Add SRT Tracks from ASS or VTT Subtitles' => ['b8e4abd5', 'add-srt-tracks-from-ass-or-vtt-subtitles', ['dry_run' => false]];
        yield 'Convert ASS Subtitles to SRT Tracks' => ['5ae46524', 'convert-ass-subtitles-to-srt-tracks', ['dry_run' => false]];
        yield 'Convert VTT Subtitles to SRT Tracks' => ['4f522198', 'convert-vtt-subtitles-to-srt-tracks', ['dry_run' => false]];
    }

    /** @param array<string, mixed> $readsAs */
    #[DataProvider('renamedTasks')]
    public function testASavedRunOfTheRenamedTaskStartsTheSameTaskWithTheOptionsItHad(string $key, string $handle, array $readsAs): void
    {
        $definition = (new TaskRegistry())->get($key);

        self::assertInstanceOf(TaskDefinition::class, $definition, 'the key a preset, a schedule, or a trigger holds still names the task');
        self::assertSame($handle, $definition->handle());
        self::assertContains($handle, R129SubtitleTaskPairHandles::HANDLES);
        // A preset and a schedule pass their own options; a trigger with no preset passes none.
        self::assertSame($readsAs, self::sorted(SavedTaskOptions::forRun($definition, ['dry_run' => false], 3)), 'a preset or a schedule');
        $alone = $readsAs;
        unset($alone['dry_run']);
        self::assertSame($alone, self::sorted(SavedTaskOptions::forRun($definition, [], 3)), 'a trigger with no preset');
        self::assertSame(['dry_run' => false, 'languages' => ['fr']], self::sorted(SavedTaskOptions::forRun($definition, ['dry_run' => false, 'languages' => ['fr']], 3)), 'a saved choice of languages stays');
    }

    /**
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    private static function sorted(array $options): array
    {
        ksort($options);

        return $options;
    }
}
