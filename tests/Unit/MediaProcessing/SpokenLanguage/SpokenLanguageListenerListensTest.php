<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\SpokenLanguage;

use App\Config\AppDataRoot;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Process\CommandLine;
use App\Core\Process\CommandRunner;
use App\Core\Process\ExternalTool;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\SpokenLanguage\HeardLanguage;
use App\MediaProcessing\SpokenLanguage\SpokenLanguageListener;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Support\ToolAvailabilityFactory;
use Tests\Support\ToolPaths;

/**
 * How the listener listens to a track: which stretches it cuts, which it asks, where their files go,
 * and that none is left after, with programs that write the files the real ones write.
 */
final class SpokenLanguageListenerListensTest extends TestCase
{
    use CreatesTemporaryDirectories;

    /** @var list<array{tool: ?ExternalTool, argv: list<string>}> */
    private array $ran = [];

    /** @var list<string> */
    private array $written = [];

    private string $output = '';

    /**
     * A listener whose programs write a stretch of 30 seconds, a speech file of `$speech[$i]` seconds
     * for stretch `$i`, and name `$languages[$i]` for it.
     *
     * @param array<int, float> $speech
     * @param array<int, string> $languages
     */
    private function listener(array $speech, array $languages): SpokenLanguageListener
    {
        $this->ran = [];
        $this->written = [];
        $runner = self::createStub(CommandRunner::class);
        $runner->method('output')->willReturnCallback(fn(): string => $this->output);
        $runner->method('run')->willReturnCallback(function (CommandLine $command) use ($speech, $languages): Result {
            $argv = array_values($command->argv());
            $this->ran[] = ['tool' => $command->tool(), 'argv' => $argv];
            $last = (string) end($argv);
            $stretch = preg_match('/-(\d+)(?:-speech)?\.wav$/', $last, $m) === 1 ? (int) $m[1] : -1;
            $this->output = '';
            match ($command->tool()) {
                ExternalTool::Ffmpeg => $this->writeWav($last, 30.0),
                ExternalTool::SherpaVad => $this->writeWav($last, $speech[$stretch] ?? 0.0),
                ExternalTool::SherpaLanguageId => $this->output = "Done!\nElapsed seconds: 0.2 s\n" . ($languages[$stretch] ?? 'en') . "\n",
                default => null,
            };

            return Result::success();
        });
        $logger = self::createStub(LoggerInterface::class);

        return new SpokenLanguageListener(
            ToolPaths::offPath(),
            ToolAvailabilityFactory::configured(),
            $runner,
            new ResultHandler($logger),
            $logger,
        );
    }

    /** Writes the header of a 16 kHz mono 16-bit WAV that says it holds `$seconds` of sound. */
    private function writeWav(string $path, float $seconds): void
    {
        $dir = dirname($path);
        if (!is_dir($dir)) {
            mkdir($dir, 0o777, true);
        }
        $format = pack('vvVVvv', 1, 1, 16000, 32000, 2, 16);
        $bytes = (int) round($seconds * 32000);
        file_put_contents($path, 'RIFF' . pack('V', 4 + 8 + strlen($format) + 8 + $bytes) . 'WAVE'
            . 'fmt ' . pack('V', strlen($format)) . $format . 'data' . pack('V', $bytes));
        $this->written[] = $path;
    }

    /** @return list<array{tool: ?ExternalTool, argv: list<string>}> */
    private function runsOf(ExternalTool $tool): array
    {
        return array_values(array_filter($this->ran, static fn(array $run): bool => $run['tool'] === $tool));
    }

    private function heard(SpokenLanguageListener $listener, string $video, float $seconds): HeardLanguage
    {
        $result = $listener->listen($video, 0, $seconds);
        self::assertTrue($result->isSuccess());
        $heard = $result->getValue();
        self::assertInstanceOf(HeardLanguage::class, $heard);

        return $heard;
    }

