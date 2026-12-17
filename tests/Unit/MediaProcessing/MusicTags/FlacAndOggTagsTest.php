<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\MusicTags;

use App\MediaProcessing\MusicTags\EmbeddedPicture;
use App\MediaProcessing\MusicTags\MusicTagEdit;
use Tests\Support\MusicTags\MusicFixtures;

/**
 * The FLAC and Ogg writers keep every byte they do not change: the other comments, the other
 * pictures, and the audio, and an Ogg stream's pages stay numbered in a row with checksums that
 * hold.
 */
final class FlacAndOggTagsTest extends MusicTagFilesTestCase
{
    public function testAFlacFileTakesTheTagsAndTheCoverAndKeepsTheRest(): void
    {
        $back = MusicFixtures::picture(4, 'image/png', MusicFixtures::png());
        $path = $this->file('song.flac', MusicFixtures::flac([
            [0, MusicFixtures::streamInfo()],
            [4, MusicFixtures::vorbisComment(['TITLE=Song', 'replaygain_track_gain=+1.00 dB', 'ARTIST=Band'])],
            [6, MusicFixtures::picture(3, 'image/jpeg', 'OLD COVER')],
            [6, $back],
            [1, str_repeat("\x00", 64)],
        ]));

        $out = MusicFixtures::readFlac($this->write($path, self::gains(self::cover())));

        self::assertSame(MusicFixtures::AUDIO, $out['rest']);
        self::assertSame([0, 4, 6, 6, 1], array_column($out['blocks'], 'type'), 'The new cover goes before the padding, in the old cover\'s stead.');
        self::assertSame([false, false, false, false, true], array_column($out['blocks'], 'last'));
        self::assertSame(['TITLE=Song', 'ARTIST=Band', 'REPLAYGAIN_TRACK_GAIN=-6.20 dB', 'REPLAYGAIN_TRACK_PEAK=0.988556'], MusicFixtures::readComments($out['blocks'][1]['body']));
        self::assertSame($back, $out['blocks'][2]['body'], 'The back cover stays as it was.');
        self::assertStringEndsWith(self::cover(), $out['blocks'][3]['body']);
        self::assertSame(MusicFixtures::streamInfo(), $out['blocks'][0]['body']);
    }

    public function testAFlacFileWithNoCommentTakesOneAfterTheStreamInfo(): void
    {
        $path = $this->file('bare.flac', MusicFixtures::flac([[0, MusicFixtures::streamInfo()], [3, 'SEEKTABLE']]));

        $out = MusicFixtures::readFlac($this->write($path, self::gains()));

        self::assertSame([0, 4, 3], array_column($out['blocks'], 'type'));
        self::assertSame(['REPLAYGAIN_TRACK_GAIN=-6.20 dB', 'REPLAYGAIN_TRACK_PEAK=0.988556'], MusicFixtures::readComments($out['blocks'][1]['body']));
        self::assertSame(MusicFixtures::AUDIO, $out['rest']);
    }

    public function testAFlacFileBehindAnId3TagKeepsTheTag(): void
    {
        $id3 = MusicFixtures::id3v23([['TIT2', "\x00Song"]]);
        $path = $this->file('prefixed.flac', MusicFixtures::flac([[0, MusicFixtures::streamInfo()]], $id3));

        $bytes = $this->write($path, self::gains());

        self::assertStringStartsWith($id3 . 'fLaC', $bytes);
        self::assertSame(MusicFixtures::AUDIO, MusicFixtures::readFlac($bytes)['rest']);
    }

    public function testTheTagsReadBackAsWritten(): void
    {
        $path = $this->file('song.flac', MusicFixtures::flac([[0, MusicFixtures::streamInfo()], [6, MusicFixtures::picture(0, 'image/jpeg', 'NO KIND')]]));

        $contents = $this->read($path);

        self::assertCount(1, $contents->covers(), 'A picture of no stated kind is the cover a player shows.');
        self::assertFalse($contents->has('REPLAYGAIN_TRACK_GAIN'));
    }

    public function testAnOpusStreamTakesItsCommentAndAMuchLargerCoverAndKeepsEveryAudioPage(): void
    {
        $serial = 0x1234;
        $head = 'OpusHead' . "\x01\x02\x38\x01\x80\xBB\x00\x00\x00\x00\x00";
        $tags = 'OpusTags' . MusicFixtures::vorbisComment(['TITLE=Song', 'R128_TRACK_GAIN=100']) . "\x01BINARY";
        $audio = [str_repeat('a', 300), str_repeat('b', 255), 'c', str_repeat('d', 700)];
        $file = MusicFixtures::oggPacketsPage(2, 0, $serial, 0, $head)
            . MusicFixtures::oggPacketsPage(0, 0, $serial, 1, $tags)
            . MusicFixtures::oggPacketsPage(0, 960, $serial, 2, $audio[0], $audio[1])
            . MusicFixtures::oggPacketsPage(0, 1920, $serial, 3, $audio[2])
            . MusicFixtures::oggPacketsPage(4, 2880, $serial, 4, $audio[3]);
        $path = $this->file('song.opus', $file);
        // A cover of 100,000 bytes takes the comment over many pages, so every later page moves on.
        $big = self::cover() . str_repeat("\x00", 100000);

        $pages = MusicFixtures::readOgg($this->write($path, new MusicTagEdit(['R128_TRACK_GAIN' => '-3584'], ['REPLAYGAIN_TRACK_GAIN'], new EmbeddedPicture(3, 'image/jpeg', $big))));

        self::assertSame(range(0, count($pages) - 1), array_column($pages, 'sequence'));
        self::assertSame(array_fill(0, count($pages), true), array_column($pages, 'crcOk'));
        self::assertGreaterThan(5, count($pages));
        $packets = MusicFixtures::oggPackets($pages);
        self::assertSame($head, $packets[0]);
        self::assertSame($audio, array_slice($packets, 2));
        $comment = substr($packets[1], 8);
        self::assertStringEndsWith("\x01BINARY", $comment, 'The binary data after an Opus comment stays.');
        $comments = MusicFixtures::readComments($comment);
        self::assertSame(['TITLE=Song', 'R128_TRACK_GAIN=-3584'], array_slice($comments, 0, 2));
        self::assertStringStartsWith('METADATA_BLOCK_PICTURE=', $comments[2]);
        self::assertSame([960, 1920, 2880], array_map(static fn(array $page): int => MusicFixtures::int('P', $page['granule']), array_slice($pages, -3)));
        self::assertSame(4, $pages[count($pages) - 1]['type'], 'The last page keeps its end-of-stream mark.');
    }

