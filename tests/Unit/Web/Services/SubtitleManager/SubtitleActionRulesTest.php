<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Services\SubtitleManager;

use App\Core\Utils\NameMark;
use App\MediaProcessing\Subtitles\Inventory\SourceFingerprint;
use App\MediaProcessing\Subtitles\Inventory\SubtitleFormat;
use App\MediaProcessing\Subtitles\Inventory\SubtitleInventoryFactory;
use App\MediaProcessing\Subtitles\Inventory\VideoSubtitles;
use App\MediaProcessing\Subtitles\Inventory\SubtitleOrigin;
use App\MediaProcessing\Subtitles\Inventory\SubtitleSource;
use App\MediaProcessing\Subtitles\Inventory\WaitingVideoTrack;
use App\Web\Services\SubtitleManager\SubtitleAction;
use App\Web\Services\SubtitleManager\SubtitleActionRules;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Subtitles\SubtitleSourceBuilder;

final class SubtitleActionRulesTest extends TestCase
{
    /** @return iterable<string, array{string, SubtitleFormat, list<string>}> */
    public static function embeddedTracks(): iterable
    {
        $embedded = SubtitleActionRules::EMBED_EMBEDDED;
        $image = SubtitleActionRules::IMAGE_BASED;
        $trackEdit = SubtitleActionRules::TRACK_EDIT_CONTAINER;
        $notRewritable = SubtitleActionRules::CONTAINER_NOT_REWRITABLE;
        $noConvert = SubtitleActionRules::CONVERT_EMBEDDED_SRT;
        $mkvOnly = SubtitleActionRules::EXTRACT_CONTAINER;
        $cover = SubtitleActionRules::COVER_FORMAT;
        $sync = SubtitleActionRules::SYNC_FORMAT;

        // The container and format, then the Name, Clean, Fix, Edit, Basic Sync, Convert, Cover,
        // Extract, Embed and Move to Trash refusals.
        yield 'SRT in MKV' => ['mkv', SubtitleFormat::Srt, ['', '', '', '', '', $noConvert, $cover, '', $embedded, '']];
        yield 'ASS in MKV' => ['mkv', SubtitleFormat::Ass, ['', '', SubtitleActionRules::FIX_FORMAT, '', $sync, '', $cover, '', $embedded, '']];
        yield 'WebVTT in MKV' => ['mkv', SubtitleFormat::WebVtt, ['', SubtitleActionRules::CLEAN_FORMAT, SubtitleActionRules::FIX_FORMAT, '', $sync, '', $cover, '', $embedded, '']];
        yield 'Timed Text in MP4' => ['mp4', SubtitleFormat::TimedText, ['', '', '', '', '', $noConvert, $cover, $mkvOnly, $embedded, '']];
        yield 'PGS in MKV' => ['mkv', SubtitleFormat::Pgs, ['', $image, $image, $image, $image, $image, $image, '', $embedded, '']];
        yield 'DVB in MKV' => ['mkv', SubtitleFormat::Dvb, ['', $image, $image, $image, $image, $image, $image, SubtitleActionRules::EXTRACT_FORMAT, $embedded, '']];
        yield 'SSA in MKV' => ['mkv', SubtitleFormat::Ssa, ['', '', SubtitleActionRules::FIX_FORMAT, '', $sync, '', $cover, '', $embedded, '']];
        yield 'SRT in AVI' => ['avi', SubtitleFormat::Srt, ['', $notRewritable, $notRewritable, SubtitleActionRules::EDIT_CONTAINER, $notRewritable, $noConvert, $cover, $mkvOnly, $embedded, '']];
        yield 'ASS in MOV' => ['mov', SubtitleFormat::Ass, ['', '', SubtitleActionRules::FIX_FORMAT, '', $sync, '', $cover, $mkvOnly, $embedded, '']];
    }

    /** @param list<string> $refusals */
    #[DataProvider('embeddedTracks')]
    public function testEachActionJudgesAnEmbeddedTrackByItsFormatAndContainer(string $container, SubtitleFormat $format, array $refusals): void
    {
        $path = '/tv/Show/Show - S01E01.' . $container;
        $track = SubtitleSourceBuilder::embedded(1, $path, $format);

        self::assertSame(self::keyed($refusals, in_array($track->format, [SubtitleFormat::Srt, SubtitleFormat::TimedText], true)), (new SubtitleActionRules())->refusals($track, '', $path));
    }

