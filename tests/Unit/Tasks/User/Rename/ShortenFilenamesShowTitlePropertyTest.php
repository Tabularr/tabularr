<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\User\Rename;

use App\Config\Cli\RunOptions;
use App\Config\Config;
use App\Config\Model\MountMap;
use App\Core\Logging\LoggerInterface;
use App\Core\Platform\HostPlatform;
use App\Core\Utils\MountMapResolver;
use App\Core\Utils\ResultHandler;
use App\Library\Rename\RenamedNameFitter;
use App\Library\Rename\SidecarFiles;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\Execution\TaskRunOptions;
use App\Tasks\User\Rename\ShortenFilenames;
use PHPUnit\Framework\TestCase;
use Tests\Support\Config\FixedLongNameConfig;
use Tests\Support\FileTransferFactory;
use Tests\Support\LibraryPathGuardFactory;
use Tests\Support\MediaManager\RecordingFileRecords;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Shorten Long Paths for Windows with Shorten the Show's Title on, over seasons made up at random:
 * show's titles of three to nine words, episode titles of none to twelve words, and a limit drawn
 * between the shortest and the longest path of the season. After each real run the season folder
 * holds what the rule promises, whichever names it started from:
 *
 * - every episode the run did not fail carries one and the same show's title,
 * - that title is the whole show's title or a cut of it at a word, ending in an ellipsis,
 * - a file whose path was within the limit, with the room a subtitle beside it needs, keeps its name,
 * - a renamed file's path is within the limit with that room, and its episode title keeps at least the fewest
 *   characters the run was given, or all it had,
 * - and a failed file keeps its name on the disk, with a reason.
 *
 * The draws come from a fixed seed, so a failure names the season that broke the rule.
 */
final class ShortenFilenamesShowTitlePropertyTest extends TestCase
{
    use \Tests\Support\Tasks\StubsTitleFolderShortening;

    use \Tests\Support\Tasks\GuardsTemporaryTransfers;

    use CreatesTemporaryDirectories;

    private const array WORDS = ['The', 'Reincarnated', 'Magic', 'Returner\'s', 'Sometimes', 'Hides', 'Her', 'Feelings', 'in',
        'Russian', 'From', 'Commonplace', 'to', 'World\'s', 'Strongest', 'A', 'Gatherer\'s', 'Adventure', 'Isekai', 'Star',
        'Brighter', 'Than', 'Sun', 'Should', 'Be', 'Special', 'So', 'Much', 'for', 'Childhood', 'Of', 'Lord', 'Kingdom'];

    private const int FEWEST_TITLE = 12;

    private const int FEWEST_SHOW = 5;

    /** The room a video keeps for a standard subtitle beside it, `.en.forced.srt` in place of `.mkv`. */
    private const int SUBTITLE_ROOM = 10;

    public function testEverySeasonEndsWithOneShowTitleAndNoOddName(): void
    {
        mt_srand(20261207);
        $checked = 0;
        for ($season = 0; $season < 100; $season++) {
            $show = self::words(3, 9);
            $count = mt_rand(2, 7);
            $names = [];
            for ($e = 1; $e <= $count; $e++) {
                $title = self::words(0, 12);
                $names['E' . $e] = sprintf('%s (2020) - S01E%02d%s.mkv', $show, $e, $title === '' ? '' : ' - ' . $title);
            }
            $folder = $this->createTemporaryDirectory('shorten-property') . '/Show ' . $season . ' (2020)/Season 01';
            mkdir($folder, 0o777, true);
            foreach ($names as $name) {
                file_put_contents($folder . '/' . $name, 'video');
            }
            $lengths = array_values(array_map(static fn(string $name): int => strlen($folder . '/' . $name), $names));
            sort($lengths);
            $target = mt_rand($lengths[0] - 20, $lengths[count($lengths) - 1]);
            $label = sprintf('season %d, limit %d, names %s', $season, $target, json_encode(array_values($names), JSON_UNESCAPED_SLASHES));

            $outcomes = $this->runOver($folder, $names, $target, dirname($folder, 2));

            $showTitles = [];
            foreach ($names as $key => $before) {
                $outcome = $outcomes[$key];
                $failed = $outcome->isFailed();
                $after = self::onDisk($folder, (int) substr($key, 1));
                self::assertFileExists($folder . '/' . $after, $label);
                if (strlen($folder . '/' . $before) + self::SUBTITLE_ROOM <= $target) {
                    self::assertSame($before, $after, 'A file within the limit keeps its name. ' . $label);
                }
                if ($failed) {
                    self::assertSame($before, $after, 'A failed file keeps its name. ' . $label);
                    self::assertNotSame('', $outcome->report->summary ?? '', $label);
                    continue;
                }
                if ($outcome->changed) {
                    self::assertLessThanOrEqual($target, strlen($folder . '/' . $after) + self::SUBTITLE_ROOM, 'A renamed path is within the limit with room for a subtitle. ' . $label);
                    [$beforeTitle, $afterTitle] = [self::episodeTitle($before), self::episodeTitle($after)];
                    self::assertGreaterThanOrEqual(
                        min(self::FEWEST_TITLE, strlen($beforeTitle)),
                        strlen(rtrim($afterTitle, '.')),
                        'An episode title keeps at least the fewest characters. ' . $label . ' became ' . $after,
                    );
                }
                $showTitle = self::showTitle($after);
                self::assertTrue(
                    $showTitle === $show || (str_ends_with($showTitle, '...') && str_starts_with($show . ' ', substr($showTitle, 0, -3) . ' ')),
                    'The show\'s title is whole or cut at a word: "' . $showTitle . '" in "' . $after . '", whose report says: ' . ($outcome->report?->toLogLine() ?? 'nothing') . '. ' . $label,
                );
                $showTitles[$showTitle] = true;
                $checked++;
            }
            self::assertLessThanOrEqual(1, count($showTitles), 'Every episode that did not fail has one show\'s title: ' . implode(' | ', array_keys($showTitles)) . '. ' . $label);
        }
        self::assertGreaterThan(100, $checked, 'The draws reach enough files.');
    }

