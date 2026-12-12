<?php

declare(strict_types=1);

namespace Tests\Unit\MediaInfo\Services;

use App\Config\Cli\RunOptions;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\LanguageMatcher;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\ResultHandler;
use App\MediaInfo\DetailedMediaInfoField;
use App\MediaInfo\Models\MediaInfoAudio;
use App\MediaInfo\Models\MediaInfoGeneral;
use App\MediaInfo\Models\MediaInfoRecord;
use App\MediaInfo\Models\MediaInfoText;
use App\MediaInfo\Models\MediaInfoVideo;
use App\MediaInfo\Services\FilterEvaluator;
use App\MediaInfo\Services\MediaInfoService;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Covers the typed MediaInfo filter grammar and built-in presets. */
final class FilterEvaluatorTest extends TestCase
{
    /** @return iterable<string, array{string, MediaInfoRecord, bool}> */
    public static function presetProvider(): iterable
    {
        yield 'hevc' => ['hevc', new MediaInfoRecord(videoTracks: [new MediaInfoVideo(format: 'HEVC')]), true];
        yield 'av1' => ['av1', new MediaInfoRecord(videoTracks: [new MediaInfoVideo(format: 'AV1')]), true];
        yield 'highfps' => ['highfps', new MediaInfoRecord(general: new MediaInfoGeneral(frameRate: 60.0)), true];
        yield 'hdr' => ['hdr', new MediaInfoRecord(videoTracks: [new MediaInfoVideo(format: 'HEVC', colourPrimaries: 'BT.2020')]), true];
        yield 'multi audio' => ['multi_audio', new MediaInfoRecord(general: new MediaInfoGeneral(audioCount: 2)), true];
        yield 'english audio' => ['english_audio', new MediaInfoRecord(audioTracks: [new MediaInfoAudio(language: 'en')]), true];
        yield 'no subtitles' => ['no_subs', new MediaInfoRecord(general: new MediaInfoGeneral(textCount: 0)), true];
    }

    #[DataProvider('presetProvider')]
    public function testBuiltInPresets(string $preset, MediaInfoRecord $record, bool $expected): void
    {
        self::assertSame($expected, $this->createEvaluator(['preset:' . $preset], Result::successWithObject($record))->passesFilters($this->taskRunFile()));
    }

    public function testIndexedNumericMiscAndUnknownFields(): void
    {
        $record = new MediaInfoRecord(
            general: new MediaInfoGeneral(frameRate: 60.0),
            audioTracks: [new MediaInfoAudio(language: 'ja'), new MediaInfoAudio(language: 'en')],
            videoTracks: [new MediaInfoVideo(width: 1920, misc: ['Custom' => 'value'])],
        );
        $filters = ['mediainfo:Audio[2].Language=en', 'mediainfo:Video.Width>1000', 'mediainfo:Video.Custom=value'];
        self::assertTrue($this->createEvaluator($filters, Result::successWithObject($record))->passesFilters($this->taskRunFile()));
        self::assertTrue($this->createEvaluator(['mediainfo:Video.Unknown='], Result::successWithObject($record))->passesFilters($this->taskRunFile()));
    }

    public function testEveryStoredColumnIsReadUnderItsMediaInfoKey(): void
    {
        $record = new MediaInfoRecord(
            general: new MediaInfoGeneral(encodedApplication: 'mkvmerge v80.0', isStreamable: true),
            audioTracks: [new MediaInfoAudio(samplingRate: 48000, bitRateMode: 'VBR')],
            videoTracks: [new MediaInfoVideo(hdrFormat: 'Dolby Vision, Version 1.0', bitDepth: 10, scanType: 'Progressive')],
            textTracks: [new MediaInfoText(elementCount: 812)],
        );
        $filters = [
            'mediainfo:General.Encoded_Application~mkvmerge',
            'mediainfo:General.IsStreamable=Yes',
            'mediainfo:Video.HDR_Format~Dolby Vision',
            'mediainfo:Video.BitDepth>=10',
            'mediainfo:Video.ScanType=Progressive',
            'mediainfo:Audio.SamplingRate=48000',
            'mediainfo:Audio.BitRate_Mode=VBR',
            'mediainfo:Text.ElementCount>800',
        ];

        foreach ($filters as $filter) {
            self::assertTrue($this->createEvaluator([$filter], Result::successWithObject($record))->passesFilters($this->taskRunFile()), $filter);
        }
    }

    public function testPrintCaptureAndBooleanStringification(): void
    {
        $record = new MediaInfoRecord(audioTracks: [new MediaInfoAudio(language: 'en', default: true)]);
        $evaluator = $this->createEvaluator(
            ['mediainfo:Audio[1].Language=en:print', 'mediainfo:Audio.Default=Yes'],
            Result::successWithObject($record),
        );
        self::assertTrue($evaluator->passesFilters($this->taskRunFile()));
        self::assertSame(['Audio[1].Language' => 'en'], $evaluator->getPrintedValues());
    }

