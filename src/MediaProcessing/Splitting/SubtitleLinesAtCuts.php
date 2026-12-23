<?php

declare(strict_types=1);

namespace App\MediaProcessing\Splitting;

use App\Core\Files\PhpErrorMessage;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Process\WindowsLongPath;
use App\MediaProcessing\MusicTags\Streams;
use App\MediaProcessing\Subtitles\Timing\VobSubCutter;
use App\Streaming\EbmlReader;
use App\Streaming\MatroskaBlock;
use App\Streaming\MatroskaSegment;
use App\Streaming\MediaFileWindow;

/**
 * What an exact part shows of the subtitle lines its cuts go through, as Matroska clusters that
 * {@see MatroskaVideoMerge} puts among the part's own.
 *
 * FFmpeg copies a subtitle line as one packet and leaves out a packet that starts before the cut, so
 * a line that runs into the part showed nothing in it. Such a line starts at the cut here, for as long
 * as it had left. A PGS picture carries no length and leaves the screen with the next packet of its
 * track, so one that is on the screen at the cut that starts the part is shown from its first moment,
 * and one on the screen at the cut that ends it is followed there by an empty picture, because the
 * packet that would clear it is not in the part.
 *
 * The lines are read from a Matroska file {@see ExactCutter} writes with the copy of the video, which
 * reads the whole file in any case. Its times count from the start of the source's file, and each is
 * {@see FINER} times as long as it is, because a Matroska file holds a time to the thousandth of a
 * second and a line within that of a cut could not be told to start before it or after it.
 */
class SubtitleLinesAtCuts
{
    /** How many times longer than they are the times of the file of the lines are. */
    public const int FINER = 100;

    /** FFmpeg's name of a PGS track, whose pictures carry no length. */
    public const string PGS = 'hdmv_pgs_subtitle';

    /** FFmpeg's name of a VobSub track, whose pictures hold the time they are cleared at themselves. */
    public const string VOBSUB = 'dvd_subtitle';

    private const int PGS_COMPOSITION = 0x16;

    private const int PGS_WINDOWS = 0x17;

    private const int PGS_END = 0x80;

    /** The states of a PGS composition that carries every palette and picture it shows. */
    private const int PGS_REFRESH = 0xC0;

    /** The bytes of a PGS composition before the pictures it lists. */
    private const int PGS_COMPOSITION_BYTES = 11;

    private const string UNREAD = 'a cluster of it could not be read';

    /**
     * The clusters with the lines at the cuts of one part, in the part's own times.
     *
     * @param string $path The file of the lines, whose tracks are numbered from 1 in the order of `$tracks`.
     * @param list<array{number: int, codec: string, from: float|null}> $tracks Each track's number in the part, its codec by
     *        FFmpeg's name, and the time the part takes the track's packets from, or null for a part that starts with the file.
     * @param float $start Where the part starts in the source. This time, `from`, and `$end` are in seconds from the start of the file.
     * @param float|null $end Where the cut that ends the part is, or null for a part that ends with the file.
     * @return Result<list<array{time: int, bytes: string}>> Each cluster's time in milliseconds, and its bytes.
     */
    public function clusters(string $path, array $tracks, float $start, ?float $end): Result
    {
        $read = $this->packets($path);
        if ($read->isFailure()) {
            return $read;
        }
        $atStart = '';
        $atEnd = '';
        $length = $end === null ? null : $end - $start;
        foreach ($tracks as $position => $track) {
            $packets = $read->getValue()[$position + 1] ?? [];
            $from = $track['from'] ?? 0.0;
            $before = array_values(array_filter($packets, static fn(array $packet): bool => self::isBefore($packet, $from)));
            foreach (match ($track['codec']) {
                self::PGS => self::picturesAt($before, $packets[count($before)] ?? null),
                self::VOBSUB => self::vobSubAt($before, $from),
                default => self::linesAt($before, $from),
            } as $line) {
                $left = $line['left'] !== null && $length !== null ? min($line['left'], $length) : $line['left'];
                $atStart .= self::block($track['number'], $line['data'], $left, $line['besides']);
            }
            if ($track['codec'] === self::PGS && $end !== null) {
                $empty = self::emptyPicture(array_values(array_filter($packets, static fn(array $packet): bool => self::isBefore($packet, $end))));
                $atEnd .= $empty === null ? '' : self::block($track['number'], $empty, null);
            }
        }
        $clusters = $atStart === '' ? [] : [self::cluster(0, $atStart)];
        if ($atEnd !== '' && $length !== null) {
            $clusters[] = self::cluster(max(0, (int) round($length * 1000)), $atEnd);
        }

        return Result::successWithArray($clusters, '', LogLevel::Debug);
    }

