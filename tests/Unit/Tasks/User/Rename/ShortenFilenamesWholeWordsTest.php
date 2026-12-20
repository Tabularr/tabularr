<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\User\Rename;

use App\Config\Cli\RunOptions;
use App\Config\Config;
use App\Config\Model\MountMap;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Platform\HostPlatform;
use App\Core\Utils\MountMapResolver;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Library\Rename\RenamedNameFitter;
use App\Library\Rename\SidecarFiles;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\Tasks\Batch\Results\FileReport;
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\Execution\TaskRunOptions;
use App\Tasks\User\Rename\ShortenFilenames;
use PHPUnit\Framework\TestCase;
use Tests\Support\Config\FixedLongNameConfig;
use Tests\Support\FileTransferFactory;
use Tests\Support\LibraryPathGuardFactory;
use Tests\Support\MediaManager\RecordingFileRecords;

/**
 * Shorten Long Paths for Windows over a show with a long title, whose folder name is 93 characters
 * long and whose client path is a Windows share. The task cuts the episode title at whole words,
 * keeps at least Fewest Characters Kept in the Title of it, leaves the show's title whole unless Shorten
 * the Show's Title is on, and fails a file that cannot fit, with a recommendation that names
 * the show's folder.
 */
final class ShortenFilenamesWholeWordsTest extends TestCase
{
    use \Tests\Support\Tasks\StubsTitleFolderShortening;

    use \Tests\Support\Tasks\GuardsTemporaryTransfers;

    public const string SHOW = 'The Laid-Off Cheat-Granting Mage Enjoys a Leisurely Life of Adventure in Another World (2026)';

    public const string TAGS = '[CR][WEBDL-1080p][8bit][x264][EAC3 2.0][JA+EN]';

    public const string TITLE = 'Everyone Knows What Its Like When Nothing Goes Right but Then It Does';

    private const string ROOT = '/mnt/tv';

    /** The episode's server path in a show folder of `$show`. */
    public static function episodePath(string $show = self::SHOW, string $title = self::TITLE, int $episode = 1): string
    {
        return sprintf(
            '%s/%s/Season 01/%s - S01E%02d - %03d - %s - %s -ToonsHub.mkv',
            self::ROOT,
            $show,
            self::SHOW,
            $episode,
            $episode,
            self::TAGS,
            $title,
        );
    }

    /** Words of the title the name keeps before its `...`, or all of them when it is whole. */
    private static function keptTitle(string $name): string
    {
        $start = strpos($name, self::TAGS . ' - ');
        self::assertNotFalse($start, 'the tags are kept: ' . $name);
        $start += strlen(self::TAGS . ' - ');

        return substr($name, $start, (int) strrpos($name, ' -ToonsHub.mkv') - $start);
    }

    /**
     * @param array<string, mixed> $options
     * @return Result<mixed>
     */
    private function runTask(string $path, array $options = [], bool $dryRun = true): Result
    {
        $config = self::createStub(Config::class);
        $masterOptions = self::createStub(RunOptions::class);
        $config->method('runOptions')->willReturn($masterOptions);
        $masterOptions->method('isDryRun')->willReturn($dryRun);
        $logger = self::createStub(LoggerInterface::class);
        // The install maps the server's /mnt/tv to the share \\nas\media\tv.
        $longNames = new FixedLongNameConfig(['library.long_names' => 'fit_file_names'], mounts: new MountMap(['\\\\nas\\media\\tv' => self::ROOT]));
        $transfer = $this->temporaryTransfer(FileTransferFactory::sameDevice());
        $policy = FixedLongNameConfig::policyOver($longNames, HostPlatform::Linux);
        $sidecarFiles = new SidecarFiles($transfer, new ResultHandler($logger), $policy, \Tests\Support\Library\OwedSidecarMovesFactory::repository());
        $runOptions = new TaskRunOptions();
        $runOptions->initialize($options);

        $task = new ShortenFilenames(
            $config,
            $logger,
            self::createStub(ResultHandler::class),
            new RenamedNameFitter($policy, $sidecarFiles),
            new MountMapResolver($longNames, $logger, HostPlatform::Linux),
            $sidecarFiles,
            $runOptions,
            $transfer,
            LibraryPathGuardFactory::withRoots([self::ROOT]),
            self::inertTitleFolders(),
            new RecordingFileRecords(),
        );

        return $task->processItem(new TaskRunFile($path));
    }