    /**
     * The run's filters name the fields a fast read can get wrong, so a file that fails them by a
     * fast read can wait for its Detailed MediaInfo rather than be excluded, and a filter on any
     * other field names none.
     */
    public function testTheFiltersNameTheFieldsAFastReadCanGetWrong(): void
    {
        $need = $this->createEvaluator(
            ['mediainfo:Audio.Format_Commercial_IfAny=DTS-HD Master Audio', 'mediainfo:video.hdr_format~Dolby', 'mediainfo:Audio[1].Language=en'],
            Result::successWithObject(new MediaInfoRecord()),
        )->detailedMediaInfoNeed();

        self::assertSame([DetailedMediaInfoField::AudioFormat, DetailedMediaInfoField::VideoHdrFormat], $need->fields);
        self::assertFalse($need->firstTracksOnly, 'A condition may name any track.');
        self::assertTrue($this->createEvaluator(['mediainfo:Audio.Language=en', 'preset:hevc'], Result::successWithObject(new MediaInfoRecord()))->detailedMediaInfoNeed()->isEmpty());
        self::assertTrue($this->createEvaluator([], Result::successWithObject(new MediaInfoRecord()))->detailedMediaInfoNeed()->isEmpty());
    }

    public function testFetchFailureReturnsFalse(): void
    {
        self::assertFalse($this->createEvaluator(
            ['mediainfo:Video.Format=HEVC'],
            Result::invalidMetadataFailure('failed'),
        )->passesFilters($this->taskRunFile()));
    }

    public function testAFetchFailureIsAFailureOfTheEvaluationNamingTheCause(): void
    {
        $evaluation = $this->createEvaluator(
            ['mediainfo:Video.Format=HEVC'],
            Result::invalidMetadataFailure('mediainfo exited 1'),
        )->evaluate($this->taskRunFile());

        self::assertTrue($evaluation->isInvalidMetadataFailure());
        self::assertSame('Could not read the media information', $evaluation->getMessage());
    }

    public function testAMissIsASuccessfulEvaluation(): void
    {
        $evaluation = $this->createEvaluator(
            ['mediainfo:Video.Format=HEVC'],
            Result::successWithObject(new MediaInfoRecord()),
        )->evaluate($this->taskRunFile());

        self::assertTrue($evaluation->isSuccess());
        self::assertFalse($evaluation->getValue());
    }

    public function testNoFiltersPassThroughWithoutFetching(): void
    {
        $service = $this->createMock(MediaInfoService::class);
        $service->expects(self::never())->method('getMediaInfoWithInMemoryFallback');
        $runOptions = self::createStub(RunOptions::class);
        $runOptions->method('getFilters')->willReturn([]);
        $evaluator = new FilterEvaluator(
            $runOptions,
            $service,
            self::createStub(LoggerInterface::class),
            self::createStub(ResultHandler::class),
            new LanguageMatcher(new LanguageUtils()),
        );
        self::assertTrue($evaluator->passesFilters($this->taskRunFile()));
    }

    public function testWildcardAndContainsOperators(): void
    {
        $record = new MediaInfoRecord(audioTracks: [
            new MediaInfoAudio(language: 'ja', codecId: 'A_AAC'),
            new MediaInfoAudio(language: 'en', codecId: 'A_OPUS'),
        ]);
        self::assertTrue($this->createEvaluator(
            ['mediainfo:Audio[*].Language=en', 'mediainfo:Audio[*].CodecID~OPUS'],
            Result::successWithObject($record),
        )->passesFilters($this->taskRunFile()));
    }

    //
    //  Filters that must NOT match
    //
    //  Almost every assertion above was assertTrue, which a `passesFilters()`
    //  that always returned true would satisfy. Mutation testing found the
    //  evaluation core almost entirely unheld as a result: comparison
    //  operators, the operator scan, indices and the wildcard could all be
    //  broken while the suite stayed green. These pin the false side.
    //

    /** @return iterable<string, array{list<string>, MediaInfoRecord, bool}> */
    public static function comparisonProvider(): iterable
    {
        $video = static fn(int $w, string $f = 'HEVC'): MediaInfoRecord
            => new MediaInfoRecord(videoTracks: [new MediaInfoVideo(format: $f, width: $w)]);

        yield 'equals matches'          => [['mediainfo:Video.Format=HEVC'], $video(1920), true];
        yield 'equals rejects'          => [['mediainfo:Video.Format=AV1'], $video(1920), false];
        yield 'strict equals matches'   => [['mediainfo:Video.Format==HEVC'], $video(1920), true];
        yield 'strict equals is case-sensitive'
                                        => [['mediainfo:Video.Format==hevc'], $video(1920), false];
        yield 'loose equals ignores case'
                                        => [['mediainfo:Video.Format=hevc'], $video(1920), true];
        yield 'not equals matches'      => [['mediainfo:Video.Format!=AV1'], $video(1920), true];
        yield 'not equals rejects'      => [['mediainfo:Video.Format!=HEVC'], $video(1920), false];
        yield 'strict not equals'       => [['mediainfo:Video.Format!==hevc'], $video(1920), true];
        yield 'strict not equals rejects identical values' => [['mediainfo:Video.Format!==HEVC'], $video(1920), false];
        yield 'greater matches'         => [['mediainfo:Video.Width>1000'], $video(1920), true];
        yield 'greater rejects'         => [['mediainfo:Video.Width>1920'], $video(1920), false];
        yield 'greater-or-equal at the boundary'
                                        => [['mediainfo:Video.Width>=1920'], $video(1920), true];
        yield 'less rejects at boundary' => [['mediainfo:Video.Width<1920'], $video(1920), false];
        yield 'less-or-equal at boundary' => [['mediainfo:Video.Width<=1920'], $video(1920), true];
        yield 'contains matches'        => [['mediainfo:Video.Format~EV'], $video(1920), true];
        yield 'contains rejects'        => [['mediainfo:Video.Format~XYZ'], $video(1920), false];
        yield 'not-contains matches'    => [['mediainfo:Video.Format!~XYZ'], $video(1920), true];
        yield 'not-contains rejects'    => [['mediainfo:Video.Format!~EV'], $video(1920), false];

        // A relational operator against a non-numeric value is false, not a
        // string comparison. `Format>A` must never pass. All four relational
        // operators are separate arms and each needs its own case: `<` and `<=`
        // fall to a string comparison the moment the numeric gate stops guarding
        // them, and `'HEVC' < '5'` is not the question the filter asked.
        yield 'greater on non-numeric is false'
                                        => [['mediainfo:Video.Format>A'], $video(1920), false];
        yield 'greater-or-equal on non-numeric is false'
                                        => [['mediainfo:Video.Format>=A'], $video(1920), false];
        yield 'less on non-numeric is false'
                                        => [['mediainfo:Video.Format<5'], $video(1920), false];
        yield 'less-or-equal on non-numeric is false'
                                        => [['mediainfo:Video.Format<=Z'], $video(1920), false];

        // ...and the passing side of `<`, which nothing asserted: every `<` case
        // above expects false, which an arm that always answers false satisfies.
        yield 'less matches'            => [['mediainfo:Video.Width<2000'], $video(1920), true];

        // Every filter must hold: one failing condition sinks the whole set.
        yield 'all conditions must hold' => [
            ['mediainfo:Video.Format=HEVC', 'mediainfo:Video.Width>4000'], $video(1920), false,
        ];
    }

