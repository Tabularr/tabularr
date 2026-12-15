<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Pipeline\Services;

use App\Core\Models\Result;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Metadata\Providers\MkvMergeProvider;
use App\MediaProcessing\Pipeline\Processors\FfprobeClient;
use App\MediaProcessing\Pipeline\Services\MkvSourceTracks;
use App\MediaProcessing\Pipeline\Services\Mp4TrackTitles;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\SpyLogger;

/** The options give each track what its container holds and mkvmerge does not read from it. */
final class MkvSourceTracksTest extends TestCase
{
    /**
     * @param array<string, mixed> $identified
     * @param list<array<string, mixed>> $streams
     * @param array<int, array{title: string, forced: bool}>|null $mp4 null when MediaInfo is not asked
     */
    private function tracks(array $identified, array $streams, ?array $mp4 = null, string $title = ''): MkvSourceTracks
    {
        $mkvMerge = self::createStub(MkvMergeProvider::class);
        $mkvMerge->method('readFresh')->willReturn(Result::successWithArray($identified));
        $ffprobe = self::createStub(FfprobeClient::class);
        $ffprobe->method('container')->willReturn(Result::successWithArray(['streams' => $streams, 'title' => $title]));
        $titles = $this->createMock(Mp4TrackTitles::class);
        $titles->expects($mp4 === null ? self::never() : self::once())->method('describe')->willReturn(Result::successWithArray($mp4 ?? []));

        return new MkvSourceTracks($mkvMerge, $ffprobe, $titles, new LanguageUtils(), new ResultHandler(new SpyLogger()));
    }

    /**
     * @param array<string, mixed> $properties
     * @return array<string, mixed>
     */
    private static function mkv(int $id, string $type, array $properties = []): array
    {
        return ['id' => $id, 'type' => $type, 'properties' => $properties];
    }

    /**
     * @param list<array<string, mixed>> $tracks
     * @return array<string, mixed>
     */
    private static function container(string $type, array $tracks): array
    {
        return ['container' => ['type' => $type, 'recognized' => true, 'supported' => true], 'tracks' => $tracks];
    }

    /**
     * @param array<string, string> $tags
     * @param list<string> $dispositions
     * @return array<string, mixed>
     */
    private static function stream(int $index, string $type, ?string $id = null, array $tags = [], array $dispositions = []): array
    {
        return ['index' => $index, 'codec_type' => $type, 'tags' => $tags, 'disposition' => array_fill_keys($dispositions, 1)]
            + ($id === null ? [] : ['id' => $id]);
    }

    /** @return list<string> */
    private function options(MkvSourceTracks $tracks, string $path): array
    {
        $result = $tracks->options($path);
        self::assertTrue($result->isSuccess(), $result->getMessage());

        return $result->getValue();
    }

    /** MediaInfo reads the titles and the forced flag of a text track, and FFmpeg the rest. */
    public function testAnMp4GivesItsTitlesAndEveryFlag(): void
    {
        $options = $this->options($this->tracks(
            self::container('MP4/QuickTime', [
                self::mkv(0, 'video', ['number' => 1, 'language' => 'und']),
                self::mkv(1, 'audio', ['number' => 2, 'language' => 'eng']),
                self::mkv(2, 'audio', ['number' => 3, 'language' => 'fre']),
                self::mkv(3, 'subtitles', ['number' => 4, 'language' => 'eng']),
                self::mkv(4, 'subtitles', ['number' => 5, 'language' => 'eng']),
            ]),
            [
                self::stream(0, 'video', '0x1', ['language' => 'und'], ['default']),
                self::stream(1, 'audio', '0x2', ['language' => 'eng']),
                self::stream(2, 'audio', '0x3', ['language' => 'fra'], ['default', 'comment']),
                self::stream(3, 'subtitle', '0x4', ['language' => 'eng'], ['forced']),
                self::stream(4, 'subtitle', '0x5', ['language' => 'eng'], ['hearing_impaired', 'captions']),
                self::stream(5, 'data', '0x9'),
                self::stream(6, 'video', '0x0', [], ['attached_pic']),
            ],
            [
                0 => ['title' => 'Picture', 'forced' => false],
                1 => ['title' => '', 'forced' => false],
                2 => ['title' => 'Commentaire', 'forced' => false],
                3 => ['title' => 'Signs', 'forced' => false],
                4 => ['title' => '', 'forced' => true],
            ],
        ), '/media/a.mp4');

        self::assertSame([
            '--track-name', '0:Picture', '--default-track-flag', '0:1', '--forced-display-flag', '0:0',
            '--track-name', '1:', '--default-track-flag', '1:0', '--forced-display-flag', '1:0',
            '--track-name', '2:Commentaire', '--default-track-flag', '2:1', '--forced-display-flag', '2:0', '--commentary-flag', '2:1',
            '--track-name', '3:Signs', '--default-track-flag', '3:0', '--forced-display-flag', '3:1',
            '--track-name', '4:', '--default-track-flag', '4:0', '--forced-display-flag', '4:1', '--hearing-impaired-flag', '4:1',
        ], $options);
    }

