<?php

declare(strict_types=1);

namespace App\MediaProcessing\Pipeline\Services;

use App\Config\SettingsRegistry;
use App\Core\Files\FileTransfer;
use App\Core\Files\FreshFileStat;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Process\InPlaceEdit;
use App\Core\Process\StopHold;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\MonotonicClock;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Pipeline\Models\HeaderLoss;
use App\MediaProcessing\Pipeline\Models\KeptMatroskaHeader;
use App\MediaProcessing\Pipeline\Models\OwedMkvTail;
use App\MediaProcessing\Pipeline\Models\StoppedMkvEdit;
use App\Streaming\MatroskaEditCheck;
use App\Streaming\MatroskaEditTrace;
use App\Streaming\MatroskaLayout;
use App\Streaming\MatroskaSegment;
use Closure;
use Generator;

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
 * They are put back only into the file they were read from. Sonarr or a person can replace a file, or go on
 * writing it, while mkvpropedit runs, and the header of the old file would then damage the new one. So
 * the file is known by some of its picture and sound, which no edit of the header changes. A file that
 * cannot be read says nothing about that. A network share that drops for a moment ends an edit and answers
 * again soon after, so such a file is read again for some seconds before it is called damaged.
 *
 * A computer that loses its power in the middle of an edit, or a process the system kills, puts nothing back
 * itself. So the bytes are on the disk under the data root before the edit starts, in a {@see KeptHeaderFile}
 * that goes once the edited file is on its disk too. {@see StoppedMkvEditsDuty} finds one that was left and has
 * {@see settle()} put the file back, which the next edit of the same file does as well.
 *
 * An edit is never refused here. A file whose header does not read is edited too, and when that
 * edit fails and changed the file, the failure says that nothing could be put back. Where the data
 * root has no room for the bytes, the edit runs without that file, and only a loss of power or a kill is then not covered.
 */
class MatroskaHeaderKeeper
{
    /** How often the bytes are put back before the file is called damaged. */
    private const int ATTEMPTS = 3;

    private const int PAUSE_MICROSECONDS = 100000;

    /**
     * How long a file that cannot be read is tried again, each time before the bytes are put back. All
     * of these waits together take half of the time a stop gives an edit,
     * {@see SettingsRegistry::TASK_TERMINATE_IN_PLACE_EDIT_GRACE_MICROS}, so the rest is left for writing.
     */
    private const float UNREADABLE_SECONDS = 10.0;

    /** @var Closure(int): mixed */
    private readonly Closure $pause;

    /** @param (Closure(int): mixed)|null $pause Stands in for the wait before another try, and is given its microseconds. */
    public function __construct(
        private readonly FileTransfer $fileTransfer,
        private readonly LoggerInterface $logger,
        private readonly ResultHandler $resultHandler,
        private readonly MonotonicClock $clock,
        private readonly KeptHeaderFiles $files,
        ?Closure $pause = null,
    ) {
        $this->pause = $pause ?? usleep(...);
    }

    /**
     * Runs `$edit` on the file at `$path`, and puts the file back as it was when the edit fails, when
     * it is stopped, and when it reports success and the file lists fewer tracks than before. A stop
     * of the run waits until that is done.
     *
     * The failure of an edit that left the file changed has the reason {@see HeaderLoss} and no cause,
     * so nothing reads it as a file that a stop left as it was.
     *
     * @param Closure(): Result<null> $edit
     * @param list<int> $writes The IDs of the parts `$edit` writes, so what another program changes after a stop is known.
     * @return Result<null>
     */
    public function edit(string $path, Closure $edit, array $writes = [MatroskaSegment::ID_INFO, MatroskaSegment::ID_TRACKS, MatroskaSegment::ID_TAGS]): Result
    {
        return StopHold::during(function () use ($path, $edit, $writes): Result {
            [$file, $owed] = $this->fileFor($path);
            $before = FreshFileStat::of($path);
            $kept = $this->keep($path, $file, $writes);
            // Reading a large header over a slow share takes time, and a stop that came meanwhile is followed
            // before the file is touched.
            $isOnItsDisk = true;
            $edited = StopHold::stopAsked()
                ? Result::commandFailure('The run was stopped before the edit')->withCategory(LogCategory::forClass(self::class))
                : InPlaceEdit::during(function () use ($path, $edit, $before, $kept, $file, $owed, &$isOnItsDisk): Result {
                    $edited = $this->guarded($path, $edit, $before, $kept, $file, $owed);
                    if ($edited->isSuccess()) {
                        // mkvpropedit leaves its writes to the system, which a loss of power now would still lose.
                        $isOnItsDisk = $this->fileTransfer->syncToDisk($path);
                    }

                    return $edited;
                });
            // A file that is still damaged is put back once it can be read and written again, one that its disk
            // refused is looked at then, and what a full disk left at the end of one that was put back is cut off
            // once the disk has room.
            ($kept !== null && ($edited->getFailureReason() === HeaderLoss::NotPutBack || !$isOnItsDisk)) || $file?->owes() === true ? $file?->leave() : $file?->delete();

            return $edited;
        });
    }