    /**
     * @param list<string> $filters
     */
    #[DataProvider('comparisonProvider')]
    public function testComparisonOperators(array $filters, MediaInfoRecord $record, bool $expected): void
    {
        self::assertSame(
            $expected,
            $this->createEvaluator($filters, Result::successWithObject($record))->passesFilters($this->taskRunFile()),
        );
    }

    /**
     * The operator scan walks a list longest-first and keeps the EARLIEST match, so
     * `!=` is read as `!=` and not as the `=` one character later. Flip that comparison
     * and `Format!=HEVC` silently becomes `Format` = `=HEVC`, which matches nothing.
     * so this pins it from both sides.
     */
    public function testTheEarliestOperatorInTheExpressionWins(): void
    {
        $record = new MediaInfoRecord(videoTracks: [new MediaInfoVideo(format: 'HEVC')]);

        self::assertFalse($this->evaluate(['mediainfo:Video.Format!=HEVC'], $record));
        self::assertTrue($this->evaluate(['mediainfo:Video.Format!=AV1'], $record));
    }

    public function testTrackTypeAndSpacingAreForgiving(): void
    {
        $record = new MediaInfoRecord(videoTracks: [new MediaInfoVideo(format: 'HEVC')]);

        // Lower-cased track type: the grammar ucfirst(strtolower(...))s it.
        self::assertTrue($this->evaluate(['mediainfo:video.Format=HEVC'], $record));
        // Surrounding whitespace on the whole filter and around the operands.
        self::assertTrue($this->evaluate(['  mediainfo:Video.Format = HEVC  '], $record));
    }

    public function testTrackIndexSelectsTheRightTrackAndRefusesBadOnes(): void
    {
        $record = new MediaInfoRecord(audioTracks: [
            new MediaInfoAudio(language: 'ja'),
            new MediaInfoAudio(language: 'en'),
        ]);

        self::assertTrue($this->evaluate(['mediainfo:Audio[1].Language=ja'], $record));
        self::assertFalse($this->evaluate(['mediainfo:Audio[1].Language=en'], $record));
        self::assertTrue($this->evaluate(['mediainfo:Audio[2].Language=en'], $record));
        // Out of range, and the 1-based floor: index 0 is refused rather than wrapping.
        self::assertFalse($this->evaluate(['mediainfo:Audio[3].Language=en'], $record));
        self::assertFalse($this->evaluate(['mediainfo:Audio[0].Language=ja'], $record));
        // No bracket at all means track 1.
        self::assertTrue($this->evaluate(['mediainfo:Audio.Language=ja'], $record));
    }

    public function testWildcardIsAnyTrackNotEveryTrack(): void
    {
        $record = new MediaInfoRecord(audioTracks: [
            new MediaInfoAudio(language: 'ja'),
            new MediaInfoAudio(language: 'en'),
        ]);

        // Matches because ONE track matches, even though the first does not.
        self::assertTrue($this->evaluate(['mediainfo:Audio[*].Language=en'], $record));
        // ...and false when no track matches.
        self::assertFalse($this->evaluate(['mediainfo:Audio[*].Language=de'], $record));
    }

    public function testAbsentTrackTypeComparesAgainstAnEmptyValue(): void
    {
        // The `no_subs` preset relies on this: with no Text track at all,
        // `Text.Format=` compares '' against '' and passes.
        $record = new MediaInfoRecord(videoTracks: [new MediaInfoVideo(format: 'HEVC')]);

        self::assertTrue($this->evaluate(['mediainfo:Text.Format='], $record));
        self::assertFalse($this->evaluate(['mediainfo:Text.Format=SRT'], $record));
    }

    public function testUndefinedLanguageIsTreatedAsEmpty(): void
    {
        // 'und' and '' mean the same thing for Language, and only for Language.
        $record = new MediaInfoRecord(audioTracks: [new MediaInfoAudio(language: 'und', title: 'und')]);

        self::assertTrue($this->evaluate(['mediainfo:Audio.Language='], $record));
        // Same literal on a non-language key keeps its own value.
        self::assertFalse($this->evaluate(['mediainfo:Audio.Title='], $record));
    }

