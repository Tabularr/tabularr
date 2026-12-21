<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\TrackEdit\Compiler;

use App\Core\Utils\LanguageUtils;
use App\Core\Utils\NameMark;
use App\Tasks\TrackEdit\Compiler\TrackCompilationNoteCode;
use App\Tasks\TrackEdit\Compiler\TrackCompilationPreview;
use App\Tasks\TrackEdit\Compiler\TrackCompilationWarning;
use App\Tasks\TrackEdit\Compiler\TrackCompiledStream;
use App\Tasks\TrackEdit\Compiler\TrackConditionEvaluator;
use App\Tasks\TrackEdit\Compiler\TrackKeepSelector;
use App\Tasks\TrackEdit\Compiler\TrackRecipeV2Compiler;
use App\Tasks\TrackEdit\Compiler\TrackSafetyValidator;
use App\Tasks\TrackEdit\Compiler\TrackSortRuleSorter;
use App\Tasks\TrackEdit\Compiler\TrackTitleTransformer;
use App\Tasks\TrackEdit\Recipe\V2\TrackCustomRuleParser;
use App\Tasks\TrackEdit\Recipe\V2\TrackRecipeV2Factory;
use App\Tasks\TrackEdit\Recipe\V2\TrackRecipeV2Parser;
use App\Tasks\TrackEdit\StreamKind;
use App\Tasks\TrackEdit\TrackFileSnapshot;
use App\Tasks\TrackEdit\TrackFileSnapshotFactory;
use App\Tasks\TrackEdit\TrackFlagEdit;
use App\Tasks\TrackEdit\TrackFlagState;
use App\Tasks\TrackEdit\TrackLanguageNormalizer;
use App\Tasks\TrackEdit\TrackRoleDetector;
use App\Tasks\TrackEdit\TrackSnapshot;
use App\Tasks\TrackEdit\TrackSnapshotFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Every setting and mode of a version 2 recipe, compiled on a file with an English 5.1 and
 * an English stereo track, and read through the preview the launch and the result panel
 * both receive.
 *
 * The file: video 0; audio 1 English stereo AAC 128 kbps default, 2 English 5.1 E-AC-3
 * 640 kbps, 3 Japanese stereo with the raw tag `jpn`, 4 English stereo commentary named
 * only in its title; subtitles 5 English, 6 English SDH, 7 Japanese "Signs & Songs" with
 * the forced flag, 8 Spanish, 9 with no language.
 */
final class TrackRecipeV2CompilerTest extends TestCase
{
    private const string RULE_ONE = '11111111-1111-4111-8111-111111111111';
    private const string RULE_TWO = '22222222-2222-4222-8222-222222222222';

    public function testPresetLabelsKeepZeroAndRemoveBlanksAndDuplicates(): void
    {
        $normalizer = new TrackLanguageNormalizer(new LanguageUtils());
        $compiler = new TrackRecipeV2Compiler(
            $normalizer,
            new TrackRoleDetector(),
            new TrackConditionEvaluator($normalizer),
            new TrackKeepSelector(),
            new TrackSortRuleSorter(),
            new TrackSafetyValidator(),
            new TrackTitleTransformer(),
        );
        $recipe = TrackRecipeV2Factory::empty();
        $preview = $compiler->compile($this->snapshot($this->tracks()), [
            $recipe,
            TrackRecipeV2Factory::labeled($recipe, '0'),
            TrackRecipeV2Factory::labeled($recipe, '0'),
        ]);

        self::assertSame(['0'], $preview->presetLabels);
    }

    // A blank recipe

    public function testABlankRecipeChangesNothing(): void
    {
        $preview = $this->compile(['version' => 2]);

        self::assertSame([0, 1, 2, 3, 4, 5, 6, 7, 8, 9], $this->keptOrders($preview));
        self::assertSame([], $preview->provenance);
        self::assertSame([], $preview->notes);
        self::assertFalse($preview->skipped);
        foreach ($preview->toEntry()->tracks as $spec) {
            self::assertNull($spec->languageEdit);
            self::assertSame('leave', $spec->titleEdit->operation);
            self::assertSame([], array_filter($spec->flags, static fn(TrackFlagEdit $edit): bool => $edit !== TrackFlagEdit::Leave));
        }
    }

    // Tracks to Keep

    public function testOnlyTheseLanguagesKeepsBothEnglishTracksAndRemovesTheRest(): void
    {
        $preview = $this->compile(['version' => 2, 'audio' => ['keep' => ['mode' => 'only', 'languages' => ['en']]]]);

        self::assertSame([1, 2, 4], $this->keptOrders($preview, StreamKind::Audio));
        self::assertSame('audio.keep', $preview->provenance['3.disposition']);
        self::assertSame([1, 2, 4, 3], $this->allOrders($preview, StreamKind::Audio), 'A removed track follows the kept ones of its type.');
    }

    /** A three-letter raw tag compares as its ISO 639-1 code. */
    public function testOnlyTheseLanguagesMatchesARawThreeLetterTag(): void
    {
        $preview = $this->compile(['version' => 2, 'audio' => ['keep' => ['mode' => 'only', 'languages' => ['ja']]]]);

        self::assertSame([3], $this->keptOrders($preview, StreamKind::Audio));
    }

    /** A Norwegian film is on record as `no`, and its audio is mostly tagged Bokmål. */
    public function testTheOriginalLanguageNorwegianKeepsTheBokmalAudio(): void
    {
        $tracks = [
            $this->make(0, StreamKind::Video, 0, 'und', '', 'HEVC'),
            $this->make(1, StreamKind::Audio, 0, 'nb', '', 'E-AC-3'),
            $this->make(2, StreamKind::Audio, 1, 'en', 'Dub', 'E-AC-3'),
            $this->make(3, StreamKind::Audio, 2, 'nno', '', 'E-AC-3'),
            $this->make(4, StreamKind::Audio, 3, 'sv', '', 'E-AC-3'),
        ];
        $recipe = ['version' => 2, 'audio' => [
            'keep' => ['mode' => 'only', 'languages' => ['original', 'en']],
            'order' => ['mode' => 'sort', 'rules' => [['by' => 'language', 'values' => ['original', 'en']]]],
            'default' => ['mode' => 'original_language'],
        ]];

        $preview = $this->compile($recipe, $this->snapshot($tracks, 'Norwegian'));
        self::assertSame([1, 3, 2], $this->keptOrders($preview, StreamKind::Audio));
        self::assertSame([1], $this->defaultOrders($preview, StreamKind::Audio));

        $preview = $this->compile($recipe, $this->snapshot([$tracks[0], $this->make(1, StreamKind::Audio, 0, 'no', '', 'E-AC-3'), $tracks[2]], 'Norwegian Bokmal'));
        self::assertSame([1, 2], $this->keptOrders($preview, StreamKind::Audio), 'A track tagged Norwegian is the original of a Bokmål title.');
    }

    /** A list that names Norwegian names both written forms, and one that names Bokmål names no more. */
    public function testALanguageListWithNorwegianNamesBothWrittenForms(): void
    {
        $tracks = [
            $this->make(0, StreamKind::Video, 0, 'und', '', 'HEVC'),
            $this->make(1, StreamKind::Text, 0, 'no', '', 'UTF-8'),
            $this->make(2, StreamKind::Text, 1, 'nob', '', 'UTF-8'),
            $this->make(3, StreamKind::Text, 2, 'nn-NO', '', 'UTF-8'),
            $this->make(4, StreamKind::Text, 3, 'da', '', 'UTF-8'),
        ];
        $kept = fn(string $mode, string $language): array => $this->keptOrders(
            $this->compile(['version' => 2, 'text' => ['keep' => ['mode' => $mode, 'languages' => [$language], 'if_none_match' => 'remove']]], $this->snapshot($tracks)),
            StreamKind::Text,
        );

        self::assertSame([1, 2, 3], $kept('only', 'no'));
        self::assertSame([2], $kept('only', 'nb'));
        self::assertSame([4], $kept('except', 'no'));
        self::assertSame([1, 3, 4], $kept('except', 'nb'));
    }

    /**
     * @param array{field: string, operator: string, value?: mixed} $condition
     * @param list<int> $kept
     */
    #[DataProvider('norwegianConditions')]
    public function testARuleReadsNorwegianAsTheListsDo(array $condition, array $kept): void
    {
        $tracks = [
            $this->make(0, StreamKind::Video, 0, 'und', '', 'HEVC'),
            $this->make(1, StreamKind::Audio, 0, 'nb', '', 'AC-3'),
            $this->make(2, StreamKind::Audio, 1, 'no', '', 'AC-3'),
            $this->make(3, StreamKind::Audio, 2, 'en', '', 'AC-3'),
        ];
        $preview = $this->compile(['version' => 2, 'custom_rules' => [$this->rule('6f3b2a1c-4d5e-4f60-8a7b-9c0d1e2f3a4b', [
            ['field' => 'stream_kind', 'operator' => 'equals', 'value' => 'audio'],
            $condition,
        ], ['disposition' => 'remove'])]], $this->snapshot($tracks, 'Norwegian'));

        self::assertSame($kept, $this->keptOrders($preview, StreamKind::Audio));
    }

    /** @return iterable<string, array{array{field: string, operator: string, value: mixed}, list<int>}> */
    public static function norwegianConditions(): iterable
    {
        yield 'is not Norwegian' => [['field' => 'language', 'operator' => 'not_equals', 'value' => 'no'], [1, 2]];
        yield 'is none of Norwegian' => [['field' => 'language', 'operator' => 'not_one_of', 'value' => ['no', 'sv']], [1, 2]];
        yield 'is Norwegian' => [['field' => 'language', 'operator' => 'equals', 'value' => 'no'], [3]];
        yield 'is Bokmål' => [['field' => 'language', 'operator' => 'equals', 'value' => 'nb'], [2, 3]];
        yield 'is not the original' => [['field' => 'language', 'operator' => 'not_equals_field', 'value' => 'file_original_language'], [1, 2]];
    }

    public function testAllExceptTheseRemovesTheListedLanguages(): void
    {
        $preview = $this->compile(['version' => 2, 'audio' => ['keep' => ['mode' => 'except', 'languages' => ['en']]]]);

        self::assertSame([3], $this->keptOrders($preview, StreamKind::Audio));
    }

    public function testAlsoRemoveCommentaryRemovesATrackNamedOnlyInItsTitle(): void
    {
        $preview = $this->compile(['version' => 2, 'audio' => ['keep' => [
            'mode' => 'only', 'languages' => ['en'], 'remove_commentary' => true,
        ]]]);

        self::assertSame([1, 2], $this->keptOrders($preview, StreamKind::Audio));
        self::assertSame('audio.keep.remove_commentary', $preview->provenance['4.disposition']);
    }

    /** Under Only These Languages, a track with no language stays until its own option removes it. */
    public function testOnlyTheseLanguagesKeepsASubtitleWithNoLanguageUnlessItsOptionIsOn(): void
    {
        $preview = $this->compile(['version' => 2, 'text' => ['keep' => ['mode' => 'only', 'languages' => ['en']]]]);

        self::assertSame([5, 6, 9], $this->keptOrders($preview, StreamKind::Text));

        $preview = $this->compile(['version' => 2, 'text' => ['keep' => ['mode' => 'only', 'languages' => ['en'], 'remove_no_language' => true]]]);

        self::assertSame([5, 6], $this->keptOrders($preview, StreamKind::Text));
        self::assertSame('text.keep.remove_no_language', $preview->provenance['9.disposition']);
    }

    public function testKeepForcedKeepsAForcedTrackInAnyLanguage(): void
    {
        $preview = $this->compile(['version' => 2, 'text' => ['keep' => [
            'mode' => 'only', 'languages' => ['en'], 'keep_forced' => true, 'remove_no_language' => true,
        ]]]);

        self::assertSame([5, 6, 7], $this->keptOrders($preview, StreamKind::Text));
    }

    /** The builder hides the other options under None, so a box checked under Only and left checked keeps nothing. */
    public function testNoneRemovesEverySubtitleWhateverTheHiddenOptionsSay(): void
    {
        $preview = $this->compile(['version' => 2, 'text' => ['keep' => [
            'mode' => 'none', 'languages' => ['en'], 'keep_forced' => true, 'one_per_language' => true,
        ]]]);

        self::assertSame([], $this->keptOrders($preview, StreamKind::Text));
        self::assertSame('text.keep', $preview->provenance['7.disposition']);
    }

    public function testAlsoRemoveSdhAndNoLanguageApplyUnderAllExcept(): void
    {
        $preview = $this->compile(['version' => 2, 'text' => ['keep' => [
            'mode' => 'except', 'languages' => ['es'], 'remove_sdh' => true, 'remove_no_language' => true,
        ]]]);

        self::assertSame([5, 7], $this->keptOrders($preview, StreamKind::Text));
        self::assertSame('text.keep.remove_sdh', $preview->provenance['6.disposition']);
        self::assertSame('text.keep', $preview->provenance['8.disposition']);
        self::assertSame('text.keep.remove_no_language', $preview->provenance['9.disposition']);
    }

