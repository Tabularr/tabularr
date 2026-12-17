<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\MusicTags;

use App\MediaProcessing\MusicTags\EmbeddedPicture;
use App\MediaProcessing\MusicTags\Mp4ChunkCheck;
use App\MediaProcessing\MusicTags\MusicTagEdit;
use App\MediaProcessing\MusicTags\MusicTagFiles;
use App\MediaProcessing\MusicTags\MusicTagFormat;
use Tests\Support\MusicTags\MusicFixtures;

/**
 * The ID3v2, MP4, APEv2, and chunk writers keep every frame, box, item, and chunk they do not
 * change, and the audio, byte for byte.
 */
final class Id3Mp4ApeChunkTagsTest extends MusicTagFilesTestCase
{
    public function testAnMp3TagKeepsItsOtherFramesAndTakesTheNewOnes(): void
    {
        $ufid = "http://musicbrainz.org\x00" . 'abc-123';
        $tag = MusicFixtures::id3v23([
            ['TIT2', "\x00Song"],
            ['UFID', $ufid],
            ['TXXX', MusicFixtures::txxx('replaygain_track_gain', '+1.00 dB')],
            ['APIC', MusicFixtures::apic(3, 'OLD')],
            ['APIC', MusicFixtures::apic(4, 'BACK')],
        ]);
        $path = $this->file('song.mp3', $tag . MusicFixtures::AUDIO . MusicFixtures::id3v1());

        $out = MusicFixtures::readId3($this->write($path, self::gains(self::cover())));

        self::assertSame(3, $out['version']);
        self::assertSame(MusicFixtures::AUDIO . MusicFixtures::id3v1(), $out['rest']);
        self::assertSame([
            ['TIT2', "\x00Song"],
            ['UFID', $ufid],
            ['APIC', MusicFixtures::apic(4, 'BACK')],
            ['TXXX', MusicFixtures::txxx('REPLAYGAIN_TRACK_GAIN', '-6.20 dB')],
            ['TXXX', MusicFixtures::txxx('REPLAYGAIN_TRACK_PEAK', '0.988556')],
            ['APIC', MusicFixtures::apic(3, self::cover())],
        ], $out['frames']);
    }

    public function testAnMp3LosesTheOldGainsOfItsApeTagAndKeepsItsOtherItems(): void
    {
        $ape = MusicFixtures::apeTag(['REPLAYGAIN_TRACK_GAIN' => '+3.00 dB', 'MP3GAIN_MINMAX' => '100,200']);
        $path = $this->file('mp3gain.mp3', MusicFixtures::id3v23([['TIT2', "\x00Song"]]) . MusicFixtures::AUDIO . $ape . MusicFixtures::id3v1());

        $bytes = $this->write($path, self::gains());

        $out = MusicFixtures::readId3($bytes);
        self::assertStringStartsWith(MusicFixtures::AUDIO . MusicFixtures::apeTag(['MP3GAIN_MINMAX' => '100,200']), $out['rest']);
        self::assertStringEndsWith(MusicFixtures::id3v1(), $bytes);
    }

    public function testAnMp3ApeTagWithNothingLeftIsLeftOut(): void
    {
        $path = $this->file('only-gain.mp3', MusicFixtures::AUDIO . MusicFixtures::apeTag(['replaygain_track_gain' => '+3.00 dB']));

        self::assertSame(MusicFixtures::AUDIO, MusicFixtures::readId3($this->write($path, self::gains()))['rest']);
    }

    public function testAnMp3WithNoTagTakesAVersion23Tag(): void
    {
        $path = $this->file('bare.mp3', MusicFixtures::AUDIO);

        $out = MusicFixtures::readId3($this->write($path, self::gains()));

        self::assertSame(3, $out['version']);
        self::assertSame(MusicFixtures::AUDIO, $out['rest']);
        self::assertSame(['TXXX', 'TXXX'], array_column($out['frames'], 0));
    }

