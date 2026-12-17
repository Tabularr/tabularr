<?php

declare(strict_types=1);

namespace App\MediaProcessing\MusicTags;

/**
 * The container of a music file, as its first bytes say, which decides where its tags live and in
 * which form. The extension is asked only for MPEG audio, whose frames need not start the file.
 *
 * FLAC, Ogg, and Speex keep Vorbis comments, MPEG audio, WAV, and AIFF keep an ID3v2 tag, MP4 keeps
 * its items in the `ilst` box, and WavPack, Monkey's Audio, Musepack, TAK, and OptimFROG keep an
 * APEv2 tag at the end, and WMA keeps attributes in its ASF header. Tabularr writes tags in all of
 * them, and in no DSF file yet, which {@see writable()} says.
 */
enum MusicTagFormat: string
{
    case Flac = 'flac';
    case OggVorbis = 'ogg-vorbis';
    case OggOpus = 'ogg-opus';
    case OggFlac = 'ogg-flac';
    case OggSpeex = 'ogg-speex';
    case Mpeg = 'mpeg';
    case Mp4 = 'mp4';
    case WavPack = 'wavpack';
    case MonkeysAudio = 'monkeys-audio';
    case Musepack = 'musepack';
    case Tak = 'tak';
    case OptimFrog = 'optimfrog';
    case Wave = 'wave';
    case Aiff = 'aiff';
    case Asf = 'asf';
    case Dsf = 'dsf';

    /** The extensions whose files are MPEG audio when their first bytes name nothing else. */
    private const array MPEG_EXTENSIONS = ['mp3', 'mp2', 'mp1', 'mpa', 'aac'];

    /** How many bytes {@see detect()} needs from the start of the file. */
    public const int HEAD_BYTES = 4096;

    /** The name a person knows the format by, as a report gives it. */
    public function label(): string
    {
        return match ($this) {
            self::Flac => 'FLAC',
            self::OggVorbis => 'Ogg Vorbis',
            self::OggOpus => 'Opus',
            self::OggFlac => 'Ogg FLAC',
            self::OggSpeex => 'Speex',
            self::Mpeg => 'MPEG audio',
            self::Mp4 => 'MP4',
            self::WavPack => 'WavPack',
            self::MonkeysAudio => 'Monkey\'s Audio',
            self::Musepack => 'Musepack',
            self::Tak => 'TAK',
            self::OptimFrog => 'OptimFROG',
            self::Wave => 'WAV',
            self::Aiff => 'AIFF',
            self::Asf => 'WMA',
            self::Dsf => 'DSF',
        };
    }

    /** Whether Tabularr writes tags in this format. */
    public function writable(): bool
    {
        return $this !== self::Dsf;
    }

    /** Whether the format keeps an APEv2 tag at the end of the file. */
    public function keepsApeTag(): bool
    {
        return in_array($this, [self::WavPack, self::MonkeysAudio, self::Musepack, self::Tak, self::OptimFrog], true);
    }

    /** Whether the format keeps Vorbis comments in an Ogg stream. */
    public function isOgg(): bool
    {
        return in_array($this, [self::OggVorbis, self::OggOpus, self::OggFlac, self::OggSpeex], true);
    }

    /**
     * The format whose signature starts `$head`, the file's first {@see HEAD_BYTES} bytes, or null
     * for a file Tabularr knows no music format of. An ID3v2 tag in front of a FLAC stream, which
     * some taggers write, is passed over, so that file reads as FLAC.
     */
    public static function detect(string $head, string $extension): ?self
    {
        $flacAt = self::id3Length($head);
        if ($flacAt > 0 && substr($head, $flacAt, 4) === 'fLaC') {
            return self::Flac;
        }

        $format = match (true) {
            str_starts_with($head, 'fLaC') => self::Flac,
            str_starts_with($head, 'OggS') => self::oggCodec($head),
            strlen($head) >= 8 && substr($head, 4, 4) === 'ftyp' => self::Mp4,
            str_starts_with($head, 'wvpk') => self::WavPack,
            str_starts_with($head, 'MAC ') => self::MonkeysAudio,
            str_starts_with($head, 'MPCK'), str_starts_with($head, 'MP+') => self::Musepack,
            str_starts_with($head, 'tBaK') => self::Tak,
            str_starts_with($head, 'OFR ') => self::OptimFrog,
            str_starts_with($head, 'RIFF') && substr($head, 8, 4) === 'WAVE' => self::Wave,
            str_starts_with($head, 'FORM') && in_array(substr($head, 8, 4), ['AIFF', 'AIFC'], true) => self::Aiff,
            str_starts_with($head, "\x30\x26\xB2\x75\x8E\x66\xCF\x11") => self::Asf,
            str_starts_with($head, 'DSD ') => self::Dsf,
            default => null,
        };
        if ($format !== null) {
            return $format;
        }
        $mpegSync = strlen($head) >= 2 && ord($head[0]) === 0xFF && (ord($head[1]) & 0xE0) === 0xE0;
        if (str_starts_with($head, 'ID3') || $mpegSync || in_array(strtolower($extension), self::MPEG_EXTENSIONS, true)) {
            return self::Mpeg;
        }

        return null;
    }

    /** The length of the ID3v2 tag that starts `$head`, header and footer included, or 0. */
    public static function id3Length(string $head): int
    {
        if (strlen($head) < 10 || !str_starts_with($head, 'ID3')) {
            return 0;
        }
        $size = Bytes::synchsafe(substr($head, 6, 4));
        if ($size === null) {
            return 0;
        }
        $footer = (ord($head[5]) & 0x10) !== 0 ? 10 : 0;

        return 10 + $size + $footer;
    }

    /** The codec of the Ogg stream whose first page starts `$head`, read from its first packet. */
    private static function oggCodec(string $head): ?self
    {
        if (strlen($head) < 28) {
            return null;
        }
        $segments = ord($head[26]);
        $packet = substr($head, 27 + $segments, 8);

        return match (true) {
            str_starts_with($packet, "\x01vorbis") => self::OggVorbis,
            str_starts_with($packet, 'OpusHead') => self::OggOpus,
            str_starts_with($packet, "\x7FFLAC") => self::OggFlac,
            str_starts_with($packet, 'Speex   ') => self::OggSpeex,
            default => null,
        };
    }
}