    /** Tracks to Keep reads the language Missing Languages filled in. */
    public function testTracksToKeepReadsTheLanguageMissingLanguagesFilledIn(): void
    {
        $preview = $this->compile(['version' => 2, 'text' => [
            'keep' => ['mode' => 'only', 'languages' => ['en']],
            'missing_language' => ['mode' => 'language', 'language' => 'en'],
        ]]);

        self::assertSame([5, 6, 9], $this->keptOrders($preview, StreamKind::Text));
        self::assertSame('en', $this->track($preview, 9)->language);
    }

    // If None Match

    public function testKeepAllTracksKeepsEveryTrackAndTheOtherSettingsStillApply(): void
    {
        $preview = $this->compile(['version' => 2, 'audio' => [
            'keep' => ['mode' => 'only', 'languages' => ['de'], 'if_none_match' => 'keep_all'],
            'default' => ['mode' => 'position', 'position' => 1],
        ]]);

        self::assertSame([1, 2, 3, 4], $this->keptOrders($preview, StreamKind::Audio));
        self::assertArrayNotHasKey('1.disposition', $preview->provenance);
        self::assertSame([TrackCompilationNoteCode::NoneMatchedKeptAll], $this->noteCodes($preview));
        self::assertSame(StreamKind::Audio, $preview->notes[0]->kind);
        self::assertSame(
            NameMark::fromStars('No audio track matches *Tracks to Keep*, so every audio track is kept. The other settings still apply.'),
            $preview->notes[0]->message,
        );
        self::assertSame(TrackFlagEdit::Off, $this->track($preview, 2)->flags['default']);
    }

    /** Keep all tracks restores what Tracks to Keep removed, and a custom rule's removal stands, so the note says so. */
    public function testKeepAllTracksNoteNamesTheTracksACustomRuleRemoved(): void
    {
        $preview = $this->compile(['version' => 2,
            'audio' => ['keep' => ['mode' => 'only', 'languages' => ['de'], 'if_none_match' => 'keep_all']],
            'custom_rules' => [$this->rule(self::RULE_ONE, [['field' => 'format', 'operator' => 'equals', 'value' => 'E-AC-3']], ['disposition' => 'remove'])],
        ]);

        self::assertSame([1, 3, 4], $this->keptOrders($preview, StreamKind::Audio));
        self::assertSame('custom:' . self::RULE_ONE, $preview->provenance['2.disposition']);
        self::assertSame([TrackCompilationNoteCode::NoneMatchedKeptAll], $this->noteCodes($preview));
        self::assertSame(
            NameMark::fromStars('No audio track matches *Tracks to Keep*, so every audio track a custom rule does not remove is kept. The other settings still apply.'),
            $preview->notes[0]->message,
        );
    }

    public function testSkipTheFileLeavesEveryTrackAsItIs(): void
    {
        $preview = $this->compile(['version' => 2, 'audio' => [
            'keep' => ['mode' => 'only', 'languages' => ['de'], 'if_none_match' => 'skip_file'],
            'names' => ['mode' => 'clear'],
        ]]);

        self::assertTrue($preview->skipped);
        self::assertSame(NameMark::fromStars('No audio track matches *Tracks to Keep*, so the file is skipped.'), $preview->skipReason);
        self::assertSame([TrackCompilationNoteCode::FileSkipped], $this->noteCodes($preview));
        self::assertSame([0, 1, 2, 3, 4, 5, 6, 7, 8, 9], $this->keptOrders($preview));
        self::assertSame([], $preview->provenance);
        foreach ($preview->toEntry()->tracks as $spec) {
            self::assertSame('leave', $spec->titleEdit->operation);
        }
    }

    public function testRemoveThemRemovesEverySubtitle(): void
    {
        $preview = $this->compile(['version' => 2, 'text' => ['keep' => [
            'mode' => 'only', 'languages' => ['de'], 'remove_no_language' => true, 'if_none_match' => 'remove',
        ]]]);

        self::assertSame([], $this->keptOrders($preview, StreamKind::Text));
        self::assertSame([TrackCompilationNoteCode::NoneMatchedRemoved], $this->noteCodes($preview));
        self::assertFalse($preview->skipped);
    }

    /** A commentary is no main track, so a list that would keep nothing else matches none. */
    public function testOnlyCommentaryLeftCountsAsNoneAndKeepsEveryTrack(): void
    {
        $tracks = [
            $this->make(0, StreamKind::Video, 0, 'ko', '', 'HEVC'),
            $this->make(1, StreamKind::Audio, 0, 'ko', '', 'E-AC-3', 6, ['default' => true]),
            $this->make(2, StreamKind::Audio, 1, 'en', 'Commentary', 'AAC', 2),
            $this->make(3, StreamKind::Audio, 2, 'en', 'Cast', 'AAC', 2, ['commentary' => true]),
        ];
        $recipe = ['version' => 2, 'audio' => ['keep' => ['mode' => 'only', 'languages' => ['en']], 'default' => ['mode' => 'position', 'position' => 1]]];
        $preview = $this->compile($recipe, $this->snapshot($tracks));

        self::assertSame([1, 2, 3], $this->keptOrders($preview, StreamKind::Audio));
        self::assertSame([1], $this->defaultOrders($preview, StreamKind::Audio));
        self::assertSame([TrackCompilationNoteCode::NoneMatchedKeptAll], $this->noteCodes($preview));
        self::assertSame(
            NameMark::fromStars('No audio track but commentary matches *Tracks to Keep*, so every audio track is kept. The other settings still apply.'),
            $preview->notes[0]->message,
        );

        // All Except These reads the same way, and a commentary a custom rule keeps counts as commentary.
        $except = ['version' => 2, 'audio' => ['keep' => ['mode' => 'except', 'languages' => ['ko']]]];
        self::assertSame([1, 2, 3], $this->keptOrders($this->compile($except, $this->snapshot($tracks)), StreamKind::Audio));
        $ruled = ['version' => 2,
            'audio' => ['keep' => ['mode' => 'only', 'languages' => ['ja']]],
            'custom_rules' => [$this->rule(self::RULE_ONE, [['field' => 'title', 'operator' => 'equals', 'value' => 'Commentary']], ['disposition' => 'keep'])],
        ];
        self::assertSame([1, 2, 3], $this->keptOrders($this->compile($ruled, $this->snapshot($tracks)), StreamKind::Audio));
    }

    /** Main audio beside the commentary is a match, so the rest goes. */
    public function testCommentaryBesideMainAudioIsNoReasonToKeepEveryTrack(): void
    {
        $tracks = [
            $this->make(0, StreamKind::Video, 0, 'ko', '', 'HEVC'),
            $this->make(1, StreamKind::Audio, 0, 'ko', '', 'E-AC-3', 6),
            $this->make(2, StreamKind::Audio, 1, 'en', '', 'AAC', 2),
            $this->make(3, StreamKind::Audio, 2, 'en', 'Commentary', 'AAC', 2),
        ];
        $preview = $this->compile(['version' => 2, 'audio' => ['keep' => ['mode' => 'only', 'languages' => ['en']]]], $this->snapshot($tracks));

        self::assertSame([2, 3], $this->keptOrders($preview, StreamKind::Audio));
        self::assertSame([], $preview->notes);
    }

    public function testOnlyCommentaryLeftSkipsTheFile(): void
    {
        $tracks = [
            $this->make(0, StreamKind::Video, 0, 'ko', '', 'HEVC'),
            $this->make(1, StreamKind::Audio, 0, 'ko', '', 'E-AC-3', 6),
            $this->make(2, StreamKind::Audio, 1, 'en', 'Commentary', 'AAC', 2),
        ];
        $preview = $this->compile(['version' => 2, 'audio' => ['keep' => ['mode' => 'only', 'languages' => ['en'], 'if_none_match' => 'skip_file']]], $this->snapshot($tracks));

        self::assertTrue($preview->skipped);
        self::assertSame(NameMark::fromStars('No audio track but commentary matches *Tracks to Keep*, so the file is skipped.'), $preview->skipReason);
    }

    /** Remove Them takes no track the list keeps, so a commentary in a listed language stays. */
    public function testRemoveThemLeavesACommentarySubtitleTheListKeeps(): void
    {
        $tracks = [
            $this->make(0, StreamKind::Video, 0, 'ko', '', 'HEVC'),
            $this->make(1, StreamKind::Text, 0, 'ko', '', 'UTF-8'),
            $this->make(2, StreamKind::Text, 1, 'en', 'Commentary', 'UTF-8'),
            $this->make(3, StreamKind::Text, 2, 'ko', 'Commentary', 'UTF-8'),
        ];
        $keep = ['mode' => 'only', 'languages' => ['en'], 'if_none_match' => 'remove'];
        $preview = $this->compile(['version' => 2, 'text' => ['keep' => $keep]], $this->snapshot($tracks));

        self::assertSame([2], $this->keptOrders($preview, StreamKind::Text));
        self::assertSame([], $preview->notes);

        // The other two count the commentary as no match.
        $all = $this->compile(['version' => 2, 'text' => ['keep' => ['if_none_match' => 'keep_all'] + $keep]], $this->snapshot($tracks));
        self::assertSame([1, 2, 3], $this->keptOrders($all, StreamKind::Text));
        self::assertTrue($this->compile(['version' => 2, 'text' => ['keep' => ['if_none_match' => 'skip_file'] + $keep]], $this->snapshot($tracks))->skipped);

        // With no subtitle in a listed language, commentary goes with the rest.
        $none = $this->compile(['version' => 2, 'text' => ['keep' => ['languages' => ['fr']] + $keep]], $this->snapshot($tracks));
        self::assertSame([], $this->keptOrders($none, StreamKind::Text));
        self::assertSame(NameMark::fromStars('No subtitle track matches *Tracks to Keep*, so every subtitle track is removed.'), $none->notes[0]->message);
    }

    /** A setting that removes nothing leaves a file of commentary alone, whatever If None Match says. */
    public function testAFileOfCommentaryTheListKeepsStaysAsItIs(): void
    {
        $tracks = [
            $this->make(0, StreamKind::Video, 0, 'en', '', 'HEVC'),
            $this->make(1, StreamKind::Audio, 0, 'en', 'Commentary', 'AAC', 2),
            $this->make(2, StreamKind::Text, 0, 'en', 'Commentary', 'UTF-8'),
        ];
        $preview = $this->compile(['version' => 2,
            'audio' => ['keep' => ['mode' => 'only', 'languages' => ['en'], 'if_none_match' => 'skip_file']],
            'text' => ['keep' => ['mode' => 'only', 'languages' => ['en'], 'if_none_match' => 'remove']],
        ], $this->snapshot($tracks));

        self::assertFalse($preview->skipped);
        self::assertSame([0, 1, 2], $this->keptOrders($preview));
        self::assertSame([], $preview->notes);
    }

    /** None removes every subtitle on purpose, so If None Match never brings them back. */
    public function testNoneIgnoresIfNoneMatch(): void
    {
        $preview = $this->compile(['version' => 2, 'text' => ['keep' => ['mode' => 'none', 'if_none_match' => 'skip_file']]]);

        self::assertSame([], $this->keptOrders($preview, StreamKind::Text));
        self::assertFalse($preview->skipped);
        self::assertSame([], $preview->notes);
    }

    /** An Also remove option that empties a type counts as no match, so audio is never lost. */
    public function testAnAlsoRemoveOptionThatEmptiesTheTypeKeepsEveryTrack(): void
    {
        $tracks = array_values(array_filter($this->tracks(), static fn(TrackSnapshot $track): bool => !in_array($track->streamOrder, [1, 2, 3], true)));
        $preview = $this->compile(['version' => 2, 'audio' => ['keep' => [
            'mode' => 'only', 'languages' => ['en'], 'remove_commentary' => true,
        ]]], $this->snapshot($tracks));

        self::assertSame([4], $this->keptOrders($preview, StreamKind::Audio));
        self::assertSame([TrackCompilationNoteCode::NoneMatchedKeptAll], $this->noteCodes($preview));
    }

    /** A file with no subtitle at all is not a file whose subtitles matched nothing. */
    public function testATypeWithNoTracksNeverSkipsTheFile(): void
    {
        $snapshot = $this->snapshot(array_slice($this->tracks(), 0, 5));
        $preview = $this->compile(['version' => 2, 'text' => ['keep' => [
            'mode' => 'only', 'languages' => ['en'], 'if_none_match' => 'skip_file',
        ]]], $snapshot);

        self::assertFalse($preview->skipped);
    }

    // Order

    public function testLanguageThenMostChannelsPutsEnglishFivePointOneBeforeEnglishStereo(): void
    {
        $preview = $this->compile(['version' => 2, 'audio' => ['order' => ['mode' => 'sort', 'rules' => [
            ['by' => 'language', 'values' => ['ja', 'en']],
            ['by' => 'channels', 'direction' => 'descending'],
        ]]]]);

        self::assertSame([3, 2, 1, 4], $this->keptOrders($preview, StreamKind::Audio));
        self::assertSame('audio.order', $preview->provenance['3.order']);
        self::assertSame('audio.order', $preview->provenance['1.order']);
        self::assertArrayNotHasKey('4.order', $preview->provenance, 'A track that did not move records no order.');
    }

