<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Ocr;

/**
 * Reads the cues of a DVB subtitle track, the picture subtitles of a television recording, as
 * FFmpeg copies the track alone into an MPEG transport stream, and draws each one on black, as
 * {@see PgsReader} draws a Blu-ray cue.
 *
 * The transport stream is a run of 188-byte packets. Its program map names the subtitle's packet
 * id and, in a subtitling descriptor, the page that composes the subtitle and the page whose
 * objects and colors other pages share. Each PES packet of the subtitle carries a presentation
 * time and a display set of segments, which ETSI EN 300 743 defines: a page composition lists the
 * regions shown and where, and how many seconds the page may show; a region composition gives a
 * region's size, its bits a pixel, its color table, and the objects drawn in it; a color table
 * gives colors as Y, Cr, Cb, and transparency; an object holds a run-length coded picture of 2,
 * 4, or 8 bits a pixel, its even and odd lines coded apart; and a display definition gives the
 * frame's size, 720 by 576 when the track names none. Regions, objects, and colors last from one
 * display set to the next until a page composition starts afresh. A display set whose regions
 * show something starts a cue, the next display set ends it, and the cue shows no longer than the
 * page's time out. A display set that shows the same picture again, as a broadcaster sends a page
 * at each acquisition point, or the same pixels in other colors, as a fade does, continues the cue,
 * and its time out runs from that display set, as a set top box counts it. A recording starts
 * between two acquisition points, so its first pages may name a color table the broadcaster sent
 * before the recording began. The reader walks the stream once for the first color table of each
 * id before it draws, and draws such a page in that table, the broadcaster's own colors, rather
 * than in the default table's gray, which Tesseract cannot read.
 *
 * Every pixel is turned into gray with BT.601's colors, which standard definition television
 * uses, and Leptonica's luminance weights, times its opacity, and the cue is cropped to what it
 * shows, so Tesseract reads it as it reads a Blu-ray or DVD cue.
 *
 * The bytes come from a person's recording, which may be damaged, so the reader never draws more
 * than the track says: a region larger than the frame, or one that would make the regions together
 * larger than two frames, is not kept; a line of an object never grows past its region; a PES
 * packet holds at most a megabyte; and the reader moves forward by at least one byte at every
 * step, so it ends on any input.
 */
final class DvbSubReader
{
    /** @var array<int, array<int, array{0: int, 1: int, 2: int, 3: int, 4: int}>> The default color table of each depth, built once. */
    private static array $defaultTables = [];

    private const int PACKET = 188;

    private const int PAGE_COMPOSITION = 0x10;
    private const int REGION_COMPOSITION = 0x11;
    private const int COLOR_TABLE = 0x12;
    private const int OBJECT = 0x13;
    private const int DISPLAY_DEFINITION = 0x14;
    private const int END_OF_DISPLAY_SET = 0x80;

    /** The frame of a track that names none, which every standard definition broadcast uses. */
    private const array DEFAULT_FRAME = [720, 576];

    /** The largest frame a display definition may name, larger than any broadcast's. */
    private const int LARGEST_FRAME = 4096;

    /** The longest PES packet kept, far more than a display set of a full frame needs. */
    private const int LARGEST_PES = 1 << 20;

    /** A cue whose page gives no time out shows until the next display set, but no longer than this. */
    private const int LONGEST_OPEN_CUE_MS = 10_000;

    /** The 2-bit and 4-bit codes an object maps to a deeper region's codes when it gives no table of its own. */
    private const array TWO_TO_FOUR = [0, 7, 8, 15];
    private const array TWO_TO_EIGHT = [0x00, 0x77, 0x88, 0xFF];

    /** @var array{0: int, 1: int} The frame's width and height. */
    private array $frame = self::DEFAULT_FRAME;

    /** @var list<array{0: int, 1: int, 2: int}> Each region the page shows, with its left edge and top. */
    private array $page = [];

    /** The seconds the page may show, from its last page composition. */
    private int $timeout = 0;

    /**
     * @var array<int, array{width: int, height: int, depth: int, table: int, pixels: string, objects: list<array{0: int, 1: int, 2: int}>}>
     *     Each region by its id: its size, its bits a pixel, its color table, its pixels as codes, and the objects drawn in it.
     */
    private array $regions = [];

    /** @var array<int, array<int, array<int, array{0: int, 1: int, 2: int, 3: int, 4: int}>>> Gray, opacity, red, green, and blue by table, bits a pixel, and code. */
    private array $tables = [];

    /**
     * @var array<int, array<int, array<int, array{0: int, 1: int, 2: int, 3: int, 4: int}>>> The first color of each code the track sends
     *     in each table, which a page drawn before its table came shows, as {@see $tables} holds them.
     */
    private array $firstTables = [];

    /** Whether the reader walks the stream only for its first color tables, before it draws anything. */
    private bool $collectingTables = false;

