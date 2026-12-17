<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\MusicTags;

use App\MediaProcessing\MusicTags\MusicTagFormat;
use App\MediaProcessing\MusicTags\OggCrc;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\MusicTags\MusicFixtures;

final class MusicTagFormatTest extends TestCase
{
    /** @return iterable<string, array{0: string, 1: string, 2: ?MusicTagFormat}> */
    public static function heads(): iterable
    {
        yield 'FLAC' => ['fLaC' . str_repeat("\x00", 40), 'flac', MusicTagFormat::Flac];
        yield 'FLAC behind an ID3v2 tag' => ['ID3' . "\x03\x00\x00" . MusicFixtures::synchsafe(6) . str_repeat("\x00", 6) . 'fLaC', 'flac', MusicTagFormat::Flac];
        yield 'Ogg Vorbis' => [MusicFixtures::oggPacketsPage(2, 0, 7, 0, "\x01vorbis" . str_repeat("\x00", 23)), 'ogg', MusicTagFormat::OggVorbis];
        yield 'Opus' => [MusicFixtures::oggPacketsPage(2, 0, 7, 0, 'OpusHead' . str_repeat("\x00", 11)), 'opus', MusicTagFormat::OggOpus];
        yield 'Ogg FLAC' => [MusicFixtures::oggPacketsPage(2, 0, 7, 0, "\x7FFLAC\x01\x00\x00\x01fLaC"), 'oga', MusicTagFormat::OggFlac];
        yield 'Speex' => [MusicFixtures::oggPacketsPage(2, 0, 7, 0, 'Speex   ' . str_repeat("\x00", 72)), 'spx', MusicTagFormat::OggSpeex];
        yield 'MP3 with a tag' => ['ID3' . "\x03\x00\x00\x00\x00\x00\x00" . "\xFF\xFB", 'mp3', MusicTagFormat::Mpeg];
        yield 'MP3 frame' => ["\xFF\xFB\x90\x00", 'mp3', MusicTagFormat::Mpeg];
        yield 'MP3 that starts with junk' => ["\x00\x00junk", 'mp3', MusicTagFormat::Mpeg];
        yield 'M4A' => ["\x00\x00\x00\x20ftypM4A ", 'm4a', MusicTagFormat::Mp4];
        yield 'WavPack' => ['wvpk' . str_repeat("\x00", 28), 'wv', MusicTagFormat::WavPack];
        yield "Monkey's Audio" => ['MAC ' . str_repeat("\x00", 28), 'ape', MusicTagFormat::MonkeysAudio];
        yield 'Musepack 8' => ['MPCK', 'mpc', MusicTagFormat::Musepack];
        yield 'Musepack 7' => ['MP+' . "\x07", 'mpc', MusicTagFormat::Musepack];
        yield 'TAK' => ['tBaK', 'tak', MusicTagFormat::Tak];
        yield 'OptimFROG' => ['OFR ', 'ofr', MusicTagFormat::OptimFrog];
        yield 'WAV' => ['RIFF' . "\x00\x00\x00\x00" . 'WAVE', 'wav', MusicTagFormat::Wave];
        yield 'AIFF' => ['FORM' . "\x00\x00\x00\x00" . 'AIFF', 'aiff', MusicTagFormat::Aiff];
        yield 'AIFF-C' => ['FORM' . "\x00\x00\x00\x00" . 'AIFC', 'aifc', MusicTagFormat::Aiff];
        yield 'WMA' => ["\x30\x26\xB2\x75\x8E\x66\xCF\x11", 'wma', MusicTagFormat::Asf];
        yield 'DSF' => ['DSD ', 'dsf', MusicTagFormat::Dsf];
        yield 'a video' => ["\x1A\x45\xDF\xA3", 'mkv', null];
        yield 'a picture' => ["\xFF\xD8\xFF\xE0", 'jpg', null];
    }

    #[DataProvider('heads')]
    public function testTheFirstBytesNameTheFormat(string $head, string $extension, ?MusicTagFormat $format): void
    {
        self::assertSame($format, MusicTagFormat::detect($head, $extension));
    }

    public function testEveryFormatButDsfIsWritten(): void
    {
        foreach (MusicTagFormat::cases() as $format) {
            self::assertSame($format !== MusicTagFormat::Dsf, $format->writable(), $format->label());
        }
    }

    public function testTheOggChecksumIsTheOneTheFormatNames(): void
    {
        // The check value of CRC-32 with start 0 and no final value, as Ogg computes it.
        self::assertSame(0x89A1897F, OggCrc::of('123456789'));
        $page = random_bytes(4000);
        self::assertSame(MusicFixtures::oggCrc($page), OggCrc::of($page));
    }
}