    /** Undetermined ranks the subtitle with no language like any other item. */
    public function testUndeterminedRanksTheSubtitleWithNoLanguage(): void
    {
        $preview = $this->compile(['version' => 2, 'text' => ['order' => ['mode' => 'sort', 'rules' => [
            ['by' => 'language', 'values' => ['und', 'en']],
        ]]]]);

        self::assertSame([9, 5, 6, 7, 8], $this->keptOrders($preview, StreamKind::Text));
    }

    /** Tracks the rules tie on keep their source order. */
    public function testTracksStillTiedKeepTheirSourceOrder(): void
    {
        $preview = $this->compile(['version' => 2, 'audio' => ['order' => ['mode' => 'sort', 'rules' => [
            ['by' => 'language', 'values' => ['en']],
        ]]]]);

        self::assertSame([1, 2, 4, 3], $this->keptOrders($preview, StreamKind::Audio));
    }

    public function testFewestChannelsFirst(): void
    {
        $preview = $this->compile(['version' => 2, 'audio' => ['order' => ['mode' => 'sort', 'rules' => [
            ['by' => 'channels', 'direction' => 'ascending'],
        ]]]]);

        self::assertSame([1, 3, 4, 2], $this->keptOrders($preview, StreamKind::Audio));
    }

    /**
     * A missing bitrate sorts last in either direction.
     *
     * @param list<int> $expected
     */
    #[DataProvider('bitrateDirections')]
    public function testAMissingBitrateSortsLast(string $direction, array $expected): void
    {
        $preview = $this->compile(['version' => 2, 'audio' => ['order' => ['mode' => 'sort', 'rules' => [
            ['by' => 'bitrate', 'direction' => $direction],
        ]]]]);

        self::assertSame($expected, $this->keptOrders($preview, StreamKind::Audio));
    }

    /** @return iterable<string, array{string, list<int>}> */
    public static function bitrateDirections(): iterable
    {
        yield 'highest first' => ['descending', [2, 1, 4, 3]];
        yield 'lowest first' => ['ascending', [4, 1, 2, 3]];
    }

    public function testCommentaryLast(): void
    {
        $preview = $this->compile(['version' => 2, 'audio' => ['order' => ['mode' => 'sort', 'rules' => [
            ['by' => 'commentary', 'direction' => 'first'],
        ]]]]);

        self::assertSame([4, 1, 2, 3], $this->keptOrders($preview, StreamKind::Audio));
    }

    /** A format list names the MediaInfo format, the commercial name or the codec a title shows. */
    public function testAFormatRuleMatchesTheCommercialName(): void
    {
        $preview = $this->compile(['version' => 2, 'audio' => ['order' => ['mode' => 'sort', 'rules' => [
            ['by' => 'format', 'values' => ['Dolby Digital Plus']],
        ]]]]);

        self::assertSame([2, 1, 3, 4], $this->keptOrders($preview, StreamKind::Audio));
    }

    public function testForcedFirstThenSdhLast(): void
    {
        $preview = $this->compile(['version' => 2, 'text' => ['order' => ['mode' => 'sort', 'rules' => [
            ['by' => 'forced', 'direction' => 'first'],
            ['by' => 'sdh', 'direction' => 'last'],
        ]]]]);

        self::assertSame([7, 5, 8, 9, 6], $this->keptOrders($preview, StreamKind::Text));
    }

    /** `original` in a ranked list stands for the title's original language. */
    public function testOriginalLanguageInALanguageRule(): void
    {
        $preview = $this->compile(['version' => 2, 'audio' => ['order' => ['mode' => 'sort', 'rules' => [
            ['by' => 'language', 'values' => ['original', 'en']],
        ]]]], $this->snapshot($this->tracks(), 'Japanese'));

        self::assertSame([3, 1, 2, 4], $this->keptOrders($preview, StreamKind::Audio));
    }

    // Extra tracks of one language

    /** With Channels most first, English 5.1 stays and English stereo goes. The commentary is another kind. */
    public function testExtraTracksOfOneLanguageKeepsTheFirstAfterOrder(): void
    {
        $preview = $this->compile(['version' => 2, 'audio' => [
            'keep' => ['mode' => 'only', 'languages' => ['en', 'ja'], 'one_per_language' => true],
            'order' => ['mode' => 'sort', 'rules' => [['by' => 'channels', 'direction' => 'descending']]],
        ]]);

        self::assertSame([2, 3, 4], $this->keptOrders($preview, StreamKind::Audio));
        self::assertSame('audio.keep.one_per_language', $preview->provenance['1.disposition']);
        self::assertSame(1, $this->track($preview, 3)->outputKindOrder, 'Positions are counted after the removal.');
    }

    /** Tracks with no language are not one language, so each one stays. */
    public function testExtraTracksOfOneLanguageNeverGroupsTracksWithNoLanguage(): void
    {
        $tracks = $this->tracks();
        $tracks[] = $this->make(10, StreamKind::Text, 4, 'und', 'PGS 2', 'PGS');
        $preview = $this->compile(['version' => 2, 'text' => ['keep' => [
            'mode' => 'except', 'languages' => [], 'one_per_language' => true,
        ]]], $this->snapshot($tracks));

        self::assertSame([5, 6, 7, 8, 9, 10], $this->keptOrders($preview, StreamKind::Text));
    }

    /** @return iterable<string, array{string}> */
    public static function languageListModes(): iterable
    {
        yield 'Only These Languages' => ['only'];
        yield 'All Except These' => ['except'];
    }

    /** With no original language on record, a list naming it would remove the original audio. */
    #[DataProvider('languageListModes')]
    public function testAnUnknownOriginalLanguageLeavesTheTracksAsTheyAre(string $mode): void
    {
        $preview = $this->compile(['version' => 2, 'audio' => ['keep' => [
            'mode' => $mode, 'languages' => ['original', 'en'], 'remove_commentary' => true, 'one_per_language' => true,
        ], 'names' => ['mode' => 'language_name']]]);

        self::assertSame([1, 2, 3, 4], $this->keptOrders($preview, StreamKind::Audio));
        self::assertSame('English', $this->track($preview, 1)->title, 'The other settings still apply.');
        self::assertSame([TrackCompilationNoteCode::OriginalLanguageUnknown], $this->noteCodes($preview));
        self::assertSame(StreamKind::Audio, $preview->notes[0]->kind);
        self::assertSame(NameMark::fromStars('The title has no original language on record, so *Tracks to Keep* leaves every audio track as it is.'), $preview->notes[0]->message);
    }

    /** Only the type whose list names Original Language is left. */
    public function testAnUnknownOriginalLanguageLeavesOnlyTheTypeThatNamesIt(): void
    {
        $preview = $this->compile(['version' => 2,
            'audio' => ['keep' => ['mode' => 'only', 'languages' => ['en']]],
            'text' => ['keep' => ['mode' => 'only', 'languages' => ['original'], 'remove_sdh' => true, 'if_none_match' => 'skip_file']],
        ]);

        self::assertSame([1, 2, 4], $this->keptOrders($preview, StreamKind::Audio));
        self::assertSame([5, 6, 7, 8, 9], $this->keptOrders($preview, StreamKind::Text));
        self::assertFalse($preview->skipped);
        self::assertSame([StreamKind::Text], array_map(static fn($note): ?StreamKind => $note->kind, $preview->notes));
    }

    /** A custom rule still removes a track of a type Tracks to Keep leaves. */
    public function testACustomRuleStillRemovesWhenTheOriginalLanguageIsUnknown(): void
    {
        $preview = $this->compile(['version' => 2,
            'audio' => ['keep' => ['mode' => 'only', 'languages' => ['original']]],
            'custom_rules' => [$this->rule(self::RULE_ONE, [['field' => 'title', 'operator' => 'contains', 'value' => 'Commentary']], ['disposition' => 'remove'])],
        ]);

        self::assertSame([1, 2, 3], $this->keptOrders($preview, StreamKind::Audio));
    }

    /** A track with no language is not in the original language of a title that has none on record. */
    public function testARuleForTheOriginalLanguageMatchesNothingWhenItIsUnknown(): void
    {
        $preview = $this->compile(['version' => 2, 'custom_rules' => [$this->rule(
            self::RULE_ONE,
            [['field' => 'language', 'operator' => 'equals_field', 'value' => 'file_original_language']],
            ['disposition' => 'remove'],
        )]]);

        self::assertSame([0, 1, 2, 3, 4, 5, 6, 7, 8, 9], $this->keptOrders($preview));
    }

    /** @return iterable<string, array{string, list<int>}> */
    public static function forcedDirections(): iterable
    {
        yield 'forced first' => ['first', [13, 14, 15, 5, 6, 12]];
        yield 'forced last' => ['last', [5, 6, 12, 13, 14, 15]];
    }

    /**
     * An extra has the same language and the same kind, so a full, a forced, and an SDH
     * subtitle of one language each stay, wherever Order puts them.
     *
     * @param list<int> $expected
     */
    #[DataProvider('forcedDirections')]
    public function testExtraTracksOfOneLanguageCountsEachKindOfSubtitleOnItsOwn(string $direction, array $expected): void
    {
        $tracks = [
            $this->make(0, StreamKind::Video, 0, 'en', '', 'HEVC'),
            $this->make(1, StreamKind::Audio, 0, 'ja', '', 'AAC', 2),
            $this->make(5, StreamKind::Text, 0, 'en', 'Full Subtitles', 'ASS'),
            $this->make(6, StreamKind::Text, 1, 'en', 'SDH', 'UTF-8'),
            $this->make(11, StreamKind::Text, 2, 'en', 'Dialogue [Other Group]', 'ASS'),
            $this->make(12, StreamKind::Text, 3, 'en', 'Commentary', 'UTF-8'),
            $this->make(13, StreamKind::Text, 4, 'en', 'Signs & Songs', 'ASS'),
            $this->make(14, StreamKind::Text, 5, 'en', 'Forced SDH', 'UTF-8', null, ['forced' => true]),
            $this->make(15, StreamKind::Text, 6, 'en', 'Songs', 'ASS'),
            $this->make(16, StreamKind::Text, 7, 'en', 'S&S', 'ASS'),
        ];
        $preview = $this->compile(['version' => 2, 'text' => [
            'keep' => ['mode' => 'except', 'languages' => [], 'one_per_language' => true],
            'order' => ['mode' => 'sort', 'rules' => [['by' => 'forced', 'direction' => $direction]]],
        ]], $this->snapshot($tracks));

        self::assertSame($expected, $this->keptOrders($preview, StreamKind::Text));
        self::assertSame('text.keep.one_per_language', $preview->provenance['11.disposition']);
        self::assertSame('text.keep.one_per_language', $preview->provenance['16.disposition']);
    }

    /** A commentary and an audio description track never take the place of the main audio. */
    public function testExtraTracksOfOneLanguageCountsEachKindOfAudioOnItsOwn(): void
    {
        $tracks = [
            $this->make(0, StreamKind::Video, 0, 'en', '', 'HEVC'),
            $this->make(1, StreamKind::Audio, 0, 'en', 'Commentary with the cast', 'AAC', 2),
            $this->make(2, StreamKind::Audio, 1, 'en', 'Audio Description', 'AAC', 2),
            $this->make(3, StreamKind::Audio, 2, 'en', 'Surround', 'AC-3', 6),
            $this->make(4, StreamKind::Audio, 3, 'en', 'Stereo', 'AAC', 2),
            $this->make(5, StreamKind::Audio, 4, 'en', 'Commentary with the crew', 'AAC', 2),
        ];
        $preview = $this->compile(['version' => 2, 'audio' => [
            'keep' => ['mode' => 'except', 'languages' => [], 'one_per_language' => true],
        ]], $this->snapshot($tracks));

        self::assertSame([1, 2, 3], $this->keptOrders($preview, StreamKind::Audio));
    }

    // Default track

    public function testTrackNumberOneIsTheFirstAfterOrder(): void
    {
        $preview = $this->compile(['version' => 2, 'audio' => [
            'order' => ['mode' => 'sort', 'rules' => [['by' => 'channels', 'direction' => 'descending']]],
            'default' => ['mode' => 'position', 'position' => 1],
        ]]);

        self::assertSame(TrackFlagEdit::On, $this->track($preview, 2)->flags['default']);
        self::assertSame(TrackFlagEdit::Off, $this->track($preview, 1)->flags['default']);
        self::assertSame(TrackFlagEdit::Off, $this->track($preview, 3)->flags['default']);
        self::assertSame('audio.default', $preview->provenance['1.flag.default']);
        self::assertSame([], $preview->warnings);
    }

    public function testALanguagePicksTheFirstTrackInThatLanguage(): void
    {
        $preview = $this->compile(['version' => 2, 'audio' => ['default' => ['mode' => 'language', 'language' => 'ja']]]);

        self::assertSame([3], $this->defaultOrders($preview, StreamKind::Audio));
    }

    public function testALanguageWithNoMatchingTrackLeavesNoDefault(): void
    {
        $preview = $this->compile(['version' => 2, 'audio' => ['default' => ['mode' => 'language', 'language' => 'de']]]);

        self::assertSame([], $this->defaultOrders($preview, StreamKind::Audio));
        self::assertSame([TrackCompilationNoteCode::NoDefaultMatch], $this->noteCodes($preview));
        self::assertSame('No audio track is in German, so no audio track is the default.', $preview->notes[0]->message);
    }

