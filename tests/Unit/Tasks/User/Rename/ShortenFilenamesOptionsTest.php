<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\User\Rename;

use App\Config\Cli\RunOptions;
use App\Config\Config;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Platform\HostPlatform;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\Cast;
use App\Core\Utils\MountMapResolver;
use App\Core\Utils\ResultHandler;
use App\Library\Rename\RenamedNameFitter;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\Contracts\Task;
use App\Tasks\Execution\TaskRunOptions;
use App\Tasks\User\Rename\ShortenFilenames;
use PHPUnit\Framework\TestCase;
use Tests\Support\Config\FixedLongNameConfig;
use Tests\Support\FileTransferFactory;
use Tests\Support\LibraryPathGuardFactory;

/**
 * The options of Shorten Long Filenames decide which files are shortened and how far.
 * Maximum Path Length defaults to 259, Windows MAX_PATH less its terminating NUL, and the
 * fewest words a title and a show's title keep, and whether the show's title may be cut,
 * decide between a cut and a failure. The real fitter runs, because what matters is that each
 * option changes the outcome.
 */
final class ShortenFilenamesOptionsTest extends TestCase
{
    use \Tests\Support\Tasks\GuardsTemporaryTransfers;

    /** @var list<string> */
    private array $logged = [];

    /** A series path of 294 characters, past MAX_PATH, whose 211-byte name fits the name limit. */
    private function longPath(): string
    {
        return '/library/TV/' . str_repeat('Deep Folder ', 5) . '/Season 01/Show Name - S01E01 [x265][1080p]'
            . str_repeat('Some Very Long Episode Description ', 5)
            . '.mkv';
    }

    /**
     * @param array<string, mixed> $options
     * @return Result<mixed>
     */
    private function shorten(string $path, array $options = []): Result
    {
        $this->logged = [];

        $logger = self::createStub(LoggerInterface::class);
        $logger->method('info')->willReturnCallback(
            function (mixed $message): void {
                // The task logs plain strings here, but LoggerInterface also takes arrays.
                $this->logged[] = is_array($message)
                    ? implode(' ', array_map(static fn(mixed $part): string => Cast::toString($part), $message))
                    : Cast::toString($message);
            },
        );

        $config = self::createStub(Config::class);
        $masterOptions = self::createStub(RunOptions::class);
        $config->method('runOptions')->willReturn($masterOptions);
        $masterOptions->method('isDryRun')->willReturn(true);

        // The setting refuses, so a shortened name can only come from the task's own target.
        $longNames = new FixedLongNameConfig(['library.long_names' => 'refuse']);
        $policy = FixedLongNameConfig::policyOver($longNames, HostPlatform::Linux);
        $sidecarFiles = FileTransferFactory::sidecarFiles();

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
            $this->temporaryTransfer(FileTransferFactory::sameDevice()),
            LibraryPathGuardFactory::withRoots(['/library', '/tv']),
        );