    /** FFmpeg lists a cover that is stored before the tracks first, and MediaInfo lists none. */
    public function testACoverBeforeTheTracksMovesNoTitleAndNoForcedFlag(): void
    {
        $options = $this->options($this->tracks(
            self::container('MP4/QuickTime', [
                self::mkv(0, 'video', ['number' => 1]),
                self::mkv(1, 'audio', ['number' => 2]),
                self::mkv(2, 'audio', ['number' => 3]),
                self::mkv(3, 'subtitles', ['number' => 4]),
            ]),
            [
                self::stream(0, 'video', '0x0', [], ['attached_pic']),
                self::stream(1, 'video', '0x1', [], ['default']),
                self::stream(2, 'audio', '0x2', [], ['default']),
                self::stream(3, 'audio', '0x3'),
                self::stream(4, 'subtitle', '0x4'),
            ],
            [
                0 => ['title' => '', 'forced' => false],
                1 => ['title' => '', 'forced' => false],
                2 => ['title' => 'Commentary', 'forced' => false],
                3 => ['title' => 'Signs', 'forced' => true],
            ],
        ), '/media/a.mp4');

        self::assertSame([
            '--track-name', '0:', '--default-track-flag', '0:1', '--forced-display-flag', '0:0',
            '--track-name', '1:', '--default-track-flag', '1:1', '--forced-display-flag', '1:0',
            '--track-name', '2:Commentary', '--default-track-flag', '2:0', '--forced-display-flag', '2:0',
            '--track-name', '3:Signs', '--default-track-flag', '3:0', '--forced-display-flag', '3:1',
        ], $options);
    }

    /** mkvmerge reads no language from a QuickTime file, and leaves its text tracks out. */
    public function testAMovGivesItsLanguagesByTrackId(): void
    {
        $options = $this->options($this->tracks(
            self::container('MP4/QuickTime', [
                self::mkv(0, 'video', ['number' => 2]),
                self::mkv(1, 'audio', ['number' => 3]),
                self::mkv(2, 'audio', ['number' => 4]),
            ]),
            [
                self::stream(0, 'subtitle', '0x1', ['language' => 'fra'], ['default']),
                self::stream(1, 'video', '0x2', [], ['default']),
                self::stream(2, 'audio', '0x3', ['language' => 'jpn']),
                self::stream(3, 'audio', '0x4', ['language' => 'und']),
            ],
            [2 => ['title' => 'Japanese', 'forced' => false]],
        ), '/media/a.mov');

        self::assertSame([
            '--track-name', '0:', '--default-track-flag', '0:1', '--forced-display-flag', '0:0',
            '--track-name', '1:Japanese', '--language', '1:ja', '--default-track-flag', '1:0', '--forced-display-flag', '1:0',
            '--track-name', '2:', '--default-track-flag', '2:0', '--forced-display-flag', '2:0',
        ], $options);
    }

