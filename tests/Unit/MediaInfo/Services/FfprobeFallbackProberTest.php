<?php

declare(strict_types=1);

namespace Tests\Unit\MediaInfo\Services;

use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Process\CommandRunner;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\ResultHandler;
use App\MediaInfo\Models\MediaInfoGeneral;
use App\MediaInfo\Models\MediaInfoRecord;
use App\MediaInfo\Parsing\FfprobeJsonParser;
use App\MediaInfo\Parsing\MusicTagNormalizer;
use App\MediaInfo\Services\FfprobeFallbackProber;
use App\MediaInfo\Worker\FfprobeCommandRunner;
use PHPUnit\Framework\TestCase;
use Tests\Support\ToolAvailabilityFactory;
use Tests\Support\ToolPaths;

/**
 * The fallback's one branch point: does this file now have a usable description, or does
 * nothing anywhere describe it?
 *
 * The collapse asserted here. Every way of not-getting-data becoming the *same* failure
 *. Is what lets {@see \App\MediaInfo\Services\MediaInfoService} handle "ffprobe refused
 * it", "ffprobe timed out", "ffprobe is absent" and "ffprobe parsed but found nothing"
 * with one marker instead of four cases.
 */
final class FfprobeFallbackProberTest extends TestCase
{
    private const string A_FILE = '/srv/library/media/Music/Artist/Album/01 Track.mp3';

    private function prober(FfprobeCommandRunner $runner): FfprobeFallbackProber
    {
        return new FfprobeFallbackProber(
            self::createStub(LoggerInterface::class),
            self::createStub(ResultHandler::class),
            $runner,
            // A real parser: the point of this class is what it does with real output,
            // and a mocked parser would let a broken decode step pass unnoticed.
            new FfprobeJsonParser(
                self::createStub(LoggerInterface::class),
                new LanguageUtils(),
                new MusicTagNormalizer(),
            ),
        );
    }

    /**
     * A real runner over a stubbed {@see CommandRunner}, so the exit-code mapping and the
     * empty-output guard run for real on the way to the prober.
     *
     * @param array{output: string, exitCode: int} $execution
     */
    private function runnerFor(array $execution): FfprobeCommandRunner
    {
        $commandRunner = self::createStub(CommandRunner::class);
        $commandRunner->method('runWithTimeout')->willReturn($execution['exitCode'] === 0 ? Result::success() : Result::commandFailure('exit ' . $execution['exitCode']));
        $commandRunner->method('timedOut')->willReturn(false);
        $commandRunner->method('programRan')->willReturn(true);
        $commandRunner->method('returnCode')->willReturn($execution['exitCode']);
        $commandRunner->method('stdout')->willReturn($execution['output']);

        return new FfprobeCommandRunner(
            self::createStub(LoggerInterface::class),
            $commandRunner,
            ToolPaths::offPath(),
            // PHP's own binary stands in for a present ffprobe, and the stubbed runner never runs it.
            ToolAvailabilityFactory::configured(['ffprobe' => PHP_BINARY]),
        );
    }

    /**
     * @param array{output: string, exitCode: int} $execution
     * @return Result<MediaInfoRecord>
     */
    private function probeWith(array $execution, string $filePath = self::A_FILE): Result
    {
        return $this->prober($this->runnerFor($execution))->probe($filePath, 42, 111, 222);
    }

    public function testUsableFfprobeOutputBecomesARecordWithFfprobeProvenance(): void
    {
        $json = (string) file_get_contents(__DIR__ . '/../../../Fixtures/Ffprobe/mp3-big-id3-tag.json');

        $result = $this->probeWith(['output' => $json, 'exitCode' => 0]);

        self::assertFalse($result->isFailure());
        $record = $result->getValue();
        self::assertInstanceOf(MediaInfoRecord::class, $record);
        $general = $record->general;
        self::assertInstanceOf(MediaInfoGeneral::class, $general);

        self::assertSame('MPEG Audio', $general->format);
        self::assertSame(42, $general->mediaFileId);
        // The stats come from the caller, not from ffprobe. They are what makes the row
        // comparable against the file on the next scan.
        self::assertSame(111, $general->sourceMtime);
        self::assertSame(222, $general->sourceSize);
        self::assertStringStartsWith('ffprobe ', (string) $general->mediainfoVersion);
    }

    public function testACommandFailurePropagates(): void
    {
        $result = $this->probeWith(['output' => '{}', 'exitCode' => 1]);

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('exit=1', $result->getMessage());
    }

    public function testUnparseableOutputIsAFailureRatherThanAThrow(): void
    {
        $result = $this->probeWith(['output' => '{not json', 'exitCode' => 0]);

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('Unparseable ffprobe output', $result->getMessage());
    }

    public function testJsonThatIsNotAnObjectIsAFailure(): void
    {
        $result = $this->probeWith(['output' => '"just a string"', 'exitCode' => 0]);

        self::assertTrue($result->isFailure());
    }

    /**
     *  The collapse. ffprobe answered, the JSON parsed, and there is still nothing to
     * store, which for the caller is identical to ffprobe having refused the file.
     */
    public function testOutputThatDescribesNothingIsAFailureNotAnEmptySuccess(): void
    {
        $json = (string) file_get_contents(__DIR__ . '/../../../Fixtures/Ffprobe/non-media-refused.json');

        $result = $this->probeWith(['output' => $json, 'exitCode' => 0], '/srv/library/media/Movies/notes.txt');

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('read no content either', $result->getMessage());
    }
}
