<?php

declare(strict_types=1);

namespace App\MediaInfo\Parsing;

use App\Core\Files\FileExtension;
use App\Core\Process\WindowsLongPath;
use App\MediaInfo\MediaInfoDerivation;
use App\MediaInfo\Models\MediaInfoAudio;
use App\MediaInfo\Models\MediaInfoGeneral;
use App\MediaInfo\Models\MediaInfoRecord;
use App\MediaInfo\Models\MediaInfoRecordBuilder;
use App\MediaProcessing\MusicTags\ApeContainer;
use App\MediaProcessing\MusicTags\Bytes;
use App\MediaProcessing\MusicTags\MusicTagContents;
use App\MediaProcessing\MusicTags\MusicTagFormat;

/**
 * The MediaInfo record of an OptimFROG file, built from its header and its APEv2 tag, because
 * MediaInfo 25.04 answers only the file's size for it and ffprobe refuses it.
 *
 * The record holds what MediaInfo holds for the other lossless formats it reads: a General track
 * of format OptimFROG with the length, the overall bitrate, and the encoder's version, one lossless
 * audio track with its channels, sample rate, bit depth, and the bitrate of the audio alone, and
 * the music tags, read as {@see FfprobeJsonParser} reads them, so a library scan shows the file
 * as it shows every other song and logs no warning. See {@see OptimFrogHeader} for the header.
 */
final class OptimFrogReader
{
    /** What the record names as the program that read it, where a MediaInfo read names MediaInfo's version. */
    public const string READ_BY = 'Tabularr OptimFROG header';

    /** The format MediaInfo would name, as it names TAK, WavPack, and Monkey's Audio. */
    public const string FORMAT = 'OptimFROG';

    /** The size of an APEv2 footer, and of its header when it has one. */
    private const int APE_FOOTER_BYTES = 32;

    /** The size of an ID3v1 tag at the very end of a file. */
    private const int ID3V1_BYTES = 128;

    /** The flag of an APEv2 footer that says the tag also has a header. */
    private const int APE_HAS_HEADER = 0x80000000;

    /**
     * Tag names whose meaning differs from the column of the same name, renamed as
     * {@see FfprobeJsonParser} renames them: APEv2's `Track` and `Disc` are positions, and its
     * `Year` is the recording date.
     *
     * @var array<string, string>
     */
    private const array TAG_RENAMES = ['track' => 'tracknumber', 'disc' => 'discnumber', 'year' => 'date'];

    public function __construct(
        private readonly MusicTagNormalizer $musicTagNormalizer = new MusicTagNormalizer(),
    ) {}