    /** @return iterable<string, array{string, string, list<string>}> */
    public static function externalFiles(): iterable
    {
        $image = SubtitleActionRules::IMAGE_BASED;
        $external = SubtitleActionRules::EXTRACT_EXTERNAL;
        $fix = SubtitleActionRules::FIX_FORMAT;
        $cover = SubtitleActionRules::COVER_FORMAT;
        $sync = SubtitleActionRules::SYNC_FORMAT;
        $editFormat = SubtitleActionRules::EDIT_FORMAT;

        // The file's extension and its video's, then the refusals in the order above.
        yield 'SRT' => ['srt', 'mkv', ['', '', '', '', '', '', '', $external, '', '']];
        yield 'ASS' => ['ass', 'mkv', ['', '', $fix, '', '', '', $cover, $external, '', '']];
        yield 'SSA' => ['ssa', 'mkv', ['', '', $fix, '', '', '', $cover, $external, '', '']];
        yield 'WebVTT' => ['vtt', 'mp4', ['', SubtitleActionRules::CLEAN_FORMAT, '', '', '', '', $cover, $external, '', '']];
        yield 'PGS' => ['sup', 'mkv', ['', $image, $image, $image, $image, $image, $image, $external, '', '']];
        yield 'SAMI' => ['smi', 'mkv', ['', SubtitleActionRules::CLEAN_FORMAT, $fix, $editFormat, $sync, SubtitleActionRules::CONVERT_FORMAT, $cover, $external, SubtitleActionRules::EMBED_FORMAT, '']];
        yield 'SRT beside an AVI' => ['srt', 'avi', ['', '', '', '', '', '', '', $external, '', '']];
        yield 'SRT beside a WMV' => ['srt', 'wmv', ['', '', '', '', '', '', '', $external, SubtitleActionRules::EMBED_CONTAINER, '']];
        yield 'SRT beside a disc image' => ['srt', 'iso', ['', '', '', '', '', '', '', $external, SubtitleActionRules::EMBED_CONTAINER, '']];
    }

    /** @param list<string> $refusals */
    #[DataProvider('externalFiles')]
    public function testEachActionJudgesAnExternalFileByItsFormatAndItsVideo(string $extension, string $container, array $refusals): void
    {
        $file = SubtitleSourceBuilder::external(1, '/tv/Show/Show - S01E01.en.' . $extension);

        self::assertSame(self::keyed($refusals, $extension === 'srt'), (new SubtitleActionRules())->refusals($file, '', '/tv/Show/Show - S01E01.' . $container));
    }

    /** @return iterable<string, array{0: SubtitleSource, 1: string, 2: array<string, string>}> */
    public static function conversions(): iterable
    {
        $base = '/tv/Show/Show - S01E01.';
        $srt = SubtitleSourceBuilder::external(1, $base . 'en.srt');
        $pgs = SubtitleSourceBuilder::external(1, $base . 'en.sup');

        yield 'a text file into an MKV' => [$srt, $base . 'mkv', []];
        yield 'a text file into an MP4' => [$srt, $base . 'mp4', []];
        yield 'a text file into an M4V' => [$srt, $base . 'm4v', []];
        yield 'a text file into a MOV' => [$srt, $base . 'mov', ['embed' => 'mov']];
        yield 'a text file into an AVI' => [$srt, $base . 'avi', ['embed' => 'avi']];
        yield 'an image file into an MKV' => [$pgs, $base . 'mkv', []];
        yield 'an image file into an MP4' => [$pgs, $base . 'mp4', ['embed' => 'mp4']];
        yield 'an image file into an M4V' => [$pgs, $base . 'm4v', ['embed' => 'm4v']];
        yield 'a track in an MKV' => [SubtitleSourceBuilder::embedded(1, $base . 'mkv', SubtitleFormat::Srt), $base . 'mkv', []];
        yield 'a track in an MP4' => [SubtitleSourceBuilder::embedded(1, $base . 'mp4', SubtitleFormat::Srt), $base . 'mp4', []];
    }

    /** @param array<string, string> $expected */
    #[DataProvider('conversions')]
    public function testEmbedAndTheTrackEditsNameTheFormatTheyConvert(SubtitleSource $source, string $videoPath, array $expected): void
    {
        self::assertSame($expected, (new SubtitleActionRules())->conversions($source, $videoPath));
    }

    /** A track of a video no task can convert to MKV is edited as a file, which the refusal says. */
    public function testEditSaysWhatToDoForATrackOfAVideoItCannotWrite(): void
    {
        $rules = new SubtitleActionRules();

        self::assertSame(SubtitleActionRules::EDIT_CONTAINER, $rules->refusal(SubtitleAction::Edit, SubtitleSourceBuilder::embedded(1, '/tv/Show/Show - S01E01.webm', SubtitleFormat::WebVtt), ''));
        self::assertSame(SubtitleActionRules::EDIT_CONTAINER_NOT_CONVERTIBLE, $rules->refusal(SubtitleAction::Edit, SubtitleSourceBuilder::embedded(1, '/tv/Show/Show - S01E01.wmv', SubtitleFormat::Srt), ''));
    }

    public function testALabelAndARemovedTrackConvertAVideoEditTracksCannotWrite(): void
    {
        $path = '/tv/Show/Show - S01E01.webm';
        $track = SubtitleSourceBuilder::embedded(1, $path, SubtitleFormat::Srt);

        self::assertSame(
            [SubtitleAction::Label->value => 'webm', SubtitleAction::Trash->value => 'webm'],
            (new SubtitleActionRules())->conversions($track, $path),
        );
    }

