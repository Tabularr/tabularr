<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Core\Utils\ByteFormatter;
use App\MediaProcessing\Subtitles\Cues\Cue;
use App\MediaProcessing\Subtitles\Inventory\SubtitleFormat;
use App\Web\Services\Subtitles\LocatedSubtitleSource;
use App\Web\Services\Subtitles\SubtitlePreviewContent;
use App\Web\Services\Subtitles\SubtitlePreviewState;

/**
 * Turns one located source and its read content into what the preview column renders.
 *
 * Cue times are shown as SRT writes them, and lengths in seconds with one decimal. The
 * player descriptor names the renderer the column mounts for the source, or none with
 * the reason.
 *
 * @phpstan-type PreviewRow array{index: int, start: string, end: string, length: string, startMs: int, endMs: int, lines: list<string>, class: string}
 * @phpstan-type PreviewView array{key: string, videoId: int, videoFileName: string, external: bool, heading: string, name: string, track: string, fileParts: list<string>, state: string, reason: string, cueCount: int, coverage: SubtitleCoverage, rangeLabel: string, rows: list<PreviewRow>, player: array{kind: string, note: string}, canShowRaw: bool, canDownload: bool, timingOnly: bool}
 */
final class SubtitlePreviewPresenter
{
    private const array TEXT_FORMATS = [SubtitleFormat::Srt, SubtitleFormat::WebVtt, SubtitleFormat::TimedText];
    private const array SCRIPT_FORMATS = [SubtitleFormat::Ass, SubtitleFormat::Ssa];

    public function __construct(private readonly ByteFormatter $byteFormatter) {}

    /** @return PreviewView */
    public function present(LocatedSubtitleSource $located, SubtitlePreviewContent $content): array
    {
        $source = $located->source;
        $video = $located->video;
        $ready = $content->state === SubtitlePreviewState::Ready;
        $timingOnly = $ready && $source->isImageBased();

        return [
            'key' => $source->key(),
            'videoId' => $video->videoId,
            'videoFileName' => $video->fileName(),
            'external' => $source->isExternal(),
            'heading' => $video->episodeCode() !== '' ? $video->episodeCode() : ($video->titleName !== '' ? $video->titleName : pathinfo($video->fileName(), PATHINFO_FILENAME)),
            'name' => $source->isExternal() ? $source->nameSuffix : ($source->title !== '' ? $source->title : 'No title'),
            'track' => $source->isExternal() || $source->streamOrder === null ? '' : (string) $source->streamOrder,
            'fileParts' => $this->fileParts($located, $content),
            'state' => $content->state->value,
            'reason' => $content->reason,
            'cueCount' => $content->cues->count(),
            'coverage' => SubtitleCoverage::of($content->cues, $video->runtimeSeconds),
            'rangeLabel' => $this->rangeLabel($content, $video->runtimeSeconds),
            'rows' => array_map($this->row(...), $content->cues->cues),
            'player' => $this->player($located, $content),
            'canShowRaw' => $ready && $content->textPath !== null,
            'canDownload' => $ready && ($content->textPath !== null || $content->imagePath !== null),
            'timingOnly' => $timingOnly,
        ];
    }

    /** The cue time as SRT writes it, such as `00:14:02,120`. */
    public static function cueTime(int $milliseconds): string
    {
        $milliseconds = max(0, $milliseconds);

        return sprintf(
            '%02d:%02d:%02d,%03d',
            intdiv($milliseconds, 3_600_000),
            intdiv($milliseconds, 60_000) % 60,
            intdiv($milliseconds, 1000) % 60,
            $milliseconds % 1000,
        );
    }

    /** A position in the runtime, such as `0:51:34`. */
    public static function runtimeTime(int $milliseconds): string
    {
        $seconds = intdiv(max(0, $milliseconds), 1000);

        return sprintf('%d:%02d:%02d', intdiv($seconds, 3600), intdiv($seconds, 60) % 60, $seconds % 60);
    }

    /** A cue's length in seconds with one decimal, such as `2.8s`. */
    public static function cueLength(int $milliseconds): string
    {
        return number_format(max(0, $milliseconds) / 1000, 1, '.', '') . 's';
    }

    /**
     * The facts under the heading: the file's name, format, encoding and size for an external
     * file, and the video's name and the track's format for an embedded track.
     *
     * @return list<string>
     */
    private function fileParts(LocatedSubtitleSource $located, SubtitlePreviewContent $content): array
    {
        $source = $located->source;
        if (!$source->isExternal()) {
            return [$located->video->fileName(), $source->format->label()];
        }

        $parts = [$source->fileName, $source->format->label()];
        if ($content->textPath !== null) {
            $parts[] = $content->legacyEncoding ? 'Not UTF-8' : 'UTF-8';
        }
        if ($content->bytes !== null) {
            $parts[] = $this->byteFormatter->format($content->bytes);
        }

        return $parts;
    }

    private function rangeLabel(SubtitlePreviewContent $content, ?float $runtimeSeconds): string
    {
        $first = $content->cues->firstStartMs();
        $last = $content->cues->lastEndMs();
        if ($first === null || $last === null) {
            return '';
        }

        $range = self::runtimeTime($first) . ' to ' . self::runtimeTime($last);

        return $runtimeSeconds !== null && $runtimeSeconds > 0
            ? $range . ' of ' . self::runtimeTime((int) round($runtimeSeconds * 1000))
            : $range;
    }

    /** @return PreviewRow */
    private function row(Cue $cue): array
    {
        $classes = array_keys(array_filter([
            'is-italic' => $cue->italic,
            'is-sound' => $cue->soundDescription,
            'is-lyrics' => $cue->lyrics,
        ]));

        return [
            'index' => $cue->index,
            'start' => self::cueTime($cue->startMs),
            'end' => self::cueTime($cue->endMs),
            'length' => self::cueLength($cue->durationMs()),
            'startMs' => $cue->startMs,
            'endMs' => $cue->endMs,
            'lines' => $cue->text === '' ? [] : explode("\n", $cue->text),
            'class' => implode(' ', $classes),
        ];
    }

    /**
     * The renderer the player uses for the source: `text` for the cue layer, `ass` for
     * JASSUB, `bitmap` for a PGS stream, or empty with the reason the video plays without it.
     * `none` mounts no player, because the video's folder no longer holds the video.
     *
     * @return array{kind: string, note: string}
     */
    private function player(LocatedSubtitleSource $located, SubtitlePreviewContent $content): array
    {
        $format = $located->source->format;
        if ($located->video->videoListed === false) {
            return ['kind' => 'none', 'note' => 'The video is no longer in its folder, so there is nothing to play.'];
        }
        if ($content->state !== SubtitlePreviewState::Ready) {
            return ['kind' => '', 'note' => ''];
        }
        if ($content->imagePath !== null) {
            return ['kind' => 'bitmap', 'note' => ''];
        }
        if ($content->textPath !== null && in_array($format, self::SCRIPT_FORMATS, true)) {
            return ['kind' => 'ass', 'note' => ''];
        }
        if ($content->textPath !== null && in_array($format, self::TEXT_FORMATS, true)) {
            return ['kind' => 'text', 'note' => ''];
        }
        if ($format === SubtitleFormat::Pgs) {
            return ['kind' => '', 'note' => 'This PGS track is over 64 MB, so the video plays without its pictures.'];
        }

        return ['kind' => '', 'note' => ''];
    }

}