    /**
     * Puts the video whose header `$file` holds back as it was, where the process that edited it ended in the
     * middle of the edit. It is put back only when it is still the file the bytes were read from and
     * {@see MatroskaEditCheck} says that the edit did not finish, so an edit that had finished stays, and so does what
     * a person or another program changed in the file since.
     *
     * A file that holds the bytes a full disk did not cut off has them cut off, as {@see cutOff()} says.
     *
     * `$file` is deleted unless the answer is {@see StoppedMkvEdit::Later}, after which the caller lets go of it.
     *
     * @param string|null $at Where the video is now, or null for where it was edited.
     */
    public function settle(KeptHeaderFile $file, ?string $at = null): StoppedMkvEdit
    {
        $owed = $file->owed();
        if ($owed !== null) {
            return $this->cutOff($file, $at === null ? $owed : new OwedMkvTail($at, $owed->cutAt, $owed->modifiedAt, $owed->tail, $owed->content));
        }
        $read = $file->kept();
        if ($read === null) {
            $file->delete();

            return StoppedMkvEdit::NothingOwed;
        }
        [$path, $kept] = $read;
        $path = $at ?? $path;
        $isTheFile = self::holdsTheContent($path, $kept);
        if ($isTheFile === null) {
            return StoppedMkvEdit::Later;
        }
        $trace = $isTheFile ? MatroskaEditCheck::of($path, $kept->layout, $kept->writes) : MatroskaEditTrace::Whole;
        if ($trace === MatroskaEditTrace::TornAndChangedSince) {
            $file->delete();
            $this->logger->warning('An edit of ' . LogText::path($path) . ' was stopped before it had finished, and another program changed the file since, so Tabularr put nothing back into it. The file may not play any more. Restore it from a backup, or get it again.', LogCategory::forClass(self::class));

            return StoppedMkvEdit::NothingOwed;
        }
        $isTorn = $trace === MatroskaEditTrace::Torn || ($trace === MatroskaEditTrace::TagsGone && self::wasWrittenByTheEdit($file, $path));
        if (!$isTorn) {
            $file->delete();

            return StoppedMkvEdit::NothingOwed;
        }
        $file->touch();
        $putBack = $this->fileTransfer->putBackPieces($path, $kept->pieces(...), $kept->layout->fileBytes, $kept->modifiedAt, !self::isStillWritten($path, $kept))
            ->withLogLevel(LogLevel::Debug)->log($this->resultHandler, __METHOD__);
        if ($putBack->isFailure()) {
            return StoppedMkvEdit::Later;
        }
        $file->delete();
        // A warning is one line on the Events page.
        $this->logger->warning('An edit of ' . LogText::path($path) . ' was stopped before it had finished, so the file was put back as it was before the edit. Run the task again to make the edit.', LogCategory::forClass(self::class));

        return StoppedMkvEdit::PutBack;
    }

