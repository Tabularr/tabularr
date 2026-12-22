<?php

declare(strict_types=1);

namespace App\MediaInfo\Worker;

use App\Core\Files\FileExtension;
use App\Core\Files\FileRead;
use App\Core\Files\PhpErrorMessage;
use App\Core\Platform\HostPlatform;
use App\Core\Process\WindowsLongPath;
use App\Streaming\EbmlReader;

/**
 * Says whether a file is of a kind that names other files, which mediainfo opens as well.
 *
 * A playlist, an XML manifest, an edit list, or a QuickTime movie with an alias names the files
 * mediainfo goes on to read, and no option of it turns that off. On Windows such a name can be
 * a network share, and opening it signs in there as the server's account. So a read on Windows
 * asks here first, and a file this names a reason for is not given to mediainfo.
 *
 * A playlist, a manifest, and an edit list are told by the first {@see HEAD_BYTES}, and a movie
 * by the box headers that lead to its data references. A file that begins as no container
 * mediainfo takes at once is also searched for an MXF key as far in as mediainfo searches, which
 * was measured on mediainfo 26.05 and 26.10 as {@see MXF_SEARCH_BYTES} exactly. A file this
 * cannot decide has a reason.
 */
final class MediaFileReferences
{
    /** How much of the file is read first. */
    public const int HEAD_BYTES = 65536;

    /** How far into a file it could not place mediainfo looks for an MXF key. */
    public const int MXF_SEARCH_BYTES = 16777216;

    /** How much of that is read at once. */
    private const int SEARCH_CHUNK_BYTES = 1048576;

    private const int ID_DOC_TYPE = 0x4282;

    /** The most box headers read on the way to a movie's data references. */
    private const int MAX_BOXES = 4096;

    /** Root elements of XML a subtitle is written in. mediainfo reads no other file from them. */
    private const array SUBTITLE_ROOTS = ['tt', 'sami'];

    /** The OLE container an Advanced Authoring Format edit list is stored in. */
    private const string OLE_MAGIC = "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1";

    /** A Pro Tools session. */
    private const string PRO_TOOLS_MAGIC = "\x03\x30\x30\x31\x30\x31\x31\x31\x31\x30\x30\x31\x30\x31\x30\x31\x31";

    /** The boxes a movie begins with, which mediainfo takes as one whatever the file is named. */
    private const array MOVIE_STARTS = ['ftyp', 'moov', 'mdat', 'free', 'skip', 'wide', 'pnot'];

    /** The largest tag before the first frame of an MP3 that mediainfo still reads the frames of. */
    private const int MAX_TAG_BYTES = 1048576;

    /** How many frames, or packets, in a row say a file is an MP3, or a transport stream. */
    private const int FRAMES_IN_A_ROW = 8;
    private const int PACKETS_IN_A_ROW = 16;

    private const string ASF_HEADER = "\x30\x26\xB2\x75\x8E\x66\xCF\x11\xA6\xD9\x00\xAA\x00\x62\xCE\x6C";

    /** The first bytes of every SMPTE key, which an MXF file is made of. */
    private const string MXF_KEY = "\x06\x0E\x2B\x34";

    /** Boxes between the movie and its data references, each inside the one before it. */
    private const array PATH_TO_REFERENCES = ['trak', 'mdia', 'minf', 'dinf', 'dref'];

    private int $boxesLeft = self::MAX_BOXES;

    /** Why a read of the file failed, after which nothing said about it counts. */
    private ?string $unreadable = null;

    /** @param resource $handle */
    private function __construct(private $handle, private readonly int $size) {}

    /**
     * {@see reason()} on a host where a name in a file can be a network share, and null elsewhere.
     *
     * Off Windows such a name reaches a local file at most, and reading the file here first would
     * wait on a hard mount that stopped answering, which the read itself does not.
     */
    public static function reasonOn(HostPlatform $platform, string $path): ?string
    {
        return $platform->isWindows() ? self::reason($path) : null;
    }

    /** Why mediainfo is not to be given `$path`, or null when it may read it. */
    public static function reason(string $path): ?string
    {
        // A file that cannot be opened has nothing to say here, and the read reports it.
        $handle = @fopen(WindowsLongPath::forPhp($path), 'rb');
        if ($handle === false) {
            return null;
        }
        try {
            $stat = fstat($handle);
            if ($stat === false) {
                return 'Its size could not be read.';
            }
            $reader = new self($handle, $stat['size']);
            $reason = $reader->reasonInFile(strtolower(FileExtension::of($path)));

            return $reader->unreadable === null ? $reason : 'It could not be read: ' . $reader->unreadable;
        } finally {
            fclose($handle);
        }
    }