    public function testAVersion24TagKeepsItsSynchsafeFrameSizes(): void
    {
        $long = str_repeat('x', 200);
        $body = 'TIT2' . MusicFixtures::synchsafe(strlen($long) + 1) . "\x00\x00" . "\x03" . $long;
        $tag = 'ID3' . "\x04\x00\x00" . MusicFixtures::synchsafe(strlen($body)) . $body;
        $path = $this->file('v24.mp3', $tag . MusicFixtures::AUDIO);

        $out = MusicFixtures::readId3($this->write($path, self::gains()));

        self::assertSame(4, $out['version']);
        self::assertSame(['TIT2', "\x03" . $long], $out['frames'][0]);
        self::assertSame(MusicFixtures::txxx('REPLAYGAIN_TRACK_GAIN', '-6.20 dB'), $out['frames'][1][1]);
    }

    public function testAnUnsynchronisedVersion23TagIsReadAndWrittenPlain(): void
    {
        // A tag that is unsynchronised has a zero after each 0xFF of its frames.
        $plain = 'TXXX' . pack('N', 9) . "\x00\x00" . "\x00OLD\x00\xFFval";
        $unsynchronised = str_replace("\xFF", "\xFF\x00", $plain);
        $tag = 'ID3' . "\x03\x00\x80" . MusicFixtures::synchsafe(strlen($unsynchronised)) . $unsynchronised;
        $path = $this->file('unsync.mp3', $tag . MusicFixtures::AUDIO);

        $contents = $this->read($path);
        $bytes = $this->write($path, self::gains());

        // The frame is ISO-8859-1, in which 0xFF is ÿ.
        self::assertSame('ÿval', $contents->value('old'));
        self::assertSame(0, ord($bytes[5]), 'The new tag is written without unsynchronisation.');
        self::assertSame(['TXXX', "\x00OLD\x00\xFFval"], MusicFixtures::readId3($bytes)['frames'][0]);
    }

    public function testAVersion22TagTakesThreeLetterFrames(): void
    {
        $body = 'TT2' . "\x00\x00\x05" . "\x00Song" . str_repeat("\x00", 8);
        $tag = 'ID3' . "\x02\x00\x00" . MusicFixtures::synchsafe(strlen($body)) . $body;
        $path = $this->file('v22.mp3', $tag . MusicFixtures::AUDIO);

        $bytes = $this->write($path, self::gains(self::cover()));

        self::assertStringContainsString('TXX' . "\x00\x00\x1F" . "\x00REPLAYGAIN_TRACK_GAIN\x00-6.20 dB", $bytes);
        self::assertStringContainsString('PIC', $bytes);
        self::assertStringContainsString("\x00JPG\x03\x00" . self::cover(), $bytes);
        $read = $this->read($this->file('v22-out.mp3', $bytes));
        self::assertSame('-6.20 dB', $read->value('REPLAYGAIN_TRACK_GAIN'));
        self::assertCount(1, $read->covers());
    }

    public function testAnM4aWhoseMoovComesFirstMovesItsChunkOffsetsWithIt(): void
    {
        $path = $this->file('song.m4a', MusicFixtures::m4a(MusicFixtures::freeform('MusicBrainz Track Id', 'abc') . MusicFixtures::box('covr', MusicFixtures::box('data', pack('N', 13) . "\x00\x00\x00\x00OLD"))));

        $bytes = $this->write($path, self::gains(self::cover()));
        $copy = $this->file('song-out.m4a', $bytes);

        self::assertNull(Mp4ChunkCheck::problem($path, $copy));
        $contents = $this->read($copy);
        self::assertSame('abc', $contents->value('MusicBrainz Track Id'));
        self::assertSame('-6.20 dB', $contents->value('REPLAYGAIN_TRACK_GAIN'));
        self::assertSame([self::cover()], array_map(static fn(EmbeddedPicture $picture): string => $picture->bytes, $contents->pictures), 'The old cover gives way.');
        self::assertSame(substr((string) file_get_contents($path), -120), substr($bytes, -120), 'The audio is copied as it was.');
    }

