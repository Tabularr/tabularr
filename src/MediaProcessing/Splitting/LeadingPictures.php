<?php

declare(strict_types=1);

namespace App\MediaProcessing\Splitting;

use App\Core\Logging\LogCategory;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Process\CommandRunner;
use App\Core\Process\ExternalTool;
use App\Core\Process\ToolPathResolver;
use App\Core\Utils\Cast;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Pipeline\Processors\FfprobeClient;

/**
 * Finds the pictures a cut on a keyframe leaves broken, so that they are left out.
 *
 * A keyframe of an open group of pictures is shown after a few pictures that are stored after it, its
 * leading pictures, and those are drawn from the pictures before the keyframe as well. A part that
 * starts on such a keyframe held them without what they are drawn from, so a player showed about 0.16
 * seconds of wrong pictures in H.265 as x265 writes it. The part before the cut cannot keep them either, because
 * they are drawn from the keyframe too, and a part that held it would show a picture from after its end.
 *
 * Some encoders write leading pictures that are drawn from the keyframe alone, which H.265 marks picture by
 * picture and MPEG-2 for the whole group. They play as they are, so the part keeps those.
 *
 * Times are in seconds from the start of the video, as {@see FfprobeClient::videoPackets()} gives them.
 */
class LeadingPictures
{
    /** How far from a picture's own time one may stand to be told by it, in seconds, as in {@see ExactCutter}. */
    private const float NEAR = 0.002;

    /** How far after a cut its keyframe is looked for, in seconds, each time a read before it held none. */
    private const array REACHES = [2.0, 15.0, 60.0, 240.0, 600.0];

    /** How far past a keyframe its leading pictures are stored at the most, in seconds. */
    private const float PAST_KEYFRAME = 1.0;

    /**
     * How long before a keyframe FFprobe is asked to start, in seconds, because in an MPEG transport stream it starts
     * at a packet within a second of the time it is given, which can be the one after the keyframe.
     */
    private const float READ_BEFORE_KEYFRAME = 2.0;

    /** How long before a keyframe FFmpeg is sought to read what is stored after it, in seconds. */
    private const float SOUGHT_BEFORE = 1.0;

    /** The codecs that say of a leading picture whether it needs the pictures before the keyframe. */
    private const array SAID = ['hevc', 'mpeg2video'];

    /** The kinds of H.265 picture that need them, by the number the standard gives each. */
    private const array HEVC_SKIPPED = [8, 9];

    public function __construct(
        private readonly FfprobeClient $ffprobe,
        private readonly CommandRunner $runner,
        private readonly ToolPathResolver $toolPaths,
        private readonly ResultHandler $resultHandler,
    ) {}

    /**
     * For each cut, the keyframe a copy starts the part after it on, or null where none was found, and the
     * times of the pictures that part cannot show.
     *
     * @param list<float> $cuts
     * @return Result<list<array{keyframe: float|null, lost: list<float>}>>
     */
    public function atCuts(string $path, array $cuts): Result
    {
        $found = [];
        foreach ($cuts as $cut) {
            $read = $this->atCut($path, $cut);
            if ($read->isFailure()) {
                return $read;
            }
            $found[] = $read->getValue();
        }

        return Result::successWithArray($found, '', LogLevel::Debug);
    }

    /**
     * The pictures the keyframe at `$keyframe` shows before itself and is followed by, which mkvmerge stores
     * with the stretch that starts on it.
     *
     * @return Result<list<float>>
     */
    public function before(string $path, float $keyframe): Result
    {
        $read = $this->ffprobe->videoPackets($path, $keyframe - self::READ_BEFORE_KEYFRAME, $keyframe + self::PAST_KEYFRAME)->log($this->resultHandler, __METHOD__);

        return $read->isFailure() ? $read : Result::successWithArray(self::of($read->getValue()['packets'], $keyframe), '', LogLevel::Debug);
    }

