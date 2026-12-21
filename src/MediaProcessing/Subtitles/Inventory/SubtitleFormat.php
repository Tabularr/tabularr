<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Inventory;

use App\Core\Utils\ListWords;

/**
 * A subtitle's format, read from a MediaInfo text track or from a file extension.
 *
 * MediaInfo names an SRT track inside Matroska `UTF-8` and one inside MP4 `Timed Text`, so
 * the format a user recognizes is decided here rather than shown raw.
 */
enum SubtitleFormat: string
{
    case Srt = 'srt';
    case Ass = 'ass';
    case Ssa = 'ssa';
    case WebVtt = 'vtt';
    case TimedText = 'timed_text';
    case Pgs = 'pgs';
    case VobSub = 'vobsub';
    case Dvb = 'dvb';
    case Bitmap = 'bitmap';
    case Other = 'other';

    /** The file extensions a subtitle file beside a video can have. */
    public const array EXTENSIONS = ['srt', 'ass', 'ssa', 'vtt', 'sup', 'idx', 'sub', 'smi', 'ttml', 'dfxp', 'sbv'];

    /**
     * The format name of each extension in {@see EXTENSIONS}, which the subtitle format
     * catalog shows beside the extension.
     *
     * @var array<string, string>
     */
    public const array EXTENSION_NAMES = [
        'srt' => 'SubRip',
        'ass' => 'Advanced SubStation Alpha',
        'ssa' => 'SubStation Alpha',
        'vtt' => 'WebVTT',
        'sup' => 'PGS',
        'idx' => 'VobSub',
        'sub' => 'MicroDVD or VobSub',
        'smi' => 'SAMI',
        'ttml' => 'TTML',
        'dfxp' => 'DFXP',
        'sbv' => 'SubViewer',
    ];

    private const array MEDIAINFO_FORMATS = [
        'utf-8' => self::Srt,
        'subrip' => self::Srt,
        'ass' => self::Ass,
        'ssa' => self::Ssa,
        'webvtt' => self::WebVtt,
        's_text/webvtt' => self::WebVtt,
        'd_webvtt/subtitles' => self::WebVtt,
        'timed text' => self::TimedText,
        'pgs' => self::Pgs,
        'vobsub' => self::VobSub,
        'dvb subtitle' => self::Dvb,
        'rle' => self::Bitmap,
    ];

    private const array FILE_EXTENSIONS = [
        'srt' => self::Srt,
        'ass' => self::Ass,
        'ssa' => self::Ssa,
        'vtt' => self::WebVtt,
        'sup' => self::Pgs,
        'idx' => self::VobSub,
    ];

    private const array CODEC_FORMATS = [
        'S_HDMV/PGS' => self::Pgs,
        'S_HDMV/TEXTST' => 'textst',
        'S_KATE' => 'ogg',
        'S_TEXT/SSA' => self::Ass,
        'S_TEXT/ASS' => self::Ass,
        'S_SSA' => self::Ass,
        'S_ASS' => self::Ass,
        'S_TEXT/UTF8' => self::Srt,
        'S_TEXT/ASCII' => self::Srt,
        'S_VOBSUB' => self::VobSub,
        'S_TEXT/USF' => 'usf',
        'S_TEXT/WEBVTT' => self::WebVtt,
        'D_WEBVTT/SUBTITLES' => self::WebVtt,
        'S_WEBVTT' => self::WebVtt,
        'TX3G' => self::Srt,
        'TEXT' => self::Srt,
        'MOV_TEXT' => self::Srt,
        'V_WEBVTT' => self::WebVtt,
    ];

    /**
     * The names of the timed text an MP4, an M4V, or a MOV holds. MediaInfo calls its codec `tx3g` in
     * an MP4 and an M4V and `text` in a MOV, and ffprobe calls it `mov_text` in each.
     */
    private const array TIMED_TEXT_CODEC_IDS = ['TX3G', 'TEXT', 'MOV_TEXT'];

    private const array FORMAT_FALLBACKS = [
        'ass' => self::Ass,
        'ssa' => self::Ass,
        'subrip' => self::Srt,
        'webvtt' => self::WebVtt,
        'pgs' => self::Pgs,
        'vobsub' => self::VobSub,
        'tx3g' => self::Srt,
        'timed text' => self::Srt,
        'dvb teletext' => self::Srt,
    ];

    /** The codec takes precedence over the format name when resolving a written extension. */
    public static function resolveExtension(string $codecId, ?string $format = null): string
    {
        $codec = strtoupper(trim($codecId));
        $resolved = self::CODEC_FORMATS[$codec]
            ?? self::FORMAT_FALLBACKS[strtolower(trim($format ?? ''))]
            ?? '';

        return $resolved instanceof self ? $resolved->sidecarExtension() : $resolved;
    }