    /**
     * The VobSub pictures of an MP4 part that are still shown at the cut it starts at, by the place of
     * their track among `$tracks`, each as the source has it and as the part shows it. The length of a
     * picture's sample in an MP4 runs to the next picture, so only the picture itself tells when it is cleared.
     *
     * @param string $path The file of the lines, as {@see clusters()} takes it.
     * @param list<array{number: int, codec: string, from: float|null}> $tracks As {@see clusters()} takes them.
     * @return Result<array<int, array{was: string, becomes: string}>>
     */
    public function vobSubPictures(string $path, array $tracks): Result
    {
        $read = $this->packets($path);
        if ($read->isFailure()) {
            return $read;
        }
        $pictures = [];
        foreach ($tracks as $position => $track) {
            $from = $track['from'] ?? 0.0;
            $before = array_values(array_filter($read->getValue()[$position + 1] ?? [], static fn(array $packet): bool => self::isBefore($packet, $from)));
            $shown = array_first(self::vobSubAt($before, $from));
            $was = array_last($before);
            if ($shown !== null && $was !== null) {
                $pictures[$position] = ['was' => $was['data'], 'becomes' => $shown['data']];
            }
        }

        return Result::successWithArray($pictures, '', LogLevel::Debug);
    }

    /**
     * Writes `$becomes` over `$was`, which has as many bytes, at byte `$at` of the part at `$path`, and fails
     * when the part holds something else there.
     *
     * @return Result<null>
     */
    public function replace(string $path, int $at, string $was, string $becomes): Result
    {
        error_clear_last();
        $handle = @fopen(WindowsLongPath::forPhp($path), 'r+b');
        $held = $handle === false || fseek($handle, $at) !== 0 ? false : @fread($handle, max(1, strlen($was)));
        $written = $handle !== false && $held === $was && strlen($was) === strlen($becomes) && fseek($handle, $at) === 0 && Streams::write($handle, $becomes);
        $closed = $handle !== false && fclose($handle);

        return $written && $closed
            ? Result::success('', LogLevel::Debug)
            : Result::fileSystemFailure('Could not write the subtitle picture at the cut into ' . LogText::path($path) . ': ' . PhpErrorMessage::last('the part holds another picture there'))
                ->withCategory(LogCategory::forClass(self::class));
    }

    /** @param array{at: float, ...} $packet */
    private static function isBefore(array $packet, float $time): bool
    {
        return $packet['at'] < $time - 0.5 / (1000 * self::FINER);
    }

    /**
     * The lines of text, which carry their own length, that are still shown at `$from`, each with what is
     * left of it in seconds. Several can be shown at once.
     *
     * @param list<array{at: float, length: float|null, data: string, besides: string}> $before
     * @return list<array{data: string, left: float|null, besides: string}>
     */
    private static function linesAt(array $before, float $from): array
    {
        $lines = [];
        foreach ($before as $packet) {
            $left = $packet['at'] + ($packet['length'] ?? 0.0) - $from;
            if ($left >= 0.001) {
                $lines[] = ['data' => $packet['data'], 'left' => $left, 'besides' => $packet['besides']];
            }
        }

        return $lines;
    }

    /**
     * The VobSub picture that is still shown at `$from`, which is the last one before it, because the
     * next picture replaces it. A picture holds the time it is cleared at itself, counted from the time it
     * is shown, so that is brought forward by as long as it had been shown.
     *
     * @param list<array{at: float, length: float|null, data: string, besides: string}> $before
     * @return list<array{data: string, left: float|null, besides: string}>
     */
    private static function vobSubAt(array $before, float $from): array
    {
        $packet = array_last($before);
        if ($packet === null) {
            return [];
        }
        $own = VobSubCutter::shownFor($packet['data']);
        $lengths = array_filter([$own === null ? null : $own / 1000, $packet['length']], static fn(?float $length): bool => $length !== null);
        $shown = $from - $packet['at'];
        $left = $lengths === [] ? 0.0 : min($lengths) - $shown;

        return $left < 0.001 ? [] : [['data' => VobSubCutter::shownAlready($packet['data'], (int) round($shown * 1000)), 'left' => $left, 'besides' => $packet['besides']]];
    }