    public function testAnM4aWithNoTagsTakesAUdtaAndKeepsItsOffsetsWhenTheAudioComesFirst(): void
    {
        $original = MusicFixtures::m4a(null, false);
        $path = $this->file('plain.m4a', $original);

        $copy = $this->file('plain-out.m4a', $this->write($path, self::gains()));

        self::assertNull(Mp4ChunkCheck::problem($path, $copy));
        self::assertSame('0.988556', $this->read($copy)->value('REPLAYGAIN_TRACK_PEAK'));
        $audioEnd = (int) strpos($original, 'moov') - 4;
        self::assertSame(substr($original, 0, $audioEnd), substr((string) file_get_contents($copy), 0, $audioEnd), 'The audio before the moov box does not move.');
    }

    public function testTheChunkCheckCatchesAnOffsetThatDidNotMove(): void
    {
        $path = $this->file('a.m4a', MusicFixtures::m4a(null));
        $broken = $this->file('b.m4a', substr_replace(MusicFixtures::m4a(null), 'XXXXXXX', 40 + 8, 0));

        self::assertNotNull(Mp4ChunkCheck::problem($path, $broken));
    }

    public function testAWavPackTagKeepsItsItemsAndItsId3v1Tag(): void
    {
        $tag = MusicFixtures::apeTag(['Title' => 'Song', 'REPLAYGAIN_TRACK_GAIN' => '1.00 dB'], 'OLD COVER', 1);
        $path = $this->file('song.wv', 'wvpk' . MusicFixtures::AUDIO . $tag . MusicFixtures::id3v1());

        $bytes = $this->write($path, self::gains(self::cover()));
        $contents = $this->read($this->file('song-out.wv', $bytes));

        self::assertStringStartsWith('wvpk' . MusicFixtures::AUDIO . 'APETAGEX', $bytes);
        self::assertStringEndsWith(MusicFixtures::id3v1(), $bytes);
        self::assertSame([['Title', 'Song'], ['REPLAYGAIN_TRACK_GAIN', '-6.20 dB'], ['REPLAYGAIN_TRACK_PEAK', '0.988556']], $contents->fields);
        self::assertSame([self::cover()], array_map(static fn(EmbeddedPicture $picture): string => $picture->bytes, $contents->covers()));
    }

    public function testAMonkeysAudioFileWithNoTagTakesOne(): void
    {
        $path = $this->file('song.ape', 'MAC ' . MusicFixtures::AUDIO);

        $bytes = $this->write($path, self::gains());

        self::assertStringStartsWith('MAC ' . MusicFixtures::AUDIO . 'APETAGEX', $bytes);
        self::assertSame('-6.20 dB', $this->read($this->file('song-out.ape', $bytes))->value('replaygain_track_gain'));
    }

    public function testAWavFileTakesAnId3ChunkAndAnUpdatedSize(): void
    {
        $path = $this->file('song.wav', MusicFixtures::riff([['fmt ', str_repeat("\x01", 16)], ['data', 'ODD']]));

        $out = MusicFixtures::readRiff($this->write($path, self::gains()));

        self::assertSame(['fmt ', 'data', 'id3 '], array_column($out['chunks'], 0));
        self::assertSame('ODD', $out['chunks'][1][1]);
        self::assertSame(4 + (8 + 16) + (8 + 4) + 8 + strlen($out['chunks'][2][1]) + (strlen($out['chunks'][2][1]) % 2), $out['size']);
        self::assertSame(['TXXX', 'TXXX'], array_column(MusicFixtures::readId3($out['chunks'][2][1])['frames'], 0));
    }

    public function testAnAiffFileReplacesItsId3ChunkInPlaceOfTheOld(): void
    {
        $old = MusicFixtures::id3v23([['TIT2', "\x00Song"]]);
        $path = $this->file('song.aiff', MusicFixtures::riff([['COMM', str_repeat("\x02", 18)], ['ID3 ', $old], ['SSND', 'SOUND']], true));

        $out = MusicFixtures::readRiff($this->write($path, self::gains(self::cover())), true);

        self::assertSame(['COMM', 'SSND', 'ID3 '], array_column($out['chunks'], 0));
        self::assertSame(['TIT2', 'TXXX', 'TXXX', 'APIC'], array_column(MusicFixtures::readId3($out['chunks'][2][1])['frames'], 0));
    }

