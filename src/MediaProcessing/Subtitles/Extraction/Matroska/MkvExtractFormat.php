<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Extraction\Matroska;

/**
 * Writes the blocks of one subtitle track into the bytes `mkvextract tracks` writes for its codec, one
 * block at a time, so a track read by the index is the same file a read of the whole video gives and
 * no track is held in memory whole.
 *
 * Each format follows mkvextract's own code, the same in 92.0 and 104.0: `xtr_hdmv_pgs.cpp` for PGS,
 * `xtr_srt_c` and `xtr_ssa_c` in `xtr_textsubs.cpp` for SubRip, SSA, and ASS, and `xtr_vobsub.cpp` for
 * VobSub ({@see MkvExtractVobSub}). A text file starts with the UTF-8 byte order mark mkvextract
 * writes, and every line of a text file and of a VobSub `.idx` file ends as mkvextract's `puts()` ends
 * it where Tabularr runs it ({@see self::puts()}).
 *
 * A writer gives the bytes that start the file, the bytes each block adds, and the bytes that end it.
 * SSA and ASS keep their Dialogue lines until the end, because mkvextract writes them in the order of
 * their ReadOrder, and {@see self::finish()} answers null where that order is not one: two lines of
 * one ReadOrder, which mkvextract's unstable sort puts in an order no other code can promise.
 */
final class MkvExtractFormat
{
    public const string PGS = 'S_HDMV/PGS';

    /** The codecs mkvextract writes as SubRip. */
    public const array SRT_CODECS = ['S_TEXT/UTF8', 'S_TEXT/ASCII'];

    /** The codecs mkvextract writes as SSA or ASS. `S_TEXT/SSA` alone gets the SSA Format line by default. */
    public const array SSA_CODECS = ['S_TEXT/SSA', 'S_TEXT/ASS', 'S_SSA', 'S_ASS'];

    /** The DVD subpicture codec, which mkvextract writes as a `.sub` and an `.idx` file. */
    public const string VOBSUB = 'S_VOBSUB';

    private const string SSA = 'S_TEXT/SSA';

    private const string BOM = "\xEF\xBB\xBF";

    private int $number = 0;

    /** @var array{timestamp: int, text: string}|null a SubRip block that waits for the next one's start */
    private ?array $pending = null;

    /** @var list<string> the Events Format of SSA and ASS, lowercased */
    private array $format = [];

    private int $fieldCount = 1;

    private string $header = '';

    private string $postEvents = '';

    /** @var array<int, string> each SSA or ASS Dialogue line by its ReadOrder */
    private array $lines = [];

    private bool $readOrderRepeats = false;

    private ?MkvExtractVobSub $vobSub = null;

    private function __construct(private readonly string $codecId, private readonly bool $windowsNewlines) {}

    /** Whether the index read takes a track of this codec. */
    public static function takes(string $codecId): bool
    {
        return $codecId === self::PGS || $codecId === self::VOBSUB || self::isText($codecId);
    }

    /**
     * Why a track of a codec the index read takes cannot be written as mkvextract writes it, null
     * when it can. A VobSub track needs a language whose code {@see MkvExtractLanguage} is sure of and
     * an `.idx` header {@see MkvExtractVobSub::writesHeader()} can write.
     */
    public static function problem(MatroskaSubtitleTrack $track): ?string
    {
        if ($track->codecId !== self::VOBSUB) {
            return null;
        }
        if ($track->language === false || $track->languageIetf === false
            || MkvExtractLanguage::idxCode($track->languageIetf, $track->language) === null) {
            return 'the index way does not know the code mkvextract writes for the language of track ' . $track->id;
        }

        return MkvExtractVobSub::writesHeader($track->codecPrivate) ? null : 'the index header of track ' . $track->id . ' holds a byte mkvextract writes in no set way';
    }

    /** Whether the codec is one of the text codecs, whose blocks must be UTF-8 text. */
    public static function isText(string $codecId): bool
    {
        return in_array($codecId, self::SRT_CODECS, true) || in_array($codecId, self::SSA_CODECS, true);
    }