    public function testARefusedWriteRefusesEveryActionWithTheLibrarysReason(): void
    {
        $track = SubtitleSourceBuilder::embedded(1, '/tv/Show/Show - S01E01.mkv', SubtitleFormat::Pgs);
        $reason = 'This library is read only: /tv. Change its access in Settings → Libraries.';

        foreach (SubtitleAction::cases() as $action) {
            self::assertSame($reason, (new SubtitleActionRules())->refusal($action, $track, $reason));
        }
    }

    /**
     * A text track a run wrote into a copy that waits in Staged Files is changed by Edit, and by Spelling when
     * it is SRT, and every other step says it works on the track once the output is accepted. A track of a copy that
     * Edit reads no cues of says so as Edit does for a file.
     */
    public function testATrackOfAWaitingCopyIsChangedByEditAndSpellingAloneAndTheOtherStepsSayWhy(): void
    {
        $copy = '/tv/Show/.tmp/Show - S01E01.mkv';
        $factory = new SubtitleInventoryFactory();
        $ass = $factory->waitingTrack(new WaitingVideoTrack(41, 12, '/tv/Show/Show - S01E01.mkv', $copy, 1, 'Signs', 'eng', 'en', 'ass', false, false, new SourceFingerprint(10, 1)));
        $sami = $factory->waitingTrack(new WaitingVideoTrack(41, 12, '/tv/Show/Show - S01E01.mkv', $copy, 2, '', '', '', 'smi', false, false, new SourceFingerprint(10, 1)));
        $rules = new SubtitleActionRules();

        foreach (SubtitleAction::cases() as $action) {
            $expected = match ($action) {
                SubtitleAction::Edit => '',
                SubtitleAction::Spelling => SubtitleActionRules::SPELLING_FORMAT,
                default => NameMark::fromStars(WaitingVideoTrack::ONLY_EDIT),
            };
            self::assertSame($expected, $rules->refusal($action, $ass, '', '/tv/Show/Show - S01E01.mkv'), $action->value);
        }
        self::assertSame(SubtitleActionRules::EDIT_FORMAT, $rules->refusal(SubtitleAction::Edit, $sami, ''));
    }

    /**
     * Spelling opens for an SRT whose video has an image-based track of its language, or of one nobody
     * named, because it shows the images of that track over the text.
     */
    public function testSpellingOpensOnlyWhereTheVideoHasImagesInTheLanguageOfTheSubtitle(): void
    {
        self::assertSame('', self::spellingOf([[SubtitleFormat::Srt, 'en'], [SubtitleFormat::Pgs, 'en']]));
        self::assertSame('', self::spellingOf([[SubtitleFormat::VobSub, '']]));
        self::assertSame(SubtitleActionRules::SPELLING_NO_IMAGES, self::spellingOf([[SubtitleFormat::Pgs, 'fr'], [SubtitleFormat::Srt, 'en']]));
        self::assertSame(SubtitleActionRules::SPELLING_NO_IMAGES, self::spellingOf([]));
        self::assertSame(SubtitleActionRules::SPELLING_FORMAT, self::spellingOf([[SubtitleFormat::Pgs, 'en']], 'ass'));
        self::assertSame(SubtitleActionRules::IMAGE_BASED, self::spellingOf([[SubtitleFormat::Pgs, 'en']], 'pgs'));
    }

    /**
     * Why Spelling does not open for a subtitle file in English beside a video with these tracks.
     *
     * @param list<array{0: SubtitleFormat, 1: string}> $tracks
     */
    private static function spellingOf(array $tracks, string $format = 'srt'): string
    {
        $source = static fn(SubtitleOrigin $origin, SubtitleFormat $format, string $language): SubtitleSource => new SubtitleSource($origin, 41, '/tv/Show.mkv', 'Show', '', null, 2, '', $language, $language, false, false, false, false, $format, '', null, null, null, null);
        $sources = [$own = $source(SubtitleOrigin::External, SubtitleFormat::from($format), 'en')];
        foreach ($tracks as [$trackFormat, $language]) {
            $sources[] = $source(SubtitleOrigin::Embedded, $trackFormat, $language);
        }

        return (new SubtitleActionRules())->refusal(SubtitleAction::Spelling, $own, '', '/tv/Show.mkv', new VideoSubtitles(41, '/tv/Show.mkv', 'Show', [], '', null, new SourceFingerprint(10, 1), $sources));
    }

    /**
     * The refusals in the order of the actions, without Sync to Audio, which reads what Basic
     * Sync reads and so refuses what Basic Sync refuses, in its own name, and without Spelling, which
     * refuses what Edit refuses, and any text but SRT.
     *
     * @param list<string> $refusals
     * @return array<string, string>
     */
    private static function keyed(array $refusals, bool $isSrt): array
    {
        $sync = $refusals[4];
        array_splice($refusals, 5, 0, [$sync === SubtitleActionRules::SYNC_FORMAT ? SubtitleActionRules::SPEECH_SYNC_FORMAT : $sync]);
        array_splice($refusals, 4, 0, [$refusals[3] !== '' || $isSrt ? $refusals[3] : SubtitleActionRules::SPELLING_FORMAT]);

        return array_combine(array_map(static fn(SubtitleAction $action): string => $action->value, SubtitleAction::cases()), $refusals);
    }
}