    /**
     * Whether the last write into the video came at the time of its edit, which wrote within seconds of `$file`. A
     * share whose clock is wrong says no, so what may be another program's work is left alone.
     */
    private static function wasWrittenByTheEdit(KeptHeaderFile $file, string $path): bool
    {
        $written = FreshFileStat::of($path)['mtime'] ?? null;

        return $written !== null && abs($written - $file->writtenAt()) <= SettingsRegistry::STOPPED_MKV_EDIT_WRITE_SECONDS;
    }

    /**
     * Cuts the bytes a failed edit left at the end of a video off, once its disk has room. Nothing was wrong with the
     * video, so only the log for a developer says so.
     *
     * Only the file they were left in is cut: one of the same size and date, with the same picture and sound, whose
     * end holds those bytes and no other. Any other file is no longer that one, so nothing is owed to it.
     */
    private function cutOff(KeptHeaderFile $file, OwedMkvTail $owed): StoppedMkvEdit
    {
        $isTheFile = self::endsWith($owed);
        if ($isTheFile === null) {
            return StoppedMkvEdit::Later;
        }
        if ($isTheFile) {
            $pieces = static function () use ($owed): Generator {
                foreach ($owed->content as $place => $bytes) {
                    yield [$place, $bytes];
                }
            };
            $cut = $this->fileTransfer->putBackPieces($owed->video, $pieces, $owed->cutAt, $owed->modifiedAt)->withLogLevel(LogLevel::Debug)->log($this->resultHandler, __METHOD__);
            if ($cut->isFailure() || $cut->getValue() !== 0) {
                return StoppedMkvEdit::Later;
            }
            $this->logger->debug('Cut ' . CountFormatter::withNoun(strlen($owed->tail), 'byte', 'bytes') . ' that a failed edit had left off the end of ' . LogText::path($owed->video) . '.', LogCategory::forClass(self::class));
        }
        $file->delete();

        return $isTheFile ? StoppedMkvEdit::PutBack : StoppedMkvEdit::NothingOwed;
    }

    /** Whether the video is the one the bytes were left in and ends with them alone, or null when it cannot be read. */
    private static function endsWith(OwedMkvTail $owed): ?bool
    {
        $stat = FreshFileStat::of($owed->video);
        if ($stat !== null && ($stat['size'] !== $owed->size() || $stat['mtime'] !== $owed->modifiedAt)) {
            return false;
        }
        $handle = $stat === null ? false : @fopen(WindowsLongPath::forPhp($owed->video), 'rb');
        if ($handle === false) {
            return null;
        }
        $same = true;
        foreach ($owed->content + [$owed->cutAt => $owed->tail] as $place => $bytes) {
            $read = fseek($handle, $place) === 0 ? @stream_get_contents($handle, strlen($bytes)) : false;
            $same = $read === false ? null : ($same === null ? null : $same && $read === $bytes);
        }
        fclose($handle);

        return $same;
    }

    /**
     * Has the file under the data root name what stands after the earlier end of a video that was put back, so that the
     * background runner cuts it off, and says whether it does. Bytes an edit before this one left there are owed with them.
     */
    private function owe(string $path, KeptMatroskaHeader $kept, ?KeptHeaderFile $file, ?OwedMkvTail $earlier): bool
    {
        $cutAt = $earlier !== null && $earlier->size() === $kept->layout->fileBytes ? $earlier->cutAt : $kept->layout->fileBytes;
        $stat = FreshFileStat::of($path);
        $length = $stat === null ? 0 : $stat['size'] - $cutAt;
        $handle = $file === null || $stat === null || $length < 1 || $length > OwedMkvTail::MOST_BYTES ? false : @fopen(WindowsLongPath::forPhp($path), 'rb');
        if ($file === null || $stat === null || $handle === false) {
            return false;
        }
        $tail = fseek($handle, $cutAt) === 0 ? @stream_get_contents($handle) : false;
        fclose($handle);
        // What an earlier edit left can stand among the places the file is known by, and it goes too.
        $content = [];
        foreach ($kept->content as $place => $bytes) {
            if ($place < $cutAt) {
                $content[$place] = substr($bytes, 0, $cutAt - $place);
            }
        }

        return $tail !== false && strlen($tail) === $length && ($earlier === null || str_starts_with($tail, $earlier->tail))
            && $file->owe(new OwedMkvTail($path, max(0, $cutAt), $stat['mtime'], $tail, $content));
    }