    /** @var list<PictureCue> */
    private array $cues = [];

    private ?PictureCue $shown = null;

    private int $shownFor = 0;

    /** Where the shown cue's regions are and which pixel codes they hold, whatever their colors. */
    private string $shownCodes = '';

    /** The time of a display set whose page composition came and whose picture is not drawn yet. */
    private ?int $pending = null;

    /** What each cue keeps of its picture. */
    private CuePictures $pictures;

    /** Where the PES packet read now starts and ends, and where the last one starts that sends everything again. */
    private int $packetAt = 0;
    private int $packetEnd = 0;
    private int $fresh = 0;

    /**
     * Every cue of the track, or why the stream could not be read.
     *
     * @param null|CuePictures $pictures What each cue keeps of its picture, the gray one when it is null.
     * @return list<PictureCue>|string
     */
    public function read(string $ts, ?CuePictures $pictures = null): array|string
    {
        $this->pictures = $pictures ?? CuePictures::gray();
        $this->packetAt = 0;
        $this->packetEnd = 0;
        $this->fresh = 0;
        $at = self::sync($ts, 0);
        if ($at === null) {
            return 'it is not an MPEG transport stream';
        }
        $this->firstTables = [];
        $this->collectingTables = true;
        $this->walk($ts, $at);
        $this->collectingTables = false;
        $this->frame = self::DEFAULT_FRAME;
        $this->page = [];
        $this->timeout = 0;
        $this->regions = [];
        $this->tables = [];
        $this->cues = [];
        $this->shown = null;
        $this->shownCodes = '';
        $this->pending = null;
        $this->walk($ts, $at);
        if ($this->pending !== null) {
            $this->draw($this->pending);
        }
        if ($this->shown !== null) {
            $this->cues[] = $this->shown->endingAt($this->shown->startMs + $this->shownFor);
            $this->shown = null;
        }
        // The reader lives as long as its process, which is the server's, so it lets go of what it read.
        $cues = $this->cues;
        [$this->cues, $this->regions, $this->tables, $this->firstTables] = [[], [], [], []];

        return $cues;
    }

    /**
     * Reads every packet of the stream from its first one at `$at`, and hands each PES packet of the
     * subtitle to {@see displaySets()}.
     */
    private function walk(string $ts, int $at): void
    {
        $length = strlen($ts);
        $pmtPid = null;
        $subtitlePid = null;
        /** @var array{0: int, 1: int}|null $pages the composition page and the shared page */
        $pages = null;
        $pes = null;
        $pesAt = 0;
        $pesPid = null;
        $pesTime = 0;
        $lastPts = null;
        $clock = 0;
        while ($at + self::PACKET <= $length) {
            if ($ts[$at] !== 'G') {
                $next = self::sync($ts, $at + 1);
                if ($next === null) {
                    break;
                }
                $at = $next;
                continue;
            }
            $flags = ord($ts[$at + 1]);
            $start = ($flags & 0x40) !== 0;
            $pid = (($flags & 0x1F) << 8) | ord($ts[$at + 2]);
            $control = (ord($ts[$at + 3]) >> 4) & 3;
            $payloadAt = $at + 4;
            if (($control & 2) !== 0) {
                $payloadAt += 1 + ord($ts[$at + 4]);
            }
            $packetAt = $at;
            $packetEnd = $at + self::PACKET;
            $at = $packetEnd;
            if (($control & 1) === 0 || $payloadAt >= $packetEnd) {
                continue;
            }
            $payload = substr($ts, $payloadAt, $packetEnd - $payloadAt);
            if ($pid === 0) {
                if ($start && $pmtPid === null) {
                    $pmtPid = self::programMapPid($payload);
                }
                continue;
            }
            if ($pid === $pmtPid) {
                if ($start && $subtitlePid === null) {
                    [$subtitlePid, $pages] = self::subtitleStream($payload);
                }
                continue;
            }
            if ($subtitlePid !== null && $pid !== $subtitlePid) {
                continue;
            }
            if ($start) {
                if ($pes !== null) {
                    [$this->packetAt, $this->packetEnd] = [$pesAt, $packetAt];
                    $this->displaySets($pes, $pesTime, $pages);
                }
                $pes = null;
                if (strlen($payload) < 9 || !str_starts_with($payload, "\x00\x00\x01") || ord($payload[3]) !== 0xBD) {
                    continue;
                }
                if ($pesPid !== null && $pid !== $pesPid) {
                    continue;
                }
                $pesPid = $pid;
                $headerLength = ord($payload[8]);
                if ((ord($payload[7]) & 0x80) !== 0 && $headerLength >= 5 && strlen($payload) >= 14) {
                    $pts = self::pts(substr($payload, 9, 5));
                    $clock = $lastPts === null ? $pts : $clock + self::step($lastPts, $pts);
                    $lastPts = $pts;
                    $pesTime = intdiv(max(0, $clock), 90);
                }
                $pes = substr($payload, 9 + $headerLength);
                $pesAt = $packetAt;
            } elseif ($pes !== null && $pid === $pesPid && strlen($pes) < self::LARGEST_PES) {
                $pes .= $payload;
            }
        }
        if ($pes !== null) {
            [$this->packetAt, $this->packetEnd] = [$pesAt, $length];
            $this->displaySets($pes, $pesTime, $pages);
        }
    }