    /**
     * A writer of the track's file, null for a codec this class does not write or a track it cannot
     * write ({@see self::problem()}).
     *
     * @param bool $windowsNewlines whether mkvextract's `puts()` ends a line with a carriage return and
     *     a line feed, as {@see self::windowsNewlines()} says
     */
    public static function for(MatroskaSubtitleTrack $track, bool $windowsNewlines = false): ?self
    {
        if (!self::takes($track->codecId) || self::problem($track) !== null) {
            return null;
        }
        $writer = new self($track->codecId, $windowsNewlines);
        if (in_array($track->codecId, self::SSA_CODECS, true)) {
            $writer->readSsaHeader($track->codecPrivate);
        }
        if ($track->codecId === self::VOBSUB) {
            $writer->vobSub = new MkvExtractVobSub(
                $track->codecPrivate,
                (string) MkvExtractLanguage::idxCode(is_string($track->languageIetf) ? $track->languageIetf : null, is_string($track->language) ? $track->language : null),
                $windowsNewlines,
            );
        }

        return $writer;
    }

    /**
     * Whether mkvextract, run by Tabularr, ends each line it writes with a carriage return and a line
     * feed. Its `puts()` does so on Windows unless its environment sets `MTX_ALWAYS_USE_UNIX_NEWLINES`
     * to 1, and Tabularr runs it with its own environment there, so the value is read from it.
     */
    public static function windowsNewlines(bool $windows, string|false $unixNewlines): bool
    {
        return $windows && $unixNewlines !== '1';
    }

    /**
     * The files mkvextract writes for a track it is told to write to `$named`: that file, or for a
     * VobSub track the `.sub` and the `.idx` file named as `$named` with its extension changed, null
     * when the name is one whose extension mkvtoolnix's versions read differently, a name that starts
     * with its only dot.
     *
     * @param bool $windows whether the path is a Windows path, where a backslash parts folders too
     * @return list<string>|null
     */
    public function files(string $named, bool $windows): ?array
    {
        if ($this->vobSub === null) {
            return [$named];
        }
        $separators = $windows ? '/\\' : '/';
        $nameStart = 0;
        for ($i = strlen($named) - 1; $i >= 0; $i--) {
            if (str_contains($separators, $named[$i])) {
                $nameStart = $i + 1;
                break;
            }
        }
        $dot = strrpos($named, '.', $nameStart);
        if ($dot === $nameStart) {
            return null;
        }
        $stem = $dot === false ? $named : substr($named, 0, $dot);

        return [$stem . '.sub', $stem . '.idx'];
    }

    /**
     * The whole file of a track's blocks, null when it cannot be written as mkvextract writes it.
     *
     * @param list<MatroskaSubtitleFrame> $frames
     */
    public static function write(MatroskaSubtitleTrack $track, array $frames): ?string
    {
        $writer = self::for($track);
        if ($writer === null) {
            return null;
        }
        $out = $writer->start();
        foreach ($frames as $frame) {
            $out .= $writer->frame($frame);
        }
        $end = $writer->finish();

        return $end === null ? null : $out . $end;
    }

    /** The bytes that start the file. */
    public function start(): string
    {
        return match (true) {
            $this->codecId === self::PGS, $this->codecId === self::VOBSUB => '',
            in_array($this->codecId, self::SRT_CODECS, true) => self::BOM,
            default => self::BOM . self::puts($this->header, $this->windowsNewlines),
        };
    }

    /**
     * The bytes a block adds to the file, which SSA and ASS keep until {@see self::finish()}, null
     * when a VobSub block cannot be written as mkvextract writes it ({@see MkvExtractVobSub::frame()}).
     */
    public function frame(MatroskaSubtitleFrame $frame): ?string
    {
        return match (true) {
            $this->codecId === self::PGS => self::pgs($frame),
            $this->vobSub !== null => $this->vobSub->frame($frame),
            in_array($this->codecId, self::SRT_CODECS, true) => $this->srt($frame),
            default => $this->ssa($frame),
        };
    }