    private static function words(int $fewest, int $most): string
    {
        $count = mt_rand($fewest, $most);
        $words = [];
        for ($i = 0; $i < $count; $i++) {
            $words[] = self::WORDS[mt_rand(0, count(self::WORDS) - 1)];
        }

        return implode(' ', $words);
    }

    private static function showTitle(string $name): string
    {
        return (string) preg_replace('/ \(2020\) - S01E\d\d.*$/', '', $name);
    }

    private static function episodeTitle(string $name): string
    {
        return preg_match('/ - S01E\d\d - (.*)\.mkv$/', $name, $match) === 1 ? $match[1] : '';
    }

    /**
     * Runs the task over `$names` in `$folder` for real, as a run does: it learns every file of the
     * run first, and then takes each in turn.
     *
     * @param array<string, string> $names
     * @return array<string, ProcessOutcome>
     */
    private function runOver(string $folder, array $names, int $target, string $root): array
    {
        $config = self::createStub(Config::class);
        $masterOptions = self::createStub(RunOptions::class);
        $config->method('runOptions')->willReturn($masterOptions);
        $masterOptions->method('isDryRun')->willReturn(false);
        $logger = self::createStub(LoggerInterface::class);
        $longNames = new FixedLongNameConfig(['library.long_names' => 'fit_file_names'], mounts: new MountMap([]));
        $transfer = $this->temporaryTransfer(FileTransferFactory::sameDevice());
        $policy = FixedLongNameConfig::policyOver($longNames, HostPlatform::Linux);
        $sidecarFiles = new SidecarFiles($transfer, new ResultHandler($logger), $policy, \Tests\Support\Library\OwedSidecarMovesFactory::repository());
        $runOptions = new TaskRunOptions();
        $runOptions->initialize([
            'shorten_show_title' => true,
            'target_path_length' => $target,
            'fewest_title_characters' => self::FEWEST_TITLE,
            'fewest_show_title_characters' => self::FEWEST_SHOW,
        ]);

        $task = new ShortenFilenames(
            $config,
            $logger,
            self::createStub(ResultHandler::class),
            new RenamedNameFitter($policy, $sidecarFiles),
            new MountMapResolver($longNames, $logger, HostPlatform::Linux),
            $sidecarFiles,
            $runOptions,
            $transfer,
            LibraryPathGuardFactory::withRoots([$root]),
            self::inertTitleFolders(),
            new RecordingFileRecords(),
        );
        $paths = array_map(static fn(string $name): string => $folder . '/' . $name, $names);
        self::assertTrue($task->prepareDiscovery()->isSuccess());
        $task->beforeRun(array_values($paths));
        $outcomes = [];
        foreach ($paths as $key => $path) {
            $result = $task->processItem(new TaskRunFile($path));
            self::assertTrue($result->isSuccess(), $result->getMessage());
            $outcome = $result->getValue();
            self::assertInstanceOf(ProcessOutcome::class, $outcome);
            $outcomes[$key] = $outcome;
        }

        return $outcomes;
    }

    /** The name the episode numbered `$episode` has on the disk after the run. */
    private static function onDisk(string $folder, int $episode): string
    {
        $found = glob($folder . '/*S01E' . sprintf('%02d', $episode) . '*') ?: [];
        self::assertCount(1, $found, 'One file holds episode ' . $episode . ' in ' . $folder);

        return basename($found[0]);
    }
}