    private function reasonInFile(string $extension): ?string
    {
        $head = $this->bytes(0, self::HEAD_BYTES);
        $reason = self::reasonInHead($head);
        if ($reason !== null) {
            return $reason;
        }
        if (self::startsLikeAMovie($head)) {
            $reason = $this->reasonInMovie();
            if ($reason !== null || self::startsAsAMovie($head)) {
                return $reason;
            }
        }

        return $this->isPlacedAtOnce($head, $extension) || !$this->holdsMxfKey()
            ? null
            : 'It can be read as an MXF file, which can name other files.';
    }

    private static function reasonInHead(string $head): ?string
    {
        if (str_starts_with($head, self::OLE_MAGIC) || str_starts_with($head, self::PRO_TOOLS_MAGIC)) {
            return 'It is an edit list, which names other files.';
        }
        $text = ltrim(self::withoutMark(self::asUtf8($head)), " \t\r\n");
        if (str_starts_with($text, '#EXTM3U')) {
            return 'It is a playlist, which names other files.';
        }
        if (str_starts_with($text, '<') && !in_array(self::rootElement($text), self::SUBTITLE_ROOTS, true)) {
            return 'It is an XML file, which can name other files.';
        }
        return null;
    }

    /** The head in UTF-8 when a byte order mark says it is UTF-16, else as it is. */
    private static function asUtf8(string $head): string
    {
        $encoding = match (substr($head, 0, 2)) {
            "\xFF\xFE" => 'UTF-16LE',
            "\xFE\xFF" => 'UTF-16BE',
            default    => null,
        };

        return $encoding === null ? $head : (string) mb_convert_encoding(substr($head, 2), 'UTF-8', $encoding);
    }

    private static function withoutMark(string $text): string
    {
        return str_starts_with($text, "\xEF\xBB\xBF") ? substr($text, 3) : $text;
    }

    /** The lower-case name of the first element, without its prefix, or '' when the head holds none. */
    private static function rootElement(string $text): string
    {
        $at = 0;
        while (($at = strpos($text, '<', $at)) !== false) {
            $end = match (true) {
                substr_compare($text, '<!--', $at, 4) === 0 => '-->',
                substr_compare($text, '<?', $at, 2) === 0   => '?>',
                substr_compare($text, '<!', $at, 2) === 0   => '>',
                default                                     => null,
            };
            if ($end === null) {
                $name = substr($text, $at + 1, strcspn($text, " \t\r\n/>", $at + 1));

                return strtolower(substr((string) strrchr(':' . $name, ':'), 1));
            }
            $at = strpos($text, $end, $at);
            if ($at === false) {
                return '';
            }
        }

        return '';
    }

    /** Whether the bytes where a box names its type are a type's, which are four printable characters. */
    private static function startsLikeAMovie(string $head): bool
    {
        return strlen($head) >= 8 && strspn($head, "abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789 \xA9", 4, 4) === 4;
    }

    /** Whether the first box is one a movie begins with and has a size, so mediainfo looks no further. */
    private static function startsAsAMovie(string $head): bool
    {
        /** @var array{1: int} $size */
        $size = unpack('N', $head);

        return in_array(substr($head, 4, 4), self::MOVIE_STARTS, true) && $size[1] >= 8;
    }

    /**
     * Whether mediainfo takes the file as the container it begins as without searching it. An
     * extension it knows decides which container it tries first, and it tries Matroska, and
     * movies, before MXF whatever the extension.
     */
    private function isPlacedAtOnce(string $head, string $extension): bool
    {
        return match (true) {
            str_starts_with($head, "\x1A\x45\xDF\xA3") => self::isMatroska($head),
            str_starts_with($head, 'RIFF')             => in_array(substr($head, 8, 4), ['AVI ', 'WAVE'], true) && in_array($extension, ['avi', 'wav', 'divx', 'xvid'], true),
            str_starts_with($head, 'FORM')             => in_array(substr($head, 8, 4), ['AIFF', 'AIFC'], true) && in_array($extension, ['aif', 'aiff'], true),
            str_starts_with($head, 'fLaC')             => $extension === 'flac' && self::isFlac($head),
            $extension === 'mp3'                       => $this->isMp3($head),
            $extension === 'ts'                        => self::isTransportStream($head, 188, 0),
            $extension === 'm2ts', $extension === 'mts' => self::isTransportStream($head, 192, 4),
            str_starts_with($head, self::ASF_HEADER)   => in_array($extension, ['wma', 'wmv', 'asf', 'wmx'], true) && self::isAsf($head),
            str_starts_with($head, 'OggS')             => in_array($extension, ['ogg', 'oga', 'ogv', 'opus'], true) && self::isOgg($head),
            default                                    => false,
        };
    }

