<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Services\TrackEditor;

use App\Core\Utils\LanguageUtils;
use App\Core\Utils\NameMark;
use App\Tasks\TrackEdit\Compiler\TrackCompilationPreview;
use App\Tasks\TrackEdit\Compiler\TrackConditionEvaluator;
use App\Tasks\TrackEdit\Compiler\TrackKeepSelector;
use App\Tasks\TrackEdit\Compiler\TrackRecipeV2Compiler;
use App\Tasks\TrackEdit\Compiler\TrackSafetyValidator;
use App\Tasks\TrackEdit\Compiler\TrackSortRuleSorter;
use App\Tasks\TrackEdit\Compiler\TrackTitleTransformer;
use App\Tasks\TrackEdit\Recipe\V2\TrackCustomRuleParser;
use App\Tasks\TrackEdit\Recipe\V2\TrackRecipeV2;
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
use App\Web\Presenters\BadgeTone;
use App\Web\Services\TrackEditor\TrackPresetResultPresenter;
use PHPUnit\Framework\TestCase;

/**
 * The result panel's rows, compiled through the real parser and compiler on a file with an
 * English 5.1 and an English stereo track.
 *
 * The file: video 0 untitled HEVC 1080p; audio 1 English stereo default, 2 English 5.1,
 * 3 Japanese, 4 an English commentary named only in its title; subtitles 5 English,
 * 6 English SDH, 7 Japanese forced, 8 with no language.
 *
 * @phpstan-import-type ResultView from TrackPresetResultPresenter
 * @phpstan-import-type ResultTrack from TrackPresetResultPresenter
 */
final class TrackPresetResultPresenterTest extends TestCase
{
    public function testABlankRecipeIsMarkedBlankAndChangesNothing(): void
    {
        $view = $this->present(['version' => 2]);

        self::assertTrue($view['blank']);
        self::assertSame(0, $view['changed']);
        self::assertSame(9, $view['total']);
        self::assertSame([], $view['foot']);
        self::assertSame(['Unchanged', 'Unchanged', 'Unchanged'], array_column($view['groups'], 'summary'));
        self::assertSame(['1 track', '4 tracks', '4 tracks'], array_column($view['groups'], 'count'));
        foreach ($view['groups'] as $group) {
            self::assertSame($group['before'], $group['after']);
        }
    }

    public function testKeptTracksNameTheSettingsThatChangedThem(): void
    {
        $view = $this->present([
            'version' => 2,
            'audio' => [
                'keep' => ['mode' => 'only', 'languages' => ['en'], 'remove_commentary' => true],
                'order' => ['mode' => 'sort', 'rules' => [['by' => 'channels', 'direction' => 'descending']]],
                'default' => ['mode' => 'position', 'position' => 1],
            ],
        ]);
        $audio = $this->group($view, 'audio');

        self::assertFalse($view['blank']);
        self::assertSame('2 kept, 2 removed', $audio['summary']);
        self::assertSame(['A1', 'A2', '–', '–'], array_column($audio['after'], 'position'));
        self::assertSame(['English 5.1', 'English Stereo', 'Japanese', 'Commentary with the director'], array_column($audio['after'], 'name'));
        self::assertSame([
            'Changed by Order and Default Track.',
            'Changed by Order and Default Track.',
            'Removed by Tracks to Keep.',
            'Removed by Also Remove All Commentary Tracks.',
        ], array_column($audio['after'], 'tip'));
        self::assertSame([true, true, true, true], array_column($audio['after'], 'changed'));
        self::assertSame([false, false, true, true], array_column($audio['after'], 'removed'));
        self::assertSame([['label' => 'Default', 'tone' => BadgeTone::Accent]], $audio['after'][0]['badges']);
        self::assertSame([['label' => 'Removed', 'tone' => BadgeTone::Danger]], $audio['after'][3]['badges']);
        self::assertSame(4, $view['changed']);
        self::assertSame(['Changes 4 of 9 tracks. Hover or focus a track to see which settings changed it.'], $view['foot']);
    }