        return $task->processItem(new TaskRunFile($path));
    }

    /** The path the task would have renamed to, as it announced it in the dry run. */
    private function proposedPath(): string
    {
        foreach ($this->logged as $line) {
            if (str_starts_with($line, 'New Name: ')) {
                return substr($line, strlen('New Name: '));
            }
        }

        return '';
    }

    /** @param Result<mixed> $result */
    private function assertLeftAlone(Result $result): void
    {
        self::assertTrue(
            $result->isSuccess() && $result->getValue() instanceof ProcessOutcome && $result->getValue()->isEvaluated() && !$result->getValue()->hasEffect(),
            'the task would have shortened this to "' . $this->proposedPath() . '", not left it alone',
        );
    }

    /**
     * The proposed path, with room for a forced subtitle, lands within the target, and no
     * closer than one more word of the title would have come.
     *
     * @param Result<mixed> $result
     */
    private function assertWouldShortenTo(Result $result, int $target): void
    {
        $outcome = $result->isSuccess() ? $result->getValue() : null;
        self::assertInstanceOf(ProcessOutcome::class, $outcome, 'the task did not propose a rename at all');
        self::assertTrue($outcome->wouldChange, 'the task did not propose a rename at all: ' . ($outcome->report?->toLogLine() ?? ''));
        $length = strlen($this->proposedPath()) + strlen('.en.forced');
        self::assertLessThanOrEqual($target, $length);
        self::assertGreaterThan($target - strlen(' Description'), $length);
    }

    /** @param Result<mixed> $result */
    private static function outcomeOf(Result $result): ProcessOutcome
    {
        $outcome = $result->isSuccess() ? $result->getValue() : null;
        self::assertInstanceOf(ProcessOutcome::class, $outcome);

        return $outcome;
    }

    public function testTheDefaultTargetIsWindowsMaxPathLessItsNul(): void
    {
        self::assertSame(259, ShortenFilenames::DEFAULT_TARGET_PATH_LENGTH);
        self::assertSame(WindowsLongPath::MAX_USABLE_LENGTH, ShortenFilenames::DEFAULT_TARGET_PATH_LENGTH);
        $attribute = (new \ReflectionClass(ShortenFilenames::class))->getAttributes(Task::class)[0]->newInstance();
        self::assertSame(['target_path_length' => 259, 'fewest_title_words' => 3, 'shorten_show_title' => false, 'fewest_show_title_words' => 3], $attribute->defaults);
    }

    public function testByDefaultAPathPastMaxPathIsShortenedToIt(): void
    {
        $this->assertWouldShortenTo($this->shorten($this->longPath()), 259);
    }

    /** On a client with long-path support the same file is fine, and the task leaves a good name alone. */
    public function testARaisedTargetLeavesAPathTheDefaultWouldShorten(): void
    {
        $this->assertLeftAlone($this->shorten($this->longPath(), ['target_path_length' => 500]));
    }

    /** Lowering the target shortens harder, and the name comes in exactly under it. */
    public function testALoweredTargetShortensFurtherThanTheDefault(): void
    {
        $this->assertWouldShortenTo($this->shorten($this->longPath(), ['target_path_length' => 160]), 160);
    }

    /** The name limit still holds under a target no path reaches. */
    public function testAnyTargetKeepsTheNameWithin255Bytes(): void
    {
        $path = '/tv/Show - S01E01 - ' . trim(str_repeat('word ', 60)) . '.mkv';

        $result = $this->shorten($path, ['target_path_length' => 32767]);

        $outcome = self::outcomeOf($result);
        self::assertTrue($outcome->wouldChange);
        $bytes = strlen(basename($this->proposedPath())) + strlen('.en.forced');
        self::assertLessThanOrEqual(255, $bytes);
        self::assertGreaterThan(255 - strlen(' word'), $bytes);
    }

    /** A path that two more title words would fit, and that the default of three does not. */
    private const string FEW_WORDS = '/library/TV/Deep/Season 01/Show - S01E01 - Alpha Beta Gamma Delta Epsilon Zeta Eta Theta Iota Kappa [x265].mkv';

    /** The limit at which the title fits with its first `$words` words. */
    private static function limitKeeping(int $words): int
    {
        $kept = implode(' ', array_slice(['Alpha', 'Beta', 'Gamma', 'Delta', 'Epsilon'], 0, $words));

        return strlen('/library/TV/Deep/Season 01/Show - S01E01 - ' . $kept . '... [x265].mkv') + strlen('.en.forced');
    }

    /** Fewest Words Kept in the Title decides whether a name that two words fit is cut or fails. */
    public function testFewestWordsKeptInTheTitleDecidesBetweenACutAndAFailure(): void
    {
        $byDefault = self::outcomeOf($this->shorten(self::FEW_WORDS, ['target_path_length' => self::limitKeeping(2)]));
        $withTwo = self::outcomeOf($this->shorten(self::FEW_WORDS, ['target_path_length' => self::limitKeeping(2), 'fewest_title_words' => 2]));

        self::assertTrue($byDefault->isFailed(), 'three words do not fit, so the default fails');
        self::assertTrue($withTwo->wouldChange);
        self::assertStringEndsWith(' - Alpha Beta... [x265].mkv', $this->proposedPath());
    }

    /** A title cut to the fewest words keeps exactly that many. */
    public function testATitleCutToTheFewestKeepsThatMany(): void
    {
        $outcome = self::outcomeOf($this->shorten(self::FEW_WORDS, ['target_path_length' => self::limitKeeping(3)]));

        self::assertTrue($outcome->wouldChange);
        self::assertStringEndsWith(' - Alpha Beta Gamma... [x265].mkv', $this->proposedPath());
        self::assertSame('The episode title would keep 3 of its 10 words, and the path would be ' . (self::limitKeeping(3) - strlen('.en.forced')) . ' characters, within the limit of ' . self::limitKeeping(3) . '.', $outcome->report?->summary);
    }

    /** A path with a long show's title, which only Shorten the Show's Title lets fit. */
    private const string LONG_SHOW = '/tv/A Long Show (2020)/Season 01/A Long Show Title of Many Words (2020) - S01E01 - One Two Three Four [x264].mkv';

    private static function showLimit(string $name): int
    {
        return strlen('/tv/A Long Show (2020)/Season 01/' . $name) + strlen('.en.forced');
    }

    /** Shorten the Show's Title lets the show's title lose words, which it never does while the option is off. */
    public function testShortenTheShowsTitleLetsTheShowTitleBeCut(): void
    {
        $limit = self::showLimit('A Long Show... (2020) - S01E01 - One Two Three... [x264].mkv');

        $off = self::outcomeOf($this->shorten(self::LONG_SHOW, ['target_path_length' => $limit]));
        $on = self::outcomeOf($this->shorten(self::LONG_SHOW, ['target_path_length' => $limit, 'shorten_show_title' => true]));

        self::assertTrue($off->isFailed());
        self::assertTrue($on->wouldChange);
        self::assertSame('/tv/A Long Show (2020)/Season 01/A Long Show... (2020) - S01E01 - One Two Three... [x264].mkv', $this->proposedPath());
    }

    /** Fewest Words Kept in the Show's Title decides how far the show's title may be cut. */
    public function testFewestWordsKeptInTheShowsTitleLimitsItsCut(): void
    {
        $limit = self::showLimit('A Long... (2020) - S01E01 - One Two Three... [x264].mkv');

        $three = self::outcomeOf($this->shorten(self::LONG_SHOW, ['target_path_length' => $limit, 'shorten_show_title' => true]));
        $two = self::outcomeOf($this->shorten(self::LONG_SHOW, ['target_path_length' => $limit, 'shorten_show_title' => true, 'fewest_show_title_words' => 2]));

        self::assertTrue($three->isFailed(), 'the show keeps three words by default');
        self::assertTrue($two->wouldChange);
        self::assertSame('/tv/A Long Show (2020)/Season 01/A Long... (2020) - S01E01 - One Two Three... [x264].mkv', $this->proposedPath());
    }
}