    /** A language the name map leaves out, one with no ISO 639-1 code such as Middle English, is named rather than written as its code. */
    public function testALanguageOutsideTheNameMapIsNamed(): void
    {
        $preview = $this->compile(['version' => 2, 'audio' => ['default' => ['mode' => 'language', 'language' => 'enm']]]);

        self::assertSame('No audio track is in Middle English, so no audio track is the default.', $preview->notes[0]->message);
    }

    public function testOriginalLanguagePicksTheFirstTrackInTheTitlesLanguage(): void
    {
        $preview = $this->compile(
            ['version' => 2, 'audio' => ['default' => ['mode' => 'original_language']]],
            $this->snapshot($this->tracks(), 'Japanese'),
        );

        self::assertSame([3], $this->defaultOrders($preview, StreamKind::Audio));
        self::assertSame([], $preview->notes);
    }

    /** An unknown original language leaves the default as it is, and the panel says so. */
    public function testAnUnknownOriginalLanguageLeavesTheDefaultAsItIs(): void
    {
        $preview = $this->compile(['version' => 2, 'audio' => ['default' => ['mode' => 'original_language']]]);

        self::assertSame([1], $this->defaultOrders($preview, StreamKind::Audio));
        self::assertArrayNotHasKey('1.flag.default', $preview->provenance);
        self::assertSame([TrackCompilationNoteCode::OriginalLanguageUnknown], $this->noteCodes($preview));
        self::assertNull($preview->notes[0]->kind);
    }

    public function testNoneClearsEveryDefault(): void
    {
        $preview = $this->compile(['version' => 2, 'audio' => ['default' => ['mode' => 'none']]]);

        self::assertSame([], $this->defaultOrders($preview, StreamKind::Audio));
        self::assertSame([], $preview->notes);
    }

    /** A forced track is never the default, so Track number 1 passes over one that sorts first. */
    public function testTrackNumberPassesOverAForcedSubtitle(): void
    {
        $preview = $this->compile(['version' => 2, 'text' => [
            'order' => ['mode' => 'sort', 'rules' => [['by' => 'forced', 'direction' => 'first']]],
            'default' => ['mode' => 'position', 'position' => 1],
        ]]);

        self::assertSame([7, 5, 6, 8, 9], $this->keptOrders($preview, StreamKind::Text));
        self::assertSame([5], $this->defaultOrders($preview, StreamKind::Text));
        self::assertSame(TrackFlagEdit::Off, $this->track($preview, 7)->flags['default']);
    }

    /** Track number counts the kept tracks of the type after Order, from 1. */
    public function testTrackNumberPicksTheTrackAtThatNumberAfterOrder(): void
    {
        $preview = $this->compile(['version' => 2, 'audio' => [
            'order' => ['mode' => 'sort', 'rules' => [['by' => 'channels', 'direction' => 'descending']]],
            'default' => ['mode' => 'position', 'position' => 3],
        ]]);

        self::assertSame([2, 1, 3, 4], $this->keptOrders($preview, StreamKind::Audio));
        self::assertSame([3], $this->defaultOrders($preview, StreamKind::Audio));
        self::assertSame([], $preview->notes);
    }

    /** A forced track at the number passes the default to the next track that is not forced. */
    public function testAForcedTrackAtTheNumberPassesTheDefaultOn(): void
    {
        $preview = $this->compile(['version' => 2, 'text' => ['default' => ['mode' => 'position', 'position' => 3]]]);

        self::assertSame([5, 6, 7, 8, 9], $this->keptOrders($preview, StreamKind::Text));
        self::assertSame([8], $this->defaultOrders($preview, StreamKind::Text));
    }

    /** A file with fewer tracks than the number gets no default, and the panel says so. */
    public function testATrackNumberPastTheLastTrackLeavesNoDefault(): void
    {
        $preview = $this->compile(['version' => 2, 'audio' => ['default' => ['mode' => 'position', 'position' => 5]]]);

        self::assertSame([], $this->defaultOrders($preview, StreamKind::Audio));
        self::assertSame([TrackCompilationNoteCode::NoDefaultMatch], $this->noteCodes($preview));
        self::assertSame('The file keeps 4 audio tracks, so no audio track is number 5 and none is the default.', $preview->notes[0]->message);
    }

    /** Only forced tracks from the number on leave no default. */
    public function testOnlyForcedTracksFromTheNumberOnLeaveNoDefault(): void
    {
        $preview = $this->compile(['version' => 2, 'text' => [
            'order' => ['mode' => 'sort', 'rules' => [['by' => 'forced', 'direction' => 'last']]],
            'default' => ['mode' => 'position', 'position' => 5],
        ]]);

        self::assertSame([5, 6, 8, 9, 7], $this->keptOrders($preview, StreamKind::Text));
        self::assertSame([], $this->defaultOrders($preview, StreamKind::Text));
        self::assertSame('Every subtitle track from number 5 on is forced, so no subtitle track is the default.', $preview->notes[0]->message);
    }

    /** A forced track that was the default loses the flag, so it is never both. */
    public function testAForcedDefaultSubtitleLosesTheDefault(): void
    {
        $tracks = array_map(
            fn(TrackSnapshot $track): TrackSnapshot => $track->streamOrder === 7
                ? $this->make(7, StreamKind::Text, 2, 'ja', 'Signs & Songs', 'ASS', null, ['forced' => true, 'default' => true])
                : $track,
            $this->tracks(),
        );
        $preview = $this->compile(['version' => 2, 'text' => ['default' => ['mode' => 'language', 'language' => 'ja']]], $this->snapshot($tracks));

        self::assertSame([], $this->defaultOrders($preview, StreamKind::Text));
        self::assertSame('No subtitle track that is not forced is in Japanese, so no subtitle track is the default.', $preview->notes[0]->message);
    }

    /** A file whose every subtitle is forced gets no default subtitle. */
    public function testTrackNumberWithOnlyForcedSubtitlesLeavesNoDefault(): void
    {
        $tracks = array_values(array_filter($this->tracks(), static fn(TrackSnapshot $track): bool => $track->streamKind !== StreamKind::Text || $track->streamOrder === 7));
        $preview = $this->compile(['version' => 2, 'text' => ['default' => ['mode' => 'position', 'position' => 1]]], $this->snapshot($tracks));

        self::assertSame([], $this->defaultOrders($preview, StreamKind::Text));
        self::assertSame('Every subtitle track is forced, so no subtitle track is the default.', $preview->notes[0]->message);
    }

    /** Only subtitles are passed over for being forced, so forced audio and video can be the default. */
    public function testForcedAudioAndVideoCanBeTheDefault(): void
    {
        $tracks = [
            $this->make(0, StreamKind::Video, 0, 'zh', '', 'HEVC', null, ['forced' => true]),
            $this->make(1, StreamKind::Audio, 0, 'zh', '', 'E-AC-3', 6, ['default' => true, 'forced' => true]),
            $this->make(2, StreamKind::Audio, 1, 'zh', 'Commentary', 'AAC', 2),
        ];
        $audio = fn(array $default): array => $this->defaultOrders(
            $this->compile(['version' => 2, 'audio' => ['default' => $default], 'video' => ['default' => ['mode' => 'position', 'position' => 1]]], $this->snapshot($tracks, 'Chinese')),
            StreamKind::Audio,
        );

        self::assertSame([1], $audio(['mode' => 'position', 'position' => 1]));
        self::assertSame([1], $audio(['mode' => 'language', 'language' => 'zh']));
        self::assertSame([1], $audio(['mode' => 'original_language']));
        $preview = $this->compile(['version' => 2, 'video' => ['default' => ['mode' => 'position', 'position' => 1]]], $this->snapshot($tracks));
        self::assertSame([0], $this->defaultOrders($preview, StreamKind::Video));
        self::assertSame([], $preview->notes);
    }

    /** Order sorts audio description and commentary subtitles last, so neither becomes the default. */
    public function testOrderKeepsAudioDescriptionAndCommentarySubtitlesFromTheDefault(): void
    {
        $tracks = [
            $this->make(0, StreamKind::Video, 0, 'en', '', 'HEVC'),
            $this->make(1, StreamKind::Audio, 0, 'en', 'Audio Description', 'AAC', 2),
            $this->make(2, StreamKind::Audio, 1, 'en', 'Flagged', 'AAC', 2, ['visual_impaired' => true]),
            $this->make(3, StreamKind::Audio, 2, 'en', '', 'E-AC-3', 6, ['default' => true]),
            $this->make(4, StreamKind::Text, 0, 'en', 'Commentary', 'UTF-8', null, ['default' => true]),
            $this->make(5, StreamKind::Text, 1, 'en', 'SDH', 'UTF-8'),
        ];
        $preview = $this->compile(['version' => 2,
            'audio' => [
                'order' => ['mode' => 'sort', 'rules' => [['by' => 'audio_description', 'direction' => 'last'], ['by' => 'channels', 'direction' => 'ascending']]],
                'default' => ['mode' => 'position', 'position' => 1],
            ],
            'text' => [
                'order' => ['mode' => 'sort', 'rules' => [['by' => 'commentary', 'direction' => 'last'], ['by' => 'sdh', 'direction' => 'last']]],
                'default' => ['mode' => 'position', 'position' => 1],
            ],
        ], $this->snapshot($tracks));

        self::assertSame([3, 1, 2], $this->keptOrders($preview, StreamKind::Audio));
        self::assertSame([3], $this->defaultOrders($preview, StreamKind::Audio));
        self::assertSame([5, 4], $this->keptOrders($preview, StreamKind::Text));
        self::assertSame([5], $this->defaultOrders($preview, StreamKind::Text));
    }

    public function testVideoTrackNumber(): void
    {
        $preview = $this->compile(['version' => 2, 'video' => ['default' => ['mode' => 'position', 'position' => 1]]]);

        self::assertSame(TrackFlagEdit::On, $this->track($preview, 0)->flags['default']);
        self::assertSame('video.default', $preview->provenance['0.flag.default']);
    }

    // Missing Languages

    public function testALanguageFillsATrackWithNoLanguage(): void
    {
        $preview = $this->compile(['version' => 2, 'text' => ['missing_language' => ['mode' => 'language', 'language' => 'de']]]);

        self::assertSame('de', $this->track($preview, 9)->language);
        self::assertSame('text.missing_language', $preview->provenance['9.language']);
        self::assertSame('de', $preview->toEntry()->tracks[9]->languageEdit);
        self::assertArrayNotHasKey('5.language', $preview->provenance);
    }

    public function testOriginalLanguageFillsTheTitlesLanguage(): void
    {
        $preview = $this->compile(
            ['version' => 2, 'text' => ['missing_language' => ['mode' => 'original_language']]],
            $this->snapshot($this->tracks(), 'Japanese'),
        );

        self::assertSame('ja', $this->track($preview, 9)->language);
    }

    public function testAnUnknownOriginalLanguageFillsNothing(): void
    {
        $preview = $this->compile(['version' => 2, 'text' => ['missing_language' => ['mode' => 'original_language']]]);

        self::assertSame('und', $this->track($preview, 9)->language);
        self::assertSame([TrackCompilationNoteCode::OriginalLanguageUnknown], $this->noteCodes($preview));
    }

    /** An MP4 stores a three-letter code. */
    public function testAnMp4TakesTheThreeLetterCode(): void
    {
        $preview = $this->compile(
            ['version' => 2, 'text' => ['missing_language' => ['mode' => 'language', 'language' => 'de'], 'default' => ['mode' => 'position', 'position' => 1]]],
            $this->snapshot($this->tracks(), null, 'mp4'),
        );

        self::assertSame('deu', $this->track($preview, 9)->language);
    }

    /** A tag that names no known language, such as `zxx`, is not a missing one. */
    public function testATagThatIsNotALanguageIsLeftAlone(): void
    {
        $tracks = $this->tracks();
        $tracks[3] = $this->make(3, StreamKind::Audio, 2, 'zxx', '', 'AAC', 2);
        $tracks = array_values($tracks);
        $preview = $this->compile(
            ['version' => 2, 'audio' => ['missing_language' => ['mode' => 'language', 'language' => 'en']]],
            $this->snapshot($tracks),
        );

        self::assertSame('zxx', $this->track($preview, 3)->language);
    }

    // Forced Flag

    public function testFromTitleSetsTheFlagWhereTheTitleMarksATrackForcedAndLeavesTheRest(): void
    {
        $tracks = $this->tracks();
        $tracks[] = $this->make(10, StreamKind::Text, 4, 'en', 'English Forced', 'ASS');
        $tracks[] = $this->make(11, StreamKind::Text, 5, 'en', 'Narrative', 'ASS', null, ['forced' => true]);
        $preview = $this->compile(['version' => 2, 'text' => ['forced' => ['mode' => 'from_title']]], $this->snapshot($tracks));

        self::assertSame(TrackFlagEdit::On, $this->track($preview, 10)->flags['forced']);
        self::assertSame(TrackFlagEdit::On, $this->track($preview, 7)->flags['forced']);
        self::assertSame(TrackFlagEdit::Leave, $this->track($preview, 11)->flags['forced'], 'A flag the title does not explain stays.');
        self::assertSame(TrackFlagEdit::Leave, $this->track($preview, 5)->flags['forced']);
        self::assertSame('text.forced', $preview->provenance['10.flag.forced']);
    }

