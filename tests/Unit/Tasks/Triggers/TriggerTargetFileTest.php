<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Triggers;

use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Tasks\Execution\Models\TaskPreset;
use App\Tasks\Execution\TaskPresetRepository;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Triggers\Trigger;
use App\Tasks\Triggers\TriggerTargetFile;
use App\Tasks\User\Subtitles\CleanEmbeddedSubtitles;
use App\Tasks\User\Subtitles\CleanSubtitleFiles;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\RunOptionsFactory;
use Tests\Support\Tasks\TaskKeys;

/**
 * The file a Bazarr trigger runs on follows the task's resolved `include_extensions`: the subtitle
 * when the list names its extension, and the video otherwise.
 */
final class TriggerTargetFileTest extends TestCase
{
    use \Tests\Support\ProvidesDefaultExtensionGroups;

    private const string SUBTITLE = '/media/Show/S01E01.en.srt';
    private const string VIDEO = '/media/Show/S01E01.mkv';

    /** @param array<string, mixed>|null $presetOptions the trigger's one preset, or none */
    private function choose(string $taskKey, ?array $presetOptions = null, string $subtitle = self::SUBTITLE): string
    {
        $presets = self::createStub(TaskPresetRepository::class);
        $presets->method('getByIdsOrdered')->willReturn(Result::successWithArray($presetOptions === null ? [] : [
            new TaskPreset(12, 'Chosen', $taskKey, null, $presetOptions, '', '', null, null),
        ]));
        $chooser = new TriggerTargetFile(
            new TaskRegistry(),
            $presets,
            RunOptionsFactory::with([]),
            $this->extensionGroups(),
            new ResultHandler(self::createStub(LoggerInterface::class)),
        );
        $trigger = new Trigger(7, 'Bazarr', Trigger::SOURCE_BAZARR, $taskKey, 1, true, $presetOptions === null ? [] : [12], '', '');

        return $chooser->choose($trigger, $subtitle, self::VIDEO);
    }

    public function testASubtitleTaskReadsTheSubtitle(): void
    {
        self::assertSame(self::SUBTITLE, $this->choose(TaskKeys::of(CleanSubtitleFiles::class)));
    }

    public function testAContainerTaskReadsTheVideo(): void
    {
        self::assertSame(self::VIDEO, $this->choose(TaskKeys::of(CleanEmbeddedSubtitles::class)));
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function presetLists(): iterable
    {
        yield 'a list naming only the video' => [['include_extensions' => ['mkv']], self::VIDEO];
        yield 'a group naming the subtitle' => [['include_extensions' => ['@subtitle']], self::SUBTITLE];
        yield 'a dotted upper-case entry' => [['include_extensions' => ['.SRT']], self::SUBTITLE];
        yield 'one comma-separated string' => [['include_extensions' => 'mkv, srt'], self::SUBTITLE];
        yield 'an empty list' => [['include_extensions' => []], self::VIDEO];
        yield 'an unknown group' => [['include_extensions' => ['@nothing']], self::VIDEO];
        yield 'a preset that leaves the list to the task' => [['dry_run' => true], self::SUBTITLE];
    }

    /** @param array<string, mixed> $options */
    #[DataProvider('presetLists')]
    public function testThePresetsListDecides(array $options, string $expected): void
    {
        self::assertSame($expected, $this->choose(TaskKeys::of(CleanSubtitleFiles::class), $options));
    }

    public function testASubtitleWithoutAnExtensionLeavesTheVideo(): void
    {
        self::assertSame(self::VIDEO, $this->choose(TaskKeys::of(CleanSubtitleFiles::class), subtitle: '/media/Show/README'));
    }

    public function testATaskThatNoLongerExistsLeavesTheVideo(): void
    {
        self::assertSame(self::VIDEO, $this->choose('0000dead'));
    }
}
