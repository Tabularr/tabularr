<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\User\Rename;

use App\Config\Cli\RunOptions;
use App\Config\Config;
use App\Config\Model\MountMap;
use App\Core\Logging\LoggerInterface;
use App\Core\Platform\HostPlatform;
use App\Core\Utils\MountMapResolver;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Library\Rename\RenamedNameFitter;
use App\Library\Rename\SidecarFiles;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\Tasks\Batch\Contracts\RunStartProcessorInterface;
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
 * With Shorten the Show's Title on, Shorten Long Paths for Windows makes the show's title one
 * decision for every episode in a season folder, so the episode numbers line up down the folder
 * and the episodes sort in their order. When every episode of the folder in the run needs the
 * show's title cut, each gets the same cut. When only some do, those fail rather than take a show's
 * title the others do not have, and an episode whose show's title an earlier run cut shorter fails
 * and is named in the closing sentence. A file that fits is never renamed only to match. The names
 * come from a real library, from Alya Sometimes Hides Her Feelings in Russian and Arifureta - From
 * Commonplace to World's Strongest, in a folder whose path is as long as that library's client path.
 */
final class ShortenFilenamesSeriesShowTitleTest extends TestCase
{
    use \Tests\Support\Tasks\StubsTitleFolderShortening;

    use \Tests\Support\Tasks\GuardsTemporaryTransfers;

    use CreatesTemporaryDirectories;

    private const string ROOT = '/media/tv/Anime-Dual';

    private const string ALYA = self::ROOT . '/Alya Sometimes Hides Her Feelings in Russian (2024) {tvdb-432531}/Season 01';

    private const string ARIFURETA = self::ROOT . '/Arifureta - From Commonplace to World\'s Strongest (2019) {tvdb-347882}/Season 01';

    /** The task the last run built, which the closing sentence is asked of. */
    private ?ShortenFilenames $task = null;

    /**
     * The four names the reported run started from, which an earlier version had already cut, by
     * episode number with each episode title.
     *
     * @return array<string, string>
     */
    private static function alyaBefore(): array
    {
        return [
            'E01' => self::alya('in...', '01', 'AAC', 'Alya Hides Her Feelin...'),
            'E02' => self::alya('in...', '02', 'AAC', 'So Much for Childhood...'),
            'E04' => self::alya('in...', '04', 'EAC3', 'An Outpouring of Emo...'),
            'E05' => self::alya('in...', '05', 'EAC3', 'Different People Com...'),
        ];
    }

    /**
     * The name of an episode, with the show's title cut as `$show` says: "in..." as the reported
     * season had it, "..." after "Feelings", or "Her..." after "Her".
     */
    private static function alya(string $show, string $episode, string $audio, string $title): string
    {
        return sprintf(
            '%s (2024) - S01E%s - 0%s - [CMv2][WEBDL-1080p][8bit][x265][%s 2.0][EN+JA] - %s -LostYears.mkv',
            match ($show) {
                'in...'  => 'Alya Sometimes Hides Her Feelings in...',
                '...'    => 'Alya Sometimes Hides Her Feelings...',
                default  => 'Alya Sometimes Hides Her...',
            },
            $episode,
            $episode,
            $audio,
            $title,
        );
    }