    /** The bytes that end the file, null when mkvextract's order of the lines is not one. */
    public function finish(): ?string
    {
        if (!in_array($this->codecId, self::SSA_CODECS, true)) {
            return '';
        }
        if ($this->readOrderRepeats) {
            return null;
        }
        ksort($this->lines, SORT_NUMERIC);
        $out = '';
        foreach ($this->lines as $line) {
            $out .= self::puts($line, $this->windowsNewlines);
        }

        return $out . ($this->postEvents === '' ? '' : self::puts($this->postEvents, $this->windowsNewlines));
    }

    /** The whole `.idx` file of a VobSub track once every block is written, null for every other codec. */
    public function vobSubIndex(): ?string
    {
        return $this->vobSub?->idx();
    }

    /**
     * Each segment of the block behind a ten-byte header: "PG", the time in 90 kHz ticks cut to 32
     * bits, and a decoding time of 0.
     */
    private static function pgs(MatroskaSubtitleFrame $frame): string
    {
        $header = 'PG' . pack('N', intdiv($frame->timestampNs * 9, 100000) & 0xFFFFFFFF) . "\0\0\0\0";
        $out = '';
        $size = strlen($frame->data);
        $offset = 0;
        while ($offset + 3 <= $size) {
            $length = min(((ord($frame->data[$offset + 1]) << 8) | ord($frame->data[$offset + 2])) + 3, $size - $offset);
            $out .= $header . substr($frame->data, $offset, $length);
            $offset += $length;
        }

        return $out;
    }

    /**
     * A numbered entry for the block. A block without a duration lasts until the next block starts,
     * and the last such block is left out, as mkvextract leaves it out.
     */
    private function srt(MatroskaSubtitleFrame $frame): string
    {
        $out = '';
        if ($this->pending !== null && $this->pending['text'] !== '') {
            $out .= $this->srtEntry($this->pending['timestamp'], abs($frame->timestampNs - $this->pending['timestamp']), $this->pending['text']);
        }
        $this->pending = ['timestamp' => $frame->timestampNs, 'text' => str_replace("\r", '', $frame->data)];
        if ($frame->durationNs !== 0 && $this->pending['text'] !== '') {
            $out .= $this->srtEntry($frame->timestampNs, $frame->durationNs, $this->pending['text']);
            $this->pending = null;
        }

        return $out;
    }

    private function srtEntry(int $timestampNs, int $durationNs, string $text): string
    {
        return self::puts(++$this->number . "\n" . self::srtTime(intdiv($timestampNs, 1000000)) . ' --> '
            . self::srtTime(intdiv($timestampNs + $durationNs, 1000000)) . "\n" . $text . "\n\n", $this->windowsNewlines);
    }

    private static function srtTime(int $ms): string
    {
        return sprintf('%02d:%02d:%02d,%03d', intdiv($ms, 3600000), intdiv($ms, 60000) % 60, intdiv($ms, 1000) % 60, $ms % 1000);
    }

    /**
     * The CodecPrivate up to its Events Format line, with the Format line mkvextract adds when it has
     * none, and whatever sections it holds after its Events, which the file ends with.
     */
    private function readSsaHeader(string $codecPrivate): void
    {
        if (str_starts_with($codecPrivate, self::BOM)) {
            $codecPrivate = substr($codecPrivate, 3);
        }
        $nul = strpos($codecPrivate, "\0");
        $header = $nul === false ? $codecPrivate : substr($codecPrivate, 0, $nul);
        $events = strpos($header, '[Events]');
        if ($events === false || !str_contains(substr($header, $events), 'Format:')) {
            $header .= $this->codecId === self::SSA
                ? "\n[Events]\nFormat: Marked, Start, End, Style, Name, MarginL, MarginR, MarginV, Effect, Text\n"
                : "\n[Events]\nFormat: Layer, Start, End, Style, Actor, MarginL, MarginR, MarginV, Effect, Text\n";
        }
        $header = rtrim($header, " \t\r\n\0") . "\n";
        $events = (int) strpos($header, '[Events]');
        $formatAt = (int) strpos($header, 'Format:', $events);
        $lineEnd = (int) strpos($header, "\n", $formatAt);
        $formatLine = strtolower(substr($header, $formatAt + 7, $lineEnd - $formatAt - 7));
        if (!str_contains($formatLine, 'text')) {
            if (str_ends_with($formatLine, "\r")) {
                $formatLine = substr($formatLine, 0, -1);
                $lineEnd--;
            }
            $formatLine .= ',text';
            $header = substr($header, 0, $lineEnd) . ', Text' . substr($header, $lineEnd);
        }
        $this->format = array_map(static fn(string $field): string => trim($field, " \t\r\n\0"), self::split($formatLine, PHP_INT_MAX));
        foreach ($this->format as $field) {
            if ($field !== 'start' && $field !== 'end') {
                $this->fieldCount++;
            }
        }
        $afterEvents = strpos($header, "\n[", (int) strpos($header, '[Events]'));
        if ($afterEvents !== false) {
            $this->postEvents = substr($header, $afterEvents);
            $header = substr($header, 0, $afterEvents + 1);
        }
        $this->header = $header;
    }

