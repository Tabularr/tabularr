<?php

declare(strict_types=1);

namespace App\MediaProcessing\Pipeline\Services;

use App\Core\Files\FileExtension;
use App\Core\Logging\LogCategory;
use App\Core\Models\Result;
use App\Core\Models\WorkStops;
use App\Core\Process\UnreadInput;
use App\Core\Utils\Cast;
use App\Core\Utils\DurationFormatter;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Metadata\Providers\MkvMergeProvider;
use App\MediaProcessing\Pipeline\Processors\FfprobeClient;

/**
 * Finds that mkvmerge could not read all of its source.
 *
 * {@see UnreadInput} knows the lines a tool prints. mkvmerge prints none for a small unreadable
 * area of an MKV, which it skips, and none for an AVI, whose video ends there while the audio goes
 * on. It exits with 0 for both, so what the source states is compared with what was written.
 */
class UnreadSource
{
    /** mkvmerge counts the frames of what it writes, and no other container holds the count. */
    private const array MATROSKA_OUTPUTS = ['mkv', 'mka', 'mk3d', 'webm'];

    /** mkvmerge cuts these into frames again, PCM in another way from one version to the next. */
    private const array UNCOMPARED_CODECS = ['VC-1', 'Dirac', 'PCM'];

    /** A video may be this much shorter than the AVI states, whichever is longer. */
    private const float AVI_SECONDS = 1.0;

    private const float AVI_SHARE = 0.01;

    public function __construct(
        private readonly MkvMergeProvider $mkvMerge,
        private readonly FfprobeClient $ffprobe,
        private readonly ResultHandler $resultHandler,
    ) {}

