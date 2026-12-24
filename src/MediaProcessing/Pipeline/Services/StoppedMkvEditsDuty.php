<?php

declare(strict_types=1);

namespace App\MediaProcessing\Pipeline\Services;

use App\Config\SettingsRegistry;
use App\Core\Background\BackgroundDuty;
use App\Core\Files\FreshFileStat;
use App\Core\Files\UnreachableRootGuard;
use App\Core\Files\WritePolicy;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\Result;
use App\Core\Utils\MonotonicClock;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Library\Files\LiveFileFinder;
use App\MediaProcessing\Pipeline\Models\StoppedMkvEdit;
use Override;

/**
 * Puts back an MKV whose edit was ended in the middle by a power cut, or by the system killing the worker.
 *
 * Such an edit leaves its {@see KeptHeaderFile} behind. The first look is at the start of the background
 * runner, and a look a minute after finds the worker that was killed while the runner ran. A look reads one
 * folder on the data root's own disk, which is empty nearly always.
 *
 * A worker that is killed leaves the mkvpropedit it started running, which could write into the video after it was
 * put back. So a video waits until neither it nor its kept header was written for
 * {@see SettingsRegistry::STOPPED_MKV_EDIT_QUIET_SECONDS}.
 *
 * Sonarr or a person can rename the video before that, and Tabularr can move it to the trash. So a video that is
 * no longer where it was edited is looked for where the library has it now, see {@see LiveFileFinder::placeOf()}.
 *
 * A file is left behind too by a failed edit on a full disk that refused to cut off the last bytes the edit had written, as btrfs
 * does. They are cut off the same way once the disk has room, and the Events page says nothing of it, because
 * nothing was wrong with the video.
 *
 * The video is asked about through {@see UnreachableRootGuard} first, because a read of a share that
 * does not answer would hold the runner. A video that is not there, as while its share is not mounted
 * yet, or that a library set to read only keeps from being written, is tried again later, and
 * is forgotten once it was not there for {@see SettingsRegistry::STOPPED_MKV_EDIT_FORGET_SECONDS}. A pass
 * settles one file, because putting back large attachments over a slow share takes seconds.
 */
final class StoppedMkvEditsDuty implements BackgroundDuty
{
    private ?float $lastLook = null;

    /** @var list<string> The files this look has still to settle. */
    private array $left = [];

    /** @var array<string, array{at: float, wait: int}> When each file that could not be settled is tried again, and after how long. */
    private array $again = [];

    public function __construct(
        private readonly KeptHeaderFiles $files,
        private readonly MatroskaHeaderKeeper $keeper,
        private readonly UnreachableRootGuard $guard,
        private readonly WritePolicy $writePolicy,
        private readonly MonotonicClock $clock,
        private readonly LoggerInterface $logger,
        private readonly LiveFileFinder $finder,
        private readonly ResultHandler $resultHandler,
    ) {}

    #[Override]
    public function name(): string
    {
        return 'stopped-mkv-edits';
    }

    #[Override]
    public function secondsUntilNextTick(): int
    {
        return $this->left !== [] || $this->lastLook === null ? 0
            : max(0, (int) ceil(SettingsRegistry::STOPPED_MKV_EDIT_LOOK_SECONDS - ($this->clock->now() - $this->lastLook)));
    }

    /** @return Result<null> */
    #[Override]
    public function tick(): Result
    {
        if ($this->secondsUntilNextTick() > 0) {
            return Result::noOp();
        }
        if ($this->left === []) {
            $this->lastLook = $this->clock->now();
            $found = $this->files->all();
            $this->again = array_intersect_key($this->again, array_flip($found));
            $this->left = array_values(array_filter($found, fn(string $path): bool => ($this->again[$path]['at'] ?? 0.0) <= $this->clock->now()));
        }
        $path = array_shift($this->left);
        $file = $path === null ? null : KeptHeaderFile::open($path, false);
        if ($path === null || $file === null) {
            return Result::noOp();
        }
        $settled = $this->settled($file);
        if ($settled !== StoppedMkvEdit::Later) {
            unset($this->again[$path]);

            return $settled === StoppedMkvEdit::PutBack ? Result::success() : Result::noOp();
        }
        $file->leave();
        $wait = min(SettingsRegistry::STOPPED_MKV_EDIT_MOST_RETRY_SECONDS, 2 * ($this->again[$path]['wait'] ?? intdiv(SettingsRegistry::STOPPED_MKV_EDIT_LOOK_SECONDS, 2)));
        $this->again[$path] = ['at' => $this->clock->now() + $wait, 'wait' => $wait];

        return Result::noOp();
    }

    private function settled(KeptHeaderFile $file): StoppedMkvEdit
    {
        $video = $file->owed()->video ?? $file->kept()[0] ?? null;
        if ($video === null) {
            return $this->keeper->settle($file);
        }
        $isThere = $this->guard->fileExists($video);
        if ($isThere === false) {
            $place = $this->finder->placeOf(PathNormalizer::normalize($video))->log($this->resultHandler, __METHOD__);
            if ($place->isSuccess() && $place->getValue() !== '') {
                $video = $place->getValue();
                $isThere = $this->guard->fileExists($video);
            }
        }
        if ($isThere === false && $file->writtenAt() < time() - SettingsRegistry::STOPPED_MKV_EDIT_FORGET_SECONDS) {
            $this->logger->info('The edit of ' . LogText::path($video) . ' was stopped, and the file has not been there since, so nothing is put back into it.', LogCategory::forClass(self::class));
            $file->delete();

            return StoppedMkvEdit::NothingOwed;
        }

        return $isThere !== true || $this->mayStillBeWritten($file, $video) || $this->writePolicy->verdictFor($video)->isRefused() ? StoppedMkvEdit::Later : $this->keeper->settle($file, $video);
    }

    /**
     * Whether the tool of a worker that was killed can still write into the video. The date of a video on a share is
     * the share's own, whose clock can be ahead for good, so after the longest wait it holds nothing back any more.
     */
    private function mayStillBeWritten(KeptHeaderFile $file, string $video): bool
    {
        $age = time() - $file->writtenAt();
        $written = FreshFileStat::of($video)['mtime'] ?? 0;

        return $age < SettingsRegistry::STOPPED_MKV_EDIT_QUIET_SECONDS
            || ($age < SettingsRegistry::STOPPED_MKV_EDIT_MOST_RETRY_SECONDS && time() - $written < SettingsRegistry::STOPPED_MKV_EDIT_QUIET_SECONDS);
    }

    /** Nothing is held between passes, and a file that was not settled stays for the next runner. */
    #[Override]
    public function shutdown(): void {}
}