    /** The After rows are the launched plan: the same tracks, in the same order, with the same default. */
    public function testTheAfterRowsFollowThePlanTheLaunchWrites(): void
    {
        $recipe = [
            'version' => 2,
            'audio' => [
                'order' => ['mode' => 'sort', 'rules' => [['by' => 'language', 'values' => ['ja']], ['by' => 'channels', 'direction' => 'descending']]],
                'default' => ['mode' => 'position', 'position' => 1],
            ],
            'text' => ['keep' => ['mode' => 'except', 'languages' => ['ja'], 'remove_sdh' => true]],
        ];
        [$snapshot, $preview, $parsed] = $this->compile($recipe);
        $view = $this->presenter()->present($snapshot, $preview, $parsed);
        $titles = [];
        foreach ($snapshot->tracks as $track) {
            $titles[$track->streamOrder] = $track->title === '' ? 'HEVC 1080p' : $track->title;
        }

        $kept = [];
        $defaults = [];
        foreach ($preview->toEntry()->tracks as $spec) {
            $kept[] = $titles[$spec->sourceStreamOrder];
            if ($spec->flags['default'] === TrackFlagEdit::On) {
                $defaults[] = $titles[$spec->sourceStreamOrder];
            }
        }
        $rows = [];
        $rowDefaults = [];
        foreach ($view['groups'] as $group) {
            foreach ($group['after'] as $row) {
                if (!$row['removed']) {
                    $rows[] = $row['name'];
                }
                if (in_array(['label' => 'Default', 'tone' => BadgeTone::Accent], $row['badges'], true) && $row['changed']) {
                    $rowDefaults[] = $row['name'];
                }
            }
        }

        self::assertSame($kept, $rows);
        self::assertSame($defaults, $rowDefaults);
        self::assertSame(['Japanese', 'English 5.1', 'English Stereo', 'Commentary with the director'], array_slice($rows, 1, 4));
    }

    /** The Track Names example renders with the first track of each type after the preset. */
    public function testTheExampleIsTheFirstTrackOfEachTypeAfterThePreset(): void
    {
        $view = $this->present([
            'version' => 2,
            'audio' => ['order' => ['mode' => 'sort', 'rules' => [['by' => 'language', 'values' => ['ja']]]]],
            'text' => ['keep' => ['mode' => 'only', 'languages' => ['ja']]],
        ]);

        self::assertSame(['video', 'audio', 'text'], array_keys($view['example']));
        self::assertSame('Japanese', $view['example']['audio']['source_title']);
        self::assertSame('Japanese', $view['example']['audio']['language_name'], 'A three-letter tag reads as its name.');
        self::assertSame('1', $view['example']['audio']['position']);
        self::assertSame('Signs & Songs', $view['example']['text']['source_title']);
        self::assertSame('HEVC', $view['example']['video']['codec']);
    }

    public function testSkipTheFileShowsTheSourceTracksUnchanged(): void
    {
        $view = $this->present(['version' => 2, 'audio' => ['keep' => ['mode' => 'only', 'languages' => ['ko'], 'if_none_match' => 'skip_file']]]);

        self::assertTrue($view['skipped']);
        self::assertContains(NameMark::fromStars('No audio track matches *Tracks to Keep*, so the file is skipped.'), array_column($view['issues'], 'message'));
        self::assertSame(['Nothing in this file changes, and the run lists it as skipped.'], $view['foot']);
        self::assertSame(0, $view['changed']);
        self::assertSame(['A1', 'A2', 'A3', 'A4'], array_column($this->group($view, 'audio')['after'], 'position'));
    }

    public function testAFileThePresetSkipsShowsTheHandEditsApplyWritesAndSaysTheyChangeIt(): void
    {
        $view = $this->presentWithHandEdits(
            ['version' => 2, 'audio' => ['keep' => ['mode' => 'only', 'languages' => ['ko'], 'if_none_match' => 'skip_file']]],
            [5 => ['keep' => false], 6 => ['title' => 'By Hand']],
        );
        $text = $this->bySourceOrder($this->group($view, 'text')['after']);

        self::assertSame(['–', 'S1', 'S2', 'S3'], [$text[5]['position'], $text[6]['position'], $text[7]['position'], $text[8]['position']]);
        self::assertSame('By Hand', $text[6]['name']);
        self::assertSame(2, $view['changed']);
        self::assertSame(['Changes 2 of 9 tracks. Hover or focus a track to see which settings changed it.'], $view['foot']);
    }

