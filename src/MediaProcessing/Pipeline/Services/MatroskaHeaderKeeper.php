<?php

declare(strict_types=1);

namespace App\MediaProcessing\Pipeline\Services;

use App\Core\Files\FileTransfer;
use App\Core\Files\FreshFileStat;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Process\StopHold;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Pipeline\Models\HeaderLoss;
use App\MediaProcessing\Pipeline\Models\KeptMatroskaHeader;
use App\Streaming\MatroskaLayout;
use Closure;

/**
 * Leaves a person's own MKV as it was when an edit of its header fails.
 *
 * mkvpropedit writes into the file itself and takes the old list of tracks out before it writes the
 * new one, so an edit that a full disk, a time limit, or a stop of the run ended left a file with no
 * track, as a lab guest measured. Nothing else holds the original then. So the bytes the edit can
 * change are read before it starts, which {@see MatroskaLayout} finds, and they are put back when it
 * fails. The clusters, which hold the picture and sound and are nearly the whole file, are never
 * written by it.
 *
 * An edit is never refused here. A file whose header does not read is edited too, and when that
 * edit fails and changed the file, the failure says that nothing could be put back. A computer that
 * loses its power in the middle of an edit is not covered, because what was kept is lost with it.
 */
class MatroskaHeaderKeeper
{
    /** How often the bytes are put back before the file is called damaged. */
    private const int ATTEMPTS = 3;

    private const int PAUSE_MICROSECONDS = 100000;

    public function __construct(
        private readonly FileTransfer $fileTransfer,
        private readonly LoggerInterface $logger,
        private readonly ResultHandler $resultHandler,
    ) {}

    /**
     * Runs `$edit` on the file at `$path`, and puts the file back as it was when the edit fails, when
     * it is stopped, and when it reports success and the file lists fewer tracks than before. A stop
     * of the run waits until that is done.
     *
     * The failure of an edit that left the file changed has the reason {@see HeaderLoss} and no cause,
     * so nothing reads it as a file that a stop left as it was.
     *
     * @param Closure(): Result<null> $edit
     * @return Result<null>
     */
    public function edit(string $path, Closure $edit): Result
    {
        return StopHold::during(function () use ($path, $edit): Result {
            $before = FreshFileStat::of($path);
            $kept = $this->keep($path);
            $edited = $edit();
            if ($edited->isSuccess() && !self::lostTracks($path, $kept)) {
                return $edited;
            }
            $failure = $edited->isSuccess()
                ? Result::commandFailure('mkvpropedit left the file without some of its tracks')->withCategory(LogCategory::forClass(self::class))
                : $edited;
            // A file that never opened was not edited, and one with its old size and date was not changed.
            $untouched = $before === null || FreshFileStat::matches($path, $before['size'], $before['mtime']);
            $putBack = $kept === null ? null : $this->putBack($path, $kept);
            if ($putBack !== null && $putBack->isFailure()) {
                return self::loss($failure, 'The edit failed and left this file damaged, because what it held before could not be put back: ' . LogText::path($path) . "\n" . $putBack->getMessage());
            }
            if ($untouched) {
                return $failure;
            }
            if ($kept === null || !$kept->layout->whole) {
                return self::loss($failure, 'The edit failed, and this file may be damaged, because Tabularr could not read all of its header before the edit: ' . LogText::path($path));
            }

            $this->logger->info('The edit of ' . LogText::path($path) . ' failed, and the file was put back as it was before it.', LogCategory::forClass(self::class));

            $after = $putBack?->getValue() ?? 0;

            // It comes before what the tool said, whose last words are that the file has been modified.
            return Result::commandFailure('The edit failed, and the file was put back as it was before it' . ($after === 0
                ? '.'
                : ', except for ' . CountFormatter::withNoun($after, 'byte', 'bytes') . ' that the edit added at its end and that could not be cut off.'), $failure->getLogLevel())
                ->withCause($failure)
                ->withCategory(LogCategory::forClass(self::class));
        });
    }

    /**
     * The failure a task gives for a failed edit: `$summary`, with the edit's failure as its cause,
     * or, when the file was left changed, the sentence that says so and names the file.
     *
     * @param Result<mixed> $edited
     * @return Result<never>
     */
    public static function failureOf(string $summary, Result $edited): Result
    {
        return $edited->getFailureReason() === HeaderLoss::NotPutBack
            ? Result::fileSystemFailure($edited->getMessage(), $edited->getLogLevel())->withFailureReason(HeaderLoss::NotPutBack)
            : Result::commandFailure($summary)->withCause($edited);
    }

    /**
     * @param Result<null> $failure
     * @return Result<never>
     */
    private static function loss(Result $failure, string $sentence): Result
    {
        return Result::fileSystemFailure($sentence . "\n" . $failure->getMessage(), LogLevel::Error)
            ->withFailureReason(HeaderLoss::NotPutBack)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /** What an edit can change in the file, or null when its header does not read. */
    private function keep(string $path): ?KeptMatroskaHeader
    {
        $stat = FreshFileStat::of($path);
        $layout = MatroskaLayout::read($path);
        if ($stat === null || $layout === null) {
            return null;
        }
        $handle = @fopen(WindowsLongPath::forPhp($path), 'rb');
        if ($handle === false) {
            return null;
        }
        $kept = new KeptMatroskaHeader($layout, $stat['mtime']);
        $whole = true;
        foreach ($layout->spans as $span) {
            for ($at = $span['start']; $whole && $at < $span['end']; $at += KeptMatroskaHeader::CHUNK_BYTES) {
                $length = min(KeptMatroskaHeader::CHUNK_BYTES, $span['end'] - $at);
                $bytes = fseek($handle, $at) === 0 ? @stream_get_contents($handle, $length) : false;
                $whole = $bytes !== false && strlen($bytes) === $length && $kept->add($at, $bytes);
            }
        }
        fclose($handle);
        if (!$whole) {
            $this->logger->debug('The header of ' . LogText::path($path) . ' could not be kept before its edit.', LogCategory::forClass(self::class));
        }

        return $whole ? $kept : null;
    }

    /** @return Result<int> How many bytes the edit added at the end stay there. */
    private function putBack(string $path, KeptMatroskaHeader $kept): Result
    {
        $attempt = 1;
        do {
            $result = $this->fileTransfer->putBackPieces($path, $kept->pieces(...), $kept->layout->fileBytes, $kept->modifiedAt);
            if ($result->isSuccess()) {
                return $result;
            }
            usleep(self::PAUSE_MICROSECONDS);
        } while ($attempt++ < self::ATTEMPTS);

        return $result->log($this->resultHandler, __METHOD__);
    }

    /** Whether the file lists fewer tracks than before. A file that no longer reads is not judged. */
    private static function lostTracks(string $path, ?KeptMatroskaHeader $kept): bool
    {
        $now = $kept === null ? null : MatroskaLayout::read($path);

        return $kept !== null && $now !== null && $now->tracks < $kept->layout->tracks;
    }
}
