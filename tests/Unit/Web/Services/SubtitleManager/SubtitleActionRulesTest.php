<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Services\SubtitleManager;

use App\MediaProcessing\Subtitles\Inventory\SubtitleFormat;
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

        // The container and format, then the Name, Clean, Fix, Basic Sync, Convert, Cover,
        // Extract, Embed and Move to Trash refusals.
        yield 'SRT in MKV' => ['mkv', SubtitleFormat::Srt, ['', '', '', '', $noConvert, $cover, '', $embedded, '']];
        yield 'ASS in MKV' => ['mkv', SubtitleFormat::Ass, ['', '', SubtitleActionRules::FIX_FORMAT, $sync, '', $cover, '', $embedded, '']];
        yield 'WebVTT in MKV' => ['mkv', SubtitleFormat::WebVtt, ['', SubtitleActionRules::CLEAN_FORMAT, SubtitleActionRules::FIX_FORMAT, $sync, '', $cover, '', $embedded, '']];
        yield 'Timed Text in MP4' => ['mp4', SubtitleFormat::TimedText, ['', '', '', '', $noConvert, $cover, $mkvOnly, $embedded, '']];
        yield 'PGS in MKV' => ['mkv', SubtitleFormat::Pgs, ['', $image, $image, $image, $image, $image, '', $embedded, '']];
        yield 'DVB in MKV' => ['mkv', SubtitleFormat::Dvb, ['', $image, $image, $image, $image, $image, SubtitleActionRules::EXTRACT_FORMAT, $embedded, '']];
        yield 'SRT in AVI' => ['avi', SubtitleFormat::Srt, [$trackEdit, $notRewritable, $notRewritable, $notRewritable, $noConvert, $cover, $mkvOnly, $embedded, $trackEdit]];
        yield 'ASS in MOV' => ['mov', SubtitleFormat::Ass, [$trackEdit, '', SubtitleActionRules::FIX_FORMAT, $sync, '', $cover, $mkvOnly, $embedded, $trackEdit]];
    }

    /** @param list<string> $refusals */
    #[DataProvider('embeddedTracks')]
    public function testEachActionJudgesAnEmbeddedTrackByItsFormatAndContainer(string $container, SubtitleFormat $format, array $refusals): void
    {
        $path = '/tv/Show/Show - S01E01.' . $container;
        $track = SubtitleSourceBuilder::embedded(1, $path, $format);

        self::assertSame(self::keyed($refusals), (new SubtitleActionRules())->refusals($track, '', $path));
    }

    /** @return iterable<string, array{string, string, list<string>}> */
    public static function externalFiles(): iterable
    {
        $image = SubtitleActionRules::IMAGE_BASED;
        $external = SubtitleActionRules::EXTRACT_EXTERNAL;
        $fix = SubtitleActionRules::FIX_FORMAT;
        $cover = SubtitleActionRules::COVER_FORMAT;
        $sync = SubtitleActionRules::SYNC_FORMAT;

        // The file's extension and its video's, then the refusals in the order above.
        yield 'SRT' => ['srt', 'mkv', ['', '', '', '', '', '', $external, '', '']];
        yield 'ASS' => ['ass', 'mkv', ['', '', $fix, '', '', $cover, $external, '', '']];
        yield 'SSA' => ['ssa', 'mkv', ['', SubtitleActionRules::CLEAN_FORMAT, $fix, '', SubtitleActionRules::CONVERT_FORMAT, $cover, $external, '', '']];
        yield 'WebVTT' => ['vtt', 'mp4', ['', SubtitleActionRules::CLEAN_FORMAT, $fix, '', '', $cover, $external, '', '']];
        yield 'PGS' => ['sup', 'mkv', ['', $image, $image, $image, $image, $image, $external, '', '']];
        yield 'SAMI' => ['smi', 'mkv', ['', SubtitleActionRules::CLEAN_FORMAT, $fix, $sync, SubtitleActionRules::CONVERT_FORMAT, $cover, $external, SubtitleActionRules::EMBED_FORMAT, '']];
        yield 'SRT beside an AVI' => ['srt', 'avi', ['', '', '', '', '', '', $external, SubtitleActionRules::EMBED_CONTAINER, '']];
    }

    /** @param list<string> $refusals */
    #[DataProvider('externalFiles')]
    public function testEachActionJudgesAnExternalFileByItsFormatAndItsVideo(string $extension, string $container, array $refusals): void
    {
        $file = SubtitleSourceBuilder::external(1, '/tv/Show/Show - S01E01.en.' . $extension);

        self::assertSame(self::keyed($refusals), (new SubtitleActionRules())->refusals($file, '', '/tv/Show/Show - S01E01.' . $container));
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
     * The refusals in the order of the actions, without Sync to Speech, which reads what Basic
     * Sync reads and so refuses what Basic Sync refuses, in its own name.
     *
     * @param list<string> $refusals
     * @return array<string, string>
     */
    private static function keyed(array $refusals): array
    {
        $sync = $refusals[3];
        array_splice($refusals, 4, 0, [$sync === SubtitleActionRules::SYNC_FORMAT ? SubtitleActionRules::SPEECH_SYNC_FORMAT : $sync]);

        return array_combine(array_map(static fn(SubtitleAction $action): string => $action->value, SubtitleAction::cases()), $refusals);
    }
}