    /**
     * A language cleared by hand keeps the track's own, so a track with no language, which
     * Edit Tracks holds as an empty language and the file states as und, shows unchanged.
     */
    public function testALanguageClearedByHandOnATrackWithNoLanguageShowsTheTrackUnchanged(): void
    {
        $tracks = $this->tracks();
        $tracks[1] = $this->make(1, StreamKind::Audio, 0, 'und', 'English Stereo', 'AAC', 2, ['default' => true], rawLanguage: '');
        [$snapshot, $preview, $parsed] = $this->compile(['version' => 2, 'audio' => ['missing_language' => ['mode' => 'language', 'language' => 'en']]], $this->snapshot(array_values($tracks)));
        $view = $this->presenter()->present($snapshot, $preview, $parsed, (new LanguageUtils())->getIso2ToNameMap(), [1 => ['language' => '']]);
        $row = $this->bySourceOrder($this->group($view, 'audio')['after'])[1];

        self::assertSame(['und', false, ''], [$row['language'], $row['changed'], $row['tip']]);
    }

    public function testKeepAllTracksNotesItAndNamesSkipTheFile(): void
    {
        $view = $this->present(['version' => 2, 'audio' => ['keep' => ['mode' => 'only', 'languages' => ['ko']], 'names' => ['mode' => 'language_name']]]);

        self::assertContains(NameMark::fromStars('No audio track matches *Tracks to Keep*, so every audio track is kept. The other settings still apply.'), array_column($view['issues'], 'message'));
        self::assertSame('All kept', $this->group($view, 'audio')['summary']);
        self::assertSame(NameMark::fromStars('With *Skip the File*, this file would be left as it is and listed as skipped.'), $view['foot'][1]);
    }

    public function testAnUnknownOriginalLanguageIsAnAdvisoryIssue(): void
    {
        $view = $this->present(['version' => 2, 'audio' => ['default' => ['mode' => 'original_language']]]);

        self::assertContains(NameMark::fromStars('The title has no original language on record, so *Original Language* matches no track in this file.'), array_column($view['issues'], 'message'));
        self::assertSame(['This preset changes nothing in this file.'], $view['foot']);
    }

    public function testAMissingLanguageAndAnUntitledTrackReadAsTheyWillBeWritten(): void
    {
        $view = $this->present(['version' => 2, 'text' => ['missing_language' => ['mode' => 'language', 'language' => 'fr']]]);
        $text = $this->group($view, 'text');
        $video = $this->group($view, 'video');

        self::assertSame('fr', $text['after'][3]['language']);
        self::assertSame('und', $text['before'][3]['language']);
        self::assertSame('Changed by Missing Languages.', $text['after'][3]['tip']);
        self::assertSame(['HEVC 1080p', false], [$video['after'][0]['name'], $video['after'][0]['titled']]);
        self::assertSame('ja', $this->group($view, 'audio')['before'][2]['language'], 'A three-letter tag reads as its two-letter code.');
    }

    /** A track whose language states a region or a script keeps it, as Edit Tracks shows it, so pt-BR does not read as pt. */
    public function testARegionalTagKeepsItsRegionAndScript(): void
    {
        $view = $this->present(['version' => 2, 'text' => ['missing_language' => ['mode' => 'language', 'language' => 'fr']]], $this->snapshot([
            $this->make(0, StreamKind::Video, 0, '', '', 'HEVC', height: 1080),
            // A snapshot holds the language alone and the whole tag the file states, as MediaInfo reads them.
            $this->make(1, StreamKind::Text, 0, 'pt', 'Portuguese', 'UTF-8', rawLanguage: 'pt-BR'),
            $this->make(2, StreamKind::Text, 1, 'es', 'Spanish', 'UTF-8', rawLanguage: 'es-419'),
            $this->make(3, StreamKind::Text, 2, 'zh', 'Chinese', 'UTF-8', rawLanguage: 'zh-hant'),
            $this->make(4, StreamKind::Text, 3, 'ja', 'Japanese', 'UTF-8', rawLanguage: 'jpn'),
        ]));
        $text = $this->group($view, 'text');

        self::assertSame(['pt-BR', 'es-419', 'zh-Hant', 'ja'], array_column($text['before'], 'language'));
        self::assertSame(['pt-BR', 'es-419', 'zh-Hant', 'ja'], array_column($text['after'], 'language'));
    }

    public function testRolesAndFlagsAreBadges(): void
    {
        $text = $this->group($this->present(['version' => 2]), 'text');

        self::assertSame([['label' => 'SDH', 'tone' => BadgeTone::Neutral]], $text['before'][1]['badges']);
        self::assertSame([['label' => 'Forced', 'tone' => BadgeTone::Warning]], $text['before'][2]['badges']);
        self::assertSame(
            [['label' => 'Commentary', 'tone' => BadgeTone::Neutral]],
            $this->group($this->present(['version' => 2]), 'audio')['before'][3]['badges'],
        );
    }