    /**
     * How many bytes at the start of the stream name its subtitle track, which a part cut out of the stream
     * needs before it to be read, or 0 when nothing there does.
     */
    public static function headerLength(string $ts): int
    {
        $at = self::sync($ts, 0);
        $pmtPid = null;
        while ($at !== null && $at + self::PACKET <= strlen($ts) && $ts[$at] === 'G') {
            $flags = ord($ts[$at + 1]);
            $pid = (($flags & 0x1F) << 8) | ord($ts[$at + 2]);
            $control = (ord($ts[$at + 3]) >> 4) & 3;
            $payload = substr($ts, $at + 4 + (($control & 2) !== 0 ? 1 + ord($ts[$at + 4]) : 0), self::PACKET);
            $at += self::PACKET;
            if (($flags & 0x40) === 0 || $payload === '') {
                continue;
            }
            if ($pid === 0) {
                $pmtPid ??= self::programMapPid($payload);
            } elseif ($pid === $pmtPid) {
                return self::subtitleStream($payload)[0] === null ? 0 : $at;
            } elseif (str_starts_with($payload, "\x00\x00\x01")) {
                return 0;
            }
        }

        return 0;
    }

    /**
     * Where a packet starts at or after `$from`: a sync byte with another one a packet later, or at
     * the stream's last packet.
     */
    private static function sync(string $ts, int $from): ?int
    {
        $length = strlen($ts);
        for ($at = $from; $at + self::PACKET <= $length; $at++) {
            $at = strpos($ts, 'G', $at);
            if ($at === false || $at + self::PACKET > $length) {
                return null;
            }
            if ($at + self::PACKET === $length || $ts[$at + self::PACKET] === 'G') {
                return $at;
            }
        }

        return null;
    }

    /** The packet id of the first program's map, from the program association table. */
    private static function programMapPid(string $payload): ?int
    {
        $section = substr($payload, 1 + ord($payload[0]));
        if (strlen($section) < 12 || ord($section[0]) !== 0x00) {
            return null;
        }
        $end = min(strlen($section), 3 + (((ord($section[1]) & 0x0F) << 8) | ord($section[2]))) - 4;
        for ($at = 8; $at + 4 <= $end; $at += 4) {
            $program = (ord($section[$at]) << 8) | ord($section[$at + 1]);
            if ($program !== 0) {
                return ((ord($section[$at + 2]) & 0x1F) << 8) | ord($section[$at + 3]);
            }
        }

        return null;
    }

    /**
     * The packet id of the subtitle stream the program map names, and the composition and shared
     * pages its subtitling descriptor gives, or nulls when it names none.
     *
     * @return array{0: ?int, 1: ?array{0: int, 1: int}}
     */
    private static function subtitleStream(string $payload): array
    {
        $section = substr($payload, 1 + ord($payload[0]));
        if (strlen($section) < 16 || ord($section[0]) !== 0x02) {
            return [null, null];
        }
        $end = min(strlen($section), 3 + (((ord($section[1]) & 0x0F) << 8) | ord($section[2]))) - 4;
        $at = 12 + (((ord($section[10]) & 0x0F) << 8) | ord($section[11]));
        $candidate = null;
        while ($at + 5 <= $end) {
            $type = ord($section[$at]);
            $pid = ((ord($section[$at + 1]) & 0x1F) << 8) | ord($section[$at + 2]);
            $infoEnd = min($end, $at + 5 + (((ord($section[$at + 3]) & 0x0F) << 8) | ord($section[$at + 4])));
            for ($d = $at + 5; $d + 2 <= $infoEnd; $d += 2 + ord($section[$d + 1])) {
                if (ord($section[$d]) === 0x59 && ord($section[$d + 1]) >= 8 && $d + 10 <= $infoEnd) {
                    return [$pid, [
                        (ord($section[$d + 6]) << 8) | ord($section[$d + 7]),
                        (ord($section[$d + 8]) << 8) | ord($section[$d + 9]),
                    ]];
                }
            }
            if ($type === 0x06 && $candidate === null) {
                $candidate = $pid;
            }
            $at = $infoEnd;
        }

        return [$candidate, null];
    }

