<?php

declare(strict_types=1);

namespace App\MediaProcessing\Extraction;

use App\Core\Files\OutputTempPathProvider;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\Result;
use App\Core\Process\CommandRunner;
use App\Core\Process\ExternalTool;
use App\Core\Process\ToolPathResolver;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Metadata\Providers\MkvMergeProvider;
use App\MediaProcessing\Pipeline\Services\UnreadSource;

/** Writes and verifies a staged extraction before its caller publishes the final name. */
class VerifiedTrackExtractor
{
    public function __construct(
        private readonly OutputTempPathProvider $tempPaths,
        private readonly CommandRunner $runner,
        private readonly ToolPathResolver $tools,
        private readonly MkvMergeProvider $metadata,
        private readonly ExtractionOutputVerifier $verifier,
        private readonly ResultHandler $resultHandler,
        private readonly LoggerInterface $logger,
        private readonly UnreadSource $unreadSource,
    ) {}

    /**
     * A successful caller owns the returned temp path and releases it after placement.
     * @param list<ExtractionTrack> $tracks
     * @return Result<string>
     */
    public function extract(string $source, string $finalPath, array $tracks, bool $video, bool $chapters): Result
    {
        $temp = $this->tempPaths->forDestination($finalPath, $source)->log($this->resultHandler, __METHOD__);
        if ($temp->isFailure()) {
            return $temp;
        }
        $path = $temp->getValue();
        $verified = false;
        try {
            $ids = array_map(static fn(ExtractionTrack $track): int => $track->id, $tracks);
            $command = $this->tools->commandLine(ExternalTool::MkvMerge)
                ->with(...ExtractionArguments::build($source, $path, $ids, $video, $chapters));
            $result = $this->runner->run($command)->log($this->resultHandler, __METHOD__);
            if ($result->isFailure()) {
                return Result::commandFailure('Track extraction failed: ' . $result->getMessage())->withCause($result);
            }
            $unread = $this->unreadSource->failure($this->runner->output(), [$source], $path);
            if ($unread !== null) {
                return $unread;
            }
            $probe = $this->metadata->readFresh($path)->log($this->resultHandler, __METHOD__);
            if ($probe->isFailure()) {
                return $probe;
            }
            $check = $this->verifier->verify($probe->getValue(), $tracks, $video && $chapters)->log($this->resultHandler, __METHOD__);
            if ($check->isFailure()) {
                return $check;
            }
            $verified = true;
            return Result::successWithString($path);
        } finally {
            if (!$verified) {
                $this->release($path);
            }
        }
    }

    /** Removes unpublished bytes and their temp registry entry. */
    public function release(string $path): void
    {
        if (is_file(WindowsLongPath::forPhp($path)) && !@unlink(WindowsLongPath::forPhp($path))) {
            $this->logger->warning('Could not remove extraction temp file: ' . LogText::path($path), LogCategory::forClass(self::class));
            return;
        }
        $this->tempPaths->release($path);
    }
}