    public function testACustomRuleIsNamedByItsCardLabel(): void
    {
        $view = $this->present(['version' => 2, 'custom_rules' => [[
            'id' => '22222222-2222-4222-8222-222222222222',
            'enabled' => true,
            'match' => ['kind' => 'group', 'combinator' => 'all', 'negated' => false, 'children' => [
                ['kind' => 'condition', 'field' => 'title', 'operator' => 'contains', 'value' => 'nothing has this'],
            ]],
            'edits' => ['disposition' => 'remove'],
        ], [
            'id' => '11111111-1111-4111-8111-111111111111',
            'enabled' => true,
            'match' => ['kind' => 'group', 'combinator' => 'all', 'negated' => false, 'children' => [
                ['kind' => 'condition', 'field' => 'title', 'operator' => 'contains', 'value' => 'SDH'],
            ]],
            'edits' => ['disposition' => 'remove'],
        ]]]);

        self::assertFalse($view['blank'], 'A preset with only a custom rule is not blank.');
        self::assertSame('Removed by Rule 2.', $this->group($view, 'text')['after'][3]['tip']);
    }

    public function testATypeWithNoTrackHasNoGroup(): void
    {
        $tracks = array_values(array_filter($this->tracks(), static fn(TrackSnapshot $track): bool => $track->streamKind !== StreamKind::Text));
        $view = $this->present(['version' => 2], $this->snapshot($tracks));

        self::assertSame(['video', 'audio'], array_column($view['groups'], 'kind'));
    }

    /**
     * Edit Tracks keeps the Japanese subtitle by hand, which the preset removes, and removes
     * the English one by hand, so the result shows what Apply writes: the Japanese track kept
     * after the tracks the preset keeps, and the English one removed, each with the reason.
     */
    public function testAHandEditKeepsOrRemovesATrackAsApplyDoesAndSaysSoInTheTip(): void
    {
        $view = $this->presentWithHandEdits(
            ['version' => 2, 'text' => ['keep' => ['mode' => 'except', 'languages' => ['ja']]]],
            [7 => ['keep' => true], 5 => ['keep' => false]],
        );
        $text = $this->bySourceOrder($this->group($view, 'text')['after']);

        self::assertFalse($text[7]['removed']);
        self::assertSame('S3', $text[7]['position']);
        self::assertSame(NameMark::fromStars('Kept by a hand edit in *Edit Tracks*. Without it, Tracks to Keep removes this track.'), $text[7]['tip']);
        self::assertSame([['label' => 'Forced', 'tone' => BadgeTone::Warning]], $text[7]['badges']);
        self::assertTrue($text[5]['removed']);
        self::assertSame('–', $text[5]['position']);
        self::assertSame(NameMark::fromStars('Removed by a hand edit in *Edit Tracks*.'), $text[5]['tip']);
        self::assertSame(['S1', 'S2'], [$text[6]['position'], $text[8]['position']]);
        self::assertSame('3 kept, 1 removed', $this->group($view, 'text')['summary']);
    }

    public function testALanguageATitleAndAFlagSetByHandShowAndAreNamedInTheTip(): void
    {
        $view = $this->presentWithHandEdits(
            ['version' => 2, 'text' => ['keep' => ['mode' => 'except', 'languages' => ['ja']]]],
            [6 => ['language' => 'de', 'title' => 'By Hand', 'flags' => ['forced' => 'on']]],
        );
        $row = $this->bySourceOrder($this->group($view, 'text')['after'])[6];

        self::assertSame(['de', 'By Hand', true], [$row['language'], $row['name'], $row['changed']]);
        self::assertSame(NameMark::fromStars('Changed by a hand edit in *Edit Tracks*.'), $row['tip']);
        self::assertContains(['label' => 'Forced', 'tone' => BadgeTone::Warning], $row['badges']);
    }

    public function testAHandEditThatPutsBackWhatThePresetChangesShowsTheTrackAsItIs(): void
    {
        $view = $this->presentWithHandEdits(
            ['version' => 2, 'audio' => ['default' => ['mode' => 'position', 'position' => 2]]],
            [1 => ['flags' => ['default' => 'leave']], 2 => ['flags' => ['default' => 'leave']]],
        );
        $audio = $this->bySourceOrder($this->group($view, 'audio')['after']);

        self::assertSame([['label' => 'Default', 'tone' => BadgeTone::Accent]], $audio[1]['badges']);
        self::assertSame([], $audio[2]['badges']);
        self::assertSame('', $audio[2]['tip']);
    }