    /**
     * The ticks from one presentation time to the next on a clock of 33 bits, which wraps after
     * about 26.5 hours: forward across the wrap, and back where the time steps back, as across
     * zero when a copy that keeps a track's times writes one just before the start as the clock's
     * last ticks. A step of more than half the clock is the other way round.
     */
    private static function step(int $from, int $to): int
    {
        $ticks = ($to - $from) & ((1 << 33) - 1);

        return $ticks >= 1 << 32 ? $ticks - (1 << 33) : $ticks;
    }

    /** A PES presentation time, 33 bits in five bytes, in 90 kHz ticks. */
    private static function pts(string $bytes): int
    {
        return (((ord($bytes[0]) >> 1) & 0x07) << 30) | (ord($bytes[1]) << 22) | ((ord($bytes[2]) >> 1) << 15)
            | (ord($bytes[3]) << 7) | (ord($bytes[4]) >> 1);
    }

    /**
     * The segments of one PES packet. Only the composition page and the shared page are read, and
     * the first page that composes a picture is the composition page when the stream names none.
     *
     * @param array{0: int, 1: int}|null $pages
     */
    private function displaySets(string $data, int $time, ?array &$pages): void
    {
        $at = str_starts_with($data, "\x20\x00") ? 2 : 0;
        $length = strlen($data);
        while ($at + 6 <= $length && ord($data[$at]) === 0x0F) {
            $type = ord($data[$at + 1]);
            $page = (ord($data[$at + 2]) << 8) | ord($data[$at + 3]);
            $size = (ord($data[$at + 4]) << 8) | ord($data[$at + 5]);
            if ($at + 6 + $size > $length) {
                break;
            }
            $body = substr($data, $at + 6, $size);
            $at += 6 + $size;
            if ($pages === null && $type === self::PAGE_COMPOSITION) {
                $pages = [$page, $page];
            }
            if ($pages !== null && $page !== $pages[0] && $page !== $pages[1]) {
                continue;
            }
            if ($this->collectingTables) {
                if ($type === self::COLOR_TABLE) {
                    $this->colorTable($body);
                }
                continue;
            }
            match ($type) {
                self::PAGE_COMPOSITION => $this->pageComposition($body, $time),
                self::REGION_COMPOSITION => $this->regionComposition($body),
                self::COLOR_TABLE => $this->colorTable($body),
                self::OBJECT => $this->object($body),
                self::DISPLAY_DEFINITION => $this->displayDefinition($body),
                self::END_OF_DISPLAY_SET => $this->endOfDisplaySet(),
                default => null,
            };
        }
        if ($this->pending !== null) {
            $this->draw($this->pending);
            $this->pending = null;
        }
    }

    private function pageComposition(string $body, int $time): void
    {
        if (strlen($body) < 2) {
            return;
        }
        if ($this->pending !== null) {
            $this->draw($this->pending);
        }
        $this->timeout = ord($body[0]);
        $state = (ord($body[1]) >> 2) & 3;
        if ($state !== 0) {
            // An acquisition point or a mode change sends everything again, so nothing earlier stays.
            $this->regions = [];
            $this->tables = [];
            $this->fresh = $this->packetAt;
        }
        $this->page = [];
        for ($at = 2; $at + 6 <= strlen($body); $at += 6) {
            $this->page[] = [
                ord($body[$at]),
                (ord($body[$at + 2]) << 8) | ord($body[$at + 3]),
                (ord($body[$at + 4]) << 8) | ord($body[$at + 5]),
            ];
        }
        $this->pending = $time;
    }

    private function regionComposition(string $body): void
    {
        if (strlen($body) < 10) {
            return;
        }
        $id = ord($body[0]);
        $fill = (ord($body[1]) & 0x08) !== 0;
        $width = (ord($body[2]) << 8) | ord($body[3]);
        $height = (ord($body[4]) << 8) | ord($body[5]);
        $depth = match ((ord($body[6]) >> 2) & 7) {
            1 => 2,
            2 => 4,
            default => 8,
        };
        $table = ord($body[7]);
        $background = match ($depth) {
            2 => (ord($body[9]) >> 2) & 3,
            4 => ord($body[9]) >> 4,
            default => ord($body[8]),
        };
        if ($width === 0 || $height === 0 || $width > $this->frame[0] || $height > $this->frame[1]) {
            unset($this->regions[$id]);

            return;
        }
        $others = 0;
        foreach ($this->regions as $other => $region) {
            if ($other !== $id) {
                $others += $region['width'] * $region['height'];
            }
        }
        if ($others + $width * $height > 2 * $this->frame[0] * $this->frame[1]) {
            unset($this->regions[$id]);

            return;
        }
        $old = $this->regions[$id] ?? null;
        $pixels = $old !== null && !$fill && $old['width'] === $width && $old['height'] === $height
            ? $old['pixels']
            : str_repeat(self::byte($fill ? $background : 0), $width * $height);
        $objects = [];
        for ($at = 10; $at + 6 <= strlen($body);) {
            $kind = ord($body[$at + 2]) >> 6;
            $objects[] = [
                (ord($body[$at]) << 8) | ord($body[$at + 1]),
                ((ord($body[$at + 2]) & 0x0F) << 8) | ord($body[$at + 3]),
                ((ord($body[$at + 4]) & 0x0F) << 8) | ord($body[$at + 5]),
            ];
            $at += $kind === 1 || $kind === 2 ? 8 : 6;
        }
        $this->regions[$id] = ['width' => $width, 'height' => $height, 'depth' => $depth, 'table' => $table, 'pixels' => $pixels, 'objects' => $objects];
    }

