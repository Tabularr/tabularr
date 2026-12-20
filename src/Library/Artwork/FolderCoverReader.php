<?php

declare(strict_types=1);

namespace App\Library\Artwork;

use App\Config\SettingsRegistry;
use App\Core\Files\DiskOps;
use App\Core\Files\UnreachableRootGuard;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Process\CommandRunner;
use App\Core\Process\ExternalTool;
use App\Core\Process\ToolAvailability;
use App\Core\Process\ToolPathResolver;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\MonotonicClock;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\SystemMonotonicClock;
use App\ImageCache\ArtworkFetchDiagnostics;
use App\ImageCache\CoverImage;

/**
 * Reads an album's own cover art, which {@see ArtworkSourceRepository::folderCoversOf()} found in
 * what the library holds: the image file in the album folder, or the picture embedded in a music
 * file, which ffmpeg copies out without converting it. See docs/METADATA_PROVIDERS.md "Provider
 * artwork and credits".
 *
 * Only the artwork route and Write Artwork Files ask it, and the route keeps what it reads in the
 * artwork cache, so a page load never opens the file. Nothing is written into the album folder.
 *
 * The album folder may be on a share that does not answer, so every question about the file goes
 * through {@see UnreachableRootGuard}, which asks a share from a child for a few seconds at most,
 * and ffmpeg runs only on a file the share has just answered for, within
 * {@see SettingsRegistry::ALBUM_COVER_READ_TIMEOUT_SECONDS}. A folder that gives no answer in time
 * is recorded in the diagnostics as a source that did not answer, so the cover is asked about again
 * an hour later and a cover read before goes on being shown meanwhile.
 */
class FolderCoverReader
{
    /**
     * The words ffmpeg writes when a music file holds no picture to copy, as an MP3 whose tag records
     * a cover with no picture data does.
     */
    private const array NO_PICTURE_SIGNS = ['matches no streams', 'does not contain any stream'];

    /**
     * The files and tools this process has warned about, so a cover that cannot be read is one
     * warning for the life of the process rather than one each time the cover is asked about again.
     *
     * @var array<string, true>
     */
    private static array $warned = [];

    /**
     * Until when, on the monotonic clock, this process does not start ffmpeg, after a start failed,
     * as it does when ffmpeg was taken away after Tabularr found it. The command runner warns about
     * every start that fails, which would be a warning for each album a page asks about.
     */
    private ?float $ffmpegDownUntil = null;

    public function __construct(
        private readonly CommandRunner $runner,
        private readonly ToolPathResolver $toolPaths,
        private readonly ResultHandler $resultHandler,
        private readonly LoggerInterface $logger,
        private readonly UnreachableRootGuard $rootGuard,
        private readonly ToolAvailability $tools,
        private readonly MonotonicClock $clock = new SystemMonotonicClock(),
    ) {}

    /**
     * The cover's picture, or null when the file is too large or holds no raster image, or when its
     * folder did not answer, which the diagnostics record. They also name an embedded cover that was
     * there and could not be read, for a report.
     *
     * @param array{path: string, embedded: bool, stamp: string} $cover
     */
    public function read(array $cover, ?ArtworkFetchDiagnostics $diagnostics = null): ?CoverImage
    {
        $bytes = $cover['embedded'] ? $this->embedded($cover['path'], $diagnostics) : $this->imageFile($cover['path'], $diagnostics);
        $image = $bytes === null ? null : CoverImage::fromFetchedBytes($bytes);
        if ($image === null && $bytes !== null && $cover['embedded'] && $diagnostics !== null) {
            $diagnostics->unreadable[] = 'The cover embedded in ' . basename($cover['path']) . ' was not read, because it is not a JPEG, PNG, GIF, WebP, or AVIF image';
        }
        if ($image === null) {
            $this->logger->debug('No cover art could be read from ' . LogText::path($cover['path']), LogCategory::forClass(self::class));
        }

        return $image;
    }

    /**
     * The bytes of an image file in the album folder, read through the guard with its size, or null
     * for one that is too large, or whose folder did not answer.
     */
    private function imageFile(string $path, ?ArtworkFetchDiagnostics $diagnostics): ?string
    {
        $answers = $this->rootGuard->ask([[DiskOps::STAT, $path], [DiskOps::READ, $path, SettingsRegistry::MEDIA_ARTWORK_FETCH_MAX_BYTES + 1]]);
        $stat = UnreachableRootGuard::statAnswer($answers, 0);
        $bytes = $answers[1] ?? null;
        if (!is_array($stat) || $stat['type'] !== 'file' || !is_string($bytes)) {
            $diagnostics?->recordUnanswered(self::unread($path, $stat));

            return null;
        }

        return $bytes === '' || strlen($bytes) > SettingsRegistry::MEDIA_ARTWORK_FETCH_MAX_BYTES ? null : $bytes;
    }