    /**
     * Edit Tracks drags the Japanese audio track to the top, so Apply writes it first and the
     * English tracks it passed after it. The result lists them in that order, numbered as Apply
     * writes them, and says the hand edit moved them.
     */
    public function testATrackOrderDraggedByHandShowsAsApplyWritesItAndSaysSoInTheTip(): void
    {
        $view = $this->presentWithHandEdits(
            ['version' => 2, 'audio' => ['default' => ['mode' => 'leave']]],
            [0 => ['order' => 0], 3 => ['order' => 1], 1 => ['order' => 2], 2 => ['order' => 3], 4 => ['order' => 4]],
        );
        $audio = $this->group($view, 'audio')['after'];

        self::assertSame([3, 1, 2, 4], array_column($audio, 'sourceOrder'));
        self::assertSame(['A1', 'A2', 'A3', 'A4'], array_column($audio, 'position'));
        self::assertSame([true, true, true, false], array_column($audio, 'changed'));
        self::assertSame(NameMark::fromStars('Changed by a hand edit in *Edit Tracks*.'), $audio[0]['tip']);
        self::assertSame(NameMark::fromStars('Changed by a hand edit in *Edit Tracks*.'), $audio[1]['tip']);
        self::assertSame('', $audio[3]['tip']);
        self::assertSame('All kept', $this->group($view, 'audio')['summary']);
    }

    /**
     * The preset's Order puts Japanese first, and a hand order in Edit Tracks puts the tracks
     * back as the file has them, so Apply leaves them in place and the tip says why.
     */
    public function testAHandOrderThatKeepsTracksWhereThePresetMovesThemSaysSoInTheTip(): void
    {
        $view = $this->presentWithHandEdits(
            ['version' => 2, 'audio' => ['order' => ['mode' => 'sort', 'rules' => [['by' => 'language', 'values' => ['ja']]]]]],
            [0 => ['order' => 0], 1 => ['order' => 1], 2 => ['order' => 2], 3 => ['order' => 3], 4 => ['order' => 4]],
        );
        $audio = $this->group($view, 'audio')['after'];

        self::assertSame([1, 2, 3, 4], array_column($audio, 'sourceOrder'));
        self::assertSame(['A1', 'A2', 'A3', 'A4'], array_column($audio, 'position'));
        self::assertSame([false, false, false, false], array_column($audio, 'changed'));
        self::assertSame(NameMark::fromStars('Kept in its place by a hand edit in *Edit Tracks*. Without it, Order moves this track.'), $audio[2]['tip']);
        self::assertSame('', $audio[3]['tip']);
    }

    /** A subtitle kept by hand and dragged to the top shows first, with both reasons. */
    public function testATrackKeptByHandAndDraggedFirstShowsFirst(): void
    {
        $view = $this->presentWithHandEdits(
            ['version' => 2, 'text' => ['keep' => ['mode' => 'except', 'languages' => ['ja']]]],
            [7 => ['keep' => true, 'order' => 5], 5 => ['order' => 6], 6 => ['order' => 7], 8 => ['order' => 8]],
        );
        $text = $this->group($view, 'text')['after'];

        self::assertSame([7, 5, 6, 8], array_column($text, 'sourceOrder'));
        self::assertSame(['S1', 'S2', 'S3', 'S4'], array_column($text, 'position'));
        self::assertSame(
            NameMark::fromStars('Kept by a hand edit in *Edit Tracks*. Without it, Tracks to Keep removes this track. Changed by a hand edit in *Edit Tracks*.'),
            $text[0]['tip'],
        );
    }

    /**
     * @param array<string, mixed> $recipe
     * @param array<int, array{keep?: bool, language?: string, title?: string, flags?: array<string, 'on'|'off'|'leave'>, order?: int<0, max>}> $handEdits
     * @return ResultView
     */
    private function presentWithHandEdits(array $recipe, array $handEdits): array
    {
        [$snapshot, $preview, $parsed] = $this->compile($recipe);

        return $this->presenter()->present($snapshot, $preview, $parsed, (new LanguageUtils())->getIso2ToNameMap(), $handEdits);
    }