    /**
     * The reported run: only the second episode needs its show's title cut, because its episode
     * title "So Much for Childhood..." is too short to cut, so it fails rather than take a show's
     * title the season's other episodes do not have, and the others lose words of their episode
     * titles only.
     */
    public function testAnEpisodeThatAloneNeedsTheShowTitleCutFails(): void
    {
        $outcomes = $this->runOver(self::ALYA, self::alyaBefore());

        $e02 = $outcomes['E02'];
        self::assertTrue($e02->isFailed(), $e02->report?->toLogLine() ?? '');
        self::assertSame(ShortenFilenames::WOULD_BE_SHOW_TITLE_UNMATCHED, $e02->report?->summary);
        $text = self::text($e02);
        self::assertStringContainsString('It fits only with its show\'s title cut to "Alya Sometimes Hides Her Feelings...", which the other episodes in the folder do not need, so their names would no longer line up.', $text);
        self::assertStringContainsString('To keep the show\'s title whole, turn on ' . NameMark::of('Shorten the Title Folder') . ', or give the series a shorter folder name in Sonarr.', $text);
        self::assertStringContainsString('Shorten the name of the folder "Alya Sometimes Hides Her Feelings in Russian (2024) {tvdb-432531}"', $text);
        self::assertSame([
            'E01' => self::alya('in...', '01', 'AAC', 'Alya Hides Her...'),
            'E04' => self::alya('in...', '04', 'EAC3', 'An Outpouring of...'),
            'E05' => self::alya('in...', '05', 'EAC3', 'Different People...'),
        ], array_map(self::newName(...), array_diff_key($outcomes, ['E02' => true])));
        self::assertStringStartsWith('1 file would fail, because its show\'s title would no longer match the other episodes in its folder.', $this->closingNote());
    }

    /**
     * When every episode of the season needs its show's title cut, each gets the same one, the
     * shortest any of them needs, and its episode title then keeps every word its path has room for.
     */
    public function testWhenEveryEpisodeNeedsTheShowTitleCutEachGetsTheSameCut(): void
    {
        $outcomes = $this->runOver(self::ALYA, self::alyaBefore(), ['target_path_length' => 252]);

        self::assertSame([
            'E01' => self::alya('Her...', '01', 'AAC', 'Alya Hides Her Feelin...'),
            'E02' => self::alya('Her...', '02', 'AAC', 'So Much for Childhood...'),
            'E04' => self::alya('Her...', '04', 'EAC3', 'An Outpouring of Emo...'),
            'E05' => self::alya('Her...', '05', 'EAC3', 'Different People Com...'),
        ], array_map(self::newName(...), $outcomes));
        self::assertSame(
            'The episode title would keep all 24 of its characters, the show\'s title would keep 24 of its 39 characters to match the other episodes in its folder, and the path would be 238 characters, within the limit of 252.',
            $outcomes['E01']->report?->summary,
        );
        self::assertSame(
            'The episode title would keep all 24 of its characters, the show\'s title would keep 24 of its 39 characters, and the path would be 238 characters, within the limit of 252.',
            $outcomes['E02']->report?->summary,
            'the episode that needs the most says nothing of the others',
        );
        self::assertSame('', $this->closingNote());
    }

    /**
     * A run over the season as the reported run left it: the second episode's show's title was cut
     * shorter than the others', and it cannot be put back within the limit, so it fails and the
     * closing sentence names it. The others fit and keep their names.
     */
    public function testAnEpisodeWhoseShowTitleAnEarlierRunCutFailsAndIsNamed(): void
    {
        $names = [
            'E01' => self::alya('in...', '01', 'AAC', 'Alya Hides Her...'),
            'E02' => self::alya('...', '02', 'AAC', 'So Much for Childhood...'),
            'E04' => self::alya('in...', '04', 'EAC3', 'An Outpouring of...'),
            'E05' => self::alya('in...', '05', 'EAC3', 'Different People...'),
        ];

        $outcomes = $this->runOver(self::ALYA, $names);

        foreach (['E01', 'E04', 'E05'] as $episode) {
            self::assertFalse($outcomes[$episode]->wouldChange, 'a file that fits is never renamed only to match');
            self::assertFalse($outcomes[$episode]->isFailed());
        }
        self::assertTrue($outcomes['E02']->isFailed());
        self::assertSame(ShortenFilenames::WOULD_BE_SHOW_TITLE_CUT_EARLIER, $outcomes['E02']->report?->summary);
        $text = self::text($outcomes['E02']);
        self::assertStringContainsString('Its show\'s title is "Alya Sometimes Hides Her Feelings...", and the other episodes in the folder have "Alya Sometimes Hides Her Feelings in...".', $text);
        self::assertStringContainsString('With their show\'s title the path would be 250 characters, more than the 249 it can have, so the longer show\'s title cannot be put back.', $text);
        self::assertSame('The file "' . $names['E02'] . '" would fail, because an earlier run cut its show\'s title differently from the other episodes in its folder.', $this->closingNote());
    }