    /** An AVI has stream titles and no flag, so its default flags stay as mkvmerge sets them. */
    public function testAContainerWithoutFlagsGivesItsTitlesAlone(): void
    {
        $options = $this->options($this->tracks(
            self::container('AVI', [self::mkv(0, 'video'), self::mkv(1, 'audio'), self::mkv(2, 'audio')]),
            [
                self::stream(0, 'video', null, ['title' => 'Picture']),
                self::stream(1, 'audio', null, ['title' => 'English']),
                self::stream(2, 'audio', null, ['title' => ' ']),
            ],
        ), '/media/a.avi');

        self::assertSame(['--track-name', '0:Picture', '--track-name', '1:English'], $options);
    }

    /** A transport stream says which audio describes the picture. One id can be two tracks of the output. */
    public function testATransportStreamGivesItsRoles(): void
    {
        $options = $this->options($this->tracks(
            self::container('MPEG transport stream', [
                self::mkv(0, 'video', ['number' => 256]),
                self::mkv(1, 'audio', ['number' => 257, 'language' => 'eng']),
                self::mkv(2, 'audio', ['number' => 257, 'language' => 'eng']),
                self::mkv(3, 'audio', ['number' => 258, 'language' => 'eng']),
            ]),
            [
                self::stream(0, 'video', '0x100'),
                self::stream(1, 'audio', '0x101', ['language' => 'eng']),
                self::stream(2, 'audio', '0x102', ['language' => 'eng'], ['visual_impaired', 'descriptions']),
            ],
        ), '/media/a.ts');

        self::assertSame(['--visual-impaired-flag', '3:1'], $options);
    }

    /** An Ogg track's number is a serial FFmpeg does not report, so the order within a kind pairs the tracks. */
    public function testAnOggGivesTheTitleMkvmergeDoesNotRead(): void
    {
        $options = $this->options($this->tracks(
            self::container('Ogg/OGM', [
                self::mkv(0, 'video', ['number' => -871718191]),
                self::mkv(1, 'audio', ['number' => 1528588260, 'language' => 'eng', 'track_name' => 'English']),
                self::mkv(2, 'audio', ['number' => 443996461, 'language' => 'jpn', 'track_name' => 'Japanese']),
            ]),
            [
                self::stream(0, 'video', null, ['title' => 'Picture']),
                self::stream(1, 'audio', null, ['title' => 'English', 'language' => 'eng']),
                self::stream(2, 'audio', null, ['title' => 'Japanese', 'language' => 'jpn']),
            ],
        ), '/media/a.ogm');

        self::assertSame(['--track-name', '0:Picture'], $options);
    }

    /** mkvmerge takes an argument that starts with @ as the name of a file, and fails where there is none. */
    public function testAFileTitleMkvmergeWouldReadAsAFileIsLeftOut(): void
    {
        $tracks = fn(string $title): MkvSourceTracks => $this->tracks(self::container('AVI', [self::mkv(0, 'video')]), [self::stream(0, 'video', null, ['title' => '@home'])], title: $title);

        self::assertSame(['--track-name', '0:@home'], $this->options($tracks('@midnight'), '/media/a.avi'));
        self::assertSame(['--title', 'At @midnight', '--track-name', '0:@home'], $this->options($tracks('At @midnight'), '/media/a.avi'));
    }

    /** The parts of a join are compared by what their tracks are written with. */
    public function testTheIdentificationIsGivenWhatTheOptionsSet(): void
    {
        $identified = self::container('MP4/QuickTime', [
            self::mkv(0, 'audio', ['number' => 1, 'codec_id' => 'mp4a', 'language' => 'und']),
            self::mkv(1, 'subtitles', ['number' => 2, 'language' => 'eng']),
            ['id' => 2, 'type' => 'buttons'],
        ]);
        $tracks = $this->tracks($identified, [
            self::stream(0, 'audio', '0x1', ['language' => 'jpn'], ['default']),
            self::stream(1, 'subtitle', '0x2', ['language' => 'eng']),
        ], [0 => ['title' => 'Japanese', 'forced' => false], 1 => ['title' => '', 'forced' => true]]);

        $labeled = $tracks->labeled('/media/a.mp4', $identified);

        self::assertTrue($labeled->isSuccess(), $labeled->getMessage());
        self::assertSame([
            self::mkv(0, 'audio', ['number' => 1, 'codec_id' => 'mp4a', 'language' => 'ja', 'track_name' => 'Japanese', 'default_track' => true, 'forced_track' => false]),
            self::mkv(1, 'subtitles', ['number' => 2, 'language' => 'eng', 'track_name' => '', 'default_track' => false, 'forced_track' => true]),
            ['id' => 2, 'type' => 'buttons'],
        ], $labeled->getValue()['tracks']);
    }