    public function testAVorbisStreamKeepsItsSetupPacketAndItsFramingBit(): void
    {
        $serial = 77;
        $ident = "\x01vorbis" . str_repeat("\x02", 23);
        $comment = "\x03vorbis" . MusicFixtures::vorbisComment(['ARTIST=Band']) . "\x01";
        $setup = "\x05vorbis" . str_repeat('S', 600);
        $file = MusicFixtures::oggPacketsPage(2, 0, $serial, 0, $ident)
            . MusicFixtures::oggPacketsPage(0, 0, $serial, 1, $comment, $setup)
            . MusicFixtures::oggPacketsPage(4, 4096, $serial, 2, 'AUDIO');
        $path = $this->file('song.ogg', $file);

        $pages = MusicFixtures::readOgg($this->write($path, self::gains()));
        $packets = MusicFixtures::oggPackets($pages);

        self::assertSame([$ident, $setup, 'AUDIO'], [$packets[0], $packets[2], $packets[3]]);
        self::assertStringEndsWith("\x01", $packets[1]);
        self::assertSame(['ARTIST=Band', 'REPLAYGAIN_TRACK_GAIN=-6.20 dB', 'REPLAYGAIN_TRACK_PEAK=0.988556'], MusicFixtures::readComments(substr($packets[1], 7)));
        self::assertSame(array_fill(0, count($pages), true), array_column($pages, 'crcOk'));
    }

    public function testAnOggFlacStreamThatCountsItsHeadersStopsBeforeItsFirstFrame(): void
    {
        $serial = 9;
        // One header packet after the first, counted, and not marked as the last, as TagLib writes it.
        $first = "\x7FFLAC\x01\x00\x00\x01fLaC" . "\x00\x00\x00\x22" . MusicFixtures::streamInfo();
        $comment = "\x04\x00\x00\x0F" . MusicFixtures::vorbisComment(['A=B'], 'v');
        $frame = "\xFF\xF8" . str_repeat('F', 50);
        $file = MusicFixtures::oggPacketsPage(2, 0, $serial, 0, $first)
            . MusicFixtures::oggPacketsPage(0, 0, $serial, 1, $comment)
            . MusicFixtures::oggPacketsPage(4, 4096, $serial, 2, $frame);
        $path = $this->file('song.oga', $file);

        $packets = MusicFixtures::oggPackets(MusicFixtures::readOgg($this->write($path, self::gains(self::cover()))));

        self::assertCount(3, $packets);
        self::assertSame($frame, $packets[2]);
        self::assertSame(0x84, ord($packets[1][0]), 'The comment block is the last header block and says so.');
        $comments = MusicFixtures::readComments(substr($packets[1], 4));
        self::assertSame(['A=B', 'REPLAYGAIN_TRACK_GAIN=-6.20 dB', 'REPLAYGAIN_TRACK_PEAK=0.988556'], array_slice($comments, 0, 3));
        self::assertStringStartsWith('METADATA_BLOCK_PICTURE=', $comments[3], 'Ogg FLAC keeps the cover in its comment, where TagLib and mutagen read it.');
        self::assertSame("\x00\x01", substr($packets[0], 7, 2), 'The count of header packets stays right.');
    }

    public function testAudioThatSharesTheLastHeaderPageMovesToAPageOfItsOwn(): void
    {
        $serial = 3;
        $head = 'OpusHead' . str_repeat("\x00", 11);
        $tags = 'OpusTags' . MusicFixtures::vorbisComment([]);
        $file = MusicFixtures::oggPacketsPage(2, 0, $serial, 0, $head)
            . MusicFixtures::oggPacketsPage(0, 960, $serial, 1, $tags, 'FIRST-AUDIO')
            . MusicFixtures::oggPacketsPage(4, 1920, $serial, 2, 'MORE-AUDIO');
        $path = $this->file('shared.opus', $file);

        $pages = MusicFixtures::readOgg($this->write($path, self::gains()));

        self::assertSame(['FIRST-AUDIO', 'MORE-AUDIO'], array_slice(MusicFixtures::oggPackets($pages), 2));
        self::assertSame(960, MusicFixtures::int('P', $pages[2]['granule']), 'The audio keeps the granule position of the page it was on.');
        self::assertSame(array_fill(0, count($pages), true), array_column($pages, 'crcOk'));
    }
}