    /**
     * The second reported series: an earlier run cut the show's title of the third, seventh, and
     * thirteenth episodes shorter than the other ten's, so those three fail and are named, and the
     * other ten, which fit, keep their names.
     */
    public function testTheArifuretaEpisodesCutShorterEarlierFailAndAreNamed(): void
    {
        $names = [];
        for ($episode = 1; $episode <= 13; $episode++) {
            $show = in_array($episode, [3, 7, 13], true) ? 'Arifureta - From Commonplace to...' : 'Arifureta - From Commonplace to World\'...';
            $names[sprintf('E%02d', $episode)] = sprintf('%s (2019) - S01E%02d - 0%02d - [WEBDL-1080p][8bit][x264][AAC 2.0][JA] - Episode %d -Tsundere-Raws.mkv', $show, $episode, $episode, $episode);
        }

        $outcomes = $this->runOver(self::ARIFURETA, $names);

        $failed = array_keys(array_filter($outcomes, static fn(ProcessOutcome $outcome): bool => $outcome->isFailed()));
        self::assertSame(['E03', 'E07', 'E13'], $failed);
        self::assertSame([], array_keys(array_filter($outcomes, static fn(ProcessOutcome $outcome): bool => $outcome->wouldChange)));
        self::assertStringContainsString('This task only shortens names, so it does not give the file the longer show\'s title back.', self::text($outcomes['E03']));
        self::assertSame(
            sprintf('The files "%s", "%s", and "%s" would fail, because an earlier run cut their show\'s titles differently from the other episodes in their folders.', $names['E03'], $names['E07'], $names['E13']),
            $this->closingNote(),
        );
    }

    /**
     * A season an earlier version cut file by file, as it left A Returner's Magic Should Be Special
     * on the lab guest: three episodes have "A Returner's Magic Should...", seven have "A Returner's
     * Magic Should Be...", and the two whose names it could not shorten enough keep the whole show's
     * title. Every episode needs its show's title cut, the whole ones too, so each gets the cut the
     * one that needs the most has. The seven are cut further to match, the three keep their names, and
     * the two whole ones fail because no cut fits them. None of them is an earlier cut that cannot be
     * put back, because the show's title the folder gets is no longer than theirs.
     */
    public function testWhenEveryEpisodeNeedsTheCutAnEarlierCutLongerThanTheSharedOneIsCutFurther(): void
    {
        $root = '/media/media/media/Series/Anime-Dual';
        $folder = $root . '/A Returner\'s Magic Should Be Special (2023) {tvdb-432815}/Season 01';
        $titles = [1 => 'Destruction', 'The Test', 'Comrades', 'Forming a Party', 'Rapier', 'Final Round', 'Magical Beasts', 'Crash', 'Showdown', 'Respite', 'A Raid', 'Anti-Mage'];
        $show = static fn(int $episode): string => match (true) {
            in_array($episode, [1, 6, 12], true) => 'A Returner\'s Magic Should...',
            in_array($episode, [4, 7], true)     => 'A Returner\'s Magic Should Be Special',
            default                              => 'A Returner\'s Magic Should Be...',
        };
        $name = static fn(int $episode, string $showTitle): string => sprintf('%s (2023) - S01E%02d - %03d - [CMv3][HDTV-1080p][10bit][x265][AAC 2.0][EN+JA] - %s -Judas.mkv', $showTitle, $episode, $episode, $titles[$episode]);
        $names = [];
        foreach ($titles as $episode => $title) {
            $names[sprintf('E%02d', $episode)] = $name($episode, $show($episode));
        }

        $outcomes = $this->runOver($folder, $names, ['target_path_length' => 240], [$root]);

        self::assertSame(['E04', 'E07'], array_keys(array_filter($outcomes, static fn(ProcessOutcome $outcome): bool => $outcome->isFailed())));
        self::assertSame(ShortenFilenames::WOULD_BE_TOO_LONG, $outcomes['E04']->report?->summary);
        self::assertSame(ShortenFilenames::WOULD_BE_TOO_LONG, $outcomes['E07']->report?->summary);
        foreach ([1, 6, 12] as $episode) {
            $outcome = $outcomes[sprintf('E%02d', $episode)];
            self::assertFalse($outcome->wouldChange || $outcome->isFailed(), 'an episode that already has the shared show\'s title keeps its name');
        }
        foreach ([2, 3, 5, 8, 9, 10, 11] as $episode) {
            $outcome = $outcomes[sprintf('E%02d', $episode)];
            self::assertSame($name($episode, 'A Returner\'s Magic Should...'), self::newName($outcome));
            self::assertStringContainsString('the show\'s title would keep 25 of its 36 characters to match the other episodes in its folder', $outcome->report->summary ?? '');
        }
        self::assertSame(
            '2 files would fail, because their names cannot be shortened enough. Shorten the name of the folder "A Returner\'s Magic Should Be Special (2023) {tvdb-432815}" by at least 4 characters.',
            $this->closingNote(),
        );
    }