    /**
     * The Matroska codec ids {@see resolveExtension()} names by one of `$extensions`, so a
     * query on a stored codec id selects the tracks a per-file check by extension keeps.
     *
     * @param list<string> $extensions
     * @return list<string>
     */
    public static function codecIdsResolvingTo(array $extensions): array
    {
        $wanted = array_map(static fn(string $extension): string => strtolower(trim($extension)), $extensions);
        $codecIds = [];
        foreach (array_keys(self::CODEC_FORMATS) as $codecId) {
            if (in_array(self::resolveExtension($codecId), $wanted, true)) {
                $codecIds[] = $codecId;
            }
        }

        return $codecIds;
    }

    /**
     * The format names {@see resolveExtension()} names by one of `$extensions` for a track whose codec
     * id says nothing, in upper case.
     *
     * @param list<string> $extensions
     * @return list<string>
     */
    public static function formatNamesResolvingTo(array $extensions): array
    {
        $wanted = array_map(static fn(string $extension): string => strtolower(trim($extension)), $extensions);

        return array_values(array_map(strtoupper(...), array_filter(
            array_keys(self::FORMAT_FALLBACKS),
            static fn(string $format): bool => in_array(self::resolveExtension('', $format), $wanted, true),
        )));
    }

    /**
     * Whether this is the codec of the timed text of an MP4, an M4V, or a MOV, which ffmpeg writes into
     * a subtitle file only by converting it to SRT, because its SRT writer refuses a copy of it.
     */
    public static function isTimedText(string $codecId): bool
    {
        return in_array(strtoupper(trim($codecId)), self::TIMED_TEXT_CODEC_IDS, true);
    }

    public static function fromMediaInfo(?string $format, ?string $codecId = null): self
    {
        $byFormat = self::MEDIAINFO_FORMATS[strtolower(trim((string) $format))] ?? null;
        if ($byFormat !== null) {
            return $byFormat;
        }

        return self::MEDIAINFO_FORMATS[strtolower(trim((string) $codecId))] ?? self::Other;
    }

    /** A `.sub` file is VobSub beside its `.idx` and MicroDVD text alone, so it reads as Other. */
    public static function fromExtension(string $extension): self
    {
        return self::FILE_EXTENSIONS[strtolower(ltrim($extension, '.'))] ?? self::Other;
    }

    /** Names the sidecar extension written for a recognized track, or an empty string when unsupported. */
    public function sidecarExtension(): string
    {
        return match ($this) {
            self::Srt, self::TimedText => 'srt',
            self::Ass, self::Ssa => 'ass',
            self::WebVtt => 'vtt',
            self::Pgs => 'sup',
            self::VobSub => 'idx',
            default => '',
        };
    }

    /** Identifies the recognized text formats that video processing assigns a text extension. */
    public function isText(): bool
    {
        return match ($this) {
            self::Srt, self::Ass, self::Ssa, self::WebVtt, self::TimedText => true,
            default => false,
        };
    }

    /**
     * The extension whose parsing rule reads a file of this format, and whose writer writes it back:
     * SSA is read and written by the ASS rules, because its events and override tags are those of
     * ASS, and the writer keeps the file's own header and event format. Empty for a format no rule
     * reads.
     */
    public function parsedAs(): string
    {
        return match ($this) {
            self::Srt => 'srt',
            self::Ass, self::Ssa => 'ass',
            self::WebVtt => 'vtt',
            default => '',
        };
    }

    /**
     * Whether Basic Sync and Sync to Audio retime a file of this format, which the retimer reads as
     * cues or as ASS events. Every text file format is one.
     */
    public function canRetime(): bool
    {
        return match ($this) {
            self::Srt, self::Ass, self::Ssa, self::WebVtt => true,
            default => false,
        };
    }

    /**
     * The formats Convert Subtitle Files writes a file of this format to: SRT to ASS, and ASS, SSA,
     * and WebVTT to SRT, with an SSA read by the ASS rules as {@see parsedAs()} says.
     *
     * @return list<self>
     */
    public function convertsTo(): array
    {
        return match ($this) {
            self::Srt => [self::Ass],
            self::Ass, self::Ssa, self::WebVtt => [self::Srt],
            default => [],
        };
    }

    /** Whether an upload converts a file of this format to SRT, which ffmpeg does for ASS, SSA, and WebVTT. */
    public function convertsToSrtOnUpload(): bool
    {
        return match ($this) {
            self::Ass, self::Ssa, self::WebVtt => true,
            default => false,
        };
    }

    /** Whether Embed Subtitles muxes a file of this format, which mkvmerge reads for every text format, PGS, and VobSub. */
    public function canEmbed(): bool
    {
        return match ($this) {
            self::Srt, self::Ass, self::Ssa, self::WebVtt, self::Pgs, self::VobSub => true,
            default => false,
        };
    }

    /** Whether mkvmerge reads a file of this format in the character set it is told, which a WebVTT file, always UTF-8, is not. */
    public function readsWithCharset(): bool
    {
        return match ($this) {
            self::Srt, self::Ass, self::Ssa => true,
            default => false,
        };
    }

    /** Allows the cleaner to process a sidecar in this format: SRT, ASS, and the SSA it reads by the ASS rules. */
    public function canClean(): bool
    {
        return $this === self::Srt || $this === self::Ass || $this === self::Ssa;
    }