    /** @return list<string> */
    private static function leftInTheRuntimeFolder(): array
    {
        return glob(AppDataRoot::runtimeDir() . DIRECTORY_SEPARATOR . 'spoken-language-*') ?: [];
    }

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        putenv(AppDataRoot::ENV_VAR . '=' . $this->createTemporaryDirectory('listen-root'));
        AppDataRoot::resetForTests();
    }

    #[\Override]
    protected function tearDown(): void
    {
        foreach ($this->written as $file) {
            @unlink($file);
        }
        putenv(AppDataRoot::ENV_VAR);
        AppDataRoot::resetForTests();
        parent::tearDown();
    }

    /** A stretch with under 5 seconds of speech is never asked, so music or effects decide nothing. */
    public function testAStretchWithTooLittleSpeechIsNotAsked(): void
    {
        $listener = $this->listener([0 => 4.9, 1 => 6.0, 2 => 6.0], [0 => 'en', 1 => 'de', 2 => 'de']);

        $heard = $this->heard($listener, '/media/Movies/Film (2001)/Film (2001).mkv', 600.0);

        self::assertSame('de', $heard->language);
        self::assertSame(['de', 'de'], $heard->stretches);
        self::assertCount(2, $this->runsOf(ExternalTool::SherpaLanguageId));
    }

    /** The first stretch lies at 30 % of the track and none at its start, where a film has music and credits. */
    public function testTheStartOfTheTrackIsNeverHeard(): void
    {
        $listener = $this->listener(array_fill(0, 7, 0.0), []);

        $this->heard($listener, '/media/Movies/Film (2001)/Film (2001).mkv', 600.0);

        $starts = array_map(static fn(array $run): float => (float) $run['argv'][(int) array_search('-ss', $run['argv'], true) + 1], $this->runsOf(ExternalTool::Ffmpeg));
        self::assertCount(7, $starts);
        self::assertEqualsWithDelta(600.0 * 0.3 - 15.0, $starts[0], 0.01);
        foreach ($starts as $start) {
            self::assertGreaterThanOrEqual(600.0 * 0.2 - 15.0, $start);
        }
    }

    /** The first three stretches are always heard, so a third that names another language leaves the track. */
    public function testTheFirstThreeStretchesAreAlwaysHeard(): void
    {
        $listener = $this->listener(array_fill(0, 7, 6.0), [0 => 'de', 1 => 'de', 2 => 'en']);

        $heard = $this->heard($listener, '/media/Movies/Film (2001)/Film (2001).mkv', 600.0);

        self::assertNull($heard->language);
        self::assertSame('its stretches sounded like different languages', $heard->why);
        self::assertCount(3, $this->runsOf(ExternalTool::Ffmpeg));
    }

    /** A later stretch is heard only while too few had speech, and listening stops once two agree. */
    public function testALaterStretchIsHeardOnlyWhileTooFewHadSpeech(): void
    {
        $listener = $this->listener([0 => 0.0, 1 => 0.0, 2 => 6.0, 3 => 6.0, 4 => 6.0], [2 => 'ja', 3 => 'ja', 4 => 'ko']);

        $heard = $this->heard($listener, '/media/Movies/Film (2001)/Film (2001).mkv', 600.0);

        self::assertSame('ja', $heard->language);
        self::assertCount(4, $this->runsOf(ExternalTool::Ffmpeg));
    }

    /** Every stretch is cut into the runtime folder, never beside the video, and none is left after. */
    public function testTheStretchesGoToTheRuntimeFolderAndNoneIsLeft(): void
    {
        $videoDir = $this->createTemporaryDirectory('listen-video');
        $video = $videoDir . DIRECTORY_SEPARATOR . 'Film (2001).mkv';
        $listener = $this->listener(array_fill(0, 7, 6.0), array_fill(0, 7, 'fr'));

        $this->heard($listener, $video, 600.0);

        self::assertNotSame([], $this->written);
        foreach ($this->written as $file) {
            self::assertStringStartsWith(AppDataRoot::runtimeDir() . DIRECTORY_SEPARATOR, $file);
        }
        self::assertSame([], glob($videoDir . DIRECTORY_SEPARATOR . '*') ?: []);
        self::assertSame([], self::leftInTheRuntimeFolder());
    }

    /** A track under a minute is not listened to, because two stretches cannot fit apart in it. */
    public function testATrackUnderAMinuteIsNotListenedTo(): void
    {
        $listener = $this->listener(array_fill(0, 7, 6.0), array_fill(0, 7, 'fr'));

        $heard = $this->heard($listener, '/media/Movies/Film (2001)/Film (2001).mkv', 59.0);

        self::assertNull($heard->language);
        self::assertSame('the track is too short to hear its language reliably', $heard->why);
        self::assertSame([], $this->ran);
    }
}