    /**
     * The display sets that draw the PGS picture on the screen after `$before`, which are those since the
     * last one that carries every palette and picture it shows, or none when the screen is empty and the
     * set after the cut, `$next`, does not lean on them.
     *
     * @param list<array{data: string, ...}> $before
     * @param array{data: string, ...}|null $next
     * @return list<array{data: string, left: null, besides: string}>
     */
    private static function picturesAt(array $before, ?array $next): array
    {
        $sets = [];
        $shows = false;
        foreach ($before as $packet) {
            $composition = self::segment($packet['data'], self::PGS_COMPOSITION);
            if ($composition !== null) {
                $sets = self::refreshes($composition) ? [] : $sets;
                $shows = self::pictures($composition) > 0;
            }
            $sets[] = ['data' => $packet['data'], 'left' => null, 'besides' => ''];
        }
        $following = $next === null ? null : self::segment($next['data'], self::PGS_COMPOSITION);

        return $shows || ($following !== null && !self::refreshes($following)) ? $sets : [];
    }

    /**
     * The display set that clears the screen after `$before`, or null when no picture is on it: the last
     * composition without its pictures, and the windows they were drawn in.
     *
     * @param list<array{data: string, ...}> $before
     */
    private static function emptyPicture(array $before): ?string
    {
        $composition = null;
        $windows = null;
        foreach ($before as $packet) {
            $composition = self::segment($packet['data'], self::PGS_COMPOSITION) ?? $composition;
            $windows = self::segment($packet['data'], self::PGS_WINDOWS) ?? $windows;
        }
        if ($composition === null || self::pictures($composition) === 0) {
            return null;
        }
        // The frame's size and rate, the number of the next composition, a composition that starts no
        // epoch and changes no palette, the palette it names, and no picture.
        $number = ((ord($composition[5]) << 8 | ord($composition[6])) + 1) & 0xFFFF;
        $empty = substr($composition, 0, 5) . pack('n', $number) . "\0\0" . $composition[9] . "\0";

        return self::pgsSegment(self::PGS_COMPOSITION, $empty) . ($windows === null ? '' : self::pgsSegment(self::PGS_WINDOWS, $windows)) . self::pgsSegment(self::PGS_END, '');
    }

    private static function refreshes(string $composition): bool
    {
        return (ord($composition[7]) & self::PGS_REFRESH) !== 0;
    }

    private static function pictures(string $composition): int
    {
        return ord($composition[10]);
    }

    /** The first segment of `$type` in a PGS packet, without its header, or null when it holds none that is whole. */
    private static function segment(string $data, int $type): ?string
    {
        for ($at = 0; $at + 3 <= strlen($data); $at += 3 + $size) {
            $size = ord($data[$at + 1]) << 8 | ord($data[$at + 2]);
            if (ord($data[$at]) === $type) {
                $segment = substr($data, $at + 3, $size);

                return strlen($segment) < ($type === self::PGS_COMPOSITION ? self::PGS_COMPOSITION_BYTES : $size) ? null : $segment;
            }
        }

        return null;
    }

    private static function pgsSegment(int $type, string $data): string
    {
        return pack('Cn', $type, strlen($data)) . $data;
    }

    /**
     * Every packet of the file of the lines by its track, in the order they are stored, with its time and
     * its length in seconds, and what its block group holds besides, such as the settings of a WebVTT line.
     *
     * @return Result<array<int, list<array{at: float, length: float|null, data: string, besides: string}>>>
     */
    private function packets(string $path): Result
    {
        error_clear_last();
        $handle = @fopen(WindowsLongPath::forPhp($path), 'rb');
        $size = $handle === false ? false : (fstat($handle)['size'] ?? false);
        if ($handle === false || $size === false) {
            return self::unread($path, PhpErrorMessage::last('no reason was given'));
        }
        $window = new MediaFileWindow($handle, MatroskaSegment::HEADER_BYTES);
        $opened = MatroskaSegment::open($window, $size);
        $segment = $opened->isSuccess() ? $opened->getValue() : null;
        $packets = [];
        $problem = $segment === null ? ($opened->isFailure() ? $opened->getMessage() : 'it does not read as a Matroska file') : null;
        for ($at = $segment->start ?? 0; $segment !== null && $problem === null && $at < $segment->end;) {
            $bytes = $window->read($at, MatroskaSegment::HEADER_BYTES);
            $header = $bytes === null ? null : EbmlReader::elementHeaderAt($bytes, 0);
            if ($header === null || $header['size'] === null || $header['size'] > $segment->end - $at - $header['length']) {
                $problem = self::UNREAD;
                break;
            }
            if ($header['id'] === MatroskaBlock::ID_CLUSTER) {
                $cluster = $window->read($at + $header['length'], $header['size']);
                $problem = $cluster === null || strlen($cluster) !== $header['size'] || !self::addPackets($cluster, $packets) ? self::UNREAD : null;
            }
            $at += $header['length'] + $header['size'];
        }
        fclose($handle);

        return $problem === null ? Result::successWithArray($packets, '', LogLevel::Debug) : self::unread($path, $problem);
    }