    /**
     * Whether the Edit step of Edit Subtitles opens a subtitle in this format and Save writes it back:
     * every text format, with the text track of an MP4 read and written as SRT cues.
     */
    public function canEdit(): bool
    {
        return $this->isText();
    }

    /** Allows duration trimming to process a sidecar in this format. */
    public function canTrim(): bool
    {
        return $this === self::Srt || $this === self::Ass;
    }

    /** Allows SubFixer to process a sidecar in this format. */
    public function canFix(): bool
    {
        return $this === self::Srt;
    }

    /** Allows a sidecar to be embedded while its video remains MP4. */
    public function canEmbedInMp4(): bool
    {
        return match ($this) {
            self::Srt, self::Ass, self::Ssa, self::WebVtt => true,
            default => false,
        };
    }

    /** Allows the embedded text cache to keep extracted cues as text. */
    public function canCacheText(): bool
    {
        return match ($this) {
            self::Srt, self::Ass, self::WebVtt => true,
            default => false,
        };
    }

    /** Allows Extract Subtitles to write a recognized Matroska track to a sidecar. */
    public function canExtract(): bool
    {
        return match ($this) {
            self::Srt, self::Ass, self::Ssa, self::WebVtt, self::Pgs, self::VobSub => true,
            default => false,
        };
    }

    /** Allows ASS analysis to decide whether conversion discards styling. */
    public function canAnalyzeAssStyling(): bool
    {
        return $this === self::Ass;
    }

    /** Supplies the HTTP preview MIME type, or null when the format has no text MIME mapping. */
    public function previewMimeType(): ?string
    {
        return match ($this) {
            self::Srt, self::Ass, self::WebVtt => 'text/plain; charset=UTF-8',
            default => null,
        };
    }

    /** @return list<string> Lists the sidecar extensions the cleaner processes by default. */
    public static function cleanableExtensions(): array
    {
        return self::extensionsWhere(static fn(self $format): bool => $format->canClean());
    }

    /** The formats the cleaner takes as a person reads them, as "SRT, ASS, and SSA". */
    public static function cleanableNames(string $conjunction): string
    {
        return ListWords::joined(array_map(static fn(string $extension): string => self::fromExtension($extension)->label(), self::cleanableExtensions()), $conjunction);
    }

    /** @return list<string> Lists the extensions of the text subtitle files: SRT, ASS, SSA, and WebVTT. */
    public static function textFileExtensions(): array
    {
        return self::extensionsWhere(static fn(self $format): bool => $format->isText());
    }

    /** @return list<string> Lists the extensions of the text formats a conversion to SRT reads: ASS, SSA, and WebVTT. */
    public static function convertsToSrtExtensions(): array
    {
        return self::extensionsWhere(static fn(self $format): bool => in_array(self::Srt, $format->convertsTo(), true));
    }

    /** @return list<string> Lists the extensions Embed Subtitles muxes. */
    public static function embeddableExtensions(): array
    {
        return self::extensionsWhere(static fn(self $format): bool => $format->canEmbed());
    }

    /** @return list<string> Lists the extensions a file the retimer reads may have. */
    public static function retimableExtensions(): array
    {
        return self::extensionsWhere(static fn(self $format): bool => $format->canRetime());
    }

    /** @return list<string> Lists the sidecar extensions duration trimming processes by default. */
    public static function trimmableExtensions(): array
    {
        return self::extensionsWhere(static fn(self $format): bool => $format->canTrim());
    }

    /** @return list<string> Lists the extensions of the subtitles the Edit step opens: SRT, ASS, SSA, and WebVTT. */
    public static function editableExtensions(): array
    {
        return self::extensionsWhere(static fn(self $format): bool => $format->canEdit());
    }

    /** @return list<string> Lists the sidecar extensions SubFixer processes. */
    public static function fixableExtensions(): array
    {
        return self::extensionsWhere(static fn(self $format): bool => $format->canFix());
    }

    /**
     * @param callable(self): bool $capable
     * @return list<string>
     */
    private static function extensionsWhere(callable $capable): array
    {
        $extensions = [];
        foreach (self::FILE_EXTENSIONS as $extension => $format) {
            if ($capable($format)) {
                $extensions[] = $extension;
            }
        }

        return $extensions;
    }

    /** The name the Format column shows. */
    public function label(): string
    {
        return match ($this) {
            self::Srt => 'SRT',
            self::Ass => 'ASS',
            self::Ssa => 'SSA',
            self::WebVtt => 'WebVTT',
            self::TimedText => 'Timed Text',
            self::Pgs => 'PGS',
            self::VobSub => 'VobSub',
            self::Dvb => 'DVB',
            self::Bitmap => 'Bitmap',
            self::Other => 'Other',
        };
    }

    /** Whether the cues are pictures, which no text engine can clean, fix or convert. */
    public function isImageBased(): bool
    {
        return match ($this) {
            self::Pgs, self::VobSub, self::Dvb, self::Bitmap => true,
            default => false,
        };
    }
}