    private function colorTable(string $body): void
    {
        if (strlen($body) < 2) {
            return;
        }
        $id = ord($body[0]);
        $length = strlen($body);
        for ($at = 2; $at + 2 <= $length;) {
            $entry = ord($body[$at]);
            $flags = ord($body[$at + 1]);
            if (($flags & 1) !== 0) {
                if ($at + 6 > $length) {
                    break;
                }
                [$y, $cr, $cb, $t] = [ord($body[$at + 2]), ord($body[$at + 3]), ord($body[$at + 4]), ord($body[$at + 5])];
                $at += 6;
            } else {
                if ($at + 4 > $length) {
                    break;
                }
                $first = ord($body[$at + 2]);
                $second = ord($body[$at + 3]);
                $y = $first & 0xFC;
                $cr = ((($first & 3) << 2) | (($second >> 6) & 3)) << 4;
                $cb = ($second << 2) & 0xF0;
                $t = ($second << 6) & 0xC0;
                $at += 4;
            }
            $color = self::gray($y, $cr, $cb, $y === 0 ? 0 : 255 - $t);
            foreach ([2 => 0x80, 4 => 0x40, 8 => 0x20] as $depth => $bit) {
                if (($flags & $bit) === 0 || $entry >= (1 << $depth)) {
                    continue;
                }
                if ($this->collectingTables) {
                    $this->firstTables[$id][$depth][$entry] ??= $color;
                } else {
                    $this->tables[$id][$depth][$entry] = $color;
                }
            }
        }
    }

    private function object(string $body): void
    {
        if (strlen($body) < 7) {
            return;
        }
        $id = (ord($body[0]) << 8) | ord($body[1]);
        // Only pixels are drawn: an object of characters, which no broadcaster is known to send, has no picture.
        if (((ord($body[2]) >> 2) & 3) !== 0) {
            return;
        }
        $nonModifying = (ord($body[2]) & 0x02) !== 0;
        $topLength = (ord($body[3]) << 8) | ord($body[4]);
        $bottomLength = (ord($body[5]) << 8) | ord($body[6]);
        $top = substr($body, 7, $topLength);
        $bottom = $bottomLength > 0 ? substr($body, 7 + $topLength, $bottomLength) : $top;
        foreach ($this->regions as $regionId => $region) {
            foreach ($region['objects'] as [$objectId, $x, $y]) {
                if ($objectId !== $id) {
                    continue;
                }
                $pixels = $this->regions[$regionId]['pixels'];
                $pixels = self::field($pixels, $region, $top, $x, $y, $nonModifying);
                $pixels = self::field($pixels, $region, $bottom, $x, $y + 1, $nonModifying);
                $this->regions[$regionId]['pixels'] = $pixels;
            }
        }
    }

    private function displayDefinition(string $body): void
    {
        if (strlen($body) < 5) {
            return;
        }
        $this->frame = [
            min(self::LARGEST_FRAME, ((ord($body[1]) << 8) | ord($body[2])) + 1),
            min(self::LARGEST_FRAME, ((ord($body[3]) << 8) | ord($body[4])) + 1),
        ];
    }

    private function endOfDisplaySet(): void
    {
        if ($this->pending !== null) {
            $this->draw($this->pending);
            $this->pending = null;
        }
    }