    public function testClearRemovesEveryForcedFlag(): void
    {
        $preview = $this->compile(['version' => 2, 'text' => ['forced' => ['mode' => 'clear']]]);

        foreach ([5, 6, 7, 8, 9] as $order) {
            self::assertSame(TrackFlagEdit::Off, $this->track($preview, $order)->flags['forced']);
        }
    }

    // SDH Flag

    public function testSdhFromTitleSetsTheFlagWhereTheTitleMarksATrackSdhAndLeavesTheRest(): void
    {
        $tracks = $this->tracks();
        $tracks[] = $this->make(10, StreamKind::Text, 5, 'en', 'English [CC]', 'UTF-8');
        $tracks[] = $this->make(11, StreamKind::Text, 6, 'en', 'English', 'UTF-8', null, ['hearing_impaired' => true]);
        $preview = $this->compile(['version' => 2, 'text' => ['sdh' => ['mode' => 'from_title']]], $this->snapshot($tracks));

        self::assertSame(TrackFlagEdit::On, $this->track($preview, 6)->flags['hearing_impaired']);
        self::assertSame(TrackFlagEdit::On, $this->track($preview, 10)->flags['hearing_impaired']);
        self::assertSame(TrackFlagEdit::Leave, $this->track($preview, 11)->flags['hearing_impaired'], 'A flag the title does not explain stays.');
        self::assertSame(TrackFlagEdit::Leave, $this->track($preview, 5)->flags['hearing_impaired']);
        self::assertSame('text.sdh', $preview->provenance['6.flag.hearing_impaired']);
    }

    public function testSdhClearRemovesEveryHearingImpairedFlag(): void
    {
        $preview = $this->compile(['version' => 2, 'text' => ['sdh' => ['mode' => 'clear']]]);

        foreach ([5, 6, 7, 8, 9] as $order) {
            self::assertSame(TrackFlagEdit::Off, $this->track($preview, $order)->flags['hearing_impaired']);
        }
    }

    /** A later preset's SDH Flag applies where the earlier one leaves it as is. */
    public function testSdhFlagComesFromTheFirstPresetThatSetsIt(): void
    {
        $preview = $this->compileMany([
            ['version' => 2, 'text' => ['forced' => ['mode' => 'clear']]],
            ['version' => 2, 'text' => ['sdh' => ['mode' => 'from_title']]],
        ]);

        self::assertSame(TrackFlagEdit::On, $this->track($preview, 6)->flags['hearing_impaired']);
        self::assertSame(TrackFlagEdit::Off, $this->track($preview, 6)->flags['forced']);
    }

    // Track Names

    /** A raw three-letter tag reads as its language name. */
    public function testLanguageNameNamesEachTrack(): void
    {
        $preview = $this->compile(['version' => 2, 'audio' => ['names' => ['mode' => 'language_name']]]);

        self::assertSame('English', $this->track($preview, 1)->title);
        self::assertSame('Japanese', $this->track($preview, 3)->title);
        self::assertSame('audio.names', $preview->provenance['3.base_title']);
    }

    public function testATemplateReadsTheTrack(): void
    {
        $preview = $this->compile(['version' => 2, 'audio' => [
            'names' => ['mode' => 'template', 'template' => '{language_name} {channels}'],
        ]]);

        self::assertSame('English 5.1', $this->track($preview, 2)->title);
        self::assertSame('English 2.0', $this->track($preview, 1)->title);
    }

    /** `{position}` counts the final order. */
    public function testATemplatePositionReadsTheOrderAfterSorting(): void
    {
        $preview = $this->compile(['version' => 2, 'audio' => [
            'order' => ['mode' => 'sort', 'rules' => [['by' => 'channels', 'direction' => 'descending']]],
            'names' => ['mode' => 'template', 'template' => 'Track {position}'],
        ]]);

        self::assertSame('Track 1', $this->track($preview, 2)->title);
        self::assertSame('Track 2', $this->track($preview, 1)->title);
    }

    public function testClearEmptiesEveryTitle(): void
    {
        $preview = $this->compile(['version' => 2, 'text' => ['names' => ['mode' => 'clear']]]);

        self::assertSame('', $this->track($preview, 6)->title);
        self::assertSame('set', $preview->toEntry()->tracks[6]->titleEdit->operation);
        self::assertSame('', $preview->toEntry()->tracks[6]->titleEdit->value);
    }

    public function testVideoTemplate(): void
    {
        $preview = $this->compile(['version' => 2, 'video' => ['names' => ['mode' => 'template', 'template' => '{resolution}']]]);

        self::assertSame('1080p', $this->track($preview, 0)->title);
    }

    /** A forced track takes its exception and every other subtitle takes the template. */
    public function testAnExceptionNamesTheTracksWithItsRole(): void
    {
        $preview = $this->compile(['version' => 2, 'text' => ['names' => [
            'mode' => 'template',
            'template' => 'Dialogue {language_name}',
            'exceptions' => [['role' => 'forced', 'template' => 'Signs']],
        ]]]);

        self::assertSame('Signs', $this->track($preview, 7)->title);
        self::assertSame('Dialogue English', $this->track($preview, 5)->title);
        self::assertSame('Dialogue English', $this->track($preview, 6)->title);
        self::assertSame('text.names', $preview->provenance['7.base_title']);
    }

    /** SDH and forced read the title too, as Tracks to Keep does. */
    public function testAnExceptionRoleReadsTheTitle(): void
    {
        $tracks = $this->tracks();
        $tracks[] = $this->make(10, StreamKind::Text, 5, 'en', 'Signs / Songs', 'ASS');
        $tracks[] = $this->make(11, StreamKind::Text, 6, 'en', 'Signs & Dialogue', 'ASS');
        $preview = $this->compile(['version' => 2, 'text' => ['names' => [
            'mode' => 'template',
            'template' => 'Dialogue',
            'exceptions' => [['role' => 'forced', 'template' => 'Signs'], ['role' => 'hearing_impaired', 'template' => 'CC']],
        ]]], $this->snapshot($tracks));

        self::assertSame('CC', $this->track($preview, 6)->title);
        self::assertSame('Signs', $this->track($preview, 10)->title);
        self::assertSame('Dialogue', $this->track($preview, 11)->title, 'A dialogue word makes a signs title a full track.');
        self::assertSame('Dialogue', $this->track($preview, 5)->title);
    }

    /** A track with two roles takes the first exception it matches. */
    public function testTheFirstMatchingExceptionWins(): void
    {
        $tracks = $this->tracks();
        $tracks[] = $this->make(10, StreamKind::Text, 5, 'en', 'English Forced SDH', 'ASS');
        $exceptions = [['role' => 'hearing_impaired', 'template' => 'CC'], ['role' => 'forced', 'template' => 'Signs']];
        $recipe = ['version' => 2, 'text' => ['names' => ['mode' => 'template', 'template' => 'Dialogue', 'exceptions' => $exceptions]]];

        self::assertSame('CC', $this->track($this->compile($recipe, $this->snapshot($tracks)), 10)->title);
        $recipe['text']['names']['exceptions'] = array_reverse($exceptions);
        self::assertSame('Signs', $this->track($this->compile($recipe, $this->snapshot($tracks)), 10)->title);
    }

    /** An exception reads the flags Forced Flag left, so a cleared forced track is a full track. */
    public function testAnExceptionReadsTheForcedFlagTheSettingLeft(): void
    {
        $tracks = $this->tracks();
        $tracks[] = $this->make(10, StreamKind::Text, 5, 'en', 'Songs', 'ASS', null, ['forced' => true]);
        $names = ['mode' => 'template', 'template' => 'Dialogue', 'exceptions' => [['role' => 'forced', 'template' => 'Signs']]];

        $cleared = $this->compile(['version' => 2, 'text' => ['forced' => ['mode' => 'clear'], 'names' => $names]], $this->snapshot($tracks));
        self::assertSame('Dialogue', $this->track($cleared, 10)->title);

        $left = $this->compile(['version' => 2, 'text' => ['names' => $names]], $this->snapshot($tracks));
        self::assertSame('Signs', $this->track($left, 10)->title);
    }

    /** Audio offers every role, and audio description and original read the flag alone. */
    public function testAudioExceptions(): void
    {
        $tracks = $this->tracks();
        $tracks[] = $this->make(10, StreamKind::Audio, 4, 'en', 'English Forced', 'AAC', 2);
        $tracks[] = $this->make(11, StreamKind::Audio, 5, 'en', 'Described', 'AAC', 2, ['visual_impaired' => true]);
        $tracks[] = $this->make(12, StreamKind::Audio, 6, 'ja', 'Original', 'AAC', 2);
        $preview = $this->compile(['version' => 2, 'audio' => ['names' => [
            'mode' => 'template',
            'template' => '{language_name}',
            'exceptions' => [
                ['role' => 'commentary', 'template' => 'Commentary'],
                ['role' => 'forced', 'template' => 'Forced {language_name}'],
                ['role' => 'visual_impaired', 'template' => 'Audio description'],
                ['role' => 'original', 'template' => 'Original audio'],
            ],
        ]]], $this->snapshot($tracks));

        self::assertSame('Commentary', $this->track($preview, 4)->title);
        self::assertSame('Forced English', $this->track($preview, 10)->title);
        self::assertSame('Audio description', $this->track($preview, 11)->title);
        self::assertSame('Japanese', $this->track($preview, 12)->title, 'Original reads the flag, not the title.');
        self::assertSame('English', $this->track($preview, 1)->title);
    }

    /** A custom rule's title still wins over an exception. */
    public function testACustomRuleTitleWinsOverAnException(): void
    {
        $preview = $this->compile(['version' => 2,
            'text' => ['names' => ['mode' => 'template', 'template' => 'Dialogue', 'exceptions' => [['role' => 'forced', 'template' => 'Signs']]]],
            'custom_rules' => [$this->rule(self::RULE_ONE, [['field' => 'stream_order', 'operator' => 'equals', 'value' => 7]], [
                'base_title' => ['operation' => 'set', 'value' => 'Songs'],
            ])],
        ]);

        self::assertSame('Songs', $this->track($preview, 7)->title);
    }

    // Custom rules

    /** A custom rule runs first, so it wins over Tracks to Keep. */
    public function testACustomRuleWinsOverTracksToKeep(): void
    {
        $preview = $this->compile(['version' => 2,
            'audio' => ['keep' => ['mode' => 'only', 'languages' => ['en']]],
            'custom_rules' => [
                $this->rule(self::RULE_ONE, [['field' => 'language', 'operator' => 'equals', 'value' => 'jpn']], ['disposition' => 'keep']),
                $this->rule(self::RULE_TWO, [['field' => 'format', 'operator' => 'equals', 'value' => 'E-AC-3'], ['field' => 'channels', 'operator' => 'greater_or_equal', 'value' => 6]], ['disposition' => 'remove']),
            ],
        ]);

        self::assertSame([1, 3, 4], $this->keptOrders($preview, StreamKind::Audio));
        self::assertSame('custom:' . self::RULE_ONE, $preview->provenance['3.disposition']);
        self::assertSame('custom:' . self::RULE_TWO, $preview->provenance['2.disposition']);
        self::assertSame('custom:' . self::RULE_ONE, $preview->provenance['7.disposition']);
        self::assertSame([self::RULE_ONE => 2, self::RULE_TWO => 1], $preview->matchCounts, 'jpn matches the ja subtitle too.');
    }

    /** A custom rule reads source values, so it sees the language before Missing Languages. */
    public function testACustomRuleReadsSourceValues(): void
    {
        $preview = $this->compile(['version' => 2,
            'text' => ['missing_language' => ['mode' => 'language', 'language' => 'en']],
            'custom_rules' => [$this->rule(self::RULE_ONE, [['field' => 'language', 'operator' => 'is_blank']], ['flags' => ['forced' => 'on']])],
        ]);

        self::assertSame(TrackFlagEdit::On, $this->track($preview, 9)->flags['forced']);
        self::assertSame('en', $this->track($preview, 9)->language);
    }

    public function testACustomRuleTitleWinsOverTrackNamesAndItsTransformsRunAfter(): void
    {
        $preview = $this->compile(['version' => 2,
            'audio' => ['names' => ['mode' => 'language_name']],
            'custom_rules' => [
                $this->rule(self::RULE_ONE, [['field' => 'stream_order', 'operator' => 'equals', 'value' => 1]], [
                    'base_title' => ['operation' => 'set', 'value' => 'Main'],
                ]),
                $this->rule(self::RULE_TWO, [['field' => 'stream_kind', 'operator' => 'equals', 'value' => 'audio']], [
                    'title_transforms' => [['operation' => 'append_if_missing', 'value' => '({codec})']],
                ]),
            ],
        ]);

        self::assertSame('Main (AAC)', $this->track($preview, 1)->title);
        self::assertSame('English (E-AC-3)', $this->track($preview, 2)->title);
        self::assertSame('custom:' . self::RULE_ONE, $preview->provenance['1.base_title']);
    }