    /**
     * The picture embedded in a music file, which is its first video stream, copied out as it is
     * stored. A file whose MediaInfo records a cover that holds no picture, as some MP3 files' tags
     * do, has no such stream, so ffmpeg refuses it and the album has no cover, which is no fault and
     * is logged at debug, because a warning would become an Events row for every such album. A file
     * ffmpeg cannot read, and an ffmpeg that is not installed, are warned about once in the process,
     * and a missing ffmpeg is not run, because the command runner warns about each run it refuses.
     */
    private function embedded(string $path, ?ArtworkFetchDiagnostics $diagnostics): ?string
    {
        $stat = $this->rootGuard->stat($path);
        if (!is_array($stat) || $stat['type'] !== 'file') {
            $diagnostics?->recordUnanswered(self::unread($path, $stat));

            return null;
        }
        if (!$this->tools->isAvailable(ExternalTool::Ffmpeg)) {
            // The command runner warns each time it refuses a missing program, which would be a
            // warning for every album a page asks about, so ffmpeg is not run until it is there.
            $message = $this->tools->unavailableMessage(ExternalTool::Ffmpeg);
            self::firstWarning(ExternalTool::Ffmpeg->value)
                ? $this->logger->warning($message, LogCategory::forClass(self::class))
                : $this->logger->debug($message, LogCategory::forClass(self::class));
            $diagnostics?->recordUnanswered('FFmpeg could not run, so the cover embedded in ' . basename($path) . ' was not read');

            return null;
        }
        if ($this->ffmpegDownUntil !== null && $this->clock->now() < $this->ffmpegDownUntil) {
            $diagnostics?->recordUnanswered('FFmpeg could not run, so the cover embedded in ' . basename($path) . ' was not read');

            return null;
        }
        $command = $this->toolPaths->commandLine(ExternalTool::Ffmpeg)
            ->with('-nostdin', '-v', 'error')
            ->with('-i', WindowsLongPath::forToolArgument($path))
            ->with('-map', '0:v:0', '-an', '-c:v', 'copy', '-frames:v', '1', '-f', 'image2pipe', 'pipe:1');
        $startedAt = $this->clock->now();
        $run = $this->runner->run(
            $command,
            logDebug: false,
            timeoutSeconds: SettingsRegistry::ALBUM_COVER_READ_TIMEOUT_SECONDS,
            maxOutputBytes: SettingsRegistry::MEDIA_ARTWORK_FETCH_MAX_BYTES,
        );
        // The picture itself goes to stdout, and the warning below quotes this text.
        $said = $this->runner->stderr();
        $timedOut = $this->runner->timedOut();
        $ran = $this->runner->programRan();
        $tooLarge = $this->runner->outputLimitReached();
        $bytes = $run->isSuccess() ? $this->runner->stdout() : '';
        $this->runner->clearOutput();
        if ($timedOut) {
            // The share answered the stat and then held the read, so it is marked as silent and the
            // next requests skip it until it answers again.
            $this->rootGuard->recordSilentShare($path, $this->clock->now() - $startedAt);
            $diagnostics?->recordUnanswered(self::unread($path, null));
        }
        if (!$ran && !$timedOut && !$tooLarge) {
            // An ffmpeg that cannot run says nothing about the file, and the next ask may find it
            // installed. The command runner has warned about the start that failed.
            $diagnostics?->recordUnanswered('FFmpeg could not run, so the cover embedded in ' . basename($path) . ' was not read');
            $this->ffmpegDownUntil = $this->clock->now() + SettingsRegistry::MEDIA_ARTWORK_UNANSWERED_RETRY_SECONDS;
        }
        $run->withLogLevel(LogLevel::Debug)->log($this->resultHandler, __METHOD__);
        if ($tooLarge && $diagnostics !== null) {
            $diagnostics->unreadable[] = 'The cover embedded in ' . basename($path) . ' was not read, because it is larger than ' . intdiv(SettingsRegistry::MEDIA_ARTWORK_FETCH_MAX_BYTES, 1_048_576) . ' MB';
        }
        if ($ran && !$timedOut && !$tooLarge && !$run->isSuccess() && !self::holdsNoPicture($said)) {
            if ($diagnostics !== null) {
                $diagnostics->unreadable[] = 'The cover embedded in ' . basename($path) . ' was not read, because FFmpeg could not read the file';
            }
            if (self::firstWarning($path)) {
                $this->logger->warning(
                    'The cover embedded in ' . LogText::path($path) . ' was not read, because ffmpeg could not read the file: ' . self::reason($said),
                    LogCategory::forClass(self::class),
                );
            }
        }

        return $run->isFailureOrNoOp() || $bytes === '' ? null : $bytes;
    }

    /**
     * Whether ffmpeg's output says the file holds no picture to copy. A damaged file ends with the
     * same words, after lines in which ffmpeg's decoder or demuxer names itself, as in
     * `[mp3float @ 0x55…] Header missing`, so a file with such a line is not taken for one with no
     * picture.
     */
    private static function holdsNoPicture(string $output): bool
    {
        if (preg_match('/^\s*\[[^\]]+ @ /m', $output) === 1) {
            return false;
        }
        foreach (self::NO_PICTURE_SIGNS as $sign) {
            if (str_contains($output, $sign)) {
                return true;
            }
        }

        return false;
    }

    /** ffmpeg's first complaint about the file, its decoder's or demuxer's when it gave one. */
    private static function reason(string $output): string
    {
        $lines = array_values(array_filter(array_map('trim', explode("\n", $output)), static fn(string $line): bool => $line !== ''));
        foreach ($lines as $line) {
            if (preg_match('/^\[[^\]]+ @ /', $line) === 1) {
                return $line;
            }
        }

        return $lines[0] ?? 'no reason given';
    }

    /** Whether this is the first warning of the process about a file or a tool, which it records. */
    private static function firstWarning(string $subject): bool
    {
        if (isset(self::$warned[$subject])) {
            return false;
        }
        self::$warned[$subject] = true;

        return true;
    }

    /**
     * The sentence a report shows for a cover whose file could not be read: its folder did not
     * answer, nothing was found at its path, or the file was there and gave no bytes.
     *
     * @param array{type: string, size: int, mtime: int}|false|null $stat The guard's answer about the file.
     */
    private static function unread(string $path, array|false|null $stat): string
    {
        $reason = match ($stat) {
            null    => 'The folder of ' . basename($path) . ' did not answer',
            false   => basename($path) . ' was not found',
            default => basename($path) . ' could not be opened',
        };

        return $reason . ', so the album cover was not read';
    }
}