    /**
     * Adds the packets of one cluster, and answers whether each of its blocks could be read.
     *
     * @param array<int, list<array{at: float, length: float|null, data: string, besides: string}>> $packets
     * @param-out array<int, list<array{at: float, length: float|null, data: string, besides: string}>> $packets
     */
    private static function addPackets(string $cluster, array &$packets): bool
    {
        $time = null;
        $read = 0;
        foreach (EbmlReader::childSpans($cluster, 0, strlen($cluster)) as $child) {
            $read = $child['start'] + $child['size'];
            $data = substr($cluster, $child['start'], $child['size']);
            if ($child['id'] === MatroskaBlock::ID_CLUSTER_TIMESTAMP) {
                $time = EbmlReader::unsignedInt($data);
                continue;
            }
            $length = null;
            $besides = '';
            $block = $child['id'] === MatroskaBlock::ID_SIMPLE_BLOCK ? $data : null;
            foreach ($child['id'] === MatroskaBlock::ID_BLOCK_GROUP ? EbmlReader::children($data) : [] as $field) {
                if ($field['id'] === MatroskaBlock::ID_BLOCK) {
                    $block = $field['data'];
                } elseif ($field['id'] === MatroskaBlock::ID_BLOCK_DURATION) {
                    $length = (float) EbmlReader::unsignedInt($field['data']) / (1000 * self::FINER);
                } else {
                    $besides .= MatroskaVideoMerge::element($field['id'], strlen($field['data'])) . $field['data'];
                }
            }
            if ($block === null) {
                continue;
            }
            $header = MatroskaBlock::header($block, strlen($block));
            if ($header === null || $time === null || ($header['flags'] & MatroskaBlock::LACING) !== 0) {
                return false;
            }
            $packets[$header['track']][] = [
                'at' => (float) ($time + $header['offset']) / (1000 * self::FINER),
                'length' => $length,
                'data' => substr($block, $header['headerBytes']),
                'besides' => $besides,
            ];
        }

        return $read === strlen($cluster);
    }

    /** A block of track `$track` at its cluster's own time, shown for `$left` seconds, or with no length for null. */
    private static function block(int $track, string $data, ?float $left, string $besides = ''): string
    {
        // The track's number, which FFmpeg writes in one byte below 127, no time past the cluster's, and no flag.
        $block = ($track < 0x7F ? pack('C', 0x80 | $track) : pack('n', 0x4000 | $track)) . "\0\0\0" . $data;
        $length = $left === null ? '' : pack('N', max(1, (int) round($left * 1000)));
        $group = MatroskaVideoMerge::element(MatroskaBlock::ID_BLOCK, strlen($block)) . $block
            . ($length === '' ? '' : MatroskaVideoMerge::element(MatroskaBlock::ID_BLOCK_DURATION, strlen($length)) . $length) . $besides;

        return MatroskaVideoMerge::element(MatroskaBlock::ID_BLOCK_GROUP, strlen($group)) . $group;
    }

    /** @return array{time: int, bytes: string} */
    private static function cluster(int $time, string $blocks): array
    {
        $payload = MatroskaVideoMerge::element(MatroskaBlock::ID_CLUSTER_TIMESTAMP, 8) . pack('J', $time) . $blocks;

        return ['time' => $time, 'bytes' => MatroskaVideoMerge::element(MatroskaBlock::ID_CLUSTER, strlen($payload)) . $payload];
    }

    /** @return Result<never> */
    private static function unread(string $path, string $why): Result
    {
        return Result::parsingFailure('Could not read the subtitle lines at a cut from ' . LogText::path($path) . ', because ' . $why)
            ->withCategory(LogCategory::forClass(self::class));
    }
}