    /** A default a custom rule set stays, and Default Track sets the rest. */
    public function testACustomRuleDefaultStays(): void
    {
        $preview = $this->compile(['version' => 2,
            'audio' => ['default' => ['mode' => 'position', 'position' => 1]],
            'custom_rules' => [$this->rule(self::RULE_ONE, [['field' => 'stream_order', 'operator' => 'equals', 'value' => 3]], ['flags' => ['default' => 'on']])],
        ]);

        self::assertSame([1, 3], $this->defaultOrders($preview, StreamKind::Audio));
        self::assertSame([], $preview->warnings);
        self::assertSame([], $this->noteCodes($preview));
    }

    /** A forced flag a custom rule set or cleared decides the role for Default Track. */
    public function testACustomRuleFlagDecidesATrackRole(): void
    {
        $preview = $this->compile(['version' => 2,
            'text' => ['default' => ['mode' => 'position', 'position' => 1]],
            'custom_rules' => [$this->rule(self::RULE_ONE, [['field' => 'stream_order', 'operator' => 'equals', 'value' => 5]], ['flags' => ['forced' => 'on']])],
        ]);
        self::assertSame([6], $this->defaultOrders($preview, StreamKind::Text));

        $preview = $this->compile(['version' => 2,
            'text' => ['default' => ['mode' => 'language', 'language' => 'ja']],
            'custom_rules' => [$this->rule(self::RULE_ONE, [['field' => 'stream_order', 'operator' => 'equals', 'value' => 7]], ['flags' => ['forced' => 'off']])],
        ]);
        self::assertSame([7], $this->defaultOrders($preview, StreamKind::Text));
    }

    /** Forced Flag runs before Default Track, so a subtitle it marks forced is not picked. */
    public function testForcedFlagRunsBeforeDefaultTrack(): void
    {
        $preview = $this->compile(['version' => 2, 'text' => [
            'default' => ['mode' => 'position', 'position' => 1],
            'forced' => ['mode' => 'clear'],
            'order' => ['mode' => 'sort', 'rules' => [['by' => 'forced', 'direction' => 'first']]],
        ]]);

        self::assertSame([7], $this->defaultOrders($preview, StreamKind::Text));
        self::assertSame(TrackFlagEdit::Off, $this->track($preview, 7)->flags['forced']);
    }

    /** An After rule sees the forced flag From Title set, where a Before rule reads the source. */
    public function testAnAfterRuleSeesTheForcedFlagTheSettingsSet(): void
    {
        $tracks = $this->tracks();
        $tracks[] = $this->make(10, StreamKind::Text, 5, 'en', 'Songs & Signs', 'ASS');
        $recipe = fn(string $timing): array => ['version' => 2,
            'text' => ['forced' => ['mode' => 'from_title']],
            'custom_rules' => [['timing' => $timing] + $this->rule(self::RULE_ONE, [
                ['field' => 'stream_kind', 'operator' => 'equals', 'value' => 'text'],
                ['field' => 'forced', 'operator' => 'is_true'],
            ], ['base_title' => ['operation' => 'set', 'value' => 'Signs']])],
        ];

        $after = $this->compile($recipe('after'), $this->snapshot($tracks));
        self::assertSame('Signs', $this->track($after, 10)->title);
        self::assertSame('custom:' . self::RULE_ONE, $after->provenance['10.base_title']);
        self::assertSame([self::RULE_ONE => 2], $after->matchCounts);

        $before = $this->compile($recipe('before'), $this->snapshot($tracks));
        self::assertSame('Songs & Signs', $this->track($before, 10)->title);
        self::assertSame([self::RULE_ONE => 1], $before->matchCounts);
    }

    /** An After rule replaces the title Track Names wrote, and the rule above wins it. */
    public function testAnAfterRuleOverwritesTrackNamesAndTheRuleAboveWins(): void
    {
        $text = ['field' => 'stream_kind', 'operator' => 'equals', 'value' => 'text'];
        $preview = $this->compile(['version' => 2,
            'text' => ['names' => ['mode' => 'language_name']],
            'custom_rules' => [
                ['timing' => 'after'] + $this->rule(self::RULE_ONE, [$text, ['field' => 'language', 'operator' => 'equals', 'value' => 'es']], [
                    'base_title' => ['operation' => 'template', 'value' => '{language_name} Dialogue'],
                ]),
                ['timing' => 'after'] + $this->rule(self::RULE_TWO, [$text], [
                    'base_title' => ['operation' => 'set', 'value' => 'Full'],
                    'title_transforms' => [['operation' => 'append_if_missing', 'value' => '[{codec}]']],
                ]),
            ],
        ]);

        self::assertSame('Spanish Dialogue [SRT]', $this->track($preview, 8)->title);
        self::assertSame('Full [SRT]', $this->track($preview, 5)->title);
        self::assertSame('custom:' . self::RULE_ONE, $preview->provenance['8.base_title']);
        self::assertSame('custom:' . self::RULE_TWO, $preview->provenance['5.base_title']);
    }

    /** Every After rule reads the same state, so one never matches on another's edit. */
    public function testAfterRulesDoNotSeeEachOthersEdits(): void
    {
        $preview = $this->compile(['version' => 2, 'custom_rules' => [
            ['timing' => 'after'] + $this->rule(self::RULE_ONE, [['field' => 'stream_order', 'operator' => 'equals', 'value' => 5]], [
                'base_title' => ['operation' => 'set', 'value' => 'Renamed'],
            ]),
            ['timing' => 'after'] + $this->rule(self::RULE_TWO, [['field' => 'title', 'operator' => 'equals', 'value' => 'Renamed']], [
                'flags' => ['commentary' => 'on'],
            ]),
        ]]);

        self::assertSame('Renamed', $this->track($preview, 5)->title);
        self::assertSame(TrackFlagEdit::Leave, $this->track($preview, 5)->flags['commentary']);
        self::assertSame([self::RULE_ONE => 1, self::RULE_TWO => 0], $preview->matchCounts);
    }

    /** An After rule overwrites a flag a Before rule set, and never touches a removed track. */
    public function testAnAfterRuleOverwritesAFlagAndSkipsRemovedTracks(): void
    {
        $audio = ['field' => 'stream_kind', 'operator' => 'equals', 'value' => 'audio'];
        $preview = $this->compile(['version' => 2,
            'audio' => ['keep' => ['mode' => 'only', 'languages' => ['en']]],
            'custom_rules' => [
                $this->rule(self::RULE_ONE, [$audio], ['flags' => ['visual_impaired' => 'on']]),
                ['timing' => 'after'] + $this->rule(self::RULE_TWO, [$audio], ['flags' => ['visual_impaired' => 'off', 'original' => 'on']]),
            ],
        ]);

        self::assertSame(TrackFlagEdit::Off, $this->track($preview, 1)->flags['visual_impaired']);
        self::assertSame(TrackFlagEdit::On, $this->track($preview, 1)->flags['original']);
        self::assertSame('custom:' . self::RULE_TWO, $preview->provenance['1.flag.visual_impaired']);
        self::assertSame(TrackFlagEdit::On, $this->track($preview, 3)->flags['visual_impaired'], 'The removed Japanese track keeps the Before edit alone.');
        self::assertSame(TrackFlagEdit::Leave, $this->track($preview, 3)->flags['original']);
        self::assertSame([self::RULE_ONE => 4, self::RULE_TWO => 3], $preview->matchCounts);
    }

    public function testADisabledCustomRuleDoesNothing(): void
    {
        $rule = $this->rule(self::RULE_ONE, [], ['disposition' => 'remove']);
        $rule['enabled'] = false;
        $preview = $this->compile(['version' => 2, 'custom_rules' => [$rule]]);

        self::assertSame([0, 1, 2, 3, 4, 5, 6, 7, 8, 9], $this->keptOrders($preview));
        self::assertSame([], $preview->matchCounts);
    }

    // One video and one audio track always remain

    public function testAFileKeepsItsAudioWhenACustomRuleRemovesAllOfIt(): void
    {
        $preview = $this->compile(['version' => 2, 'custom_rules' => [
            $this->rule(self::RULE_ONE, [['field' => 'stream_kind', 'operator' => 'one_of', 'value' => ['audio', 'video']]], ['disposition' => 'remove']),
        ]]);

        self::assertSame([0, 1, 2, 3, 4, 5, 6, 7, 8, 9], $this->keptOrders($preview));
        self::assertSame([TrackCompilationNoteCode::MinimumKept, TrackCompilationNoteCode::MinimumKept], $this->noteCodes($preview));
        self::assertSame('Every audio track is kept, because a file keeps at least one audio track.', $preview->notes[1]->message);
    }

    /** Subtitles have no minimum. */
    public function testACustomRuleMayRemoveEverySubtitle(): void
    {
        $preview = $this->compile(['version' => 2, 'custom_rules' => [
            $this->rule(self::RULE_ONE, [['field' => 'stream_kind', 'operator' => 'equals', 'value' => 'text']], ['disposition' => 'remove']),
        ]]);

        self::assertSame([], $this->keptOrders($preview, StreamKind::Text));
        self::assertSame([], $preview->notes);
    }

    // Several presets

    /** Each setting comes whole from the first preset that does not leave it as is. */
    public function testTheFirstPresetThatSetsASettingWinsItWhole(): void
    {
        $first = ['version' => 2, 'audio' => [
            'keep' => ['mode' => 'only', 'languages' => ['en']],
            'order' => ['mode' => 'leave'],
        ]];
        $second = ['version' => 2, 'audio' => [
            'keep' => ['mode' => 'only', 'languages' => ['ja'], 'if_none_match' => 'skip_file'],
            'order' => ['mode' => 'sort', 'rules' => [['by' => 'channels', 'direction' => 'descending']]],
            'default' => ['mode' => 'position', 'position' => 1],
        ]];
        $preview = $this->compileMany([$first, $second]);

        self::assertSame([2, 1, 4], $this->keptOrders($preview, StreamKind::Audio));
        self::assertSame([2], $this->defaultOrders($preview, StreamKind::Audio));
    }

    /**
     * The first preset's Tracks to Keep comes with its own language list and its own If
     * none match. Neither the second preset's English nor its Skip the file joins them.
     */
    public function testASettingIsNeverMergedFromTwoPresets(): void
    {
        $german = ['version' => 2, 'audio' => ['keep' => ['mode' => 'only', 'languages' => ['de']]]];
        $englishOrSkip = ['version' => 2, 'audio' => ['keep' => ['mode' => 'only', 'languages' => ['en'], 'if_none_match' => 'skip_file']]];

        $preview = $this->compileMany([$german, $englishOrSkip]);

        self::assertFalse($preview->skipped);
        self::assertSame([1, 2, 3, 4], $this->keptOrders($preview, StreamKind::Audio));
        self::assertSame([TrackCompilationNoteCode::NoneMatchedKeptAll], $this->noteCodes($preview));
        self::assertSame([1, 2, 4], $this->keptOrders($this->compileMany([$englishOrSkip, $german]), StreamKind::Audio), 'In the other order the English preset wins it whole.');
    }

    /**
     * Every preset's custom rules run first, in preset order, and the first to set a property wins.
     */
    public function testCustomRulesOfEveryPresetRunInPresetOrder(): void
    {
        $first = ['version' => 2, 'custom_rules' => [
            $this->rule(self::RULE_ONE, [['field' => 'stream_order', 'operator' => 'equals', 'value' => 3]], ['language' => ['operation' => 'set', 'value' => 'fr']]),
        ]];
        $second = ['version' => 2, 'custom_rules' => [
            $this->rule(self::RULE_TWO, [['field' => 'stream_kind', 'operator' => 'equals', 'value' => 'audio']], ['language' => ['operation' => 'set', 'value' => 'de']]),
        ]];
        $preview = $this->compileMany([$first, $second]);

        self::assertSame('fr', $this->track($preview, 3)->language);
        self::assertSame('de', $this->track($preview, 1)->language);
        self::assertSame([self::RULE_ONE => 1, self::RULE_TWO => 4], $preview->matchCounts);
    }

    // The plan

    public function testThePlanListsTheKeptTracksInOutputOrder(): void
    {
        $preview = $this->compile(['version' => 2,
            'audio' => [
                'keep' => ['mode' => 'only', 'languages' => ['en'], 'remove_commentary' => true],
                'order' => ['mode' => 'sort', 'rules' => [['by' => 'channels', 'direction' => 'descending']]],
                'default' => ['mode' => 'position', 'position' => 1],
            ],
            'text' => ['keep' => ['mode' => 'none']],
        ]);
        $entry = $preview->toEntry();

        self::assertSame([0, 2, 1], array_map(static fn($spec): int => $spec->sourceStreamOrder, $entry->tracks));
        self::assertSame(TrackFlagEdit::On, $entry->tracks[1]->flags['default']);
        self::assertSame(TrackFlagEdit::Off, $entry->tracks[2]->flags['default']);
        self::assertSame([0, 1, 2], array_map(static fn(TrackCompiledStream $track): int => $track->outputOrder, $preview->keptTracks()));
    }