    /**
     * Draws the page at `$time`: the cue shown until then ends, and the regions the page shows,
     * when any pixel of them shows, start the next cue. The same picture drawn again, or the same
     * pixel codes in other colors, continues the cue shown, as long as its time out has not passed,
     * and gives it the time out of this display set.
     */
    private function draw(int $time): void
    {
        $this->pending = null;
        $parts = [];
        $colored = [];
        $codes = '';
        $from = $this->fresh;
        foreach ($this->page as [$id, $x, $y]) {
            $region = $this->regions[$id] ?? null;
            if ($region === null || $x + $region['width'] > $this->frame[0] || $y + $region['height'] > $this->frame[1]) {
                continue;
            }
            $palette = ($this->tables[$region['table']][$region['depth']] ?? $this->firstTables[$region['table']][$region['depth']] ?? [])
                + self::defaultTable($region['depth']);
            if (!isset($this->tables[$region['table']][$region['depth']]) && isset($this->firstTables[$region['table']][$region['depth']])) {
                // Its colors come later in the stream, so the picture needs all of it.
                $from = -1;
            }
            $colored[] = [$region['pixels'], $palette];
            [$all, $grayMap, $opaqueMap] = PictureCanvas::maps($palette);
            $parts[] = [$x, $y, $region['width'], $region['height'], strtr($region['pixels'], $all, $grayMap), strtr($region['pixels'], $all, $opaqueMap)];
            $codes .= pack('NNNN', $x, $y, $region['width'], $region['height']) . md5($region['pixels'], true);
        }
        $cue = PictureCanvas::cue($time, $time + 1, $parts, $this->pictures->colors ? $colored : null);
        $cue = $cue === null ? null : $this->pictures->keep($cue->drawnFrom($from, $this->packetEnd));
        $showsFor = $this->timeout > 0 ? $this->timeout * 1000 : self::LONGEST_OPEN_CUE_MS;
        if ($this->shown !== null) {
            $end = min($time, $this->shown->startMs + $this->shownFor);
            if ($cue !== null && $end === $time && ($codes === $this->shownCodes || $this->shown->samePicture($cue))) {
                $this->shownFor = $time - $this->shown->startMs + $showsFor;

                return;
            }
            $this->cues[] = $this->shown->endingAt(max($end, $this->shown->startMs + 1));
            $this->shown = null;
        }
        if ($cue === null) {
            return;
        }
        $previous = $this->cues === [] ? null : $this->cues[array_key_last($this->cues)];
        if ($previous !== null && abs($previous->endMs - $time) < 50 && $previous->samePicture($cue)) {
            array_pop($this->cues);
            $cue = $cue->shownBetween($previous->startMs, $time + 1);
        }
        $this->shown = $cue;
        $this->shownCodes = $codes;
        $this->shownFor = $showsFor;
    }

    /**
     * One field of an object drawn into its region's pixels, from the object's left edge `$x` and
     * line `$y`, every other line: strings of 2, 4, or 8-bit codes, each ending in a code that
     * ends it, tables that map a shallower code to the region's depth, and a code that ends a line.
     * A line stops at the region's right edge and the field at its bottom.
     *
     * @param array{width: int, height: int, depth: int, table: int, pixels: string, objects: list<array{0: int, 1: int, 2: int}>} $region
     */
    private static function field(string $pixels, array $region, string $data, int $x, int $y, bool $nonModifying): string
    {
        $width = $region['width'];
        $depth = $region['depth'];
        $twoToFour = self::TWO_TO_FOUR;
        $twoToEight = self::TWO_TO_EIGHT;
        $fourToEight = range(0, 0xFF, 0x11);
        $row = '';
        $at = 0;
        $length = strlen($data);
        $room = max(0, $width - $x);
        while ($at < $length && $y < $region['height']) {
            $type = ord($data[$at++]);
            if ($type === 0x10 || $type === 0x11 || $type === 0x12) {
                $bits = match ($type) {
                    0x10 => 2,
                    0x11 => 4,
                    default => 8,
                };
                [$codes, $at] = self::codes($data, $at, $bits, max(0, $room - strlen($row)));
                $map = match (true) {
                    $bits === 2 && $depth === 4 => $twoToFour,
                    $bits === 2 && $depth === 8 => $twoToEight,
                    $bits === 4 && $depth === 8 => $fourToEight,
                    default => null,
                };
                if ($map !== null) {
                    $codes = strtr($codes, substr(self::identity(), 0, count($map)), implode('', array_map(self::byte(...), $map)));
                } elseif ($bits > $depth) {
                    $codes = strtr($codes, self::identity(), self::shallower($bits, $depth));
                }
                $row .= $codes;
            } elseif ($type === 0x20 && $at + 2 <= $length) {
                $twoToFour = [ord($data[$at]) >> 4, ord($data[$at]) & 0x0F, ord($data[$at + 1]) >> 4, ord($data[$at + 1]) & 0x0F];
                $at += 2;
            } elseif ($type === 0x21 && $at + 4 <= $length) {
                $twoToEight = array_map('ord', str_split(substr($data, $at, 4)));
                $at += 4;
            } elseif ($type === 0x22 && $at + 16 <= $length) {
                $fourToEight = array_map('ord', str_split(substr($data, $at, 16)));
                $at += 16;
            } elseif ($type === 0xF0) {
                $pixels = self::line($pixels, $width, $x, $y, $row, $nonModifying);
                $row = '';
                $y += 2;
            } else {
                break;
            }
        }
        if ($row !== '' && $y < $region['height']) {
            $pixels = self::line($pixels, $width, $x, $y, $row, $nonModifying);
        }

        return $pixels;
    }