    /**
     * Whether the leading pictures `$leading` of the keyframe at `$keyframe` need what is stored before it,
     * in the order they are given.
     *
     * @param list<float> $leading
     * @return Result<list<bool>>
     */
    public function needEarlier(string $path, float $keyframe, array $leading, float $videoStart): Result
    {
        $all = array_map(static fn(): bool => true, $leading);
        $streams = $leading === [] ? Result::successWithArray([]) : $this->ffprobe->streamData($path, true)->log($this->resultHandler, __METHOD__);
        if ($streams->isFailure()) {
            return Result::commandFailure('The tracks could not be read')->withCause($streams);
        }
        $video = array_find($streams->getValue(), static fn(array $stream): bool => ($stream['codec_type'] ?? null) === 'video') ?? [];
        $codec = Cast::toString($video['codec_name'] ?? '');
        if ($leading === [] || !in_array($codec, self::SAID, true)) {
            return Result::successWithArray($all, '', LogLevel::Debug);
        }
        // FFmpeg counts the times of a file it was sought in from the place it was sought to.
        $sought = max(0.0, $keyframe + $videoStart - self::SOUGHT_BEFORE);
        $at = static fn(float $time): float => $time + $videoStart - $sought;
        $command = $this->toolPaths->commandLine(ExternalTool::Ffmpeg)
            ->with('-hide_banner', '-ss', sprintf('%.6F', $sought), '-i', $path, '-map', '0:v:0', '-c', 'copy')
            ->with('-bsf:v', sprintf("noise=drop='not(between(pts*tb\,%.6F\,%.6F))',trace_headers", $at(min($leading)) - self::NEAR, $at($keyframe) + self::NEAR))
            ->with('-t', sprintf('%.6F', $at($keyframe) + self::PAST_KEYFRAME), '-f', 'null', '-');
        $ran = $this->runner->run($command, logDebug: false)->log($this->resultHandler, __METHOD__);
        $said = self::said($this->runner->output(), $codec);
        $this->runner->clearOutput();
        if ($ran->isFailure()) {
            return Result::commandFailure('FFmpeg could not read the pictures at a keyframe of ' . LogText::path($path))->withCause($ran);
        }

        return count($said) === count($leading)
            ? Result::successWithArray($said, '', LogLevel::Debug)
            : Result::logicFailure('FFmpeg named other pictures at a keyframe than FFprobe did')->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The leading pictures of the keyframe at `$keyframe` among these packets, in the order they are stored.
     *
     * @param list<array{float, bool}> $packets Each video packet in decoding order, its time and whether it is a keyframe.
     * @return list<float>
     */
    public static function of(array $packets, float $keyframe): array
    {
        $at = array_find_key($packets, static fn(array $packet): bool => $packet[1] && abs($packet[0] - $keyframe) <= ExactCutPoint::SAME_FRAME);
        $leading = [];
        foreach ($at === null ? [] : array_slice($packets, $at + 1) as [$time, $isKeyframe]) {
            if ($isKeyframe) {
                break;
            }
            if ($time < $keyframe - ExactCutPoint::SAME_FRAME) {
                $leading[] = $time;
            }
        }

        return $leading;
    }

    /**
     * The options that leave the pictures `$lost` out of a copy, which counts its times from the start of the
     * file, `$videoStart` before that of the video, or none when there is no such picture.
     *
     * @param list<float> $lost
     * @return list<string>
     */
    public static function leaveOut(array $lost, float $videoStart): array
    {
        $times = array_map(static fn(float $time): string => sprintf('between(pts*tb\,%.6F\,%.6F)', $time + $videoStart - self::NEAR, $time + $videoStart + self::NEAR), $lost);

        return $times === [] ? [] : ['-bsf:v:0', "noise=drop='" . implode('+', $times) . "'"];
    }

    /** @return Result<array{keyframe: float|null, lost: list<float>}> */
    private function atCut(string $path, float $cut): Result
    {
        $nothing = ['keyframe' => null, 'lost' => []];
        foreach (self::REACHES as $reach) {
            $read = $this->ffprobe->videoPackets($path, $cut - self::READ_BEFORE_KEYFRAME, $cut + $reach)->log($this->resultHandler, __METHOD__);
            if ($read->isFailure()) {
                return Result::commandFailure('The keyframe at a cut could not be read')->withCause($read);
            }
            ['packets' => $packets, 'start' => $start, 'fileStart' => $fileStart] = $read->getValue();
            $keyframe = array_find($packets, static fn(array $packet): bool => $packet[1] && $packet[0] >= $cut - ExactCutPoint::SAME_FRAME)[0] ?? null;
            $last = $packets === [] ? 0.0 : max(array_column($packets, 0));
            if ($keyframe === null && $last < $cut + $reach - self::PAST_KEYFRAME) {
                // The file ends before the read does.
                break;
            }
            if ($keyframe === null) {
                continue;
            }
            $leading = $keyframe + self::PAST_KEYFRAME > $cut + $reach ? $this->before($path, $keyframe) : Result::successWithArray(self::of($packets, $keyframe));
            if ($leading->isFailure()) {
                return $leading;
            }
            $need = $this->needEarlier($path, $keyframe, $leading->getValue(), $start - $fileStart);

            return $need->isFailure() ? $need : Result::successWithArray([
                'keyframe' => $keyframe,
                'lost' => array_values(array_filter($leading->getValue(), static fn(int $position): bool => $need->getValue()[$position], ARRAY_FILTER_USE_KEY)),
            ], '', LogLevel::Debug);
        }

        return Result::successWithArray($nothing, '', LogLevel::Debug);
    }

    /**
     * What FFmpeg's `trace_headers` filter says of each packet after the keyframe: whether it needs the pictures before it.
     *
     * @return list<bool>
     */
    private static function said(string $output, string $codec): array
    {
        $needs = [];
        $isAfterKeyframe = false;
        $isClosed = false;
        foreach (preg_split('/\] Packet: \d+ bytes/', $output) ?: [] as $position => $packet) {
            if ($position === 0) {
                continue;
            }
            if (str_starts_with($packet, ', key frame')) {
                $isAfterKeyframe = true;
                $isClosed = preg_match('/\bclosed_gop\s+[01]+ = 1\b/', $packet) === 1;
                continue;
            }
            if (!$isAfterKeyframe) {
                continue;
            }
            preg_match_all('/\bnal_unit_type\s+[01]+ = (\d+)/', $packet, $kinds);
            $needs[] = $codec === 'hevc' ? array_intersect(array_map(intval(...), $kinds[1]), self::HEVC_SKIPPED) !== [] : !$isClosed;
        }

        return $needs;
    }
}