    /** An EBML header that names its document type as Matroska or WebM. */
    private static function isMatroska(string $head): bool
    {
        $header = EbmlReader::elementHeaderAt($head, 0);
        if ($header === null || $header['size'] === null) {
            return false;
        }
        foreach (EbmlReader::childSpans($head, $header['length'], min(strlen($head), $header['length'] + $header['size'])) as $field) {
            if ($field['id'] === self::ID_DOC_TYPE) {
                return in_array(rtrim(substr($head, $field['start'], $field['size']), "\0"), ['matroska', 'webm'], true);
            }
        }

        return false;
    }

    /** A stream header with a block size and a sample rate. */
    private static function isFlac(string $head): bool
    {
        if (strlen($head) < 42 || (ord($head[4]) & 0x7F) !== 0) {
            return false;
        }
        /** @var array{block: int, rate: int} $fields */
        $fields = unpack('nblock/x8/Nrate', $head, 8);

        return $fields['block'] >= 16 && $fields['rate'] >> 12 > 0;
    }

    /** MPEG audio frames in a row, after a tag of no more than {@see MAX_TAG_BYTES}. */
    private function isMp3(string $head): bool
    {
        $at = 0;
        if (str_starts_with($head, 'ID3') && strlen($head) >= 10) {
            $at = 10 + ((ord($head[6]) & 0x7F) << 21 | (ord($head[7]) & 0x7F) << 14 | (ord($head[8]) & 0x7F) << 7 | ord($head[9]) & 0x7F);
            if ($at > self::MAX_TAG_BYTES) {
                return false;
            }
        }
        $frames = $this->bytes($at, self::HEAD_BYTES);
        $position = 0;
        for ($frame = 0; $frame < self::FRAMES_IN_A_ROW; $frame++) {
            $length = self::layer3FrameLength(substr($frames, $position, 4));
            if ($length === null) {
                return false;
            }
            $position += $length;
        }

        return $position <= strlen($frames);
    }

    /** The length of the MPEG layer III frame a header begins, or null when it begins none. */
    private static function layer3FrameLength(string $header): ?int
    {
        if (strlen($header) < 4) {
            return null;
        }
        /** @var array{1: int} $read */
        $read = unpack('N', $header);
        $bits = $read[1];
        $version = $bits >> 19 & 3;
        $rateIndex = $bits >> 12 & 15;
        $sampleIndex = $bits >> 10 & 3;
        if ($bits >> 21 !== 0x7FF || $version === 1 || ($bits >> 17 & 3) !== 1 || $rateIndex === 0 || $rateIndex === 15 || $sampleIndex === 3) {
            return null;
        }
        $rates = $version === 3
            ? [0, 32, 40, 48, 56, 64, 80, 96, 112, 128, 160, 192, 224, 256, 320]
            : [0, 8, 16, 24, 32, 40, 48, 56, 64, 80, 96, 112, 128, 144, 160];
        $sample = intdiv([44100, 48000, 32000][$sampleIndex], match ($version) {
            3       => 1,
            2       => 2,
            default => 4,
        });

        return intdiv(($version === 3 ? 144 : 72) * $rates[$rateIndex] * 1000, $sample) + ($bits >> 9 & 1);
    }

    /** Transport packets in a row, one of them the program list a player starts from. */
    private static function isTransportStream(string $head, int $packetBytes, int $before): bool
    {
        $hasProgramList = false;
        for ($packet = 0; $packet < self::PACKETS_IN_A_ROW; $packet++) {
            $header = substr($head, $packet * $packetBytes + $before, 4);
            if (strlen($header) < 4 || $header[0] !== 'G') {
                return false;
            }
            $hasProgramList = $hasProgramList || (ord($header[1]) & 0x5F) === 0x40 && $header[2] === "\0";
        }

        return $hasProgramList;
    }

    /** A header object that holds others. */
    private static function isAsf(string $head): bool
    {
        if (strlen($head) < 30) {
            return false;
        }
        /** @var array{size: int, count: int} $fields */
        $fields = unpack('Psize/Vcount', $head, 16);

        return $fields['size'] > 30 && $fields['count'] > 0;
    }