    /** An AVI has no flag to compare, and a Matroska file's own properties stay. */
    public function testTheIdentificationOfAFileWithoutFlagsGetsNone(): void
    {
        $avi = self::container('AVI', [self::mkv(0, 'audio')]);
        $labeled = $this->tracks($avi, [self::stream(0, 'audio', null, ['title' => 'English'])])->labeled('/media/a.avi', $avi);
        self::assertTrue($labeled->isSuccess(), $labeled->getMessage());
        self::assertSame([self::mkv(0, 'audio', ['track_name' => 'English', 'language' => ''])], $labeled->getValue()['tracks']);

        $mkv = self::container('Matroska', [self::mkv(0, 'audio', ['track_name' => 'English', 'default_track' => true])]);
        $labeled = $this->tracks($mkv, [])->labeled('/media/a.mkv', $mkv);
        self::assertTrue($labeled->isSuccess(), $labeled->getMessage());
        self::assertSame($mkv, $labeled->getValue());
    }

    /** A track MediaInfo does not list keeps the title mkvmerge reads. */
    public function testATrackOfAnMp4MediaInfoDoesNotListKeepsItsTitle(): void
    {
        $identified = self::container('MP4/QuickTime', [self::mkv(0, 'audio', ['number' => 1, 'track_name' => 'English'])]);

        self::assertSame(
            ['--track-name', '0:English', '--default-track-flag', '0:0', '--forced-display-flag', '0:0'],
            $this->options($this->tracks($identified, [self::stream(0, 'audio', '0x1')], []), '/media/a.mp4'),
        );
    }

    /** mkvmerge 103 reads the titles of an MP4, and gives a track with none the title before it. */
    public function testAnUntitledTrackOfAnMp4IsSaidToHaveNoTitle(): void
    {
        $options = $this->options($this->tracks(
            self::container('MP4/QuickTime', [
                self::mkv(0, 'audio', ['number' => 1, 'track_name' => 'English']),
                self::mkv(1, 'audio', ['number' => 2]),
            ]),
            [self::stream(0, 'audio', '0x1', ['title' => 'Other']), self::stream(1, 'audio', '0x2', ['title' => 'Other'])],
            [0 => ['title' => 'English', 'forced' => false], 1 => ['title' => '', 'forced' => false]],
        ), '/media/a.mp4');

        self::assertSame([
            '--track-name', '0:English', '--default-track-flag', '0:0', '--forced-display-flag', '0:0',
            '--track-name', '1:', '--default-track-flag', '1:0', '--forced-display-flag', '1:0',
        ], $options);
    }

    /** mkvmerge reads the title of an MP4 itself, and of an AVI not. */
    public function testTheFilesOwnTitleIsSetWhereMkvmergeReadsNone(): void
    {
        $avi = self::container('AVI', [self::mkv(0, 'video')]);
        self::assertSame(['--title', 'A Film'], $this->options($this->tracks($avi, [self::stream(0, 'video')], title: ' A Film '), '/media/a.avi'));

        $avi['container'] = ['type' => 'AVI', 'supported' => true, 'properties' => ['title' => 'Read']];
        self::assertSame([], $this->options($this->tracks($avi, [self::stream(0, 'video')], title: 'A Film'), '/media/a.avi'));
    }

    public function testTracksThatCannotBeToldApartGetNoOption(): void
    {
        $options = $this->options($this->tracks(
            self::container('AVI', [self::mkv(0, 'video'), self::mkv(1, 'audio')]),
            [
                self::stream(0, 'video', null, ['title' => 'Picture']),
                self::stream(1, 'audio', null, ['title' => 'English']),
                self::stream(2, 'audio', null, ['title' => 'Japanese']),
            ],
        ), '/media/a.avi');

        self::assertSame(['--track-name', '0:Picture'], $options);
    }