    public function testAWrittenCopyThatDoesNotReadBackIsNotKept(): void
    {
        $path = $this->file('broken.flac', 'fLaC' . "\x00\x00\x00\x22");
        $target = $path . '.out';

        $written = (new MusicTagFiles())->write($path, $target, MusicTagFormat::Flac, self::gains());

        self::assertTrue($written->isFailure());
        self::assertStringContainsString('metadata blocks run past the end of the file', $written->getMessage());
        self::assertFileDoesNotExist($target);
    }

    public function testADsfFileWithoutATagTakesOneAtItsEndAndItsHeaderPointsAtIt(): void
    {
        $samples = str_repeat("\x69\x96", 2048);
        $original = MusicFixtures::dsf($samples);
        $path = $this->file('song.dsf', $original);

        $bytes = $this->write($path, self::gains(self::cover()));

        $audioEnd = strlen($original);
        self::assertSame(substr($original, 28), substr($bytes, 28, $audioEnd - 28));
        self::assertSame(strlen($bytes), MusicFixtures::int('P', $bytes, 12));
        self::assertSame($audioEnd, MusicFixtures::int('P', $bytes, 20));
        self::assertSame(['TXXX', 'TXXX', 'APIC'], array_column(MusicFixtures::readId3(substr($bytes, $audioEnd))['frames'], 0));
        self::assertSame('-6.20 dB', $this->read($path . '.out')->value('REPLAYGAIN_TRACK_GAIN'));
    }

    public function testADsfTagKeepsItsOtherFramesAndTheAudioStaysAsItWas(): void
    {
        $samples = str_repeat("\x55\xAA\x0F", 1500);
        $tag = MusicFixtures::id3v23([
            ['TIT2', "\x00Song"],
            ['TXXX', MusicFixtures::txxx('replaygain_track_gain', '+1.00 dB')],
            ['APIC', MusicFixtures::apic(3, 'OLD')],
        ], 400);
        $original = MusicFixtures::dsf($samples, $tag);
        $path = $this->file('tagged.dsf', $original);
        $audioEnd = strlen($original) - strlen($tag);

        $bytes = $this->write($path, self::gains(self::cover()));

        self::assertSame(substr($original, 28, $audioEnd - 28), substr($bytes, 28, $audioEnd - 28));
        self::assertSame(strlen($bytes), MusicFixtures::int('P', $bytes, 12));
        self::assertSame($audioEnd, MusicFixtures::int('P', $bytes, 20));
        self::assertSame([
            ['TIT2', "\x00Song"],
            ['TXXX', MusicFixtures::txxx('REPLAYGAIN_TRACK_GAIN', '-6.20 dB')],
            ['TXXX', MusicFixtures::txxx('REPLAYGAIN_TRACK_PEAK', '0.988556')],
            ['APIC', MusicFixtures::apic(3, self::cover())],
        ], MusicFixtures::readId3(substr($bytes, $audioEnd))['frames']);
        self::assertSame('+1.00 dB', $this->read($path)->value('REPLAYGAIN_TRACK_GAIN'));
    }

    public function testADsfFileWhoseHeaderNamesTheWrongSizeIsWrittenWithItsRealSize(): void
    {
        $original = MusicFixtures::dsf(str_repeat("\x69", 512), null, 99);
        $path = $this->file('short.dsf', $original);

        $bytes = $this->write($path, self::gains());

        self::assertSame(strlen($bytes), MusicFixtures::int('P', $bytes, 12));
    }

    public function testADsfFileWhoseDataRunsPastItsEndIsNotWritten(): void
    {
        $path = $this->file('cut.dsf', substr(MusicFixtures::dsf(str_repeat("\x69", 512)), 0, 300));

        $written = (new MusicTagFiles())->write($path, $path . '.out', MusicTagFormat::Dsf, self::gains());

        self::assertTrue($written->isFailure());
        self::assertStringContainsString('its data chunk runs past the end of the file', $written->getMessage());
        self::assertFileDoesNotExist($path . '.out');
    }
}