    /** Only the files the run holds are compared, so a run without the earlier cut changes nothing. */
    public function testAFileTheRunDoesNotHoldIsNotCompared(): void
    {
        $names = [
            'E01' => self::alya('in...', '01', 'AAC', 'Alya Hides Her...'),
            'E04' => self::alya('in...', '04', 'EAC3', 'An Outpouring of...'),
        ];

        $outcomes = $this->runOver(self::ALYA, $names);

        self::assertFalse($outcomes['E01']->wouldChange || $outcomes['E01']->isFailed());
        self::assertFalse($outcomes['E04']->wouldChange || $outcomes['E04']->isFailed());
    }

    /** With Shorten the Show's Title off, no show's title is cut or compared, as before. */
    public function testWithShortenTheShowTitleOffNoShowTitleIsCutOrCompared(): void
    {
        $names = [
            'E01' => self::alya('in...', '01', 'AAC', 'Alya Hides Her...'),
            'E02' => self::alya('...', '02', 'AAC', 'So Much for Childhood...'),
        ];

        $outcomes = $this->runOver(self::ALYA, $names, ['shorten_show_title' => false]);

        self::assertFalse($outcomes['E01']->wouldChange || $outcomes['E01']->isFailed());
        self::assertFalse($outcomes['E02']->wouldChange || $outcomes['E02']->isFailed());
    }

    /**
     * When every episode gets the same show's title, one whose new name another file of the folder
     * already has fails, as a file whose shorter name is taken does.
     */
    public function testAFileWhoseSharedShowTitleNameIsTakenFails(): void
    {
        $folder = $this->createTemporaryDirectory('shorten-series') . '/Show (2020)/Season 01';
        mkdir($folder, 0o777, true);
        $names = [
            'E01' => 'Show Name Goes On Forever (2020) - S01E01 - Pilot.mkv',
            'E02' => 'Show Name Goes On Forever (2020) - S01E02 - Pilot Again.mkv',
        ];
        foreach ([...$names, 'Show Name Goes... (2020) - S01E01 - Pilot.mkv'] as $name) {
            file_put_contents($folder . '/' . $name, 'video');
        }
        // E02 needs its show's title cut to "Show Name Goes...", and E01, six characters shorter, to "Show Name Goes On...".
        $target = strlen($folder . '/' . $names['E02']) + strlen('.en.forced') - 8;

        $outcomes = $this->runOver($folder, $names, ['target_path_length' => $target, 'fewest_show_title_characters' => 5], [dirname($folder, 2)]);

        self::assertTrue($outcomes['E02']->wouldChange);
        self::assertSame('Show Name Goes... (2020) - S01E02 - Pilot Again.mkv', self::newName($outcomes['E02']));
        self::assertTrue($outcomes['E01']->isFailed());
        self::assertSame(ShortenFilenames::WOULD_BE_NAME_TAKEN, $outcomes['E01']->report?->summary);
    }