    /** @return iterable<string, array{string, ?string, bool}> */
    public static function languageTests(): iterable
    {
        yield 'en matches eng' => ['Language=en', 'eng', true];
        yield 'eng matches en' => ['Language=eng', 'en', true];
        yield 'English matches en' => ['Language=English', 'en', true];
        yield 'en matches en-US' => ['Language=en', 'en-US', true];
        yield 'en matches en-GB' => ['Language=en', 'en-GB', true];
        yield 'en matches Eng.' => ['Language=en', 'Eng.', true];
        yield 'en ignores case' => ['Language=EN', 'en', true];
        yield 'en does not match fr' => ['Language=en', 'fr', false];
        yield 'en does not match blank' => ['Language=en', null, false];
        yield 'a regional code matches itself' => ['Language=en-US', 'en-us', true];
        yield 'a regional code matches no other region' => ['Language=en-US', 'en-GB', false];
        yield 'a regional code does not match its base' => ['Language=en-US', 'en', false];
        yield 'pt-BR matches pt_BR' => ['Language=pt-BR', 'pt_BR', true];
        yield 'blank matches blank' => ['Language=', null, true];
        yield 'blank matches und' => ['Language=', 'und', true];
        yield 'und matches blank' => ['Language=und', null, true];
        yield 'blank does not match en' => ['Language=', 'en', false];
        yield 'mul matches mul' => ['Language=mul', 'mul', true];
        yield 'mul does not match en' => ['Language=mul', 'en', false];
        yield 'exact equality matches by language too' => ['Language==eng', 'en', true];
        yield 'inequality negates the match' => ['Language!=eng', 'en-US', false];
        yield 'inequality passes another language' => ['Language!=en', 'fr', true];
        yield 'inequality passes blank' => ['Language!=en', null, true];
        yield 'exact inequality negates the match' => ['Language!==English', 'en', false];
        yield 'contains tests the tag as text' => ['Language~en', 'eng', true];
        yield 'contains finds a region' => ['Language~-us', 'en-US', true];
        yield 'contains is not a language match' => ['Language~eng', 'en', false];
        yield 'does not contain tests the tag as text' => ['Language!~fr', 'English', true];
        yield 'contains reads English as text' => ['Language!~en', 'English', false];
    }

    /** A Language key's equality and inequality tests match by language, and `~` tests the tag as text. */
    #[DataProvider('languageTests')]
    public function testALanguageTestMatchesByLanguage(string $condition, ?string $language, bool $passes): void
    {
        $record = new MediaInfoRecord(audioTracks: [new MediaInfoAudio(language: $language)]);

        self::assertSame($passes, $this->evaluate(['mediainfo:Audio.' . $condition], $record));
        self::assertSame($passes, $this->evaluate(['mediainfo:Audio[*].' . $condition], $record));
    }

    /** With no track of the type, a language test reads the track as untagged. */
    public function testALanguageTestReadsAMissingTrackAsUntagged(): void
    {
        $record = new MediaInfoRecord(videoTracks: [new MediaInfoVideo(format: 'HEVC')]);

        self::assertTrue($this->evaluate(['mediainfo:Audio.Language=und'], $record));
        self::assertTrue($this->evaluate(['mediainfo:Audio.Language!=en'], $record));
        self::assertFalse($this->evaluate(['mediainfo:Audio.Language=en'], $record));
    }

    public function testBooleansRenderAsYesAndNo(): void
    {
        $record = new MediaInfoRecord(audioTracks: [new MediaInfoAudio(default: true, forced: false)]);

        self::assertTrue($this->evaluate(['mediainfo:Audio.Default=Yes'], $record));
        self::assertTrue($this->evaluate(['mediainfo:Audio.Forced=No'], $record));
        self::assertFalse($this->evaluate(['mediainfo:Audio.Default=No'], $record));
    }

    public function testMalformedAndUnsupportedFiltersRefuse(): void
    {
        $record = new MediaInfoRecord(videoTracks: [new MediaInfoVideo(format: 'HEVC')]);

        // No operator at all.
        self::assertFalse($this->evaluate(['mediainfo:Video.Format'], $record));
        // An empty left-hand side.
        self::assertFalse($this->evaluate(['mediainfo:=HEVC'], $record));
        // A scheme the evaluator does not implement is refused, not ignored.
        self::assertFalse($this->evaluate(['filename:something=x'], $record));
    }

    public function testEmptyAndWhitespaceOnlyFiltersPassThrough(): void
    {
        $record = new MediaInfoRecord(videoTracks: [new MediaInfoVideo(format: 'HEVC')]);

        // A configured-but-blank filter list is "no filters", not "match nothing".
        self::assertTrue($this->evaluate([''], $record));
        self::assertTrue($this->evaluate(['   '], $record));
        self::assertTrue($this->evaluate(['', ''], $record));
    }

    public function testPresetNamesAreCaseInsensitiveAndUnknownOnesAreSkipped(): void
    {
        $record = new MediaInfoRecord(videoTracks: [new MediaInfoVideo(format: 'HEVC')]);

        self::assertTrue($this->evaluate(['preset:HEVC'], $record));
        self::assertFalse($this->evaluate(['preset:av1'], $record));
        // An unknown preset resolves to nothing and cannot fail the file.
        self::assertTrue($this->evaluate(['preset:does_not_exist'], $record));
    }