    /**
     * @param list<ResultTrack> $rows
     * @return array<int, ResultTrack>
     */
    private function bySourceOrder(array $rows): array
    {
        return array_column($rows, null, 'sourceOrder');
    }

    /**
     * @param array<string, mixed> $recipe
     * @return ResultView
     */
    private function present(array $recipe, ?TrackFileSnapshot $snapshot = null): array
    {
        [$snapshot, $preview, $parsed] = $this->compile($recipe, $snapshot);

        return $this->presenter()->present($snapshot, $preview, $parsed, (new LanguageUtils())->getIso2ToNameMap());
    }

    /**
     * @param array<string, mixed> $recipe
     * @return array{TrackFileSnapshot, TrackCompilationPreview, TrackRecipeV2}
     */
    private function compile(array $recipe, ?TrackFileSnapshot $snapshot = null): array
    {
        $languageUtils = new LanguageUtils();
        $normalizer = new TrackLanguageNormalizer($languageUtils);
        $parsed = (new TrackRecipeV2Parser($normalizer, new TrackCustomRuleParser()))->parse($recipe);
        self::assertTrue($parsed->isSuccess(), $parsed->getMessage());
        $compiler = new TrackRecipeV2Compiler(
            $normalizer,
            new TrackRoleDetector(),
            new TrackConditionEvaluator($normalizer),
            new TrackKeepSelector(),
            new TrackSortRuleSorter(),
            new TrackSafetyValidator(),
            new TrackTitleTransformer(),
        );
        $snapshot ??= $this->snapshot($this->tracks());

        return [$snapshot, $compiler->compile($snapshot, [$parsed->getValue()], $languageUtils->getIso2ToNameMap()), $parsed->getValue()];
    }

    private function presenter(): TrackPresetResultPresenter
    {
        return new TrackPresetResultPresenter(new TrackLanguageNormalizer(new LanguageUtils()), new TrackRoleDetector(), new TrackTitleTransformer(), \Tests\Support\TrackIssueTestFactory::evaluator());
    }

    /**
     * @param ResultView $view
     * @return array{kind: string, label: string, summary: string, count: string, after: list<ResultTrack>, before: list<ResultTrack>}
     */
    private function group(array $view, string $kind): array
    {
        foreach ($view['groups'] as $group) {
            if ($group['kind'] === $kind) {
                return $group;
            }
        }
        self::fail('No group ' . $kind);
    }

    /** @return list<TrackSnapshot> */
    private function tracks(): array
    {
        return [
            $this->make(0, StreamKind::Video, 0, '', '', 'HEVC', null, ['default' => true], height: 1080),
            $this->make(1, StreamKind::Audio, 0, 'en', 'English Stereo', 'AAC', 2, ['default' => true]),
            $this->make(2, StreamKind::Audio, 1, 'en', 'English 5.1', 'E-AC-3', 6),
            $this->make(3, StreamKind::Audio, 2, 'jpn', 'Japanese', 'AAC', 2),
            $this->make(4, StreamKind::Audio, 3, 'en', 'Commentary with the director', 'AAC', 2),
            $this->make(5, StreamKind::Text, 0, 'en', 'English', 'UTF-8'),
            $this->make(6, StreamKind::Text, 1, 'en', 'English SDH', 'UTF-8'),
            $this->make(7, StreamKind::Text, 2, 'ja', 'Signs & Songs', 'ASS', null, ['forced' => true]),
            $this->make(8, StreamKind::Text, 3, 'und', 'PGS', 'PGS'),
        ];
    }

    /** @param array<string, bool> $flags */
    private function make(int $order, StreamKind $kind, int $kindOrder, string $language, string $title, string $format, ?int $channels = null, array $flags = [], ?int $height = null, ?string $rawLanguage = null): TrackSnapshot
    {
        $states = [];
        foreach (['default', 'forced', 'enabled', 'hearing_impaired', 'visual_impaired', 'commentary', 'original'] as $name) {
            $states[$name] = TrackFlagState::fromNullable($flags[$name] ?? ($name === 'enabled'));
        }

        return TrackSnapshotFactory::create('uid-' . $order, $kind, $order, $kindOrder, $language, $rawLanguage ?? $language, $title, $format, $channels, '', '', $states, height: $height);
    }

    /** @param list<TrackSnapshot> $tracks */
    private function snapshot(array $tracks): TrackFileSnapshot
    {
        return TrackFileSnapshotFactory::create(7, 'D:/media/Show S01E01.mkv', 'mkv', 'und', $tracks, []);
    }
}