    // Helpers

    public function testMp4NoDefaultRecipeSkipsTheEntireFile(): void
    {
        $snapshot = $this->snapshot([
            $this->make(0, StreamKind::Video, 0, 'en', '', 'HEVC', null, ['default' => true]),
            $this->make(1, StreamKind::Audio, 0, 'en', 'Audio', 'AAC', 2, ['default' => true]),
        ], container: 'mp4');
        $preview = $this->compile(['version' => 2, 'audio' => ['default' => ['mode' => 'none']]], $snapshot);
        self::assertTrue($preview->skipped);
        self::assertSame(NameMark::fromStars('An MP4 cannot hold this edit, because it needs a *Default* audio track. Turn on *Convert Unsupported Videos to MKV* to edit it.'), $preview->skipReason);
        self::assertNull($preview->keptTracks()[1]->flags['default']->value());
    }

    public function testMp4RemovingTheOnlyDefaultAlsoSkips(): void
    {
        $snapshot = $this->snapshot([
            $this->make(0, StreamKind::Audio, 0, 'en', 'English', 'AAC', 2, ['default' => true]),
            $this->make(1, StreamKind::Audio, 1, 'ja', 'Japanese', 'AAC', 2, ['default' => false]),
        ], container: 'm4v');
        $preview = $this->compile(['version' => 2, 'audio' => ['keep' => ['mode' => 'only', 'languages' => ['ja']]]], $snapshot);
        self::assertTrue($preview->skipped);
    }

    public function testMp4SwitchingTheDefaultToAnAlternateIsAccepted(): void
    {
        $snapshot = $this->snapshot([
            $this->make(0, StreamKind::Audio, 0, 'en', 'English', 'AAC', 2, ['default' => true]),
            $this->make(1, StreamKind::Audio, 1, 'ja', 'Japanese', 'AAC', 2, ['default' => false]),
        ], container: 'mp4');
        $preview = $this->compile(['version' => 2, 'audio' => ['default' => ['mode' => 'language', 'language' => 'ja']]], $snapshot);
        self::assertFalse($preview->skipped);
        self::assertFalse($preview->keptTracks()[0]->projectedFlag('default'));
        self::assertTrue($preview->keptTracks()[1]->projectedFlag('default'));
    }

    /** @return list<TrackSnapshot> one audio track and subtitles with the given tags and titles */
    private function subtitles(string ...$tagged): array
    {
        $tracks = [
            $this->make(0, StreamKind::Video, 0, 'en', '', 'HEVC', null, ['default' => true], height: 1080),
            $this->make(1, StreamKind::Audio, 0, 'ja', '', 'AAC', 2, ['default' => true], 128000),
        ];
        foreach (array_values($tagged) as $position => $track) {
            [$tag, $title] = explode('|', $track);
            $tracks[] = $this->make($position + 2, StreamKind::Text, $position, $tag, $title, 'UTF-8');
        }

        return $tracks;
    }

    /** @return iterable<string, array{list<string>, list<int>}> */
    public static function extraSubtitles(): iterable
    {
        yield 'Portuguese of Brazil and of Portugal' => [['pt-BR|', 'pt-PT|', 'pt-BR|'], [2, 3]];
        yield 'Traditional and Simplified Chinese' => [['zh-Hant|', 'zh-Hans|', 'zh-hans|'], [2, 3]];
        yield 'Mandarin, Cantonese, and Chinese' => [['cmn|', 'yue|', 'zh|'], [2, 3, 4]];
        yield 'one language by two codes' => [['jpn|', 'ja|', 'Japanese|'], [2]];
        yield 'a language and its region' => [['en|', 'en-US|', 'eng|'], [2, 3]];
        yield 'signs and songs apart' => [['en|Signs', 'en|Songs', 'en|Sign'], [2, 3]];
        yield 'signs, songs, both, and forced' => [['en|Signs', 'en|Songs [Group]', 'en|Signs & Songs', 'en|S&S', 'en|Forced'], [2, 3, 4]];
        yield 'signs of a full track' => [['en|Dialogue & Signs', 'en|Full'], [2]];
        yield 'signs of two regions' => [['pt-BR|Signs', 'pt-PT|Signs'], [2, 3]];
    }

    /**
     * @param list<string> $tagged
     * @param list<int> $kept
     */
    #[DataProvider('extraSubtitles')]
    public function testExtraSubtitlesAreOfOneWholeLanguageTagAndOneKind(array $tagged, array $kept): void
    {
        $preview = $this->compile(
            ['version' => 2, 'text' => ['keep' => ['mode' => 'except', 'languages' => [], 'one_per_language' => true]]],
            $this->snapshot($this->subtitles(...$tagged)),
        );

        self::assertSame($kept, $this->keptOrders($preview, StreamKind::Text));
    }

    /** The lists read the language alone, so `pt` keeps every Portuguese track. */
    public function testALanguageListStillNamesEveryRegion(): void
    {
        $preview = $this->compile(
            ['version' => 2, 'text' => ['keep' => ['mode' => 'only', 'languages' => ['pt']]]],
            $this->snapshot($this->subtitles('pt-BR|', 'pt-PT|', 'en|')),
        );

        self::assertSame([2, 3], $this->keptOrders($preview, StreamKind::Text));
    }

    public function testAnEmptyListOfOnlyTheseLanguagesKeepsEveryTrackWithANote(): void
    {
        $preview = $this->compile(['version' => 2, 'audio' => ['keep' => [
            'mode' => 'only', 'languages' => [], 'remove_commentary' => true, 'one_per_language' => true, 'if_none_match' => 'skip_file',
        ]], 'text' => ['keep' => ['mode' => 'only', 'languages' => [], 'remove_sdh' => true, 'if_none_match' => 'remove']]]);

        self::assertFalse($preview->skipped);
        self::assertSame([1, 2, 3, 4], $this->keptOrders($preview, StreamKind::Audio));
        self::assertSame([5, 6, 7, 8, 9], $this->keptOrders($preview, StreamKind::Text));
        self::assertSame([TrackCompilationNoteCode::KeepListEmpty, TrackCompilationNoteCode::KeepListEmpty], $this->noteCodes($preview));
        self::assertSame(NameMark::fromStars('*Tracks to Keep* lists no language, so every audio track is kept.'), $preview->notes[0]->message);
    }

    public function testAnEmptyListWithKeepForcedKeepsTheForcedSubtitlesAlone(): void
    {
        $preview = $this->compile(['version' => 2, 'text' => ['keep' => ['mode' => 'only', 'languages' => [], 'keep_forced' => true, 'if_none_match' => 'remove']]]);

        self::assertSame([7, 9], $this->keptOrders($preview, StreamKind::Text));
        self::assertSame([], $this->noteCodes($preview));
    }

    /** @return iterable<string, array{array{field: string, operator: string, value: mixed}}> */
    public static function rulesOnAnUnknownOriginal(): iterable
    {
        yield 'is not the original' => [['field' => 'language', 'operator' => 'not_equals_field', 'value' => 'file_original_language']];
        yield 'the file is not Japanese' => [['field' => 'file_original_language', 'operator' => 'not_equals', 'value' => 'ja']];
        yield 'the file is none of these' => [['field' => 'file_original_language', 'operator' => 'not_one_of', 'value' => ['ja', 'ko']]];
        yield 'the file has no such text' => [['field' => 'file_original_language', 'operator' => 'not_contains', 'value' => 'ja']];
    }

    /** @param array{field: string, operator: string, value: mixed} $condition */
    #[DataProvider('rulesOnAnUnknownOriginal')]
    public function testARuleOnAnotherOriginalLeavesTheTracksOfATitleWithNone(array $condition): void
    {
        $recipe = ['version' => 2, 'custom_rules' => [$this->rule(self::RULE_ONE, [
            ['field' => 'stream_kind', 'operator' => 'equals', 'value' => 'text'],
            $condition,
        ], ['disposition' => 'remove'])]];

        $unknown = $this->compile($recipe);
        self::assertSame([5, 6, 7, 8, 9], $this->keptOrders($unknown, StreamKind::Text));
        self::assertContains(TrackCompilationWarning::RuleValueUnreadable, $unknown->warnings);

        $english = $this->compile($recipe, $this->snapshot($this->tracks(), 'English'));
        self::assertNotSame([5, 6, 7, 8, 9], $this->keptOrders($english, StreamKind::Text));
        self::assertNotContains(TrackCompilationWarning::RuleValueUnreadable, $english->warnings);
    }

    /**
     * What each kind of edit does to tracks tagged pt, pt-BR and pt-PT when the rule names pt-BR.
     *
     * @param array<string, mixed> $edits
     * @param list<int> $touched the stream orders the rule changes
     */
    #[DataProvider('regionalRules')]
    public function testARuleWithARegionLeavesATrackWithoutOne(string $operator, array $edits, array $touched, bool $warns): void
    {
        $tracks = [
            $this->make(0, StreamKind::Video, 0, 'en', '', 'HEVC'),
            $this->make(1, StreamKind::Audio, 0, 'en', '', 'AAC', 2),
            $this->make(2, StreamKind::Text, 0, 'pt', '', 'UTF-8', rawLanguage: 'pt'),
            $this->make(3, StreamKind::Text, 1, 'pt', '', 'UTF-8', rawLanguage: 'pt-BR'),
            $this->make(4, StreamKind::Text, 2, 'pt', '', 'UTF-8', rawLanguage: 'pt-PT'),
        ];
        $preview = $this->compile(['version' => 2, 'custom_rules' => [$this->rule(self::RULE_ONE, [
            ['field' => 'stream_kind', 'operator' => 'equals', 'value' => 'text'],
            ['field' => 'language', 'operator' => $operator, 'value' => 'pt-BR'],
        ], $edits)]], $this->snapshot($tracks));

        $changed = [];
        foreach ([2, 3, 4] as $order) {
            $track = $this->track($preview, $order);
            if ($track->provenance !== []) {
                $changed[] = $order;
            }
        }
        self::assertSame($touched, $changed);
        self::assertSame($warns, in_array(TrackCompilationWarning::RuleValueUnreadable, $preview->warnings, true));
    }

    /** @return iterable<string, array{string, array<string, mixed>, list<int>, bool}> */
    public static function regionalRules(): iterable
    {
        $kinds = [
            'remove'  => ['disposition' => 'remove'],
            'keep'    => ['disposition' => 'keep'],
            'default' => ['flags' => ['default' => 'on']],
            'title'   => ['base_title' => ['operation' => 'set', 'value' => 'Named']],
        ];
        foreach ($kinds as $kind => $edits) {
            yield $kind . ' is' => ['equals', $edits, [3], false];
            yield $kind . ' is not' => ['not_equals', $edits, [4], true];
        }
    }

    /** Leaving such a track to Tracks to Keep would remove it. */
    public function testARuleThatKeepsTracksOfAnotherOriginalKeepsThemInATitleWithNone(): void
    {
        $preview = $this->compile([
            'version' => 2,
            'audio' => ['keep' => ['mode' => 'only', 'languages' => ['en']]],
            'custom_rules' => [$this->rule(self::RULE_ONE, [
                ['field' => 'stream_kind', 'operator' => 'equals', 'value' => 'audio'],
                ['field' => 'language', 'operator' => 'not_equals_field', 'value' => 'file_original_language'],
            ], ['disposition' => 'keep'])],
        ]);

        self::assertSame([1, 2, 3, 4], $this->keptOrders($preview, StreamKind::Audio));
    }

    /** A group that turns its conditions around asks the same question. */
    public function testANegatedRuleOnTheOriginalLeavesTheTracksOfATitleWithNone(): void
    {
        $rule = $this->rule(self::RULE_ONE, [], ['disposition' => 'remove']);
        $rule['match'] = ['kind' => 'group', 'combinator' => 'all', 'negated' => true, 'children' => [
            ['kind' => 'condition', 'field' => 'language', 'operator' => 'equals_field', 'value' => 'file_original_language'],
        ]];

        $preview = $this->compile(['version' => 2, 'custom_rules' => [$rule]]);

        self::assertCount(10, $preview->keptTracks());
        self::assertContains(TrackCompilationWarning::RuleValueUnreadable, $preview->warnings);
    }

    public function testARuleForATitleWithNoOriginalStillMatchesIt(): void
    {
        $recipe = ['version' => 2, 'custom_rules' => [$this->rule(self::RULE_ONE, [
            ['field' => 'stream_kind', 'operator' => 'equals', 'value' => 'text'],
            ['field' => 'file_original_language', 'operator' => 'is_blank', 'value' => null],
        ], ['disposition' => 'remove'])]];

        self::assertSame([], $this->keptOrders($this->compile($recipe), StreamKind::Text));
        self::assertSame([5, 6, 7, 8, 9], $this->keptOrders($this->compile($recipe, $this->snapshot($this->tracks(), 'English')), StreamKind::Text));
    }