    /** A multi-expression preset requires every one of its expressions to hold. */
    public function testAMultiExpressionPresetNeedsAllOfIt(): void
    {
        $hdr = new MediaInfoRecord(
            videoTracks: [new MediaInfoVideo(format: 'HEVC', colourPrimaries: 'BT.2020')],
        );
        $hevcOnly = new MediaInfoRecord(videoTracks: [new MediaInfoVideo(format: 'HEVC')]);

        self::assertTrue($this->evaluate(['preset:hdr'], $hdr));
        self::assertFalse($this->evaluate(['preset:hdr'], $hevcOnly));
    }

    public function testPrintSuffixIsOnlyRecognizedAtTheEnd(): void
    {
        $record = new MediaInfoRecord(audioTracks: [new MediaInfoAudio(language: 'en', title: 'x:print y')]);

        // ':print' in the middle of a value is part of the value, not the suffix.
        $middle = $this->createEvaluator(
            ['mediainfo:Audio.Title=x:print y'],
            Result::successWithObject($record),
        );
        self::assertTrue($middle->passesFilters($this->taskRunFile()));
        self::assertSame([], $middle->getPrintedValues(), 'nothing asked to be printed');
    }

    public function testPrintedValuesAreEmptyWhenNothingAskedToPrint(): void
    {
        $record = new MediaInfoRecord(videoTracks: [new MediaInfoVideo(format: 'HEVC')]);
        $evaluator = $this->createEvaluator(['mediainfo:Video.Format=HEVC'], Result::successWithObject($record));

        self::assertTrue($evaluator->passesFilters($this->taskRunFile()));
        self::assertSame([], $evaluator->getPrintedValues());
    }

    /** A wildcard print collects every matching track's value, de-duplicated. */
    public function testWildcardPrintCollectsAndDeduplicates(): void
    {
        $record = new MediaInfoRecord(audioTracks: [
            new MediaInfoAudio(language: 'en'),
            new MediaInfoAudio(language: 'en'),
            new MediaInfoAudio(language: 'de'),
        ]);
        $evaluator = $this->createEvaluator(
            ['mediainfo:Audio[*].Language~e:print'],
            Result::successWithObject($record),
        );

        self::assertTrue($evaluator->passesFilters($this->taskRunFile()));
        self::assertSame(['Audio[*].Language' => 'en, de'], $evaluator->getPrintedValues());
    }

    /** A blank entry beside a real one is skipped, not treated as an unsupported filter. */
    public function testABlankFilterAlongsideARealOneIsIgnored(): void
    {
        $record = new MediaInfoRecord(videoTracks: [new MediaInfoVideo(format: 'HEVC')]);

        self::assertTrue($this->evaluate(['', 'mediainfo:Video.Format=HEVC'], $record));
        self::assertFalse($this->evaluate(['', 'mediainfo:Video.Format=AV1'], $record));
    }

    /**
     * The `:print` suffix is matched case-insensitively and the expression in front of it
     * is trimmed, so `… =en :PRINT` is the same request as `…=en:print`.
     */
    public function testPrintSuffixIsCaseInsensitiveAndTrimmed(): void
    {
        $record = new MediaInfoRecord(audioTracks: [new MediaInfoAudio(language: 'en')]);
        $evaluator = $this->createEvaluator(
            ['mediainfo:Audio.Language=en :PRINT'],
            Result::successWithObject($record),
        );

        self::assertTrue($evaluator->passesFilters($this->taskRunFile()));
        self::assertSame(['Audio.Language' => 'en'], $evaluator->getPrintedValues());
    }

    /** The printed field name is trimmed, so `Audio.Language =en` prints under a clean key. */
    public function testPrintedFieldNameIsTrimmed(): void
    {
        $record = new MediaInfoRecord(audioTracks: [new MediaInfoAudio(language: 'en')]);
        $evaluator = $this->createEvaluator(
            ['mediainfo:Audio.Language =en:print'],
            Result::successWithObject($record),
        );

        self::assertTrue($evaluator->passesFilters($this->taskRunFile()));
        self::assertSame(['Audio.Language' => 'en'], $evaluator->getPrintedValues());
    }

    /** Two printed fields both come back. The map is not truncated to the first. */
    public function testEveryPrintedFieldIsReturned(): void
    {
        $record = new MediaInfoRecord(
            audioTracks: [new MediaInfoAudio(language: 'en')],
            videoTracks: [new MediaInfoVideo(format: 'HEVC')],
        );
        $evaluator = $this->createEvaluator(
            ['mediainfo:Audio.Language=en:print', 'mediainfo:Video.Format=HEVC:print'],
            Result::successWithObject($record),
        );

        self::assertTrue($evaluator->passesFilters($this->taskRunFile()));
        self::assertSame(
            ['Audio.Language' => 'en', 'Video.Format' => 'HEVC'],
            $evaluator->getPrintedValues(),
        );
    }

    /**
     * An unsupported scheme is REFUSED, not stripped and evaluated. `filename::` is
     * exactly as long as `mediainfo:`, so if the refusal were dropped the remainder
     * would parse as a passing expression, which is precisely the mistake to catch.
     */
    public function testAnUnsupportedSchemeIsRefusedRatherThanStripped(): void
    {
        $record = new MediaInfoRecord(videoTracks: [new MediaInfoVideo(format: 'HEVC')]);

        self::assertFalse($this->evaluate(['filename::Video.Format=HEVC'], $record));
    }

