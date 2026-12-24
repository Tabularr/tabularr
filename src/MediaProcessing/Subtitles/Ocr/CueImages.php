<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Ocr;

use App\Core\Files\FileExtension;
use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Process\WindowsLongPath;

/**
 * Draws the images of a track's cues for a page, from the copy of the track that the picture readers read:
 * the PGS stream, the VobSub index with its `.sub` file, or the transport stream of a DVB track.
 *
 * A few cues are drawn from the bytes of the copy they are made of, which {@see CueImageMap} names. The
 * cues that share a start are read as one part, because a stream may send its colors once for many cues.
 * An image that does not come out of its part at the size the map gives is drawn from the whole track, so a
 * damaged stream costs time and never shows a wrong image.
 *
 * @phpstan-type CueImage array{png: string, width: int, height: int, own: bool}
 */
final class CueImages
{
    /** Letters at least this high are drawn at half their size, which is still sharper than a page shows them. */
    private const int HALVED_FROM = 30;

    public function __construct(
        private readonly PgsReader $pgsReader,
        private readonly VobSubReader $vobSubReader,
        private readonly DvbSubReader $dvbSubReader,
    ) {}

    /**
     * The map of every cue of a copied track.
     *
     * @return Result<CueImageMap>
     */
    public function map(string $path): Result
    {
        $read = $this->read($path, CuePictures::looks());
        if (is_string($read)) {
            return Result::parsingFailure('Could not read the image-based subtitle, because ' . $read . '.')->withCategory(LogCategory::forClass(self::class));
        }

        return Result::successWithObject(CueImageMap::of(basename($path), $read['cues'], $read['header']), 'Mapped ' . count($read['cues']) . ' images.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The images of these cues, by their number counted from 0. A number the track does not have is left out.
     *
     * @param list<int> $numbers
     * @return Result<array<int, CueImage>>
     */
    public function draw(string $path, CueImageMap $map, array $numbers): Result
    {
        $wanted = [];
        foreach ($numbers as $number) {
            if (isset($map->cues[$number])) {
                $wanted[$number] = $map->cues[$number];
            }
        }
        ksort($wanted);
        $drawn = $wanted === [] ? [] : $this->drawParts($path, $map, $wanted);
        $left = array_diff_key($wanted, $drawn);
        if ($left !== []) {
            $read = $this->read($path, CuePictures::colors(array_fill_keys(array_column($left, 'to'), true)));
            if (is_string($read)) {
                return Result::parsingFailure('Could not read the image-based subtitle, because ' . $read . '.')->withCategory(LogCategory::forClass(self::class));
            }
            foreach ($left as $number => $cue) {
                $picture = $read['cues'][$number] ?? null;
                if ($picture !== null && self::isOf($picture, $cue)) {
                    $drawn[$number] = $picture;
                }
            }
        }
        $images = [];
        foreach (array_keys($wanted) as $number) {
            if (isset($drawn[$number])) {
                $images[$number] = self::image($drawn[$number], $wanted[$number]['own'], $map->letter);
            }
        }

        return Result::successWithArray($images, 'Drew ' . count($images) . ' images.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The pictures that come out of their own parts of the copy as the map gives them.
     *
     * @param array<int, array{start: int, width: int, height: int, from: int, to: int}> $wanted
     * @return array<int, PictureCue>
     */
    private function drawParts(string $path, CueImageMap $map, array $wanted): array
    {
        $parts = [];
        foreach ($wanted as $number => $cue) {
            if ($cue['from'] >= 0 && $cue['to'] >= $cue['from']) {
                $parts[self::isVobSub($path) ? 0 : $cue['from']][$number] = $cue;
            }
        }
        $drawn = [];
        foreach ($parts as $from => $cues) {
            $read = self::isVobSub($path)
                ? $this->read($path, CuePictures::colors(), array_fill_keys(array_column($cues, 'from'), true))
                : $this->readPart($path, $map->header, $from, max(array_column($cues, 'to')));
            if (is_string($read)) {
                continue;
            }
            $byEnd = [];
            foreach ($read['cues'] as $picture) {
                $byEnd[$picture->to] = $picture;
            }
            foreach ($cues as $number => $cue) {
                $picture = $byEnd[$cue['to']] ?? null;
                if ($picture !== null && self::isOf($picture, $cue)) {
                    $drawn[$number] = $picture;
                }
            }
        }

        return $drawn;
    }

    /** @param array{width: int, height: int} $cue */
    private static function isOf(PictureCue $picture, array $cue): bool
    {
        return $picture->width === $cue['width'] && $picture->height === $cue['height'];
    }

    /** @return CueImage */
    private static function image(PictureCue $picture, bool $own, int $letter): array
    {
        $ink = $own ? null : CueInk::of($picture);
        if ($ink === null) {
            return ['png' => CuePng::own($picture->colors ?? new CueColors('', []), $picture->width, $picture->height), 'width' => $picture->width, 'height' => $picture->height, 'own' => true];
        }
        [$ink, $width, $height] = $letter >= self::HALVED_FROM ? CuePng::halved($ink, $picture->width, $picture->height) : [$ink, $picture->width, $picture->height];

        return ['png' => CuePng::ink($ink, $width, $height), 'width' => $width, 'height' => $height, 'own' => false];
    }

    /**
     * The cues of a part of a stream, each with the bytes it is drawn from as places in the whole stream.
     *
     * @return array{cues: list<PictureCue>, header: int}|string
     */
    private function readPart(string $path, int $header, int $from, int $to): array|string
    {
        $handle = @fopen(WindowsLongPath::forPhp($path), 'rb');
        if ($handle === false) {
            return 'the copy cannot be opened';
        }
        $start = $header > 0 && $from >= $header ? (string) fread($handle, $header) : '';
        fseek($handle, $from);
        $part = $to > $from ? (string) stream_get_contents($handle, $to - $from) : '';
        fclose($handle);
        $cues = self::isDvb($path) ? $this->dvbSubReader->read($start . $part, CuePictures::colors()) : $this->pgsReader->read($part, CuePictures::colors());
        if (is_string($cues)) {
            return $cues;
        }
        $moved = $from - strlen($start);

        return ['cues' => array_map(static fn(PictureCue $cue): PictureCue => $cue->drawnFrom($cue->from + $moved, $cue->to + $moved), $cues), 'header' => $header];
    }

    /**
     * Every cue of a copied track, or of a VobSub file those whose pictures start at the bytes `$places` names.
     *
     * @param null|array<int, true> $places
     * @return array{cues: list<PictureCue>, header: int}|string
     */
    private function read(string $path, CuePictures $pictures, ?array $places = null): array|string
    {
        $bytes = @file_get_contents(WindowsLongPath::forPhp($path));
        $sub = self::isVobSub($path) ? @file_get_contents(WindowsLongPath::forPhp(substr($path, 0, -3) . 'sub')) : '';
        if ($bytes === false || $sub === false) {
            return 'the copy cannot be opened';
        }
        $cues = match (true) {
            self::isVobSub($path) => $this->vobSubReader->read($places === null ? $bytes : VobSubReader::indexOf($bytes, $places), $sub, $pictures),
            self::isDvb($path) => $this->dvbSubReader->read($bytes, $pictures),
            default => $this->pgsReader->read($bytes, $pictures),
        };

        return is_string($cues) ? $cues : ['cues' => $cues, 'header' => self::isDvb($path) ? DvbSubReader::headerLength($bytes) : 0];
    }

    private static function isVobSub(string $path): bool
    {
        return strtolower(FileExtension::of($path)) === 'idx';
    }

    private static function isDvb(string $path): bool
    {
        return strtolower(FileExtension::of($path)) === 'ts';
    }
}