    /**
     * Keeps the block's Dialogue line under its ReadOrder. A block whose ReadOrder is no whole number
     * is left out, as mkvextract leaves it out with a warning.
     */
    private function ssa(MatroskaSubtitleFrame $frame): string
    {
        $start = intdiv($frame->timestampNs, 1000000);
        $end = $start + intdiv($frame->durationNs, 1000000);
        $fields = self::split($frame->data, $this->fieldCount);
        while (count($fields) < $this->fieldCount) {
            $fields[] = '';
        }
        if (preg_match('/^[+-]?\d+$/', $fields[0]) !== 1 || strlen(ltrim($fields[0], '+-0')) > 10
            || (int) $fields[0] > 2147483647 || (int) $fields[0] < -2147483648) {
            return '';
        }
        $line = 'Dialogue: ';
        $index = 1;
        foreach ($this->format as $i => $name) {
            if ($i > 0) {
                $line .= ',';
            }
            if ($name === 'marked') {
                $line .= 'Marked=' . ($index < $this->fieldCount && $fields[$index] !== '' ? $fields[$index] : '0');
                $index++;
            } elseif ($name === 'start') {
                $line .= self::ssaTime($start);
            } elseif ($name === 'end') {
                $line .= self::ssaTime($end);
            } elseif ($index < $this->fieldCount) {
                $line .= $fields[$index++];
            }
        }
        $order = (int) $fields[0];
        $this->readOrderRepeats = $this->readOrderRepeats || isset($this->lines[$order]);
        $this->lines[$order] = $line . "\n";

        return '';
    }

    private static function ssaTime(int $ms): string
    {
        return sprintf('%d:%02d:%02d.%02d', intdiv($ms, 3600000), intdiv($ms, 60000) % 60, intdiv($ms, 1000) % 60, intdiv($ms % 1000, 10));
    }

    /**
     * Splits at each comma into at most `$max` parts, the last one holding the rest, as mkvtoolnix's
     * `split()` does: an empty text is one empty part, and a text that ends at a comma ends with one.
     *
     * @return list<string>
     */
    private static function split(string $text, int $max): array
    {
        if ($text === '') {
            return [''];
        }
        $parts = [];
        $consumed = 0;
        $position = strpos($text, ',');
        while ($position !== false && count($parts) + 1 < $max) {
            $parts[] = substr($text, $consumed, $position - $consumed);
            $consumed = $position + 1;
            $position = strpos($text, ',', $consumed);
        }
        $parts[] = substr($text, $consumed);

        return $parts;
    }

    /**
     * What mkvextract's `puts()` writes of a text. On Linux and macOS, and on Windows with
     * `MTX_ALWAYS_USE_UNIX_NEWLINES` set to 1, a carriage return before a line feed is dropped.
     * Otherwise on Windows a carriage return is added before every line feed that has none.
     */
    public static function puts(string $text, bool $windowsNewlines): string
    {
        return $windowsNewlines ? (string) preg_replace('/(?<!\r)\n/', "\r\n", $text) : str_replace("\r\n", "\n", $text);
    }
}