    /** The record of the OptimFROG file at `$path`, or null when it holds no OptimFROG header. */
    public function read(string $path, int $mediaFileId, int $sourceMtime, int $sourceSize): ?MediaInfoRecord
    {
        $header = OptimFrogHeader::ofFile($path);
        if ($header === null) {
            return null;
        }
        [$tags, $tagBytes, $hasCover] = $this->tags($path, $sourceSize);
        $duration = $header->duration();
        $audioBytes = max(0, $sourceSize - $header->id3v2Size - $tagBytes);
        $encoder = $header->encoderVersion === null ? null : self::FORMAT . ' ' . $header->encoderVersion;

        $extra = [];
        $audioExtra = [];
        foreach ($tags as [$name, $value]) {
            $key = str_replace([' ', '-'], '_', $name);
            $key = self::TAG_RENAMES[strtolower($key)] ?? $key;
            $extra[$key] = $value;
            $lower = strtolower($key);
            if (str_starts_with($lower, 'replaygain_')) {
                $audioExtra[$lower] = $value;
            } elseif (str_starts_with($lower, 'r128_')) {
                $audioExtra[strtoupper($key)] = $value;
            }
        }
        $extra = array_filter(
            $extra,
            static fn(string $key): bool => !in_array(strtolower($key), MusicTagNormalizer::FINGERPRINT_EXTRA_KEYS, true),
            ARRAY_FILTER_USE_KEY,
        );

        $builder = new MediaInfoRecordBuilder();
        $builder->addAudioTrack(new MediaInfoAudio(
            mediaFileId    : $mediaFileId,
            streamOrder    : 0,
            streamKindOrder: 0,
            format         : self::FORMAT,
            duration       : $duration,
            bitRate        : self::bitRate($audioBytes, $duration),
            channels       : $header->channels,
            samplingRate   : $header->samplingRate,
            samplingCount  : $header->samplingCount,
            bitDepth       : $header->bitDepth,
            compressionMode: 'Lossless',
            streamSize     : $audioBytes,
            encodedLibrary : $encoder,
            extra          : $audioExtra,
        ));
        $builder->setMusic($this->musicTagNormalizer->normalize([], [...$extra, ...($hasCover ? ['Cover' => 'Yes'] : [])], $mediaFileId));
        $builder->setGeneral(new MediaInfoGeneral(
            mediaFileId     : $mediaFileId,
            sourceMtime     : $sourceMtime,
            sourceSize      : $sourceSize,
            mediainfoVersion: self::READ_BY,
            audioCount      : 1,
            fileExtension   : strtolower(FileExtension::of($path)),
            format          : self::FORMAT,
            fileSize        : $sourceSize,
            duration        : $duration,
            overallBitRate  : self::bitRate($sourceSize, $duration),
            streamSize      : $sourceSize - $audioBytes,
            title           : self::nonEmpty($extra['Title'] ?? $extra['title'] ?? null),
            encodedLibrary  : $encoder,
            extra           : $extra,
        ));

        return MediaInfoDerivation::derive($builder->build());
    }

    /**
     * The text items of the file's APEv2 tag, the bytes the tag and an ID3v1 tag after it take
     * at the end of the file, and whether the tag holds a cover.
     *
     * @return array{0: list<array{0: string, 1: string}>, 1: int, 2: bool}
     */
    private function tags(string $path, int $size): array
    {
        $handle = @fopen(WindowsLongPath::forPhp($path), 'rb');
        if ($handle === false) {
            return [[], 0, false];
        }
        $tailBytes = min($size, self::ID3V1_BYTES + self::APE_FOOTER_BYTES);
        $tail = $tailBytes > 0 && @fseek($handle, $size - $tailBytes) === 0 ? (string) @fread($handle, $tailBytes) : '';
        $id3v1 = strlen($tail) >= self::ID3V1_BYTES && str_starts_with(substr($tail, -self::ID3V1_BYTES), 'TAG') ? self::ID3V1_BYTES : 0;
        $footer = substr($tail, -$id3v1 - self::APE_FOOTER_BYTES, self::APE_FOOTER_BYTES);
        $apeBytes = 0;
        if (strlen($footer) === self::APE_FOOTER_BYTES && str_starts_with($footer, 'APETAGEX')) {
            $itemsAndFooter = Bytes::u32le($footer, 12) ?? 0;
            $flags = Bytes::u32le($footer, 20) ?? 0;
            $apeBytes = $itemsAndFooter + (($flags & self::APE_HAS_HEADER) !== 0 ? self::APE_FOOTER_BYTES : 0);
        }
        $contents = @rewind($handle) ? new ApeContainer()->read($handle, $size, MusicTagFormat::OptimFrog) : null;
        fclose($handle);
        if (!$contents instanceof MusicTagContents) {
            return [[], $id3v1 + $apeBytes, false];
        }

        return [$contents->fields, $id3v1 + $apeBytes, $contents->covers() !== []];
    }

    /** Bits a second of `$bytes` over `$duration` seconds, or null for no length. */
    private static function bitRate(int $bytes, float $duration): ?int
    {
        return $duration > 0.0 ? (int) round($bytes * 8 / $duration) : null;
    }

    private static function nonEmpty(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? $value : null;
    }
}