    public function testPresetNameIsLowercasedBeforeLookup(): void
    {
        // On a record the preset does NOT match: if the name were not lowercased the
        // lookup would miss, the preset would be skipped as unknown, and the file would
        // pass. The failure mode that makes an upper-case preset silently match all.
        $av1 = new MediaInfoRecord(videoTracks: [new MediaInfoVideo(format: 'AV1')]);

        self::assertFalse($this->evaluate(['preset:HEVC'], $av1));
    }

    public function testAnUnknownPresetIsSkippedAndTheRestStillApply(): void
    {
        $av1 = new MediaInfoRecord(videoTracks: [new MediaInfoVideo(format: 'AV1')]);

        // The unknown one is skipped; evaluation continues to `hevc`, which fails.
        self::assertFalse($this->evaluate(['preset:does_not_exist', 'preset:hevc'], $av1));
    }

    public function testPresetsAccumulateRatherThanReplaceEachOther(): void
    {
        $hevc = new MediaInfoRecord(videoTracks: [new MediaInfoVideo(format: 'HEVC')]);

        // Both presets must hold; the first cannot be dropped in favor of the last.
        self::assertFalse($this->evaluate(['preset:av1', 'preset:hevc'], $hevc));
    }

    /** `!==` is its own operator and must not degrade to `!=`. */
    public function testStrictNotEqualsIsNotReadAsLooseNotEquals(): void
    {
        $record = new MediaInfoRecord(videoTracks: [new MediaInfoVideo(format: 'HEVC')]);

        // Same case on both sides: strict says "not different" → false.
        self::assertFalse($this->evaluate(['mediainfo:Video.Format!==HEVC'], $record));
    }

    public function testAMissingLeftHandSideIsMalformed(): void
    {
        $record = new MediaInfoRecord(
            general: new MediaInfoGeneral(title: ''),
            videoTracks: [new MediaInfoVideo(format: 'HEVC')],
        );

        // Nothing to the left of the operator, and nothing to the right either: this
        // must be refused rather than quietly comparing '' against ''.
        self::assertFalse($this->evaluate(['mediainfo:='], $record));
        // Whitespace-only is the same thing once trimmed.
        self::assertFalse($this->evaluate(['mediainfo:  ='], $record));

        // ...including on a file with no General track, which is the only shape where the
        // refusal is load-bearing: with one, an unparseable left-hand side leaves the track
        // index unset and the lookup fails anyway, so the guard's absence is invisible.
        // With none, `'' = ''` compares equal and the malformed filter passes everything.
        self::assertFalse($this->evaluate(
            ['mediainfo:='],
            new MediaInfoRecord(videoTracks: [new MediaInfoVideo(format: 'HEVC')]),
        ));
    }

    public function testTheTrackTypeMustStartTheExpression(): void
    {
        $record = new MediaInfoRecord(videoTracks: [new MediaInfoVideo(format: 'HEVC')]);

        // '1Video.Format' is not a track reference; it must not be scanned for a track
        // type further along the string and treated as `Video.Format`.
        self::assertFalse($this->evaluate(['mediainfo:1Video.Format=HEVC'], $record));
    }

    public function testAnAllCapsTrackTypeIsNormalized(): void
    {
        $record = new MediaInfoRecord(videoTracks: [new MediaInfoVideo(format: 'HEVC')]);

        // ucfirst() alone would leave 'VIDEO' unrecognized and fall back to General.
        self::assertTrue($this->evaluate(['mediainfo:VIDEO.Format=HEVC'], $record));
    }

    /** Text tracks reach the filter data too. Nothing else in this file populates them. */
    public function testTextTracksAreFilterable(): void
    {
        $record = new MediaInfoRecord(
            videoTracks: [new MediaInfoVideo(format: 'HEVC')],
            textTracks: [new MediaInfoText(format: 'UTF-8', language: 'en')],
        );

        self::assertTrue($this->evaluate(['mediainfo:Text.Format=UTF-8'], $record));
        self::assertTrue($this->evaluate(['mediainfo:Text.Language=en'], $record));
        self::assertFalse($this->evaluate(['mediainfo:Text.Language=de'], $record));
        // ...and with a Text track present, "no subtitles" must stop matching.
        self::assertFalse($this->evaluate(['preset:no_subs'], $record));
    }

    /**
     * A mediainfo field can carry a LIST (mediainfo reports repeated values that way).
     * It is compared as a comma-joined string, and the whole join must survive. Every
     * branch handling that was unexercised because no fixture produced an array.
     */
    public function testArrayValuedFieldsAreJoinedForComparison(): void
    {
        $record = new MediaInfoRecord(
            videoTracks: [new MediaInfoVideo(format: 'HEVC', misc: ['Tags' => ['alpha', 'beta']])],
        );

        self::assertTrue($this->evaluate(['mediainfo:Video.Tags=alpha, beta'], $record));
        self::assertTrue($this->evaluate(['mediainfo:Video.Tags~beta'], $record));
        self::assertFalse($this->evaluate(['mediainfo:Video.Tags=alpha'], $record));
    }

