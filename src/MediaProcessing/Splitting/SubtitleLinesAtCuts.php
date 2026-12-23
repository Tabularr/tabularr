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
 * What a part shows of the subtitle lines its cuts go through, as Matroska clusters that
 * {@see MatroskaVideoMerge} puts among an exact part's own, or as a file of all the lines of a part cut on
 * keyframes, which {@see KeyframePartLines} puts in the place of the part's subtitle tracks.
 *
 * FFmpeg copies a subtitle line as one packet and leaves out a packet that starts before the cut, so
 * a line that runs into the part showed nothing in it. Such a line starts at the cut here, for as long
 * as it had left. A PGS picture carries no length and leaves the screen with the next packet of its
 * track, so one that is on the screen at the cut that starts the part is shown from its first moment,
 * and one on the screen at the cut that ends it is followed there by an empty picture, because the
 * packet that would clear it is not in the part. The pages of a DVB subtitle are drawn and cleared so too,
 * as {@see DvbPagesAtCuts} says.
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

    /** FFmpeg's name of a DVB subtitle track, whose pages are drawn from the packets before them. */
    public const string DVB = 'dvb_subtitle';

    /** The tracks that name no length, so what they show at the end of a part is cleared there. */
    public const array WITHOUT_LENGTH = [self::PGS, self::DVB];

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
        $shown = $this->shownAtCuts($path, $tracks, $end);
        if ($shown->isFailure()) {
            return $shown;
        }
        $atStart = '';
        $atEnd = '';
        $length = $end === null ? null : $end - $start;
        foreach ($tracks as $position => $track) {
            ['lines' => $lines, 'empty' => $empty] = $shown->getValue()[$position];
            foreach ($lines as $line) {
                $left = $line['left'] !== null && $length !== null ? min($line['left'], $length) : $line['left'];
                $atStart .= self::block($track['number'], $line['data'], $left, $line['besides']);
            }
            $atEnd .= $empty === null ? '' : self::block($track['number'], $empty, null);
        }
        $clusters = $atStart === '' ? [] : [self::cluster(0, $atStart)];
        if ($atEnd !== '' && $length !== null) {
            $clusters[] = self::cluster(max(0, (int) round($length * 1000)), $atEnd);
        }

        return Result::successWithArray($clusters, '', LogLevel::Debug);
    }

    /**
     * The options that write the subtitle tracks `$tracks` of FFmpeg's first input to `$output`, a file {@see clusters()} reads,
     * each up to its `until`, in seconds in the input's times, or whole for null. `$start` is the time the
     * lines are counted from.
     *
     * @param list<array{index: int, until: float|null}> $tracks
     * @return list<string>
     */
    public static function fileOptions(array $tracks, float $start, string $output): array
    {
        $options = [];
        foreach ($tracks as $track) {
            array_push($options, '-map', '0:' . $track['index']);
        }
        array_push($options, '-c', 'copy');
        $finer = sprintf("max(0\,PTS%+.6F/TB)*%d", -$start, self::FINER);
        foreach ($tracks as $position => $track) {
            $drop = $track['until'] === null ? '' : sprintf("noise=drop='gt(pts*tb\,%.6F)',", $track['until']);
            array_push($options, '-bsf:s:' . $position, $drop . sprintf("setts=pts='%1\$s':dts='%1\$s':duration=DURATION*%2\$d", $finer, self::FINER));
        }

        return [...$options, '-map_chapters', '-1', '-avoid_negative_ts', 'disabled', $output];
    }

    /**
     * The filters that start a line of an MP4 that is shown at the start of a part there, and end one that
     * runs past `$end`, the length of the part in seconds, or null for a part that ends with the file. A
     * line that is over before the part starts is left out.
     */
    public static function mp4TextFilter(?string $end): string
    {
        $until = $end === null ? 'PTS+DURATION' : sprintf('min(PTS+DURATION\,%s/TB)', $end);

        return sprintf("noise=drop='lt(pts\,0)*lte(pts+duration\,0)',setts=pts='max(0\,PTS)':dts='max(0\,PTS)':duration='max(0\,%s-max(0\,PTS))'", $until);
    }

    /**
     * Whether a line or a picture is shown across either cut of a part.
     *
     * @param string $path As {@see clusters()} takes it.
     * @param list<array{number: int, codec: string, from: float|null}> $tracks As {@see clusters()} takes them.
     * @return Result<bool>
     */
    public function isCrossed(string $path, array $tracks, float $start, ?float $end): Result
    {
        $atCuts = $this->clusters($path, $tracks, $start, $end);
        if ($atCuts->isFailure() || $atCuts->getValue() !== [] || $end === null) {
            return $atCuts->isFailure() ? $atCuts : Result::successWithBool($atCuts->getValue() !== [], '', LogLevel::Debug);
        }
        $isCrossed = false;
        $read = $this->eachPacket($path, static function (int $number, array $packet) use ($tracks, $end, &$isCrossed): void {
            $track = $tracks[$number - 1] ?? null;
            if ($track !== null && self::isIn($packet, $track, $end) && $packet['at'] + self::shownFor($packet, $track['codec']) > $end + 0.001) {
                $isCrossed = true;
            }
        });

        return $read->isFailure() ? $read : Result::successWithBool($isCrossed, '', LogLevel::Debug);
    }

    /**
     * Gives `$write` the clusters of every line a part shows, one after the other: the lines at the cut that
     * starts it, those within it, and the empty pictures at the cut that ends it, in the part's own
     * times. A line that runs past the end is ended there. Each packet is read and let go.
     *
     * @param string $path As {@see clusters()} takes it.
     * @param list<array{number: int, codec: string, from: float|null}> $tracks As {@see clusters()} takes them.
     * @param \Closure(string): void $write
     * @return Result<null>
     */
    public function eachCluster(string $path, array $tracks, float $start, ?float $end, \Closure $write): Result
    {
        $atCuts = $this->clusters($path, $tracks, $start, $end);
        if ($atCuts->isFailure()) {
            return $atCuts;
        }
        foreach ($atCuts->getValue() as $cluster) {
            if ($cluster['time'] === 0) {
                $write($cluster['bytes']);
            }
        }
        $read = $this->eachPacket($path, static function (int $number, array $packet) use ($tracks, $start, $end, $write): void {
            $track = $tracks[$number - 1] ?? null;
            if ($track === null || !self::isIn($packet, $track, $end)) {
                return;
            }
            $left = $packet['length'] === null || $packet['length'] <= 0.0 ? null : $packet['length'];
            $left = $left === null || $end === null ? $left : min($left, $end - $packet['at']);
            $write(self::cluster(max(0, (int) round(($packet['at'] - $start) * 1000)), self::block($track['number'], $packet['data'], $left, $packet['besides']))['bytes']);
        });
        if ($read->isFailure()) {
            return $read;
        }
        foreach ($atCuts->getValue() as $cluster) {
            if ($cluster['time'] > 0) {
                $write($cluster['bytes']);
            }
        }

        return Result::success('', LogLevel::Debug);
    }

    /**
     * Whether a packet starts within the part.
     *
     * @param array{at: float, ...} $packet
     * @param array{from: float|null, ...} $track
     */
    private static function isIn(array $packet, array $track, ?float $end): bool
    {
        return ($track['from'] === null || !self::isBefore($packet, $track['from'])) && ($end === null || self::isBefore($packet, $end));
    }

    /**
     * How long a line is shown, in seconds, or 0 for a picture that names no length. The length of a VobSub
     * picture in an MP4 runs to the next one, whenever the picture itself says that it is cleared.
     *
     * @param array{length: float|null, data: string, ...} $packet
     */
    private static function shownFor(array $packet, string $codec): float
    {
        $own = $codec === self::VOBSUB ? VobSubCutter::shownFor($packet['data']) : null;

        return min($packet['length'] ?? 0.0, $own === null ? INF : $own / 1000);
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
        $shown = $this->shownAtCuts($path, $tracks, null);
        if ($shown->isFailure()) {
            return $shown;
        }
        $pictures = [];
        foreach ($shown->getValue() as $position => ['lines' => $lines]) {
            foreach ($lines as $line) {
                $pictures[$position] = ['was' => $line['was'], 'becomes' => $line['data']];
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
     * What each track shows at the cuts: the lines on the screen at the cut that starts the part, each with
     * what is left of it in seconds and what it was in the source, and the packet that clears a PGS or a
     * DVB picture at the cut that ends it, or null where none is on the screen. Each packet is read and let go,
     * because the PGS tracks of a disc can hold hundreds of megabytes together.
     *
     * @param list<array{number: int, codec: string, from: float|null}> $tracks
     * @return Result<list<array{lines: list<array{data: string, left: float|null, besides: string, was: string}>, empty: string|null}>>
     */
    private function shownAtCuts(string $path, array $tracks, ?float $end): Result
    {
        $lines = array_fill(0, count($tracks), []);
        $leansBack = $shows = $followed = $composition = $windows = [];
        $pages = array_map(static fn(array $track): ?DvbPagesAtCuts => $track['codec'] === self::DVB ? new DvbPagesAtCuts() : null, $tracks);
        $read = $this->eachPacket($path, function (int $number, array $packet) use ($tracks, $end, $pages, &$lines, &$leansBack, &$shows, &$followed, &$composition, &$windows): void {
            $position = $number - 1;
            $track = $tracks[$position] ?? null;
            if ($track === null) {
                return;
            }
            $isBeforeThePart = $track['from'] !== null && self::isBefore($packet, $track['from']);
            if (isset($pages[$position])) {
                $pages[$position]->take($packet, $isBeforeThePart, $end !== null && self::isBefore($packet, $end));
            } elseif ($track['codec'] === self::PGS) {
                $composed = self::segment($packet['data'], self::PGS_COMPOSITION);
                if ($isBeforeThePart) {
                    // The sets since the last one that carries every palette and picture it shows draw the screen.
                    $lines[$position] = $composed !== null && self::refreshes($composed) ? [] : $lines[$position];
                    $lines[$position][] = ['data' => $packet['data'], 'left' => null, 'besides' => '', 'was' => $packet['data']];
                    $shows[$position] = $composed === null ? $shows[$position] ?? false : self::pictures($composed) > 0;
                } elseif (!isset($followed[$position])) {
                    $followed[$position] = true;
                    $leansBack[$position] = $composed !== null && !self::refreshes($composed);
                }
                if ($end !== null && self::isBefore($packet, $end)) {
                    $composition[$position] = $composed ?? $composition[$position] ?? null;
                    $windows[$position] = self::segment($packet['data'], self::PGS_WINDOWS) ?? $windows[$position] ?? null;
                }
            } elseif ($isBeforeThePart) {
                $line = $track['codec'] === self::VOBSUB ? self::vobSubAt($packet, (float) $track['from']) : self::lineAt($packet, (float) $track['from']);
                // Several lines of text can be shown at once, and a VobSub picture replaces the one before it.
                $kept = $track['codec'] === self::VOBSUB ? [] : $lines[$position];
                $lines[$position] = $line === null ? $kept : [...$kept, $line];
            }
        });
        if ($read->isFailure()) {
            return $read;
        }
        $shown = [];
        foreach ($tracks as $position => $track) {
            $page = $pages[$position] ?? null;
            if ($page !== null) {
                $shown[] = ['lines' => $track['from'] === null ? [] : $page->shownFrom($track['from']), 'empty' => $end === null ? null : $page->clearedAt($end)];
                continue;
            }
            $isDrawn = $track['codec'] !== self::PGS || ($shows[$position] ?? false) || ($leansBack[$position] ?? false);
            $shown[] = ['lines' => $isDrawn ? $lines[$position] : [], 'empty' => self::emptyPicture($composition[$position] ?? null, $windows[$position] ?? null)];
        }

        return Result::successWithArray($shown, '', LogLevel::Debug);
    }

    /**
     * A line of text, which carries its own length, as it is shown from `$from` on, or null when it has ended by then.
     *
     * @param array{at: float, length: float|null, data: string, besides: string} $packet
     * @return array{data: string, left: float, besides: string, was: string}|null
     */
    private static function lineAt(array $packet, float $from): ?array
    {
        $left = $packet['at'] + ($packet['length'] ?? 0.0) - $from;

        return $left < 0.001 ? null : ['data' => $packet['data'], 'left' => $left, 'besides' => $packet['besides'], 'was' => $packet['data']];
    }

    /**
     * A VobSub picture as it is shown from `$from` on, or null when it was cleared by then. A picture holds the
     * time it is cleared at itself, counted from the time it is shown, so that is brought forward by as long
     * as it had been shown.
     *
     * @param array{at: float, length: float|null, data: string, besides: string} $packet
     * @return array{data: string, left: float, besides: string, was: string}|null
     */
    private static function vobSubAt(array $packet, float $from): ?array
    {
        $own = VobSubCutter::shownFor($packet['data']);
        $lengths = array_filter([$own === null ? null : $own / 1000, $packet['length']], static fn(?float $length): bool => $length !== null);
        $shown = $from - $packet['at'];
        $left = $lengths === [] ? 0.0 : min($lengths) - $shown;

        return $left < 0.001 ? null : ['data' => VobSubCutter::shownAlready($packet['data'], (int) round($shown * 1000)), 'left' => $left, 'besides' => $packet['besides'], 'was' => $packet['data']];
    }

    /**
     * The display set that clears the screen after the PGS composition `$composition`, or null when it shows
     * no picture: the composition without its pictures, and the windows they were drawn in.
     */
    private static function emptyPicture(?string $composition, ?string $windows): ?string
    {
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
     * Gives `$take` every packet of the file of the lines, in the order they are stored, by the number of its
     * track, with its time and its length in seconds, and what its block group holds besides, such as the
     * settings of a WebVTT line.
     *
     * @param \Closure(int, array{at: float, length: float|null, data: string, besides: string}): void $take
     * @return Result<null>
     */
    private function eachPacket(string $path, \Closure $take): Result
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
                $problem = $cluster === null || strlen($cluster) !== $header['size'] || !self::packetsOf($cluster, $take) ? self::UNREAD : null;
            }
            $at += $header['length'] + $header['size'];
        }
        fclose($handle);

        return $problem === null ? Result::success('', LogLevel::Debug) : self::unread($path, $problem);
    }

    /**
     * Gives `$take` the packets of one cluster, and answers whether each of its blocks could be read.
     *
     * @param \Closure(int, array{at: float, length: float|null, data: string, besides: string}): void $take
     */
    private static function packetsOf(string $cluster, \Closure $take): bool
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
            $take($header['track'], [
                'at' => (float) ($time + $header['offset']) / (1000 * self::FINER),
                'length' => $length,
                'data' => substr($block, $header['headerBytes']),
                'besides' => $besides,
            ]);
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