    /**
     * The file that keeps the header of the video at `$path` during its edit, or null where there is none.
     * One that an earlier edit of the video left is settled first, and stays as it is while it cannot be. Bytes a full
     * disk still does not cut off come back beside the file, because this edit takes the place of what names them.
     *
     * @return array{KeptHeaderFile|null, OwedMkvTail|null}
     */
    private function fileFor(string $path): array
    {
        $this->settleOneOfAnotherName($path);
        $file = $this->files->of($path);
        $owed = $file?->owed();
        if ($file === null || ($owed === null && $file->kept() === null)) {
            return [$file, null];
        }
        // Bytes that are owed were left by an edit that had ended, so no tool writes any more.
        if ($owed === null) {
            $this->waitForItsTool($file, $path);
        }
        $stops = StopHold::stopAsked();
        if (!$stops && $this->settle($file) !== StoppedMkvEdit::Later) {
            return [$this->files->of($path), null];
        }
        if (!$stops && $owed !== null) {
            return [$file, $owed];
        }
        $file->leave();

        return [null, null];
    }

    /**
     * Settles what an edit left of this video under the name it had then. Nearly always no such file is there, so it
     * costs the listing of an empty folder.
     */
    private function settleOneOfAnotherName(string $path): void
    {
        foreach ($this->files->all() as $left) {
            $file = $this->files->isOf($left, $path) ? null : KeptHeaderFile::open($left, false);
            [$video, $kept] = $file?->kept() ?? [null, null];
            if ($file !== null && $video !== null && $kept !== null && !is_file(WindowsLongPath::forPhp($video)) && self::holdsTheContent($path, $kept) === true) {
                $this->waitForItsTool($file, $path);
                if (!StopHold::stopAsked()) {
                    $this->settle($file, $path);
                }
            }
            $file?->leave();
        }
    }

    /**
     * Waits until the mkvpropedit of a worker that was killed can no longer write into the video, because it
     * outlives that worker. A stop of the run ends the wait.
     */
    private function waitForItsTool(KeptHeaderFile $file, string $path): void
    {
        $giveUpAt = $this->clock->now() + SettingsRegistry::STOPPED_MKV_EDIT_QUIET_SECONDS;
        do {
            $written = max($file->writtenAt(), FreshFileStat::of($path)['mtime'] ?? 0);
            if (StopHold::stopAsked() || time() - $written >= SettingsRegistry::STOPPED_MKV_EDIT_QUIET_SECONDS) {
                return;
            }
            ($this->pause)(self::PAUSE_MICROSECONDS);
        } while ($this->clock->now() < $giveUpAt);
    }