    /** The region's pixels with one line of codes written from `$x` on line `$y`. */
    private static function line(string $pixels, int $width, int $x, int $y, string $row, bool $nonModifying): string
    {
        $row = substr($row, 0, max(0, $width - $x));
        if ($row === '' || $x >= $width) {
            return $pixels;
        }
        $offset = $y * $width + $x;
        if ($nonModifying) {
            // Code 1 of an object with the non-modifying color flag leaves the pixel under it as it is.
            $under = substr($pixels, $offset, strlen($row));
            for ($i = 0, $n = strlen($row); $i < $n; $i++) {
                if ($row[$i] === "\x01") {
                    $row[$i] = $under[$i];
                }
            }
        }

        return substr_replace($pixels, $row, $offset, strlen($row));
    }

    /**
     * The codes of one pixel string, at most `$room` of them, and where the data goes on: each code
     * a pixel, and runs of one code as EN 300 743 codes them for 2, 4, and 8 bits a pixel. The
     * string ends at its end code, which zeros past the data's end also give, and then at the next
     * whole byte.
     *
     * @return array{0: string, 1: int}
     */
    private static function codes(string $data, int $at, int $bits, int $room): array
    {
        $bit = $at * 8;
        $limit = strlen($data) * 8 + 32;
        $out = '';
        while ($bit < $limit) {
            if ($bits === 2) {
                $code = self::bits($data, $bit, 2);
                if ($code !== 0) {
                    [$run, $color] = [1, $code];
                } elseif (self::bits($data, $bit, 1) === 1) {
                    $run = self::bits($data, $bit, 3) + 3;
                    $color = self::bits($data, $bit, 2);
                } elseif (self::bits($data, $bit, 1) === 1) {
                    [$run, $color] = [1, 0];
                } else {
                    $switch = self::bits($data, $bit, 2);
                    if ($switch === 0) {
                        break;
                    }
                    if ($switch === 1) {
                        [$run, $color] = [2, 0];
                    } elseif ($switch === 2) {
                        $run = self::bits($data, $bit, 4) + 12;
                        $color = self::bits($data, $bit, 2);
                    } else {
                        $run = self::bits($data, $bit, 8) + 29;
                        $color = self::bits($data, $bit, 2);
                    }
                }
            } elseif ($bits === 4) {
                $code = self::bits($data, $bit, 4);
                if ($code !== 0) {
                    [$run, $color] = [1, $code];
                } elseif (self::bits($data, $bit, 1) === 0) {
                    $run = self::bits($data, $bit, 3);
                    if ($run === 0) {
                        break;
                    }
                    [$run, $color] = [$run + 2, 0];
                } elseif (self::bits($data, $bit, 1) === 0) {
                    $run = self::bits($data, $bit, 2) + 4;
                    $color = self::bits($data, $bit, 4);
                } else {
                    $switch = self::bits($data, $bit, 2);
                    if ($switch === 0) {
                        [$run, $color] = [1, 0];
                    } elseif ($switch === 1) {
                        [$run, $color] = [2, 0];
                    } elseif ($switch === 2) {
                        $run = self::bits($data, $bit, 4) + 9;
                        $color = self::bits($data, $bit, 4);
                    } else {
                        $run = self::bits($data, $bit, 8) + 25;
                        $color = self::bits($data, $bit, 4);
                    }
                }
            } else {
                $code = self::bits($data, $bit, 8);
                if ($code !== 0) {
                    [$run, $color] = [1, $code];
                } elseif (strlen($out) >= $room && self::endsALine($data, $bit)) {
                    // FFmpeg ends the string of a full line with the zero byte alone, see endsALine().
                    break;
                } elseif (self::bits($data, $bit, 1) === 0) {
                    $run = self::bits($data, $bit, 7);
                    if ($run === 0) {
                        break;
                    }
                    $color = 0;
                } else {
                    $run = self::bits($data, $bit, 7);
                    $color = self::bits($data, $bit, 8);
                }
            }
            $take = min($run, $room - strlen($out));
            if ($take > 0) {
                $out .= str_repeat(chr($color), $take);
            }
        }

        return [$out, ($bit + 7) >> 3];
    }

    /**
     * Whether the byte at bit `$bit`, after the zero byte of an 8-bit string, is the code that ends a
     * line. EN 300 743 ends an 8-bit string with that zero byte, a zero switch, and seven zero bits,
     * but FFmpeg's DVB encoder writes the zero byte alone before the code that ends the line, which by
     * the standard would be a switch of one and a run of 112 pixels whose color is the next byte. A
     * line already full has no room for such a run, so the string ends at the zero byte there, and a
     * line that follows the standard reads as before.
     */
    private static function endsALine(string $data, int $bit): bool
    {
        return ($bit & 7) === 0 && ($data[$bit >> 3] ?? '') === "\xF0";
    }