    /** ...and the joined list is what gets printed, not just its first element. */
    public function testArrayValuedFieldIsPrintedWhole(): void
    {
        $record = new MediaInfoRecord(
            videoTracks: [new MediaInfoVideo(format: 'HEVC', misc: ['Tags' => ['alpha', 'beta']])],
        );
        $evaluator = $this->createEvaluator(
            ['mediainfo:Video[*].Tags~alpha:print'],
            Result::successWithObject($record),
        );

        self::assertTrue($evaluator->passesFilters($this->taskRunFile()));
        self::assertSame(['Video[*].Tags' => 'alpha, beta'], $evaluator->getPrintedValues());
    }

    /** A `misc` entry fills a gap; it never overwrites a field the model already mapped. */
    public function testMiscValuesDoNotOverrideMappedFields(): void
    {
        $record = new MediaInfoRecord(
            videoTracks: [new MediaInfoVideo(format: 'HEVC', misc: ['Format' => 'IMPOSTOR'])],
        );

        self::assertTrue($this->evaluate(['mediainfo:Video.Format=HEVC'], $record));
        self::assertFalse($this->evaluate(['mediainfo:Video.Format=IMPOSTOR'], $record));
    }

    /** The 'und' == '' equivalence applies on the wildcard path as well as the indexed one. */
    public function testUndefinedLanguageNormalizationAppliesUnderWildcard(): void
    {
        $record = new MediaInfoRecord(audioTracks: [
            new MediaInfoAudio(language: 'und', title: 'und'),
            new MediaInfoAudio(language: 'de', title: 'German'),
        ]);

        self::assertTrue($this->evaluate(['mediainfo:Audio[*].Language='], $record));
        // Non-language keys keep the literal 'und' even here. And with every track
        // carrying a title, no track can satisfy `Title=` by being blank instead.
        self::assertFalse($this->evaluate(['mediainfo:Audio[*].Title='], $record));
    }

    /**
     * `~` and `!~` are string operations and must stay string operations. A value that
     * happens to look numeric ('007') would otherwise be compared as a float, and
     * `str_contains((string)7.0, (string)0.0)` asks a different question than the user did.
     */
    public function testContainsIsAStringOperationEvenOnNumericLookingValues(): void
    {
        $record = new MediaInfoRecord(
            videoTracks: [new MediaInfoVideo(format: 'HEVC', misc: ['Serial' => '007'])],
        );

        self::assertTrue($this->evaluate(['mediainfo:Video.Serial~00'], $record));
        self::assertFalse($this->evaluate(['mediainfo:Video.Serial!~00'], $record));
    }

    /**
     * A blank filter carrying the `:print` suffix is still a blank filter. Without the
     * trim, `' :print'` resolves to a non-empty `'   '` that reaches the scheme check and
     * refuses the file. A printed-value request would start rejecting everything.
     */
    public function testABlankFilterWithAPrintSuffixIsStillBlank(): void
    {
        $record = new MediaInfoRecord(videoTracks: [new MediaInfoVideo(format: 'HEVC')]);

        self::assertTrue($this->evaluate([' :print'], $record));
        self::assertTrue($this->evaluate([' :print', 'mediainfo:Video.Format=HEVC'], $record));
        // ...and it is SKIPPED, not a full stop: the filters after it still decide.
        self::assertFalse($this->evaluate([' :print', 'mediainfo:Video.Format=AV1'], $record));
    }

    /**
     * A filter list that is non-empty but resolves to nothing must not reach MediaInfo at
     * all: the pass-through happens before the fetch, so a batch of files with a blank
     * filter configured does not probe every one of them.
     */
    public function testAWhitespaceOnlyFilterPassesThroughWithoutFetching(): void
    {
        $service = $this->createMock(MediaInfoService::class);
        $service->expects(self::never())->method('getMediaInfoWithInMemoryFallback');
        $runOptions = self::createStub(RunOptions::class);
        $runOptions->method('getFilters')->willReturn(['   ']);

        $evaluator = new FilterEvaluator(
            $runOptions,
            $service,
            self::createStub(LoggerInterface::class),
            self::createStub(ResultHandler::class),
            new LanguageMatcher(new LanguageUtils()),
        );

        self::assertTrue($evaluator->passesFilters($this->taskRunFile()));
    }

    /**
     * Spacing around a BARE General field. `testTrackTypeAndSpacingAreForgiving` uses a
     * dotted expression, where the key is trimmed a second time when it is split off the
     * track type. So the trim on the left-hand side itself was unheld. Without it,
     * `Duration ` fails the track-reference pattern (which is anchored at both ends) and
     * is looked up verbatim as a key that no track has.
     */
    public function testABareGeneralFieldToleratesSpacesAroundTheOperator(): void
    {
        $record = new MediaInfoRecord(general: new MediaInfoGeneral(duration: 120.0));

        self::assertTrue($this->evaluate(['mediainfo:Duration > 60'], $record));
        self::assertFalse($this->evaluate(['mediainfo:Duration > 600'], $record));
    }

    /** ...and the same forgiveness after the dot, which is where the key is trimmed. */
    public function testASpaceAfterTheDotIsTolerated(): void
    {
        $record = new MediaInfoRecord(videoTracks: [new MediaInfoVideo(format: 'HEVC')]);

        self::assertTrue($this->evaluate(['mediainfo:Video. Format=HEVC'], $record));
    }