    /** mkvmerge copies every property of a Matroska file, and refuses a file it cannot read itself. */
    #[TestWith(['Matroska', true])]
    #[TestWith(['Windows Media (ASF/WMV)', false])]
    public function testAFileMkvmergeReadsWholeOrNotAtAllIsNotProbed(string $type, bool $supported): void
    {
        $mkvMerge = self::createStub(MkvMergeProvider::class);
        $mkvMerge->method('readFresh')->willReturn(Result::successWithArray([
            'container' => ['type' => $type, 'supported' => $supported],
            'tracks' => $supported ? [self::mkv(0, 'video')] : [],
        ]));
        $ffprobe = $this->createMock(FfprobeClient::class);
        $ffprobe->expects(self::never())->method('container');
        $tracks = new MkvSourceTracks($mkvMerge, $ffprobe, self::createStub(Mp4TrackTitles::class), new LanguageUtils(), new ResultHandler(new SpyLogger()));

        self::assertSame([], $this->options($tracks, '/media/a.webm'));
    }

    /** @return iterable<string, array{string}> */
    public static function tools(): iterable
    {
        yield 'mkvmerge' => ['mkvmerge'];
        yield 'ffprobe' => ['ffprobe'];
        yield 'MediaInfo' => ['mediainfo'];
    }

    /** A conversion that would clear what could not be read does not run. */
    #[DataProvider('tools')]
    public function testAReadThatFailsFailsTheOptions(string $failing): void
    {
        $answer = static fn(string $tool, array $value): Result => $tool === $failing ? Result::commandFailure($tool . ' failed') : Result::successWithArray($value);
        $mkvMerge = self::createStub(MkvMergeProvider::class);
        $mkvMerge->method('readFresh')->willReturn($answer('mkvmerge', self::container('MP4/QuickTime', [self::mkv(0, 'video')])));
        $ffprobe = self::createStub(FfprobeClient::class);
        $ffprobe->method('container')->willReturn($answer('ffprobe', ['streams' => [self::stream(0, 'video')], 'title' => '']));
        $titles = self::createStub(Mp4TrackTitles::class);
        $titles->method('describe')->willReturn($answer('mediainfo', []));

        self::assertTrue((new MkvSourceTracks($mkvMerge, $ffprobe, $titles, new LanguageUtils(), new ResultHandler(new SpyLogger())))->options('/media/a.mp4')->isFailure());
    }

    /**
     * An edit names a track as MediaInfo counts it, and mkvmerge gets its own id for the track. The
     * track number pairs them when both tools know it, the order within a kind does otherwise, and
     * a track mkvmerge does not read has no id.
     */
    public function testEachTrackGetsTheIdMkvmergeGivesIt(): void
    {
        $wanted = [
            ['key' => 0, 'kind' => 'video', 'number' => 1],
            ['key' => 2, 'kind' => 'audio', 'number' => 3],
            ['key' => 3, 'kind' => 'audio', 'number' => 4],
            ['key' => 4, 'kind' => 'subtitle', 'number' => 5],
        ];
        $ids = fn(mixed ...$tracks): Result => $this->tracks(['container' => ['type' => 'QuickTime/MP4', 'supported' => true], 'tracks' => $tracks], [], null)->trackIds('/media/a.mov', $wanted);

        $numbered = $ids(self::mkv(0, 'video', ['number' => 1]), self::mkv(1, 'audio', ['number' => 4]), self::mkv(2, 'audio', ['number' => 3]));
        self::assertSame([0 => 0, 3 => 1, 2 => 2], $numbered->getValue(), 'the subtitle track is not read');

        $counted = $ids(self::mkv(0, 'video'), self::mkv(1, 'audio'), self::mkv(2, 'audio'), self::mkv(3, 'subtitles'));
        self::assertSame([0 => 0, 2 => 1, 3 => 2, 4 => 3], $counted->getValue());

        $unsure = $ids(self::mkv(0, 'video'), self::mkv(1, 'audio'));
        self::assertTrue($unsure->isFailure(), 'one of the two audio tracks is missing, and nothing says which');
    }
}