    /** @param Result<mixed> $result */
    private static function outcome(Result $result): ProcessOutcome
    {
        self::assertTrue($result->isSuccess(), $result->getMessage());
        $outcome = $result->getValue();
        self::assertInstanceOf(ProcessOutcome::class, $outcome);

        return $outcome;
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

    private static function text(FileReport $report): string
    {
        return implode("\n", array_map(static fn($detail): string => $detail->text, $report->details));
    }

    /**
     * In this show's folder no name fits with its show's title whole, so with the default
     * options every episode fails, and nothing is cut in the middle of a word.
     */
    public function testAnEpisodeInALongShowFolderFailsWithTheDefaultOptionsRatherThanBeingCutMidWord(): void
    {
        $outcome = self::outcome($this->runTask(self::episodePath()));

        self::assertTrue($outcome->isFailed(), 'the file fails: ' . ($outcome->report?->toLogLine() ?? ''));
        self::assertFalse($outcome->wouldChange);
        self::assertNotNull($outcome->report);
        self::assertSame(FileReport::CODE_WHOLE_NAME, $outcome->report->code);
        $text = self::text($outcome->report);
        // \\nas\media\tv\ is 14, the show folder 93, and \Season 01\ 11, so the folders take 119.
        self::assertStringContainsString('The folders take 119 of its characters', $text);
        self::assertStringContainsString('it has to be 249 or fewer', $text);
        self::assertStringContainsString('"' . self::SHOW . '", whose name is 93 characters long', $text);
        // "Everyone" has 8 characters, so the floor of 12 keeps "Everyone Knows".
        self::assertStringContainsString('To keep the first 14 characters of the episode title, it would have to lose 61 characters.', $text);
        self::assertStringContainsString('To keep the whole episode title, it would have to lose 113 characters, which is more than its name has.', $text);
        self::assertStringContainsString(NameMark::fromStars('With *Shorten the Show\'s Title* turned on, the show\'s title could lose words too, and the folder would then have to lose only 5 characters.'), $text);
    }

    /**
     * With the show's title allowed to keep the 12 characters of "The Laid-Off", turning its option
     * on would make the name fit, and the failure says so in characters.
     */
    public function testAFailureSaysWhenShorteningTheShowTitleWouldFit(): void
    {
        $outcome = self::outcome($this->runTask(self::episodePath(), ['fewest_title_characters' => 19, 'fewest_show_title_characters' => 12]));

        self::assertTrue($outcome->isFailed());
        self::assertNotNull($outcome->report);
        self::assertStringContainsString(NameMark::fromStars('With *Shorten the Show\'s Title* turned on, the name would fit, because the show\'s title would keep 12 of its 86 characters.'), self::text($outcome->report));
    }

    /** Once the show's folder is short, the episode title is cut after a whole word. */
    public function testAShortFolderKeepsWholeWordsOfTheEpisodeTitle(): void
    {
        $outcome = self::outcome($this->runTask(self::episodePath('Laid-Off Mage (2026)')));

        self::assertTrue($outcome->wouldChange, $outcome->report?->toLogLine() ?? '');
        $kept = self::keptTitle(self::newName($outcome));
        self::assertStringEndsWith('...', $kept);
        $words = explode(' ', substr($kept, 0, -3));
        self::assertGreaterThanOrEqual(20, strlen(implode(' ', $words)), 'the title keeps at least 20 characters');
        self::assertStringStartsWith(implode(' ', $words) . ' ', self::TITLE, 'the cut ends after a whole word');
        self::assertStringStartsWith(self::SHOW . ' - S01E01 - 001 - ' . self::TAGS . ' - ', self::newName($outcome), 'the show title is whole');
        self::assertMatchesRegularExpression('/^The episode title would keep \d+ of its 69 characters, and the path would be \d+ characters, within the limit of 259.$/', $outcome->report->summary ?? '');
    }

    /** With Shorten the Show's Title on, the show's title is cut at whole words too, after the episode title. */
    public function testTheShowTitleIsCutAtWholeWordsWhenItsOptionIsOn(): void
    {
        $outcome = self::outcome($this->runTask(self::episodePath(), ['shorten_show_title' => true, 'fewest_title_characters' => 19, 'fewest_show_title_characters' => 12]));

        self::assertTrue($outcome->wouldChange, $outcome->report?->toLogLine() ?? '');
        $name = self::newName($outcome);
        self::assertSame('Everyone Knows What...', self::keptTitle($name), 'the episode title keeps its fewest characters first');
        $show = substr($name, 0, (int) strpos($name, ' (2026)'));
        self::assertStringEndsWith('...', $show);
        self::assertStringStartsWith(substr($show, 0, -3) . ' ', self::SHOW, 'the show title is cut after a whole word');
        self::assertMatchesRegularExpression('/^The episode title would keep 19 of its 69 characters, the show\'s title would keep \d+ of its 86 characters, and the path would be \d+ characters, within the limit of 259.$/', $outcome->report->summary ?? '');
    }

    /** A title no longer than Fewest Characters Kept in the Title is never cut. */
    public function testATitleNoLongerThanItsFloorIsNeverCut(): void
    {
        $outcome = self::outcome($this->runTask(self::episodePath('The Laid-Off Mage (2026)', 'Everyone - Knows'), ['target_path_length' => 200]));

        self::assertTrue($outcome->isFailed(), $outcome->report?->toLogLine() ?? '');
    }
}