    /**
     * The 'und' ⇄ '' equivalence is applied to a *normalized* value: mediainfo emits
     * padded and upper-cased language codes, and 'UND ' is as undefined as 'und'.
     */
    public function testAPaddedOrUpperCasedUndefinedLanguageIsStillUndefined(): void
    {
        self::assertTrue($this->evaluate(
            ['mediainfo:Audio.Language='],
            new MediaInfoRecord(audioTracks: [new MediaInfoAudio(language: ' und ')]),
        ));
        self::assertTrue($this->evaluate(
            ['mediainfo:Audio.Language='],
            new MediaInfoRecord(audioTracks: [new MediaInfoAudio(language: 'UND')]),
        ));
    }

    /**
     * The equivalence runs on BOTH sides of a language comparison, and on neither side of
     * anything else. Asserting only `Language=` (as the existing test does) is satisfied by
     * normalizing the wrong operand. These pin which operand gets normalized for which key.
     */
    public function testUndIsNormalizedOnBothSidesOfALanguageComparisonAndNeitherSideOfOthers(): void
    {
        $record = new MediaInfoRecord(audioTracks: [new MediaInfoAudio(language: 'und', title: 'und')]);

        // Language: 'und' on the right means the same as '' on the right.
        self::assertTrue($this->evaluate(['mediainfo:Audio.Language=und'], $record));
        // Title: 'und' is just a title, on both sides.
        self::assertTrue($this->evaluate(['mediainfo:Audio.Title=und'], $record));
    }

    /**
     * A `:print` on a track type the file does not have prints an empty string. The
     * answer "there is no Text track". Rather than null, which is what a field nobody
     * asked to print returns. `no_subs:print` is the reporting form of the `no_subs` preset.
     */
    public function testPrintingAFieldOfAnAbsentTrackTypeYieldsAnEmptyString(): void
    {
        $record = new MediaInfoRecord(videoTracks: [new MediaInfoVideo(format: 'HEVC')]);
        $evaluator = $this->createEvaluator(
            ['mediainfo:Text.Format=:print'],
            Result::successWithObject($record),
        );

        self::assertTrue($evaluator->passesFilters($this->taskRunFile()));
        self::assertSame(['Text.Format' => ''], $evaluator->getPrintedValues());
    }

    /**
     * Field lookup is case-insensitive, so a `misc` entry spelled in another case sits
     * beside the mapped field rather than replacing it ({@see testMiscValuesDoNotOverrideMappedFields}
     * only covers the same spelling). The scan must stop at the FIRST match. The mapped
     * one. On the indexed path and on the wildcard path alike; carrying on hands the
     * comparison whichever spelling mediainfo happened to emit last.
     */
    public function testTheFirstMatchingKeySpellingWinsOnBothPaths(): void
    {
        $record = new MediaInfoRecord(
            audioTracks: [new MediaInfoAudio(language: 'en', misc: ['language' => 'de'])],
        );

        self::assertTrue($this->evaluate(['mediainfo:Audio.Language=en'], $record));
        self::assertFalse($this->evaluate(['mediainfo:Audio.Language=de'], $record));
        self::assertTrue($this->evaluate(['mediainfo:Audio[*].Language=en'], $record));
        self::assertFalse($this->evaluate(['mediainfo:Audio[*].Language=de'], $record));
    }

    /**
     * A `:print` filter that does not match still fails the file. Every other print test
     * asks for a value on a condition that holds, so the early return on a failed
     * comparison was unheld. And dropping it turns `--filter X:print` into a filter that
     * passes everything while reporting the value it did not match.
     */
    public function testAPrintFilterThatDoesNotMatchStillFailsTheFile(): void
    {
        $record = new MediaInfoRecord(audioTracks: [new MediaInfoAudio(language: 'en')]);
        $evaluator = $this->createEvaluator(
            ['mediainfo:Audio.Language=de:print'],
            Result::successWithObject($record),
        );

        self::assertFalse($evaluator->passesFilters($this->taskRunFile()));
        self::assertSame(['Audio.Language' => null], $evaluator->getPrintedValues());
    }

    /**
     * Values are compared trimmed. mediainfo pads some fields, and the expected value is
     * already trimmed when the expression is split, so only the actual value's trim is
     * load-bearing here.
     */
    public function testAPaddedTrackValueStillMatches(): void
    {
        $record = new MediaInfoRecord(
            videoTracks: [new MediaInfoVideo(format: 'HEVC', misc: ['Custom' => '  value  '])],
        );

        self::assertTrue($this->evaluate(['mediainfo:Video.Custom=value'], $record));
    }

    /**
     * @param list<string> $filters
     */
    private function evaluate(array $filters, MediaInfoRecord $record): bool
    {
        return $this->createEvaluator($filters, Result::successWithObject($record))
            ->passesFilters($this->taskRunFile());
    }

    /**
     * @param list<string> $filters
     * @param Result<MediaInfoRecord> $result
     */
    private function createEvaluator(array $filters, Result $result): FilterEvaluator
    {
        $runOptions = self::createStub(RunOptions::class);
        $runOptions->method('getFilters')->willReturn($filters);
        $service = self::createStub(MediaInfoService::class);
        $service->method('getMediaInfoWithInMemoryFallback')->willReturn($result);
        return new FilterEvaluator(
            $runOptions,
            $service,
            self::createStub(LoggerInterface::class),
            self::createStub(ResultHandler::class),
            new LanguageMatcher(new LanguageUtils()),
        );
    }

    private function taskRunFile(): TaskRunFile
    {
        $item = self::createStub(TaskRunFile::class);
        $item->method('getBaseName')->willReturn('test.mkv');
        return $item;
    }
}