    /** A real run renames every episode on the disk to the shared show's title. */
    public function testARealRunGivesEveryEpisodeTheSameShowTitle(): void
    {
        $folder = $this->createTemporaryDirectory('shorten-series') . '/Show (2020)/Season 01';
        mkdir($folder, 0o777, true);
        $names = [
            'E01' => 'Show Name Goes On Forever (2020) - S01E01 - Pilot.mkv',
            'E02' => 'Show Name Goes On Forever (2020) - S01E02 - Pilot Again.mkv',
        ];
        foreach ($names as $name) {
            file_put_contents($folder . '/' . $name, 'video');
        }
        $target = strlen($folder . '/' . $names['E02']) + strlen('.en.forced') - 8;

        $outcomes = $this->runOver($folder, $names, ['target_path_length' => $target, 'fewest_show_title_characters' => 5], [dirname($folder, 2)], dryRun: false);

        self::assertTrue($outcomes['E01']->changed);
        self::assertStringContainsString('the show\'s title keeps 14 of its 25 characters to match the other episodes in its folder', $outcomes['E01']->report->summary ?? '');
        $onDisk = array_map('basename', glob($folder . '/*.mkv') ?: []);
        sort($onDisk);
        self::assertSame(['Show Name Goes... (2020) - S01E01 - Pilot.mkv', 'Show Name Goes... (2020) - S01E02 - Pilot Again.mkv'], $onDisk);
    }

    /**
     * Runs the task over `$names` in `$folder`, as a run does: it learns every file of the run
     * first, and then takes each in turn.
     *
     * @param array<string, string> $names
     * @param array<string, mixed> $options
     * @param list<string> $roots
     * @return array<string, ProcessOutcome>
     */
    private function runOver(string $folder, array $names, array $options = [], array $roots = [self::ROOT], bool $dryRun = true): array
    {
        $config = self::createStub(Config::class);
        $masterOptions = self::createStub(RunOptions::class);
        $config->method('runOptions')->willReturn($masterOptions);
        $masterOptions->method('isDryRun')->willReturn($dryRun);
        $logger = self::createStub(LoggerInterface::class);
        $longNames = new FixedLongNameConfig(['library.long_names' => 'fit_file_names'], mounts: new MountMap([]));
        $transfer = $this->temporaryTransfer(FileTransferFactory::sameDevice());
        $policy = FixedLongNameConfig::policyOver($longNames, HostPlatform::Linux);
        $sidecarFiles = new SidecarFiles($transfer, new ResultHandler($logger), $policy, \Tests\Support\Library\OwedSidecarMovesFactory::repository());
        $runOptions = new TaskRunOptions();
        $runOptions->initialize([...['shorten_show_title' => true], ...$options]);

        $task = new ShortenFilenames(
            $config,
            $logger,
            self::createStub(ResultHandler::class),
            new RenamedNameFitter($policy, $sidecarFiles),
            new MountMapResolver($longNames, $logger, HostPlatform::Linux),
            $sidecarFiles,
            $runOptions,
            $transfer,
            LibraryPathGuardFactory::withRoots($roots),
            self::inertTitleFolders(),
            new RecordingFileRecords(),
        );
        self::assertInstanceOf(RunStartProcessorInterface::class, $task, 'the task learns every file of the run before the first');

        $this->task = $task;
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

    private function closingNote(): string
    {
        self::assertNotNull($this->task);

        return $this->task->closingNote();
    }

    private static function text(ProcessOutcome $outcome): string
    {
        return implode("\n", array_map(static fn($detail): string => $detail->text, $outcome->report->details ?? []));
    }

    private static function newName(ProcessOutcome $outcome): string
    {
        foreach ($outcome->report->details ?? [] as $detail) {
            if ($detail->label === 'New name') {
                return $detail->items[0]['text'];
            }
        }
        self::fail('The report names no new name: ' . ($outcome->report?->toLogLine() ?? ''));
    }
}
