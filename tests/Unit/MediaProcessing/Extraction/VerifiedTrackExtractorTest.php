<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Extraction;

use App\Core\Files\OutputTempPathProvider;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Process\CommandRunner;
use App\Core\Utils\LanguageMatcher;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Extraction\ExtractionOutputVerifier;
use App\MediaProcessing\Extraction\ExtractionTrack;
use App\MediaProcessing\Extraction\VerifiedTrackExtractor;
use App\MediaProcessing\Metadata\Providers\MkvMergeProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Support\ToolPaths;
use Tests\Support\UnreadSourceFactory;

/** Tests staged-file ownership, warning acceptance and cleanup on command or verification failure. */
final class VerifiedTrackExtractorTest extends TestCase
{
    use CreatesTemporaryDirectories;

    public function testAWarningExitIsAcceptedWhenOutputVerifies(): void
    {
        $path = $this->createTemporaryFile('extract-warning', 'temp.mka');
        $extractor = $this->extractor($path, 1, false);
        $result = $extractor->extract('/source.mkv', '/final.mka', [$this->track()], false, false);
        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame($path, $result->getValue());
        self::assertFileExists($path);
        $extractor->release($path);
        self::assertFileDoesNotExist($path);
    }

    public function testCommandAndVerificationFailuresRemoveStagedBytes(): void
    {
        foreach ([[2, false], [1, true], [0, true]] as [$code, $wrongTracks]) {
            $path = $this->createTemporaryFile('extract-failed', 'temp.mka');
            $result = $this->extractor($path, $code, $wrongTracks)->extract('/source.mkv', '/final.mka', [$this->track()], false, false);
            self::assertTrue($result->isFailure());
            self::assertFileDoesNotExist($path);
        }
    }

    public function testASourceThatCouldNotBeReadToItsEndLeavesNoFile(): void
    {
        $path = $this->createTemporaryFile('extract-unread', 'temp.mka');
        $result = $this->extractor($path, 1, false, 'This usually indicates a damaged file structure. The file will not be processed further.')
            ->extract('/source.mkv', '/final.mka', [$this->track()], false, false);

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('could not be read to its end', $result->getMessage());
        self::assertFileDoesNotExist($path);
    }

    private function track(): ExtractionTrack
    {
        return new ExtractionTrack(1, 1, 'audio', '42', 'A_AAC', 'en', 2, 'Track 1');
    }

    /**
     * The runner stub keeps CommandRunner's contract: MKVToolNix's warning exit 1 is a
     * success, and 2 is a failure.
     */
    private function extractor(string $path, int $code, bool $wrongTracks, string $output = 'tool output'): VerifiedTrackExtractor
    {
        $temp = self::createStub(OutputTempPathProvider::class);
        $temp->method('forDestination')->willReturn(Result::successWithString($path));
        $runner = self::createStub(CommandRunner::class);
        $runner->method('run')->willReturn($code <= 1 ? Result::success() : Result::commandFailure('Exit ' . $code));
        $runner->method('returnCode')->willReturn($code);
        $runner->method('output')->willReturn($output);
        $tools = ToolPaths::offPath();
        $probe = self::createStub(MkvMergeProvider::class);
        $probe->method('readFresh')->willReturn(Result::successWithArray(['tracks' => $wrongTracks ? [] : [['type' => 'audio', 'properties' => ['uid' => '42', 'codec_id' => 'A_AAC', 'language' => 'eng']]], 'container' => ['properties' => ['duration' => 2_000_000_000]]]));
        $logger = self::createStub(LoggerInterface::class);
        return new VerifiedTrackExtractor($temp, $runner, $tools, $probe, new ExtractionOutputVerifier(new LanguageMatcher(new LanguageUtils())), self::createStub(ResultHandler::class), $logger, UnreadSourceFactory::reading());
    }
}