    /**
     * @param Closure(): Result<null> $edit
     * @param array{size: int, mtime: int}|null $before
     * @param OwedMkvTail|null $owed What an edit before this one left at the end of the file.
     * @return Result<null>
     */
    private function guarded(string $path, Closure $edit, ?array $before, ?KeptMatroskaHeader $kept, ?KeptHeaderFile $file, ?OwedMkvTail $owed): Result
    {
        $edited = $edit();
        if ($edited->isSuccess() && !self::lostTracks($path, $kept)) {
            return $edited;
        }
        $failure = $edited->isSuccess()
            ? Result::commandFailure('mkvpropedit left the file without some of its tracks')->withCategory(LogCategory::forClass(self::class))
            : $edited;
        // Written into another file, the header of this one would damage it.
        $isTheFile = $kept === null ? true : $this->isStillTheFile($path, $kept);
        if ($isTheFile === false) {
            return self::replaced($failure);
        }
        // A file that never opened was not edited, and one with its old size and date was not changed.
        $untouched = $before === null || FreshFileStat::matches($path, $before['size'], $before['mtime']);
        $putBack = match (true) {
            $kept === null      => Result::successWithInt(0),
            $isTheFile === null => $this->notReadAgain($path),
            default             => $this->putBack($path, $kept),
        };
        if ($putBack === null) {
            return self::replaced($failure);
        }
        if ($putBack->isFailure()) {
            return self::loss($failure, 'The edit failed and left this file damaged, because what it held before could not be put back: ' . LogText::path($path) . "\n" . $putBack->getMessage()
                . ($kept?->isOnTheDisk() === true ? "\nTabularr puts it back once the file can be read and written again." : ''));
        }
        if ($untouched) {
            if ($kept !== null && $owed !== null) {
                $this->owe($path, $kept, $file, $owed);
            }

            return $failure;
        }
        if ($kept === null || !$kept->layout->whole) {
            return self::loss($failure, 'The edit failed, and this file may be damaged, because Tabularr could not read all of its header before the edit: ' . LogText::path($path));
        }

        $this->logger->info('The edit of ' . LogText::path($path) . ' failed, and the file was put back as it was before it.', LogCategory::forClass(self::class));

        $after = $putBack->getValue() ?? 0;
        $isStillWritten = $after > 0 && self::isStillWritten($path, $kept);
        $isOwed = !$isStillWritten && ($after > 0 || $owed !== null) && $this->owe($path, $kept, $file, $owed);

        // It comes before what the tool said, whose last words are that the file has been modified.
        return Result::commandFailure('The edit failed, and the file was put back as it was before it' . match (true) {
            $after === 0     => '.',
            $isStillWritten  => ', while another program went on writing at its end.',
            default          => ', except for ' . CountFormatter::withNoun($after, 'byte', 'bytes') . ' that the edit added at its end' . ($isOwed ? ', which Tabularr cuts off once the disk has room.' : ' and that could not be cut off.'),
        }, $failure->getLogLevel())
            ->withCause($failure)
            ->withCategory(LogCategory::forClass(self::class));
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
    private static function replaced(Result $failure): Result
    {
        return Result::commandFailure('The edit failed, and another program replaced or changed the file meanwhile, so Tabularr put nothing back into it.', $failure->getLogLevel())
            ->withCause($failure)
            ->withCategory(LogCategory::forClass(self::class));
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

    /**
     * What an edit can change in the file, written to `$file` as well, or null when its header does not read.
     *
     * @param list<int> $writes
     */
    private function keep(string $path, ?KeptHeaderFile $file, array $writes): ?KeptMatroskaHeader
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
        $content = self::contentAt($handle, $layout);
        // Without a cluster there is nothing to know the file by, and one that changed since its layout
        // was read is written by another program now.
        if ($content === null || $content === [] || (fstat($handle)['size'] ?? -1) !== $layout->fileBytes) {
            fclose($handle);

            return null;
        }
        $file?->begin($path, $layout, $stat['mtime'], $content, $writes);
        $kept = new KeptMatroskaHeader($layout, $stat['mtime'], $content, $writes, $file);
        $whole = true;
        foreach ($layout->spans as $span) {
            for ($at = $span['start']; $whole && !StopHold::stopAsked() && $at < $span['end']; $at += KeptMatroskaHeader::CHUNK_BYTES) {
                $length = min(KeptMatroskaHeader::CHUNK_BYTES, $span['end'] - $at);
                $bytes = fseek($handle, $at) === 0 ? @stream_get_contents($handle, $length) : false;
                $whole = $bytes !== false && strlen($bytes) === $length && $kept->add($at, $bytes);
            }
        }
        fclose($handle);
        if ($whole && ($file === null || !$file->finish())) {
            $this->logger->debug('The header of ' . LogText::path($path) . ' could not be written under the data root before its edit.', LogCategory::forClass(self::class));
        }
        if (!$whole) {
            $this->logger->debug('The header of ' . LogText::path($path) . ' could not be kept before its edit.', LogCategory::forClass(self::class));
        }

        return $whole ? $kept : null;
    }

    /**
     * What the open file holds at the places by which it is known, or null when they do not read.
     *
     * @param resource $handle
     * @return array<int, string>|null
     */
    private static function contentAt($handle, MatroskaLayout $layout): ?array
    {
        $content = [];
        foreach ($layout->contentPlaces() as ['offset' => $offset, 'length' => $length]) {
            $bytes = fseek($handle, $offset) === 0 ? @stream_get_contents($handle, $length) : false;
            if ($bytes === false || strlen($bytes) !== $length) {
                return null;
            }
            $content[$offset] = $bytes;
        }

        return $content;
    }

    /**
     * Whether the file at `$path` is still the one that was read before the edit. mkvpropedit never
     * changes the picture and sound, so other bytes there are those of a file another program put in its
     * place or wrote over it.
     *
     * A file that cannot be read is tried again for {@see UNREADABLE_SECONDS}, and the answer is null
     * when it still cannot be read then.
     */
    private function isStillTheFile(string $path, KeptMatroskaHeader $kept): ?bool
    {
        $giveUpAt = $this->clock->now() + self::UNREADABLE_SECONDS;
        while (($isTheFile = self::holdsTheContent($path, $kept)) === null && $this->clock->now() < $giveUpAt) {
            ($this->pause)(self::PAUSE_MICROSECONDS);
        }

        return $isTheFile;
    }

    /** Whether the file holds the picture and sound that were read before the edit, or null when it cannot be read. */
    private static function holdsTheContent(string $path, KeptMatroskaHeader $kept): ?bool
    {
        $handle = @fopen(WindowsLongPath::forPhp($path), 'rb');
        if ($handle === false) {
            return null;
        }
        $content = self::contentAt($handle, $kept->layout);
        $size = fstat($handle)['size'] ?? null;
        fclose($handle);
        if ($content !== null) {
            return $content === $kept->content;
        }
        // A file that ends before that picture and sound was cut or replaced, while a longer one gave no bytes.
        $last = array_key_last($kept->content);
        $end = $last === null ? 0 : $last + strlen($kept->content[$last]);

        return $size !== null && $size < $end ? false : null;
    }

    /** Whether another program added picture and sound at the end of the file since it was read. */
    private static function isStillWritten(string $path, KeptMatroskaHeader $kept): bool
    {
        $handle = $kept->layout->mayGrow ? @fopen(WindowsLongPath::forPhp($path), 'rb') : false;
        if ($handle === false) {
            return false;
        }
        $grew = (fstat($handle)['size'] ?? 0) > $kept->layout->fileBytes;
        $isWritten = $grew && !MatroskaLayout::isAddedByAnEdit($handle, $kept->layout->fileBytes);
        fclose($handle);

        return $isWritten;
    }

    /**
     * @return Result<int>|null How many bytes that the edit added stay at the file's end, or null when
     *         another program replaced the file between two attempts.
     */
    private function putBack(string $path, KeptMatroskaHeader $kept): ?Result
    {
        $attempt = 1;
        do {
            // What stands after the file's earlier end is the edit's, unless another program still writes the file.
            $result = $this->fileTransfer->putBackPieces($path, $kept->pieces(...), $kept->layout->fileBytes, $kept->modifiedAt, !self::isStillWritten($path, $kept));
            if ($result->isSuccess()) {
                return $result;
            }
            ($this->pause)(self::PAUSE_MICROSECONDS);
            $isTheFile = $attempt++ < self::ATTEMPTS ? $this->isStillTheFile($path, $kept) : null;
        } while ($isTheFile === true);

        return $isTheFile === false ? null : $result->log($this->resultHandler, __METHOD__);
    }

    /** @return Result<never> */
    private function notReadAgain(string $path): Result
    {
        return Result::fileSystemFailure("The file could not be read again\n" . LogText::path($path))
            ->withCategory(LogCategory::forClass(self::class))
            ->log($this->resultHandler, __METHOD__);
    }

    /** Whether the file lists fewer tracks than before. A file that no longer reads is not judged. */
    private static function lostTracks(string $path, ?KeptMatroskaHeader $kept): bool
    {
        $now = $kept === null ? null : MatroskaLayout::read($path);

        return $kept !== null && $now !== null && $now->tracks < $kept->layout->tracks;
    }
}