    /**
     * The failure of a command that did not read its sources whole, or null. The output holds the
     * sources end to end when there is more than one.
     *
     * @param list<string> $sources
     * @return Result<never>|null
     */
    public function failure(string $toolOutput, array $sources, string $output): ?Result
    {
        $said = UnreadInput::failure($toolOutput);
        // mkvmerge names the damaged structure it reads past, and the loss is the source's own.
        if ($said !== null || str_contains($toolOutput, 'Resyncing')) {
            return $said;
        }
        if (!in_array(strtolower(FileExtension::of($output)), self::MATROSKA_OUTPUTS, true)) {
            return null;
        }

        $lost = $this->lost($sources, $output);
        if ($lost instanceof Result) {
            return Result::commandFailure('Could not check whether the source was read to its end')->withCause($lost)->withCategory(LogCategory::forClass(self::class));
        }

        return $lost === null
            ? null
            : Result::commandFailure("Part of the source could not be read\n" . $lost)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * What of the sources the output does not hold, or null when nothing is known to be missing. A
     * read a time limit ended leaves the output unchecked, so its failure is the answer.
     *
     * @param list<string> $sources
     * @return string|Result<never>|null
     */
    private function lost(array $sources, string $output): string|Result|null
    {
        $stated = [];
        foreach ($sources as $source) {
            $identified = $this->identified($source);
            if ($identified instanceof Result) {
                return $identified;
            }
            if (count($sources) === 1 && self::containerType($identified) === 'AVI') {
                return $this->aviCutShort($source, $output);
            }
            $frames = self::frames($identified);
            if ($frames === []) {
                return null;
            }
            $stated[] = $frames;
        }
        $expected = self::endToEnd($stated);
        $identified = $expected === null ? [] : $this->identified($output);
        if ($identified instanceof Result) {
            return $identified;
        }
        $written = self::frames($identified);
        $kinds = array_column($written, 'type');
        foreach ($written as $uid => $track) {
            $of = $expected[$uid]['frames'] ?? null;
            // Every track loses the same seconds, so the audio decides only where it is alone.
            $decides = $track['type'] === 'video' || !in_array('video', $kinds, true);
            if ($decides && $of !== null && $track['frames'] < $of) {
                return sprintf('The output has %s of the %s %s frames', number_format($track['frames']), number_format($of), $track['type']);
            }
        }

        return null;
    }

    /** @return array<array-key, mixed>|Result<never> What mkvmerge reads of the file, nothing when it cannot, or the failure of a read a time limit ended. */
    private function identified(string $path): array|Result
    {
        $read = $this->mkvMerge->readFresh($path)->log($this->resultHandler, __METHOD__);
        if ($read->isFailure() && WorkStops::in($read) !== null) {
            return $read;
        }

        return $read->isSuccess() ? $read->getValue() : [];
    }

    /** @param array<array-key, mixed> $identified */
    private static function containerType(array $identified): string
    {
        $container = $identified['container'] ?? null;

        return is_array($container) ? Cast::toString($container['type'] ?? null) : '';
    }

    /**
     * The frames of each video and audio track by the track's UID, as mkvmerge counted them when it
     * wrote the file. A count another program wrote, or that is older than the file, is left out.
     *
     * @param array<array-key, mixed> $identified
     * @return array<int|string, array{type: string, frames: int}>
     */
    private static function frames(array $identified): array
    {
        $container = is_array($identified['container'] ?? null) ? $identified['container'] : [];
        $file = is_array($container['properties'] ?? null) ? $container['properties'] : [];
        $app = Cast::toString($file['writing_application'] ?? null);
        if (!str_starts_with($app, 'mkvmerge v')) {
            return [];
        }
        $date = str_replace(['T', 'Z'], [' ', ''], Cast::toString($file['date_utc'] ?? null));
        $frames = [];
        foreach (is_array($identified['tracks'] ?? null) ? $identified['tracks'] : [] as $track) {
            $properties = is_array($track) && is_array($track['properties'] ?? null) ? $track['properties'] : [];
            $type = is_array($track) ? Cast::toString($track['type'] ?? null) : '';
            $count = Cast::toIntOrNull($properties['tag_number_of_frames'] ?? null);
            $uid = Cast::toString($properties['uid'] ?? null);
            if ($count === null || $count <= 0 || $uid === '' || !in_array($type, ['video', 'audio'], true)
                || in_array(Cast::toString($track['codec'] ?? null), self::UNCOMPARED_CODECS, true)
                || Cast::toString($properties['tag__statistics_writing_app'] ?? null) !== $app
                || Cast::toString($properties['tag__statistics_writing_date_utc'] ?? null) !== $date
            ) {
                continue;
            }
            $frames[$uid] = ['type' => $type, 'frames' => $count];
        }

        return $frames;
    }

    /**
     * The frames of each video track of a file mkvmerge wrote, in its own order, or none for a file
     * whose counts cannot be trusted.
     *
     * @param array<array-key, mixed> $identified
     * @return list<int>
     */
    public static function videoFrames(array $identified): array
    {
        return array_column(array_filter(self::frames($identified), static fn(array $track): bool => $track['type'] === 'video'), 'frames');
    }

    /**
     * The frames of files joined end to end, under the first file's track UIDs, or null for files
     * whose tracks do not line up.
     *
     * @param list<array<int|string, array{type: string, frames: int}>> $stated
     * @return array<int|string, array{type: string, frames: int}>|null
     */
    private static function endToEnd(array $stated): ?array
    {
        $sum = array_shift($stated) ?? [];
        foreach ($stated as $frames) {
            if (array_column($frames, 'type') !== array_column($sum, 'type')) {
                return null;
            }
            foreach (array_keys($sum) as $index => $uid) {
                $sum[$uid]['frames'] += array_values($frames)[$index]['frames'];
            }
        }

        return $sum;
    }

    /**
     * How much of an AVI's video is missing, or null. The header states the length.
     *
     * @return string|Result<never>|null
     */
    private function aviCutShort(string $source, string $output): string|Result|null
    {
        $probed = $this->ffprobe->container($source, true)->log($this->resultHandler, __METHOD__);
        if ($probed->isFailure()) {
            return WorkStops::in($probed) === null ? null : $probed;
        }
        $identified = $this->identified($output);
        if ($identified instanceof Result) {
            return $identified;
        }
        $stated = array_values(array_filter($probed->getValue()['streams'], static fn(array $stream): bool => Cast::toString($stream['codec_type'] ?? null) === 'video'));
        $written = [];
        foreach (Cast::toList($identified['tracks'] ?? null) as $track) {
            if (is_array($track) && ($track['type'] ?? null) === 'video') {
                $written[] = is_array($track['properties'] ?? null) ? $track['properties'] : [];
            }
        }
        if (count($stated) !== 1 || count($written) !== 1) {
            return null;
        }
        $length = Cast::toFloat($stated[0]['duration'] ?? null);
        $kept = preg_match('/^(\d+):(\d+):(\d+(?:\.\d+)?)$/', Cast::toString($written[0]['tag_duration'] ?? null), $parts) === 1
            ? (int) $parts[1] * 3600 + (int) $parts[2] * 60 + (float) $parts[3]
            : null;

        return $kept === null || $length - $kept <= max(self::AVI_SECONDS, $length * self::AVI_SHARE)
            ? null
            : sprintf('The output has %s of the %s of video', DurationFormatter::position($kept), DurationFormatter::position($length));
    }
}