    /** A first page that another follows. */
    private static function isOgg(string $head): bool
    {
        if (strlen($head) < 28) {
            return false;
        }
        $segments = ord($head[26]);
        $next = 27 + $segments + array_sum(array_map(ord(...), str_split(substr($head, 27, max(1, $segments)))));

        return $segments > 0 && substr($head, $next, 4) === 'OggS';
    }

    /**
     * Whether a SMPTE key begins in the part of the file mediainfo searches.
     *
     * One key is enough, because mediainfo goes on from it past that part. Its four bytes occur
     * by chance once in 256 files of random data, and ffprobe reads such a file instead.
     */
    private function holdsMxfKey(): bool
    {
        $end = min($this->size, self::MXF_SEARCH_BYTES + strlen(self::MXF_KEY) - 1);
        $tail = '';
        for ($at = 0; $at < $end; $at += self::SEARCH_CHUNK_BYTES) {
            $chunk = $tail . $this->bytes($at, min(self::SEARCH_CHUNK_BYTES, $end - $at));
            if (str_contains($chunk, self::MXF_KEY)) {
                return true;
            }
            $tail = substr($chunk, 1 - strlen(self::MXF_KEY));
        }

        return false;
    }

    /** Walks the top-level boxes to the first movie box, the one mediainfo reads. */
    private function reasonInMovie(): ?string
    {
        foreach ($this->boxes(0, $this->size) as $box) {
            if ($box['type'] === 'moov') {
                return $this->reasonInBox($box['start'], $box['end'], 0);
            }
        }

        return $this->boxesLeft > 0 ? null : 'Its boxes are too many to check.';
    }

    private function reasonInBox(int $start, int $end, int $depth): ?string
    {
        foreach ($this->boxes($start, $end) as $box) {
            if ($depth === 0 && $box['type'] === 'cmov') {
                return 'Its movie header is compressed, so what it names is not known.';
            }
            if ($box['type'] !== (self::PATH_TO_REFERENCES[$depth] ?? '')) {
                continue;
            }
            $reason = $depth === count(self::PATH_TO_REFERENCES) - 1
                ? $this->reasonInReferences($box['start'] + 8, $box['end'])
                : $this->reasonInBox($box['start'], $box['end'], $depth + 1);
            if ($reason !== null) {
                return $reason;
            }
        }

        return $this->boxesLeft > 0 ? null : 'Its boxes are too many to check.';
    }

    /** A data reference outside the file has the lowest bit of its flags clear. */
    private function reasonInReferences(int $start, int $end): ?string
    {
        foreach ($this->boxes($start, $end) as $box) {
            $flags = $this->bytes($box['start'], 4);
            if (strlen($flags) < 4 || (ord($flags[3]) & 1) === 0) {
                return 'It is a movie whose media is in another file.';
            }
        }

        return null;
    }

    /**
     * The boxes between two positions, until one does not fit or the budget is spent.
     *
     * @return \Generator<int, array{type: string, start: int, end: int}>
     */
    private function boxes(int $start, int $end): \Generator
    {
        $at = $start;
        while ($at + 8 <= $end && $this->boxesLeft-- > 0) {
            $header = $this->bytes($at, 16);
            if (strlen($header) < 8) {
                return;
            }
            /** @var array{1: int} $read */
            $read = unpack('N', $header);
            $size = $read[1];
            $dataStart = $at + 8;
            if ($size === 1 && strlen($header) === 16) {
                /** @var array{1: int} $long */
                $long = unpack('J', $header, 8);
                $size = $long[1];
                $dataStart = $at + 16;
            } elseif ($size === 0) {
                $size = $end - $at;
            }
            if ($size < $dataStart - $at) {
                return;
            }
            yield ['type' => substr($header, 4, 4), 'start' => $dataStart, 'end' => $size > $end - $at ? $end : $at + $size];
            if ($size > $end - $at) {
                return;
            }
            $at += $size;
        }
    }

    /** Fewer bytes at the end of the file, and none once a read failed. */
    private function bytes(int $position, int $length): string
    {
        if ($this->unreadable !== null || fseek($this->handle, $position) !== 0) {
            return '';
        }
        $bytes = FileRead::bytes($this->handle, $length);
        if ($bytes === null) {
            $this->unreadable = PhpErrorMessage::last('the system gave no reason');
        }

        return $bytes ?? '';
    }
}