    /** @return list<TrackSnapshot> an audio description and a commentary, named only in their titles, and the same of subtitles */
    private function rolesByTitle(): array
    {
        return [
            $this->make(0, StreamKind::Video, 0, 'en', '', 'HEVC', null, ['default' => true], height: 1080),
            $this->make(1, StreamKind::Audio, 0, 'en', 'Main', 'AAC', 2, ['default' => true], 128000),
            $this->make(2, StreamKind::Audio, 1, 'en', 'Director Commentary', 'AAC', 2, [], 128000),
            $this->make(3, StreamKind::Audio, 2, 'en', 'Audio Description', 'AAC', 2, [], 128000),
            $this->make(4, StreamKind::Text, 0, 'en', 'Full', 'UTF-8'),
            $this->make(5, StreamKind::Text, 1, 'en', 'English [CC]', 'UTF-8'),
            $this->make(6, StreamKind::Text, 2, 'en', 'Commentary', 'UTF-8'),
            $this->make(7, StreamKind::Text, 3, 'en', 'Signs', 'UTF-8'),
        ];
    }

    /** @return array<int, list<string>> the flags the recipe turns on, by stream */
    private function flagsTurnedOn(TrackCompilationPreview $preview): array
    {
        $on = [];
        foreach ($preview->keptTracks() as $track) {
            $flags = array_keys(array_filter($track->flags, static fn(TrackFlagEdit $edit): bool => $edit === TrackFlagEdit::On));
            if ($flags !== []) {
                $on[$track->source->streamOrder] = $flags;
            }
        }

        return $on;
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function namesThatTakeTheTitle(): iterable
    {
        yield 'language name' => [['mode' => 'language_name']];
        yield 'template' => [['mode' => 'template', 'template' => 'Track {position}']];
        yield 'clear' => [['mode' => 'clear']];
    }

    /** @param array<string, mixed> $names */
    #[DataProvider('namesThatTakeTheTitle')]
    public function testTrackNamesSetsTheFlagOfARoleTheTitleAloneGave(array $names): void
    {
        $preview = $this->compile(['version' => 2, 'audio' => ['names' => $names], 'text' => ['names' => $names]], $this->snapshot($this->rolesByTitle()));

        self::assertSame(
            [2 => ['commentary'], 3 => ['visual_impaired'], 5 => ['hearing_impaired'], 6 => ['commentary']],
            $this->flagsTurnedOn($preview),
        );
        self::assertSame('audio.names', $preview->provenance['2.flag.commentary']);
    }

    public function testANameThatKeepsTheWordSetsNoFlag(): void
    {
        $preview = $this->compile([
            'version' => 2,
            'audio' => ['names' => ['mode' => 'template', 'template' => '{language_name}', 'exceptions' => [['role' => 'commentary', 'template' => 'Commentary']]]],
            'text' => ['names' => ['mode' => 'template', 'template' => '{source_title}']],
        ], $this->snapshot($this->rolesByTitle()));

        self::assertSame([3 => ['visual_impaired']], $this->flagsTurnedOn($preview));
    }

    /** A rule or SDH Flag that decides the flag keeps its say. */
    public function testAFlagASettingOrARuleDecidedStays(): void
    {
        $preview = $this->compile([
            'version' => 2,
            'audio' => ['names' => ['mode' => 'clear']],
            'text' => ['names' => ['mode' => 'clear'], 'sdh' => ['mode' => 'clear']],
            'custom_rules' => [$this->rule(self::RULE_ONE, [['field' => 'title', 'operator' => 'contains', 'value' => 'commentary']], ['flags' => ['commentary' => 'off']])],
        ], $this->snapshot($this->rolesByTitle()));

        self::assertSame([3 => ['visual_impaired']], $this->flagsTurnedOn($preview));
    }

    /** @return iterable<string, array{array{field: string, operator: string, value?: mixed}}> */
    public static function removalsByFlag(): iterable
    {
        yield 'the flag' => [['field' => 'commentary', 'operator' => 'is_true']];
        yield 'the service kind' => [['field' => 'service_kind', 'operator' => 'contains', 'value' => 'C']];
    }

    /**
     * The next run would remove the track for the flag this one set.
     *
     * @param array{field: string, operator: string, value?: mixed} $condition
     */
    #[DataProvider('removalsByFlag')]
    public function testTrackNamesSetsNoFlagARuleRemovesTracksBy(array $condition): void
    {
        $rule = $this->rule(self::RULE_ONE, [$condition], ['disposition' => 'remove']);
        $names = ['version' => 2, 'audio' => ['names' => ['mode' => 'language_name']]];
        $file = $this->snapshot($this->rolesByTitle());

        self::assertArrayNotHasKey(2, $this->flagsTurnedOn($this->compile($names + ['custom_rules' => [$rule]], $file)));
        self::assertSame(['commentary'], $this->flagsTurnedOn($this->compile($names + ['custom_rules' => [['enabled' => false] + $rule]], $file))[2] ?? null);
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function namesThatReadFlags(): iterable
    {
        yield 'properties' => [['text' => ['names' => ['mode' => 'template', 'template' => 'Dialogue {properties}']]]];
        yield 'an audio description exception' => [['audio' => ['names' => ['mode' => 'template', 'template' => '{language_name}', 'exceptions' => [
            ['role' => 'visual_impaired', 'template' => '{language_name} Described Audio'],
        ]]]]];
        yield 'an exception that loses another role' => [['audio' => ['names' => ['mode' => 'template', 'template' => 'Commentary', 'exceptions' => [
            ['role' => 'visual_impaired', 'template' => 'Second'],
        ]]]]];
    }

    /** @param array<string, mixed> $settings */
    #[DataProvider('namesThatReadFlags')]
    public function testASecondRunChangesNothing(array $settings): void
    {
        $recipe = ['version' => 2] + $settings;
        $tracks = $this->rolesByTitle();
        $tracks[] = $this->make(8, StreamKind::Audio, 3, 'en', 'Commentary with Audio Description', 'AAC', 2, [], 128000);
        $first = $this->compile($recipe, $this->snapshot($tracks));

        $written = [];
        foreach ($first->keptTracks() as $position => $track) {
            $flags = [];
            foreach (array_keys($track->source->flags) as $flag) {
                $flags[$flag] = $track->projectedFlag($flag) ?? false;
            }
            $written[] = $this->make($position, $track->source->streamKind, $track->outputKindOrder, $track->language, $track->title, $track->source->format, $track->source->channels, $flags);
        }
        $second = $this->compile($recipe, $this->snapshot($written));

        $titles = static fn(TrackCompilationPreview $preview): array => array_map(static fn(TrackCompiledStream $track): string => $track->title, $preview->keptTracks());
        self::assertSame($titles($first), $titles($second));
        self::assertSame([], $this->flagsTurnedOn($second));
    }

    /** The properties token names the flag it sets. */
    public function testATemplateWithPropertiesNamesTheFlagItSets(): void
    {
        $preview = $this->compile(
            ['version' => 2, 'text' => ['names' => ['mode' => 'template', 'template' => 'Dialogue {properties}']]],
            $this->snapshot($this->rolesByTitle()),
        );

        $titles = [];
        foreach ($preview->keptTracks() as $track) {
            $titles[$track->source->streamOrder] = $track->title;
        }
        self::assertSame('Dialogue SDH', $titles[5]);
        self::assertSame('Dialogue', $titles[4]);
    }

    /** @param array<string, mixed> $recipe */
    private function compile(array $recipe, ?TrackFileSnapshot $snapshot = null): TrackCompilationPreview
    {
        return $this->compileMany([$recipe], $snapshot);
    }

    /** @param list<array<string, mixed>> $recipes */
    private function compileMany(array $recipes, ?TrackFileSnapshot $snapshot = null): TrackCompilationPreview
    {
        $languageUtils = new LanguageUtils();
        $normalizer = new TrackLanguageNormalizer($languageUtils);
        $parser = new TrackRecipeV2Parser($normalizer, new TrackCustomRuleParser());
        $parsed = [];
        foreach ($recipes as $raw) {
            $result = $parser->parse($raw);
            self::assertTrue($result->isSuccess(), $result->getMessage());
            $parsed[] = $result->getValue();
        }
        $compiler = new TrackRecipeV2Compiler(
            $normalizer,
            new TrackRoleDetector(),
            new TrackConditionEvaluator(new TrackLanguageNormalizer(new LanguageUtils())),
            new TrackKeepSelector(),
            new TrackSortRuleSorter(),
            new TrackSafetyValidator(),
            new TrackTitleTransformer(),
        );

        return $compiler->compile($snapshot ?? $this->snapshot($this->tracks()), $parsed, $languageUtils->getIso2ToNameMap());
    }

    /**
     * @param list<array{field: string, operator: string, value?: mixed}> $conditions
     * @param array<string, mixed> $edits
     * @return array<string, mixed>
     */
    private function rule(string $id, array $conditions, array $edits): array
    {
        return [
            'id' => $id,
            'enabled' => true,
            'match' => [
                'kind' => 'group',
                'combinator' => 'all',
                'negated' => false,
                'children' => array_map(static fn(array $condition): array => ['kind' => 'condition'] + $condition, $conditions),
            ],
            'edits' => $edits + ['disposition' => 'leave'],
        ];
    }

    /** @return list<TrackSnapshot> */
    private function tracks(): array
    {
        return [
            $this->make(0, StreamKind::Video, 0, 'en', '', 'HEVC', null, ['default' => true], height: 1080),
            $this->make(1, StreamKind::Audio, 0, 'en', 'English Stereo', 'AAC', 2, ['default' => true], 128000),
            $this->make(2, StreamKind::Audio, 1, 'en', 'English 5.1', 'E-AC-3', 6, [], 640000, 'Dolby Digital Plus'),
            $this->make(3, StreamKind::Audio, 2, 'jpn', 'Japanese', 'AAC', 2, [], null),
            $this->make(4, StreamKind::Audio, 3, 'en', 'Commentary with the director', 'AAC', 2, [], 96000),
            $this->make(5, StreamKind::Text, 0, 'en', 'English', 'UTF-8'),
            $this->make(6, StreamKind::Text, 1, 'en', 'English SDH', 'UTF-8'),
            $this->make(7, StreamKind::Text, 2, 'ja', 'Signs & Songs', 'ASS', null, ['forced' => true]),
            $this->make(8, StreamKind::Text, 3, 'es', 'Español', 'UTF-8'),
            $this->make(9, StreamKind::Text, 4, 'und', 'PGS', 'PGS'),
        ];
    }

    /** @param array<string, bool> $flags */
    private function make(
        int $order,
        StreamKind $kind,
        int $kindOrder,
        string $language,
        string $title,
        string $format,
        ?int $channels = null,
        array $flags = [],
        ?int $bitRate = null,
        ?string $commercial = null,
        ?int $height = null,
        ?string $rawLanguage = null,
    ): TrackSnapshot {
        $states = [];
        foreach (['default', 'forced', 'enabled', 'hearing_impaired', 'visual_impaired', 'commentary', 'original'] as $name) {
            $states[$name] = TrackFlagState::fromNullable($flags[$name] ?? ($name === 'enabled'));
        }

        return TrackSnapshotFactory::create(
            'uid-' . $order,
            $kind,
            $order,
            $kindOrder,
            $language,
            $rawLanguage ?? $language,
            $title,
            $format,
            $channels,
            '',
            '',
            $states,
            formatCommercial: $commercial,
            bitRate: $bitRate,
            height: $height,
        );
    }

    /** @param list<TrackSnapshot> $tracks */
    private function snapshot(array $tracks, ?string $originalLanguage = null, string $container = 'mkv'): TrackFileSnapshot
    {
        $normalizer = new TrackLanguageNormalizer(new LanguageUtils());

        return TrackFileSnapshotFactory::create(7, 'D:/media/Show S01E01.' . $container, $container, $normalizer->normalize($originalLanguage) ?? 'und', $tracks, []);
    }

    /** @return list<int> */
    private function keptOrders(TrackCompilationPreview $preview, ?StreamKind $kind = null): array
    {
        $orders = [];
        foreach ($preview->keptTracks() as $track) {
            if ($kind === null || $track->source->streamKind === $kind) {
                $orders[] = $track->source->streamOrder;
            }
        }

        return $orders;
    }

    /** @return list<int> */
    private function allOrders(TrackCompilationPreview $preview, StreamKind $kind): array
    {
        $orders = [];
        foreach ($preview->tracks as $track) {
            if ($track->source->streamKind === $kind) {
                $orders[] = $track->source->streamOrder;
            }
        }

        return $orders;
    }

    /** @return list<int> */
    private function defaultOrders(TrackCompilationPreview $preview, StreamKind $kind): array
    {
        $orders = [];
        foreach ($preview->keptTracks() as $track) {
            if ($track->source->streamKind === $kind && $track->projectedFlag('default') === true) {
                $orders[] = $track->source->streamOrder;
            }
        }

        return $orders;
    }

    private function track(TrackCompilationPreview $preview, int $streamOrder): TrackCompiledStream
    {
        foreach ($preview->tracks as $track) {
            if ($track->source->streamOrder === $streamOrder) {
                return $track;
            }
        }
        self::fail('No track ' . $streamOrder);
    }

    /** @return list<TrackCompilationNoteCode> */
    private function noteCodes(TrackCompilationPreview $preview): array
    {
        return array_map(static fn($note): TrackCompilationNoteCode => $note->code, $preview->notes);
    }
}