    /**
     * The next `$count` bits from bit `$bit` of the data, at most 8, zeros past its end, and the bit after them.
     *
     * @return int<0, 255>
     *
     * @phpstan-impure
     */
    private static function bits(string $data, int &$bit, int $count): int
    {
        $byte = $bit >> 3;
        $word = (ord($data[$byte] ?? "\0") << 16) | (ord($data[$byte + 1] ?? "\0") << 8) | ord($data[$byte + 2] ?? "\0");
        $value = ($word >> (24 - ($bit & 7) - $count)) & ((1 << $count) - 1) & 0xFF;
        $bit += $count;

        return $value;
    }

    private static function identity(): string
    {
        return implode('', array_map(self::byte(...), range(0, 255)));
    }

    /** The low eight bits of a value as one byte, which is how a pixel code or a gray level is stored. */
    private static function byte(int $value): string
    {
        return chr($value & 0xFF);
    }

    /** Each code of `$from` bits as the code of `$to` bits with the same high bits, for a region shallower than its object. */
    private static function shallower(int $from, int $to): string
    {
        return implode('', array_map(static fn(int $code): string => self::byte(($code >> ($from - $to)) & ((1 << $to) - 1)), range(0, 255)));
    }

    /**
     * The colors a region shows where the track sends no color table, as EN 300 743 gives them: a
     * transparent first color, then white, black, and gray for 2 bits a pixel, the eight full and
     * eight half bright colors for 4, and for 8 bits a pixel colors by their bits.
     *
     * @return array<int, array{0: int, 1: int, 2: int, 3: int, 4: int}>
     */
    private static function defaultTable(int $depth): array
    {
        if (isset(self::$defaultTables[$depth])) {
            return self::$defaultTables[$depth];
        }
        $table = [0 => [0, 0, 0, 0, 0]];
        if ($depth === 2) {
            $table[1] = self::rgb(255, 255, 255, 255);
            $table[2] = self::rgb(0, 0, 0, 255);
            $table[3] = self::rgb(127, 127, 127, 255);
        } elseif ($depth === 4) {
            for ($i = 1; $i < 16; $i++) {
                $level = $i < 8 ? 255 : 127;
                $table[$i] = self::rgb(($i & 1) !== 0 ? $level : 0, ($i & 2) !== 0 ? $level : 0, ($i & 4) !== 0 ? $level : 0, 255);
            }
        } else {
            for ($i = 1; $i < 256; $i++) {
                if ($i < 8) {
                    $table[$i] = self::rgb(($i & 1) !== 0 ? 255 : 0, ($i & 2) !== 0 ? 255 : 0, ($i & 4) !== 0 ? 255 : 0, 63);
                    continue;
                }
                $low = static fn(int $one, int $sixteen, int $a, int $b): int => (($i & $one) !== 0 ? $a : 0) + (($i & $sixteen) !== 0 ? $b : 0);
                $table[$i] = match ($i & 0x88) {
                    0x00 => self::rgb($low(1, 0x10, 85, 170), $low(2, 0x20, 85, 170), $low(4, 0x40, 85, 170), 255),
                    0x08 => self::rgb($low(1, 0x10, 85, 170), $low(2, 0x20, 85, 170), $low(4, 0x40, 85, 170), 127),
                    0x80 => self::rgb(127 + $low(1, 0x10, 43, 85), 127 + $low(2, 0x20, 43, 85), 127 + $low(4, 0x40, 43, 85), 255),
                    default => self::rgb($low(1, 0x10, 43, 85), $low(2, 0x20, 43, 85), $low(4, 0x40, 43, 85), 255),
                };
            }
        }

        return self::$defaultTables[$depth] = $table;
    }

    /** @return array{0: int, 1: int, 2: int, 3: int, 4: int} */
    private static function rgb(int $r, int $g, int $b, int $alpha): array
    {
        return [(int) round((0.3 * $r + 0.5 * $g + 0.2 * $b) * $alpha / 255), $alpha, $r, $g, $b];
    }

    /**
     * A color table entry as gray over black and its opacity: BT.601 studio-range Y, Cr, and Cb to
     * RGB, then Leptonica's luminance, times the opacity. The RGB follows.
     *
     * @return array{0: int, 1: int, 2: int, 3: int, 4: int}
     */
    private static function gray(int $y, int $cr, int $cb, int $alpha): array
    {
        $luma = ($y - 16) * 255 / 219;
        $pb = ($cb - 128) * 255 / 224;
        $pr = ($cr - 128) * 255 / 224;
        $r = (int) max(0.0, min(255.0, round($luma + 1.402 * $pr)));
        $g = (int) max(0.0, min(255.0, round($luma - 0.344136 * $pb - 0.714136 * $pr)));
        $b = (int) max(0.0, min(255.0, round($luma + 1.772 * $pb)));

        return self::rgb($r, $g, $b, $alpha);
    }
}
